<?php
/**
 * ============================================================================
 * COMPONENTE: SISTEMA DE PONTUAÇÃO POR ATIVIDADES (DEFINIDO PELO GESTOR)
 * & TIMELINE HORIZONTAL INTERATIVA DE COMPRAS (ESTILO CHEVRON ALTERNADO)
 * ============================================================================
 * - Hover em qualquer etapa da timeline aumenta o bloco suavemente (scale 1.075).
 * - Clique em qualquer etapa abre o detalhamento completo de todos os itens
 *   daquela compra, descontos aplicados e decomposição dos pontos ganhos.
 * - Configuração de valores de pontos exclusiva para o Gestor (Gerente/Admin).
 * - Concessão rápida de pontos por resposta/atividade disponível para operadores.
 */

$cargoUsuarioTl = $_SESSION['usuario_cargo'] ?? '';
$isGestorTl = in_array($cargoUsuarioTl, ['Gerente', 'Admin'], true);
$cfgPontuacaoTl = crmObterConfigPontuacaoAtividades($pdo, (int)$id_loja_fid, $cfg ?? null);

// Prepara lista de clientes com histórico de compras para a Timeline
// - Se um cliente específico está aberto no Dossiê 360° ($cliente), mostra a timeline dele.
// - Se está no Panorama Geral, carrega os Top 8 clientes compradores para alternância imediata na Timeline.
$clientesTimelineMap = [];
$clienteTimelineAtivoId = 0;

$idsLojasTl = ($id_loja_fid === $id_loja && count($ids_clientes) === 1) ? [$id_loja] : $ids_clientes;
$inLojasTl = implode(',', array_map('intval', $idsLojasTl));

if (!empty($cliente) && !empty($cliente['id'])) {
    $cid = (int)$cliente['id'];
    crmSincronizarPontuacaoVendasCliente($pdo, (int)$id_loja_fid, $cid, $idsLojasTl);
    $clienteTimelineAtivoId = $cid;
    $clientesTimelineMap[$cid] = [
        'id'                => $cid,
        'nome'              => $cliente['nome_completo'],
        'telefone'          => $cliente['telefone'] ?? '',
        'tier'              => $cliFid['tier_atual'] ?? 'Bronze',
        'pontos_acumulados' => (int)($cliFid['pontos_acumulados'] ?? 0),
        'total_gasto'       => (float)($cliFid['total_gasto_historico'] ?? 0),
        'vendas'            => [],
    ];
} else {
    $listaBase = !empty($rankingClientes) ? array_slice($rankingClientes, 0, 8) : array_slice($clientesSelect, 0, 8);
    foreach ($listaBase as $rc) {
        $cid = (int)$rc['id'];
        if ($cid <= 0) continue;
        crmSincronizarPontuacaoVendasCliente($pdo, (int)$id_loja_fid, $cid, $idsLojasTl);
        if ($clienteTimelineAtivoId === 0) {
            $clienteTimelineAtivoId = $cid;
        }
        $clientesTimelineMap[$cid] = [
            'id'                => $cid,
            'nome'              => $rc['nome_completo'],
            'telefone'          => $rc['telefone'] ?? '',
            'tier'              => $rc['tier_atual'] ?? ($rc['tier'] ?? 'Bronze'),
            'pontos_acumulados' => (int)($rc['pontos_acumulados'] ?? ($rc['pontos'] ?? 0)),
            'total_gasto'       => (float)($rc['total_gasto_historico'] ?? 0),
            'vendas'            => [],
        ];
    }
}

