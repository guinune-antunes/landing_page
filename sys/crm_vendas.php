<?php
require 'includes/verifica_login.php';
require 'conexao.php';
require_once __DIR__ . '/includes/unidades.php';
require_once __DIR__ . '/includes/motor_nutricional.php'; // Motor de cálculo de Necessidade Energética (NE)
require_once __DIR__ . '/includes/motor_fidelidade.php';  // Motor de pontuação / regras do Gestor

$cargo = $_SESSION['usuario_cargo'] ?? '';
$isGestorCrm = in_array($cargo, ['Gerente', 'Admin'], true);
$id_loja = (int)($_SESSION['instituicao_id'] ?? 0);
$id_loja_fid = obterInstituicaoFidelidade($pdo, $id_loja);
$ids_clientes = obterInstituicoesClientes($pdo, $id_loja);
$in_cli = implode(',', array_map('intval', $ids_clientes ?: [$id_loja]));

crmGarantirColunasContatoOportunidade($pdo);
crmGarantirColunasBlacklistCliente($pdo);
$cfgPontuacaoCrm = crmObterConfigPontuacaoAtividades($pdo, (int)$id_loja_fid);
$ptsDescontoGestor = max(0, (int)($cfgPontuacaoCrm['pts_desconto_nao_respondeu'] ?? 15));

$pageTitle = 'CRM - Previsão & Reposição de Ração';
$paginaAtiva = 'crm_vendas';
include 'includes/_head.php';

$hoje = new DateTime();
$abaAtiva = $_GET['aba'] ?? 'quentes'; // 'quentes', 'todas', 'historico'
if (!in_array($abaAtiva, ['quentes', 'todas', 'historico'], true)) {
    $abaAtiva = 'quentes';
}
$statusInicialUrl = trim((string)($_GET['status_crm'] ?? 'todos'));
$tierInicialUrl   = trim((string)($_GET['tier_crm'] ?? 'todos'));

// 1. Busca oportunidades de venda com dados técnicos do pet, do produto, carteira CRM e status de Blacklist
$sql = "SELECT o.id, o.data_compra, o.status, o.cliente_id, o.pet_id, o.produto_id,
               COALESCE(o.tentativas_sem_resposta, 0) AS tentativas_sem_resposta,
               o.ultimo_contato_sem_resposta,
               o.observacao_contato,
               c.nome_completo, c.telefone, c.email,
               COALESCE(c.crm_blacklist, 0) AS crm_blacklist,
               c.crm_blacklist_motivo, c.crm_blacklist_em, c.crm_blacklist_por,
               COALESCE(cf.pontos_acumulados, 0) AS pontos_acumulados,
               COALESCE(cf.tier_atual, '') AS tier_atual,
               COALESCE(cf.saldo_cashback, 0.00) AS saldo_cashback,
               COALESCE(cf.selos_atuais, 0) AS selos_atuais,
               p.nome AS pet_nome, p.especie, p.raca, p.peso_kg, p.fator_manutencao, p.porte,
               prod.nome_produto, prod.marca, prod.preco_venda, prod.tamanho_embalagem_kg, prod.energia_metabolizavel_kg
        FROM oportunidades_venda o
        JOIN clientes c ON o.cliente_id = c.id
        LEFT JOIN cliente_fidelidade cf ON cf.cliente_id = c.id AND cf.instituicao_id = ?
        JOIN pets p ON o.pet_id = p.id
        JOIN produtos prod ON o.produto_id = prod.id
        WHERE o.instituicao_id = ?
        ORDER BY o.data_compra DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute([$id_loja_fid, $id_loja]);
$todasOportunidades = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Carrega configuração de tiers dinâmicos (10+ níveis configuráveis por pontuação)
$stCfgFidCrm = $pdo->prepare("SELECT tiers_config FROM fidelidade_config WHERE instituicao_id = ? LIMIT 1");
$stCfgFidCrm->execute([$id_loja_fid]);
$cfgFidCrmRow = $stCfgFidCrm->fetch(PDO::FETCH_ASSOC) ?: [];
$tiersConfigAtivosCrm = crmObterTiersConfigurados($cfgFidCrmRow, true);
$tiersConfigTodosCrm  = crmObterTiersConfigurados($cfgFidCrmRow, false);
$mapaMetaTiersCrm = [];
foreach ($tiersConfigTodosCrm as $tMeta) {
    $mapaMetaTiersCrm[$tMeta['slug']] = $tMeta;
}

// Helper dinâmico para classificar Tier VIP (suporta todos os 10+ níveis e personalizados)
$classificarTier = static function ($tierRaw) use ($mapaMetaTiersCrm): array {
    $tierRaw = trim((string)$tierRaw);
    if ($tierRaw === '') {
        return ['sem_carteira', 'Sem Carteira'];
    }
    $slug = crmSlugTier($tierRaw);
    if (isset($mapaMetaTiersCrm[$slug])) {
        return [$slug, (string)$mapaMetaTiersCrm[$slug]['nome']];
    }
    return [$slug, $tierRaw];
};

// Contadores para KPIs e filtros
$kpiVencidas = 0;
$kpiCriticas = 0;
$kpiIdeais = 0;
$kpiEmUso = 0;
$kpiSemResposta = 0;
$kpiReceitaPotencial = 0.0;
$kpiResolvidas = 0;

$listaExibicao = [];
$melhorOpBlacklistPorCli = [];

foreach ($todasOportunidades as $v) {
    // Cálculo da duração via Motor Nutricional
    $dias_duracao = calcularDiasRacao(
        $v['peso_kg'],
        $v['fator_manutencao'],
        $v['energia_metabolizavel_kg'],
        $v['tamanho_embalagem_kg']
    );

    if (!$dias_duracao || $dias_duracao <= 0) {
        $dias_duracao = 30;
    }

    $data_compra = new DateTime($v['data_compra']);
    $data_fim_prevista = clone $data_compra;
    $data_fim_prevista->modify("+{$dias_duracao} days");

    $diff = $hoje->diff($data_fim_prevista);
    $dias_restantes = $diff->invert ? -$diff->days : $diff->days;

    $ner = 70 * pow((float)$v['peso_kg'], 0.75);
    $ned = $ner * (float)$v['fator_manutencao'];
    $consumo_dia_g = $v['energia_metabolizavel_kg'] > 0 ? round(($ned / (float)$v['energia_metabolizavel_kg']) * 1000) : 0;

    $diffCompra = $data_compra->diff($hoje);
    $dias_decorridos = $diffCompra->invert ? 0 : $diffCompra->days;
    $percentual_consumido = min(100, max(0, round(($dias_decorridos / $dias_duracao) * 100)));

    $v['dias_duracao'] = (int)$dias_duracao;
    $v['dias_restantes'] = (int)$dias_restantes;
    $v['dias_decorridos'] = (int)$dias_decorridos;
    $v['percentual_consumido'] = (int)$percentual_consumido;
    $v['consumo_dia_g'] = (int)$consumo_dia_g;
    $v['data_fim_formatada'] = $data_fim_prevista->format('d/m/Y');
    $v['data_compra_formatada'] = $data_compra->format('d/m/Y');
    $v['tentativas_sem_resposta'] = (int)($v['tentativas_sem_resposta'] ?? 0);
    $v['ultimo_contato_fmt'] = !empty($v['ultimo_contato_sem_resposta'])
        ? date('d/m/Y H:i', strtotime($v['ultimo_contato_sem_resposta']))
        : '';

    $v['crm_blacklist'] = (int)($v['crm_blacklist'] ?? 0);
    $v['crm_blacklist_motivo'] = trim((string)($v['crm_blacklist_motivo'] ?? ''));
    $v['crm_blacklist_em_fmt'] = !empty($v['crm_blacklist_em'])
        ? date('d/m/Y H:i', strtotime($v['crm_blacklist_em']))
        : '';
    $v['crm_blacklist_por'] = trim((string)($v['crm_blacklist_por'] ?? ''));
    $v['sem_oportunidade'] = 0;
    $v['is_blacklist_only'] = 0;
    $v['is_blacklist_primary'] = 0;

    // Classificação canônica do status CRM do card
    if ($v['status'] === 'Venda Fechada') {
        $v['status_crm_key'] = 'venda_fechada';
    } elseif ($v['status'] === 'Cancelado') {
        $v['status_crm_key'] = 'cancelado';
    } elseif ($dias_restantes < 0) {
        $v['status_crm_key'] = 'esgotada';
    } elseif ($dias_restantes <= 3) {
        $v['status_crm_key'] = 'critica';
    } elseif ($dias_restantes <= 7) {
        $v['status_crm_key'] = 'ideal';
    } else {
        $v['status_crm_key'] = 'em_uso';
    }

    // Classificação canônica do Tier VIP
    [$tKey, $tLbl] = $classificarTier($v['tier_atual'] ?? '');
    $v['tier_key'] = $tKey;
    $v['tier_label'] = $tLbl;

    // Guarda a oportunidade mais relevante caso o cliente esteja em Blacklist
    if ($v['crm_blacklist'] === 1) {
        $cidBl = (int)$v['cliente_id'];
        if (!isset($melhorOpBlacklistPorCli[$cidBl])) {
            $melhorOpBlacklistPorCli[$cidBl] = $v;
        }
    }

    // Categorização dos KPIs (clientes em Blacklist ficam protegidos fora das filas ativas de cobrança/venda)
    if ($v['status'] === 'Pendente') {
        if ($v['crm_blacklist'] === 0) {
            if ($v['tentativas_sem_resposta'] > 0) {
                $kpiSemResposta++;
            }
            if ($dias_restantes < 0) {
                $kpiVencidas++;
                $kpiReceitaPotencial += (float)$v['preco_venda'];
            } elseif ($dias_restantes <= 3) {
                $kpiCriticas++;
                $kpiReceitaPotencial += (float)$v['preco_venda'];
            } elseif ($dias_restantes <= 7) {
                $kpiIdeais++;
                $kpiReceitaPotencial += (float)$v['preco_venda'];
            } else {
                $kpiEmUso++;
            }
        }
    } else {
        $kpiResolvidas++;
    }

    // Filtragem por Aba
    if ($abaAtiva === 'quentes') {
        if ($v['status'] === 'Pendente' && $dias_restantes <= 7) {
            $listaExibicao[] = $v;
        }
    } elseif ($abaAtiva === 'todas') {
        if ($v['status'] === 'Pendente') {
            $listaExibicao[] = $v;
        }
    } elseif ($abaAtiva === 'historico') {
        if ($v['status'] !== 'Pendente') {
            $listaExibicao[] = $v;
        }
    }
}

if ($abaAtiva === 'quentes' || $abaAtiva === 'todas') {
    usort($listaExibicao, function($a, $b) {
        return $a['dias_restantes'] <=> $b['dias_restantes'];
    });
}

// 2. Busca TODOS os clientes marcados na Blacklist da unidade/rede para o filtro "Blacklist"
$sqlBl = "SELECT c.id AS cliente_id, c.nome_completo, c.telefone, c.email,
                 COALESCE(c.crm_blacklist, 0) AS crm_blacklist,
                 c.crm_blacklist_motivo, c.crm_blacklist_em, c.crm_blacklist_por,
                 COALESCE(cf.pontos_acumulados, 0) AS pontos_acumulados,
                 COALESCE(cf.tier_atual, '') AS tier_atual,
                 COALESCE(cf.saldo_cashback, 0.00) AS saldo_cashback,
                 COALESCE(cf.selos_atuais, 0) AS selos_atuais,
                 (SELECT p2.id FROM pets p2 WHERE p2.cliente_id = c.id ORDER BY p2.id ASC LIMIT 1) AS pet_id,
                 (SELECT p2.nome FROM pets p2 WHERE p2.cliente_id = c.id ORDER BY p2.id ASC LIMIT 1) AS pet_nome,
                 (SELECT p2.especie FROM pets p2 WHERE p2.cliente_id = c.id ORDER BY p2.id ASC LIMIT 1) AS especie,
                 (SELECT p2.raca FROM pets p2 WHERE p2.cliente_id = c.id ORDER BY p2.id ASC LIMIT 1) AS raca,
                 (SELECT p2.peso_kg FROM pets p2 WHERE p2.cliente_id = c.id ORDER BY p2.id ASC LIMIT 1) AS peso_kg
          FROM clientes c
          LEFT JOIN cliente_fidelidade cf ON cf.cliente_id = c.id AND cf.instituicao_id = ?
          WHERE c.instituicao_id IN ($in_cli) AND COALESCE(c.crm_blacklist, 0) = 1
          ORDER BY c.crm_blacklist_em DESC, c.nome_completo ASC";
$stBl = $pdo->prepare($sqlBl);
$stBl->execute([$id_loja_fid]);
$clientesBlacklistUnidade = $stBl->fetchAll(PDO::FETCH_ASSOC);
$kpiBlacklist = count($clientesBlacklistUnidade);

// Marca o card primário de cada cliente na Blacklist (evita duplicação no filtro Blacklist)
$clientesBlRepresentados = [];
foreach ($listaExibicao as $idx => $it) {
    if ((int)$it['crm_blacklist'] === 1) {
        $cidBl = (int)$it['cliente_id'];
        if (!isset($clientesBlRepresentados[$cidBl])) {
            $listaExibicao[$idx]['is_blacklist_primary'] = 1;
            $clientesBlRepresentados[$cidBl] = true;
        }
    }
}

