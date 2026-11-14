<?php
require_once 'includes/verifica_login.php';
require_once 'conexao.php';
require_once __DIR__ . '/includes/unidades.php';
require_once __DIR__ . '/includes/motor_financeiro_bi.php';

$cargo = $_SESSION['usuario_cargo'] ?? '';
if (!in_array($cargo, ['Gerente', 'Admin', 'Contador'], true)) {
    header("Location: dashboard.php");
    exit;
}

$id_loja_sessao = (int)($_SESSION['instituicao_id'] ?? 255);
$usuario_id = (int)($_SESSION['usuario_id'] ?? 0);

// Carrega as unidades disponíveis para o gestor (permite visão individual ou consolidada da rede)
$unidadesPermitidas = [];
if ($usuario_id > 0 && function_exists('carregarUnidadesUsuario')) {
    try {
        $unidadesPermitidas = carregarUnidadesUsuario($pdo, $usuario_id);
    } catch (Throwable $e) {}
}
if (empty($unidadesPermitidas)) {
    $stUn = $pdo->prepare("SELECT id, nome_fantasia, nome_unidade, cnpj, matriz FROM instituicoes WHERE id = ?");
    $stUn->execute([$id_loja_sessao]);
    $uRow = $stUn->fetch(PDO::FETCH_ASSOC);
    $unidadesPermitidas[$id_loja_sessao] = [
        'id'           => $id_loja_sessao,
        'rotulo'       => $uRow ? ($uRow['nome_unidade'] ?: $uRow['nome_fantasia']) : "Unidade #{$id_loja_sessao}",
        'nome_unidade' => $uRow['nome_unidade'] ?? '',
    ];
}

