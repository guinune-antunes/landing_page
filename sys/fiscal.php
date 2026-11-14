<?php
/**
 * Cockpit Fiscal & Portal do Contador — PetCRM ERP
 * - Visão Executiva Multi-Unidade (CNPJ/Filial), Certificado Digital A1 e Impostos Apurados
 * - Filas Assíncronas do PDV (NFC-e / NF-e / NFS-e) com Correção em 1 Clique e Retransmissão em Lote
 * - Matriz Tributária Inteligente (NCM, LC 116, Simples Nacional / Lucro Presumido, ICMS, ISS, PIS/COFINS, IBS/CBS)
 * - Monitor DFe (Manifestação do Destinatário), Importação de XML c/ Conversão de Unidades e Contas a Pagar
 * - Portal RBAC do Contador, Validador Pré-SPED, Pacote Mensal ZIP em 1 Clique e Trilha de Auditoria Imutável (SHA-256)
 */

require_once __DIR__ . '/includes/verifica_login.php';
require_once __DIR__ . '/conexao.php';
require_once __DIR__ . '/includes/unidades.php';
require_once __DIR__ . '/includes/motor_fiscal.php';

$usuarioId = (int)($_SESSION['usuario_id'] ?? 0);
$usuarioCargo = $_SESSION['usuario_cargo'] ?? '';
$id_loja = (int)($_SESSION['instituicao_id'] ?? 0);

// Verifica RBAC para acesso ao Cockpit Fiscal
$temAcessoFiscal = in_array($usuarioCargo, ['Gerente', 'Admin', 'Contador'], true);
if (!$temAcessoFiscal && $usuarioId > 0) {
    $stPerm = $pdo->prepare("SELECT permissoes FROM usuarios WHERE id = ? LIMIT 1");
    $stPerm->execute([$usuarioId]);
    $perms = json_decode((string)$stPerm->fetchColumn(), true) ?: [];
    $temAcessoFiscal = !empty($perms['fiscal']);
}
if (!$temAcessoFiscal) {
    verificarPermissao(['Gerente', 'Admin', 'Contador']);
}

// Alternância rápida de unidade/filial diretamente pelo Cockpit Fiscal (Status de Conformidade da Rede)
$unidadeSolicitada = (int)($_REQUEST['unidade_id'] ?? 0);
if ($unidadeSolicitada > 0) {
    $unidadesSessao = $_SESSION['unidades_permitidas'] ?? [];
    $unidadesBanco  = ($usuarioId > 0 && function_exists('carregarUnidadesUsuario'))
        ? carregarUnidadesUsuario($pdo, $usuarioId)
        : [];
    $temPermissaoUnidade = isset($unidadesBanco[$unidadeSolicitada])
        || isset($unidadesSessao[$unidadeSolicitada])
        || in_array($unidadeSolicitada, $unidadesSessao, true)
        || $usuarioCargo === 'Admin';
    if ($temPermissaoUnidade) {
        if (!empty($unidadesBanco) && function_exists('definirContextoUnidades')) {
            definirContextoUnidades($pdo, $usuarioId, $unidadeSolicitada);
        } else {
            $_SESSION['instituicao_id'] = $unidadeSolicitada;
        }
        $id_loja = (int)$_SESSION['instituicao_id'];
    }
}

if ($id_loja <= 0) {
    $id_loja = (int)$pdo->query("SELECT id FROM instituicoes ORDER BY id ASC LIMIT 1")->fetchColumn() ?: 1;
}

fiscalGarantirSchemaInicializado($pdo);
$cfgFiscal = fiscalObterConfigLoja($pdo, $id_loja);

// Competência e filtros
$competencia = isset($_GET['competencia']) && preg_match('/^\d{4}-\d{2}$/', $_GET['competencia'])
    ? $_GET['competencia']
    : date('Y-m');
$abaInicial = $_GET['tab'] ?? ($usuarioCargo === 'Contador' ? 'contador' : 'cockpit');
if (!in_array($abaInicial, ['cockpit', 'matriz', 'dfe', 'contador', 'config'], true)) {
    $abaInicial = 'cockpit';
}

$dtIniMes = $competencia . '-01 00:00:00';
$dtFimMes = date('Y-m-t 23:59:59', strtotime($dtIniMes));