// Carrega as últimas 12 compras (em ordem cronológica ascendente, como nos meses do cronograma) de cada cliente da timeline
if (!empty($clientesTimelineMap)) {
    $reaisPorPt = max(0.5, (float)($cfgPontuacaoTl['reais_por_ponto'] ?? 10.0));
    $ptsCompraFixo = max(0, (int)($cfgPontuacaoTl['pts_compra_concluida'] ?? 15));
    $ptsPrimeiraCompra = max(0, (int)($cfgPontuacaoTl['pts_primeira_compra'] ?? 50));
    $ativOpList = array_values($cfgPontuacaoTl['atividades_operador'] ?? []);

    $mesesAbrev = [
        1 => 'Jan', 2 => 'Fev', 3 => 'Mar', 4 => 'Abr', 5 => 'Mai', 6 => 'Jun',
        7 => 'Jul', 8 => 'Ago', 9 => 'Set', 10 => 'Out', 11 => 'Nov', 12 => 'Dez'
    ];

    foreach ($clientesTimelineMap as $cid => &$cInfo) {
        $stVtl = $pdo->prepare("SELECT v.*, COALESCE(u.nome, 'Operador PDV') AS vendedor_nome,
                                       COALESCE(i.nome_unidade, i.nome_fantasia) AS unidade_nome
                                FROM vendas v
                                LEFT JOIN usuarios u ON u.id = v.vendedor_id
                                LEFT JOIN instituicoes i ON i.id = v.instituicao_id
                                WHERE v.cliente_id = ? AND v.instituicao_id IN ({$inLojasTl})
                                ORDER BY v.data_venda DESC, v.id DESC
                                LIMIT 12");
        $stVtl->execute([$cid]);
        $rowsV = array_reverse($stVtl->fetchAll(PDO::FETCH_ASSOC));

        if (empty($rowsV)) {
            continue;
        }

        $vIds = array_map(fn($x) => (int)$x['id'], $rowsV);
        $inVIds = implode(',', $vIds);

        // Itens detalhados de cada venda
        $stItTl = $pdo->query("SELECT vi.*, p.categoria AS prod_categoria
                               FROM venda_itens vi
                               LEFT JOIN produtos p ON p.id = vi.produto_id
                               WHERE vi.venda_id IN ({$inVIds})
                               ORDER BY vi.id ASC");
        $mapItensTl = [];
        foreach ($stItTl->fetchAll(PDO::FETCH_ASSOC) as $itRow) {
            $mapItensTl[(int)$itRow['venda_id']][] = $itRow;
        }

        // Transações de pontos de atividade vinculadas à venda
        $stTrTl = $pdo->prepare("SELECT venda_id, tipo, quantidade, descricao, usuario_operador
                                 FROM fidelidade_transacoes
                                 WHERE cliente_id = ? AND venda_id IN ({$inVIds})
                                 ORDER BY id ASC");
        $stTrTl->execute([$cid]);
        $mapTransTl = [];
        foreach ($stTrTl->fetchAll(PDO::FETCH_ASSOC) as $trRow) {
            $mapTransTl[(int)$trRow['venda_id']][] = $trRow;
        }

        $somaPontosVendas = 0;
        foreach ($rowsV as $idx => $vd) {
            $vid = (int)$vd['id'];
            $ts = strtotime($vd['data_venda']) ?: time();
            $mesNum = (int)date('n', $ts);
            $mesLabel = ($mesesAbrev[$mesNum] ?? date('M', $ts)) . ' ' . date('d', $ts);
            $itensVenda = $mapItensTl[$vid] ?? [];
            $transVenda = $mapTransTl[$vid] ?? [];

            $valTotal = (float)$vd['valor_total'];
            $ptsValor = (int)floor($valTotal / $reaisPorPt);
            $ptsTotalVenda = (int)$vd['pontos_gerados'];
            if ($ptsTotalVenda <= 0) {
                $ptsTotalVenda = max(10, $ptsValor + $ptsCompraFixo);
            }
            $somaPontosVendas += $ptsTotalVenda;

            // Identifica bônus de atividade/resposta, 1ª compra e regras multiplicadoras registrados na etapa
            $atividadesEtapa = [];
            foreach ($transVenda as $trV) {
                $descTr = (string)($trV['descricao'] ?? '');
                if ($trV['tipo'] === 'acumulo_pontos' && stripos($descTr, 'Pontuação de compra cadastrada') === false) {
                    $atividadesEtapa[] = [
                        'rotulo' => $descTr,
                        'pontos' => (int)$trV['quantidade'],
                    ];
                }
            }
            $ptsRestantesBonus = max(0, $ptsTotalVenda - $ptsValor - $ptsCompraFixo);
            if (empty($atividadesEtapa) && $ptsRestantesBonus > 0) {
                if ($idx === 0) {
                    $atividadesEtapa[] = [
                        'rotulo' => 'Bônus 1ª Compra / Cadastro Concluído',
                        'pontos' => $ptsRestantesBonus,
                    ];
                } elseif (!empty($ativOpList)) {
                    $atRef = $ativOpList[$idx % count($ativOpList)];
                    $atividadesEtapa[] = [
                        'rotulo' => $atRef['rotulo'] . ' (Concedido pelo Operador)',
                        'pontos' => $ptsRestantesBonus,
                    ];
                }
            }

            // Define ícone temático da etapa conforme itens comprados
            $temServico = false;
            $temRacao = false;
            $itensFormatados = [];
            foreach ($itensVenda as $it) {
                $isServ = !empty($it['servico_id']);
                if ($isServ) $temServico = true;
                if (stripos((string)$it['nome_produto'], 'Ração') !== false || ($it['prod_categoria'] ?? '') === 'Ração') {
                    $temRacao = true;
                }
                $itensFormatados[] = [
                    'id'             => (int)$it['id'],
                    'nome'           => $it['nome_produto'],
                    'tipo'           => $isServ ? 'Serviço (Clínica/Estética)' : ($it['prod_categoria'] ?: 'Produto Varejo'),
                    'is_servico'     => $isServ,
                    'quantidade'     => (int)$it['quantidade'],
                    'preco_unitario' => (float)$it['preco_unitario'],
                    'subtotal'       => (float)$it['subtotal'],
                ];
            }

            $iconeEtapa = $temServico && !$temRacao ? 'fa-stethoscope' : ($temRacao ? 'fa-bone' : 'fa-shopping-bag');
            if ($idx === 0) {
                $iconeEtapa = 'fa-user-check';
            }

            // Resumo de 3 bullets para o card da Timeline (igual ao modelo da imagem)
            $bullets = [];
            foreach (array_slice($itensFormatados, 0, 2) as $itB) {
                $nomeCurto = mb_strlen($itB['nome'], 'UTF-8') > 24 ? (mb_substr($itB['nome'], 0, 23, 'UTF-8') . '…') : $itB['nome'];
                $bullets[] = "{$itB['quantidade']}x {$nomeCurto}";
            }
            if (count($itensFormatados) > 2) {
                $bullets[] = '+' . (count($itensFormatados) - 2) . ' item(ns) na cesta';
            } elseif (!empty($atividadesEtapa)) {
                $bullets[] = '+' . $atividadesEtapa[0]['pontos'] . ' pts Resposta/Atividade';
            } else {
                $bullets[] = '+' . $ptsTotalVenda . ' pts acumulados';
            }

            $cInfo['vendas'][] = [
                'etapa_num'           => $idx + 1,
                'venda_id'            => $vid,
                'chevron_label'       => $mesLabel,
                'data_curta'          => date('d/m/Y', $ts),
                'data_hora'           => date('d/m/Y H:i', $ts),
                'unidade'             => $vd['unidade_nome'] ?: 'Loja Matriz',
                'vendedor'            => $vd['vendedor_nome'] ?: 'Operador PDV',
                'forma_pagamento'     => $vd['forma_pagamento'] ?: 'PDV',
                'valor_total'         => $valTotal,
                'desconto_total'      => (float)$vd['desconto'],
                'desconto_promocao'   => (float)$vd['desconto_promocao'],
                'desconto_fidelidade' => (float)$vd['desconto_fidelidade'],
                'cashback_gerado'     => (float)$vd['cashback_gerado'],
                'cashback_utilizado'  => (float)$vd['cashback_utilizado'],
                'pontos_total'        => $ptsTotalVenda,
                'pts_valor_compra'    => $ptsValor,
                'pts_bonus_compra'    => $ptsCompraFixo,
                'atividades_bonus'    => $atividadesEtapa,
                'icone'               => $iconeEtapa,
                'bullets'             => $bullets,
                'itens'               => $itensFormatados,
            ];
        }

        if ($cInfo['pontos_acumulados'] < $somaPontosVendas) {
            $cInfo['pontos_acumulados'] = $somaPontosVendas;
        }
    }
    unset($cInfo);
}
?>

<style>
/* ============================================================================
   ESTILOS DA TIMELINE HORIZONTAL DE COMPRAS & PONTUAÇÃO (ESTILO CHEVRON)
   Inspirado no layout de etapas alternadas com zoom no hover e detalhe no clique
   ============================================================================ */
.crm-tl-card {
    background: var(--bg-widget, #ffffff);
    border: 1px solid var(--border-color, #e2e8f0);
    border-radius: 16px;
    padding: 20px 22px;
    margin-bottom: 22px;
    box-shadow: 0 4px 14px rgba(15, 23, 42, 0.05);
}
.crm-tl-rules-strip {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
    padding: 10px 14px;
    border-radius: 12px;
    background: rgba(13, 148, 136, 0.07);
    border: 1px dashed rgba(13, 148, 136, 0.32);
    margin-bottom: 16px;
}
.crm-tl-rule-pill {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 4px 10px;
    border-radius: 99px;
    font-size: 0.74rem;
    font-weight: 700;
    background: var(--bg-widget, #ffffff);
    border: 1px solid var(--border-color, #cbd5e1);
    color: var(--text-dark, #1e293b);
}
.crm-tl-client-switcher {
    display: flex;
    gap: 8px;
    overflow-x: auto;
    padding-bottom: 8px;
    margin-bottom: 14px;
}
.crm-tl-cli-btn {
    padding: 7px 13px;
    border-radius: 99px;
    border: 1px solid var(--border-color, #cbd5e1);
    background: var(--bg-body, #f8fafc);
    color: var(--text-dark, #334155);
    font-size: 0.79rem;
    font-weight: 700;
    cursor: pointer;
    white-space: nowrap;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    transition: all 0.2s ease;
}
.crm-tl-cli-btn:hover {
    border-color: #0d9488;
    transform: translateY(-1px);
}
.crm-tl-cli-btn.active {
    background: linear-gradient(135deg, #0f2d5e, #0d9488);
    color: #ffffff;
    border-color: transparent;
    box-shadow: 0 4px 12px rgba(13, 148, 136, 0.3);
}

/* Container horizontal da Timeline Chevron */
.crm-chevron-scroll {
    overflow-x: auto;
    padding: 18px 10px 22px 10px;
    scrollbar-width: thin;
}
.crm-chevron-track {
    display: flex;
    align-items: stretch;
    min-width: max-content;
}
.crm-tl-col {
    width: 178px;
    flex: 0 0 178px;
    display: flex;
    flex-direction: column;
    position: relative;
    cursor: pointer;
    transition: transform 0.28s cubic-bezier(0.34, 1.56, 0.64, 1), filter 0.22s ease;
    user-select: none;
}
.crm-tl-col + .crm-tl-col {
    margin-left: -10px; /* Encaixe perfeito das setas Chevron */
}
.crm-tl-col:hover {
    transform: scale(1.075);
    z-index: 25;
}
.crm-tl-col.active-stage {
    transform: scale(1.06);
    z-index: 22;
}

/* Metade Superior e Inferior (Alternadas) */
.crm-tl-half-top,
.crm-tl-half-bottom {
    height: 182px;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: flex-end;
    padding: 0 8px;
    position: relative;
}
.crm-tl-half-bottom {
    justify-content: flex-start;
}

/* Bloco de Texto da Etapa (Topo nas ímpares, Base nas pares) */
.crm-tl-text-box {
    width: 100%;
    background: var(--bg-body, #f8fafc);
    border: 1px solid var(--border-color, #e2e8f0);
    border-radius: 11px;
    padding: 8px 10px;
    text-align: left;
    transition: all 0.25s ease;
    box-shadow: 0 2px 6px rgba(15, 23, 42, 0.04);
}
.crm-tl-col:hover .crm-tl-text-box,
.crm-tl-col.active-stage .crm-tl-text-box {
    border-color: #14b8a6;
    box-shadow: 0 10px 22px -6px rgba(13, 148, 136, 0.28);
    background: var(--bg-widget, #ffffff);
}
.crm-tl-box-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 4px;
    padding-bottom: 4px;
    margin-bottom: 5px;
    border-bottom: 2.5px solid #1e3a8a;
}
.crm-tl-col.is-even .crm-tl-box-head {
    border-bottom-color: #0d9488;
}
.crm-tl-box-title {
    font-size: 0.78rem;
    font-weight: 800;
    color: var(--text-dark, #0f172a);
    white-space: nowrap;
}
.crm-tl-pts-badge {
    font-size: 0.68rem;
    font-weight: 800;
    padding: 1px 6px;
    border-radius: 99px;
    background: rgba(245, 158, 11, 0.18);
    color: #d97706;
    white-space: nowrap;
}
.crm-tl-bullets {
    list-style: none;
    padding: 0;
    margin: 0;
    font-size: 0.71rem;
    color: var(--text-light, #475569);
    line-height: 1.35;
}
.crm-tl-bullets li {
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    display: flex;
    align-items: center;
    gap: 5px;
}
.crm-tl-bullets li::before {
    content: "o";
    font-weight: 800;
    font-size: 0.65rem;
    color: #1e3a8a;
}
.crm-tl-col.is-even .crm-tl-bullets li::before {
    color: #0d9488;
}

/* Haste Vertical + Círculo (o) + Medalhão de Ícone */
.crm-tl-connector {
    height: 62px;
    width: 100%;
    position: relative;
    display: flex;
    align-items: center;
    justify-content: center;
}
.crm-tl-stem-line {
    width: 2px;
    height: 100%;
    background: #1e3a8a;
    position: relative;
}
.crm-tl-col.is-even .crm-tl-stem-line {
    background: #0d9488;
}
.crm-tl-stem-dot {
    width: 11px;
    height: 11px;
    border-radius: 50%;
    background: var(--bg-widget, #ffffff);
    border: 2.5px solid #1e3a8a;
    position: absolute;
    left: 50%;
    transform: translateX(-50%);
}
.crm-tl-col.is-odd .crm-tl-stem-dot {
    top: -4px;
}
.crm-tl-col.is-even .crm-tl-stem-dot {
    bottom: -4px;
    border-color: #0d9488;
}
.crm-tl-medallion {
    width: 34px;
    height: 34px;
    border-radius: 50%;
    background: var(--bg-widget, #ffffff);
    border: 2px solid rgba(30, 58, 138, 0.25);
    box-shadow: 0 3px 8px rgba(15, 23, 42, 0.12);
    display: flex;
    align-items: center;
    justify-content: center;
    color: #1e3a8a;
    font-size: 0.85rem;
    position: absolute;
    left: calc(50% - 42px);
    top: 50%;
    transform: translateY(-50%);
    transition: transform 0.25s ease, background 0.25s ease;
}
.crm-tl-col.is-even .crm-tl-medallion {
    color: #0d9488;
    border-color: rgba(13, 148, 136, 0.3);
}
.crm-tl-col:hover .crm-tl-medallion,
.crm-tl-col.active-stage .crm-tl-medallion {
    transform: translateY(-50%) scale(1.14);
    background: #f0fdfa;
}

/* Barra Central em Formato Seta Chevron (Igual à Print) */
.crm-tl-chevron-bar {
    height: 40px;
    width: 100%;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    color: #ffffff;
    font-weight: 800;
    font-size: 0.84rem;
    letter-spacing: 0.3px;
    clip-path: polygon(0% 0%, calc(100% - 14px) 0%, 100% 50%, calc(100% - 14px) 100%, 0% 100%, 14px 50%);
    background: linear-gradient(135deg, #0b2559 0%, #1d4ed8 100%);
    box-shadow: inset 0 1px 0 rgba(255,255,255,0.25);
    padding: 0 14px;
    line-height: 1.1;
}
.crm-tl-col.is-even .crm-tl-chevron-bar {
    background: linear-gradient(135deg, #0f766e 0%, #14b8a6 100%);
}
.crm-tl-col.active-stage .crm-tl-chevron-bar {
    filter: brightness(1.18);
    box-shadow: 0 0 14px rgba(20, 184, 166, 0.55);
}
.crm-tl-chevron-sub {
    font-size: 0.65rem;
    font-weight: 700;
    opacity: 0.92;
    color: #fef08a;
}

/* Painel Expansível de Detalhes dos Itens e Pontos ao Clicar */
.crm-tl-detail-drawer {
    display: none;
    margin-top: 14px;
    background: var(--bg-body, #f8fafc);
    border: 1.5px solid #14b8a6;
    border-radius: 14px;
    padding: 18px 20px;
    animation: tlSlideDown 0.22s ease-out;
}
@keyframes tlSlideDown {
    from { opacity: 0; transform: translateY(-6px); }
    to { opacity: 1; transform: translateY(0); }
}

/* Dark Theme Support */
html.dark-theme .crm-tl-card,
html.dark-theme .crm-tl-rule-pill {
    background: #151f32;
    border-color: #263552;
    color: #f1f5f9;
}
html.dark-theme .crm-tl-text-box,
html.dark-theme .crm-tl-detail-drawer {
    background: #0f172a;
    border-color: #2b3d5c;
    color: #f8fafc;
}
html.dark-theme .crm-tl-box-title {
    color: #f8fafc;
}
html.dark-theme .crm-tl-bullets {
    color: #94a3b8;
}
html.dark-theme .crm-tl-medallion,
html.dark-theme .crm-tl-stem-dot {
    background: #151f32;
}
html.dark-theme .crm-tl-col.is-odd .crm-tl-box-head {
    border-bottom-color: #38bdf8;
}
html.dark-theme .crm-tl-col.is-odd .crm-tl-stem-line {
    background: #38bdf8;
}
html.dark-theme .crm-tl-col.is-odd .crm-tl-stem-dot {
    border-color: #38bdf8;
}
html.dark-theme .crm-tl-col.is-odd .crm-tl-medallion {
    color: #38bdf8;
    border-color: rgba(56, 189, 248, 0.35);
}
</style>

<!-- ════════════════════════════════════════════════════════════════════════ -->
<!-- CARD PRINCIPAL: PONTUAÇÃO POR ATIVIDADES & TIMELINE CHEVRON DE COMPRAS   -->
<!-- ════════════════════════════════════════════════════════════════════════ -->
<div class="crm-tl-card" id="sec-timeline-compras-pontos">
    <div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:12px; margin-bottom:12px;">
        <div>
            <h3 style="margin:0 0 4px 0; font-size:1.12rem; font-weight:800; color:var(--text-dark,#0f172a); display:flex; align-items:center; gap:8px;">
                <i class="fas fa-stream" style="color:#0d9488;"></i>
                Linha do Tempo de Compras & Pontuação por Atividades
            </h3>
            <small style="color:var(--text-light,#64748b); font-size:0.82rem;">
                Passe o mouse sobre uma etapa para ampliar e <strong>clique em qualquer compra</strong> para inspecionar todos os itens e os pontos ganhos.
            </small>
        </div>

        <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
            <button type="button" class="btn btn-sm" onclick="abrirModalConcederPontosAtividade()" style="background:#0d9488; color:#ffffff; border:none; border-radius:9px; padding:8px 13px; font-weight:700; font-size:0.8rem; cursor:pointer; display:inline-flex; align-items:center; gap:6px;">
                <i class="fas fa-hand-holding-heart"></i> + Dar Pontos por Resposta (Operador)
            </button>
            <?php if ($isGestorTl): ?>
                <button type="button" class="btn btn-sm" onclick="document.getElementById('modal-config-pontuacao-gestor').style.display='flex'" style="background:#1e3a8a; color:#ffffff; border:none; border-radius:9px; padding:8px 13px; font-weight:700; font-size:0.8rem; cursor:pointer; display:inline-flex; align-items:center; gap:6px;">
                    <i class="fas fa-sliders-h"></i> Definir Pontos por Atividade (Gestor)
                </button>
            <?php else: ?>
                <span style="font-size:0.75rem; font-weight:700; color:#64748b; padding:6px 10px; border-radius:8px; border:1px solid var(--border-color,#cbd5e1);">
                    <i class="fas fa-lock"></i> Pontos definidos pelo Gestor
                </span>
            <?php endif; ?>
        </div>
    </div>

    <!-- Faixa com as Regras Ativas de Pontuação definidas pelo Gestor -->
    <div class="crm-tl-rules-strip">
        <span style="font-size:0.74rem; font-weight:800; color:#0f766e; text-transform:uppercase;">
            <i class="fas fa-award"></i> Tabela de Pontos (Gestor):
        </span>
        <span class="crm-tl-rule-pill">
            <i class="fas fa-coins" style="color:#10b981;"></i> 1 pt a cada R$ <?php echo number_format((float)$cfgPontuacaoTl['reais_por_ponto'], 2, ',', '.'); ?>
        </span>
        <span class="crm-tl-rule-pill">
            <i class="fas fa-shopping-bag" style="color:#3b82f6;"></i> Compra Cadastrada: <strong style="color:#d97706;">+<?php echo (int)$cfgPontuacaoTl['pts_compra_concluida']; ?> pts</strong>
        </span>
        <?php foreach (($cfgPontuacaoTl['atividades_operador'] ?? []) as $atItem):
            if (empty($atItem['ativo']) || (int)$atItem['pontos'] <= 0) continue;
        ?>
            <span class="crm-tl-rule-pill">
                <i class="<?php echo htmlspecialchars($atItem['icone']); ?>" style="color:<?php echo htmlspecialchars($atItem['cor']); ?>;"></i>
                <?php echo htmlspecialchars($atItem['rotulo']); ?>:
                <strong style="color:#d97706;">+<?php echo (int)$atItem['pontos']; ?> pts</strong>
            </span>
        <?php endforeach; ?>
    </div>

    <?php if (count($clientesTimelineMap) > 1): ?>
        <!-- Seletor Rápido de Cliente quando estiver no Panorama Geral -->
        <div class="crm-tl-client-switcher">
            <?php foreach ($clientesTimelineMap as $cidBtn => $cObjBtn): ?>
                <button type="button"
                        class="crm-tl-cli-btn <?php echo $cidBtn === $clienteTimelineAtivoId ? 'active' : ''; ?>"
                        onclick="trocarClienteTimelineCrm(<?php echo (int)$cidBtn; ?>, this)">
                    <i class="fas fa-user-check"></i>
                    <span><?php echo htmlspecialchars($cObjBtn['nome']); ?></span>
                    <span style="background:rgba(245,158,11,0.22); color:#fbbf24; padding:1px 7px; border-radius:99px; font-size:0.72rem;">
                        <?php echo number_format($cObjBtn['pontos_acumulados'], 0, ',', '.'); ?> pts
                    </span>
                </button>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <!-- Container onde a Timeline Chevron é renderizada -->
    <div class="crm-chevron-scroll">
        <div class="crm-chevron-track" id="crm-chevron-track-container"></div>
    </div>

    <!-- Painel de Detalhamento Completo ao Clicar em Qualquer Compra da Timeline -->
    <div class="crm-tl-detail-drawer" id="crm-tl-detail-drawer"></div>
</div>

<!-- ════════════════════════════════════════════════════════════════════════ -->
<!-- MODAL: CONCEDER PONTOS POR RESPOSTA / ATIVIDADE (OPERADOR / BALCÃO)      -->
<!-- ════════════════════════════════════════════════════════════════════════ -->
<div class="modal-overlay" id="modal-conceder-pontos-atividade" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.75); z-index:10060; align-items:center; justify-content:center; backdrop-filter:blur(4px);">
    <div class="modal-content" style="background:var(--bg-widget,#fff); color:var(--text-dark,#0f172a); border:1px solid var(--border-color,#cbd5e1); border-radius:16px; width:95%; max-width:480px; padding:24px;">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px; border-bottom:1px solid var(--border-color,#e2e8f0); padding-bottom:10px;">
            <h3 style="margin:0; font-size:1.05rem; display:flex; align-items:center; gap:8px;">
                <i class="fas fa-star" style="color:#f59e0b;"></i> Conceder Pontos por Resposta / Atividade
            </h3>
            <button type="button" onclick="document.getElementById('modal-conceder-pontos-atividade').style.display='none'" style="background:none; border:none; font-size:1.4rem; color:#94a3b8; cursor:pointer;">&times;</button>
        </div>
        <p style="font-size:0.82rem; color:var(--text-light,#64748b); margin:0 0 14px 0;">
            Selecione a atividade cumprida pelo cliente. A quantidade de pontos é aplicada automaticamente conforme a regra definida pelo Gestor.
        </p>
        <form id="form-conceder-pontos-atividade" onsubmit="submeterPontosAtividadeCliente(event)">
            <input type="hidden" id="inp-pts-venda-id" value="">
            <div style="margin-bottom:12px;">
                <label style="font-size:0.78rem; font-weight:700; display:block; margin-bottom:4px;">Cliente Cadastrado</label>
                <select id="sel-pts-cliente-id" class="form-control" style="width:100%; padding:9px; border-radius:8px; border:1px solid var(--border-color,#cbd5e1);" required>
                    <?php if (!empty($cliente) && !empty($cliente['id'])): ?>
                        <option value="<?php echo (int)$cliente['id']; ?>" selected><?php echo htmlspecialchars($cliente['nome_completo']); ?></option>
                    <?php endif; ?>
                    <?php foreach ($clientesSelect as $csOpt): ?>
                        <?php if (!empty($cliente) && (int)$csOpt['id'] === (int)$cliente['id']) continue; ?>
                        <option value="<?php echo (int)$csOpt['id']; ?>"><?php echo htmlspecialchars($csOpt['nome_completo']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="margin-bottom:12px;">
                <label style="font-size:0.78rem; font-weight:700; display:block; margin-bottom:4px;">Atividade / Resposta Realizada (Pontos fixos pelo Gestor)</label>
                <select id="sel-pts-codigo-atividade" class="form-control" style="width:100%; padding:9px; border-radius:8px; border:1px solid var(--border-color,#cbd5e1);" required>
                    <?php foreach (($cfgPontuacaoTl['atividades_operador'] ?? []) as $codOp => $atOp):
                        if (empty($atOp['ativo']) || (int)$atOp['pontos'] <= 0) continue;
                    ?>
                        <option value="<?php echo htmlspecialchars($codOp); ?>">
                            <?php echo htmlspecialchars($atOp['rotulo']); ?> (+<?php echo (int)$atOp['pontos']; ?> pts)
                        </option>
                    <?php endforeach; ?>
                    <option value="agendamento_concluido">Comparecimento em Agendamento (+<?php echo (int)$cfgPontuacaoTl['pts_agendamento_concluido']; ?> pts)</option>
                    <option value="reposicao_racao">Reposição Nutricional no Prazo (+<?php echo (int)$cfgPontuacaoTl['pts_reposicao_racao']; ?> pts)</option>
                </select>
            </div>
            <div style="margin-bottom:16px;">
                <label style="font-size:0.78rem; font-weight:700; display:block; margin-bottom:4px;">Observação Rápida (Opcional)</label>
                <input type="text" id="inp-pts-observacao" class="form-control" placeholder="Ex: Respondeu confirmação no WhatsApp / Indicou cliente..." style="width:100%; padding:9px; border-radius:8px; border:1px solid var(--border-color,#cbd5e1);">
            </div>
            <div style="display:flex; justify-content:flex-end; gap:8px;">
                <button type="button" class="btn btn-secondary" onclick="document.getElementById('modal-conceder-pontos-atividade').style.display='none'">Cancelar</button>
                <button type="submit" class="btn btn-primary" style="background:#0d9488; border-color:#0d9488; font-weight:700;">
                    <i class="fas fa-check-circle"></i> Creditar Pontos
                </button>
            </div>
        </form>
    </div>
</div>

<?php if ($isGestorTl): ?>
<!-- ════════════════════════════════════════════════════════════════════════ -->
<!-- MODAL EXCLUSIVO DO GESTOR: DEFINIR PONTOS POR ATIVIDADE & RESPOSTA       -->
<!-- ════════════════════════════════════════════════════════════════════════ -->
<div class="modal-overlay" id="modal-config-pontuacao-gestor" style="display:<?php echo !empty($_GET['abrir_config_pontos']) ? 'flex' : 'none'; ?>; position:fixed; inset:0; background:rgba(15,23,42,0.78); z-index:10070; align-items:center; justify-content:center; backdrop-filter:blur(4px);">
    <div class="modal-content" style="background:var(--bg-widget,#fff); color:var(--text-dark,#0f172a); border:1px solid var(--border-color,#cbd5e1); border-radius:18px; width:95%; max-width:560px; padding:24px; max-height:92vh; overflow-y:auto;">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px; border-bottom:1px solid var(--border-color,#e2e8f0); padding-bottom:10px;">
            <div>
                <h3 style="margin:0; font-size:1.1rem; display:flex; align-items:center; gap:8px;">
                    <i class="fas fa-user-shield" style="color:#1e3a8a;"></i> Tabela de Pontuação por Atividades (Exclusivo Gestor)
                </h3>
                <small style="color:var(--text-light,#64748b);">Os operadores do PDV podem conceder as atividades abaixo, mas somente o Gestor define quantos pontos cada uma vale.</small>
            </div>
            <button type="button" onclick="document.getElementById('modal-config-pontuacao-gestor').style.display='none'" style="background:none; border:none; font-size:1.4rem; color:#94a3b8; cursor:pointer;">&times;</button>
        </div>

        <form id="form-config-pontuacao-gestor" onsubmit="salvarConfigPontuacaoGestor(event)">
            <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px; margin-bottom:14px;">
                <div>
                    <label style="font-size:0.76rem; font-weight:700; display:block; margin-bottom:4px;">R$ Gastos para ganhar 1 Ponto</label>
                    <input type="number" step="0.50" min="0.50" id="cfg-pts-reais-por-ponto" value="<?php echo number_format((float)$cfgPontuacaoTl['reais_por_ponto'], 2, '.', ''); ?>" class="form-control" required>
                </div>
                <div>
                    <label style="font-size:0.76rem; font-weight:700; display:block; margin-bottom:4px;">Bônus Fixo por Compra Cadastrada (pts)</label>
                    <input type="number" min="0" id="cfg-pts-compra-concluida" value="<?php echo (int)$cfgPontuacaoTl['pts_compra_concluida']; ?>" class="form-control" required>
                </div>
                <div>
                    <label style="font-size:0.76rem; font-weight:700; display:block; margin-bottom:4px;">Bônus 1ª Compra / Cadastro (pts)</label>
                    <input type="number" min="0" id="cfg-pts-primeira-compra" value="<?php echo (int)$cfgPontuacaoTl['pts_primeira_compra']; ?>" class="form-control" required>
                </div>
                <div>
                    <label style="font-size:0.76rem; font-weight:700; display:block; margin-bottom:4px;">Comparecimento Agendamento (pts)</label>
                    <input type="number" min="0" id="cfg-pts-agendamento" value="<?php echo (int)$cfgPontuacaoTl['pts_agendamento_concluido']; ?>" class="form-control" required>
                </div>
                <div style="grid-column: 1 / -1;">
                    <label style="font-size:0.76rem; font-weight:700; display:block; margin-bottom:4px; color:#dc2626;">
                        <i class="fas fa-user-times"></i> Desconto por Não Responder Contato CRM (pts descontados)
                    </label>
                    <input type="number" min="0" max="5000" id="cfg-pts-desconto-nao-respondeu" value="<?php echo (int)($cfgPontuacaoTl['pts_desconto_nao_respondeu'] ?? 15); ?>" class="form-control" required>
                </div>
            </div>

            <h4 style="font-size:0.84rem; font-weight:800; color:#0d9488; margin:0 0 8px 0; text-transform:uppercase;">
                <i class="fas fa-cash-register"></i> Bônus de Resposta / Engajamento Disponíveis para o Operador no PDV
            </h4>
            <div style="display:flex; flex-direction:column; gap:8px; margin-bottom:16px;">
                <?php foreach (($cfgPontuacaoTl['atividades_operador'] ?? []) as $codG => $atG): ?>
                    <div style="display:grid; grid-template-columns:auto 1fr 100px; gap:10px; align-items:center; padding:8px 10px; border-radius:10px; background:var(--bg-body,#f8fafc); border:1px solid var(--border-color,#e2e8f0);">
                        <input type="checkbox" class="cfg-ativ-check" data-cod="<?php echo htmlspecialchars($codG); ?>" <?php echo !empty($atG['ativo']) ? 'checked' : ''; ?>>
                        <div style="display:flex; align-items:center; gap:7px; font-size:0.83rem; font-weight:700;">
                            <i class="<?php echo htmlspecialchars($atG['icone']); ?>" style="color:<?php echo htmlspecialchars($atG['cor']); ?>;"></i>
                            <span><?php echo htmlspecialchars($atG['rotulo']); ?></span>
                        </div>
                        <div style="display:flex; align-items:center; gap:4px;">
                            <input type="number" min="0" max="5000" class="form-control cfg-ativ-pts" data-cod="<?php echo htmlspecialchars($codG); ?>" value="<?php echo (int)$atG['pontos']; ?>" style="padding:5px 8px; font-weight:800; text-align:right;">
                            <small style="font-weight:700; color:#d97706;">pts</small>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <div style="display:flex; justify-content:flex-end; gap:8px;">
                <button type="button" class="btn btn-secondary" onclick="document.getElementById('modal-config-pontuacao-gestor').style.display='none'">Cancelar</button>
                <button type="submit" class="btn btn-primary" style="background:#1e3a8a; border-color:#1e3a8a; font-weight:800;">
                    <i class="fas fa-save"></i> Salvar Pontuação do Gestor
                </button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
const CRM_TIMELINE_DATA = <?php echo json_encode($clientesTimelineMap, JSON_UNESCAPED_UNICODE); ?>;
let crmTlClienteAtualId = <?php echo (int)$clienteTimelineAtivoId; ?>;
let crmTlVendaSelecionadaId = 0;

function fmtMoedaTl(v) {
    return new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(Number(v || 0));
}

function escapeHtmlTl(s) {
    return String(s ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

function renderizarTimelineChevronCliente(clienteId) {
    crmTlClienteAtualId = Number(clienteId || 0);
    const track = document.getElementById('crm-chevron-track-container');
    const drawer = document.getElementById('crm-tl-detail-drawer');
    if (!track) return;

    const cliObj = CRM_TIMELINE_DATA[crmTlClienteAtualId];
    if (!cliObj || !Array.isArray(cliObj.vendas) || cliObj.vendas.length === 0) {
        track.innerHTML = `<div style="padding:24px; color:#64748b; font-size:0.88rem;">Nenhuma compra registrada para exibir no cronograma deste cliente.</div>`;
        if (drawer) drawer.style.display = 'none';
        return;
    }

    const htmlCols = cliObj.vendas.map((v, idx) => {
        const isOdd = (idx % 2 === 0); // 1ª, 3ª, 5ª no topo (como Jan, Mar, May na imagem)
        const posClass = isOdd ? 'is-odd' : 'is-even';
        const bulletsHtml = (v.bullets || []).map(b => `<li>${escapeHtmlTl(b)}</li>`).join('');

        const summaryBox = `
            <div class="crm-tl-text-box">
                <div class="crm-tl-box-head">
                    <span class="crm-tl-box-title">Venda #${v.venda_id}</span>
                    <span class="crm-tl-pts-badge">+${v.pontos_total} pts</span>
                </div>
                <div style="font-size:0.75rem; font-weight:800; color:#10b981; margin-bottom:3px;">
                    ${fmtMoedaTl(v.valor_total)}
                </div>
                <ul class="crm-tl-bullets">${bulletsHtml}</ul>
            </div>
        `;

        const connector = `
            <div class="crm-tl-connector">
                <div class="crm-tl-stem-line">
                    <span class="crm-tl-stem-dot"></span>
                </div>
                <div class="crm-tl-medallion">
                    <i class="fas ${escapeHtmlTl(v.icone)}"></i>
                </div>
            </div>
        `;

        const chevronBar = `
            <div class="crm-tl-chevron-bar">
                <span>${escapeHtmlTl(v.chevron_label)}</span>
                <span class="crm-tl-chevron-sub">+${v.pontos_total} pts · ${v.itens.length} it.</span>
            </div>
        `;

        return `
            <div class="crm-tl-col ${posClass}" data-venda-id="${v.venda_id}" onclick="selecionarEtapaTimelineCrm(${v.venda_id})">
                <div class="crm-tl-half-top">
                    ${isOdd ? (summaryBox + connector) : ''}
                </div>
                ${chevronBar}
                <div class="crm-tl-half-bottom">
                    ${!isOdd ? (connector + summaryBox) : ''}
                </div>
            </div>
        `;
    }).join('');

    track.innerHTML = htmlCols;

    // Seleciona automaticamente a compra mais recente para já mostrar o funcionamento
    const ultimaVenda = cliObj.vendas[cliObj.vendas.length - 1];
    if (ultimaVenda) {
        selecionarEtapaTimelineCrm(ultimaVenda.venda_id, false);
    }
}

function selecionarEtapaTimelineCrm(vendaId, rolarSuave = true) {
    crmTlVendaSelecionadaId = Number(vendaId || 0);
    document.querySelectorAll('#crm-chevron-track-container .crm-tl-col').forEach(col => {
        col.classList.toggle('active-stage', Number(col.getAttribute('data-venda-id')) === crmTlVendaSelecionadaId);
    });

    const cliObj = CRM_TIMELINE_DATA[crmTlClienteAtualId];
    const drawer = document.getElementById('crm-tl-detail-drawer');
    if (!cliObj || !drawer) return;

    const venda = (cliObj.vendas || []).find(v => Number(v.venda_id) === crmTlVendaSelecionadaId);
    if (!venda) return;

    const itensRows = (venda.itens || []).map((it, i) => `
        <tr>
            <td><strong>#${i + 1}</strong></td>
            <td>
                <i class="fas ${it.is_servico ? 'fa-stethoscope' : 'fa-box'}" style="color:${it.is_servico ? '#8b5cf6' : '#3b82f6'}; margin-right:5px;"></i>
                <strong>${escapeHtmlTl(it.nome)}</strong>
            </td>
            <td><span style="font-size:0.74rem; padding:2px 8px; border-radius:99px; background:rgba(148,163,184,0.15);">${escapeHtmlTl(it.tipo)}</span></td>
            <td style="text-align:center; font-weight:700;">${it.quantidade}</td>
            <td style="text-align:right;">${fmtMoedaTl(it.preco_unitario)}</td>
            <td style="text-align:right; font-weight:800; color:#10b981;">${fmtMoedaTl(it.subtotal)}</td>
        </tr>
    `).join('');

    const bonusAtivHtml = (venda.atividades_bonus || []).map(ab => `
        <span style="display:inline-flex; align-items:center; gap:5px; padding:4px 10px; border-radius:99px; background:rgba(34,197,94,0.14); color:#16a34a; font-size:0.76rem; font-weight:800;">
            <i class="fas fa-check-circle"></i> ${escapeHtmlTl(ab.rotulo)}: +${ab.pontos} pts
        </span>
    `).join('');

    drawer.innerHTML = `
        <div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:12px; margin-bottom:14px; padding-bottom:10px; border-bottom:1px solid var(--border-color,#cbd5e1);">
            <div>
                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                    <span style="background:#0d9488; color:#fff; padding:3px 10px; border-radius:99px; font-size:0.75rem; font-weight:800;">
                        Etapa #${venda.etapa_num} · Venda #${venda.venda_id}
                    </span>
                    <strong style="font-size:1rem;">${escapeHtmlTl(cliObj.nome)}</strong>
                    <span style="font-size:0.82rem; color:#64748b;">
                        <i class="far fa-calendar-alt"></i> ${escapeHtmlTl(venda.data_hora)} · ${escapeHtmlTl(venda.forma_pagamento)} · Atendido por ${escapeHtmlTl(venda.vendedor)}
                    </span>
                </div>
            </div>
            <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                <span style="background:rgba(245,158,11,0.18); color:#d97706; padding:5px 12px; border-radius:99px; font-size:0.84rem; font-weight:900;">
                    <i class="fas fa-star"></i> +${venda.pontos_total} pontos ganhos nesta compra
                </span>
                <button type="button" onclick="abrirModalConcederPontosAtividade(${cliObj.id}, ${venda.venda_id})" style="background:#1e3a8a; color:#fff; border:none; border-radius:8px; padding:6px 11px; font-size:0.76rem; font-weight:700; cursor:pointer;">
                    <i class="fas fa-plus"></i> + Dar Pontos de Resposta nesta Venda
                </button>
            </div>
        </div>

        <!-- Decomposição da Pontuação desta Compra -->
        <div style="display:flex; flex-wrap:wrap; gap:8px; align-items:center; margin-bottom:14px;">
            <span style="font-size:0.75rem; font-weight:800; color:#64748b; text-transform:uppercase;">Origem dos Pontos:</span>
            <span style="padding:4px 10px; border-radius:99px; background:rgba(59,130,246,0.12); color:#2563eb; font-size:0.76rem; font-weight:700;">
                <i class="fas fa-coins"></i> Valor da Compra: +${venda.pts_valor_compra} pts
            </span>
            <span style="padding:4px 10px; border-radius:99px; background:rgba(139,92,246,0.12); color:#7c3aed; font-size:0.76rem; font-weight:700;">
                <i class="fas fa-shopping-bag"></i> Bônus de Compra Cadastrada: +${venda.pts_bonus_compra} pts
            </span>
            ${bonusAtivHtml}
        </div>

        <!-- Tabela Detalhada dos Itens da Compra -->
        <div style="overflow-x:auto;">
            <table class="data-table" style="width:100%; border-collapse:collapse; font-size:0.83rem;">
                <thead>
                    <tr>
                        <th style="width:50px;">Item</th>
                        <th>Produto / Serviço Comprado</th>
                        <th>Categoria / Tipo</th>
                        <th style="text-align:center;">Qtd</th>
                        <th style="text-align:right;">Preço Unit.</th>
                        <th style="text-align:right;">Subtotal</th>
                    </tr>
                </thead>
                <tbody>
                    ${itensRows || '<tr><td colspan="6">Itens não detalhados nesta venda.</td></tr>'}
                </tbody>
            </table>
        </div>

        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-top:12px; padding-top:10px; border-top:1px dashed var(--border-color,#cbd5e1); font-size:0.83rem;">
            <div>
                ${venda.desconto_promocao > 0 ? `<span style="color:#be185d; font-weight:700; margin-right:10px;">Promoção: -${fmtMoedaTl(venda.desconto_promocao)}</span>` : ''}
                ${venda.desconto_fidelidade > 0 ? `<span style="color:#047857; font-weight:700; margin-right:10px;">Fidelidade: -${fmtMoedaTl(venda.desconto_fidelidade)}</span>` : ''}
                ${venda.cashback_gerado > 0 ? `<span style="color:#0d9488; font-weight:700;">Cashback Gerado: +${fmtMoedaTl(venda.cashback_gerado)}</span>` : ''}
            </div>
            <div style="font-size:1rem; font-weight:900; color:#10b981;">
                Total Líquido Pago: ${fmtMoedaTl(venda.valor_total)}
            </div>
        </div>
    `;
    drawer.style.display = 'block';
    if (rolarSuave) {
        drawer.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }
}

function trocarClienteTimelineCrm(clienteId, btnEl) {
    document.querySelectorAll('.crm-tl-cli-btn').forEach(b => b.classList.remove('active'));
    if (btnEl) btnEl.classList.add('active');
    renderizarTimelineChevronCliente(clienteId);
}

function abrirModalConcederPontosAtividade(clienteId = 0, vendaId = 0) {
    const selCli = document.getElementById('sel-pts-cliente-id');
    const inpVenda = document.getElementById('inp-pts-venda-id');
    if (selCli && (clienteId || crmTlClienteAtualId)) {
        selCli.value = String(clienteId || crmTlClienteAtualId);
    }
    if (inpVenda) {
        inpVenda.value = vendaId ? String(vendaId) : '';
    }
    document.getElementById('modal-conceder-pontos-atividade').style.display = 'flex';
}

function submeterPontosAtividadeCliente(ev) {
    ev.preventDefault();
    const cliId = document.getElementById('sel-pts-cliente-id').value;
    const codAtiv = document.getElementById('sel-pts-codigo-atividade').value;
    const vendaId = document.getElementById('inp-pts-venda-id').value;
    const obs = document.getElementById('inp-pts-observacao').value;

    fetch('api_fidelidade.php?acao=conceder_pontos_atividade_cliente', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            cliente_id: cliId,
            codigo_atividade: codAtiv,
            venda_id: vendaId,
            observacao: obs
        })
    })
    .then(r => r.json())
    .then(res => {
        alert(res.message || 'Operação concluída.');
        if (res.success) window.location.reload();
    });
}

function salvarConfigPontuacaoGestor(ev) {
    ev.preventDefault();
    const atividades = {};
    document.querySelectorAll('.cfg-ativ-pts').forEach(inp => {
        const cod = inp.getAttribute('data-cod');
        const chk = document.querySelector(`.cfg-ativ-check[data-cod="${cod}"]`);
        atividades[cod] = {
            pontos: Number(inp.value || 0),
            ativo: chk ? chk.checked : true
        };
    });

    fetch('api_fidelidade.php?acao=salvar_config_pontuacao_atividades', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            reais_por_ponto: Number(document.getElementById('cfg-pts-reais-por-ponto').value || 10),
            pts_compra_concluida: Number(document.getElementById('cfg-pts-compra-concluida').value || 15),
            pts_primeira_compra: Number(document.getElementById('cfg-pts-primeira-compra').value || 50),
            pts_agendamento_concluido: Number(document.getElementById('cfg-pts-agendamento').value || 30),
            pts_desconto_nao_respondeu: Number((document.getElementById('cfg-pts-desconto-nao-respondeu') || {}).value ?? 15),
            atividades_operador: atividades
        })
    })
    .then(r => r.json())
    .then(res => {
        alert(res.message || 'Configuração salva!');
        if (res.success) window.location.reload();
    });
}

document.addEventListener('DOMContentLoaded', () => {
    if (crmTlClienteAtualId > 0) {
        renderizarTimelineChevronCliente(crmTlClienteAtualId);
    }
});
</script>