// ----------------------------------------------------------------------------
// ENDPOINTS AJAX PARA GESTÃO DE DESPESAS / CONTAS A PAGAR NA PRÓPRIA TELA
// ----------------------------------------------------------------------------
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['acao_fin'])) {
    header('Content-Type: application/json; charset=utf-8');
    $acaoFin = trim((string)$_POST['acao_fin']);
    finGarantirSchemaDespesas($pdo, $id_loja_sessao);

    try {
        if ($acaoFin === 'salvar_despesa') {
            $cat = trim((string)($_POST['categoria_despesa'] ?? 'Ocupação & Utilidades'));
            $forn = trim((string)($_POST['fornecedor_nome'] ?? 'Fornecedor Operacional'));
            $doc = trim((string)($_POST['numero_documento'] ?? ('DESP-' . date('dHi'))));
            $desc = trim((string)($_POST['descricao'] ?? 'Despesa Operacional'));
            $valor = max(0.01, (float)str_replace(',', '.', (string)($_POST['valor'] ?? '0')));
            $venc = trim((string)($_POST['data_vencimento'] ?? date('Y-m-d')));
            $status = in_array($_POST['status'] ?? 'pendente', ['pendente', 'pago'], true) ? $_POST['status'] : 'pendente';
            $dtPag = ($status === 'pago') ? date('Y-m-d') : null;

            $stIns = $pdo->prepare("INSERT INTO fiscal_contas_pagar
                (instituicao_id, dfe_entrada_id, categoria_despesa, fornecedor_nome, numero_documento, descricao, valor, credito_tributario_estimado, data_vencimento, data_pagamento, status)
                VALUES (?, NULL, ?, ?, ?, ?, ?, 0.00, ?, ?, ?)");
            $stIns->execute([$id_loja_sessao, $cat, $forn, $doc, $desc, $valor, $venc, $dtPag, $status]);

            echo json_encode([
                'success' => true,
                'message' => 'Despesa operacional lançada com sucesso e incorporada ao DRE!',
                'id'      => (int)$pdo->lastInsertId(),
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ($acaoFin === 'baixar_despesa') {
            $idDesp = (int)($_POST['despesa_id'] ?? 0);
            $novoStatus = ($_POST['novo_status'] ?? 'pago') === 'pendente' ? 'pendente' : 'pago';
            $dtPag = ($novoStatus === 'pago') ? date('Y-m-d') : null;
            $stUp = $pdo->prepare("UPDATE fiscal_contas_pagar SET status = ?, data_pagamento = ? WHERE id = ? AND instituicao_id IN (" . implode(',', array_map('intval', array_keys($unidadesPermitidas))) . ")");
            $stUp->execute([$novoStatus, $dtPag, $idDesp]);
            echo json_encode([
                'success' => true,
                'message' => $novoStatus === 'pago' ? 'Título baixado como PAGO!' : 'Título reaberto como PENDENTE.',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ($acaoFin === 'excluir_despesa') {
            $idDesp = (int)($_POST['despesa_id'] ?? 0);
            $stDel = $pdo->prepare("DELETE FROM fiscal_contas_pagar WHERE id = ? AND dfe_entrada_id IS NULL AND instituicao_id IN (" . implode(',', array_map('intval', array_keys($unidadesPermitidas))) . ")");
            $stDel->execute([$idDesp]);
            echo json_encode([
                'success' => true,
                'message' => 'Lançamento removido com sucesso.',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
    } catch (Throwable $ePost) {
        echo json_encode(['success' => false, 'message' => 'Erro ao processar: ' . $ePost->getMessage()], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

// ----------------------------------------------------------------------------
// PARÂMETROS DE FILTRO (PERÍODO, ESCOPO DE UNIDADE, SEGMENTO E META)
// ----------------------------------------------------------------------------
$presetPeriodo = trim((string)($_GET['periodo'] ?? 'mes_atual'));
$dtIniCustom   = trim((string)($_GET['data_inicio'] ?? ''));
$dtFimCustom   = trim((string)($_GET['data_fim'] ?? ''));
$escopoFiltro  = trim((string)($_GET['escopo'] ?? (string)$id_loja_sessao));
$segRaw        = trim((string)($_GET['segmento'] ?? 'todos'));
$segmento      = in_array($segRaw, ['todos', 'produtos', 'servicos'], true) ? $segRaw : 'todos';
$metaCustom    = isset($_GET['meta']) && (float)$_GET['meta'] > 0 ? (float)$_GET['meta'] : 0.0;

if ($escopoFiltro === 'rede' && count($unidadesPermitidas) > 1) {
    $idsEscopo = array_keys($unidadesPermitidas);
    $nomeEscopo = 'Consolidado da Rede (' . count($unidadesPermitidas) . ' Unidades)';
} else {
    $idUnidadeSel = (int)$escopoFiltro;
    if (!isset($unidadesPermitidas[$idUnidadeSel])) {
        $idUnidadeSel = $id_loja_sessao;
    }
    $idsEscopo = [$idUnidadeSel];
    $nomeEscopo = $unidadesPermitidas[$idUnidadeSel]['rotulo'] ?? "Unidade #{$idUnidadeSel}";
}

$periodoInfo = finResolverPeriodo($presetPeriodo, $dtIniCustom, $dtFimCustom);
$panorama    = finConstruirPanoramaExecutivo($pdo, $idsEscopo, $periodoInfo, $segmento, $metaCustom);
$kpis        = $panorama['kpis'];
$seriesDia   = $panorama['series_grafico_diario'];

// Exportação Direta em CSV (Compatível com Excel em Português)
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $csvContent = finGerarCsvExecutivo($panorama, $nomeEscopo);
    $filename = 'Relatorio_Financeiro_DRE_PetCRM_' . date('Ymd_His') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo $csvContent;
    exit;
}

// Cálculo também do Lucro Bruto Comercial Clássico (Receita Líquida - CMV de Estoque) para continuidade visual
$lucroComercialClassico = round($kpis['receita_liquida'] - $kpis['cmv_produtos'], 2);
$margemComercialClassica = $kpis['receita_liquida'] > 0 ? round(($lucroComercialClassico / $kpis['receita_liquida']) * 100, 1) : 0.0;

$brl = fn($v) => 'R$ ' . number_format((float)$v, 2, ',', '.');
$pct = fn($v, $dec = 1) => number_format((float)$v, $dec, ',', '.') . '%';

$pageTitle = 'Inteligência Financeira, DRE & BI Executivo';
$paginaAtiva = 'relatorios';
include 'includes/_head.php';
include 'includes/_sidebar.php';
?>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

<style>
/* ============================================================================
   ESTILOS EXECUTIVOS — CENTRAL DE INTELIGÊNCIA FINANCEIRA, DRE & APRESENTAÇÃO
   Compatível com Light Mode e Dark Mode (html.dark-theme) + @media print A4
   ============================================================================ */
.fin-header-bar {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    flex-wrap: wrap;
    gap: 16px;
    margin-bottom: 18px;
}
.fin-title-wrap h1 {
    font-size: 1.55rem;
    font-weight: 800;
    color: var(--text-dark, #0f172a);
    margin: 0 0 4px 0;
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
}
.fin-badge-scope {
    font-size: 0.76rem;
    font-weight: 700;
    padding: 4px 12px;
    border-radius: 20px;
    background: rgba(16, 185, 129, 0.14);
    color: #10b981;
    border: 1px solid rgba(16, 185, 129, 0.3);
}
.fin-subtitle {
    color: var(--text-light, #64748b);
    font-size: 0.86rem;
    margin: 0;
}
.fin-export-actions {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
    align-items: center;
}
.btn-fin-action {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 9px 14px;
    border-radius: 10px;
    font-size: 0.82rem;
    font-weight: 700;
    cursor: pointer;
    border: 1px solid var(--border-color, #cbd5e1);
    background: var(--bg-widget, #ffffff);
    color: var(--text-dark, #1e293b);
    text-decoration: none;
    transition: all 0.2s ease;
}
.btn-fin-action:hover {
    transform: translateY(-1px);
    border-color: #10b981;
    box-shadow: 0 4px 12px rgba(16, 185, 129, 0.14);
}
.btn-fin-presentation {
    background: linear-gradient(135deg, #0d9488, #0f766e) !important;
    color: #ffffff !important;
    border: none !important;
    box-shadow: 0 4px 14px rgba(13, 148, 136, 0.32);
}
.btn-fin-presentation:hover {
    background: linear-gradient(135deg, #0f766e, #115e59) !important;
    box-shadow: 0 6px 18px rgba(13, 148, 136, 0.45);
}

/* Barra de Filtros Executivos */
.fin-filter-card {
    background: var(--bg-widget, #ffffff);
    border: 1px solid var(--border-color, #e2e8f0);
    border-radius: 14px;
    padding: 14px 18px;
    margin-bottom: 20px;
    box-shadow: 0 2px 6px rgba(0, 0, 0, 0.03);
}
.fin-filter-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));
    gap: 12px;
    align-items: end;
}
.fin-filter-group label {
    display: block;
    font-size: 0.73rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.4px;
    color: var(--text-light, #64748b);
    margin-bottom: 5px;
}
.fin-filter-control {
    width: 100%;
    padding: 8px 11px;
    border-radius: 9px;
    border: 1px solid var(--border-color, #cbd5e1);
    background: var(--bg-body, #f8fafc);
    color: var(--text-dark, #0f172a);
    font-size: 0.84rem;
    font-weight: 600;
}

/* Grid de 6 KPIs Executivos */
.fin-kpi-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(265px, 1fr));
    gap: 14px;
    margin-bottom: 20px;
}
.fin-kpi-card {
    background: var(--bg-widget, #ffffff);
    border: 1px solid var(--border-color, #e2e8f0);
    border-radius: 15px;
    padding: 16px 18px;
    position: relative;
    overflow: hidden;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    transition: transform 0.2s ease, box-shadow 0.2s ease;
}
.fin-kpi-card:hover {
    transform: translateY(-2px);
    box-shadow: 0 10px 22px -8px rgba(0, 0, 0, 0.14);
}
.fin-kpi-top {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    margin-bottom: 8px;
}
.fin-kpi-label {
    font-size: 0.76rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.4px;
    color: var(--text-light, #64748b);
}
.fin-kpi-icon {
    width: 38px;
    height: 38px;
    border-radius: 11px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 1.05rem;
    flex-shrink: 0;
}
.fin-kpi-value {
    font-size: 1.48rem;
    font-weight: 800;
    color: var(--text-dark, #0f172a);
    line-height: 1.15;
    margin-bottom: 6px;
}
.fin-kpi-meta-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 8px;
    font-size: 0.77rem;
    color: var(--text-light, #64748b);
    flex-wrap: wrap;
}
.fin-delta-pill {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 2px 8px;
    border-radius: 12px;
    font-size: 0.72rem;
    font-weight: 800;
}
.fin-delta-up {
    background: rgba(16, 185, 129, 0.15);
    color: #10b981;
}
.fin-delta-down {
    background: rgba(239, 68, 68, 0.15);
    color: #ef4444;
}
.fin-progress-track {
    width: 100%;
    height: 6px;
    background: rgba(148, 163, 184, 0.2);
    border-radius: 99px;
    overflow: hidden;
    margin-top: 8px;
}
.fin-progress-fill {
    height: 100%;
    border-radius: 99px;
    transition: width 0.5s ease;
}

/* Painel de Insights Estratégicos */
.fin-insights-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(275px, 1fr));
    gap: 12px;
    margin-bottom: 22px;
}
.fin-insight-card {
    background: var(--bg-widget, #ffffff);
    border: 1px solid var(--border-color, #e2e8f0);
    border-left: 4px solid #10b981;
    border-radius: 13px;
    padding: 14px 16px;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    gap: 8px;
}
.fin-insight-tag {
    font-size: 0.69rem;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    display: inline-flex;
    align-items: center;
    gap: 6px;
}
.fin-insight-title {
    font-size: 0.92rem;
    font-weight: 800;
    color: var(--text-dark, #0f172a);
    margin: 2px 0;
}
.fin-insight-desc {
    font-size: 0.79rem;
    color: var(--text-light, #64748b);
    line-height: 1.42;
    margin: 0;
}
.fin-insight-metric {
    font-size: 0.76rem;
    font-weight: 800;
    padding: 4px 10px;
    border-radius: 8px;
    background: rgba(148, 163, 184, 0.12);
    color: var(--text-dark, #1e293b);
    align-self: flex-start;
}

/* Navegação por Abas Analíticas */
.fin-tabs-nav {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
    margin-bottom: 18px;
    border-bottom: 1px solid var(--border-color, #e2e8f0);
    padding-bottom: 10px;
}
.fin-tab-btn {
    padding: 9px 15px;
    border-radius: 10px;
    border: 1px solid var(--border-color, #cbd5e1);
    background: var(--bg-widget, #ffffff);
    color: var(--text-light, #64748b);
    font-size: 0.83rem;
    font-weight: 700;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    gap: 7px;
    transition: all 0.2s ease;
}
.fin-tab-btn:hover {
    color: var(--text-dark, #0f172a);
    border-color: #0d9488;
}
.fin-tab-btn.active {
    background: #0d9488;
    color: #ffffff;
    border-color: #0d9488;
    box-shadow: 0 4px 12px rgba(13, 148, 136, 0.28);
}
.fin-tab-pane {
    display: none;
}
.fin-tab-pane.active {
    display: block;
    animation: fadeInFin 0.2s ease-out;
}
@keyframes fadeInFin {
    from { opacity: 0; transform: translateY(4px); }
    to { opacity: 1; transform: translateY(0); }
}

/* Cards de Gráficos e Tabelas */
.fin-grid-2col {
    display: grid;
    grid-template-columns: 1.65fr 1fr;
    gap: 16px;
    margin-bottom: 18px;
}
.fin-grid-equal {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 16px;
    margin-bottom: 18px;
}
@media (max-width: 1100px) {
    .fin-grid-2col, .fin-grid-equal {
        grid-template-columns: 1fr;
    }
}
.fin-panel-card {
    background: var(--bg-widget, #ffffff);
    border: 1px solid var(--border-color, #e2e8f0);
    border-radius: 15px;
    padding: 18px 20px;
    margin-bottom: 18px;
}
.fin-panel-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px;
    margin-bottom: 14px;
    padding-bottom: 10px;
    border-bottom: 1px solid var(--border-color, #e2e8f0);
}
.fin-panel-title {
    font-size: 1rem;
    font-weight: 800;
    color: var(--text-dark, #0f172a);
    margin: 0;
    display: flex;
    align-items: center;
    gap: 8px;
}
.fin-chart-toolbar {
    display: flex;
    gap: 6px;
    flex-wrap: wrap;
    align-items: center;
}
.fin-mini-btn {
    padding: 5px 10px;
    border-radius: 8px;
    border: 1px solid var(--border-color, #cbd5e1);
    background: var(--bg-body, #f8fafc);
    color: var(--text-dark, #334155);
    font-size: 0.74rem;
    font-weight: 700;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    gap: 5px;
}
.fin-mini-btn.active, .fin-mini-btn:hover {
    background: #0d9488;
    color: #ffffff;
    border-color: #0d9488;
}

/* Tabelas Executivas & DRE */
.fin-table-wrap {
    overflow-x: auto;
}
.fin-table {
    width: 100%;
    border-collapse: collapse;
    font-size: 0.83rem;
}
.fin-table th {
    text-align: left;
    padding: 10px 12px;
    font-size: 0.72rem;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    color: var(--text-light, #64748b);
    border-bottom: 2px solid var(--border-color, #e2e8f0);
    white-space: nowrap;
}
.fin-table td {
    padding: 10px 12px;
    border-bottom: 1px solid var(--border-color, #e2e8f0);
    color: var(--text-dark, #1e293b);
    vertical-align: middle;
}
.fin-table tr:hover td {
    background: rgba(148, 163, 184, 0.06);
}
.dre-row-grupo_positivo td {
    font-weight: 800;
    background: rgba(16, 185, 129, 0.07);
    color: var(--text-dark, #0f172a);
}
.dre-row-subtotal td {
    font-weight: 800;
    background: rgba(59, 130, 246, 0.08);
    border-top: 1.5px solid rgba(59, 130, 246, 0.3);
}
.dre-row-subtotal_destaque td {
    font-weight: 800;
    background: rgba(13, 148, 136, 0.12);
    border-top: 1.5px solid rgba(13, 148, 136, 0.35);
}
.dre-row-resultado_final td {
    font-weight: 900;
    font-size: 0.9rem;
    background: rgba(16, 185, 129, 0.16);
    border-top: 2px solid #10b981;
    border-bottom: 2px solid #10b981;
}
.dre-row-resultado_caixa td {
    font-weight: 900;
    font-size: 0.9rem;
    background: rgba(139, 92, 246, 0.14);
}
.dre-row-detalhe td, .dre-row-detalhe_neg td {
    font-size: 0.8rem;
    color: var(--text-light, #64748b);
}

/* Badges Curva ABC */
.abc-badge {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 24px;
    height: 24px;
    border-radius: 6px;
    font-weight: 800;
    font-size: 0.75rem;
}
.abc-A { background: rgba(16, 185, 129, 0.18); color: #10b981; border: 1px solid rgba(16, 185, 129, 0.4); }
.abc-B { background: rgba(59, 130, 246, 0.18); color: #3b82f6; border: 1px solid rgba(59, 130, 246, 0.4); }
.abc-C { background: rgba(245, 158, 11, 0.18); color: #f59e0b; border: 1px solid rgba(245, 158, 11, 0.4); }

/* Ajustes Dark Mode (html.dark-theme) */
html.dark-theme .fin-filter-card,
html.dark-theme .fin-kpi-card,
html.dark-theme .fin-insight-card,
html.dark-theme .fin-panel-card,
html.dark-theme .btn-fin-action,
html.dark-theme .fin-tab-btn:not(.active) {
    background: #151f32;
    border-color: #263552;
    color: #f1f5f9;
}
html.dark-theme .fin-filter-control,
html.dark-theme .fin-mini-btn:not(.active) {
    background: #0f172a;
    border-color: #2b3d5c;
    color: #f1f5f9;
}
html.dark-theme .fin-kpi-value,
html.dark-theme .fin-panel-title,
html.dark-theme .fin-insight-title,
html.dark-theme .fin-title-wrap h1,
html.dark-theme .fin-table td {
    color: #f8fafc;
}
html.dark-theme .fin-table th,
html.dark-theme .fin-kpi-label,
html.dark-theme .fin-subtitle,
html.dark-theme .fin-insight-desc {
    color: #94a3b8;
}

/* Modal de Apresentação Executiva (Slideshow Fullscreen) */
.exec-deck-overlay {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(9, 13, 24, 0.96);
    z-index: 20000;
    color: #f8fafc;
    flex-direction: column;
    justify-content: space-between;
    padding: 24px 36px;
    backdrop-filter: blur(8px);
}
.exec-deck-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    border-bottom: 1px solid rgba(148, 163, 184, 0.2);
    padding-bottom: 14px;
}
.exec-slide {
    display: none;
    flex: 1;
    padding: 24px 0;
    overflow-y: auto;
}
.exec-slide.active {
    display: block;
    animation: fadeInFin 0.28s ease-out;
}
.exec-deck-footer {
    display: flex;
    justify-content: space-between;
    align-items: center;
    border-top: 1px solid rgba(148, 163, 184, 0.2);
    padding-top: 14px;
}
.exec-card-dark {
    background: rgba(30, 41, 59, 0.85);
    border: 1px solid rgba(148, 163, 184, 0.22);
    border-radius: 16px;
    padding: 20px;
}

/* Estilo de Impressão / Exportação PDF A4 Executivo */
.print-only-header {
    display: none;
}
@media print {
    @page {
        size: A4 landscape;
        margin: 10mm;
    }
    body, html, .dashboard-container, .main-area, .content-wrapper, .main-content {
        background: #ffffff !important;
        color: #0f172a !important;
        margin: 0 !important;
        padding: 0 !important;
        width: 100% !important;
    }
    .sidebar, .sidebar-overlay, header.top-header, .fin-filter-card, .fin-export-actions, .fin-tabs-nav, .fin-chart-toolbar, .no-print, #exec-deck-modal, #modal-nova-despesa {
        display: none !important;
    }
    .print-only-header {
        display: flex !important;
        justify-content: space-between;
        align-items: center;
        border-bottom: 2px solid #0d9488;
        padding-bottom: 10px;
        margin-bottom: 16px;
    }
    .fin-tab-pane {
        display: block !important;
        page-break-inside: avoid;
        margin-bottom: 20px;
    }
    .fin-kpi-card, .fin-panel-card, .fin-insight-card {
        background: #ffffff !important;
        color: #0f172a !important;
        border: 1px solid #cbd5e1 !important;
        box-shadow: none !important;
        page-break-inside: avoid;
    }
}
</style>

<div class="main-area">
    <div class="content-wrapper">
        <?php include 'includes/_header.php'; ?>

        <main class="main-content">

            <!-- Cabeçalho Exclusivo para Impressão / PDF A4 Executivo -->
            <div class="print-only-header">
                <div>
                    <h2 style="margin:0; font-size:1.35rem; color:#0f172a;">PetCRM — Dossiê Executivo de Performance Financeira & DRE Gerencial</h2>
                    <p style="margin:3px 0 0 0; font-size:0.85rem; color:#475569;">
                        <strong>Escopo:</strong> <?php echo htmlspecialchars($nomeEscopo); ?> &nbsp;|&nbsp;
                        <strong>Período:</strong> <?php echo htmlspecialchars($periodoInfo['rotulo']); ?> (<?php echo date('d/m/Y', strtotime($periodoInfo['data_inicio'])) . ' a ' . date('d/m/Y', strtotime($periodoInfo['data_fim'])); ?>)
                    </p>
                </div>
                <div style="text-align:right; font-size:0.8rem; color:#64748b;">
                    Emitido em <?php echo date('d/m/Y H:i'); ?><br>
                    Responsável: <?php echo htmlspecialchars($_SESSION['usuario_nome'] ?? 'Gestor'); ?>
                </div>
            </div>

            <!-- ════════════════════════════════════════════════════════════ -->
            <!-- TOPO EXECUTIVO + BARRA DE EXPORTAÇÃO E MODO APRESENTAÇÃO     -->
            <!-- ════════════════════════════════════════════════════════════ -->
            <div class="fin-header-bar">
                <div class="fin-title-wrap">
                    <h1>
                        <i class="fas fa-chart-pie" style="color: #10b981;"></i>
                        Performance Financeira, DRE & BI Executivo
                        <span class="fin-badge-scope"><i class="fas fa-store"></i> <?php echo htmlspecialchars($nomeEscopo); ?></span>
                    </h1>
                    <p class="fin-subtitle">
                        Período analisado: <strong><?php echo htmlspecialchars($periodoInfo['rotulo']); ?></strong>
                        (<?php echo $periodoInfo['dias_periodo']; ?> dias) • Comparativo proporcional vs. <strong><?php echo htmlspecialchars($periodoInfo['rotulo_anterior']); ?></strong>
                    </p>
                </div>

                <div class="fin-export-actions">
                    <button type="button" class="btn-fin-action btn-fin-presentation" onclick="abrirModoApresentacao()">
                        <i class="fas fa-tv"></i> Modo Apresentação (Slides)
                    </button>
                    <button type="button" class="btn-fin-action" onclick="exportarPdfExecutivo()" title="Imprimir ou Salvar como PDF Executivo A4 contendo DRE, KPIs e Gráficos">
                        <i class="fas fa-file-pdf" style="color: #ef4444;"></i> Relatório PDF / A4
                    </button>
                    <a href="relatorio_financeiro.php?<?php echo http_build_query(array_merge($_GET, ['export' => 'csv'])); ?>" class="btn-fin-action" title="Baixar planilha completa compatível com Excel">
                        <i class="fas fa-file-csv" style="color: #10b981;"></i> Exportar Excel (.CSV)
                    </a>
                    <button type="button" class="btn-fin-action" onclick="copiarResumoExecutivo()" id="btn-copiar-resumo" title="Copiar boletim executivo para enviar no WhatsApp ou E-mail dos sócios">
                        <i class="fab fa-whatsapp" style="color: #22c55e;"></i> Copiar Resumo
                    </button>
                </div>
            </div>

            <!-- ════════════════════════════════════════════════════════════ -->
            <!-- BARRA DE FILTROS INTELIGENTES                                -->
            <!-- ════════════════════════════════════════════════════════════ -->
            <form method="GET" action="relatorio_financeiro.php" class="fin-filter-card" id="form-filtros-fin">
                <div class="fin-filter-grid">
                    <div class="fin-filter-group">
                        <label><i class="fas fa-calendar-alt"></i> Período de Análise</label>
                        <select name="periodo" id="sel-periodo-fin" class="fin-filter-control" onchange="aoMudarPeriodoPreset(this.value)">
                            <option value="mes_atual" <?php echo $periodoInfo['preset'] === 'mes_atual' ? 'selected' : ''; ?>>Este Mês (<?php echo date('m/Y'); ?>)</option>
                            <option value="mes_anterior" <?php echo $periodoInfo['preset'] === 'mes_anterior' ? 'selected' : ''; ?>>Mês Anterior (<?php echo date('m/Y', strtotime('first day of last month')); ?>)</option>
                            <option value="ultimos_7d" <?php echo $periodoInfo['preset'] === 'ultimos_7d' ? 'selected' : ''; ?>>Últimos 7 Dias</option>
                            <option value="ultimos_30d" <?php echo $periodoInfo['preset'] === 'ultimos_30d' ? 'selected' : ''; ?>>Últimos 30 Dias</option>
                            <option value="bimestre" <?php echo $periodoInfo['preset'] === 'bimestre' ? 'selected' : ''; ?>>Bimestre Acumulado</option>
                            <option value="custom" <?php echo $periodoInfo['preset'] === 'custom' ? 'selected' : ''; ?>>Intervalo Personalizado</option>
                        </select>
                    </div>

                    <div class="fin-filter-group" id="box-dt-ini" style="<?php echo $periodoInfo['preset'] === 'custom' ? '' : 'display:none;'; ?>">
                        <label>Data Inicial</label>
                        <input type="date" name="data_inicio" id="inp-dt-ini" value="<?php echo htmlspecialchars($periodoInfo['data_inicio']); ?>" class="fin-filter-control">
                    </div>

                    <div class="fin-filter-group" id="box-dt-fim" style="<?php echo $periodoInfo['preset'] === 'custom' ? '' : 'display:none;'; ?>">
                        <label>Data Final</label>
                        <input type="date" name="data_fim" id="inp-dt-fim" value="<?php echo htmlspecialchars($periodoInfo['data_fim']); ?>" class="fin-filter-control">
                    </div>

                    <?php if (count($unidadesPermitidas) > 1): ?>
                    <div class="fin-filter-group">
                        <label><i class="fas fa-network-wired"></i> Unidade / Visão Rede</label>
                        <select name="escopo" class="fin-filter-control">
                            <?php foreach ($unidadesPermitidas as $idUn => $unInfo): ?>
                                <option value="<?php echo (int)$idUn; ?>" <?php echo (string)$escopoFiltro === (string)$idUn ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($unInfo['rotulo']); ?>
                                </option>
                            <?php endforeach; ?>
                            <option value="rede" <?php echo $escopoFiltro === 'rede' ? 'selected' : ''; ?>>
                                Consolidado Rede (<?php echo count($unidadesPermitidas); ?> Lojas)
                            </option>
                        </select>
                    </div>
                    <?php endif; ?>

                    <div class="fin-filter-group">
                        <label><i class="fas fa-filter"></i> Centro de Receita</label>
                        <select name="segmento" class="fin-filter-control">
                            <option value="todos" <?php echo $segmento === 'todos' ? 'selected' : ''; ?>>Todos (Varejo + Clínica/Estética)</option>
                            <option value="produtos" <?php echo $segmento === 'produtos' ? 'selected' : ''; ?>>Somente Varejo Pet Shop (Produtos)</option>
                            <option value="servicos" <?php echo $segmento === 'servicos' ? 'selected' : ''; ?>>Somente Clínica & Banho/Tosa (Serviços)</option>
                        </select>
                    </div>

                    <div class="fin-filter-group">
                        <label><i class="fas fa-bullseye"></i> Meta Mensal (R$)</label>
                        <input type="number" step="1000" name="meta" value="<?php echo (int)$kpis['meta_mensal']; ?>" class="fin-filter-control" title="Meta de faturamento mensal para cálculo de Burn-up e Forecast">
                    </div>

                    <div class="fin-filter-group" style="display:flex; gap:8px;">
                        <button type="submit" class="btn-fin-action" style="background:#10b981; color:#fff; border-color:#10b981; flex:1; justify-content:center;">
                            <i class="fas fa-sync-alt"></i> Atualizar BI
                        </button>
                    </div>
                </div>
            </form>

            <!-- ════════════════════════════════════════════════════════════ -->
            <!-- 6 KPIS EXECUTIVOS DE ALTA DENSIDADE                          -->
            <!-- ════════════════════════════════════════════════════════════ -->
            <div class="fin-kpi-grid">
                <!-- KPI 1: Receita Líquida & Bruta -->
                <div class="fin-kpi-card">
                    <div>
                        <div class="fin-kpi-top">
                            <span class="fin-kpi-label">Faturamento Líquido (PDV)</span>
                            <div class="fin-kpi-icon" style="background: rgba(16, 185, 129, 0.15); color: #10b981;">
                                <i class="fas fa-coins"></i>
                            </div>
                        </div>
                        <div class="fin-kpi-value"><?php echo $brl($kpis['receita_liquida']); ?></div>
                        <div class="fin-kpi-meta-row">
                            <span>Bruto: <strong><?php echo $brl($kpis['receita_bruta']); ?></strong></span>
                            <span class="fin-delta-pill <?php echo $kpis['delta_run_rate_pct'] >= 0 ? 'fin-delta-up' : 'fin-delta-down'; ?>" title="Evolução do ritmo diário vs. período anterior">
                                <i class="fas <?php echo $kpis['delta_run_rate_pct'] >= 0 ? 'fa-arrow-up' : 'fa-arrow-down'; ?>"></i>
                                <?php echo ($kpis['delta_run_rate_pct'] >= 0 ? '+' : '') . $pct($kpis['delta_run_rate_pct']); ?>/dia
                            </span>
                        </div>
                    </div>
                    <div>
                        <div style="display:flex; justify-content:space-between; font-size:0.72rem; margin-top:8px; color:var(--text-light,#64748b);">
                            <span>Varejo: <?php echo $pct($kpis['share_produtos_pct']); ?></span>
                            <span>Serviços: <?php echo $pct($kpis['share_servicos_pct']); ?></span>
                        </div>
                        <div class="fin-progress-track">
                            <div class="fin-progress-fill" style="width: <?php echo min(100, $kpis['share_produtos_pct']); ?>%; background: linear-gradient(90deg, #10b981, #3b82f6);"></div>
                        </div>
                    </div>
                </div>

                <!-- KPI 2: Lucro Estimado & Margem Bruta -->
                <div class="fin-kpi-card">
                    <div>
                        <div class="fin-kpi-top">
                            <span class="fin-kpi-label">Lucro Comercial & Margem</span>
                            <div class="fin-kpi-icon" style="background: rgba(59, 130, 246, 0.15); color: #3b82f6;">
                                <i class="fas fa-chart-line"></i>
                            </div>
                        </div>
                        <div class="fin-kpi-value"><?php echo $brl($lucroComercialClassico); ?></div>
                        <div class="fin-kpi-meta-row">
                            <span>Margem s/ CMV: <strong style="color:#3b82f6;"><?php echo $pct($margemComercialClassica); ?></strong></span>
                            <span>CMV: <?php echo $brl($kpis['cmv_produtos']); ?></span>
                        </div>
                    </div>
                    <div style="font-size:0.73rem; color:var(--text-light,#64748b); margin-top:8px; padding-top:6px; border-top:1px dashed var(--border-color,#e2e8f0);">
                        Margem Contrib. (após Impostos/CSP): <strong style="color:#10b981;"><?php echo $brl($kpis['lucro_bruto']); ?> (<?php echo $pct($kpis['margem_bruta_pct']); ?>)</strong>
                    </div>
                </div>

                <!-- KPI 3: Resultado Operacional (EBITDA) -->
                <div class="fin-kpi-card">
                    <div>
                        <div class="fin-kpi-top">
                            <span class="fin-kpi-label">EBITDA / Lucro Operacional</span>
                            <div class="fin-kpi-icon" style="background: rgba(139, 92, 246, 0.15); color: #8b5cf6;">
                                <i class="fas fa-landmark"></i>
                            </div>
                        </div>
                        <div class="fin-kpi-value" style="color: <?php echo $kpis['ebitda_operacional'] >= 0 ? '#10b981' : '#ef4444'; ?>;">
                            <?php echo $brl($kpis['ebitda_operacional']); ?>
                        </div>
                        <div class="fin-kpi-meta-row">
                            <span>Margem EBITDA: <strong><?php echo $pct($kpis['margem_ebitda_pct']); ?></strong></span>
                            <span>Fixos+MDR: -<?php echo $brl($kpis['despesas_fixas'] + $kpis['taxa_mdr_estimada']); ?></span>
                        </div>
                    </div>
                    <div style="font-size:0.73rem; color:var(--text-light,#64748b); margin-top:8px; padding-top:6px; border-top:1px dashed var(--border-color,#e2e8f0);">
                        Geração Caixa (+Créditos DFe): <strong style="color:#8b5cf6;"><?php echo $brl($kpis['geracao_caixa_final']); ?></strong>
                    </div>
                </div>

                <!-- KPI 4: Ritmo Diário (Run-Rate) & Projeção Mensal -->
                <div class="fin-kpi-card">
                    <div>
                        <div class="fin-kpi-top">
                            <span class="fin-kpi-label">Projeção Mensal (Forecast)</span>
                            <div class="fin-kpi-icon" style="background: rgba(13, 148, 136, 0.15); color: #0d9488;">
                                <i class="fas fa-bullseye"></i>
                            </div>
                        </div>
                        <div class="fin-kpi-value"><?php echo $brl($kpis['forecast_mensal']); ?></div>
                        <div class="fin-kpi-meta-row">
                            <span>Ritmo: <strong><?php echo $brl($kpis['run_rate_diario']); ?>/dia</strong></span>
                            <span class="fin-delta-pill fin-delta-up"><?php echo $pct($kpis['atingimento_meta_pct']); ?> da Meta</span>
                        </div>
                    </div>
                    <div>
                        <div class="fin-progress-track" title="Atingimento atual da meta de <?php echo $brl($kpis['meta_mensal']); ?>">
                            <div class="fin-progress-fill" style="width: <?php echo min(100, $kpis['atingimento_meta_pct']); ?>%; background: #0d9488;"></div>
                        </div>
                        <div style="font-size:0.71rem; color:var(--text-light,#64748b); margin-top:4px; display:flex; justify-content:space-between;">
                            <span>Meta: <?php echo $brl($kpis['meta_mensal']); ?></span>
                            <span>Forecast: <?php echo $pct($kpis['forecast_vs_meta_pct']); ?></span>
                        </div>
                    </div>
                </div>

                <!-- KPI 5: Ticket Médio, Atendimentos & Cesta Híbrida -->
                <div class="fin-kpi-card">
                    <div>
                        <div class="fin-kpi-top">
                            <span class="fin-kpi-label">Ticket Médio & Cesta (PA)</span>
                            <div class="fin-kpi-icon" style="background: rgba(245, 158, 11, 0.15); color: #f59e0b;">
                                <i class="fas fa-shopping-basket"></i>
                            </div>
                        </div>
                        <div class="fin-kpi-value"><?php echo $brl($kpis['ticket_medio']); ?></div>
                        <div class="fin-kpi-meta-row">
                            <span><strong><?php echo number_format($kpis['qtd_vendas'], 0, ',', '.'); ?></strong> vendas (<?php echo $kpis['clientes_unicos']; ?> tutores)</span>
                            <span>PA: <strong><?php echo number_format($kpis['pecas_por_atendimento'], 2, ',', '.'); ?></strong> itens</span>
                        </div>
                    </div>
                    <div style="font-size:0.73rem; color:var(--text-light,#64748b); margin-top:8px; padding-top:6px; border-top:1px dashed var(--border-color,#e2e8f0);">
                        Ticket Cesta Híbrida (Prod+Serv): <strong style="color:#f59e0b;"><?php echo $brl($kpis['ticket_hibrido']); ?></strong>
                    </div>
                </div>

                <!-- KPI 6: Liquidez D+0, Descontos CRM & Economia MDR -->
                <div class="fin-kpi-card">
                    <div>
                        <div class="fin-kpi-top">
                            <span class="fin-kpi-label">Liquidez Imediata (D+0) & CRM</span>
                            <div class="fin-kpi-icon" style="background: rgba(236, 72, 153, 0.15); color: #ec4899;">
                                <i class="fas fa-bolt"></i>
                            </div>
                        </div>
                        <div class="fin-kpi-value"><?php echo $pct($kpis['liquidez_imediata_pct']); ?> <small style="font-size:0.55em; font-weight:600; color:#10b981;">(<?php echo $brl($kpis['liquidez_imediata_reais']); ?>)</small></div>
                        <div class="fin-kpi-meta-row">
                            <span>Economia Pix MDR: <strong style="color:#10b981;">+<?php echo $brl($kpis['economia_pix_reais']); ?></strong></span>
                        </div>
                    </div>
                    <div style="font-size:0.73rem; color:var(--text-light,#64748b); margin-top:8px; padding-top:6px; border-top:1px dashed var(--border-color,#e2e8f0);">
                        Descontos Promo/VIP: <strong><?php echo $brl($kpis['desconto_total']); ?></strong> (<?php echo $pct($kpis['indice_desconto_pct'], 2); ?> • ROI <?php echo number_format($kpis['roi_descontos'], 1, ',', '.'); ?>x)
                    </div>
                </div>
            </div>

            <!-- ════════════════════════════════════════════════════════════ -->
            <!-- PAINEL DE INSIGHTS ESTRATÉGICOS AUTOMÁTICOS                  -->
            <!-- ════════════════════════════════════════════════════════════ -->
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
                <h3 style="margin:0; font-size:0.95rem; font-weight:800; color:var(--text-dark,#0f172a); display:flex; align-items:center; gap:8px;">
                    <i class="fas fa-lightbulb" style="color:#f59e0b;"></i> Diagnóstico Executivo & Insights de Rentabilidade
                </h3>
                <span style="font-size:0.75rem; color:var(--text-light,#64748b);">Análise automatizada cruzando PDV, Estoque, Clínica, CRM e Fiscal</span>
            </div>
            <div class="fin-insights-grid">
                <?php foreach ($panorama['insights'] as $ins): ?>
                <div class="fin-insight-card" style="border-left-color: <?php echo htmlspecialchars($ins['cor']); ?>;">
                    <div>
                        <span class="fin-insight-tag" style="color: <?php echo htmlspecialchars($ins['cor']); ?>;">
                            <i class="fas <?php echo htmlspecialchars($ins['icone']); ?>"></i> <?php echo htmlspecialchars($ins['tag']); ?>
                        </span>
                        <h4 class="fin-insight-title"><?php echo htmlspecialchars($ins['titulo']); ?></h4>
                        <p class="fin-insight-desc"><?php echo htmlspecialchars($ins['descricao']); ?></p>
                    </div>
                    <span class="fin-insight-metric"><?php echo htmlspecialchars($ins['metrica']); ?></span>
                </div>
                <?php endforeach; ?>
            </div>

            <!-- ════════════════════════════════════════════════════════════ -->
            <!-- NAVEGAÇÃO POR ABAS ANALÍTICAS                                -->
            <!-- ════════════════════════════════════════════════════════════ -->
            <div class="fin-tabs-nav">
                <button type="button" class="fin-tab-btn active" onclick="alternarAbaFin('visao-geral', this)">
                    <i class="fas fa-chart-bar"></i> 1. Evolução & Cascata DRE
                </button>
                <button type="button" class="fin-tab-btn" onclick="alternarAbaFin('dre-gerencial', this)">
                    <i class="fas fa-file-invoice-dollar"></i> 2. DRE Gerencial Completo
                </button>
                <button type="button" class="fin-tab-btn" onclick="alternarAbaFin('curva-abc', this)">
                    <i class="fas fa-boxes"></i> 3. Centros de Lucro & Curva ABC
                </button>
                <button type="button" class="fin-tab-btn" onclick="alternarAbaFin('meios-equipe', this)">
                    <i class="fas fa-credit-card"></i> 4. Meios de Pagamento (MDR), Sazonalidade & Equipe
                </button>
                <button type="button" class="fin-tab-btn" onclick="alternarAbaFin('fluxo-despesas', this)">
                    <i class="fas fa-wallet"></i> 5. Contas a Pagar & Despesas Fixas
                    <?php if ($kpis['contas_pendentes'] > 0): ?>
                        <span style="background:#f59e0b; color:#0f172a; font-size:0.7rem; padding:1px 6px; border-radius:8px; font-weight:800;">
                            <?php echo $brl($kpis['contas_pendentes']); ?>
                        </span>
                    <?php endif; ?>
                </button>
            </div>

            <!-- ════════════════════════════════════════════════════════════ -->
            <!-- ABA 1: EVOLUÇÃO DIÁRIA INTERATIVA & CASCATA DRE (WATERFALL)  -->
            <!-- ════════════════════════════════════════════════════════════ -->
            <div class="fin-tab-pane active" id="pane-visao-geral">
                <div class="fin-grid-2col">
                    <!-- Gráfico Principal Diário -->
                    <div class="fin-panel-card" style="margin-bottom:0;">
                        <div class="fin-panel-header">
                            <h3 class="fin-panel-title">
                                <i class="fas fa-chart-area" style="color:#10b981;"></i>
                                Evolução Diária (Faturamento x Custos x Lucro)
                            </h3>
                            <div class="fin-chart-toolbar">
                                <button type="button" class="fin-mini-btn active" onclick="mudarModoGraficoPrincipal('padrao', this)">Faturamento x Lucro</button>
                                <button type="button" class="fin-mini-btn" onclick="mudarModoGraficoPrincipal('mix', this)">Produtos vs Serviços</button>
                                <button type="button" class="fin-mini-btn" onclick="mudarModoGraficoPrincipal('acumulado', this)">Burn-up Acumulado</button>
                                <button type="button" class="fin-mini-btn" onclick="baixarGraficoPng('financeMainChart', 'Evolucao_Financeira_PetCRM')" title="Baixar imagem PNG em alta resolução para PowerPoint / Apresentações">
                                    <i class="fas fa-camera"></i> PNG
                                </button>
                            </div>
                        </div>
                        <div style="height: 360px; width: 100%;">
                            <canvas id="financeMainChart"></canvas>
                        </div>
                    </div>

                    <!-- Gráfico Cascata DRE (Ponte de Resultado) -->
                    <div class="fin-panel-card" style="margin-bottom:0;">
                        <div class="fin-panel-header">
                            <h3 class="fin-panel-title">
                                <i class="fas fa-stream" style="color:#3b82f6;"></i>
                                Ponte de Lucratividade (DRE Cascata)
                            </h3>
                            <div class="fin-chart-toolbar">
                                <button type="button" class="fin-mini-btn" onclick="baixarGraficoPng('dreWaterfallChart', 'Cascata_DRE_PetCRM')" title="Baixar gráfico PNG para Apresentação">
                                    <i class="fas fa-camera"></i> PNG
                                </button>
                            </div>
                        </div>
                        <div style="height: 360px; width: 100%;">
                            <canvas id="dreWaterfallChart"></canvas>
                        </div>
                    </div>
                </div>

                <!-- Tabela Diária Auditável -->
                <div class="fin-panel-card" style="margin-top:16px;">
                    <div class="fin-panel-header">
                        <h3 class="fin-panel-title">
                            <i class="fas fa-calendar-check" style="color:#0d9488;"></i>
                            Memória de Cálculo Diária (Varejo, Serviços, Descontos, CMV e Margem)
                        </h3>
                        <span style="font-size:0.78rem; color:var(--text-light,#64748b);">
                            <?php echo count($panorama['evolucao_diaria']); ?> dias com movimentação registrada
                        </span>
                    </div>
                    <div class="fin-table-wrap" style="max-height: 360px; overflow-y: auto;">
                        <table class="fin-table">
                            <thead>
                                <tr>
                                    <th>Data</th>
                                    <th>Vendas</th>
                                    <th>Varejo Prod.</th>
                                    <th>Clínica/Serv.</th>
                                    <th>Descontos CRM</th>
                                    <th>Receita Líquida</th>
                                    <th>CMV + CSP</th>
                                    <th>Impostos Est.</th>
                                    <th>Lucro Bruto</th>
                                    <th>Margem %</th>
                                    <th>Ticket Médio</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach (array_reverse($panorama['evolucao_diaria']) as $ed): ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($ed['data_fmt']); ?></strong></td>
                                    <td><?php echo (int)$ed['vendas']; ?></td>
                                    <td><?php echo $brl($ed['bruto_produtos']); ?></td>
                                    <td><?php echo $brl($ed['bruto_servicos']); ?></td>
                                    <td style="color:#f59e0b;">-<?php echo $brl($ed['descontos']); ?></td>
                                    <td><strong style="color:#10b981;"><?php echo $brl($ed['receita_liquida']); ?></strong></td>
                                    <td style="color:#ef4444;">-<?php echo $brl($ed['cmv_produtos'] + $ed['csp_servicos']); ?></td>
                                    <td style="color:#64748b;">-<?php echo $brl($ed['impostos_est']); ?></td>
                                    <td><strong style="color:#3b82f6;"><?php echo $brl($ed['lucro_bruto']); ?></strong></td>
                                    <td>
                                        <span class="fin-delta-pill <?php echo $ed['margem_bruta_pct'] >= 35 ? 'fin-delta-up' : 'fin-delta-down'; ?>">
                                            <?php echo $pct($ed['margem_bruta_pct']); ?>
                                        </span>
                                    </td>
                                    <td><?php echo $brl($ed['ticket_medio']); ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- ════════════════════════════════════════════════════════════ -->
            <!-- ABA 2: DRE GERENCIAL COMPLETO (COM ANÁLISE VERTICAL & HORIZ) -->
            <!-- ════════════════════════════════════════════════════════════ -->
            <div class="fin-tab-pane" id="pane-dre-gerencial">
                <div class="fin-panel-card">
                    <div class="fin-panel-header">
                        <div>
                            <h3 class="fin-panel-title">
                                <i class="fas fa-file-contract" style="color:#10b981;"></i>
                                Demonstrativo do Resultado do Exercício (DRE Gerencial — Padrão Executivo)
                            </h3>
                            <small style="color:var(--text-light,#64748b);">
                                Análise Vertical (% sobre a Receita Bruta) e Análise Horizontal (evolução proporcional vs. <?php echo htmlspecialchars($periodoInfo['rotulo_anterior']); ?>)
                            </small>
                        </div>
                        <div class="fin-chart-toolbar">
                            <a href="relatorio_financeiro.php?<?php echo http_build_query(array_merge($_GET, ['export' => 'csv'])); ?>" class="fin-mini-btn">
                                <i class="fas fa-download"></i> Exportar DRE (.CSV)
                            </a>
                            <button type="button" class="fin-mini-btn" onclick="exportarPdfExecutivo()">
                                <i class="fas fa-print"></i> Imprimir DRE A4
                            </button>
                        </div>
                    </div>

                    <div class="fin-table-wrap">
                        <table class="fin-table">
                            <thead>
                                <tr>
                                    <th style="width:70px;">Cód.</th>
                                    <th>Estrutura / Rubrica do DRE Gerencial</th>
                                    <th style="text-align:right;">Período Atual (R$)</th>
                                    <th style="text-align:right;">% AV (Vertical)</th>
                                    <th style="text-align:right;">Ref. Anterior Prop. (R$)</th>
                                    <th style="text-align:right;">Δ% AH (Evolução)</th>
                                    <th style="width:150px;">Impacto s/ Receita</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($panorama['dre_linhas'] as $dl):
                                    $isNeg = $dl['atual'] < 0;
                                    $barWidth = min(100, abs($dl['av_pct']));
                                    $barColor = $isNeg ? '#ef4444' : ($dl['tipo'] === 'resultado_final' ? '#10b981' : '#3b82f6');
                                ?>
                                <tr class="dre-row-<?php echo htmlspecialchars($dl['tipo']); ?>">
                                    <td><code><?php echo htmlspecialchars($dl['codigo']); ?></code></td>
                                    <td><?php echo htmlspecialchars($dl['titulo']); ?></td>
                                    <td style="text-align:right; color: <?php echo $isNeg ? '#ef4444' : 'inherit'; ?>;">
                                        <?php echo ($isNeg ? '-' : '') . $brl(abs($dl['atual'])); ?>
                                    </td>
                                    <td style="text-align:right; font-weight:700;">
                                        <?php echo $pct($dl['av_pct']); ?>
                                    </td>
                                    <td style="text-align:right; color:var(--text-light,#64748b);">
                                        <?php echo ($dl['anterior'] < 0 ? '-' : '') . $brl(abs($dl['anterior'])); ?>
                                    </td>
                                    <td style="text-align:right;">
                                        <span class="fin-delta-pill <?php echo $dl['ah_pct'] >= 0 ? 'fin-delta-up' : 'fin-delta-down'; ?>">
                                            <?php echo ($dl['ah_pct'] >= 0 ? '+' : '') . $pct($dl['ah_pct']); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <div class="fin-progress-track" style="margin:0;">
                                            <div class="fin-progress-fill" style="width: <?php echo $barWidth; ?>%; background: <?php echo $barColor; ?>;"></div>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- ════════════════════════════════════════════════════════════ -->
            <!-- ABA 3: CENTROS DE LUCRO & CURVA ABC DE PARETO                -->
            <!-- ════════════════════════════════════════════════════════════ -->
            <div class="fin-tab-pane" id="pane-curva-abc">
                <div class="fin-grid-equal">
                    <!-- Gráfico Rosca: Mix por Centro de Lucro -->
                    <div class="fin-panel-card" style="margin-bottom:0;">
                        <div class="fin-panel-header">
                            <h3 class="fin-panel-title">
                                <i class="fas fa-chart-pie" style="color:#8b5cf6;"></i>
                                Participação na Receita por Centro de Lucro
                            </h3>
                            <button type="button" class="fin-mini-btn" onclick="baixarGraficoPng('categoryDoughnutChart', 'Mix_Categorias_PetCRM')">
                                <i class="fas fa-camera"></i> PNG
                            </button>
                        </div>
                        <div style="height: 310px; width: 100%;">
                            <canvas id="categoryDoughnutChart"></canvas>
                        </div>
                    </div>

                    <!-- Gráfico Barras: Lucro Bruto e Margem por Centro de Lucro -->
                    <div class="fin-panel-card" style="margin-bottom:0;">
                        <div class="fin-panel-header">
                            <h3 class="fin-panel-title">
                                <i class="fas fa-award" style="color:#10b981;"></i>
                                Lucro Bruto (R$) & Margem (%) por Categoria
                            </h3>
                            <button type="button" class="fin-mini-btn" onclick="baixarGraficoPng('categoryMarginChart', 'Lucro_Margem_Categorias_PetCRM')">
                                <i class="fas fa-camera"></i> PNG
                            </button>
                        </div>
                        <div style="height: 310px; width: 100%;">
                            <canvas id="categoryMarginChart"></canvas>
                        </div>
                    </div>
                </div>

                <!-- Tabela Curva ABC de Produtos e Serviços -->
                <div class="fin-panel-card" style="margin-top:16px;">
                    <div class="fin-panel-header">
                        <div>
                            <h3 class="fin-panel-title">
                                <i class="fas fa-sort-amount-down" style="color:#f59e0b;"></i>
                                Curva ABC de Pareto — Produtos & Serviços (Análise 70 / 20 / 10)
                            </h3>
                            <small style="color:var(--text-light,#64748b);">
                                <strong>Classe A:</strong> <?php echo $panorama['resumo_abc']['A']['itens']; ?> itens (<?php echo $brl($panorama['resumo_abc']['A']['faturamento']); ?>) •
                                <strong>Classe B:</strong> <?php echo $panorama['resumo_abc']['B']['itens']; ?> itens (<?php echo $brl($panorama['resumo_abc']['B']['faturamento']); ?>) •
                                <strong>Classe C:</strong> <?php echo $panorama['resumo_abc']['C']['itens']; ?> itens (<?php echo $brl($panorama['resumo_abc']['C']['faturamento']); ?>)
                            </small>
                        </div>
                        <div class="fin-chart-toolbar">
                            <input type="text" id="inp-busca-abc" placeholder="Filtrar produto ou serviço..." class="fin-filter-control" style="width:210px; padding:5px 10px; font-size:0.78rem;" oninput="filtrarTabelaAbc()">
                            <button type="button" class="fin-mini-btn active" onclick="filtrarClasseAbc('TODOS', this)">Todos</button>
                            <button type="button" class="fin-mini-btn" onclick="filtrarClasseAbc('A', this)">Classe A (70%)</button>
                            <button type="button" class="fin-mini-btn" onclick="filtrarClasseAbc('B', this)">Classe B (20%)</button>
                            <button type="button" class="fin-mini-btn" onclick="filtrarClasseAbc('C', this)">Classe C (10%)</button>
                        </div>
                    </div>

                    <div class="fin-table-wrap" style="max-height: 430px; overflow-y: auto;">
                        <table class="fin-table" id="tabela-curva-abc">
                            <thead>
                                <tr>
                                    <th># / Classe</th>
                                    <th>Item (Produto / Serviço)</th>
                                    <th>Categoria</th>
                                    <th style="text-align:right;">Qtd. Vendida</th>
                                    <th style="text-align:right;">Preço Médio</th>
                                    <th style="text-align:right;">Faturamento (R$)</th>
                                    <th style="text-align:right;">CMV / Custo</th>
                                    <th style="text-align:right;">Lucro Bruto (R$)</th>
                                    <th style="text-align:right;">Margem %</th>
                                    <th style="text-align:right;">% Acumulado</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($panorama['curva_abc'] as $abc): ?>
                                <tr data-classe="<?php echo htmlspecialchars($abc['classe']); ?>" data-nome="<?php echo htmlspecialchars(mb_strtolower($abc['item_nome'] . ' ' . $abc['categoria'], 'UTF-8')); ?>">
                                    <td>
                                        <span style="color:var(--text-light,#64748b); font-weight:700; margin-right:4px;">#<?php echo (int)$abc['posicao']; ?></span>
                                        <span class="abc-badge abc-<?php echo htmlspecialchars($abc['classe']); ?>"><?php echo htmlspecialchars($abc['classe']); ?></span>
                                    </td>
                                    <td><strong><?php echo htmlspecialchars($abc['item_nome']); ?></strong></td>
                                    <td><?php echo htmlspecialchars($abc['categoria']); ?></td>
                                    <td style="text-align:right;"><?php echo number_format($abc['qtd_vendida'], 0, ',', '.'); ?></td>
                                    <td style="text-align:right;"><?php echo $brl($abc['preco_medio']); ?></td>
                                    <td style="text-align:right;"><strong><?php echo $brl($abc['faturamento']); ?></strong></td>
                                    <td style="text-align:right; color:#ef4444;">-<?php echo $brl($abc['custo_total']); ?></td>
                                    <td style="text-align:right; color:#10b981; font-weight:800;"><?php echo $brl($abc['lucro_bruto']); ?></td>
                                    <td style="text-align:right;">
                                        <span class="fin-delta-pill <?php echo $abc['margem_pct'] >= 36 ? 'fin-delta-up' : 'fin-delta-down'; ?>">
                                            <?php echo $pct($abc['margem_pct']); ?>
                                        </span>
                                    </td>
                                    <td style="text-align:right; font-weight:700; color:var(--text-light,#64748b);">
                                        <?php echo $pct($abc['acumulado_pct']); ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- ════════════════════════════════════════════════════════════ -->
            <!-- ABA 4: MEIOS DE PAGAMENTO (MDR), SAZONALIDADE & EQUIPE       -->
            <!-- ════════════════════════════════════════════════════════════ -->
            <div class="fin-tab-pane" id="pane-meios-equipe">
                <div class="fin-grid-equal">
                    <!-- Gráfico Meios de Pagamento -->
                    <div class="fin-panel-card" style="margin-bottom:0;">
                        <div class="fin-panel-header">
                            <h3 class="fin-panel-title">
                                <i class="fas fa-wallet" style="color:#10b981;"></i>
                                Conciliação por Meio de Pagamento & Taxas MDR
                            </h3>
                            <button type="button" class="fin-mini-btn" onclick="baixarGraficoPng('paymentMethodsChart', 'Meios_Pagamento_PetCRM')">
                                <i class="fas fa-camera"></i> PNG
                            </button>
                        </div>
                        <div style="height: 250px; width: 100%; margin-bottom: 12px;">
                            <canvas id="paymentMethodsChart"></canvas>
                        </div>
                        <div class="fin-table-wrap">
                            <table class="fin-table">
                                <thead>
                                    <tr>
                                        <th>Meio / Liquidez</th>
                                        <th style="text-align:right;">Vendas</th>
                                        <th style="text-align:right;">Volume Bruto</th>
                                        <th style="text-align:right;">Taxa MDR</th>
                                        <th style="text-align:right;">Líquido Caixa</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($panorama['meios_pagamento'] as $mp): ?>
                                    <tr>
                                        <td>
                                            <i class="fas <?php echo htmlspecialchars($mp['icone']); ?>" style="color:<?php echo htmlspecialchars($mp['cor']); ?>;"></i>
                                            <strong><?php echo htmlspecialchars($mp['meio']); ?></strong>
                                            <small style="display:block; color:var(--text-light,#64748b); font-size:0.71rem;"><?php echo htmlspecialchars($mp['prazo']); ?> • Ticket <?php echo $brl($mp['ticket_medio']); ?></small>
                                        </td>
                                        <td style="text-align:right;"><?php echo (int)$mp['qtd_vendas']; ?> (<?php echo $pct($mp['participacao_pct']); ?>)</td>
                                        <td style="text-align:right;"><strong><?php echo $brl($mp['valor_bruto']); ?></strong></td>
                                        <td style="text-align:right; color:#ef4444;">
                                            <?php echo $mp['taxa_mdr_reais'] > 0 ? ('-' . $brl($mp['taxa_mdr_reais']) . ' (' . $pct($mp['taxa_mdr_pct'], 2) . ')') : 'Isento (0%)'; ?>
                                        </td>
                                        <td style="text-align:right; color:#10b981; font-weight:800;"><?php echo $brl($mp['valor_liquido']); ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- Sazonalidade por Dia da Semana + Ranking da Equipe -->
                    <div style="display:flex; flex-direction:column; gap:16px;">
                        <div class="fin-panel-card" style="margin-bottom:0;">
                            <div class="fin-panel-header">
                                <h3 class="fin-panel-title">
                                    <i class="fas fa-calendar-week" style="color:#3b82f6;"></i>
                                    Sazonalidade por Dia da Semana (Faturamento & Ticket)
                                </h3>
                                <button type="button" class="fin-mini-btn" onclick="baixarGraficoPng('weekdayChart', 'Sazonalidade_Semanal_PetCRM')">
                                    <i class="fas fa-camera"></i> PNG
                                </button>
                            </div>
                            <div style="height: 220px; width: 100%;">
                                <canvas id="weekdayChart"></canvas>
                            </div>
                        </div>

                        <div class="fin-panel-card" style="margin-bottom:0;">
                            <div class="fin-panel-header">
                                <h3 class="fin-panel-title">
                                    <i class="fas fa-user-tie" style="color:#f59e0b;"></i>
                                    Produtividade Financeira por Profissional / Equipe
                                </h3>
                            </div>
                            <div class="fin-table-wrap">
                                <table class="fin-table">
                                    <thead>
                                        <tr>
                                            <th>Profissional / Função</th>
                                            <th style="text-align:right;">Atendimentos</th>
                                            <th style="text-align:right;">Ticket Médio</th>
                                            <th style="text-align:right;">Faturamento</th>
                                            <th style="text-align:right;">Share %</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($panorama['ranking_equipe'] as $eq): ?>
                                        <tr>
                                            <td>
                                                <strong><?php echo htmlspecialchars($eq['profissional']); ?></strong>
                                                <small style="display:block; color:var(--text-light,#64748b); font-size:0.72rem;"><?php echo htmlspecialchars($eq['cargo']); ?></small>
                                            </td>
                                            <td style="text-align:right;"><?php echo (int)$eq['atendimentos']; ?></td>
                                            <td style="text-align:right;"><?php echo $brl($eq['ticket_medio']); ?></td>
                                            <td style="text-align:right; font-weight:800; color:#10b981;"><?php echo $brl($eq['faturamento']); ?></td>
                                            <td style="text-align:right; font-weight:700;"><?php echo $pct($eq['participacao_pct']); ?></td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ════════════════════════════════════════════════════════════ -->
            <!-- ABA 5: CONTAS A PAGAR, DESPESAS FIXAS & FLUXO DE SAÍDAS      -->
            <!-- ════════════════════════════════════════════════════════════ -->
            <div class="fin-tab-pane" id="pane-fluxo-despesas">
                <div class="fin-panel-card">
                    <div class="fin-panel-header">
                        <div>
                            <h3 class="fin-panel-title">
                                <i class="fas fa-file-invoice" style="color:#ef4444;"></i>
                                Gestão de Despesas Operacionais, Fornecedores (DFe) & Contas a Pagar
                            </h3>
                            <small style="color:var(--text-light,#64748b);">
                                Títulos Quitados: <strong style="color:#10b981;"><?php echo $brl($kpis['contas_pagas']); ?></strong> •
                                Títulos Pendentes: <strong style="color:#f59e0b;"><?php echo $brl($kpis['contas_pendentes']); ?></strong>
                            </small>
                        </div>
                        <button type="button" class="btn-fin-action" style="background:#0d9488; color:#fff; border-color:#0d9488;" onclick="document.getElementById('modal-nova-despesa').style.display='flex'">
                            <i class="fas fa-plus-circle"></i> Lançar Despesa / Custo Fixo
                        </button>
                    </div>

                    <div class="fin-table-wrap">
                        <table class="fin-table">
                            <thead>
                                <tr>
                                    <th>Vencimento</th>
                                    <th>Categoria</th>
                                    <th>Fornecedor / Beneficiário</th>
                                    <th>Descrição / Documento</th>
                                    <th style="text-align:right;">Crédito Trib.</th>
                                    <th style="text-align:right;">Valor (R$)</th>
                                    <th>Status</th>
                                    <th class="no-print">Ações</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($panorama['despesas_lista'] as $cp):
                                    $isPago = ($cp['status'] === 'pago');
                                ?>
                                <tr>
                                    <td><strong><?php echo date('d/m/Y', strtotime($cp['data_vencimento'])); ?></strong></td>
                                    <td>
                                        <span style="font-size:0.73rem; font-weight:700; padding:3px 8px; border-radius:8px; background:rgba(148,163,184,0.14);">
                                            <?php echo htmlspecialchars($cp['categoria_despesa'] ?? 'Fornecedores / Estoque'); ?>
                                        </span>
                                    </td>
                                    <td><?php echo htmlspecialchars($cp['fornecedor_nome']); ?></td>
                                    <td>
                                        <?php echo htmlspecialchars($cp['descricao']); ?>
                                        <?php if (!empty($cp['numero_documento'])): ?>
                                            <small style="color:var(--text-light,#64748b);"> (<?php echo htmlspecialchars($cp['numero_documento']); ?>)</small>
                                        <?php endif; ?>
                                    </td>
                                    <td style="text-align:right; color:#10b981;">
                                        <?php echo (float)$cp['credito_tributario_estimado'] > 0 ? ('+' . $brl($cp['credito_tributario_estimado'])) : '—'; ?>
                                    </td>
                                    <td style="text-align:right; font-weight:800; color:#ef4444;"><?php echo $brl($cp['valor']); ?></td>
                                    <td>
                                        <span class="fin-delta-pill <?php echo $isPago ? 'fin-delta-up' : 'fin-delta-down'; ?>">
                                            <i class="fas <?php echo $isPago ? 'fa-check-circle' : 'fa-clock'; ?>"></i>
                                            <?php echo strtoupper($cp['status']); ?>
                                        </span>
                                    </td>
                                    <td class="no-print">
                                        <div style="display:flex; gap:6px;">
                                            <button type="button" class="fin-mini-btn" onclick="alternarStatusDespesa(<?php echo (int)$cp['id']; ?>, '<?php echo $isPago ? 'pendente' : 'pago'; ?>')">
                                                <i class="fas <?php echo $isPago ? 'fa-undo' : 'fa-check'; ?>"></i>
                                                <?php echo $isPago ? 'Reabrir' : 'Dar Baixa'; ?>
                                            </button>
                                            <?php if (empty($cp['dfe_entrada_id'])): ?>
                                            <button type="button" class="fin-mini-btn" style="color:#ef4444;" onclick="excluirDespesaFin(<?php echo (int)$cp['id']; ?>)" title="Excluir lançamento manual">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

        </main>
    </div>
</div>

<!-- ════════════════════════════════════════════════════════════════════════ -->
<!-- MODAL: LANÇAR NOVA DESPESA OPERACIONAL / CUSTO FIXO                      -->
<!-- ════════════════════════════════════════════════════════════════════════ -->
<div class="modal-overlay" id="modal-nova-despesa" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.75); z-index:10050; align-items:center; justify-content:center; backdrop-filter:blur(4px);">
    <div class="modal-content" style="background:var(--bg-widget,#fff); color:var(--text-dark,#0f172a); border:1px solid var(--border-color,#cbd5e1); border-radius:16px; width:95%; max-width:500px; padding:24px;">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:14px; border-bottom:1px solid var(--border-color,#e2e8f0); padding-bottom:10px;">
            <h3 style="margin:0; font-size:1.05rem;"><i class="fas fa-plus-circle" style="color:#0d9488;"></i> Lançar Despesa Operacional no DRE</h3>
            <button type="button" onclick="document.getElementById('modal-nova-despesa').style.display='none'" style="background:none; border:none; font-size:1.4rem; color:#94a3b8; cursor:pointer;">&times;</button>
        </div>
        <form id="form-nova-despesa" onsubmit="salvarNovaDespesa(event)">
            <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px; margin-bottom:10px;">
                <div>
                    <label style="font-size:0.78rem; font-weight:700; display:block; margin-bottom:4px;">Categoria no DRE</label>
                    <select name="categoria_despesa" class="fin-filter-control" required>
                        <option value="Ocupação & Utilidades">Ocupação & Utilidades (Aluguel/Luz)</option>
                        <option value="Folha & Encargos">Folha & Encargos / Comissões</option>
                        <option value="Marketing & CRM">Marketing, Tráfego & CRM</option>
                        <option value="Sistemas & Contabilidade">Sistemas, SaaS & Contabilidade</option>
                        <option value="Fornecedores / Estoque">Fornecedores / Insumos</option>
                    </select>
                </div>
                <div>
                    <label style="font-size:0.78rem; font-weight:700; display:block; margin-bottom:4px;">Valor (R$)</label>
                    <input type="number" step="0.01" min="0.01" name="valor" placeholder="0,00" class="fin-filter-control" required>
                </div>
            </div>
            <div style="margin-bottom:10px;">
                <label style="font-size:0.78rem; font-weight:700; display:block; margin-bottom:4px;">Fornecedor / Beneficiário</label>
                <input type="text" name="fornecedor_nome" placeholder="Ex: Imobiliária Central / Meta Ads / Equipe Clínica" class="fin-filter-control" required>
            </div>
            <div style="margin-bottom:10px;">
                <label style="font-size:0.78rem; font-weight:700; display:block; margin-bottom:4px;">Descrição da Despesa</label>
                <input type="text" name="descricao" placeholder="Ex: Campanha Black Pet Week / Manutenção Autoclave" class="fin-filter-control" required>
            </div>
            <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px; margin-bottom:16px;">
                <div>
                    <label style="font-size:0.78rem; font-weight:700; display:block; margin-bottom:4px;">Data de Vencimento</label>
                    <input type="date" name="data_vencimento" value="<?php echo date('Y-m-d'); ?>" class="fin-filter-control" required>
                </div>
                <div>
                    <label style="font-size:0.78rem; font-weight:700; display:block; margin-bottom:4px;">Status Inicial</label>
                    <select name="status" class="fin-filter-control">
                        <option value="pago">Já Pago / Quitado</option>
                        <option value="pendente">Pendente a Pagar</option>
                    </select>
                </div>
            </div>
            <div style="display:flex; justify-content:flex-end; gap:8px;">
                <button type="button" class="btn-fin-action" onclick="document.getElementById('modal-nova-despesa').style.display='none'">Cancelar</button>
                <button type="submit" class="btn-fin-action" style="background:#0d9488; color:#fff; border-color:#0d9488;">
                    <i class="fas fa-save"></i> Salvar & Recalcular DRE
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ════════════════════════════════════════════════════════════════════════ -->
<!-- MODO APRESENTAÇÃO EXECUTIVA (SLIDESHOW INTERATIVO PARA SÓCIOS/DIRETORIA) -->
<!-- ════════════════════════════════════════════════════════════════════════ -->
<div class="exec-deck-overlay" id="exec-deck-modal">
    <div class="exec-deck-header">
        <div style="display:flex; align-items:center; gap:12px;">
            <div style="width:40px; height:40px; border-radius:10px; background:#10b981; display:flex; align-items:center; justify-content:center; font-size:1.2rem; color:#0f172a; font-weight:900;">
                <i class="fas fa-paw"></i>
            </div>
            <div>
                <h3 style="margin:0; font-size:1.15rem; color:#ffffff;">Apresentação Executiva de Resultados — <?php echo htmlspecialchars($nomeEscopo); ?></h3>
                <small style="color:#94a3b8;">Período: <?php echo htmlspecialchars($periodoInfo['rotulo']); ?> • Use as setas do teclado (← / →) para navegar pelos slides</small>
            </div>
        </div>
        <div style="display:flex; gap:10px; align-items:center;">
            <span id="exec-slide-indicator" style="background:rgba(16,185,129,0.2); color:#10b981; padding:5px 12px; border-radius:20px; font-size:0.82rem; font-weight:800;">
                Slide 1 de 5
            </span>
            <button type="button" class="btn-fin-action" onclick="exportarPdfExecutivo()" style="background:#1e293b; color:#fff; border-color:#334155;">
                <i class="fas fa-print"></i> Imprimir Deck A4
            </button>
            <button type="button" class="btn-fin-action" onclick="fecharModoApresentacao()" style="background:#ef4444; color:#fff; border:none;">
                <i class="fas fa-times"></i> Fechar (ESC)
            </button>
        </div>
    </div>

    <!-- SLIDE 1: SUMÁRIO EXECUTIVO & BIG NUMBERS -->
    <div class="exec-slide active" data-slide="1">
        <h2 style="font-size:1.6rem; margin:0 0 18px 0; color:#38bdf8;">1. Sumário Executivo & Indicadores-Chave (KPIs)</h2>
        <div style="display:grid; grid-template-columns:repeat(3, 1fr); gap:18px; margin-bottom:20px;">
            <div class="exec-card-dark">
                <span style="color:#94a3b8; font-size:0.8rem; text-transform:uppercase; font-weight:700;">Receita Operacional Líquida</span>
                <div style="font-size:2.1rem; font-weight:900; color:#10b981; margin:6px 0;"><?php echo $brl($kpis['receita_liquida']); ?></div>
                <div style="font-size:0.85rem; color:#cbd5e1;">Receita Bruta: <?php echo $brl($kpis['receita_bruta']); ?> (Ritmo: <?php echo ($kpis['delta_run_rate_pct'] >= 0 ? '+' : '') . $pct($kpis['delta_run_rate_pct']); ?>/dia)</div>
            </div>
            <div class="exec-card-dark">
                <span style="color:#94a3b8; font-size:0.8rem; text-transform:uppercase; font-weight:700;">Lucro Comercial / Margem Contrib.</span>
                <div style="font-size:2.1rem; font-weight:900; color:#38bdf8; margin:6px 0;"><?php echo $brl($lucroComercialClassico); ?> <small style="font-size:0.55em;">(<?php echo $pct($margemComercialClassica); ?>)</small></div>
                <div style="font-size:0.85rem; color:#cbd5e1;">Margem de Contribuição Líquida: <?php echo $brl($kpis['lucro_bruto']); ?> (<?php echo $pct($kpis['margem_bruta_pct']); ?>)</div>
            </div>
            <div class="exec-card-dark">
                <span style="color:#94a3b8; font-size:0.8rem; text-transform:uppercase; font-weight:700;">EBITDA Operacional & Caixa</span>
                <div style="font-size:2.1rem; font-weight:900; color:#a78bfa; margin:6px 0;"><?php echo $brl($kpis['ebitda_operacional']); ?> <small style="font-size:0.55em;">(<?php echo $pct($kpis['margem_ebitda_pct']); ?>)</small></div>
                <div style="font-size:0.85rem; color:#cbd5e1;">Geração Caixa c/ Créditos DFe: <strong><?php echo $brl($kpis['geracao_caixa_final']); ?></strong></div>
            </div>
            <div class="exec-card-dark">
                <span style="color:#94a3b8; font-size:0.8rem; text-transform:uppercase; font-weight:700;">Projeção de Fechamento (Forecast)</span>
                <div style="font-size:1.85rem; font-weight:900; color:#f8fafc; margin:6px 0;"><?php echo $brl($kpis['forecast_mensal']); ?></div>
                <div style="font-size:0.85rem; color:#10b981;">Média Diária: <?php echo $brl($kpis['run_rate_diario']); ?>/dia (<?php echo $pct($kpis['forecast_vs_meta_pct']); ?> da Meta)</div>
            </div>
            <div class="exec-card-dark">
                <span style="color:#94a3b8; font-size:0.8rem; text-transform:uppercase; font-weight:700;">Volume & Ticket Médio</span>
                <div style="font-size:1.85rem; font-weight:900; color:#f59e0b; margin:6px 0;"><?php echo $brl($kpis['ticket_medio']); ?></div>
                <div style="font-size:0.85rem; color:#cbd5e1;"><?php echo number_format($kpis['qtd_vendas'], 0, ',', '.'); ?> atendimentos • Ticket Híbrido: <?php echo $brl($kpis['ticket_hibrido']); ?></div>
            </div>
            <div class="exec-card-dark">
                <span style="color:#94a3b8; font-size:0.8rem; text-transform:uppercase; font-weight:700;">Liquidez Imediata (D+0) & Pix</span>
                <div style="font-size:1.85rem; font-weight:900; color:#22c55e; margin:6px 0;"><?php echo $pct($kpis['liquidez_imediata_pct']); ?></div>
                <div style="font-size:0.85rem; color:#cbd5e1;">Economia estimada de MDR: +<?php echo $brl($kpis['economia_pix_reais']); ?></div>
            </div>
        </div>
    </div>

    <!-- SLIDE 2: DRE GERENCIAL SINTÉTICO -->
    <div class="exec-slide" data-slide="2">
        <h2 style="font-size:1.6rem; margin:0 0 16px 0; color:#10b981;">2. Demonstrativo do Resultado do Exercício (DRE Executivo)</h2>
        <div class="exec-card-dark">
            <table class="fin-table" style="color:#f8fafc;">
                <thead>
                    <tr>
                        <th style="color:#94a3b8;">Cód.</th>
                        <th style="color:#94a3b8;">Conta / Rubrica DRE</th>
                        <th style="text-align:right; color:#94a3b8;">Período Atual</th>
                        <th style="text-align:right; color:#94a3b8;">% AV</th>
                        <th style="text-align:right; color:#94a3b8;">Ref. Anterior</th>
                        <th style="text-align:right; color:#94a3b8;">Δ% AH</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($panorama['dre_linhas'] as $dl):
                        if (strpos($dl['tipo'], 'detalhe') === 0) continue; // Mostra visão executiva limpa no slide
                    ?>
                    <tr>
                        <td style="color:#cbd5e1;"><code><?php echo htmlspecialchars($dl['codigo']); ?></code></td>
                        <td style="color:#ffffff; font-weight:700;"><?php echo htmlspecialchars($dl['titulo']); ?></td>
                        <td style="text-align:right; font-weight:800; color:<?php echo $dl['atual'] < 0 ? '#f87171' : '#34d399'; ?>;">
                            <?php echo ($dl['atual'] < 0 ? '-' : '') . $brl(abs($dl['atual'])); ?>
                        </td>
                        <td style="text-align:right; color:#e2e8f0;"><?php echo $pct($dl['av_pct']); ?></td>
                        <td style="text-align:right; color:#94a3b8;"><?php echo ($dl['anterior'] < 0 ? '-' : '') . $brl(abs($dl['anterior'])); ?></td>
                        <td style="text-align:right; color:#38bdf8; font-weight:700;"><?php echo ($dl['ah_pct'] >= 0 ? '+' : '') . $pct($dl['ah_pct']); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- SLIDE 3: MIX DE RECEITA & TOP CURVA ABC -->
    <div class="exec-slide" data-slide="3">
        <h2 style="font-size:1.6rem; margin:0 0 16px 0; color:#f59e0b;">3. Rentabilidade por Centro de Lucro & Top Itens Classe A</h2>
        <div style="display:grid; grid-template-columns:1fr 1.3fr; gap:18px;">
            <div class="exec-card-dark">
                <h4 style="margin:0 0 12px 0; color:#38bdf8;">Desempenho por Centro de Lucro</h4>
                <table class="fin-table">
                    <thead>
                        <tr>
                            <th style="color:#94a3b8;">Centro de Lucro</th>
                            <th style="text-align:right; color:#94a3b8;">Receita</th>
                            <th style="text-align:right; color:#94a3b8;">Lucro Bruto</th>
                            <th style="text-align:right; color:#94a3b8;">Margem</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($panorama['centros_lucro'] as $cl): ?>
                        <tr>
                            <td style="color:#fff; font-weight:700;"><?php echo htmlspecialchars($cl['centro_lucro']); ?></td>
                            <td style="text-align:right; color:#e2e8f0;"><?php echo $brl($cl['faturamento']); ?></td>
                            <td style="text-align:right; color:#10b981; font-weight:700;"><?php echo $brl($cl['lucro_bruto']); ?></td>
                            <td style="text-align:right; color:#38bdf8; font-weight:700;"><?php echo $pct($cl['margem_pct']); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="exec-card-dark">
                <h4 style="margin:0 0 12px 0; color:#10b981;">Top 8 Geradores de Caixa (Curva A de Pareto)</h4>
                <table class="fin-table">
                    <thead>
                        <tr>
                            <th style="color:#94a3b8;">Item</th>
                            <th style="text-align:right; color:#94a3b8;">Qtd</th>
                            <th style="text-align:right; color:#94a3b8;">Faturamento</th>
                            <th style="text-align:right; color:#94a3b8;">Lucro Bruto</th>
                            <th style="text-align:right; color:#94a3b8;">Margem</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach (array_slice($panorama['curva_abc'], 0, 8) as $abc): ?>
                        <tr>
                            <td style="color:#fff; font-weight:700;"><?php echo htmlspecialchars($abc['item_nome']); ?></td>
                            <td style="text-align:right; color:#cbd5e1;"><?php echo number_format($abc['qtd_vendida'], 0, ',', '.'); ?></td>
                            <td style="text-align:right; color:#e2e8f0;"><?php echo $brl($abc['faturamento']); ?></td>
                            <td style="text-align:right; color:#10b981; font-weight:700;"><?php echo $brl($abc['lucro_bruto']); ?></td>
                            <td style="text-align:right; color:#f59e0b; font-weight:700;"><?php echo $pct($abc['margem_pct']); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- SLIDE 4: MEIOS DE PAGAMENTO & RANKING DA EQUIPE -->
    <div class="exec-slide" data-slide="4">
        <h2 style="font-size:1.6rem; margin:0 0 16px 0; color:#a78bfa;">4. Meios de Pagamento (MDR) & Performance da Equipe</h2>
        <div style="display:grid; grid-template-columns:1fr 1fr; gap:18px;">
            <div class="exec-card-dark">
                <h4 style="margin:0 0 12px 0; color:#10b981;">Conciliação Financeira por Meio de Pagamento</h4>
                <table class="fin-table">
                    <thead>
                        <tr>
                            <th style="color:#94a3b8;">Meio</th>
                            <th style="text-align:right; color:#94a3b8;">Share</th>
                            <th style="text-align:right; color:#94a3b8;">Bruto</th>
                            <th style="text-align:right; color:#94a3b8;">Custo MDR</th>
                            <th style="text-align:right; color:#94a3b8;">Líquido</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($panorama['meios_pagamento'] as $mp): ?>
                        <tr>
                            <td style="color:#fff; font-weight:700;"><?php echo htmlspecialchars($mp['meio']); ?></td>
                            <td style="text-align:right; color:#cbd5e1;"><?php echo $pct($mp['participacao_pct']); ?></td>
                            <td style="text-align:right; color:#e2e8f0;"><?php echo $brl($mp['valor_bruto']); ?></td>
                            <td style="text-align:right; color:#f87171;">-<?php echo $brl($mp['taxa_mdr_reais']); ?></td>
                            <td style="text-align:right; color:#10b981; font-weight:800;"><?php echo $brl($mp['valor_liquido']); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="exec-card-dark">
                <h4 style="margin:0 0 12px 0; color:#38bdf8;">Ranking de Produtividade da Equipe</h4>
                <table class="fin-table">
                    <thead>
                        <tr>
                            <th style="color:#94a3b8;">Profissional</th>
                            <th style="text-align:right; color:#94a3b8;">Vendas</th>
                            <th style="text-align:right; color:#94a3b8;">Ticket Médio</th>
                            <th style="text-align:right; color:#94a3b8;">Receita</th>
                            <th style="text-align:right; color:#94a3b8;">Share</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($panorama['ranking_equipe'] as $eq): ?>
                        <tr>
                            <td style="color:#fff; font-weight:700;"><?php echo htmlspecialchars($eq['profissional']); ?> <small style="color:#94a3b8;">(<?php echo htmlspecialchars($eq['cargo']); ?>)</small></td>
                            <td style="text-align:right; color:#cbd5e1;"><?php echo (int)$eq['atendimentos']; ?></td>
                            <td style="text-align:right; color:#e2e8f0;"><?php echo $brl($eq['ticket_medio']); ?></td>
                            <td style="text-align:right; color:#10b981; font-weight:800;"><?php echo $brl($eq['faturamento']); ?></td>
                            <td style="text-align:right; color:#f59e0b; font-weight:700;"><?php echo $pct($eq['participacao_pct']); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- SLIDE 5: DIAGNÓSTICO ESTRATÉGICO & PLANO DE AÇÃO -->
    <div class="exec-slide" data-slide="5">
        <h2 style="font-size:1.6rem; margin:0 0 16px 0; color:#10b981;">5. Diagnóstico Estratégico & Recomendações para a Diretoria</h2>
        <div style="display:grid; grid-template-columns:1fr 1fr; gap:18px;">
            <?php foreach ($panorama['insights'] as $ins): ?>
            <div class="exec-card-dark" style="border-left: 5px solid <?php echo htmlspecialchars($ins['cor']); ?>;">
                <span style="color:<?php echo htmlspecialchars($ins['cor']); ?>; font-size:0.8rem; font-weight:800; text-transform:uppercase;">
                    <i class="fas <?php echo htmlspecialchars($ins['icone']); ?>"></i> <?php echo htmlspecialchars($ins['tag']); ?>
                </span>
                <h3 style="color:#fff; font-size:1.15rem; margin:8px 0;"><?php echo htmlspecialchars($ins['titulo']); ?></h3>
                <p style="color:#cbd5e1; font-size:0.92rem; line-height:1.5; margin:0 0 12px 0;"><?php echo htmlspecialchars($ins['descricao']); ?></p>
                <div style="display:inline-block; background:rgba(255,255,255,0.08); color:#38bdf8; padding:6px 12px; border-radius:8px; font-weight:800; font-size:0.85rem;">
                    <?php echo htmlspecialchars($ins['metrica']); ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="exec-deck-footer">
        <button type="button" class="btn-fin-action" onclick="navegarSlideExec(-1)" style="background:#1e293b; color:#fff; border-color:#334155;">
            <i class="fas fa-arrow-left"></i> Slide Anterior
        </button>
        <div style="display:flex; gap:8px;">
            <?php for ($s = 1; $s <= 5; $s++): ?>
                <button type="button" class="fin-mini-btn exec-dot-btn <?php echo $s === 1 ? 'active' : ''; ?>" onclick="irParaSlideExec(<?php echo $s; ?>)">
                    <?php echo $s; ?>
                </button>
            <?php endfor; ?>
        </div>
        <button type="button" class="btn-fin-action btn-fin-presentation" onclick="navegarSlideExec(1)">
            Próximo Slide <i class="fas fa-arrow-right"></i>
        </button>
    </div>
</div>

<script>
// ============================================================================
// DADOS DO SERVIDOR PARA OS GRÁFICOS E EXPORTAÇÕES EXECUTIVAS
// ============================================================================
const FIN_SERIES = <?php echo json_encode($seriesDia, JSON_UNESCAPED_UNICODE); ?>;
const FIN_KPIS = <?php echo json_encode($kpis, JSON_UNESCAPED_UNICODE); ?>;
const FIN_CENTROS = <?php echo json_encode($panorama['centros_lucro'], JSON_UNESCAPED_UNICODE); ?>;
const FIN_PAGAMENTOS = <?php echo json_encode($panorama['meios_pagamento'], JSON_UNESCAPED_UNICODE); ?>;
const FIN_SEMANAL = <?php echo json_encode($panorama['sazonalidade_semanal'], JSON_UNESCAPED_UNICODE); ?>;
const FIN_ESCOPO = <?php echo json_encode($nomeEscopo, JSON_UNESCAPED_UNICODE); ?>;
const FIN_PERIODO = <?php echo json_encode($periodoInfo['rotulo'], JSON_UNESCAPED_UNICODE); ?>;

const fmtBRL = (v) => new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(Number(v || 0));

function obterCoresTemaChart() {
    const isDark = document.documentElement.classList.contains('dark-theme');
    return {
        textColor: isDark ? '#cbd5e1' : '#475569',
        gridColor: isDark ? 'rgba(148, 163, 184, 0.12)' : 'rgba(148, 163, 184, 0.22)',
        bgExport: isDark ? '#0f172a' : '#ffffff'
    };
}

let chartMain = null;
let chartWaterfall = null;
let chartCatDoughnut = null;
let chartCatMargin = null;
let chartPayments = null;
let chartWeekday = null;

function inicializarGraficosFinanceiros() {
    const tema = obterCoresTemaChart();

    // 1. Gráfico Principal de Evolução Diária
    const ctxMain = document.getElementById('financeMainChart').getContext('2d');
    chartMain = new Chart(ctxMain, {
        type: 'bar',
        data: {
            labels: FIN_SERIES.labels,
            datasets: [
                {
                    label: 'Receita Líquida (R$)',
                    data: FIN_SERIES.receita_liq,
                    backgroundColor: 'rgba(16, 185, 129, 0.68)',
                    borderColor: '#10b981',
                    borderWidth: 1,
                    borderRadius: 5,
                    order: 3
                },
                {
                    label: 'Lucro Bruto (R$)',
                    data: FIN_SERIES.lucro_bruto,
                    type: 'line',
                    borderColor: '#38bdf8',
                    backgroundColor: 'rgba(56, 189, 248, 0.18)',
                    borderWidth: 2.5,
                    pointRadius: 3.5,
                    tension: 0.32,
                    fill: false,
                    order: 1
                },
                {
                    label: 'CMV + CSP + Impostos (R$)',
                    data: FIN_SERIES.custos,
                    type: 'line',
                    borderColor: '#f59e0b',
                    borderDash: [5, 5],
                    borderWidth: 2,
                    pointRadius: 2.5,
                    tension: 0.3,
                    fill: false,
                    order: 2
                }
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            plugins: {
                legend: { labels: { color: tema.textColor, font: { weight: '600' } } },
                tooltip: {
                    callbacks: {
                        label: (ctx) => `${ctx.dataset.label}: ${fmtBRL(ctx.parsed.y)}`
                    }
                }
            },
            scales: {
                x: { ticks: { color: tema.textColor }, grid: { display: false } },
                y: {
                    beginAtZero: true,
                    ticks: {
                        color: tema.textColor,
                        callback: (v) => 'R$ ' + Number(v).toLocaleString('pt-BR')
                    },
                    grid: { color: tema.gridColor }
                }
            }
        }
    });

    // 2. Gráfico Cascata DRE (Ponte de Resultado)
    const ctxWf = document.getElementById('dreWaterfallChart').getContext('2d');
    chartWaterfall = new Chart(ctxWf, {
        type: 'bar',
        data: {
            labels: ['Rec. Bruta', '(-) Desc.', 'Rec. Líquida', '(-) Impostos', '(-) CMV/CSP', 'Lucro Bruto', '(-) MDR/Fixos', 'EBITDA Final'],
            datasets: [{
                label: 'Composição do Resultado (R$)',
                data: [
                    FIN_KPIS.receita_bruta,
                    -FIN_KPIS.desconto_total,
                    FIN_KPIS.receita_liquida,
                    -FIN_KPIS.impostos_sobre_vendas,
                    -FIN_KPIS.custo_direto_total,
                    FIN_KPIS.lucro_bruto,
                    -(FIN_KPIS.taxa_mdr_estimada + FIN_KPIS.despesas_fixas),
                    FIN_KPIS.ebitda_operacional
                ],
                backgroundColor: [
                    '#10b981',
                    '#f59e0b',
                    '#3b82f6',
                    '#ef4444',
                    '#f97316',
                    '#0d9488',
                    '#ec4899',
                    '#8b5cf6'
                ],
                borderRadius: 6
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { display: false },
                tooltip: {
                    callbacks: {
                        label: (ctx) => fmtBRL(ctx.parsed.y)
                    }
                }
            },
            scales: {
                x: { ticks: { color: tema.textColor, font: { size: 11, weight: '600' } }, grid: { display: false } },
                y: {
                    ticks: {
                        color: tema.textColor,
                        callback: (v) => 'R$ ' + (Number(v) / 1000).toFixed(0) + 'k'
                    },
                    grid: { color: tema.gridColor }
                }
            }
        }
    });

    // 3. Gráfico Rosca: Centros de Lucro
    const ctxCatD = document.getElementById('categoryDoughnutChart').getContext('2d');
    chartCatDoughnut = new Chart(ctxCatD, {
        type: 'doughnut',
        data: {
            labels: FIN_CENTROS.map(c => `${c.centro_lucro} (${c.participacao_pct}%)`),
            datasets: [{
                data: FIN_CENTROS.map(c => c.faturamento),
                backgroundColor: FIN_CENTROS.map(c => c.cor),
                borderWidth: 2
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { position: 'right', labels: { color: tema.textColor, boxWidth: 14 } },
                tooltip: { callbacks: { label: (ctx) => `${ctx.label}: ${fmtBRL(ctx.parsed)}` } }
            }
        }
    });

    // 4. Gráfico Lucro Bruto & Margem por Categoria
    const ctxCatM = document.getElementById('categoryMarginChart').getContext('2d');
    chartCatMargin = new Chart(ctxCatM, {
        type: 'bar',
        data: {
            labels: FIN_CENTROS.map(c => c.centro_lucro),
            datasets: [
                {
                    label: 'Lucro Bruto (R$)',
                    data: FIN_CENTROS.map(c => c.lucro_bruto),
                    backgroundColor: 'rgba(16, 185, 129, 0.75)',
                    borderRadius: 5,
                    yAxisID: 'y'
                },
                {
                    label: 'Margem Bruta (%)',
                    data: FIN_CENTROS.map(c => c.margem_pct),
                    type: 'line',
                    borderColor: '#f59e0b',
                    backgroundColor: '#f59e0b',
                    borderWidth: 2.5,
                    yAxisID: 'y1'
                }
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { labels: { color: tema.textColor } }
            },
            scales: {
                x: { ticks: { color: tema.textColor }, grid: { display: false } },
                y: {
                    position: 'left',
                    ticks: { color: tema.textColor, callback: (v) => 'R$ ' + (v / 1000).toFixed(0) + 'k' },
                    grid: { color: tema.gridColor }
                },
                y1: {
                    position: 'right',
                    min: 0,
                    max: 100,
                    ticks: { color: '#f59e0b', callback: (v) => v + '%' },
                    grid: { display: false }
                }
            }
        }
    });

    // 5. Gráfico Meios de Pagamento
    const ctxPay = document.getElementById('paymentMethodsChart').getContext('2d');
    chartPayments = new Chart(ctxPay, {
        type: 'bar',
        data: {
            labels: FIN_PAGAMENTOS.map(p => p.meio),
            datasets: [
                {
                    label: 'Valor Líquido Caixa (R$)',
                    data: FIN_PAGAMENTOS.map(p => p.valor_liquido),
                    backgroundColor: FIN_PAGAMENTOS.map(p => p.cor),
                    borderRadius: 6
                }
            ]
        },
        options: {
            indexAxis: 'y',
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { display: false },
                tooltip: { callbacks: { label: (ctx) => fmtBRL(ctx.parsed.x) } }
            },
            scales: {
                x: { ticks: { color: tema.textColor, callback: (v) => 'R$ ' + (v / 1000).toFixed(0) + 'k' }, grid: { color: tema.gridColor } },
                y: { ticks: { color: tema.textColor, font: { weight: '700' } }, grid: { display: false } }
            }
        }
    });

    // 6. Gráfico Sazonalidade por Dia da Semana
    const ctxWeek = document.getElementById('weekdayChart').getContext('2d');
    chartWeekday = new Chart(ctxWeek, {
        type: 'bar',
        data: {
            labels: FIN_SEMANAL.map(s => s.dia_semana),
            datasets: [
                {
                    label: 'Faturamento por Dia da Semana (R$)',
                    data: FIN_SEMANAL.map(s => s.faturamento),
                    backgroundColor: 'rgba(59, 130, 246, 0.72)',
                    borderRadius: 5
                }
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { display: false },
                tooltip: {
                    callbacks: {
                        label: (ctx) => {
                            const row = FIN_SEMANAL[ctx.dataIndex];
                            return `${fmtBRL(ctx.parsed.y)} (${row.vendas} vendas • Ticket ${fmtBRL(row.ticket_medio)})`;
                        }
                    }
                }
            },
            scales: {
                x: { ticks: { color: tema.textColor }, grid: { display: false } },
                y: { ticks: { color: tema.textColor, callback: (v) => 'R$ ' + (v / 1000).toFixed(0) + 'k' }, grid: { color: tema.gridColor } }
            }
        }
    });
}

// Alterna os modos de visualização do gráfico principal
function mudarModoGraficoPrincipal(modo, btnEl) {
    if (btnEl) {
        btnEl.parentElement.querySelectorAll('.fin-mini-btn').forEach(b => b.classList.remove('active'));
        btnEl.classList.add('active');
    }
    if (!chartMain) return;

    if (modo === 'mix') {
        chartMain.data.datasets = [
            {
                label: 'Varejo Produtos (R$)',
                data: FIN_SERIES.receita_prod,
                backgroundColor: 'rgba(16, 185, 129, 0.75)',
                borderRadius: 4
            },
            {
                label: 'Clínica & Banho/Tosa (R$)',
                data: FIN_SERIES.receita_serv,
                backgroundColor: 'rgba(59, 130, 246, 0.80)',
                borderRadius: 4
            }
        ];
    } else if (modo === 'acumulado') {
        const metaLinha = FIN_SERIES.labels.map((_, idx) =>
            Math.round((FIN_KPIS.meta_mensal / Math.max(1, FIN_SERIES.labels.length)) * (idx + 1))
        );
        chartMain.data.datasets = [
            {
                label: 'Faturamento Acumulado no Período (R$)',
                data: FIN_SERIES.acumulado,
                type: 'line',
                borderColor: '#10b981',
                backgroundColor: 'rgba(16, 185, 129, 0.18)',
                borderWidth: 3,
                fill: true,
                tension: 0.25
            },
            {
                label: 'Trajetória Ideal da Meta (R$)',
                data: metaLinha,
                type: 'line',
                borderColor: '#f59e0b',
                borderDash: [6, 6],
                borderWidth: 2,
                fill: false
            }
        ];
    } else {
        chartMain.data.datasets = [
            {
                label: 'Receita Líquida (R$)',
                data: FIN_SERIES.receita_liq,
                backgroundColor: 'rgba(16, 185, 129, 0.68)',
                borderColor: '#10b981',
                borderWidth: 1,
                borderRadius: 5,
                order: 3
            },
            {
                label: 'Lucro Bruto (R$)',
                data: FIN_SERIES.lucro_bruto,
                type: 'line',
                borderColor: '#38bdf8',
                borderWidth: 2.5,
                tension: 0.32,
                order: 1
            },
            {
                label: 'CMV + CSP + Impostos (R$)',
                data: FIN_SERIES.custos,
                type: 'line',
                borderColor: '#f59e0b',
                borderDash: [5, 5],
                borderWidth: 2,
                tension: 0.3,
                order: 2
            }
        ];
    }
    chartMain.update();
}

// Alternância de Abas
function alternarAbaFin(abaId, btnEl) {
    document.querySelectorAll('.fin-tab-pane').forEach(p => p.classList.remove('active'));
    document.querySelectorAll('.fin-tab-btn').forEach(b => b.classList.remove('active'));
    const pane = document.getElementById('pane-' + abaId);
    if (pane) pane.classList.add('active');
    if (btnEl) btnEl.classList.add('active');
}

// Filtro de Período Personalizado
function aoMudarPeriodoPreset(val) {
    const showCustom = (val === 'custom');
    document.getElementById('box-dt-ini').style.display = showCustom ? '' : 'none';
    document.getElementById('box-dt-fim').style.display = showCustom ? '' : 'none';
    if (!showCustom) {
        document.getElementById('form-filtros-fin').submit();
    }
}

// Filtro da Tabela Curva ABC
let classeAbcAtiva = 'TODOS';
function filtrarClasseAbc(classe, btnEl) {
    classeAbcAtiva = classe;
    if (btnEl) {
        btnEl.parentElement.querySelectorAll('.fin-mini-btn').forEach(b => b.classList.remove('active'));
        btnEl.classList.add('active');
    }
    filtrarTabelaAbc();
}
function filtrarTabelaAbc() {
    const termo = (document.getElementById('inp-busca-abc')?.value || '').toLowerCase().trim();
    document.querySelectorAll('#tabela-curva-abc tbody tr').forEach(tr => {
        const cl = tr.getAttribute('data-classe');
        const nm = tr.getAttribute('data-nome') || '';
        const okClasse = (classeAbcAtiva === 'TODOS' || cl === classeAbcAtiva);
        const okTermo = (!termo || nm.includes(termo));
        tr.style.display = (okClasse && okTermo) ? '' : 'none';
    });
}

// Download de Qualquer Gráfico em PNG de Alta Resolução (Pronto para PowerPoint / Slides)
function baixarGraficoPng(canvasId, nomeArquivo) {
    const canvas = document.getElementById(canvasId);
    if (!canvas) return;
    const tempCanvas = document.createElement('canvas');
    tempCanvas.width = canvas.width;
    tempCanvas.height = canvas.height;
    const tCtx = tempCanvas.getContext('2d');
    const tema = obterCoresTemaChart();
    tCtx.fillStyle = tema.bgExport;
    tCtx.fillRect(0, 0, tempCanvas.width, tempCanvas.height);
    tCtx.drawImage(canvas, 0, 0);

    const link = document.createElement('a');
    link.download = `${nomeArquivo}_${new Date().toISOString().slice(0,10)}.png`;
    link.href = tempCanvas.toDataURL('image/png', 1.0);
    link.click();
}

// Exportar Relatório Executivo PDF / A4
function exportarPdfExecutivo() {
    window.print();
}

// Copiar Resumo Executivo Formatado para WhatsApp / Diretoria
function copiarResumoExecutivo() {
    const texto = [
        `📊 *BOLETIM EXECUTIVO FINANCEIRO — ${FIN_ESCOPO.toUpperCase()}*`,
        `📅 *Período:* ${FIN_PERIODO}`,
        ``,
        `💰 *Receita Bruta:* ${fmtBRL(FIN_KPIS.receita_bruta)}`,
        `🏷️ *Descontos Concedidos (Promo/VIP):* -${fmtBRL(FIN_KPIS.desconto_total)} (${FIN_KPIS.indice_desconto_pct}% | ROI ${FIN_KPIS.roi_descontos}x)`,
        `✅ *Faturamento Líquido (PDV):* ${fmtBRL(FIN_KPIS.receita_liquida)} (${FIN_KPIS.qtd_vendas} atendimentos)`,
        `📈 *Margem de Contribuição Bruta:* ${fmtBRL(FIN_KPIS.lucro_bruto)} (${FIN_KPIS.margem_bruta_pct}%)`,
        `🏛️ *EBITDA Operacional:* ${fmtBRL(FIN_KPIS.ebitda_operacional)} (Margem EBITDA: ${FIN_KPIS.margem_ebitda_pct}%)`,
        `💵 *Geração Líquida de Caixa (+DFe):* ${fmtBRL(FIN_KPIS.geracao_caixa_final)}`,
        ``,
        `🛒 *Ticket Médio Geral:* ${fmtBRL(FIN_KPIS.ticket_medio)} (Cesta Híbrida: ${fmtBRL(FIN_KPIS.ticket_hibrido)})`,
        `⚡ *Liquidez Imediata (Pix/D+0):* ${FIN_KPIS.liquidez_imediata_pct}% (Economia MDR: +${fmtBRL(FIN_KPIS.economia_pix_reais)})`,
        `🚀 *Ritmo Diário:* ${fmtBRL(FIN_KPIS.run_rate_diario)}/dia (${FIN_KPIS.delta_run_rate_pct >= 0 ? '+' : ''}${FIN_KPIS.delta_run_rate_pct}% vs período anterior)`,
        `🎯 *Projeção Mensal (Forecast):* ${fmtBRL(FIN_KPIS.forecast_mensal)}`
    ].join('\n');

    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(texto).then(() => {
            const btn = document.getElementById('btn-copiar-resumo');
            const orig = btn.innerHTML;
            btn.innerHTML = '<i class="fas fa-check" style="color:#10b981;"></i> Copiado!';
            setTimeout(() => { btn.innerHTML = orig; }, 2400);
        });
    }
}

// ============================================================================
// MODO APRESENTAÇÃO EXECUTIVA (SLIDESHOW INTERATIVO)
// ============================================================================
let slideExecAtual = 1;
const totalSlidesExec = 5;

function abrirModoApresentacao() {
    document.getElementById('exec-deck-modal').style.display = 'flex';
    irParaSlideExec(1);
}
function fecharModoApresentacao() {
    document.getElementById('exec-deck-modal').style.display = 'none';
}
function irParaSlideExec(num) {
    slideExecAtual = Math.max(1, Math.min(totalSlidesExec, num));
    document.querySelectorAll('.exec-slide').forEach(s => {
        s.classList.toggle('active', Number(s.getAttribute('data-slide')) === slideExecAtual);
    });
    document.querySelectorAll('.exec-dot-btn').forEach((b, idx) => {
        b.classList.toggle('active', (idx + 1) === slideExecAtual);
    });
    const ind = document.getElementById('exec-slide-indicator');
    if (ind) ind.textContent = `Slide ${slideExecAtual} de ${totalSlidesExec}`;
}
function navegarSlideExec(delta) {
    let prox = slideExecAtual + delta;
    if (prox > totalSlidesExec) prox = 1;
    if (prox < 1) prox = totalSlidesExec;
    irParaSlideExec(prox);
}

document.addEventListener('keydown', (ev) => {
    const deck = document.getElementById('exec-deck-modal');
    if (!deck || deck.style.display !== 'flex') return;
    if (ev.key === 'Escape') fecharModoApresentacao();
    if (ev.key === 'ArrowRight') navegarSlideExec(1);
    if (ev.key === 'ArrowLeft') navegarSlideExec(-1);
});

// ============================================================================
// GESTÃO AJAX DE DESPESAS / CONTAS A PAGAR
// ============================================================================
function salvarNovaDespesa(ev) {
    ev.preventDefault();
    const form = document.getElementById('form-nova-despesa');
    const fd = new FormData(form);
    fd.append('acao_fin', 'salvar_despesa');

    fetch('relatorio_financeiro.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(res => {
            if (res.success) {
                window.location.reload();
            } else {
                alert(res.message || 'Erro ao salvar despesa.');
            }
        });
}

function alternarStatusDespesa(id, novoStatus) {
    const fd = new FormData();
    fd.append('acao_fin', 'baixar_despesa');
    fd.append('despesa_id', id);
    fd.append('novo_status', novoStatus);

    fetch('relatorio_financeiro.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(res => {
            if (res.success) window.location.reload();
        });
}

function excluirDespesaFin(id) {
    if (!confirm('Deseja realmente remover este lançamento de despesa?')) return;
    const fd = new FormData();
    fd.append('acao_fin', 'excluir_despesa');
    fd.append('despesa_id', id);

    fetch('relatorio_financeiro.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(res => {
            if (res.success) window.location.reload();
        });
}

document.addEventListener('DOMContentLoaded', () => {
    inicializarGraficosFinanceiros();
    window.addEventListener('petcrm:theme-change', () => {
        [chartMain, chartWaterfall, chartCatDoughnut, chartCatMargin, chartPayments, chartWeekday].forEach(c => {
            if (c) c.destroy();
        });
        inicializarGraficosFinanceiros();
    });
});
</script>

<?php include 'includes/_footer.php'; ?>