// 1. KPIs Fiscais da Competência na Unidade Ativa
$stKpi = $pdo->prepare("SELECT
    COUNT(*) AS total_docs,
    SUM(CASE WHEN status = 'autorizada' THEN 1 ELSE 0 END) AS qtd_autorizadas,
    SUM(CASE WHEN status IN ('rejeitada','contingencia_offline','fila') THEN 1 ELSE 0 END) AS qtd_pendentes,
    SUM(CASE WHEN status = 'rejeitada' THEN 1 ELSE 0 END) AS qtd_rejeitadas,
    SUM(CASE WHEN status = 'contingencia_offline' THEN 1 ELSE 0 END) AS qtd_contingencia,
    SUM(CASE WHEN status = 'cancelada' THEN 1 ELSE 0 END) AS qtd_canceladas,
    COALESCE(SUM(CASE WHEN status = 'autorizada' AND modelo IN ('NFCE','NFE') THEN valor_total ELSE 0 END), 0) AS faturamento_mercadorias,
    COALESCE(SUM(CASE WHEN status = 'autorizada' AND modelo = 'NFSE' THEN valor_total ELSE 0 END), 0) AS faturamento_servicos,
    COALESCE(SUM(CASE WHEN status = 'autorizada' THEN valor_total ELSE 0 END), 0) AS faturamento_total,
    COALESCE(SUM(CASE WHEN status = 'autorizada' THEN valor_icms ELSE 0 END), 0) AS total_icms,
    COALESCE(SUM(CASE WHEN status = 'autorizada' THEN valor_iss ELSE 0 END), 0) AS total_iss,
    COALESCE(SUM(CASE WHEN status = 'autorizada' THEN valor_pis + valor_cofins ELSE 0 END), 0) AS total_pis_cofins,
    COALESCE(SUM(CASE WHEN status = 'autorizada' THEN valor_ibs ELSE 0 END), 0) AS total_ibs,
    COALESCE(SUM(CASE WHEN status = 'autorizada' THEN valor_cbs ELSE 0 END), 0) AS total_cbs,
    COALESCE(SUM(CASE WHEN status = 'autorizada' THEN valor_aprox_tributos ELSE 0 END), 0) AS total_tributos_estimados
    FROM fiscal_documentos
    WHERE instituicao_id = ? AND data_emissao BETWEEN ? AND ?");
$stKpi->execute([$id_loja, $dtIniMes, $dtFimMes]);
$kpi = $stKpi->fetch(PDO::FETCH_ASSOC) ?: [];

// Créditos tributários de entradas DFe no período
$stCred = $pdo->prepare("SELECT
    COUNT(*) AS total_dfe,
    SUM(CASE WHEN estoque_conciliado = 1 THEN 1 ELSE 0 END) AS dfe_conciliadas,
    COALESCE(SUM(valor_total), 0) AS total_compras_dfe,
    COALESCE(SUM(credito_icms + credito_pis_cofins + credito_ibs_cbs), 0) AS total_creditos_dfe
    FROM fiscal_dfe_entradas
    WHERE instituicao_id = ? AND data_emissao BETWEEN ? AND ?");
$stCred->execute([$id_loja, $dtIniMes, $dtFimMes]);
$kpiDfe = $stCred->fetch(PDO::FETCH_ASSOC) ?: [];

$aliqDas = (float)($cfgFiscal['aliquota_simples_das'] ?? 6.00);
$dasEstimado = ($cfgFiscal['regime_tributario'] === 'simples_nacional')
    ? round(((float)($kpi['faturamento_total'] ?? 0)) * ($aliqDas / 100), 2)
    : 0.00;
$impostoLiquidoMes = max(0.0, round(
    (float)($kpi['total_icms'] ?? 0)
    + (float)($kpi['total_iss'] ?? 0)
    + (float)($kpi['total_pis_cofins'] ?? 0)
    + (float)($kpi['total_ibs'] ?? 0)
    + (float)($kpi['total_cbs'] ?? 0)
    + $dasEstimado
    - (float)($kpiDfe['total_creditos_dfe'] ?? 0),
    2
));

// 2. Conformidade por Filial / Unidade da Rede (se multi-unidade)
$unidadesPermitidas = $_SESSION['unidades_permitidas'] ?? [$id_loja => 'Unidade Atual'];
if (empty($unidadesPermitidas)) {
    $unidadesPermitidas = [$id_loja => 'Unidade Atual'];
}
$conformidadeUnidades = [];
foreach ($unidadesPermitidas as $uKey => $uVal) {
    $uId = (is_int($uKey) && !is_numeric($uVal)) ? (int)$uKey : (int)$uVal;
    if ($uId <= 0) {
        $uId = (int)$id_loja;
    }
    $uCfg = fiscalObterConfigLoja($pdo, $uId);
    $stU = $pdo->prepare("SELECT nome_fantasia, nome_unidade, cnpj, matriz FROM instituicoes WHERE id = ? LIMIT 1");
    $stU->execute([$uId]);
    $uInfo = $stU->fetch(PDO::FETCH_ASSOC) ?: [];

    $stUStat = $pdo->prepare("SELECT
        SUM(CASE WHEN status = 'autorizada' THEN 1 ELSE 0 END) AS aut,
        SUM(CASE WHEN status IN ('rejeitada','contingencia_offline','fila') THEN 1 ELSE 0 END) AS pend
        FROM fiscal_documentos WHERE instituicao_id = ?");
    $stUStat->execute([$uId]);
    $uSt = $stUStat->fetch(PDO::FETCH_ASSOC) ?: ['aut' => 0, 'pend' => 0];

    $rotuloSessao = is_string($uVal) && !is_numeric($uVal) ? $uVal : '';
    $nomeUnidExib = !empty($uInfo['nome_unidade'])
        ? $uInfo['nome_unidade']
        : (!empty($uInfo['nome_fantasia']) ? $uInfo['nome_fantasia'] : ($rotuloSessao ?: "Unidade #{$uId}"));

    $conformidadeUnidades[] = [
        'id'            => $uId,
        'nome'          => $nomeUnidExib,
        'cnpj'          => $uCfg['cnpj'],
        'matriz'        => (int)($uInfo['matriz'] ?? 0) === 1,
        'regime'        => $uCfg['regime_tributario'],
        'cert_status'   => $uCfg['certificado_a1_status_calculado'],
        'cert_dias'     => $uCfg['certificado_dias_restantes'],
        'autorizadas'   => (int)($uSt['aut'] ?? 0),
        'pendentes'     => (int)($uSt['pend'] ?? 0),
    ];
}

// 3. Fila de Pendências (Rejeitadas + Contingência Offline)
$stPend = $pdo->prepare("SELECT d.*, c.nome_completo AS cliente_nome_cad, c.cpf AS cliente_cpf_cad
    FROM fiscal_documentos d
    LEFT JOIN clientes c ON c.id = d.cliente_id
    WHERE d.instituicao_id = ? AND d.status IN ('rejeitada','contingencia_offline','fila')
    ORDER BY FIELD(d.status, 'rejeitada', 'contingencia_offline', 'fila'), d.id DESC");
$stPend->execute([$id_loja]);
$filaPendencias = $stPend->fetchAll(PDO::FETCH_ASSOC);

// 4. Últimos Documentos Emitidos (NFC-e / NF-e / NFS-e)
$stDocs = $pdo->prepare("SELECT * FROM fiscal_documentos WHERE instituicao_id = ? ORDER BY data_emissao DESC, id DESC LIMIT 80");
$stDocs->execute([$id_loja]);
$documentosFiscais = $stDocs->fetchAll(PDO::FETCH_ASSOC);

// 5. Regras da Matriz Tributária
$stMatriz = $pdo->prepare("SELECT * FROM fiscal_matriz_regras WHERE instituicao_id = ? ORDER BY tipo_aplicacao ASC, prioridade ASC, id ASC");
$stMatriz->execute([$id_loja]);
$regrasMatriz = $stMatriz->fetchAll(PDO::FETCH_ASSOC);

// 6. Monitor DFe de Entradas & Contas a Pagar
$stDfe = $pdo->prepare("SELECT * FROM fiscal_dfe_entradas WHERE instituicao_id = ? ORDER BY data_emissao DESC, id DESC LIMIT 40");
$stDfe->execute([$id_loja]);
$entradasDfe = $stDfe->fetchAll(PDO::FETCH_ASSOC);

$stContas = $pdo->prepare("SELECT * FROM fiscal_contas_pagar WHERE instituicao_id = ? ORDER BY status ASC, data_vencimento ASC LIMIT 30");
$stContas->execute([$id_loja]);
$contasPagar = $stContas->fetchAll(PDO::FETCH_ASSOC);

// 7. Validação Pré-SPED & Trilha de Auditoria Imutável
$validacaoPreSped = fiscalValidarPreSped($pdo, $id_loja, $competencia);
$stAudit = $pdo->prepare("SELECT * FROM fiscal_auditoria WHERE instituicao_id = ? ORDER BY id DESC LIMIT 50");
$stAudit->execute([$id_loja]);
$trilhaAuditoria = $stAudit->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Cockpit Fiscal & Contador';
$paginaAtiva = 'fiscal';
include __DIR__ . '/includes/_head.php';
include __DIR__ . '/includes/_sidebar.php';
?>

<style>
    .fiscal-kpi-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
        gap: 16px;
        margin-bottom: 20px;
    }
    .fiscal-kpi-card {
        background: var(--bg-widget, #ffffff);
        color: var(--text-dark, #0f172a);
        border: 1px solid var(--border-color, #e2e8f0);
        border-radius: 16px;
        padding: 18px 20px;
        box-shadow: 0 4px 15px rgba(15, 23, 42, 0.06);
        display: flex;
        flex-direction: column;
        justify-content: space-between;
    }
    html.dark-theme .fiscal-kpi-card {
        box-shadow: 0 6px 20px rgba(0, 0, 0, 0.32);
    }
    .fiscal-tabs-nav {
        display: flex;
        gap: 8px;
        flex-wrap: wrap;
        margin-bottom: 20px;
        border-bottom: 2px solid var(--border-color, #e2e8f0);
        padding-bottom: 10px;
    }
    .fiscal-tab-btn {
        background: var(--bg-widget, #ffffff);
        color: var(--text-muted, #64748b);
        border: 1px solid var(--border-color, #cbd5e1);
        padding: 10px 16px;
        border-radius: 10px;
        font-weight: 700;
        font-size: 0.85rem;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        gap: 8px;
        transition: all 0.2s;
        font-family: inherit;
    }
    .fiscal-tab-btn:hover {
        border-color: #0d9488;
        color: var(--text-dark, #0f172a);
    }
    .fiscal-tab-btn.active {
        background: #0d9488;
        color: #ffffff;
        border-color: #0d9488;
        box-shadow: 0 4px 12px rgba(13, 148, 136, 0.28);
    }
    .fiscal-tab-pane {
        display: none;
    }
    .fiscal-tab-pane.active {
        display: block;
    }
    .f-badge {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 3px 9px;
        border-radius: 999px;
        font-size: 0.74rem;
        font-weight: 700;
        white-space: nowrap;
    }
    .f-badge.autorizada { background: #dcfce7; color: #15803d; }
    .f-badge.rejeitada { background: #fee2e2; color: #b91c1c; }
    .f-badge.contingencia_offline { background: #fef3c7; color: #b45309; }
    .f-badge.cancelada, .f-badge.inutilizada { background: #e2e8f0; color: #334155; }
    .f-badge.nfce { background: #e0f2fe; color: #0369a1; }
    .f-badge.nfe { background: #ede9fe; color: #6d28d9; }
    .f-badge.nfse { background: #fce7f3; color: #be185d; }

    html.dark-theme .f-badge.autorizada { background: rgba(34, 197, 94, 0.18); color: #4ade80; border: 1px solid rgba(34, 197, 94, 0.32); }
    html.dark-theme .f-badge.rejeitada { background: rgba(239, 68, 68, 0.2); color: #fca5a5; border: 1px solid rgba(239, 68, 68, 0.35); }
    html.dark-theme .f-badge.contingencia_offline { background: rgba(245, 158, 11, 0.2); color: #fcd34d; border: 1px solid rgba(245, 158, 11, 0.35); }
    html.dark-theme .f-badge.cancelada, html.dark-theme .f-badge.inutilizada { background: rgba(148, 163, 184, 0.18); color: #cbd5e1; border: 1px solid rgba(148, 163, 184, 0.3); }
    html.dark-theme .f-badge.nfce { background: rgba(56, 189, 248, 0.18); color: #7dd3fc; border: 1px solid rgba(56, 189, 248, 0.32); }
    html.dark-theme .f-badge.nfe { background: rgba(168, 85, 247, 0.2); color: #d8b4fe; border: 1px solid rgba(168, 85, 247, 0.35); }
    html.dark-theme .f-badge.nfse { background: rgba(244, 114, 182, 0.18); color: #f9a8d4; border: 1px solid rgba(244, 114, 182, 0.32); }

    .pendencia-row-card {
        background: #fffbeb;
        border: 1px solid #fde68a;
        border-left: 5px solid #f59e0b;
        border-radius: 12px;
        padding: 14px 16px;
        margin-bottom: 12px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 14px;
        flex-wrap: wrap;
    }
    .pendencia-row-card.rejeitada {
        background: #fef2f2;
        border-color: #fecaca;
        border-left-color: #ef4444;
    }
    .pendencia-alerta-msg {
        font-size: 0.84rem;
        font-weight: 600;
        color: #b91c1c;
    }
    .pendencia-row-card.contingencia_offline .pendencia-alerta-msg {
        color: #b45309;
    }
    html.dark-theme .pendencia-row-card {
        background: rgba(245, 158, 11, 0.10);
        border-color: rgba(245, 158, 11, 0.32);
        border-left-color: #f59e0b;
    }
    html.dark-theme .pendencia-row-card.rejeitada {
        background: rgba(239, 68, 68, 0.10);
        border-color: rgba(239, 68, 68, 0.32);
        border-left-color: #ef4444;
    }
    html.dark-theme .pendencia-alerta-msg {
        color: #fca5a5;
    }
    html.dark-theme .pendencia-row-card.contingencia_offline .pendencia-alerta-msg {
        color: #fde68a;
    }

    .fiscal-table {
        width: 100%;
        border-collapse: collapse;
        font-size: 0.85rem;
        color: var(--text-dark, #0f172a);
    }
    .fiscal-table th {
        text-align: left;
        padding: 11px 12px;
        font-size: 0.74rem;
        text-transform: uppercase;
        letter-spacing: 0.4px;
        color: var(--text-muted, #64748b);
        border-bottom: 2px solid var(--border-color, #e2e8f0);
    }
    .fiscal-table td {
        padding: 12px;
        color: var(--text-dark, #0f172a);
        border-bottom: 1px solid var(--border-color, #f1f5f9);
        vertical-align: middle;
    }
    .fiscal-table tbody tr:hover {
        background: rgba(148, 163, 184, 0.06);
    }
    .fiscal-subtext {
        color: var(--text-muted, #64748b);
        font-size: 0.76rem;
    }
    .fiscal-btn-ghost {
        background: var(--bg-main, #f1f5f9);
        color: var(--text-dark, #334155);
        border: 1px solid var(--border-color, #cbd5e1);
        padding: 7px 12px;
        border-radius: 8px;
        font-weight: 700;
        font-size: 0.8rem;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        gap: 6px;
        text-decoration: none;
        transition: all 0.18s;
    }
    .fiscal-btn-ghost:hover {
        border-color: #0d9488;
        color: #0d9488;
    }
    .fiscal-icon-btn {
        background: var(--bg-main, #f1f5f9);
        color: var(--text-dark, #334155);
        border: 1px solid var(--border-color, #cbd5e1);
        border-radius: 7px;
        padding: 5px 9px;
        cursor: pointer;
        font-size: 0.78rem;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        text-decoration: none;
        margin-right: 3px;
        transition: all 0.15s;
    }
    .fiscal-icon-btn:hover {
        border-color: #0d9488;
        color: #0d9488;
    }
    .fiscal-icon-btn.print { color: #0284c7; }
    .fiscal-icon-btn.download { color: #10b981; }
    .fiscal-icon-btn.danger { color: #ef4444; }
    html.dark-theme .fiscal-icon-btn.print { color: #38bdf8; }
    html.dark-theme .fiscal-icon-btn.download { color: #34d399; }
    html.dark-theme .fiscal-icon-btn.danger { color: #f87171; }
    .fiscal-toolbar-filters {
        display: flex;
        gap: 10px;
        flex-wrap: wrap;
        align-items: center;
    }
    .fiscal-toolbar-filters .select2-container {
        width: 220px !important;
    }
    .fiscal-unit-card {
        padding: 12px 15px;
        border-radius: 12px;
        border: 1.5px solid var(--border-color, #e2e8f0);
        background: transparent;
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 12px;
        cursor: pointer;
        transition: all 0.18s ease;
        user-select: none;
    }
    .fiscal-unit-card:hover {
        border-color: #0d9488;
        background: rgba(13, 148, 136, 0.06);
        transform: translateY(-2px);
        box-shadow: 0 6px 16px rgba(13, 148, 136, 0.14);
    }
    .fiscal-unit-card.active {
        border-color: #0d9488;
        background: rgba(13, 148, 136, 0.11);
        box-shadow: 0 4px 14px rgba(13, 148, 136, 0.16);
    }
    .fiscal-unit-switch-hint {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        font-size: 0.7rem;
        font-weight: 700;
        color: #0d9488;
        margin-left: 6px;
        opacity: 0.85;
    }
    html.dark-theme .fiscal-unit-switch-hint {
        color: #2dd4bf;
    }
</style>

<div class="main-area">
    <div class="content-wrapper">
        <?php include __DIR__ . '/includes/_header.php'; ?>

        <main class="main-content">

            <!-- CABEÇALHO DO COCKPIT FISCAL -->
            <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 15px; margin-bottom: 20px;">
                <div>
                    <h1 class="main-title" style="display: flex; align-items: center; gap: 10px; margin-bottom: 4px;">
                        <i class="fas fa-file-invoice-dollar" style="color: #0d9488;"></i>
                        Cockpit Fiscal & Escrituração Híbrida
                    </h1>
                    <p style="color: var(--text-muted, #64748b); font-size: 0.9rem;">
                        Emissão automática PDV (NFC-e / NF-e Mercadorias + NFS-e Serviços), Matriz Tributária, Monitor DFe SEFAZ e Portal do Contador.
                    </p>
                </div>

                <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
                    <form method="GET" action="fiscal.php" style="display: flex; align-items: center; gap: 8px;">
                        <input type="hidden" name="tab" id="input-hidden-tab-comp" value="<?php echo htmlspecialchars($abaInicial); ?>">
                        <label style="font-size: 0.82rem; font-weight: 700; color: var(--text-muted, #475569);">Competência:</label>
                        <input type="month" name="competencia" value="<?php echo htmlspecialchars($competencia); ?>" onchange="this.form.submit()" class="form-control" style="padding: 7px 10px; border-radius: 8px; border: 1px solid #cbd5e1; font-weight: 600;">
                    </form>

                    <a href="api_fiscal.php?acao=exportar_pacote_contador&competencia=<?php echo urlencode($competencia); ?>" class="btn btn-primary" style="background: #0f172a; border-color: #0f172a; padding: 9px 16px; border-radius: 10px; font-weight: 700; font-size: 0.85rem; text-decoration: none; display: inline-flex; align-items: center; gap: 8px; color: #fff;">
                        <i class="fas fa-file-archive" style="color: #38bdf8;"></i> Baixar Pacote Contador (.ZIP)
                    </a>
                </div>
            </div>

            <!-- CARDS EXECUTIVOS DO COCKPIT FISCAL -->
            <div class="fiscal-kpi-grid">
                <!-- Card 1: Certificado Digital A1 & Regime -->
                <div class="fiscal-kpi-card">
                    <div>
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                            <span style="font-size: 0.76rem; font-weight: 700; text-transform: uppercase; color: var(--text-muted, #64748b);">Certificado Digital A1 & CNPJ</span>
                            <?php if (($cfgFiscal['certificado_a1_status_calculado'] ?? 'valido') === 'valido'): ?>
                                <span class="f-badge autorizada"><i class="fas fa-shield-alt"></i> A1 Ativo (<?php echo (int)$cfgFiscal['certificado_dias_restantes']; ?>d)</span>
                            <?php elseif (($cfgFiscal['certificado_a1_status_calculado'] ?? '') === 'expirando'): ?>
                                <span class="f-badge contingencia_offline"><i class="fas fa-exclamation-triangle"></i> Expira em <?php echo (int)$cfgFiscal['certificado_dias_restantes']; ?>d</span>
                            <?php else: ?>
                                <span class="f-badge rejeitada"><i class="fas fa-times-circle"></i> A1 Vencido</span>
                            <?php endif; ?>
                        </div>
                        <div style="font-size: 1.02rem; font-weight: 800; color: var(--text-dark, #0f172a); margin-bottom: 2px;">
                            <?php echo htmlspecialchars($cfgFiscal['cnpj']); ?>
                        </div>
                        <div style="font-size: 0.78rem; color: var(--text-muted, #64748b);">
                            <?php
                            $mapRegime = [
                                'simples_nacional' => 'Simples Nacional (CRT 1)',
                                'simples_excesso'  => 'Simples Excesso Sublimite (CRT 2)',
                                'lucro_presumido'  => 'Lucro Presumido (CRT 3)',
                                'lucro_real'       => 'Lucro Real (CRT 3)',
                            ];
                            echo htmlspecialchars($mapRegime[$cfgFiscal['regime_tributario']] ?? $cfgFiscal['regime_tributario']);
                            ?>
                            &bull; Amb: <strong><?php echo strtoupper($cfgFiscal['ambiente_sefaz']); ?></strong>
                        </div>
                    </div>
                    <div style="margin-top: 10px; padding-top: 8px; border-top: 1px dashed var(--border-color, #e2e8f0); font-size: 0.76rem; display: flex; justify-content: space-between;">
                        <span>Validade: <strong><?php echo !empty($cfgFiscal['certificado_a1_validade']) ? date('d/m/Y', strtotime($cfgFiscal['certificado_a1_validade'])) : '-'; ?></strong></span>
                        <span style="color: <?php echo !empty($cfgFiscal['modo_contingencia_ativo']) ? '#d97706' : '#10b981'; ?>; font-weight: 700;">
                            <?php echo !empty($cfgFiscal['modo_contingencia_ativo']) ? '⚡ Contingência Offline' : '🟢 SEFAZ & Pref. Online'; ?>
                        </span>
                    </div>
                </div>

                <!-- Card 2: Faturamento Híbrido Autorizado -->
                <div class="fiscal-kpi-card">
                    <div>
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                            <span style="font-size: 0.76rem; font-weight: 700; text-transform: uppercase; color: var(--text-muted, #64748b);">Faturamento Fiscal (<?php echo htmlspecialchars($competencia); ?>)</span>
                            <span class="f-badge nfce"><?php echo (int)($kpi['qtd_autorizadas'] ?? 0); ?> Autorizadas</span>
                        </div>
                        <div style="font-size: 1.35rem; font-weight: 800; color: #14b8a6;">
                            R$ <?php echo number_format((float)($kpi['faturamento_total'] ?? 0), 2, ',', '.'); ?>
                        </div>
                    </div>
                    <div style="margin-top: 10px; padding-top: 8px; border-top: 1px dashed var(--border-color, #e2e8f0); font-size: 0.76rem; display: flex; justify-content: space-between;">
                        <span>📦 NFC-e/NF-e: <strong>R$ <?php echo number_format((float)($kpi['faturamento_mercadorias'] ?? 0), 2, ',', '.'); ?></strong></span>
                        <span>🩺 NFS-e: <strong>R$ <?php echo number_format((float)($kpi['faturamento_servicos'] ?? 0), 2, ',', '.'); ?></strong></span>
                    </div>
                </div>

                <!-- Card 3: Impostos Estimados & Reforma Tributária (IBS/CBS) -->
                <div class="fiscal-kpi-card">
                    <div>
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                            <span style="font-size: 0.76rem; font-weight: 700; text-transform: uppercase; color: var(--text-muted, #64748b);">Impostos Estimados vs Créditos</span>
                            <span class="f-badge nfe">IBS/CBS Ativo</span>
                        </div>
                        <div style="font-size: 1.35rem; font-weight: 800; color: var(--text-dark, #0f172a);">
                            R$ <?php echo number_format($impostoLiquidoMes, 2, ',', '.'); ?>
                        </div>
                    </div>
                    <div style="margin-top: 10px; padding-top: 8px; border-top: 1px dashed var(--border-color, #e2e8f0); font-size: 0.74rem; display: flex; justify-content: space-between; flex-wrap: wrap; gap: 4px;">
                        <span>ISS: <strong>R$ <?php echo number_format((float)($kpi['total_iss'] ?? 0), 2, ',', '.'); ?></strong></span>
                        <span>IBS+CBS: <strong>R$ <?php echo number_format((float)($kpi['total_ibs'] ?? 0) + (float)($kpi['total_cbs'] ?? 0), 2, ',', '.'); ?></strong></span>
                        <span style="color: #10b981;">Créd. DFe: <strong>-R$ <?php echo number_format((float)($kpiDfe['total_creditos_dfe'] ?? 0), 2, ',', '.'); ?></strong></span>
                    </div>
                </div>

                <!-- Card 4: Fila Assíncrona de Pendências -->
                <div class="fiscal-kpi-card">
                    <div>
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                            <span style="font-size: 0.76rem; font-weight: 700; text-transform: uppercase; color: var(--text-muted, #64748b);">Fila de Pendências & Retenção</span>
                            <?php if ((int)($kpi['qtd_pendentes'] ?? 0) > 0): ?>
                                <span class="f-badge rejeitada"><?php echo (int)$kpi['qtd_pendentes']; ?> na Fila</span>
                            <?php else: ?>
                                <span class="f-badge autorizada">Fila Limpa</span>
                            <?php endif; ?>
                        </div>
                        <div style="font-size: 0.85rem; color: var(--text-muted, #475569);">
                            Rejeitadas: <strong style="color: #ef4444;"><?php echo (int)($kpi['qtd_rejeitadas'] ?? 0); ?></strong> &bull;
                            Contingência: <strong style="color: #f59e0b;"><?php echo (int)($kpi['qtd_contingencia'] ?? 0); ?></strong>
                        </div>
                    </div>
                    <div style="margin-top: 10px; padding-top: 8px; border-top: 1px dashed var(--border-color, #e2e8f0);">
                        <button type="button" onclick="retransmitirFilaEmLote()" class="btn btn-sm" style="width: 100%; background: #0d9488; color: #fff; border: none; padding: 7px 12px; border-radius: 8px; font-weight: 700; font-size: 0.8rem; cursor: pointer;">
                            <i class="fas fa-sync-alt"></i> Retransmitir Fila em Lote
                        </button>
                    </div>
                </div>
            </div>

            <!-- STATUS DE CONFORMIDADE POR FILIAL / UNIDADE (MULTI-TENANT / REDE) -->
            <?php if (count($conformidadeUnidades) > 1): ?>
                <div class="widget-card" style="margin-bottom: 20px; padding: 14px 18px;">
                    <div style="font-size: 0.82rem; font-weight: 700; color: var(--text-muted, #475569); margin-bottom: 10px; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 6px;">
                        <span><i class="fas fa-network-wired" style="color: #0d9488;"></i> Status de Conformidade Fiscal por Filial / CNPJ da Rede:</span>
                        <span style="font-size: 0.74rem; font-weight: 600; color: var(--text-muted, #64748b);"><i class="fas fa-hand-pointer" style="color: #0d9488;"></i> Clique em uma filial para alternar o Cockpit Fiscal</span>
                    </div>
                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 12px;">
                        <?php foreach ($conformidadeUnidades as $cu):
                            $isUnidAtiva = ((int)$cu['id'] === (int)$id_loja);
                        ?>
                            <div class="fiscal-unit-card <?php echo $isUnidAtiva ? 'active' : ''; ?>"
                                 role="button"
                                 tabindex="0"
                                 title="Alternar para <?php echo htmlspecialchars($cu['nome']); ?>"
                                 onclick="alternarUnidadeFiscal(<?php echo (int)$cu['id']; ?>)"
                                 onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();alternarUnidadeFiscal(<?php echo (int)$cu['id']; ?>);}">
                                <div>
                                    <div style="display: flex; align-items: center; flex-wrap: wrap; gap: 4px;">
                                        <strong style="font-size: 0.86rem;"><?php echo htmlspecialchars($cu['nome']); ?></strong>
                                        <?php if ($cu['matriz']): ?><span class="f-badge nfce" style="font-size:0.65rem;">Matriz</span><?php endif; ?>
                                        <?php if ($isUnidAtiva): ?>
                                            <span class="f-badge autorizada" style="font-size:0.65rem;"><i class="fas fa-check-circle"></i> Selecionada</span>
                                        <?php else: ?>
                                            <span class="fiscal-unit-switch-hint"><i class="fas fa-exchange-alt"></i> Alternar</span>
                                        <?php endif; ?>
                                    </div>
                                    <div style="font-size: 0.74rem; color: var(--text-muted, #64748b); margin-top: 2px;">CNPJ: <?php echo htmlspecialchars($cu['cnpj']); ?></div>
                                </div>
                                <div style="text-align: right; font-size: 0.75rem;">
                                    <span class="f-badge <?php echo $cu['cert_status'] === 'valido' ? 'autorizada' : 'contingencia_offline'; ?>">
                                        A1: <?php echo (int)$cu['cert_dias']; ?>d
                                    </span>
                                    <div style="margin-top: 3px;">
                                        ✅ <?php echo $cu['autorizadas']; ?> &bull; ⚠️ <?php echo $cu['pendentes']; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <!-- NAVEGAÇÃO POR ABAS DO MÓDULO FISCAL -->
            <div class="fiscal-tabs-nav">
                <button type="button" class="fiscal-tab-btn <?php echo $abaInicial === 'cockpit' ? 'active' : ''; ?>" data-tab="cockpit">
                    <i class="fas fa-bolt"></i> 1. Fila de Emissões & Pendências (<?php echo count($filaPendencias); ?>)
                </button>
                <button type="button" class="fiscal-tab-btn <?php echo $abaInicial === 'matriz' ? 'active' : ''; ?>" data-tab="matriz">
                    <i class="fas fa-table"></i> 2. Matriz Tributária (NCM / LC 116 / IBS-CBS)
                </button>
                <button type="button" class="fiscal-tab-btn <?php echo $abaInicial === 'dfe' ? 'active' : ''; ?>" data-tab="dfe">
                    <i class="fas fa-truck-loading"></i> 3. Entradas DFe, XML Compra & Contas a Pagar
                </button>
                <button type="button" class="fiscal-tab-btn <?php echo $abaInicial === 'contador' ? 'active' : ''; ?>" data-tab="contador">
                    <i class="fas fa-user-shield"></i> 4. Portal do Contador, Pré-SPED & Auditoria Imutável
                </button>
                <?php if ($usuarioCargo !== 'Contador'): ?>
                    <button type="button" class="fiscal-tab-btn <?php echo $abaInicial === 'config' ? 'active' : ''; ?>" data-tab="config">
                        <i class="fas fa-certificate"></i> 5. Certificado A1, Séries & Contingência
                    </button>
                <?php endif; ?>
            </div>

            <!-- ════════════════════════════════════════════════════════════════════ -->
            <!-- ABA 1: FILA DE EMISSÕES (NFC-e / NF-e / NFS-e) & PENDÊNCIAS PDV      -->
            <!-- ════════════════════════════════════════════════════════════════════ -->
            <div class="fiscal-tab-pane <?php echo $abaInicial === 'cockpit' ? 'active' : ''; ?>" id="pane-cockpit">

                <!-- SEÇÃO DE RETENÇÃO INTELIGENTE (NOTAS REJEITADAS OU EM CONTINGÊNCIA OFFLINE) -->
                <div class="widget-card" style="margin-bottom: 22px;">
                    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 14px;">
                        <div>
                            <h3 style="font-size: 1.05rem; margin-bottom: 2px; display: flex; align-items: center; gap: 8px;">
                                <i class="fas fa-exclamation-triangle" style="color: #f59e0b;"></i>
                                Fila de Pendências & Retenção Inteligente (Sem Bloqueio de Caixa)
                            </h3>
                            <p style="font-size: 0.82rem; color: var(--text-muted, #64748b);">
                                Notas retidas por oscilação da SEFAZ ou inconsistência cadastral (CPF do tutor, NCM do produto ou LC 116 do serviço). Corrija em 1 clique e retransmita.
                            </p>
                        </div>
                        <?php if (!empty($filaPendencias)): ?>
                            <button type="button" onclick="retransmitirFilaEmLote()" class="btn btn-primary" style="background: #0d9488; border-color: #0d9488; font-weight: 700; font-size: 0.84rem; border-radius: 8px; padding: 8px 14px;">
                                <i class="fas fa-paper-plane"></i> Retransmitir Todas em Lote (<?php echo count($filaPendencias); ?>)
                            </button>
                        <?php endif; ?>
                    </div>

                    <?php if (empty($filaPendencias)): ?>
                        <div style="padding: 24px; text-align: center; background: rgba(16, 185, 129, 0.08); border: 1px dashed #10b981; border-radius: 12px; color: #10b981; font-weight: 600;">
                            <i class="fas fa-check-circle" style="font-size: 1.4rem; margin-bottom: 6px; display: block;"></i>
                            Nenhuma nota retida na fila de pendências! Todas as emissões do PDV foram transmitidas e autorizadas.
                        </div>
                    <?php else: ?>
                        <?php foreach ($filaPendencias as $pend): ?>
                            <div class="pendencia-row-card <?php echo htmlspecialchars($pend['status']); ?>">
                                <div style="flex: 1; min-width: 260px;">
                                    <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 4px; flex-wrap: wrap;">
                                        <span class="f-badge <?php echo strtolower($pend['modelo']); ?>"><?php echo htmlspecialchars($pend['modelo']); ?> #<?php echo (int)$pend['numero_nota']; ?></span>
                                        <span class="f-badge <?php echo htmlspecialchars($pend['status']); ?>">
                                            <?php echo $pend['status'] === 'rejeitada' ? ('Rejeição ' . ($pend['codigo_rejeicao'] ?: 'Schema')) : 'Contingência Offline'; ?>
                                        </span>
                                        <strong style="font-size: 0.9rem; color: var(--text-dark, #0f172a);"><?php echo htmlspecialchars($pend['tomador_nome']); ?></strong>
                                        <span style="font-size: 0.84rem; font-weight: 700; color: #14b8a6;">R$ <?php echo number_format((float)$pend['valor_total'], 2, ',', '.'); ?></span>
                                        <?php if (!empty($pend['venda_id'])): ?>
                                            <small class="fiscal-subtext">(Venda PDV #<?php echo (int)$pend['venda_id']; ?>)</small>
                                        <?php endif; ?>
                                    </div>
                                    <div class="pendencia-alerta-msg">
                                        <i class="fas fa-lightbulb" style="color: #f59e0b;"></i>
                                        <?php echo htmlspecialchars($pend['alerta_amigavel'] ?: ($pend['motivo_rejeicao_tecnico'] ?: 'Aguardando retransmissão para SEFAZ/Prefeitura.')); ?>
                                    </div>
                                </div>

                                <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                                    <?php if ($pend['status'] === 'rejeitada' && !empty($pend['campo_correcao']) && $usuarioCargo !== 'Contador'): ?>
                                        <?php
                                        $placeholderCorr = 'Novo valor';
                                        $valorSugerido = '';
                                        if ($pend['campo_correcao'] === 'produto_ncm') {
                                            $placeholderCorr = 'NCM 8 dígitos (ex: 23091000)';
                                            $valorSugerido = '23091000';
                                        } elseif ($pend['campo_correcao'] === 'servico_lc116') {
                                            $placeholderCorr = 'LC 116 (ex: 05.01)';
                                            $valorSugerido = '05.01';
                                        } elseif ($pend['campo_correcao'] === 'cliente_cpf') {
                                            $placeholderCorr = 'CPF válido (ou vazio p/ consumidor)';
                                            $valorSugerido = '52998224725';
                                        }
                                        ?>
                                        <input type="text" id="input-corr-<?php echo (int)$pend['id']; ?>" value="<?php echo htmlspecialchars($valorSugerido); ?>" placeholder="<?php echo htmlspecialchars($placeholderCorr); ?>" style="padding: 7px 10px; border: 1px solid var(--border-color, #cbd5e1); border-radius: 8px; font-size: 0.82rem; width: 175px;">
                                        <button type="button" onclick="corrigirERetransmitir(<?php echo (int)$pend['id']; ?>, '<?php echo htmlspecialchars($pend['campo_correcao']); ?>', <?php echo (int)($pend['entidade_correcao_id'] ?? 0); ?>)" class="btn btn-sm" style="background: #16a34a; color: #fff; border: none; padding: 8px 12px; border-radius: 8px; font-weight: 700; font-size: 0.8rem; cursor: pointer;">
                                            <i class="fas fa-magic"></i> Corrigir em 1 Clique & Autorizar
                                        </button>
                                    <?php else: ?>
                                        <button type="button" onclick="retransmitirDocIndividual(<?php echo (int)$pend['id']; ?>)" class="btn btn-sm" style="background: #0d9488; color: #fff; border: none; padding: 8px 12px; border-radius: 8px; font-weight: 700; font-size: 0.8rem; cursor: pointer;">
                                            <i class="fas fa-sync-alt"></i> Transmitir Agora
                                        </button>
                                    <?php endif; ?>

                                    <button type="button" onclick="abrirModalDetalheFiscal(<?php echo (int)$pend['id']; ?>)" class="fiscal-btn-ghost">
                                        <i class="fas fa-code"></i> XML
                                    </button>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>

                <!-- HISTÓRICO DE DOCUMENTOS FISCAIS EMITIDOS -->
                <div class="widget-card">
                    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 16px;">
                        <h3 style="font-size: 1.05rem; margin: 0;">
                            <i class="fas fa-receipt" style="color: #0d9488;"></i> Documentos Fiscais Emitidos (NFC-e / NF-e / NFS-e)
                        </h3>

                        <div class="fiscal-toolbar-filters">
                            <select id="filtro-fiscal-modelo" data-s2-width="220px" onchange="filtrarTabelaDocumentos()" style="padding: 7px 10px; border-radius: 8px; border: 1px solid var(--border-color, #cbd5e1); font-size: 0.82rem;">
                                <option value="">Todos os Modelos</option>
                                <option value="NFCE">NFC-e (Mercadorias Varejo)</option>
                                <option value="NFE">NF-e (B2B / E-commerce)</option>
                                <option value="NFSE">NFS-e (Serviços Clínica/Banho)</option>
                            </select>
                            <select id="filtro-fiscal-status" data-s2-width="200px" onchange="filtrarTabelaDocumentos()" style="padding: 7px 10px; border-radius: 8px; border: 1px solid var(--border-color, #cbd5e1); font-size: 0.82rem;">
                                <option value="">Todos os Status</option>
                                <option value="autorizada">Autorizadas</option>
                                <option value="rejeitada">Rejeitadas</option>
                                <option value="contingencia_offline">Contingência Offline</option>
                                <option value="cancelada">Canceladas</option>
                                <option value="inutilizada">Inutilizadas</option>
                            </select>
                            <button type="button" onclick="abrirModalInutilizar()" class="fiscal-btn-ghost">
                                <i class="fas fa-ban"></i> Inutilizar Numeração
                            </button>
                        </div>
                    </div>

                    <div style="overflow-x: auto;">
                        <table class="fiscal-table" id="tabela-documentos-fiscais">
                            <thead>
                                <tr>
                                    <th>Data/Hora</th>
                                    <th>Modelo / Nº</th>
                                    <th>Venda PDV</th>
                                    <th>Tomador / Tutor</th>
                                    <th>Valor Total</th>
                                    <th>Tributos (ICMS/ISS/IBS/CBS)</th>
                                    <th>Status / Protocolo</th>
                                    <th>Ações</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($documentosFiscais as $doc): ?>
                                    <tr class="doc-fiscal-row" data-modelo="<?php echo htmlspecialchars($doc['modelo']); ?>" data-status="<?php echo htmlspecialchars($doc['status']); ?>">
                                        <td><?php echo date('d/m/Y H:i', strtotime($doc['data_emissao'])); ?></td>
                                        <td>
                                            <span class="f-badge <?php echo strtolower($doc['modelo']); ?>"><?php echo htmlspecialchars($doc['modelo']); ?></span>
                                            <strong>#<?php echo (int)$doc['numero_nota']; ?></strong>
                                            <small class="fiscal-subtext">(Série <?php echo htmlspecialchars($doc['serie']); ?>)</small>
                                        </td>
                                        <td><?php echo !empty($doc['venda_id']) ? ('#' . (int)$doc['venda_id']) : '<span class="fiscal-subtext">Avulsa</span>'; ?></td>
                                        <td>
                                            <strong><?php echo htmlspecialchars($doc['tomador_nome']); ?></strong>
                                            <?php if (!empty($doc['tomador_documento'])): ?>
                                                <div class="fiscal-subtext"><?php echo htmlspecialchars($doc['tomador_documento']); ?></div>
                                            <?php endif; ?>
                                        </td>
                                        <td><strong>R$ <?php echo number_format((float)$doc['valor_total'], 2, ',', '.'); ?></strong></td>
                                        <td class="fiscal-subtext">
                                            <?php if ($doc['modelo'] === 'NFSE'): ?>
                                                ISS: R$ <?php echo number_format((float)$doc['valor_iss'], 2, ',', '.'); ?>
                                            <?php else: ?>
                                                ICMS: R$ <?php echo number_format((float)$doc['valor_icms'], 2, ',', '.'); ?>
                                            <?php endif; ?>
                                            &bull; IBS/CBS: R$ <?php echo number_format((float)$doc['valor_ibs'] + (float)$doc['valor_cbs'], 2, ',', '.'); ?>
                                        </td>
                                        <td>
                                            <span class="f-badge <?php echo htmlspecialchars($doc['status']); ?>">
                                                <?php echo strtoupper(str_replace('_', ' ', $doc['status'])); ?>
                                            </span>
                                            <?php if (!empty($doc['protocolo_autorizacao'])): ?>
                                                <div class="fiscal-subtext" style="font-family: monospace; margin-top: 2px;">
                                                    Prot: <?php echo htmlspecialchars($doc['protocolo_autorizacao']); ?>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                        <td style="white-space: nowrap;">
                                            <button type="button" onclick="abrirModalDetalheFiscal(<?php echo (int)$doc['id']; ?>)" title="Inspecionar Memória de Cálculo & XML" class="fiscal-icon-btn">
                                                <i class="fas fa-eye"></i>
                                            </button>
                                            <a href="api_fiscal.php?acao=visualizar_danfe&id=<?php echo (int)$doc['id']; ?>" target="_blank" title="Imprimir DANFE / DANFSE" class="fiscal-icon-btn print">
                                                <i class="fas fa-print"></i>
                                            </a>
                                            <a href="api_fiscal.php?acao=baixar_xml_documento&id=<?php echo (int)$doc['id']; ?>" title="Baixar XML" class="fiscal-icon-btn download">
                                                <i class="fas fa-download"></i>
                                            </a>
                                            <?php if ($doc['status'] === 'autorizada'): ?>
                                                <button type="button" onclick="cancelarNotaFiscal(<?php echo (int)$doc['id']; ?>, '<?php echo htmlspecialchars($doc['modelo'] . ' #' . $doc['numero_nota']); ?>')" title="Cancelar Nota Fiscal" class="fiscal-icon-btn danger">
                                                    <i class="fas fa-times"></i>
                                                </button>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- ════════════════════════════════════════════════════════════════════ -->
            <!-- ABA 2: MATRIZ TRIBUTÁRIA AUTOMÁTICA (NCM / LC 116 / IBS-CBS)         -->
            <!-- ════════════════════════════════════════════════════════════════════ -->
            <div class="fiscal-tab-pane <?php echo $abaInicial === 'matriz' ? 'active' : ''; ?>" id="pane-matriz">
                <div class="widget-card" style="margin-bottom: 20px;">
                    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 14px;">
                        <div>
                            <h3 style="font-size: 1.05rem; margin-bottom: 2px;">
                                <i class="fas fa-sitemap" style="color: #0d9488;"></i> Matriz Tributária Inteligente da Instituição
                            </h3>
                            <p style="font-size: 0.82rem; color: var(--text-muted, #64748b);">
                                O motor fiscal cruza automaticamente o NCM do produto ou Código LC 116 do serviço com o Regime Tributário da loja e preenche CFOP, CSOSN/CST, ICMS, ISS, PIS/COFINS e IBS/CBS no checkout sem intervenção manual.
                            </p>
                        </div>
                        <button type="button" onclick="abrirModalRegraMatriz()" class="btn btn-primary" style="background: #0d9488; border-color: #0d9488; border-radius: 8px; padding: 8px 14px; font-weight: 700; font-size: 0.84rem;">
                            <i class="fas fa-plus"></i> Nova Regra Tributária
                        </button>
                    </div>

                    <div style="overflow-x: auto;">
                        <table class="fiscal-table">
                            <thead>
                                <tr>
                                    <th>Prioridade</th>
                                    <th>Regra / Categoria</th>
                                    <th>Tipo</th>
                                    <th>Critério (NCM / LC 116)</th>
                                    <th>CFOP</th>
                                    <th>CSOSN / CST</th>
                                    <th>PIS/COFINS</th>
                                    <th>ICMS / ISS</th>
                                    <th>IBS / CBS (Reforma)</th>
                                    <th>Ações</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($regrasMatriz as $rm): ?>
                                    <tr>
                                        <td><strong>P<?php echo (int)$rm['prioridade']; ?></strong></td>
                                        <td><strong><?php echo htmlspecialchars($rm['nome_regra']); ?></strong></td>
                                        <td>
                                            <span class="f-badge <?php echo $rm['tipo_aplicacao'] === 'servico' ? 'nfse' : 'nfce'; ?>">
                                                <?php echo $rm['tipo_aplicacao'] === 'servico' ? '🩺 Serviço (NFS-e)' : '📦 Mercadoria (NFC-e/NF-e)'; ?>
                                            </span>
                                        </td>
                                        <td style="font-family: monospace; font-weight: 700;">
                                            <?php echo $rm['tipo_aplicacao'] === 'servico' ? ('LC 116: ' . htmlspecialchars($rm['codigo_servico_lc116'] ?? '*')) : ('NCM: ' . htmlspecialchars($rm['ncm_prefixo'] ?? '*')); ?>
                                        </td>
                                        <td><code><?php echo htmlspecialchars($rm['cfop']); ?></code></td>
                                        <td><code><?php echo htmlspecialchars($rm['csosn_cst']); ?></code></td>
                                        <td>CST <?php echo htmlspecialchars($rm['cst_pis_cofins']); ?> (<?php echo number_format((float)$rm['aliquota_pis'] + (float)$rm['aliquota_cofins'], 2, ',', '.'); ?>%)</td>
                                        <td>
                                            <?php if ($rm['tipo_aplicacao'] === 'servico'): ?>
                                                ISS: <strong><?php echo number_format((float)$rm['aliquota_iss'], 2, ',', '.'); ?>%</strong>
                                            <?php else: ?>
                                                ICMS: <strong><?php echo number_format((float)$rm['aliquota_icms'], 2, ',', '.'); ?>%</strong>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            IBS: <?php echo number_format((float)$rm['aliquota_ibs'], 2, ',', '.'); ?>% &bull;
                                            CBS: <?php echo number_format((float)$rm['aliquota_cbs'], 2, ',', '.'); ?>%
                                        </td>
                                        <td style="white-space: nowrap;">
                                            <button type="button" onclick='abrirModalRegraMatriz(<?php echo htmlspecialchars(json_encode($rm), ENT_QUOTES, "UTF-8"); ?>)' class="fiscal-icon-btn">
                                                <i class="fas fa-edit"></i>
                                            </button>
                                            <button type="button" onclick="excluirRegraMatriz(<?php echo (int)$rm['id']; ?>)" class="fiscal-icon-btn danger">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- SIMULADOR AO VIVO DE ENQUADRAMENTO AUTOMÁTICO -->
                <div class="widget-card">
                    <h4 style="font-size: 0.98rem; margin-bottom: 10px; display: flex; align-items: center; gap: 8px;">
                        <i class="fas fa-vial" style="color: #8b5cf6;"></i> Simulador de Enquadramento Automático no Checkout
                    </h4>
                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 12px; align-items: end;">
                        <div>
                            <label style="font-size: 0.78rem; font-weight: 600;">Tipo de Item</label>
                            <select id="sim-tipo" class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;">
                                <option value="produto">Mercadoria (NCM)</option>
                                <option value="servico">Serviço (LC 116)</option>
                            </select>
                        </div>
                        <div>
                            <label style="font-size: 0.78rem; font-weight: 600;">NCM ou Código LC 116</label>
                            <input type="text" id="sim-codigo" value="30049099" class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;">
                        </div>
                        <div>
                            <label style="font-size: 0.78rem; font-weight: 600;">Valor do Item (R$)</label>
                            <input type="number" id="sim-valor" value="250.00" step="10" class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;">
                        </div>
                        <div>
                            <label style="font-size: 0.78rem; font-weight: 600;">UF Destino</label>
                            <input type="text" id="sim-uf" value="<?php echo htmlspecialchars($cfgFiscal['uf'] ?? 'SP'); ?>" maxlength="2" class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;">
                        </div>
                        <div>
                            <button type="button" onclick="executarSimulacaoMatriz()" class="btn btn-primary" style="width:100%;background:#8b5cf6;border-color:#8b5cf6;padding:9px;border-radius:8px;font-weight:700;">
                                <i class="fas fa-play"></i> Simular Cálculo
                            </button>
                        </div>
                    </div>
                    <div id="box-resultado-simulacao" style="display: none; margin-top: 14px; padding: 12px 16px; background: rgba(139, 92, 246, 0.08); border: 1px solid rgba(139, 92, 246, 0.3); border-radius: 10px; font-size: 0.84rem;"></div>
                </div>
            </div>

            <!-- ════════════════════════════════════════════════════════════════════ -->
            <!-- ABA 3: MONITOR DFe SEFAZ, IMPORTAÇÃO XML & CONTAS A PAGAR            -->
            <!-- ════════════════════════════════════════════════════════════════════ -->
            <div class="fiscal-tab-pane <?php echo $abaInicial === 'dfe' ? 'active' : ''; ?>" id="pane-dfe">

                <!-- IMPORTADOR DE XML DE COMPRA COM CONVERSÃO DE FARDO/CAIXA -->
                <div class="widget-card" style="margin-bottom: 20px;">
                    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 12px;">
                        <div>
                            <h3 style="font-size: 1.02rem; margin-bottom: 2px;">
                                <i class="fas fa-file-import" style="color: #0d9488;"></i> Importar XML de Compra (NF-e Fornecedor) com Conversão de Unidades
                            </h3>
                            <p style="font-size: 0.82rem; color: var(--text-muted, #64748b);">
                                Converte automaticamente fardos ou caixas fechadas (ex: <code>1 FD = 12 UN</code>) em unidades fracionadas no estoque, registra créditos tributários e alimenta o Contas a Pagar.
                            </p>
                        </div>
                        <button type="button" onclick="preencherXmlExemploFornecedor()" class="fiscal-btn-ghost">
                            <i class="fas fa-magic"></i> Carregar XML Exemplo (Distribuidora Pet)
                        </button>
                    </div>

                    <form id="form-importar-xml-compra" enctype="multipart/form-data">
                        <div style="display: grid; grid-template-columns: 1fr 1.6fr; gap: 14px; align-items: start;">
                            <div>
                                <label style="font-size: 0.8rem; font-weight: 600; display: block; margin-bottom: 4px;">Arquivo .XML da NF-e:</label>
                                <input type="file" name="xml_arquivo" accept=".xml,text/xml,application/xml" class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;margin-bottom:10px;">
                                <label style="display: flex; align-items: center; gap: 6px; font-size: 0.82rem; font-weight: 600; cursor: pointer; margin-bottom: 12px;">
                                    <input type="checkbox" name="auto_conciliar" value="1" checked>
                                    Já converter unidades no estoque e lançar no Contas a Pagar
                                </label>
                                <button type="submit" class="btn btn-primary" style="width:100%;background:#0d9488;border-color:#0d9488;padding:10px;border-radius:8px;font-weight:700;">
                                    <i class="fas fa-upload"></i> Processar & Conciliar XML de Entrada
                                </button>
                            </div>
                            <div>
                                <label style="font-size: 0.8rem; font-weight: 600; display: block; margin-bottom: 4px;">Ou cole o conteúdo XML da NF-e abaixo:</label>
                                <textarea name="xml_conteudo" id="textarea-xml-compra" rows="4" placeholder="Cole aqui o XML <nfeProc> da nota fiscal do distribuidor..." style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;font-family:monospace;font-size:0.76rem;"></textarea>
                            </div>
                        </div>
                    </form>
                </div>

                <!-- TABELA DO MONITOR DFe (MANIFESTAÇÃO DO DESTINATÁRIO) -->
                <div class="widget-card" style="margin-bottom: 20px;">
                    <h3 style="font-size: 1.02rem; margin-bottom: 12px;">
                        <i class="fas fa-satellite-dish" style="color: #2563eb;"></i> Monitor Automático DFe SEFAZ (NF-es Emitidas contra o CNPJ da Unidade)
                    </h3>
                    <div style="overflow-x: auto;">
                        <table class="fiscal-table">
                            <thead>
                                <tr>
                                    <th>Emissão / NSU</th>
                                    <th>NF-e / Fornecedor</th>
                                    <th>Conversão de Unidades (Compra &rarr; Estoque)</th>
                                    <th>Valor Total</th>
                                    <th>Créditos (ICMS / PIS-COFINS / IBS-CBS)</th>
                                    <th>Manifestação Destinatário</th>
                                    <th>Estoque & Financeiro</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($entradasDfe as $dfe):
                                    $itensDfe = json_decode((string)$dfe['itens_json'], true) ?: [];
                                ?>
                                    <tr>
                                        <td>
                                            <?php echo date('d/m/Y', strtotime($dfe['data_emissao'])); ?>
                                            <div style="font-size: 0.7rem; color: #64748b; font-family: monospace;">NSU: <?php echo htmlspecialchars($dfe['nsu']); ?></div>
                                        </td>
                                        <td>
                                            <strong>NF-e #<?php echo (int)$dfe['numero_nfe']; ?> — <?php echo htmlspecialchars($dfe['fornecedor_nome']); ?></strong>
                                            <div style="font-size: 0.73rem; color: #64748b;">CNPJ: <?php echo htmlspecialchars($dfe['fornecedor_cnpj']); ?> &bull; Chave: <?php echo htmlspecialchars(substr($dfe['chave_acesso'], 0, 16) . '...'); ?></div>
                                        </td>
                                        <td style="font-size: 0.78rem;">
                                            <?php foreach ($itensDfe as $itD): ?>
                                                <div>
                                                    • <strong><?php echo (float)$itD['qtd_xml'] . ' ' . htmlspecialchars($itD['unidade_xml']); ?></strong>
                                                    <?php echo htmlspecialchars($itD['nome']); ?>
                                                    &rarr; <span style="color:#0d9488;font-weight:700;">+<?php echo (int)$itD['qtd_estoque_convertida']; ?> un.</span>
                                                    <small style="color:#64748b;">(1 <?php echo htmlspecialchars($itD['unidade_xml']); ?> = <?php echo (float)$itD['fator_conversao']; ?> un)</small>
                                                </div>
                                            <?php endforeach; ?>
                                        </td>
                                        <td><strong>R$ <?php echo number_format((float)$dfe['valor_total'], 2, ',', '.'); ?></strong></td>
                                        <td style="font-size: 0.76rem; color: #15803d; font-weight: 600;">
                                            +R$ <?php echo number_format((float)$dfe['credito_icms'] + (float)$dfe['credito_pis_cofins'] + (float)$dfe['credito_ibs_cbs'], 2, ',', '.'); ?>
                                        </td>
                                        <td>
                                            <select data-s2-width="195px" onchange="manifestarNotaDfe(<?php echo (int)$dfe['id']; ?>, this.value)" style="padding: 5px 8px; border-radius: 6px; border: 1px solid var(--border-color, #cbd5e1); font-size: 0.78rem; font-weight: 600;">
                                                <option value="sem_manifestacao" <?php echo $dfe['status_manifestacao'] === 'sem_manifestacao' ? 'selected' : ''; ?>>⏳ Sem Manifestação</option>
                                                <option value="ciencia_operacao" <?php echo $dfe['status_manifestacao'] === 'ciencia_operacao' ? 'selected' : ''; ?>>👁️ Ciência da Operação</option>
                                                <option value="confirmada" <?php echo $dfe['status_manifestacao'] === 'confirmada' ? 'selected' : ''; ?>>✅ Operação Confirmada</option>
                                                <option value="desconhecida" <?php echo $dfe['status_manifestacao'] === 'desconhecida' ? 'selected' : ''; ?>>❓ Operação Desconhecida</option>
                                                <option value="nao_realizada" <?php echo $dfe['status_manifestacao'] === 'nao_realizada' ? 'selected' : ''; ?>>🚫 Operação Não Realizada</option>
                                            </select>
                                        </td>
                                        <td>
                                            <?php if ((int)$dfe['estoque_conciliado'] === 1): ?>
                                                <span class="f-badge autorizada"><i class="fas fa-check"></i> Estoque & Contas OK</span>
                                            <?php else: ?>
                                                <button type="button" onclick="conciliarNotaDfe(<?php echo (int)$dfe['id']; ?>)" class="btn btn-sm" style="background:#0d9488;color:#fff;border:none;padding:6px 10px;border-radius:6px;font-weight:700;font-size:0.76rem;cursor:pointer;">
                                                    <i class="fas fa-boxes"></i> Conciliar Entrada
                                                </button>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- CONTAS A PAGAR GERADAS PELAS NF-ES DE COMPRA -->
                <div class="widget-card">
                    <h3 style="font-size: 1.02rem; margin-bottom: 12px;">
                        <i class="fas fa-money-check-alt" style="color: #e11d48;"></i> Contas a Pagar Geradas na Entrada Fiscal
                    </h3>
                    <div style="overflow-x: auto;">
                        <table class="fiscal-table">
                            <thead>
                                <tr>
                                    <th>Vencimento</th>
                                    <th>Documento</th>
                                    <th>Fornecedor / Descrição</th>
                                    <th>Valor do Título</th>
                                    <th>Crédito Tributário</th>
                                    <th>Status</th>
                                    <th>Ação</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($contasPagar as $cp): ?>
                                    <tr>
                                        <td><strong><?php echo date('d/m/Y', strtotime($cp['data_vencimento'])); ?></strong></td>
                                        <td><code><?php echo htmlspecialchars($cp['numero_documento'] ?: '-'); ?></code></td>
                                        <td>
                                            <strong><?php echo htmlspecialchars($cp['fornecedor_nome']); ?></strong>
                                            <div style="font-size: 0.75rem; color: #64748b;"><?php echo htmlspecialchars($cp['descricao']); ?></div>
                                        </td>
                                        <td><strong>R$ <?php echo number_format((float)$cp['valor'], 2, ',', '.'); ?></strong></td>
                                        <td style="color:#16a34a;font-weight:600;">R$ <?php echo number_format((float)$cp['credito_tributario_estimado'], 2, ',', '.'); ?></td>
                                        <td>
                                            <span class="f-badge <?php echo $cp['status'] === 'pago' ? 'autorizada' : 'contingencia_offline'; ?>">
                                                <?php echo strtoupper($cp['status']); ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php if ($cp['status'] === 'pendente'): ?>
                                                <button type="button" onclick="baixarContaFiscal(<?php echo (int)$cp['id']; ?>)" style="background:#16a34a;color:#fff;border:none;padding:5px 10px;border-radius:6px;font-weight:700;font-size:0.75rem;cursor:pointer;">
                                                    <i class="fas fa-check"></i> Marcar Pago
                                                </button>
                                            <?php else: ?>
                                                <small style="color:#64748b;">Pago em <?php echo !empty($cp['data_pagamento']) ? date('d/m/Y', strtotime($cp['data_pagamento'])) : '-'; ?></small>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- ════════════════════════════════════════════════════════════════════ -->
            <!-- ABA 4: PORTAL DO CONTADOR, VALIDADOR PRÉ-SPED & AUDITORIA IMUTÁVEL   -->
            <!-- ════════════════════════════════════════════════════════════════════ -->
            <div class="fiscal-tab-pane <?php echo $abaInicial === 'contador' ? 'active' : ''; ?>" id="pane-contador">

                <div class="widget-card" style="margin-bottom: 20px; border-left: 5px solid #0d9488;">
                    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 14px;">
                        <div>
                            <h3 style="font-size: 1.08rem; margin-bottom: 4px;">
                                <i class="fas fa-file-archive" style="color: #0d9488;"></i> Fechamento Contábil & Pacote Mensal do Contador (<?php echo htmlspecialchars($competencia); ?>)
                            </h3>
                            <p style="font-size: 0.84rem; color: var(--text-muted, #64748b);">
                                Exporta em um único arquivo <code>.ZIP</code> todos os XMLs autorizados (NFC-e, NF-e, NFS-e), cancelados, inutilizados, XMLs de entrada DFe, livro de saídas/entradas em CSV e a trilha de auditoria imutável assinada com SHA-256.
                            </p>
                        </div>
                        <a href="api_fiscal.php?acao=exportar_pacote_contador&competencia=<?php echo urlencode($competencia); ?>" class="btn btn-primary" style="background: #0d9488; border-color: #0d9488; padding: 12px 20px; border-radius: 10px; font-weight: 800; text-decoration: none; color: #fff; display: inline-flex; align-items: center; gap: 8px;">
                            <i class="fas fa-cloud-download-alt"></i> Baixar Pacote Mensal Completo (.ZIP)
                        </a>
                    </div>
                </div>

                <!-- VALIDADOR DE INCONSISTÊNCIAS PRÉ-SPED -->
                <div class="widget-card" style="margin-bottom: 20px;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
                        <h3 style="font-size: 1.02rem; margin: 0;">
                            <i class="fas fa-clipboard-check" style="color: #3b82f6;"></i> Diagnóstico de Conformidade Pré-SPED & Integridade SHA-256
                        </h3>
                        <span class="f-badge <?php echo $validacaoPreSped['auditoria']['integro'] ? 'autorizada' : 'rejeitada'; ?>">
                            <i class="fas fa-link"></i> Cadeia SHA-256: <?php echo $validacaoPreSped['auditoria']['integro'] ? '100% ÍNTEGRA (' . (int)$validacaoPreSped['auditoria']['total_eventos'] . ' blocos)' : 'VIOLAÇÃO DETECTADA'; ?>
                        </span>
                    </div>

                    <?php if (empty($validacaoPreSped['inconsistencias']) && empty($validacaoPreSped['avisos'])): ?>
                        <div style="padding: 16px; background: rgba(16, 185, 129, 0.1); border: 1px solid rgba(16, 185, 129, 0.35); border-radius: 10px; color: #10b981; font-weight: 600;">
                            ✅ Nenhuma inconsistência pré-SPED encontrada na competência <?php echo htmlspecialchars($competencia); ?>. Escrituração pronta para fechamento!
                        </div>
                    <?php else: ?>
                        <?php foreach (array_merge($validacaoPreSped['inconsistencias'], $validacaoPreSped['avisos']) as $itemSped): ?>
                            <div class="pendencia-row-card <?php echo $itemSped['severidade'] === 'critica' ? 'rejeitada' : 'contingencia_offline'; ?>" style="display:block;">
                                <div class="pendencia-alerta-msg" style="font-weight: 700; font-size: 0.86rem;">
                                    [<?php echo htmlspecialchars($itemSped['codigo']); ?>] <?php echo htmlspecialchars($itemSped['titulo']); ?>
                                </div>
                                <div class="fiscal-subtext" style="margin-top: 3px;">
                                    Recomendação: <?php echo htmlspecialchars($itemSped['acao']); ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>

                <!-- TRILHA DE AUDITORIA IMUTÁVEL (RBAC) -->
                <div class="widget-card">
                    <h3 style="font-size: 1.02rem; margin-bottom: 12px;">
                        <i class="fas fa-fingerprint" style="color: #8b5cf6;"></i> Trilha de Auditoria Imutável (Cancelamentos, Alíquotas e Operações Fiscais)
                    </h3>
                    <div style="overflow-x: auto;">
                        <table class="fiscal-table">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Data/Hora</th>
                                    <th>Usuário / Cargo (RBAC)</th>
                                    <th>Ação Auditada</th>
                                    <th>Resumo / Detalhes</th>
                                    <th>Hash SHA-256 Encadeado</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($trilhaAuditoria as $aud): ?>
                                    <tr>
                                        <td>#<?php echo (int)$aud['id']; ?></td>
                                        <td><?php echo date('d/m/Y H:i:s', strtotime($aud['criado_em'])); ?></td>
                                        <td>
                                            <strong><?php echo htmlspecialchars($aud['usuario_nome']); ?></strong>
                                            <span class="f-badge nfce" style="font-size: 0.68rem;"><?php echo htmlspecialchars($aud['usuario_cargo']); ?></span>
                                        </td>
                                        <td><code><?php echo htmlspecialchars($aud['acao']); ?></code></td>
                                        <td style="font-size: 0.76rem; color: #475569; max-width: 340px; word-break: break-word;">
                                            <?php echo htmlspecialchars((string)$aud['detalhes_json']); ?>
                                        </td>
                                        <td style="font-family: monospace; font-size: 0.72rem; color: #0d9488;" title="Hash Anterior: <?php echo htmlspecialchars($aud['hash_anterior']); ?>">
                                            <?php echo htmlspecialchars(substr($aud['hash_integridade'], 0, 20) . '...'); ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- ════════════════════════════════════════════════════════════════════ -->
            <!-- ABA 5: CONFIGURAÇÕES FISCAIS DA UNIDADE & CERTIFICADO DIGITAL A1     -->
            <!-- ════════════════════════════════════════════════════════════════════ -->
            <?php if ($usuarioCargo !== 'Contador'): ?>
                <div class="fiscal-tab-pane <?php echo $abaInicial === 'config' ? 'active' : ''; ?>" id="pane-config">
                    <div class="widget-card">
                        <h3 style="font-size: 1.05rem; margin-bottom: 14px;">
                            <i class="fas fa-sliders-h" style="color: #0d9488;"></i> Configuração Fiscal da Unidade, Séries & Certificado Digital A1
                        </h3>

                        <form id="form-config-fiscal" enctype="multipart/form-data">
                            <input type="hidden" name="acao" value="salvar_config_fiscal">
                            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 14px; margin-bottom: 14px;">
                                <div>
                                    <label style="font-size: 0.8rem; font-weight: 600;">Razão Social da Filial</label>
                                    <input type="text" name="razao_social" value="<?php echo htmlspecialchars($cfgFiscal['razao_social']); ?>" class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;">
                                </div>
                                <div>
                                    <label style="font-size: 0.8rem; font-weight: 600;">CNPJ da Unidade</label>
                                    <input type="text" name="cnpj" value="<?php echo htmlspecialchars($cfgFiscal['cnpj']); ?>" class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;">
                                </div>
                                <div>
                                    <label style="font-size: 0.8rem; font-weight: 600;">Inscrição Estadual (IE)</label>
                                    <input type="text" name="inscricao_estadual" value="<?php echo htmlspecialchars($cfgFiscal['inscricao_estadual'] ?? ''); ?>" class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;">
                                </div>
                                <div>
                                    <label style="font-size: 0.8rem; font-weight: 600;">Inscrição Municipal (CCM/IM)</label>
                                    <input type="text" name="inscricao_municipal" value="<?php echo htmlspecialchars($cfgFiscal['inscricao_municipal'] ?? ''); ?>" class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;">
                                </div>
                            </div>

                            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 14px; margin-bottom: 14px;">
                                <div>
                                    <label style="font-size: 0.8rem; font-weight: 600;">Regime Tributário</label>
                                    <select name="regime_tributario" class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;">
                                        <option value="simples_nacional" <?php echo $cfgFiscal['regime_tributario'] === 'simples_nacional' ? 'selected' : ''; ?>>Simples Nacional (CRT 1)</option>
                                        <option value="lucro_presumido" <?php echo $cfgFiscal['regime_tributario'] === 'lucro_presumido' ? 'selected' : ''; ?>>Lucro Presumido (CRT 3)</option>
                                        <option value="lucro_real" <?php echo $cfgFiscal['regime_tributario'] === 'lucro_real' ? 'selected' : ''; ?>>Lucro Real (CRT 3)</option>
                                    </select>
                                </div>
                                <div>
                                    <label style="font-size: 0.8rem; font-weight: 600;">Ambiente SEFAZ (NFC-e / NF-e)</label>
                                    <select name="ambiente_sefaz" class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;">
                                        <option value="homologacao" <?php echo $cfgFiscal['ambiente_sefaz'] === 'homologacao' ? 'selected' : ''; ?>>Homologação (Testes)</option>
                                        <option value="producao" <?php echo $cfgFiscal['ambiente_sefaz'] === 'producao' ? 'selected' : ''; ?>>Produção (Validade Jurídica)</option>
                                    </select>
                                </div>
                                <div>
                                    <label style="font-size: 0.8rem; font-weight: 600;">Validade Certificado Digital A1</label>
                                    <input type="date" name="certificado_a1_validade" value="<?php echo htmlspecialchars($cfgFiscal['certificado_a1_validade'] ?? ''); ?>" class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;">
                                </div>
                                <div>
                                    <label style="font-size: 0.8rem; font-weight: 600;">Subir Novo Certificado A1 (.PFX)</label>
                                    <input type="file" name="certificado_pfx" accept=".pfx,.p12" class="form-control" style="width:100%;padding:7px;border:1px solid #cbd5e1;border-radius:8px;">
                                </div>
                            </div>

                            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 14px; margin-bottom: 14px;">
                                <div>
                                    <label style="font-size: 0.8rem; font-weight: 600;">Série NFC-e</label>
                                    <input type="number" name="serie_nfce" value="<?php echo (int)$cfgFiscal['serie_nfce']; ?>" class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;">
                                </div>
                                <div>
                                    <label style="font-size: 0.8rem; font-weight: 600;">Série NF-e</label>
                                    <input type="number" name="serie_nfe" value="<?php echo (int)$cfgFiscal['serie_nfe']; ?>" class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;">
                                </div>
                                <div>
                                    <label style="font-size: 0.8rem; font-weight: 600;">Série NFS-e (RPS)</label>
                                    <input type="text" name="serie_nfse" value="<?php echo htmlspecialchars($cfgFiscal['serie_nfse']); ?>" class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;">
                                </div>
                                <div>
                                    <label style="font-size: 0.8rem; font-weight: 600;">Alíquota Simples DAS (%)</label>
                                    <input type="number" step="0.01" name="aliquota_simples_das" value="<?php echo htmlspecialchars($cfgFiscal['aliquota_simples_das']); ?>" class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;">
                                </div>
                                <div>
                                    <label style="font-size: 0.8rem; font-weight: 600;">Alíquota IBS Padrão (%)</label>
                                    <input type="number" step="0.01" name="aliquota_ibs_padrao" value="<?php echo htmlspecialchars($cfgFiscal['aliquota_ibs_padrao']); ?>" class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;">
                                </div>
                                <div>
                                    <label style="font-size: 0.8rem; font-weight: 600;">Alíquota CBS Padrão (%)</label>
                                    <input type="number" step="0.01" name="aliquota_cbs_padrao" value="<?php echo htmlspecialchars($cfgFiscal['aliquota_cbs_padrao']); ?>" class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;">
                                </div>
                            </div>

                            <!-- Configuração de Impressora Térmica do PDV (Impressão Direta Silenciosa) -->
                            <div style="border-top: 1px dashed var(--border-color, #cbd5e1); padding-top: 14px; margin-bottom: 14px;">
                                <h4 style="font-size: 0.92rem; margin: 0 0 10px 0; display: flex; align-items: center; gap: 8px; color: var(--text-dark, #0f172a);">
                                    <i class="fas fa-print" style="color: #0d9488;"></i> Impressora Térmica Padrão do PDV (Impressão Direta de Nota Fiscal)
                                </h4>
                                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 14px;">
                                    <div>
                                        <label style="font-size: 0.8rem; font-weight: 600;">Impressora Configurada no Caixa</label>
                                        <select name="impressora_nome" class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;">
                                            <?php
                                            $impAtualNome = $cfgFiscal['impressora_nome'] ?? 'EPSON TM-T20X Receipt (Térmica 80mm)';
                                            foreach (fiscalListarImpressorasSistema() as $impOpt):
                                            ?>
                                                <option value="<?php echo htmlspecialchars($impOpt['nome']); ?>" <?php echo $impAtualNome === $impOpt['nome'] ? 'selected' : ''; ?>>
                                                    <?php echo htmlspecialchars($impOpt['nome']); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div>
                                        <label style="font-size: 0.8rem; font-weight: 600;">Porta / Compartilhamento Spooler</label>
                                        <input type="text" name="impressora_caminho" value="<?php echo htmlspecialchars($cfgFiscal['impressora_caminho'] ?? '\\\\localhost\\EPSON_TMT20X'); ?>" class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;">
                                    </div>
                                    <div>
                                        <label style="font-size: 0.8rem; font-weight: 600;">Largura da Bobina Térmica</label>
                                        <select name="impressora_largura_mm" class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;">
                                            <option value="80" <?php echo ((int)($cfgFiscal['impressora_largura_mm'] ?? 80) === 80) ? 'selected' : ''; ?>>80mm (Padrão NFC-e / 48 col)</option>
                                            <option value="58" <?php echo ((int)($cfgFiscal['impressora_largura_mm'] ?? 80) === 58) ? 'selected' : ''; ?>>58mm (Compacta / 32 col)</option>
                                        </select>
                                    </div>
                                </div>
                            </div>

                            <div style="display: flex; gap: 20px; flex-wrap: wrap; margin-bottom: 16px;">
                                <label style="display: flex; align-items: center; gap: 8px; font-size: 0.85rem; font-weight: 600; cursor: pointer;">
                                    <input type="checkbox" name="emitir_automatico_pdv" value="1" <?php echo !empty($cfgFiscal['emitir_automatico_pdv']) ? 'checked' : ''; ?>>
                                    Desmembrar e emitir automaticamente NFC-e + NFS-e no fechamento do PDV
                                </label>
                                <label style="display: flex; align-items: center; gap: 8px; font-size: 0.85rem; font-weight: 600; color: #0d9488; cursor: pointer;">
                                    <input type="checkbox" name="impressora_auto_venda" value="1" <?php echo !empty($cfgFiscal['impressora_auto_venda']) ? 'checked' : ''; ?>>
                                    Imprimir Nota Fiscal automaticamente na impressora térmica ao finalizar venda
                                </label>
                                <label style="display: flex; align-items: center; gap: 8px; font-size: 0.85rem; font-weight: 600; color: #d97706; cursor: pointer;">
                                    <input type="checkbox" name="modo_contingencia_ativo" value="1" <?php echo !empty($cfgFiscal['modo_contingencia_ativo']) ? 'checked' : ''; ?>>
                                    Forçar Modo de Contingência Offline SEFAZ (tpEmis = 9)
                                </label>
                            </div>

                            <button type="submit" class="btn btn-primary" style="background:#0d9488;border-color:#0d9488;padding:10px 20px;border-radius:8px;font-weight:700;">
                                <i class="fas fa-save"></i> Salvar Configurações Fiscais & Certificado
                            </button>
                        </form>
                    </div>
                </div>
            <?php endif; ?>

        </main>
    </div>
</div>

<!-- MODAL: INSPEÇÃO DE DOCUMENTO FISCAL & XML -->
<div class="modal-overlay" id="modal-detalhe-fiscal" style="display: none; align-items: center; justify-content: center; position: fixed; inset: 0; background: rgba(15, 23, 42, 0.75); z-index: 9999;">
    <div class="modal-content" style="background: var(--bg-widget, #ffffff); color: var(--text-dark, #0f172a); border: 1px solid var(--border-color, #e2e8f0); border-radius: 16px; width: 95%; max-width: 760px; max-height: 88vh; overflow-y: auto; padding: 22px;">
        <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid var(--border-color, #e2e8f0); padding-bottom: 10px; margin-bottom: 14px;">
            <h3 id="modal-det-titulo" style="margin: 0; font-size: 1.05rem;">Detalhes do Documento Fiscal</h3>
            <button type="button" onclick="document.getElementById('modal-detalhe-fiscal').style.display='none'" style="background:none;border:none;color:var(--text-muted);font-size:1.4rem;cursor:pointer;">&times;</button>
        </div>
        <div id="modal-det-corpo" style="font-size: 0.84rem;"></div>
    </div>
</div>

<!-- MODAL: NOVA / EDITAR REGRA DA MATRIZ TRIBUTÁRIA -->
<div class="modal-overlay" id="modal-regra-matriz" style="display: none; align-items: center; justify-content: center; position: fixed; inset: 0; background: rgba(15, 23, 42, 0.75); z-index: 9999;">
    <div class="modal-content" style="background: var(--bg-widget, #ffffff); color: var(--text-dark, #0f172a); border: 1px solid var(--border-color, #e2e8f0); border-radius: 16px; width: 95%; max-width: 620px; padding: 22px;">
        <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid var(--border-color, #e2e8f0); padding-bottom: 10px; margin-bottom: 14px;">
            <h3 id="modal-matriz-titulo" style="margin: 0; font-size: 1.05rem;">Regra da Matriz Tributária</h3>
            <button type="button" onclick="document.getElementById('modal-regra-matriz').style.display='none'" style="background:none;border:none;color:var(--text-muted);font-size:1.4rem;cursor:pointer;">&times;</button>
        </div>
        <form id="form-regra-matriz">
            <input type="hidden" name="acao" value="salvar_regra_matriz">
            <input type="hidden" name="id" id="mat-id" value="0">
            <div style="display: grid; grid-template-columns: 2fr 1fr; gap: 10px; margin-bottom: 10px;">
                <div>
                    <label style="font-size: 0.78rem; font-weight: 600;">Nome da Regra *</label>
                    <input type="text" name="nome_regra" id="mat-nome" required class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;">
                </div>
                <div>
                    <label style="font-size: 0.78rem; font-weight: 600;">Prioridade</label>
                    <input type="number" name="prioridade" id="mat-prioridade" value="10" class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;">
                </div>
            </div>
            <div style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 10px; margin-bottom: 10px;">
                <div>
                    <label style="font-size: 0.78rem; font-weight: 600;">Aplicação</label>
                    <select name="tipo_aplicacao" id="mat-tipo" class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;">
                        <option value="produto">Mercadoria (NFC-e / NF-e)</option>
                        <option value="servico">Serviço (NFS-e)</option>
                    </select>
                </div>
                <div>
                    <label style="font-size: 0.78rem; font-weight: 600;">Prefixo NCM (Mercadoria)</label>
                    <input type="text" name="ncm_prefixo" id="mat-ncm" placeholder="Ex: 2309 ou *" class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;">
                </div>
                <div>
                    <label style="font-size: 0.78rem; font-weight: 600;">Código LC 116 (Serviço)</label>
                    <input type="text" name="codigo_servico_lc116" id="mat-lc116" placeholder="Ex: 05.01 ou 05.08" class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;">
                </div>
            </div>
            <div style="display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; margin-bottom: 10px;">
                <div>
                    <label style="font-size: 0.78rem; font-weight: 600;">CFOP</label>
                    <input type="text" name="cfop" id="mat-cfop" value="5102" class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;">
                </div>
                <div>
                    <label style="font-size: 0.78rem; font-weight: 600;">CSOSN / CST</label>
                    <input type="text" name="csosn_cst" id="mat-csosn" value="102" class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;">
                </div>
                <div>
                    <label style="font-size: 0.78rem; font-weight: 600;">CST PIS/COFINS</label>
                    <input type="text" name="cst_pis_cofins" id="mat-cst-pis" value="04" class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;">
                </div>
                <div>
                    <label style="font-size: 0.78rem; font-weight: 600;">ICMS (%)</label>
                    <input type="number" step="0.01" name="aliquota_icms" id="mat-icms" value="0.00" class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;">
                </div>
            </div>
            <div style="display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; margin-bottom: 16px;">
                <div>
                    <label style="font-size: 0.78rem; font-weight: 600;">ISS (%)</label>
                    <input type="number" step="0.01" name="aliquota_iss" id="mat-iss" value="2.00" class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;">
                </div>
                <div>
                    <label style="font-size: 0.78rem; font-weight: 600;">PIS (%)</label>
                    <input type="number" step="0.01" name="aliquota_pis" id="mat-pis" value="0.65" class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;">
                </div>
                <div>
                    <label style="font-size: 0.78rem; font-weight: 600;">IBS Reforma (%)</label>
                    <input type="number" step="0.01" name="aliquota_ibs" id="mat-ibs" value="0.90" class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;">
                </div>
                <div>
                    <label style="font-size: 0.78rem; font-weight: 600;">CBS Reforma (%)</label>
                    <input type="number" step="0.01" name="aliquota_cbs" id="mat-cbs" value="0.10" class="form-control" style="width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;">
                </div>
            </div>
            <div style="display: flex; justify-content: flex-end; gap: 10px;">
                <button type="button" onclick="document.getElementById('modal-regra-matriz').style.display='none'" class="btn btn-secondary" style="padding:8px 16px;border-radius:8px;">Cancelar</button>
                <button type="submit" class="btn btn-primary" style="background:#0d9488;border-color:#0d9488;padding:8px 18px;border-radius:8px;font-weight:700;">Salvar Regra Auditada</button>
            </div>
        </form>
    </div>
</div>

<script>
// Alterna a filial/unidade ativa no Cockpit Fiscal preservando aba e competência
function alternarUnidadeFiscal(unidadeId) {
    const url = new URL(window.location.href);
    url.searchParams.set('unidade_id', String(unidadeId));
    const activeBtn = document.querySelector('.fiscal-tab-btn.active');
    if (activeBtn && activeBtn.getAttribute('data-tab')) {
        url.searchParams.set('tab', activeBtn.getAttribute('data-tab'));
    }
    window.location.href = url.toString();
}

// Alternância de abas do Cockpit Fiscal
document.querySelectorAll('.fiscal-tab-btn').forEach(btn => {
    btn.addEventListener('click', function() {
        const target = this.getAttribute('data-tab');
        document.querySelectorAll('.fiscal-tab-btn').forEach(b => b.classList.remove('active'));
        document.querySelectorAll('.fiscal-tab-pane').forEach(p => p.classList.remove('active'));
        this.classList.add('active');
        const pane = document.getElementById('pane-' + target);
        if (pane) pane.classList.add('active');
        const inpTab = document.getElementById('input-hidden-tab-comp');
        if (inpTab) inpTab.value = target;
    });
});

function filtrarTabelaDocumentos() {
    const mod = document.getElementById('filtro-fiscal-modelo').value;
    const st = document.getElementById('filtro-fiscal-status').value;
    document.querySelectorAll('.doc-fiscal-row').forEach(tr => {
        const okMod = !mod || tr.getAttribute('data-modelo') === mod;
        const okSt = !st || tr.getAttribute('data-status') === st;
        tr.style.display = (okMod && okSt) ? '' : 'none';
    });
}

function corrigirERetransmitir(docId, campo, entidadeId) {
    const inp = document.getElementById('input-corr-' + docId);
    const novoValor = inp ? inp.value.trim() : '';
    fetch('api_fiscal.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({
            acao: 'corrigir_e_retransmitir',
            documento_id: docId,
            campo_correcao: campo,
            entidade_id: entidadeId,
            novo_valor: novoValor
        })
    })
    .then(r => r.json())
    .then(res => {
        alert(res.message);
        if (res.success) location.reload();
    });
}

function retransmitirDocIndividual(docId) {
    fetch('api_fiscal.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({ acao: 'retransmitir_documento', documento_id: docId })
    })
    .then(r => r.json())
    .then(res => {
        alert(res.message);
        if (res.success) location.reload();
    });
}

function retransmitirFilaEmLote() {
    fetch('api_fiscal.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({ acao: 'retransmitir_lote' })
    })
    .then(r => r.json())
    .then(res => {
        alert(res.message);
        location.reload();
    });
}

function cancelarNotaFiscal(docId, rotulo) {
    const just = prompt('Informe a justificativa de cancelamento para ' + rotulo + ' (mínimo 15 caracteres):', 'Erro no preenchimento de dados da operação comercial');
    if (just === null) return;
    fetch('api_fiscal.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({ acao: 'cancelar_documento', documento_id: docId, justificativa: just })
    })
    .then(r => r.json())
    .then(res => {
        alert(res.message);
        if (res.success) location.reload();
    });
}

function abrirModalInutilizar() {
    const num = prompt('Qual número de NFC-e (Série 1) deseja inutilizar junto à SEFAZ?');
    if (!num) return;
    const just = prompt('Informe a justificativa da quebra de sequência (mínimo 15 caracteres):', 'Quebra de sequencia de numeracao no emissor de balcao');
    if (!just) return;
    fetch('api_fiscal.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({ acao: 'inutilizar_numeracao', modelo: 'NFCE', serie: '1', numero_nota: parseInt(num, 10), justificativa: just })
    })
    .then(r => r.json())
    .then(res => {
        alert(res.message);
        if (res.success) location.reload();
    });
}

function abrirModalDetalheFiscal(docId) {
    fetch('api_fiscal.php?acao=detalhar_documento&id=' + docId)
    .then(r => r.json())
    .then(res => {
        if (!res.success) {
            alert(res.message);
            return;
        }
        const d = res.documento;
        const itens = res.itens || [];
        document.getElementById('modal-det-titulo').textContent = `${d.modelo} #${d.numero_nota} (Série ${d.serie}) — Status: ${d.status.toUpperCase()}`;

        let rowsHtml = itens.map(it => `
            <tr>
                <td>${it.descricao}</td>
                <td><code>${it.ncm || it.codigo_servico_lc116 || '-'}</code></td>
                <td><code>${it.cfop} / ${it.csosn_cst}</code></td>
                <td>R$ ${parseFloat(it.valor_total).toFixed(2).replace('.', ',')}</td>
                <td>R$ ${(parseFloat(it.valor_ibs) + parseFloat(it.valor_cbs)).toFixed(2).replace('.', ',')}</td>
            </tr>
        `).join('');

        const xmlEscaped = String(d.xml_conteudo || '').replace(/[&<>]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;'}[c]));
        document.getElementById('modal-det-corpo').innerHTML = `
            <div style="margin-bottom:10px;">
                <strong>Chave de Acesso / Verificação:</strong> <code>${d.chave_acesso || d.codigo_verificacao_nfse || '-'}</code><br>
                <strong>Protocolo:</strong> <code>${d.protocolo_autorizacao || 'Pendente'}</code> &bull;
                <strong>Tomador:</strong> ${d.tomador_nome} (${d.tomador_documento || 'Não identificado'})
            </div>
            <table class="fiscal-table" style="margin-bottom:12px;">
                <thead>
                    <tr>
                        <th>Item</th>
                        <th>NCM / LC 116</th>
                        <th>CFOP / CSOSN</th>
                        <th>Total</th>
                        <th>IBS+CBS</th>
                    </tr>
                </thead>
                <tbody>${rowsHtml}</tbody>
            </table>
            <label style="font-weight:700;font-size:0.76rem;display:block;margin-bottom:4px;">XML Gerado (SEFAZ 4.00 / ABRASF):</label>
            <pre style="background:#0f172a;color:#e2e8f0;padding:12px;border-radius:8px;font-size:0.72rem;overflow-x:auto;max-height:240px;">${xmlEscaped}</pre>
        `;
        document.getElementById('modal-detalhe-fiscal').style.display = 'flex';
    });
}

function abrirModalRegraMatriz(dados = null) {
    document.getElementById('form-regra-matriz').reset();
    document.getElementById('mat-id').value = dados ? dados.id : '0';
    document.getElementById('mat-nome').value = dados ? dados.nome_regra : '';
    document.getElementById('mat-prioridade').value = dados ? dados.prioridade : '10';
    document.getElementById('mat-tipo').value = dados ? dados.tipo_aplicacao : 'produto';
    document.getElementById('mat-ncm').value = dados ? (dados.ncm_prefixo || '') : '2309';
    document.getElementById('mat-lc116').value = dados ? (dados.codigo_servico_lc116 || '') : '05.08';
    document.getElementById('mat-cfop').value = dados ? dados.cfop : '5102';
    document.getElementById('mat-csosn').value = dados ? dados.csosn_cst : '102';
    document.getElementById('mat-cst-pis').value = dados ? dados.cst_pis_cofins : '04';
    document.getElementById('mat-icms').value = dados ? dados.aliquota_icms : '0.00';
    document.getElementById('mat-iss').value = dados ? dados.aliquota_iss : '2.00';
    document.getElementById('mat-pis').value = dados ? dados.aliquota_pis : '0.65';
    document.getElementById('mat-ibs').value = dados ? dados.aliquota_ibs : '0.90';
    document.getElementById('mat-cbs').value = dados ? dados.aliquota_cbs : '0.10';
    document.getElementById('modal-regra-matriz').style.display = 'flex';
}

const formMatriz = document.getElementById('form-regra-matriz');
if (formMatriz) {
    formMatriz.addEventListener('submit', function(e) {
        e.preventDefault();
        const fd = new FormData(this);
        fetch('api_fiscal.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(res => {
            alert(res.message);
            if (res.success) location.reload();
        });
    });
}

function excluirRegraMatriz(id) {
    if (!confirm('Deseja excluir esta regra da Matriz Tributária?')) return;
    fetch('api_fiscal.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({ acao: 'excluir_regra_matriz', id: id })
    })
    .then(r => r.json())
    .then(res => {
        alert(res.message);
        if (res.success) location.reload();
    });
}

function executarSimulacaoMatriz() {
    const tipo = document.getElementById('sim-tipo').value;
    const cod = document.getElementById('sim-codigo').value.trim();
    const valor = document.getElementById('sim-valor').value;
    const uf = document.getElementById('sim-uf').value;

    fetch('api_fiscal.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({
            acao: 'simular_enquadramento',
            tipo: tipo,
            ncm: cod,
            codigo_servico_lc116: cod,
            valor: valor,
            uf_destino: uf
        })
    })
    .then(r => r.json())
    .then(res => {
        if (!res.success) return;
        const s = res.simulacao;
        const box = document.getElementById('box-resultado-simulacao');
        box.style.display = 'block';
        box.innerHTML = `
            <strong>🎯 Regra Aplicada Automaticamente:</strong> ${s.regra_matriz_nome}<br>
            <strong>CFOP:</strong> <code>${s.cfop}</code> &bull;
            <strong>CSOSN/CST:</strong> <code>${s.csosn_cst}</code> &bull;
            <strong>CST PIS/COFINS:</strong> <code>${s.cst_pis_cofins}</code> &bull;
            <strong>ICMS:</strong> R$ ${parseFloat(s.valor_icms).toFixed(2)} (${s.aliquota_icms}%) &bull;
            <strong>ISS:</strong> R$ ${parseFloat(s.valor_iss).toFixed(2)} (${s.aliquota_iss}%) &bull;
            <strong>IBS:</strong> R$ ${parseFloat(s.valor_ibs).toFixed(2)} (${s.aliquota_ibs}%) &bull;
            <strong>CBS:</strong> R$ ${parseFloat(s.valor_cbs).toFixed(2)} (${s.aliquota_cbs}%)
        `;
    });
}

function preencherXmlExemploFornecedor() {
    const numRand = Math.floor(1000 + Math.random() * 9000);
    const chaveRand = '352611123456780001905500100000' + numRand + '1123456780';
    document.getElementById('textarea-xml-compra').value = `<?xml version="1.0" encoding="UTF-8"?>
<nfeProc versao="4.00" xmlns="http://www.portalfiscal.inf.br/nfe">
  <NFe>
    <infNFe Id="NFe${chaveRand}" versao="4.00">
      <ide><nNF>${numRand}</nNF><serie>1</serie><dhEmi><?php echo date('c'); ?></dhEmi></ide>
      <emit><CNPJ>04821900000155</CNPJ><xNome>ROYAL CANIN DISTRIBUIDORA PET BRASIL LTDA</xNome><enderEmit><UF>SP</UF></enderEmit></emit>
      <det nItem="1">
        <prod>
          <cProd>RC-FD-12</cProd>
          <xProd>Racao Royal Canin Mini Adult (Fardo CX 12 UN)</xProd>
          <NCM>23091000</NCM>
          <CFOP>5102</CFOP>
          <uCom>FD</uCom>
          <qCom>4.0000</qCom>
          <vUnCom>720.00</vUnCom>
          <vProd>2880.00</vProd>
        </prod>
      </det>
      <total><ICMSTot><vNF>2880.00</vNF><vICMS>345.60</vICMS><vPIS>18.72</vPIS><vCOFINS>86.40</vCOFINS></ICMSTot></total>
    </infNFe>
  </NFe>
</nfeProc>`;
}

const formXmlCompra = document.getElementById('form-importar-xml-compra');
if (formXmlCompra) {
    formXmlCompra.addEventListener('submit', function(e) {
        e.preventDefault();
        const fd = new FormData(this);
        fd.append('acao', 'importar_xml_compra');
        fetch('api_fiscal.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(res => {
            alert(res.message);
            if (res.success) location.reload();
        });
    });
}

function manifestarNotaDfe(dfeId, status) {
    let just = '';
    if (status === 'nao_realizada') {
        just = prompt('Informe a justificativa para Operação Não Realizada (mínimo 15 caracteres):', 'Mercadoria devolvida por divergencia no pedido comercial');
        if (!just) return;
    }
    fetch('api_fiscal.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({ acao: 'manifestar_dfe', dfe_id: dfeId, status_manifestacao: status, justificativa: just })
    })
    .then(r => r.json())
    .then(res => {
        alert(res.message);
        if (res.success) location.reload();
    });
}

function conciliarNotaDfe(dfeId) {
    fetch('api_fiscal.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({ acao: 'conciliar_dfe', dfe_id: dfeId })
    })
    .then(r => r.json())
    .then(res => {
        alert(res.message);
        if (res.success) location.reload();
    });
}

function baixarContaFiscal(contaId) {
    fetch('api_fiscal.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({ acao: 'pagar_conta_fiscal', id: contaId })
    })
    .then(r => r.json())
    .then(res => {
        alert(res.message);
        if (res.success) location.reload();
    });
}

const formCfgFiscal = document.getElementById('form-config-fiscal');
if (formCfgFiscal) {
    formCfgFiscal.addEventListener('submit', function(e) {
        e.preventDefault();
        const fd = new FormData(this);
        fetch('api_fiscal.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(res => {
            alert(res.message);
            if (res.success) location.reload();
        });
    });
}
</script>

<?php include __DIR__ . '/includes/_footer.php'; ?>