// Inclui na lista (somente visível no filtro Blacklist) clientes bloqueados que não tinham card nesta aba
foreach ($clientesBlacklistUnidade as $blCli) {
    $cidBl = (int)$blCli['cliente_id'];
    if (isset($clientesBlRepresentados[$cidBl])) {
        continue;
    }
    if (isset($melhorOpBlacklistPorCli[$cidBl])) {
        $opBl = $melhorOpBlacklistPorCli[$cidBl];
        $opBl['is_blacklist_only'] = 1;
        $opBl['is_blacklist_primary'] = 1;
        $listaExibicao[] = $opBl;
    } else {
        [$tKeyBl, $tLblBl] = $classificarTier($blCli['tier_atual'] ?? '');
        $listaExibicao[] = [
            'id'                          => 0,
            'data_compra'                 => '',
            'status'                      => 'Blacklist',
            'cliente_id'                  => $cidBl,
            'pet_id'                      => (int)($blCli['pet_id'] ?? 0),
            'produto_id'                  => 0,
            'tentativas_sem_resposta'     => 0,
            'ultimo_contato_sem_resposta' => null,
            'ultimo_contato_fmt'          => '',
            'observacao_contato'          => '',
            'nome_completo'               => (string)$blCli['nome_completo'],
            'telefone'                    => (string)($blCli['telefone'] ?? ''),
            'email'                       => (string)($blCli['email'] ?? ''),
            'crm_blacklist'               => 1,
            'crm_blacklist_motivo'        => trim((string)($blCli['crm_blacklist_motivo'] ?? '')),
            'crm_blacklist_em'            => $blCli['crm_blacklist_em'] ?? null,
            'crm_blacklist_em_fmt'        => !empty($blCli['crm_blacklist_em']) ? date('d/m/Y H:i', strtotime($blCli['crm_blacklist_em'])) : '',
            'crm_blacklist_por'           => trim((string)($blCli['crm_blacklist_por'] ?? '')),
            'pontos_acumulados'           => (int)($blCli['pontos_acumulados'] ?? 0),
            'tier_atual'                  => (string)($blCli['tier_atual'] ?? ''),
            'tier_key'                    => $tKeyBl,
            'tier_label'                  => $tLblBl,
            'saldo_cashback'              => (float)($blCli['saldo_cashback'] ?? 0),
            'selos_atuais'                => (int)($blCli['selos_atuais'] ?? 0),
            'pet_nome'                    => (string)($blCli['pet_nome'] ?: $blCli['nome_completo']),
            'especie'                     => (string)($blCli['especie'] ?? ''),
            'raca'                        => (string)($blCli['raca'] ?? 'Cadastro CRM'),
            'peso_kg'                     => (float)($blCli['peso_kg'] ?? 0),
            'nome_produto'                => '',
            'marca'                       => '',
            'preco_venda'                 => 0.0,
            'tamanho_embalagem_kg'        => 0.0,
            'energia_metabolizavel_kg'    => 0,
            'dias_duracao'                => 0,
            'dias_restantes'              => 999,
            'dias_decorridos'             => 0,
            'percentual_consumido'        => 0,
            'consumo_dia_g'               => 0,
            'data_fim_formatada'          => '',
            'data_compra_formatada'       => '',
            'status_crm_key'              => 'blacklist',
            'sem_oportunidade'            => 1,
            'is_blacklist_only'           => 1,
            'is_blacklist_primary'        => 1,
        ];
    }
    $clientesBlRepresentados[$cidBl] = true;
}

// Contadores específicos dentro da aba atual para exibir nos filtros
$contStatusAba = [
    'esgotada'      => 0,
    'critica'       => 0,
    'ideal'         => 0,
    'em_uso'        => 0,
    'sem_resposta'  => 0,
    'blacklist'     => $kpiBlacklist,
    'venda_fechada' => 0,
    'cancelado'     => 0,
];
$contTierAba = [];
$labelsTierFiltro = [];
foreach (array_reverse($tiersConfigAtivosCrm) as $tOpt) {
    $contTierAba[$tOpt['slug']] = 0;
    $labelsTierFiltro[$tOpt['slug']] = (string)$tOpt['nome'];
}
$contTierAba['sem_carteira'] = 0;
$labelsTierFiltro['sem_carteira'] = 'Sem Carteira VIP';

$totalNormalAba = 0;
foreach ($listaExibicao as $itAba) {
    if (!empty($itAba['is_blacklist_only'])) {
        continue;
    }
    if ($abaAtiva !== 'historico' && (int)$itAba['crm_blacklist'] === 1) {
        continue;
    }
    $totalNormalAba++;
    if (isset($contStatusAba[$itAba['status_crm_key']])) {
        $contStatusAba[$itAba['status_crm_key']]++;
    }
    if ($itAba['tentativas_sem_resposta'] > 0) {
        $contStatusAba['sem_resposta']++;
    }
    $tK = $itAba['tier_key'];
    if (!isset($contTierAba[$tK])) {
        $contTierAba[$tK] = 0;
        $labelsTierFiltro[$tK] = (string)$itAba['tier_label'];
    }
    $contTierAba[$tK]++;
}
?>

<style>
.crm-v-kpi-card {
    padding: 18px;
    background: var(--bg-widget, #ffffff);
    border-radius: 14px;
    box-shadow: 0 2px 10px rgba(0, 0, 0, 0.04);
    border: 1px solid var(--border-color, #e2e8f0);
    transition: transform 0.18s ease, box-shadow 0.18s ease;
}
.crm-v-kpi-card.is-clickable {
    cursor: pointer;
}
.crm-v-kpi-card.is-clickable:hover {
    transform: translateY(-2px);
    box-shadow: 0 8px 18px rgba(15, 23, 42, 0.1);
}
.crm-v-kpi-val {
    font-size: 1.8rem;
    font-weight: 800;
    color: var(--text-dark, #0f172a);
    line-height: 1;
}
.crm-v-filter-bar {
    display: flex;
    flex-direction: column;
    gap: 14px;
    margin-bottom: 22px;
    background: var(--bg-widget, #ffffff);
    border: 1px solid var(--border-color, #e2e8f0);
    padding: 16px 18px;
    border-radius: 14px;
    box-shadow: 0 2px 8px rgba(0, 0, 0, 0.03);
}
.crm-v-filters-row {
    display: grid;
    grid-template-columns: 1.35fr 1fr 0.9fr auto;
    gap: 12px;
    align-items: end;
}
@media (max-width: 1080px) {
    .crm-v-filters-row {
        grid-template-columns: 1fr 1fr;
    }
}
@media (max-width: 640px) {
    .crm-v-filters-row {
        grid-template-columns: 1fr;
    }
}
.crm-v-filter-label {
    display: block;
    font-size: 0.74rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.4px;
    color: var(--text-muted, #64748b);
    margin-bottom: 5px;
}
.crm-v-select {
    width: 100%;
    height: 40px;
    padding: 0 12px;
    border-radius: 10px;
    border: 1px solid var(--border-color, #cbd5e1);
    background: var(--bg-main, #f8fafc);
    color: var(--text-dark, #0f172a);
    font-size: 0.86rem;
    font-weight: 600;
    cursor: pointer;
}
.card-oportunidade {
    background: var(--bg-widget, #ffffff);
    border: 1px solid var(--border-color, #e2e8f0);
    border-radius: 16px;
    padding: 20px;
    box-shadow: 0 4px 14px rgba(0, 0, 0, 0.05);
    position: relative;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    cursor: pointer;
    transition: transform 0.2s ease, box-shadow 0.2s ease, border-color 0.2s ease;
}
.card-oportunidade:hover {
    transform: translateY(-4px);
    box-shadow: 0 12px 26px rgba(15, 23, 42, 0.12);
}
.card-oportunidade .crm-tutor-box {
    background: var(--bg-main, #f8fafc);
    border: 1px solid var(--border-color, #e2e8f0);
    border-radius: 10px;
    padding: 10px 12px;
    margin-bottom: 14px;
    font-size: 0.85rem;
    color: var(--text-dark, #334155);
}
.card-oportunidade .crm-nutri-box {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 6px;
    font-size: 0.8rem;
    background: var(--bg-main, #f8fafc);
    padding: 8px 10px;
    border-radius: 8px;
    border: 1px solid var(--border-color, #e2e8f0);
    color: var(--text-dark, #475569);
}
.crm-pill-mini {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 2px 8px;
    border-radius: 999px;
    font-size: 0.72rem;
    font-weight: 700;
}
.crm-pill-tier-ouro { background: rgba(245, 158, 11, 0.18); color: #b45309; }
.crm-pill-tier-prata { background: rgba(100, 116, 139, 0.18); color: #475569; }
.crm-pill-tier-bronze { background: rgba(180, 83, 9, 0.15); color: #9a3412; }
.crm-pill-pts { background: rgba(16, 185, 129, 0.15); color: #047857; }
.crm-pill-sem-resp { background: rgba(239, 68, 68, 0.15); color: #dc2626; }
.crm-pill-blacklist { background: rgba(15, 23, 42, 0.9); color: #fecaca; border: 1px solid rgba(239, 68, 68, 0.55); }
html.dark-theme .crm-pill-tier-ouro { color: #fcd34d; }
html.dark-theme .crm-pill-tier-prata { color: #cbd5e1; }
html.dark-theme .crm-pill-tier-bronze { color: #fdba74; }
html.dark-theme .crm-pill-pts { color: #6ee7b7; }
html.dark-theme .crm-pill-sem-resp { color: #fca5a5; }
html.dark-theme .crm-pill-blacklist { background: rgba(153, 27, 27, 0.35); color: #fecaca; border-color: rgba(248, 113, 113, 0.55); }
.card-oportunidade.is-blacklisted {
    border-top-color: #991b1b !important;
    box-shadow: 0 4px 16px rgba(153, 27, 27, 0.14);
}
.crm-blacklist-card-banner {
    background: rgba(153, 27, 27, 0.09);
    border: 1px solid rgba(220, 38, 38, 0.3);
    border-radius: 9px;
    padding: 8px 10px;
    margin-bottom: 12px;
    font-size: 0.78rem;
    color: #991b1b;
}
html.dark-theme .crm-blacklist-card-banner {
    background: rgba(153, 27, 27, 0.22);
    border-color: rgba(248, 113, 113, 0.35);
    color: #fecaca;
}
.crm-op-blacklist-panel {
    background: rgba(15, 23, 42, 0.05);
    border: 1px solid rgba(100, 116, 139, 0.35);
    border-radius: 14px;
    padding: 16px;
}
html.dark-theme .crm-op-blacklist-panel {
    background: rgba(15, 23, 42, 0.55);
    border-color: rgba(248, 113, 113, 0.32);
}
.crm-op-blacklist-banner {
    background: rgba(153, 27, 27, 0.12);
    border: 1px solid rgba(220, 38, 38, 0.45);
    color: #991b1b;
    border-radius: 12px;
    padding: 12px 14px;
    font-size: 0.84rem;
}
html.dark-theme .crm-op-blacklist-banner {
    background: rgba(153, 27, 27, 0.28);
    border-color: rgba(248, 113, 113, 0.5);
    color: #fecaca;
}
.crm-kpi-bl-accent { color: #b91c1c; }
html.dark-theme .crm-kpi-bl-accent { color: #f87171; }
html.dark-theme .crm-v-kpi-val,
html.dark-theme .card-oportunidade h3 { color: #f8fafc !important; }
html.dark-theme .crm-v-select option { background: #0f172a; color: #f8fafc; }

/* Modal de Interação do Card CRM */
.crm-op-modal-overlay {
    display: none;
    position: fixed;
    inset: 0;
    z-index: 10080;
    background: rgba(15, 23, 42, 0.72);
    backdrop-filter: blur(4px);
    align-items: center;
    justify-content: center;
    padding: 16px;
}
.crm-op-modal-overlay.is-open {
    display: flex;
}
.crm-op-modal-box {
    background: var(--bg-widget, #ffffff);
    color: var(--text-dark, #0f172a);
    border: 1px solid var(--border-color, #cbd5e1);
    border-radius: 18px;
    width: 100%;
    max-width: 650px;
    max-height: 92vh;
    overflow-y: auto;
    box-shadow: 0 24px 60px rgba(0, 0, 0, 0.35);
    animation: crmModalPop 0.18s ease-out;
}
@keyframes crmModalPop {
    from { opacity: 0; transform: translateY(10px) scale(0.97); }
    to { opacity: 1; transform: translateY(0) scale(1); }
}
.crm-op-modal-header {
    padding: 18px 22px;
    border-bottom: 1px solid var(--border-color, #e2e8f0);
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 12px;
}
.crm-op-modal-body {
    padding: 20px 22px;
    display: flex;
    flex-direction: column;
    gap: 16px;
}
.crm-op-action-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 10px;
}
@media (max-width: 560px) {
    .crm-op-action-grid {
        grid-template-columns: 1fr;
    }
}
.crm-op-no-resp-panel {
    background: rgba(239, 68, 68, 0.06);
    border: 1px solid rgba(239, 68, 68, 0.32);
    border-radius: 14px;
    padding: 16px;
}
html.dark-theme .crm-op-no-resp-panel {
    background: rgba(239, 68, 68, 0.12);
    border-color: rgba(248, 113, 113, 0.38);
}
</style>

<?php include 'includes/_sidebar.php'; ?>

<div class="main-area">
    <div class="content-wrapper">
        <?php include 'includes/_header.php'; ?>

        <main class="main-content">

            <!-- HEADER DA PÁGINA -->
            <div class="page-header" style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 15px; margin-bottom: 24px;">
                <div>
                    <h1 class="main-title" style="display: flex; align-items: center; gap: 10px; margin: 0 0 6px 0;">
                        <i class="fas fa-satellite-dish" style="color: #10b981;"></i> CRM Preditivo de Ração & Reposição
                    </h1>
                    <p style="color: var(--text-muted, #64748b); margin: 0; font-size: 0.94rem;">
                        Inteligência baseada na <strong>Necessidade Energética (NE)</strong> de cada pet. Clique em qualquer card para atender ou registrar falta de resposta com desconto de pontos definido pelo Gestor.
                    </p>
                </div>

                <div style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap;">
                    <a href="relatorio_crm.php" class="btn btn-secondary" style="padding: 10px 16px; border-radius: 10px; font-weight: 600; display: inline-flex; align-items: center; gap: 8px; text-decoration: none;">
                        <i class="fas fa-address-card"></i> Relatório CRM 360°
                    </a>
                    <a href="vendas.php" class="btn btn-primary" style="background: #0f172a; border-color: #0f172a; padding: 10px 18px; border-radius: 10px; font-weight: 600; display: inline-flex; align-items: center; gap: 8px; text-decoration: none;">
                        <i class="fas fa-cash-register"></i> Abrir PDV / Vendas
                    </a>
                </div>
            </div>

            <!-- CARDS DE METRICAS (KPIS) — CLICÁVEIS PARA FILTRAR POR STATUS -->
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(195px, 1fr)); gap: 14px; margin-bottom: 24px;">

                <div class="widget-card crm-v-kpi-card is-clickable" onclick="filtrarPorStatusKpi('esgotada')" title="Clique para filtrar apenas Esgotadas" style="border-left: 5px solid #ef4444;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                        <span style="font-size: 0.78rem; font-weight: 700; color: #ef4444; text-transform: uppercase; letter-spacing: 0.5px;">Esgotadas</span>
                        <div style="width: 34px; height: 34px; border-radius: 50%; background: rgba(239,68,68,0.14); color: #ef4444; display: flex; align-items: center; justify-content: center;">
                            <i class="fas fa-exclamation-triangle"></i>
                        </div>
                    </div>
                    <div class="crm-v-kpi-val"><?php echo $kpiVencidas; ?></div>
                    <small style="color: var(--text-muted, #64748b); display: block; margin-top: 6px;">Pets já sem ração (Urgente)</small>
                </div>

                <div class="widget-card crm-v-kpi-card is-clickable" onclick="filtrarPorStatusKpi('critica')" title="Clique para filtrar Críticas (0 a 3 dias)" style="border-left: 5px solid #f97316;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                        <span style="font-size: 0.78rem; font-weight: 700; color: #f97316; text-transform: uppercase; letter-spacing: 0.5px;">Acaba em até 72h</span>
                        <div style="width: 34px; height: 34px; border-radius: 50%; background: rgba(249,115,22,0.14); color: #f97316; display: flex; align-items: center; justify-content: center;">
                            <i class="fas fa-hourglass-half"></i>
                        </div>
                    </div>
                    <div class="crm-v-kpi-val"><?php echo $kpiCriticas; ?></div>
                    <small style="color: var(--text-muted, #64748b); display: block; margin-top: 6px;">Faltam de 0 a 3 dias</small>
                </div>

                <div class="widget-card crm-v-kpi-card is-clickable" onclick="filtrarPorStatusKpi('ideal')" title="Clique para filtrar Janela Ideal (4 a 7 dias)" style="border-left: 5px solid #10b981;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                        <span style="font-size: 0.78rem; font-weight: 700; color: #10b981; text-transform: uppercase; letter-spacing: 0.5px;">Janela Ideal</span>
                        <div style="width: 34px; height: 34px; border-radius: 50%; background: rgba(16,185,129,0.14); color: #10b981; display: flex; align-items: center; justify-content: center;">
                            <i class="fas fa-bullseye"></i>
                        </div>
                    </div>
                    <div class="crm-v-kpi-val"><?php echo $kpiIdeais; ?></div>
                    <small style="color: var(--text-muted, #64748b); display: block; margin-top: 6px;">Momento ouro de contato</small>
                </div>

                <div class="widget-card crm-v-kpi-card is-clickable" onclick="filtrarPorStatusKpi('em_uso')" title="Clique para filtrar Em Consumo (> 7 dias)" style="border-left: 5px solid #0284c7;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                        <span style="font-size: 0.78rem; font-weight: 700; color: #0284c7; text-transform: uppercase; letter-spacing: 0.5px;">Em Consumo</span>
                        <div style="width: 34px; height: 34px; border-radius: 50%; background: rgba(2,132,199,0.14); color: #0284c7; display: flex; align-items: center; justify-content: center;">
                            <i class="fas fa-shield-alt"></i>
                        </div>
                    </div>
                    <div class="crm-v-kpi-val"><?php echo $kpiEmUso; ?></div>
                    <small style="color: var(--text-muted, #64748b); display: block; margin-top: 6px;">Pacotes em uso seguro</small>
                </div>

                <div class="widget-card crm-v-kpi-card is-clickable" onclick="filtrarPorStatusKpi('sem_resposta')" title="Clique para filtrar clientes sem resposta ao contato" style="border-left: 5px solid #e11d48;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                        <span style="font-size: 0.78rem; font-weight: 700; color: #e11d48; text-transform: uppercase; letter-spacing: 0.5px;">Sem Resposta</span>
                        <div style="width: 34px; height: 34px; border-radius: 50%; background: rgba(225,29,72,0.14); color: #e11d48; display: flex; align-items: center; justify-content: center;">
                            <i class="fas fa-user-times"></i>
                        </div>
                    </div>
                    <div class="crm-v-kpi-val" id="kpi-sem-resposta-val"><?php echo $kpiSemResposta; ?></div>
                    <small style="color: var(--text-muted, #64748b); display: block; margin-top: 6px;">Regra Gestor: -<strong id="kpi-regra-desc-pts"><?php echo $ptsDescontoGestor; ?></strong> pts</small>
                </div>

                <div class="widget-card crm-v-kpi-card is-clickable" onclick="filtrarPorStatusKpi('blacklist')" title="Clique para ver clientes na Blacklist (não querem mais contato)" style="border-left: 5px solid #991b1b;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                        <span class="crm-kpi-bl-accent" style="font-size: 0.78rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px;">Blacklist</span>
                        <div class="crm-kpi-bl-accent" style="width: 34px; height: 34px; border-radius: 50%; background: rgba(185,28,28,0.16); display: flex; align-items: center; justify-content: center;">
                            <i class="fas fa-ban"></i>
                        </div>
                    </div>
                    <div class="crm-v-kpi-val" id="kpi-blacklist-val"><?php echo $kpiBlacklist; ?></div>
                    <small style="color: var(--text-muted, #64748b); display: block; margin-top: 6px;">Não querem mais contato</small>
                </div>

                <div class="widget-card crm-v-kpi-card" style="border-left: 5px solid #8b5cf6;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                        <span style="font-size: 0.78rem; font-weight: 700; color: #8b5cf6; text-transform: uppercase; letter-spacing: 0.5px;">Receita Reposição</span>
                        <div style="width: 34px; height: 34px; border-radius: 50%; background: rgba(139,92,246,0.14); color: #8b5cf6; display: flex; align-items: center; justify-content: center;">
                            <i class="fas fa-coins"></i>
                        </div>
                    </div>
                    <div class="crm-v-kpi-val" style="font-size: 1.45rem;">R$ <?php echo number_format($kpiReceitaPotencial, 2, ',', '.'); ?></div>
                    <small style="color: var(--text-muted, #64748b); display: block; margin-top: 6px;">Potencial imediato de vendas</small>
                </div>

            </div>

            <!-- BARRA DE NAVEGAÇÃO POR ABAS + FILTRO DE STATUS CRM + TIER + BUSCA RÁPIDA -->
            <div class="crm-v-filter-bar">

                <!-- Linha 1: Abas e contador -->
                <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px;">
                    <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                        <a href="crm_vendas.php?aba=quentes" class="btn" style="background: <?php echo $abaAtiva === 'quentes' ? '#10b981' : 'var(--bg-main, #f1f5f9)'; ?>; color: <?php echo $abaAtiva === 'quentes' ? '#ffffff' : 'var(--text-dark, #475569)'; ?>; padding: 9px 16px; border-radius: 10px; font-weight: 700; text-decoration: none; font-size: 0.88rem; display: inline-flex; align-items: center; gap: 8px;">
                            <i class="fas fa-fire"></i> Oportunidades Quentes (≤ 7 dias)
                            <span style="background: <?php echo $abaAtiva === 'quentes' ? 'rgba(255,255,255,0.28)' : 'rgba(148,163,184,0.28)'; ?>; padding: 2px 8px; border-radius: 20px; font-size: 0.76rem;">
                                <?php echo $kpiVencidas + $kpiCriticas + $kpiIdeais; ?>
                            </span>
                        </a>

                        <a href="crm_vendas.php?aba=todas" class="btn" style="background: <?php echo $abaAtiva === 'todas' ? '#0284c7' : 'var(--bg-main, #f1f5f9)'; ?>; color: <?php echo $abaAtiva === 'todas' ? '#ffffff' : 'var(--text-dark, #475569)'; ?>; padding: 9px 16px; border-radius: 10px; font-weight: 700; text-decoration: none; font-size: 0.88rem; display: inline-flex; align-items: center; gap: 8px;">
                            <i class="fas fa-list-ul"></i> Acompanhamento Geral
                            <span style="background: <?php echo $abaAtiva === 'todas' ? 'rgba(255,255,255,0.28)' : 'rgba(148,163,184,0.28)'; ?>; padding: 2px 8px; border-radius: 20px; font-size: 0.76rem;">
                                <?php echo $kpiVencidas + $kpiCriticas + $kpiIdeais + $kpiEmUso; ?>
                            </span>
                        </a>

                        <a href="crm_vendas.php?aba=historico" class="btn" style="background: <?php echo $abaAtiva === 'historico' ? '#64748b' : 'var(--bg-main, #f1f5f9)'; ?>; color: <?php echo $abaAtiva === 'historico' ? '#ffffff' : 'var(--text-dark, #475569)'; ?>; padding: 9px 16px; border-radius: 10px; font-weight: 700; text-decoration: none; font-size: 0.88rem; display: inline-flex; align-items: center; gap: 8px;">
                            <i class="fas fa-check-circle"></i> Histórico de Baixas
                            <span style="background: <?php echo $abaAtiva === 'historico' ? 'rgba(255,255,255,0.28)' : 'rgba(148,163,184,0.28)'; ?>; padding: 2px 8px; border-radius: 20px; font-size: 0.76rem;">
                                <?php echo $kpiResolvidas; ?>
                            </span>
                        </a>
                    </div>

                    <div id="crm-contador-resultados" style="font-size: 0.82rem; font-weight: 700; color: var(--text-muted, #64748b);">
                        Exibindo <strong id="crm-count-visiveis"><?php echo $totalNormalAba; ?></strong> de <strong id="crm-count-total-aba"><?php echo $totalNormalAba; ?></strong> <span id="crm-count-unidade-txt">oportunidade(s)</span>
                    </div>
                </div>

                <!-- Linha 2: Filtros Combinados (Busca + Status do Cliente no CRM + Tier VIP) -->
                <div class="crm-v-filters-row">
                    <div>
                        <label class="crm-v-filter-label" for="filtro-rapido">
                            <i class="fas fa-search"></i> Buscar Pet, Cliente ou Ração
                        </label>
                        <select id="filtro-rapido" data-placeholder="Digite pet, cliente ou ração..." data-s2-allow-clear="1" data-s2-tags="1" style="width: 100%;">
                            <option value=""></option>
                            <?php
                            $opcoesBuscaCrm = [];
                            foreach ($listaExibicao as $opItem) {
                                $nomeCliOp = trim((string)$opItem['nome_completo']);
                                $nomePetOp = trim((string)($opItem['pet_nome'] ?? ''));
                                $nomeProdOp = trim((string)($opItem['nome_produto'] ?? ''));
                                if ($nomeCliOp !== '') {
                                    $sufixoBl = !empty($opItem['crm_blacklist']) ? ' [Blacklist]' : '';
                                    $opcoesBuscaCrm[$nomeCliOp] = 'Tutor: ' . $nomeCliOp . $sufixoBl;
                                }
                                if ($nomePetOp !== '' && empty($opItem['sem_oportunidade'])) {
                                    $opcoesBuscaCrm[$nomePetOp] = 'Pet: ' . $nomePetOp . ' (' . $nomeCliOp . ')';
                                }
                                if ($nomeProdOp !== '') {
                                    $opcoesBuscaCrm[$nomeProdOp] = 'Ração: ' . $nomeProdOp;
                                }
                            }
                            foreach ($opcoesBuscaCrm as $valOp => $rotuloOp):
                                if ($valOp === '') continue;
                            ?>
                                <option value="<?php echo htmlspecialchars($valOp); ?>"><?php echo htmlspecialchars($rotuloOp); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div>
                        <label class="crm-v-filter-label" for="filtro-status-crm">
                            <i class="fas fa-filter"></i> Status do Cliente no CRM
                        </label>
                        <select id="filtro-status-crm" class="crm-v-select" data-no-auto-select2="1">
                            <option value="todos">Todos os Status no CRM (<?php echo $totalNormalAba; ?>)</option>
                            <?php if ($abaAtiva !== 'historico'): ?>
                                <option value="esgotada" <?php echo $statusInicialUrl === 'esgotada' ? 'selected' : ''; ?>>Esgotada — Já Acabou (<?php echo $contStatusAba['esgotada']; ?>)</option>
                                <option value="critica" <?php echo $statusInicialUrl === 'critica' ? 'selected' : ''; ?>>Crítica — Acaba em até 72h (<?php echo $contStatusAba['critica']; ?>)</option>
                                <option value="ideal" <?php echo $statusInicialUrl === 'ideal' ? 'selected' : ''; ?>>Janela Ideal — 4 a 7 dias (<?php echo $contStatusAba['ideal']; ?>)</option>
                                <?php if ($abaAtiva === 'todas'): ?>
                                    <option value="em_uso" <?php echo $statusInicialUrl === 'em_uso' ? 'selected' : ''; ?>>Em Consumo — Acima de 7 dias (<?php echo $contStatusAba['em_uso']; ?>)</option>
                                <?php endif; ?>
                                <option value="sem_resposta" <?php echo $statusInicialUrl === 'sem_resposta' ? 'selected' : ''; ?>>Sem Resposta ao Contato (<?php echo $contStatusAba['sem_resposta']; ?>)</option>
                            <?php else: ?>
                                <option value="venda_fechada" <?php echo $statusInicialUrl === 'venda_fechada' ? 'selected' : ''; ?>>Venda Fechada / Resolvida (<?php echo $contStatusAba['venda_fechada']; ?>)</option>
                                <option value="cancelado" <?php echo $statusInicialUrl === 'cancelado' ? 'selected' : ''; ?>>Cancelada / Sem Retorno (<?php echo $contStatusAba['cancelado']; ?>)</option>
                                <option value="sem_resposta" <?php echo $statusInicialUrl === 'sem_resposta' ? 'selected' : ''; ?>>Com Registro de Sem Resposta (<?php echo $contStatusAba['sem_resposta']; ?>)</option>
                            <?php endif; ?>
                            <option value="blacklist" id="opt-status-blacklist" <?php echo $statusInicialUrl === 'blacklist' ? 'selected' : ''; ?>>🚫 Blacklist — Não quer receber contato (<?php echo $kpiBlacklist; ?>)</option>
                        </select>
                    </div>

                    <div>
                        <label class="crm-v-filter-label" for="filtro-tier-crm">
                            <i class="fas fa-crown"></i> Nível VIP (Fidelidade)
                        </label>
                        <select id="filtro-tier-crm" class="crm-v-select" data-no-auto-select2="1">
                            <option value="todos">Todos os Níveis VIP</option>
                            <?php foreach ($labelsTierFiltro as $tSlugOpt => $tLblOpt): ?>
                                <option value="<?php echo htmlspecialchars($tSlugOpt); ?>" <?php echo $tierInicialUrl === $tSlugOpt ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($tLblOpt); ?> (<?php echo (int)($contTierAba[$tSlugOpt] ?? 0); ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div>
                        <button type="button" id="btn-limpar-filtros-crm" class="btn btn-secondary" style="height: 40px; padding: 0 14px; border-radius: 10px; font-weight: 700; display: none; align-items: center; gap: 6px; white-space: nowrap;">
                            <i class="fas fa-times"></i> Limpar
                        </button>
                    </div>
                </div>
            </div>

            <!-- GRID DE CARDS INTELIGENTES -->
            <div id="grid-oportunidades" style="display: grid; grid-template-columns: repeat(auto-fill, minmax(365px, 1fr)); gap: 20px;">

                <?php foreach ($listaExibicao as $op):
                    $dias = $op['dias_restantes'];
                    $isBlacklist = !empty($op['crm_blacklist']);
                    $isSemOp = !empty($op['sem_oportunidade']);
                    $isFechada = ($op['status'] === 'Venda Fechada');
                    $isCancelada = ($op['status'] === 'Cancelado');

                    if ($isSemOp) {
                        $corBadge = '#fecaca';
                        $bgBadge = '#7f1d1d';
                        $textoBadge = 'Blacklist • Não Contatar';
                        $corBorda = '#991b1b';
                        $corBarra = '#991b1b';
                    } elseif ($isFechada) {
                        $corBadge = '#475569';
                        $bgBadge = '#e2e8f0';
                        $textoBadge = 'Venda Fechada / Baixada';
                        $corBorda = '#94a3b8';
                        $corBarra = '#94a3b8';
                    } elseif ($isCancelada) {
                        $corBadge = '#ffffff';
                        $bgBadge = '#64748b';
                        $textoBadge = 'Cancelada / Sem Retorno';
                        $corBorda = '#64748b';
                        $corBarra = '#64748b';
                    } elseif ($dias < 0) {
                        $corBadge = '#ffffff';
                        $bgBadge = '#ef4444';
                        $textoBadge = 'Acabou há ' . abs($dias) . ' ' . (abs($dias) == 1 ? 'dia' : 'dias');
                        $corBorda = '#ef4444';
                        $corBarra = '#ef4444';
                    } elseif ($dias == 0) {
                        $corBadge = '#ffffff';
                        $bgBadge = '#ea580c';
                        $textoBadge = 'Acaba HOJE!';
                        $corBorda = '#ea580c';
                        $corBarra = '#ea580c';
                    } elseif ($dias <= 3) {
                        $corBadge = '#ffffff';
                        $bgBadge = '#f97316';
                        $textoBadge = 'Acaba em ' . $dias . ' ' . ($dias == 1 ? 'dia' : 'dias');
                        $corBorda = '#f97316';
                        $corBarra = '#f97316';
                    } elseif ($dias <= 7) {
                        $corBadge = '#ffffff';
                        $bgBadge = '#10b981';
                        $textoBadge = 'Acaba em ' . $dias . ' dias (Ideal)';
                        $corBorda = '#10b981';
                        $corBarra = '#10b981';
                    } else {
                        $corBadge = '#0369a1';
                        $bgBadge = '#e0f2fe';
                        $textoBadge = 'Restam ' . $dias . ' dias';
                        $corBorda = '#0284c7';
                        $corBarra = '#0284c7';
                    }

                    $telefoneLimpo = preg_replace('/[^0-9]/', '', $op['telefone'] ?? '');
                    if (!empty($telefoneLimpo) && substr($telefoneLimpo, 0, 2) != '55') {
                        $telefoneLimpo = '55' . $telefoneLimpo;
                    }
                    $primeiroNome = explode(' ', trim($op['nome_completo']))[0];

                    if ($dias < 0) {
                        $msgZap = "Olá $primeiroNome! Tudo bem com você e o(a) {$op['pet_nome']}? Notamos pelo nosso controle nutricional que a ração ({$op['nome_produto']}) provavelmente já chegou ao fim. Gostaria que separássemos um novo pacote para retirada ou prefere receber por entrega?";
                    } elseif ($dias == 0) {
                        $msgZap = "Olá $primeiroNome! Aqui é da clínica/pet shop. A ração do(a) {$op['pet_nome']} ({$op['nome_produto']}) tem previsão de terminar hoje! Para não faltar o alimento do seu pet, gostaria de pedir um novo pacote agora?";
                    } else {
                        $msgZap = "Olá $primeiroNome! Tudo bem? Notamos que o pacote de {$op['nome_produto']} do(a) {$op['pet_nome']} deve acabar por volta do dia {$op['data_fim_formatada']}. Podemos adiantar o pedido e já reservar um novo pacote para você?";
                    }
                    $linkZap = "https://wa.me/$telefoneLimpo?text=" . urlencode($msgZap);

                    $ehGato = (stripos((string)($op['especie'] ?? ''), 'gat') !== false || stripos((string)($op['especie'] ?? ''), 'felin') !== false);
                    $tierMetaCard = $mapaMetaTiersCrm[$op['tier_key']] ?? null;
                    $tierCorCard = $tierMetaCard['cor'] ?? '';
                    $tierIcoCard = $tierMetaCard['icone'] ?? 'fas fa-crown';
                    $tierPillStyle = preg_match('/^#[0-9a-fA-F]{6}$/', (string)$tierCorCard)
                        ? "background: {$tierCorCard}24; color: {$tierCorCard}; border: 1px solid {$tierCorCard}55;"
                        : '';
                    $tierPillCls = $tierPillStyle !== ''
                        ? ''
                        : ($op['tier_key'] === 'ouro_vip'
                            ? 'crm-pill-tier-ouro'
                            : ($op['tier_key'] === 'prata' ? 'crm-pill-tier-prata' : 'crm-pill-tier-bronze'));

                    $payloadModal = [
                        'id'                      => (int)$op['id'],
                        'cliente_id'              => (int)$op['cliente_id'],
                        'produto_id'              => (int)$op['produto_id'],
                        'sem_oportunidade'        => $isSemOp ? 1 : 0,
                        'status'                  => (string)$op['status'],
                        'status_crm_key'          => (string)$op['status_crm_key'],
                        'texto_badge'             => $textoBadge,
                        'bg_badge'                => $bgBadge,
                        'cor_badge'               => $corBadge,
                        'cor_barra'               => $corBarra,
                        'pet_nome'                => (string)$op['pet_nome'],
                        'eh_gato'                 => $ehGato,
                        'raca'                    => (string)($op['raca'] ?? 'Raça mista'),
                        'peso_kg'                 => (float)$op['peso_kg'],
                        'nome_completo'           => (string)$op['nome_completo'],
                        'telefone'                => (string)($op['telefone'] ?? 'Sem telefone'),
                        'tier_label'              => (string)$op['tier_label'],
                        'tier_key'                => (string)$op['tier_key'],
                        'pontos_acumulados'       => (int)$op['pontos_acumulados'],
                        'saldo_cashback'          => (float)$op['saldo_cashback'],
                        'nome_produto'            => (string)$op['nome_produto'],
                        'preco_venda'             => (float)$op['preco_venda'],
                        'tamanho_embalagem_kg'    => (float)$op['tamanho_embalagem_kg'],
                        'consumo_dia_g'           => (int)$op['consumo_dia_g'],
                        'percentual_consumido'    => (int)$op['percentual_consumido'],
                        'data_compra_formatada'   => (string)$op['data_compra_formatada'],
                        'data_fim_formatada'      => (string)$op['data_fim_formatada'],
                        'tentativas_sem_resposta' => (int)$op['tentativas_sem_resposta'],
                        'ultimo_contato_fmt'      => (string)$op['ultimo_contato_fmt'],
                        'observacao_contato'      => (string)($op['observacao_contato'] ?? ''),
                        'crm_blacklist'           => $isBlacklist ? 1 : 0,
                        'crm_blacklist_motivo'    => (string)($op['crm_blacklist_motivo'] ?? ''),
                        'crm_blacklist_em_fmt'    => (string)($op['crm_blacklist_em_fmt'] ?? ''),
                        'crm_blacklist_por'       => (string)($op['crm_blacklist_por'] ?? ''),
                        'link_zap'                => $linkZap,
                    ];
                ?>
                    <div class="widget-card card-oportunidade<?php echo $isBlacklist ? ' is-blacklisted' : ''; ?>"
                         data-op-id="<?php echo (int)$op['id']; ?>"
                         data-cliente-id="<?php echo (int)$op['cliente_id']; ?>"
                         data-busca="<?php echo htmlspecialchars(strtolower($op['nome_completo'] . ' ' . $op['pet_nome'] . ' ' . $op['nome_produto'] . ' ' . ($op['raca'] ?? '') . ' ' . $op['tier_label'] . ' ' . ($op['crm_blacklist_motivo'] ?? '')), ENT_QUOTES, 'UTF-8'); ?>"
                         data-status-crm="<?php echo htmlspecialchars($op['status_crm_key']); ?>"
                         data-sem-resposta="<?php echo $op['tentativas_sem_resposta'] > 0 ? '1' : '0'; ?>"
                         data-blacklist="<?php echo $isBlacklist ? '1' : '0'; ?>"
                         data-blacklist-primary="<?php echo !empty($op['is_blacklist_primary']) ? '1' : '0'; ?>"
                         data-blacklist-only="<?php echo !empty($op['is_blacklist_only']) ? '1' : '0'; ?>"
                         data-tier-crm="<?php echo htmlspecialchars($op['tier_key']); ?>"
                         data-op-json="<?php echo htmlspecialchars(json_encode($payloadModal, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8'); ?>"
                         onclick="abrirModalInteracaoCrm(this)"
                         style="border-top: 4px solid <?php echo $corBorda; ?>;">

                        <div>
                            <!-- Header do Card: Pet e Badge de Urgência -->
                            <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 12px; gap: 10px;">
                                <div style="display: flex; align-items: center; gap: 10px;">
                                    <div style="width: 44px; height: 44px; border-radius: 12px; background: <?php echo $isSemOp ? 'rgba(185,28,28,0.16)' : ($ehGato ? 'rgba(219,39,119,0.12)' : 'rgba(37,99,235,0.12)'); ?>; color: <?php echo $isSemOp ? '#dc2626' : ($ehGato ? '#db2777' : '#2563eb'); ?>; display: flex; align-items: center; justify-content: center; font-size: 1.25rem;">
                                        <i class="fas <?php echo $isSemOp ? 'fa-user-slash' : ($ehGato ? 'fa-cat' : 'fa-dog'); ?>"></i>
                                    </div>
                                    <div>
                                        <h3 style="margin: 0; font-size: 1.1rem; font-weight: 700; color: var(--text-dark, #0f172a); line-height: 1.2;">
                                            <?php echo htmlspecialchars($isSemOp ? $op['nome_completo'] : $op['pet_nome']); ?>
                                        </h3>
                                        <small style="color: var(--text-muted, #64748b); font-size: 0.81rem;">
                                            <?php if ($isSemOp): ?>
                                                <?php echo !empty($op['pet_id']) ? ('Pet: ' . htmlspecialchars($op['pet_nome']) . ' • ' . htmlspecialchars($op['raca'] ?: 'Pet')) : 'Cliente em Blacklist (Não Contatar)'; ?>
                                            <?php else: ?>
                                                <?php echo htmlspecialchars($op['raca'] ?? 'Raça mista'); ?> • <strong><?php echo (float)$op['peso_kg']; ?> kg</strong>
                                            <?php endif; ?>
                                        </small>
                                    </div>
                                </div>

                                <span class="js-card-status-badge" style="font-size: 0.75rem; font-weight: 700; background: <?php echo $bgBadge; ?>; color: <?php echo $corBadge; ?>; padding: 4px 10px; border-radius: 20px; white-space: nowrap; box-shadow: 0 2px 6px rgba(0,0,0,0.08);">
                                    <?php echo $textoBadge; ?>
                                </span>
                            </div>

                            <!-- Dados do Tutor + Tier + Pontos + Selo Sem Resposta + Selo Blacklist -->
                            <div class="crm-tutor-box">
                                <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap; margin-bottom: 7px;">
                                    <span>
                                        <i class="fas fa-user-circle" style="color: #94a3b8; margin-right: 4px;"></i>
                                        <strong><?php echo htmlspecialchars($op['nome_completo']); ?></strong>
                                    </span>
                                    <span style="color: var(--text-muted, #64748b); font-size: 0.79rem;">
                                        <i class="fas fa-phone-alt" style="margin-right: 3px;"></i> <?php echo htmlspecialchars($op['telefone'] ?? 'Sem telefone'); ?>
                                    </span>
                                </div>
                                <div style="display: flex; flex-wrap: wrap; gap: 6px; align-items: center;">
                                    <span class="crm-pill-mini <?php echo $tierPillCls; ?>"<?php echo $tierPillStyle !== '' ? ' style="' . htmlspecialchars($tierPillStyle, ENT_QUOTES, 'UTF-8') . '"' : ''; ?>>
                                        <i class="<?php echo htmlspecialchars($tierIcoCard); ?>"></i> <?php echo htmlspecialchars($op['tier_label']); ?>
                                    </span>
                                    <span class="crm-pill-mini crm-pill-pts js-card-pontos-pill" data-cliente-id="<?php echo (int)$op['cliente_id']; ?>">
                                        <i class="fas fa-star"></i> <span class="js-pts-num"><?php echo number_format((int)$op['pontos_acumulados'], 0, ',', '.'); ?></span> pts
                                    </span>
                                    <span class="crm-pill-mini crm-pill-sem-resp js-card-sem-resp-pill" style="<?php echo $op['tentativas_sem_resposta'] > 0 ? '' : 'display:none;'; ?>">
                                        <i class="fas fa-user-times"></i> Sem resposta (<span class="js-sem-resp-num"><?php echo (int)$op['tentativas_sem_resposta']; ?></span>x)
                                    </span>
                                    <span class="crm-pill-mini crm-pill-blacklist js-card-blacklist-pill" style="<?php echo $isBlacklist ? '' : 'display:none;'; ?>">
                                        <i class="fas fa-ban"></i> Blacklist • Não Contatar
                                    </span>
                                </div>
                            </div>

                            <!-- Aviso de Blacklist no Card (visível quando bloqueado) -->
                            <div class="crm-blacklist-card-banner js-card-blacklist-info" style="<?php echo $isBlacklist ? '' : 'display:none;'; ?>">
                                <i class="fas fa-ban"></i> <strong>Não deseja receber contato:</strong>
                                <span class="js-bl-motivo"><?php echo htmlspecialchars($op['crm_blacklist_motivo'] ?: 'Cliente solicitou não receber mais contatos'); ?></span>
                                <?php if (!empty($op['crm_blacklist_em_fmt'])): ?>
                                    <div style="font-size: 0.72rem; opacity: 0.85; margin-top: 3px;" class="js-bl-meta">
                                        Registrado em <?php echo htmlspecialchars($op['crm_blacklist_em_fmt']); ?><?php echo !empty($op['crm_blacklist_por']) ? ' por ' . htmlspecialchars($op['crm_blacklist_por']) : ''; ?>
                                    </div>
                                <?php else: ?>
                                    <div style="font-size: 0.72rem; opacity: 0.85; margin-top: 3px;" class="js-bl-meta"></div>
                                <?php endif; ?>
                            </div>

                            <?php if (!$isSemOp): ?>
                            <!-- Barra de Progresso do Consumo do Saco -->
                            <div style="margin-bottom: 14px;">
                                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 4px; font-size: 0.78rem; font-weight: 600; color: var(--text-muted, #475569);">
                                    <span>Consumo do Pacote</span>
                                    <span><?php echo $op['percentual_consumido']; ?>% consumido</span>
                                </div>
                                <div style="width: 100%; height: 8px; background: rgba(148,163,184,0.25); border-radius: 20px; overflow: hidden;">
                                    <div style="width: <?php echo $op['percentual_consumido']; ?>%; height: 100%; background: <?php echo $corBarra; ?>; border-radius: 20px; transition: width 0.4s ease;"></div>
                                </div>
                            </div>

                            <!-- Informações Nutricionais e do Produto -->
                            <div style="border-top: 1px dashed var(--border-color, #e2e8f0); padding-top: 12px; margin-bottom: 14px; font-size: 0.85rem;">
                                <div style="margin-bottom: 6px; font-weight: 600; color: var(--text-dark, #0f172a); display: flex; align-items: center; justify-content: space-between; gap: 8px;">
                                    <span title="<?php echo htmlspecialchars($op['nome_produto']); ?>" style="max-width: 245px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">
                                        <i class="fas fa-bone" style="color: #d97706; margin-right: 4px;"></i> <?php echo htmlspecialchars($op['nome_produto']); ?>
                                    </span>
                                    <span style="color: #10b981; font-weight: 800; white-space: nowrap;">
                                        R$ <?php echo number_format($op['preco_venda'], 2, ',', '.'); ?>
                                    </span>
                                </div>

                                <div class="crm-nutri-box">
                                    <div><i class="fas fa-weight-hanging" style="color: #94a3b8;"></i> Pacote: <strong><?php echo (float)$op['tamanho_embalagem_kg']; ?> kg</strong></div>
                                    <div><i class="fas fa-utensils" style="color: #94a3b8;"></i> Consumo: <strong><?php echo $op['consumo_dia_g']; ?>g/dia</strong></div>
                                    <div><i class="fas fa-calendar-alt" style="color: #94a3b8;"></i> Compra: <?php echo $op['data_compra_formatada']; ?></div>
                                    <div><i class="fas fa-hourglass-end" style="color: #94a3b8;"></i> Término: <strong><?php echo $op['data_fim_formatada']; ?></strong></div>
                                </div>
                            </div>
                            <?php endif; ?>
                        </div>

                        <!-- Ações Rápidas (com stopPropagation + Botão para abrir o Modal de Interação) -->
                        <div style="border-top: 1px solid var(--border-color, #e2e8f0); padding-top: 12px; display: flex; flex-direction: column; gap: 8px;">
                            <div style="display: flex; gap: 8px;">
                                <?php if (!$isSemOp): ?>
                                    <a href="<?php echo $linkZap; ?>" target="_blank" onclick="event.stopPropagation();" class="btn js-card-btn-zap" style="flex: 1.2; text-align: center; background: #22c55e; color: white; text-decoration: none; padding: 9px 10px; border-radius: 10px; font-weight: 700; font-size: 0.83rem; display: <?php echo $isBlacklist ? 'none' : 'flex'; ?>; align-items: center; justify-content: center; gap: 6px;">
                                        <i class="fab fa-whatsapp"></i> Oferecer Ração
                                    </a>
                                    <span onclick="event.stopPropagation();" class="btn js-card-btn-zap-blocked" title="Cliente na Blacklist — não deseja receber contato" style="flex: 1.2; text-align: center; background: rgba(153,27,27,0.22); color: #fca5a5; border: 1px solid rgba(248,113,113,0.4); padding: 9px 10px; border-radius: 10px; font-weight: 700; font-size: 0.8rem; display: <?php echo $isBlacklist ? 'flex' : 'none'; ?>; align-items: center; justify-content: center; gap: 6px; cursor: not-allowed;">
                                        <i class="fas fa-ban"></i> Contato Bloqueado
                                    </span>

                                    <a href="vendas.php?cliente_id=<?php echo $op['cliente_id']; ?>&produto_id=<?php echo $op['produto_id']; ?>" onclick="event.stopPropagation();" class="btn" title="Abrir esta venda diretamente no PDV" style="flex: 1; text-align: center; background: #0f172a; color: white; text-decoration: none; padding: 9px 10px; border-radius: 10px; font-weight: 600; font-size: 0.83rem; display: flex; align-items: center; justify-content: center; gap: 6px;">
                                        <i class="fas fa-cash-register"></i> Repor PDV
                                    </a>
                                <?php else: ?>
                                    <span onclick="event.stopPropagation();" class="btn js-card-btn-zap-blocked" style="flex: 1.4; text-align: center; background: rgba(153,27,27,0.22); color: #fca5a5; border: 1px solid rgba(248,113,113,0.4); padding: 9px 10px; border-radius: 10px; font-weight: 700; font-size: 0.8rem; display: flex; align-items: center; justify-content: center; gap: 6px; cursor: not-allowed;">
                                        <i class="fas fa-ban"></i> Contato Bloqueado
                                    </span>
                                <?php endif; ?>

                                <a href="relatorio_crm.php?cliente_id=<?php echo (int)$op['cliente_id']; ?>" onclick="event.stopPropagation();" class="btn" title="Ver Histórico Completo e Timeline CRM do Cliente" style="text-align: center; background: #0284c7; color: white; text-decoration: none; padding: 9px 11px; border-radius: 10px; font-weight: 600; font-size: 0.83rem; display: flex; align-items: center; justify-content: center; gap: 6px;">
                                    <i class="fas fa-address-card"></i><?php echo $isSemOp ? ' Dossiê 360°' : ''; ?>
                                </a>
                            </div>

                            <div style="display: flex; justify-content: space-between; align-items: center; font-size: 0.76rem; color: var(--text-muted, #64748b); padding-top: 2px;">
                                <span><i class="fas fa-hand-pointer" style="color: #10b981;"></i> <?php echo $isSemOp ? 'Clique no card para consultar ou <strong>Reativar Contatos</strong>' : 'Clique no card para <strong>Sem Resposta</strong>, <strong>Blacklist</strong> ou <strong>Baixa</strong>'; ?></span>
                                <i class="fas fa-chevron-right" style="opacity: 0.6;"></i>
                            </div>
                        </div>

                    </div>
                <?php endforeach; ?>

                <!-- Estado vazio quando filtros client-side não retornam nenhum card -->
                <div id="crm-filtro-vazio" style="display: none; grid-column: 1 / -1; text-align: center; padding: 50px 20px; background: var(--bg-widget, #ffffff); border-radius: 16px; border: 2px dashed var(--border-color, #cbd5e1);">
                    <i class="fas fa-filter" id="crm-vazio-icon" style="font-size: 2rem; color: #94a3b8; margin-bottom: 10px;"></i>
                    <h3 id="crm-vazio-titulo" style="margin: 0 0 6px 0;">Nenhum cliente encontrado com os filtros selecionados</h3>
                    <p id="crm-vazio-desc" style="color: var(--text-muted, #64748b); margin: 0 0 14px 0; font-size: 0.9rem;">Ajuste o Status no CRM, o Nível VIP ou limpe os filtros para visualizar todas as oportunidades desta aba.</p>
                    <button type="button" onclick="limparFiltrosCrm()" class="btn btn-primary" style="background: #10b981; border: none; padding: 9px 18px; border-radius: 10px; font-weight: 700;">
                        <i class="fas fa-undo"></i> Limpar Filtros
                    </button>
                </div>

                <?php if (empty($listaExibicao)): ?>
                    <div style="grid-column: 1 / -1; text-align: center; padding: 60px 20px; background: var(--bg-widget, #ffffff); border-radius: 16px; border: 2px dashed var(--border-color, #e2e8f0);">
                        <div style="width: 70px; height: 70px; border-radius: 50%; background: rgba(16,185,129,0.14); color: #16a34a; font-size: 2rem; display: flex; align-items: center; justify-content: center; margin: 0 auto 16px auto;">
                            <i class="fas fa-check"></i>
                        </div>
                        <h2 style="margin-bottom: 6px; font-weight: 800;">Nenhuma oportunidade nesta categoria</h2>
                        <p style="color: var(--text-muted, #64748b); max-width: 480px; margin: 0 auto 16px auto; font-size: 0.95rem;">
                            <?php if ($abaAtiva === 'quentes'): ?>
                                O motor nutricional não detectou nenhum pet ficando sem ração nos próximos 7 dias. Você pode ver todas as compras em <strong>"Acompanhamento Geral"</strong>.
                            <?php else: ?>
                                Não encontramos registros com os filtros atuais.
                            <?php endif; ?>
                        </p>
                        <a href="vendas.php" class="btn btn-primary" style="background: #10b981; border: none; padding: 10px 22px; border-radius: 10px; font-weight: 600; text-decoration: none; display: inline-flex; align-items: center; gap: 8px;">
                            <i class="fas fa-plus"></i> Realizar Nova Venda no PDV
                        </a>
                    </div>
                <?php endif; ?>

            </div>

        </main>
    </div>
</div>

<!-- ════════════════════════════════════════════════════════════════════════ -->
<!-- MODAL INTERATIVO DO CARD CRM (OPÇÕES DE ATENDIMENTO + NÃO RESPONDEU)     -->
<!-- ════════════════════════════════════════════════════════════════════════ -->
<div class="crm-op-modal-overlay" id="modal-interacao-crm" onclick="if(event.target === this) fecharModalInteracaoCrm();">
    <div class="crm-op-modal-box">
        <div class="crm-op-modal-header">
            <div style="display: flex; align-items: center; gap: 12px;">
                <div id="m-crm-pet-icon-wrap" style="width: 48px; height: 48px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 1.35rem;">
                    <i class="fas fa-dog" id="m-crm-pet-icon"></i>
                </div>
                <div>
                    <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                        <h3 id="m-crm-pet-nome" style="margin: 0; font-size: 1.18rem; font-weight: 800;">Pet</h3>
                        <span id="m-crm-status-badge" style="font-size: 0.74rem; font-weight: 800; padding: 3px 10px; border-radius: 999px;">Status</span>
                    </div>
                    <div id="m-crm-tutor-sub" style="font-size: 0.84rem; color: var(--text-muted, #64748b); margin-top: 3px;"></div>
                </div>
            </div>
            <button type="button" onclick="fecharModalInteracaoCrm()" style="background: none; border: none; font-size: 1.6rem; line-height: 1; color: #94a3b8; cursor: pointer;">&times;</button>
        </div>

        <div class="crm-op-modal-body">
            <!-- Resumo Rápido de Pontos, Tier e Ração -->
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 10px;">
                <div style="background: var(--bg-main, #f8fafc); border: 1px solid var(--border-color, #e2e8f0); border-radius: 12px; padding: 11px 13px;">
                    <small style="display: block; font-size: 0.72rem; font-weight: 700; color: var(--text-muted, #64748b); text-transform: uppercase;">Saldo de Pontos CRM</small>
                    <div style="font-size: 1.25rem; font-weight: 900; color: #10b981; margin-top: 2px;">
                        <i class="fas fa-star" style="color: #f59e0b; font-size: 1rem;"></i> <span id="m-crm-pontos-atual">0</span> pts
                    </div>
                    <small id="m-crm-tier-label" style="font-size: 0.76rem; color: var(--text-muted, #64748b); font-weight: 700;"></small>
                </div>

                <div style="background: var(--bg-main, #f8fafc); border: 1px solid var(--border-color, #e2e8f0); border-radius: 12px; padding: 11px 13px; grid-column: span 2;">
                    <small style="display: block; font-size: 0.72rem; font-weight: 700; color: var(--text-muted, #64748b); text-transform: uppercase;">Reposição Nutricional</small>
                    <div id="m-crm-racao-nome" style="font-size: 0.92rem; font-weight: 800; margin-top: 2px;"></div>
                    <div id="m-crm-racao-detalhe" style="font-size: 0.79rem; color: var(--text-muted, #64748b); margin-top: 3px;"></div>
                </div>
            </div>

            <!-- Banner de alerta se o cliente estiver na Blacklist -->
            <div id="m-crm-blacklist-banner" class="crm-op-blacklist-banner" style="display: none;"></div>

            <!-- Histórico anterior de sem resposta (se existir) -->
            <div id="m-crm-hist-sem-resp" style="display: none; background: rgba(245,158,11,0.12); border: 1px solid rgba(245,158,11,0.35); border-radius: 10px; padding: 10px 13px; font-size: 0.82rem;"></div>

            <!-- Feedback dinâmico de sucesso/erro -->
            <div id="m-crm-feedback" style="display: none; padding: 11px 14px; border-radius: 10px; font-size: 0.85rem; font-weight: 700;"></div>

            <!-- SEÇÃO 1: AÇÕES DE ATENDIMENTO JÁ PRESENTES -->
            <div>
                <div style="font-size: 0.76rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.5px; color: var(--text-muted, #64748b); margin-bottom: 8px;">
                    <i class="fas fa-bolt" style="color: #10b981;"></i> Seguir Atendimento
                </div>
                <div class="crm-op-action-grid">
                    <a id="m-crm-btn-zap" href="#" target="_blank" class="btn" style="background: #22c55e; color: #ffffff; text-decoration: none; padding: 11px 14px; border-radius: 11px; font-weight: 700; font-size: 0.86rem; display: flex; align-items: center; justify-content: center; gap: 8px;">
                        <i class="fab fa-whatsapp" style="font-size: 1.1rem;"></i> Oferecer Ração no WhatsApp
                    </a>
                    <div id="m-crm-btn-zap-blocked" style="display: none; background: rgba(153,27,27,0.18); color: #fca5a5; border: 1px solid rgba(248,113,113,0.4); padding: 11px 14px; border-radius: 11px; font-weight: 700; font-size: 0.84rem; align-items: center; justify-content: center; gap: 8px; cursor: not-allowed;">
                        <i class="fas fa-ban"></i> WhatsApp Bloqueado (Blacklist)
                    </div>
                    <a id="m-crm-btn-pdv" href="#" class="btn" style="background: #0f172a; color: #ffffff; text-decoration: none; padding: 11px 14px; border-radius: 11px; font-weight: 700; font-size: 0.86rem; display: flex; align-items: center; justify-content: center; gap: 8px;">
                        <i class="fas fa-cash-register"></i> Repor no PDV
                    </a>
                    <a id="m-crm-btn-dossie" href="#" class="btn" style="background: #0284c7; color: #ffffff; text-decoration: none; padding: 11px 14px; border-radius: 11px; font-weight: 700; font-size: 0.86rem; display: flex; align-items: center; justify-content: center; gap: 8px;">
                        <i class="fas fa-address-card"></i> Dossiê 360° & Timeline
                    </a>
                    <button type="button" id="m-crm-btn-baixa" onclick="executarBaixaModalCrm()" class="btn" style="background: #10b981; color: #ffffff; border: none; padding: 11px 14px; border-radius: 11px; font-weight: 700; font-size: 0.86rem; display: flex; align-items: center; justify-content: center; gap: 8px; cursor: pointer;">
                        <i class="fas fa-check-circle"></i> Marcar Resolvida / Dar Baixa
                    </button>
                </div>
            </div>

            <!-- SEÇÃO 2: CLIENTE NÃO RESPONDEU AO CONTATO (DESCONTAR PONTUAÇÃO DEFINIDA PELO GESTOR) -->
            <div class="crm-op-no-resp-panel" id="m-crm-no-resp-section">
                <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; margin-bottom: 10px;">
                    <div style="font-weight: 800; font-size: 0.92rem; color: #dc2626; display: flex; align-items: center; gap: 7px;">
                        <i class="fas fa-user-times"></i> Cliente Não Respondeu ao Contato
                    </div>
                    <div style="display: flex; align-items: center; gap: 8px;">
                        <span style="background: rgba(220,38,38,0.14); color: #dc2626; padding: 3px 10px; border-radius: 999px; font-size: 0.75rem; font-weight: 800;">
                            <i class="fas fa-shield-alt"></i> Regra Gestor: -<span id="m-crm-regra-pts"><?php echo $ptsDescontoGestor; ?></span> pts
                        </span>
                        <?php if ($isGestorCrm): ?>
                            <button type="button" onclick="toggleConfigDescontoGestor()" style="background: none; border: 1px solid rgba(220,38,38,0.4); color: #dc2626; border-radius: 8px; padding: 2px 8px; font-size: 0.72rem; font-weight: 700; cursor: pointer;">
                                <i class="fas fa-sliders-h"></i> Alterar
                            </button>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if ($isGestorCrm): ?>
                    <div id="m-crm-box-gestor-regra" style="display: none; margin-bottom: 12px; padding: 10px 12px; border-radius: 10px; background: var(--bg-widget, #ffffff); border: 1px dashed rgba(220,38,38,0.45);">
                        <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                            <label for="m-crm-inp-regra-gestor" style="font-size: 0.78rem; font-weight: 700; margin: 0;">Pontos a descontar quando não responder (Exclusivo Gestor):</label>
                            <input type="number" id="m-crm-inp-regra-gestor" min="0" max="5000" value="<?php echo $ptsDescontoGestor; ?>" style="width: 90px; padding: 5px 8px; border-radius: 8px; border: 1px solid var(--border-color, #cbd5e1); font-weight: 800;">
                            <button type="button" onclick="salvarRegraDescontoGestor()" class="btn" style="background: #1e3a8a; color: #fff; border: none; padding: 6px 12px; border-radius: 8px; font-size: 0.76rem; font-weight: 700; cursor: pointer;">
                                <i class="fas fa-save"></i> Salvar Regra
                            </button>
                        </div>
                    </div>
                <?php endif; ?>

                <div id="m-crm-preview-desconto" style="font-size: 0.82rem; color: var(--text-dark, #334155); margin-bottom: 10px;"></div>

                <div style="margin-bottom: 10px;">
                    <label for="m-crm-obs-nao-resp" style="display: block; font-size: 0.76rem; font-weight: 700; color: var(--text-muted, #64748b); margin-bottom: 4px;">
                        Observação do contato (opcional)
                    </label>
                    <input type="text" id="m-crm-obs-nao-resp" class="form-control" placeholder="Ex: WhatsApp enviado e visualizado sem resposta / Caixa postal..." style="width: 100%; padding: 9px 12px; border-radius: 9px; border: 1px solid var(--border-color, #cbd5e1); background: var(--bg-widget, #ffffff); color: var(--text-dark, #0f172a); font-size: 0.84rem;">
                </div>

                <label style="display: flex; align-items: center; gap: 8px; font-size: 0.8rem; font-weight: 600; color: var(--text-muted, #475569); margin-bottom: 12px; cursor: pointer;">
                    <input type="checkbox" id="m-crm-chk-encerrar-op">
                    Também encerrar esta oportunidade como <strong>Cancelada</strong> (remover da fila ativa)
                </label>

                <button type="button" id="m-crm-btn-nao-respondeu" onclick="registrarNaoRespondeuModalCrm()" class="btn" style="width: 100%; background: #dc2626; color: #ffffff; border: none; padding: 11px 16px; border-radius: 11px; font-weight: 800; font-size: 0.88rem; display: flex; align-items: center; justify-content: center; gap: 8px; cursor: pointer;">
                    <i class="fas fa-minus-circle"></i> Registrar Não Respondeu &amp; Descontar -<span id="m-crm-btn-pts-txt"><?php echo $ptsDescontoGestor; ?></span> pts
                </button>
            </div>

            <!-- SEÇÃO 3: BLACKLIST (NÃO QUER MAIS RECEBER CONTATO) -->
            <div class="crm-op-blacklist-panel" id="m-crm-blacklist-section">
                <div id="m-crm-bl-add-box">
                    <div style="font-weight: 800; font-size: 0.9rem; color: var(--text-dark, #0f172a); display: flex; align-items: center; gap: 7px; margin-bottom: 6px;">
                        <i class="fas fa-ban" style="color: #dc2626;"></i> Blacklist — Cliente Não Quer Mais Receber Contato
                    </div>
                    <p style="font-size: 0.79rem; color: var(--text-muted, #64748b); margin: 0 0 10px 0;">
                        Ao incluir na Blacklist, o cliente sai imediatamente das filas ativas de contato e fica listado no filtro <strong>Blacklist</strong> do CRM.
                    </p>
                    <div style="margin-bottom: 10px;">
                        <label for="m-crm-motivo-blacklist" style="display: block; font-size: 0.75rem; font-weight: 700; color: var(--text-muted, #64748b); margin-bottom: 4px;">
                            Motivo (opcional)
                        </label>
                        <input type="text" id="m-crm-motivo-blacklist" class="form-control" placeholder="Ex: Solicitou não receber mais mensagens pelo WhatsApp / LGPD..." style="width: 100%; padding: 9px 12px; border-radius: 9px; border: 1px solid var(--border-color, #cbd5e1); background: var(--bg-widget, #ffffff); color: var(--text-dark, #0f172a); font-size: 0.84rem;">
                    </div>
                    <button type="button" id="m-crm-btn-add-blacklist" onclick="atualizarBlacklistModalCrm(true)" class="btn" style="width: 100%; background: #7f1d1d; color: #ffffff; border: 1px solid rgba(248,113,113,0.45); padding: 10px 16px; border-radius: 11px; font-weight: 800; font-size: 0.86rem; display: flex; align-items: center; justify-content: center; gap: 8px; cursor: pointer;">
                        <i class="fas fa-ban"></i> Adicionar Cliente à Blacklist (Não Contatar)
                    </button>
                </div>

                <div id="m-crm-bl-rem-box" style="display: none;">
                    <div style="font-weight: 800; font-size: 0.9rem; color: #f87171; display: flex; align-items: center; gap: 7px; margin-bottom: 6px;">
                        <i class="fas fa-user-slash"></i> Cliente na Blacklist (Não Contatar)
                    </div>
                    <p id="m-crm-bl-rem-detalhe" style="font-size: 0.81rem; color: var(--text-muted, #94a3b8); margin: 0 0 12px 0;"></p>
                    <button type="button" id="m-crm-btn-rem-blacklist" onclick="atualizarBlacklistModalCrm(false)" class="btn" style="width: 100%; background: #059669; color: #ffffff; border: none; padding: 10px 16px; border-radius: 11px; font-weight: 800; font-size: 0.86rem; display: flex; align-items: center; justify-content: center; gap: 8px; cursor: pointer;">
                        <i class="fas fa-user-check"></i> Remover da Blacklist (Reativar Contatos)
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
const crmAbaAtual = <?php echo json_encode($abaAtiva); ?>;
let crmPtsDescontoGestor = <?php echo (int)$ptsDescontoGestor; ?>;
let crmModalCardEl = null;
let crmModalOpData = null;

function formatarPtsCrm(n) {
    return new Intl.NumberFormat('pt-BR').format(Number(n || 0));
}

function formatarMoedaCrm(v) {
    return new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(Number(v || 0));
}

// ════════════════════════════════════════════════════════════════════════
// FILTROS COMBINADOS (BUSCA + STATUS DO CLIENTE NO CRM + BLACKLIST + TIER)
// ════════════════════════════════════════════════════════════════════════
function aplicarFiltrosCrm() {
    const elBusca  = document.getElementById('filtro-rapido');
    const elStatus = document.getElementById('filtro-status-crm');
    const elTier   = document.getElementById('filtro-tier-crm');

    const termo  = (elBusca ? elBusca.value : '').toLowerCase().trim();
    const status = elStatus ? elStatus.value : 'todos';
    const tier   = elTier ? elTier.value : 'todos';

    const cards = document.querySelectorAll('.card-oportunidade');
    let visiveis = 0;
    let totalElegiveis = 0;

    cards.forEach(card => {
        if (card.getAttribute('data-removido') === '1') {
            card.style.display = 'none';
            return;
        }
        const textoCard     = card.getAttribute('data-busca') || '';
        const statusCard    = card.getAttribute('data-status-crm') || '';
        const semRespCard   = card.getAttribute('data-sem-resposta') || '0';
        const tierCard      = card.getAttribute('data-tier-crm') || '';
        const isBlCard      = card.getAttribute('data-blacklist') === '1';
        const isBlPrimary   = card.getAttribute('data-blacklist-primary') === '1';
        const isBlOnly      = card.getAttribute('data-blacklist-only') === '1';

        const okBusca = (termo === '' || textoCard.includes(termo));
        const okTier  = (tier === 'todos' || tierCard === tier);
        let okStatus  = false;

        if (status === 'blacklist') {
            if (isBlCard && isBlPrimary) {
                totalElegiveis++;
                okStatus = true;
            }
        } else {
            // Fora do filtro Blacklist: oculta cards exclusivos de blacklist e protege clientes bloqueados das filas ativas
            if (isBlOnly || (crmAbaAtual !== 'historico' && isBlCard)) {
                card.style.display = 'none';
                return;
            }
            totalElegiveis++;
            okStatus = (status === 'todos')
                || (status === 'sem_resposta' ? semRespCard === '1' : statusCard === status);
        }

        if (okBusca && okStatus && okTier) {
            card.style.display = 'flex';
            visiveis++;
        } else {
            card.style.display = 'none';
        }
    });

    const elCount = document.getElementById('crm-count-visiveis');
    const elTotal = document.getElementById('crm-count-total-aba');
    const elUnid  = document.getElementById('crm-count-unidade-txt');
    if (elCount) elCount.textContent = String(visiveis);
    if (elTotal) elTotal.textContent = String(totalElegiveis);
    if (elUnid)  elUnid.textContent  = (status === 'blacklist') ? 'cliente(s) na Blacklist' : 'oportunidade(s)';

    const elVazio = document.getElementById('crm-filtro-vazio');
    if (elVazio && (cards.length > 0 || status === 'blacklist')) {
        const iconV  = document.getElementById('crm-vazio-icon');
        const titV   = document.getElementById('crm-vazio-titulo');
        const descV  = document.getElementById('crm-vazio-desc');
        if (status === 'blacklist' && termo === '' && tier === 'todos') {
            if (iconV) iconV.className = 'fas fa-ban';
            if (titV)  titV.textContent = 'Nenhum cliente na Blacklist (Não Contatar)';
            if (descV) descV.textContent = 'Quando um cliente informar que não deseja mais receber contatos, clique no card dele e selecione "Adicionar Cliente à Blacklist" para movê-lo para esta lista.';
        } else {
            if (iconV) iconV.className = 'fas fa-filter';
            if (titV)  titV.textContent = 'Nenhum cliente encontrado com os filtros selecionados';
            if (descV) descV.textContent = 'Ajuste o Status no CRM, o Nível VIP ou limpe os filtros para visualizar todas as oportunidades desta aba.';
        }
        elVazio.style.display = (visiveis === 0) ? 'block' : 'none';
    }

    const btnLimpar = document.getElementById('btn-limpar-filtros-crm');
    if (btnLimpar) {
        btnLimpar.style.display = (termo !== '' || status !== 'todos' || tier !== 'todos') ? 'inline-flex' : 'none';
    }
}

function limparFiltrosCrm() {
    const elBusca  = document.getElementById('filtro-rapido');
    const elStatus = document.getElementById('filtro-status-crm');
    const elTier   = document.getElementById('filtro-tier-crm');

    if (elBusca) {
        elBusca.value = '';
        if (window.jQuery && window.jQuery(elBusca).data('select2')) {
            window.jQuery(elBusca).val('').trigger('change');
        }
    }
    if (elStatus) elStatus.value = 'todos';
    if (elTier) elTier.value = 'todos';
    aplicarFiltrosCrm();
}

function filtrarPorStatusKpi(statusKey) {
    if (statusKey !== 'blacklist' && ((statusKey === 'em_uso' && crmAbaAtual === 'quentes') || (crmAbaAtual === 'historico' && statusKey !== 'sem_resposta'))) {
        window.location.href = 'crm_vendas.php?aba=todas&status_crm=' + encodeURIComponent(statusKey);
        return;
    }
    const elStatus = document.getElementById('filtro-status-crm');
    if (elStatus) {
        elStatus.value = statusKey;
        aplicarFiltrosCrm();
        elStatus.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
}

function atualizarContadoresBlacklistDom() {
    const idsBl = new Set();
    document.querySelectorAll('.card-oportunidade[data-blacklist="1"]').forEach(c => {
        if (c.getAttribute('data-removido') === '1') return;
        idsBl.add(String(c.getAttribute('data-cliente-id') || ''));
    });
    const totalBl = idsBl.size;
    const kpiBl = document.getElementById('kpi-blacklist-val');
    if (kpiBl) kpiBl.textContent = String(totalBl);
    const optBl = document.getElementById('opt-status-blacklist');
    if (optBl) optBl.textContent = `🚫 Blacklist — Não quer receber contato (${totalBl})`;
}

document.addEventListener('DOMContentLoaded', () => {
    const elBusca  = document.getElementById('filtro-rapido');
    const elStatus = document.getElementById('filtro-status-crm');
    const elTier   = document.getElementById('filtro-tier-crm');
    const btnLimp  = document.getElementById('btn-limpar-filtros-crm');

    if (elBusca) {
        elBusca.addEventListener('input', aplicarFiltrosCrm);
        elBusca.addEventListener('change', aplicarFiltrosCrm);
        if (window.jQuery) {
            window.jQuery(elBusca).on('change.select2', aplicarFiltrosCrm);
        }
    }
    if (elStatus) elStatus.addEventListener('change', aplicarFiltrosCrm);
    if (elTier) elTier.addEventListener('change', aplicarFiltrosCrm);
    if (btnLimp) btnLimp.addEventListener('click', limparFiltrosCrm);

    aplicarFiltrosCrm();
});

// ════════════════════════════════════════════════════════════════════════
// MODAL INTERATIVO DO CARD (ATENDIMENTO, NÃO RESPONDEU & BLACKLIST)
// ════════════════════════════════════════════════════════════════════════
function atualizarPreviewDescontoModal() {
    if (!crmModalOpData) return;
    const ptsAtual = Number(crmModalOpData.pontos_acumulados || 0);
    const descontoEfetivo = Math.min(ptsAtual, crmPtsDescontoGestor);
    const ptsDepois = Math.max(0, ptsAtual - crmPtsDescontoGestor);

    const elPrev = document.getElementById('m-crm-preview-desconto');
    const elRegra = document.getElementById('m-crm-regra-pts');
    const elBtnPts = document.getElementById('m-crm-btn-pts-txt');
    if (elRegra) elRegra.textContent = String(crmPtsDescontoGestor);
    if (elBtnPts) elBtnPts.textContent = String(crmPtsDescontoGestor);

    if (elPrev) {
        if (ptsAtual <= 0) {
            elPrev.innerHTML = `Saldo atual do cliente: <strong>0 pts</strong>. O contato sem resposta será registrado no histórico CRM (sem saldo negativo).`;
        } else {
            elPrev.innerHTML = `Ao confirmar, serão descontados <strong style="color:#dc2626;">-${formatarPtsCrm(descontoEfetivo)} pts</strong> da carteira: <strong>${formatarPtsCrm(ptsAtual)} pts → ${formatarPtsCrm(ptsDepois)} pts</strong> (registrado na auditoria do cliente).`;
        }
    }
}

function renderEstadoBlacklistModal(data) {
    const isBl = Number(data.crm_blacklist || 0) === 1;
    const banner = document.getElementById('m-crm-blacklist-banner');
    const btnZap = document.getElementById('m-crm-btn-zap');
    const btnZapBlk = document.getElementById('m-crm-btn-zap-blocked');
    const boxAdd = document.getElementById('m-crm-bl-add-box');
    const boxRem = document.getElementById('m-crm-bl-rem-box');
    const remDet = document.getElementById('m-crm-bl-rem-detalhe');

    if (isBl) {
        const motivoTxt = data.crm_blacklist_motivo || 'Cliente solicitou não receber mais contatos';
        const metaTxt = data.crm_blacklist_em_fmt
            ? `Registrado em <strong>${escapeHtmlCrm(data.crm_blacklist_em_fmt)}</strong>${data.crm_blacklist_por ? ` por <strong>${escapeHtmlCrm(data.crm_blacklist_por)}</strong>` : ''}.`
            : '';
        if (banner) {
            banner.style.display = 'block';
            banner.innerHTML = `<div style="font-weight:800; margin-bottom:4px;"><i class="fas fa-ban"></i> CLIENTE NA BLACKLIST — NÃO QUER MAIS RECEBER CONTATO</div>`
                + `<div>Motivo: <strong>${escapeHtmlCrm(motivoTxt)}</strong></div>`
                + (metaTxt ? `<small style="opacity:0.85; display:block; margin-top:3px;">${metaTxt}</small>` : '');
        }
        if (btnZap) btnZap.style.display = 'none';
        if (btnZapBlk) btnZapBlk.style.display = 'flex';
        if (boxAdd) boxAdd.style.display = 'none';
        if (boxRem) boxRem.style.display = 'block';
        if (remDet) {
            remDet.innerHTML = `Motivo registrado: <strong>${escapeHtmlCrm(motivoTxt)}</strong>.`
                + (metaTxt ? ` ${metaTxt}` : '')
                + ` Caso o cliente autorize novamente o contato, remova-o da Blacklist abaixo.`;
        }
    } else {
        if (banner) banner.style.display = 'none';
        if (btnZap) btnZap.style.display = Number(data.sem_oportunidade || 0) === 1 ? 'none' : 'flex';
        if (btnZapBlk) btnZapBlk.style.display = 'none';
        if (boxAdd) boxAdd.style.display = 'block';
        if (boxRem) boxRem.style.display = 'none';
    }
}

function abrirModalInteracaoCrm(cardEl) {
    if (!cardEl) return;
    let data = null;
    try {
        data = JSON.parse(cardEl.getAttribute('data-op-json') || '{}');
    } catch (e) {
        return;
    }
    crmModalCardEl = cardEl;
    crmModalOpData = data;
    const isSemOp = Number(data.sem_oportunidade || 0) === 1;

    // Cabeçalho Pet + Urgência + Tutor
    const iconWrap = document.getElementById('m-crm-pet-icon-wrap');
    const iconEl   = document.getElementById('m-crm-pet-icon');
    if (iconWrap && iconEl) {
        if (isSemOp) {
            iconWrap.style.background = 'rgba(185,28,28,0.16)';
            iconWrap.style.color      = '#dc2626';
            iconEl.className          = 'fas fa-user-slash';
        } else {
            iconWrap.style.background = data.eh_gato ? 'rgba(219,39,119,0.14)' : 'rgba(37,99,235,0.14)';
            iconWrap.style.color      = data.eh_gato ? '#db2777' : '#2563eb';
            iconEl.className          = data.eh_gato ? 'fas fa-cat' : 'fas fa-dog';
        }
    }
    document.getElementById('m-crm-pet-nome').textContent = isSemOp
        ? data.nome_completo
        : `${data.pet_nome} (${data.raca} • ${data.peso_kg} kg)`;
    const badgeEl = document.getElementById('m-crm-status-badge');
    badgeEl.textContent = data.texto_badge;
    badgeEl.style.background = data.bg_badge;
    badgeEl.style.color = data.cor_badge;

    document.getElementById('m-crm-tutor-sub').innerHTML =
        `<i class="fas fa-user-circle"></i> <strong>${escapeHtmlCrm(data.nome_completo)}</strong> &nbsp;·&nbsp; <i class="fas fa-phone-alt"></i> ${escapeHtmlCrm(data.telefone)}`;

    document.getElementById('m-crm-pontos-atual').textContent = formatarPtsCrm(data.pontos_acumulados);
    document.getElementById('m-crm-tier-label').textContent = `${data.tier_label} · Cashback ${formatarMoedaCrm(data.saldo_cashback)}`;
    if (isSemOp) {
        document.getElementById('m-crm-racao-nome').textContent = 'Sem reposição de ração pendente';
        document.getElementById('m-crm-racao-detalhe').textContent = 'Cliente listado via filtro Blacklist (Não Contatar). Consulte o Dossiê 360° ou gerencie a Blacklist abaixo.';
    } else {
        document.getElementById('m-crm-racao-nome').textContent = `${data.nome_produto} — ${formatarMoedaCrm(data.preco_venda)}`;
        document.getElementById('m-crm-racao-detalhe').innerHTML =
            `Pacote <strong>${data.tamanho_embalagem_kg} kg</strong> · Consumo <strong>${data.consumo_dia_g}g/dia</strong> (${data.percentual_consumido}%) · Compra ${data.data_compra_formatada} · Término <strong>${data.data_fim_formatada}</strong>`;
    }

    // Histórico prévio de sem resposta
    const elHist = document.getElementById('m-crm-hist-sem-resp');
    if (!isSemOp && data.tentativas_sem_resposta > 0) {
        elHist.style.display = 'block';
        elHist.innerHTML = `<i class="fas fa-exclamation-circle" style="color:#d97706;"></i> Este cliente já possui <strong>${data.tentativas_sem_resposta} registro(s) de contato sem resposta</strong> nesta oportunidade`
            + (data.ultimo_contato_fmt ? ` (último em <strong>${escapeHtmlCrm(data.ultimo_contato_fmt)}</strong>)` : '')
            + (data.observacao_contato ? `<br><small style="opacity:0.85;">Obs.: ${escapeHtmlCrm(data.observacao_contato)}</small>` : '');
    } else {
        elHist.style.display = 'none';
    }

    // Links de ação já presentes
    document.getElementById('m-crm-btn-zap').href = data.link_zap;
    const btnPdv = document.getElementById('m-crm-btn-pdv');
    if (btnPdv) {
        btnPdv.href = `vendas.php?cliente_id=${data.cliente_id}&produto_id=${data.produto_id}`;
        btnPdv.style.display = isSemOp ? 'none' : 'flex';
    }
    document.getElementById('m-crm-btn-dossie').href = `relatorio_crm.php?cliente_id=${data.cliente_id}`;

    const btnBaixa = document.getElementById('m-crm-btn-baixa');
    if (!isSemOp && data.status === 'Pendente') {
        btnBaixa.style.display = 'flex';
        btnBaixa.disabled = false;
        btnBaixa.innerHTML = '<i class="fas fa-check-circle"></i> Marcar Resolvida / Dar Baixa';
    } else {
        btnBaixa.style.display = 'none';
    }

    const secNoResp = document.getElementById('m-crm-no-resp-section');
    if (secNoResp) secNoResp.style.display = isSemOp ? 'none' : 'block';

    // Limpa campos do painel "Não Respondeu" e "Blacklist"
    const fb = document.getElementById('m-crm-feedback');
    fb.style.display = 'none';
    document.getElementById('m-crm-obs-nao-resp').value = '';
    document.getElementById('m-crm-chk-encerrar-op').checked = false;
    const inpMotBl = document.getElementById('m-crm-motivo-blacklist');
    if (inpMotBl) inpMotBl.value = '';

    const btnNaoResp = document.getElementById('m-crm-btn-nao-respondeu');
    btnNaoResp.disabled = false;

    renderEstadoBlacklistModal(data);
    atualizarPreviewDescontoModal();
    document.getElementById('modal-interacao-crm').classList.add('is-open');
}

function fecharModalInteracaoCrm() {
    document.getElementById('modal-interacao-crm').classList.remove('is-open');
}

document.addEventListener('keydown', e => {
    if (e.key === 'Escape') fecharModalInteracaoCrm();
});

function escapeHtmlCrm(str) {
    return String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

function mostrarFeedbackModalCrm(ok, msg) {
    const fb = document.getElementById('m-crm-feedback');
    if (!fb) return;
    fb.style.display = 'block';
    fb.style.background = ok ? 'rgba(16, 185, 129, 0.14)' : 'rgba(239, 68, 68, 0.14)';
    fb.style.color      = ok ? '#047857' : '#dc2626';
    fb.style.border     = ok ? '1px solid rgba(16, 185, 129, 0.35)' : '1px solid rgba(239, 68, 68, 0.35)';
    fb.innerHTML        = (ok ? '<i class="fas fa-check-circle"></i> ' : '<i class="fas fa-exclamation-triangle"></i> ') + escapeHtmlCrm(msg);
}

function executarBaixaModalCrm() {
    if (!crmModalOpData || !crmModalCardEl) return;
    if (!confirm('Deseja marcar esta reposição como resolvida / venda fechada?')) return;

    const btn = document.getElementById('m-crm-btn-baixa');
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Salvando...';

    fetch('api_atualizar_oportunidade.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id: crmModalOpData.id, status: 'Venda Fechada' })
    })
    .then(r => r.json())
    .then(res => {
        if (res.success) {
            mostrarFeedbackModalCrm(true, 'Oportunidade marcada como Resolvida / Venda Fechada!');
            crmModalCardEl.setAttribute('data-removido', '1');
            aplicarFiltrosCrm();
            setTimeout(fecharModalInteracaoCrm, 900);
        } else {
            mostrarFeedbackModalCrm(false, res.message || 'Falha ao dar baixa.');
            btn.disabled = false;
            btn.innerHTML = '<i class="fas fa-check-circle"></i> Marcar Resolvida / Dar Baixa';
        }
    })
    .catch(() => {
        mostrarFeedbackModalCrm(false, 'Erro de comunicação com o servidor.');
        btn.disabled = false;
        btn.innerHTML = '<i class="fas fa-check-circle"></i> Marcar Resolvida / Dar Baixa';
    });
}

function registrarNaoRespondeuModalCrm() {
    if (!crmModalOpData || !crmModalCardEl) return;

    const obs = (document.getElementById('m-crm-obs-nao-resp').value || '').trim();
    const encerrar = document.getElementById('m-crm-chk-encerrar-op').checked;
    const btn = document.getElementById('m-crm-btn-nao-respondeu');
    const htmlOrig = btn.innerHTML;

    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Registrando e descontando pontos...';

    fetch('api_fidelidade.php?acao=registrar_nao_respondeu_crm', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            cliente_id: crmModalOpData.cliente_id,
            oportunidade_id: crmModalOpData.id,
            observacao: obs,
            encerrar_oportunidade: encerrar ? 1 : 0
        })
    })
    .then(r => r.json())
    .then(res => {
        btn.disabled = false;
        btn.innerHTML = htmlOrig;

        if (!res.success) {
            mostrarFeedbackModalCrm(false, res.message || 'Não foi possível registrar.');
            return;
        }

        const novosPts = Number(res.pontos_acumulados ?? 0);
        const novasTent = Number(res.tentativas_sem_resposta ?? (crmModalOpData.tentativas_sem_resposta + 1));
        const jaTinhaSemResp = crmModalCardEl.getAttribute('data-sem-resposta') === '1';

        // Atualiza dados no modal
        crmModalOpData.pontos_acumulados = novosPts;
        crmModalOpData.tentativas_sem_resposta = novasTent;
        crmModalOpData.ultimo_contato_fmt = res.ultimo_contato_fmt || '';
        crmModalOpData.observacao_contato = obs || 'Cliente não respondeu ao contato CRM';

        document.getElementById('m-crm-pontos-atual').textContent = formatarPtsCrm(novosPts);
        atualizarPreviewDescontoModal();

        const elHist = document.getElementById('m-crm-hist-sem-resp');
        elHist.style.display = 'block';
        elHist.innerHTML = `<i class="fas fa-exclamation-circle" style="color:#d97706;"></i> Este cliente agora possui <strong>${novasTent} registro(s) de contato sem resposta</strong> nesta oportunidade (último em <strong>${escapeHtmlCrm(crmModalOpData.ultimo_contato_fmt)}</strong>).`;

        // Atualiza TODOS os cards deste mesmo cliente na grade com o novo saldo de pontos
        document.querySelectorAll(`.card-oportunidade[data-cliente-id="${crmModalOpData.cliente_id}"]`).forEach(cEl => {
            try {
                const j = JSON.parse(cEl.getAttribute('data-op-json') || '{}');
                j.pontos_acumulados = novosPts;
                if (Number(cEl.getAttribute('data-op-id')) === Number(crmModalOpData.id)) {
                    j.tentativas_sem_resposta = novasTent;
                    j.ultimo_contato_fmt = crmModalOpData.ultimo_contato_fmt;
                    j.observacao_contato = crmModalOpData.observacao_contato;
                }
                cEl.setAttribute('data-op-json', JSON.stringify(j));
            } catch (e) {}
            const ptsNum = cEl.querySelector('.js-pts-num');
            if (ptsNum) ptsNum.textContent = formatarPtsCrm(novosPts);
        });

        // Marca selo "Sem resposta (Nx)" no card da oportunidade
        crmModalCardEl.setAttribute('data-sem-resposta', '1');
        const pillSr = crmModalCardEl.querySelector('.js-card-sem-resp-pill');
        const numSr  = crmModalCardEl.querySelector('.js-sem-resp-num');
        if (pillSr && numSr) {
            numSr.textContent = String(novasTent);
            pillSr.style.display = 'inline-flex';
        }

        if (!jaTinhaSemResp) {
            const kpiSr = document.getElementById('kpi-sem-resposta-val');
            if (kpiSr) kpiSr.textContent = String(Number(kpiSr.textContent || 0) + 1);
        }

        if (encerrar) {
            crmModalCardEl.setAttribute('data-removido', '1');
            mostrarFeedbackModalCrm(true, res.message + ' Oportunidade encerrada como Cancelada.');
            aplicarFiltrosCrm();
            setTimeout(fecharModalInteracaoCrm, 1200);
        } else {
            mostrarFeedbackModalCrm(true, res.message);
            aplicarFiltrosCrm();
        }
    })
    .catch(() => {
        btn.disabled = false;
        btn.innerHTML = htmlOrig;
        mostrarFeedbackModalCrm(false, 'Erro de comunicação ao registrar desconto de pontos.');
    });
}

function toggleConfigDescontoGestor() {
    const box = document.getElementById('m-crm-box-gestor-regra');
    if (box) box.style.display = (box.style.display === 'none' || !box.style.display) ? 'block' : 'none';
}

function salvarRegraDescontoGestor() {
    const inp = document.getElementById('m-crm-inp-regra-gestor');
    if (!inp) return;
    const novoVal = Math.max(0, parseInt(inp.value || '0', 10));

    fetch('api_fidelidade.php?acao=salvar_config_pontuacao_atividades', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ pts_desconto_nao_respondeu: novoVal })
    })
    .then(r => r.json())
    .then(res => {
        if (res.success) {
            crmPtsDescontoGestor = novoVal;
            const kpiPts = document.getElementById('kpi-regra-desc-pts');
            if (kpiPts) kpiPts.textContent = String(novoVal);
            atualizarPreviewDescontoModal();
            toggleConfigDescontoGestor();
            mostrarFeedbackModalCrm(true, `Regra do Gestor atualizada: -${novoVal} pontos por contato sem resposta.`);
        } else {
            mostrarFeedbackModalCrm(false, res.message || 'Erro ao salvar regra do Gestor.');
        }
    })
    .catch(() => mostrarFeedbackModalCrm(false, 'Erro de comunicação ao salvar regra do Gestor.'));
}

function atualizarBlacklistModalCrm(bloquear) {
    if (!crmModalOpData || !crmModalCardEl) return;

    const acaoTxt = bloquear
        ? `Confirmar inclusão de "${crmModalOpData.nome_completo}" na Blacklist (Não Contatar)?\n\nEste cliente sairá das filas ativas de contato e aparecerá no filtro Blacklist do CRM.`
        : `Remover "${crmModalOpData.nome_completo}" da Blacklist e reativar contatos no CRM?`;
    if (!confirm(acaoTxt)) return;

    const motivo = bloquear ? ((document.getElementById('m-crm-motivo-blacklist')?.value || '').trim()) : '';
    const btn = document.getElementById(bloquear ? 'm-crm-btn-add-blacklist' : 'm-crm-btn-rem-blacklist');
    const htmlOrig = btn ? btn.innerHTML : '';
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Atualizando Blacklist...';
    }

    fetch('api_fidelidade.php?acao=atualizar_blacklist_crm', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            cliente_id: crmModalOpData.cliente_id,
            blacklist: bloquear ? 1 : 0,
            motivo: motivo
        })
    })
    .then(r => r.json())
    .then(res => {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = htmlOrig;
        }
        if (!res.success) {
            mostrarFeedbackModalCrm(false, res.message || 'Não foi possível atualizar a Blacklist.');
            return;
        }

        const isBl = Number(res.crm_blacklist || 0) === 1;
        crmModalOpData.crm_blacklist = isBl ? 1 : 0;
        crmModalOpData.crm_blacklist_motivo = res.crm_blacklist_motivo || '';
        crmModalOpData.crm_blacklist_em_fmt = res.crm_blacklist_em_fmt || '';
        crmModalOpData.crm_blacklist_por = res.crm_blacklist_por || '';

        // Atualiza TODOS os cards deste mesmo cliente na grade
        let marcouPrimario = false;
        document.querySelectorAll(`.card-oportunidade[data-cliente-id="${crmModalOpData.cliente_id}"]`).forEach(cEl => {
            cEl.setAttribute('data-blacklist', isBl ? '1' : '0');
            if (isBl && !marcouPrimario) {
                cEl.setAttribute('data-blacklist-primary', '1');
                marcouPrimario = true;
            } else {
                cEl.setAttribute('data-blacklist-primary', '0');
            }
            cEl.classList.toggle('is-blacklisted', isBl);

            try {
                const j = JSON.parse(cEl.getAttribute('data-op-json') || '{}');
                j.crm_blacklist = isBl ? 1 : 0;
                j.crm_blacklist_motivo = crmModalOpData.crm_blacklist_motivo;
                j.crm_blacklist_em_fmt = crmModalOpData.crm_blacklist_em_fmt;
                j.crm_blacklist_por = crmModalOpData.crm_blacklist_por;
                cEl.setAttribute('data-op-json', JSON.stringify(j));
            } catch (e) {}

            const pillBl = cEl.querySelector('.js-card-blacklist-pill');
            if (pillBl) pillBl.style.display = isBl ? 'inline-flex' : 'none';

            const infoBl = cEl.querySelector('.js-card-blacklist-info');
            if (infoBl) {
                infoBl.style.display = isBl ? 'block' : 'none';
                const mEl = infoBl.querySelector('.js-bl-motivo');
                const metaEl = infoBl.querySelector('.js-bl-meta');
                if (mEl) mEl.textContent = crmModalOpData.crm_blacklist_motivo || 'Cliente solicitou não receber mais contatos';
                if (metaEl) {
                    metaEl.textContent = crmModalOpData.crm_blacklist_em_fmt
                        ? `Registrado em ${crmModalOpData.crm_blacklist_em_fmt}${crmModalOpData.crm_blacklist_por ? ' por ' + crmModalOpData.crm_blacklist_por : ''}`
                        : '';
                }
            }

            const btnZ = cEl.querySelector('.js-card-btn-zap');
            const btnZBlk = cEl.querySelector('.js-card-btn-zap-blocked');
            if (btnZ) btnZ.style.display = isBl ? 'none' : 'flex';
            if (btnZBlk) btnZBlk.style.display = isBl ? 'flex' : 'none';

            // Se era um card exclusivo da Blacklist e foi removido, marca para sair da lista
            if (!isBl && cEl.getAttribute('data-blacklist-only') === '1') {
                cEl.setAttribute('data-removido', '1');
            }
        });

        renderEstadoBlacklistModal(crmModalOpData);
        atualizarContadoresBlacklistDom();
        aplicarFiltrosCrm();
        mostrarFeedbackModalCrm(true, res.message);
    })
    .catch(() => {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = htmlOrig;
        }
        mostrarFeedbackModalCrm(false, 'Erro de comunicação ao atualizar a Blacklist.');
    });
}
</script>

<?php include 'includes/_footer.php'; ?>
