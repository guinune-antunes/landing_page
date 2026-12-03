<?php
require 'includes/verifica_login.php';
require 'conexao.php';
require_once __DIR__ . '/includes/unidades.php';
require_once __DIR__ . '/includes/motor_fidelidade.php';

$cargo = $_SESSION['usuario_cargo'] ?? '';
$id_loja = $_SESSION['instituicao_id'] ?? 0;

// Se for Admin geral, permite visualizar/gerenciar uma loja ativa
if ($id_loja == 0 && $cargo === 'Admin') {
    $id_loja = intval($_GET['loja_id'] ?? 0);
    if ($id_loja <= 0) {
        $id_loja = (int)$pdo->query("SELECT id FROM instituicoes ORDER BY id ASC LIMIT 1")->fetchColumn() ?: 1;
    }
}

crmGarantirColunasTravasElegibilidade($pdo);
$id_loja_fid = obterInstituicaoFidelidade($pdo, (int)$id_loja);

// 1. Busca Configuração Atual do Programa (consolidada na matriz/unidade de fidelidade)
$stCfg = $pdo->prepare("SELECT * FROM fidelidade_config WHERE instituicao_id = ?");
$stCfg->execute([$id_loja_fid]);
$cfg = $stCfg->fetch(PDO::FETCH_ASSOC);

if (!$cfg) {
    // Defaults inteligentes
    $cfg = [
        'tipo_programa' => 'selos',
        'compras_para_recompensa' => 10,
        'recompensa_tipo' => 'desconto_percentual',
        'recompensa_valor' => 15.00,
        'limite_desconto_recompensa' => 50.00,
        'reais_por_ponto' => 1.00,
        'cashback_percentual' => 5.00,
        'validade_meses' => 6,
        'notificar_expiracao' => 1,
        'dias_aviso_expiracao' => 15,
        'notificar_whatsapp' => 1,
        'notificar_email' => 0,
        'cor_cartao_hex' => '#1abc9c',
        'cor_cartao_secundaria' => '#2c3e50',
        'estilo_cartao' => 'modern_gradient',
        'logo_cartao' => null,
        'texto_cartao' => 'Cartão Fidelidade Pet VIP',
        'regras_aceleradores' => json_encode(['terca_dobro' => true, 'aniversario' => true, 'servicos_bonus' => true]),
        'tiers_config' => json_encode([
            ['nome' => 'Bronze', 'meta' => 0, 'beneficio' => '1x pontos + Selos normais'],
            ['nome' => 'Prata', 'meta' => 500, 'beneficio' => '1.2x pontos + 5% desc. no aniversário'],
            ['nome' => 'Ouro VIP', 'meta' => 1500, 'beneficio' => '1.5x pontos + Brinde na tosa + Fila VIP']
        ])
    ];
}

$aceleradores = json_decode($cfg['regras_aceleradores'] ?? '{}', true) ?: [];
$tiersTodos = crmObterTiersConfigurados($cfg, false);
$tiers = crmObterTiersConfigurados($cfg, true);
$tiersPadraoCatalogo = crmObterTiersPadrao();

// 2. Busca Promoções Ativas e Históricas + contagem de usos
$stPromos = $pdo->prepare("SELECT p.*, prod.nome_produto, prod.codigo_barras,
                          (SELECT COUNT(*) FROM promocao_usos pu WHERE pu.promocao_id = p.id) as total_usos_reais
                          FROM promocoes p 
                          LEFT JOIN produtos prod ON p.produto_id = prod.id 
                          WHERE p.instituicao_id = ? 
                          ORDER BY p.id DESC");
$stPromos->execute([$id_loja]);
$promocoes = $stPromos->fetchAll(PDO::FETCH_ASSOC);

// 3. Busca Produtos para o dropdown do criador de promoções
$stProds = $pdo->prepare("SELECT id, nome_produto, preco_venda, quantidade_estoque FROM produtos WHERE instituicao_id = ? ORDER BY nome_produto ASC LIMIT 200");
$stProds->execute([$id_loja]);
$produtos_loja = $stProds->fetchAll(PDO::FETCH_ASSOC);

// 4. Busca Serviços para o catálogo de resgate
$stServ = $pdo->prepare("SELECT id, nome_servico, preco_padrao FROM servicos WHERE instituicao_id = ? ORDER BY nome_servico ASC");
$stServ->execute([$id_loja]);
$servicos_loja = $stServ->fetchAll(PDO::FETCH_ASSOC);

// 5. KPIs de Auditoria e Desempenho
$stKpiTotalCli = $pdo->prepare("SELECT COUNT(*) FROM cliente_fidelidade WHERE instituicao_id = ?");
$stKpiTotalCli->execute([$id_loja]);
$total_clientes_fidelizados = (int)$stKpiTotalCli->fetchColumn();

$stKpiSelos = $pdo->prepare("SELECT SUM(selos_atuais) FROM cliente_fidelidade WHERE instituicao_id = ?");
$stKpiSelos->execute([$id_loja]);
$total_selos_circulando = (int)($stKpiSelos->fetchColumn() ?: 0);

$stKpiCiclos = $pdo->prepare("SELECT SUM(ciclos_completados) FROM cliente_fidelidade WHERE instituicao_id = ?");
$stKpiCiclos->execute([$id_loja]);
$total_ciclos_resgatados = (int)($stKpiCiclos->fetchColumn() ?: 0);

$stKpiDesc = $pdo->prepare("SELECT SUM(valor_recompensa) FROM fidelidade_transacoes WHERE instituicao_id = ? AND tipo = 'resgate_recompensa' AND MONTH(data_transacao) = MONTH(CURRENT_DATE()) AND YEAR(data_transacao) = YEAR(CURRENT_DATE())");
$stKpiDesc->execute([$id_loja]);
$total_descontos_mes = (float)($stKpiDesc->fetchColumn() ?: 0.0);

// Histórico de Transações de Auditoria
$stLogs = $pdo->prepare("SELECT t.*, c.nome_completo 
                        FROM fidelidade_transacoes t 
                        JOIN clientes c ON t.cliente_id = c.id 
                        WHERE t.instituicao_id = ? 
                        ORDER BY t.data_transacao DESC LIMIT 15");
$stLogs->execute([$id_loja]);
$transacoes_recentes = $stLogs->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Fidelização & Promoções';
$paginaAtiva = 'fidelizacao';
include 'includes/_head.php';
?>

<!-- Biblioteca QRCode.js via CDN -->
<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>

<style>
    /* ── DESIGN SYSTEM & ESTILOS DA TELA DE FIDELIZAÇÃO ── */
    .fid-top-nav {
        display: flex;
        gap: 12px;
        margin-bottom: 25px;
        border-bottom: 2px solid #e2e8f0;
        padding-bottom: 12px;
        flex-wrap: wrap;
    }
    .fid-tab-btn {
        padding: 10px 20px;
        border-radius: 10px;
        font-weight: 600;
        font-size: 0.95rem;
        cursor: pointer;
        border: 1px solid #cbd5e1;
        background: #ffffff;
        color: #475569;
        display: inline-flex;
        align-items: center;
        gap: 8px;
        transition: all 0.25s ease;
        text-decoration: none;
    }
    .fid-tab-btn:hover {
        background: #f8fafc;
        border-color: #94a3b8;
    }
    .fid-tab-btn.active {
        background: #1abc9c;
        color: #ffffff;
        border-color: #1abc9c;
        box-shadow: 0 4px 12px rgba(26, 188, 156, 0.3);
    }

    .tab-content-panel {
        display: none;
        animation: fadeInTab 0.3s ease;
    }
    .tab-content-panel.active {
        display: block;
    }
    @keyframes fadeInTab {
        from { opacity: 0; transform: translateY(6px); }
        to { opacity: 1; transform: translateY(0); }
    }

    /* ── GRID E CARDS ── */
    .fid-grid-2col {
        display: grid;
        grid-template-columns: 1fr 1.1fr;
        gap: 25px;
        align-items: start;
    }
    @media(max-width: 1024px) {
        .fid-grid-2col { grid-template-columns: 1fr; }
    }

    /* ── CARTÃO VIP PREVIEW INTERATIVO ── */
    .vip-card-preview-box {
        position: sticky;
        top: 20px;
    }
    .vip-card-display {
        border-radius: 24px;
        padding: 24px 22px;
        color: #ffffff;
        box-shadow: 0 20px 35px rgba(0,0,0,0.25), 0 0 0 1px rgba(255,255,255,0.15) inset;
        position: relative;
        overflow: hidden;
        transition: background 0.4s ease, transform 0.3s;
    }
    .vip-card-display:hover {
        transform: translateY(-3px);
    }
    .vip-card-display::after {
        content: '';
        position: absolute;
        top: -40%;
        right: -25%;
        width: 260px;
        height: 260px;
        background: radial-gradient(circle, rgba(255,255,255,0.2) 0%, rgba(255,255,255,0) 70%);
        border-radius: 50%;
        pointer-events: none;
    }

    .vip-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 18px;
    }
    .vip-brand {
        display: flex;
        align-items: center;
        gap: 12px;
    }
    .vip-logo-box {
        width: 44px;
        height: 44px;
        border-radius: 12px;
        background: rgba(255,255,255,0.2);
        backdrop-filter: blur(8px);
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.3rem;
        overflow: hidden;
    }
    .vip-logo-box img {
        width: 100%;
        height: 100%;
        object-fit: cover;
    }
    .vip-title-text h4 {
        font-size: 1.05rem;
        font-weight: 700;
        margin: 0;
        line-height: 1.2;
    }
    .vip-title-text small {
        font-size: 0.72rem;
        opacity: 0.85;
        text-transform: uppercase;
        letter-spacing: 0.5px;
    }
    .vip-tier-badge {
        background: rgba(255,255,255,0.25);
        backdrop-filter: blur(10px);
        padding: 5px 12px;
        border-radius: 20px;
        font-size: 0.78rem;
        font-weight: 700;
        border: 1px solid rgba(255,255,255,0.3);
        display: flex;
        align-items: center;
        gap: 6px;
    }

    /* Selos no cartão */
    .vip-stamps-tray {
        background: rgba(0,0,0,0.18);
        backdrop-filter: blur(10px);
        border-radius: 16px;
        padding: 16px 12px;
        margin-bottom: 16px;
        border: 1px solid rgba(255,255,255,0.1);
    }
    .vip-stamps-header {
        display: flex;
        justify-content: space-between;
        font-size: 0.8rem;
        font-weight: 600;
        margin-bottom: 10px;
    }
    .vip-stamps-slots {
        display: grid;
        grid-template-columns: repeat(5, 1fr);
        gap: 8px;
    }
    .vip-slot {
        aspect-ratio: 1/1;
        border-radius: 50%;
        background: rgba(255,255,255,0.15);
        border: 2px dashed rgba(255,255,255,0.4);
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 0.75rem;
        font-weight: 700;
        color: rgba(255,255,255,0.8);
        transition: all 0.3s;
    }
    .vip-slot.filled {
        background: #ffffff;
        border: 2px solid #f1c40f;
        color: #d35400;
        box-shadow: 0 4px 10px rgba(241, 196, 15, 0.4);
    }
    .vip-slot.reward-slot {
        background: rgba(241, 196, 15, 0.25);
        border-color: #f1c40f;
        color: #f1c40f;
    }
    .vip-slot.reward-slot.filled {
        background: linear-gradient(135deg, #f39c12, #f1c40f);
        color: #fff;
        border-color: #fff;
    }

    .vip-footer {
        display: flex;
        justify-content: space-between;
        align-items: flex-end;
    }
    .vip-client-info small {
        font-size: 0.68rem;
        opacity: 0.8;
        display: block;
        text-transform: uppercase;
    }
    .vip-client-info strong {
        font-size: 0.95rem;
    }
    .vip-qr-holder {
        background: white;
        padding: 5px;
        border-radius: 8px;
        box-shadow: 0 4px 8px rgba(0,0,0,0.2);
    }
    #preview-qr canvas, #preview-qr img {
        width: 50px;
        height: 50px;
        display: block;
    }

    /* ── CARDS DE PROMOÇÃO ── */
    .promos-grid {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
        gap: 22px;
        margin-top: 20px;
    }
    .promo-card {
        background: #ffffff;
        border-radius: 16px;
        border: 1px solid #e2e8f0;
        box-shadow: 0 4px 16px rgba(0,0,0,0.05);
        overflow: hidden;
        display: flex;
        flex-direction: column;
        transition: transform 0.25s, box-shadow 0.25s;
        position: relative;
    }
    .promo-card:hover {
        transform: translateY(-4px);
        box-shadow: 0 10px 25px rgba(0,0,0,0.1);
    }
    .promo-banner {
        height: 170px;
        background: #f1f5f9;
        position: relative;
        overflow: hidden;
    }
    .promo-banner img {
        width: 100%;
        height: 100%;
        object-fit: cover;
    }
    .promo-banner-placeholder {
        width: 100%;
        height: 100%;
        display: flex;
        align-items: center;
        justify-content: center;
        color: #94a3b8;
        font-size: 3rem;
        background: linear-gradient(135deg, #e2e8f0, #cbd5e1);
    }
    .promo-badge-off {
        position: absolute;
        top: 12px;
        left: 12px;
        background: #e11d48;
        color: white;
        font-weight: 800;
        font-size: 0.85rem;
        padding: 5px 12px;
        border-radius: 20px;
        box-shadow: 0 4px 10px rgba(225, 29, 72, 0.4);
    }
    .promo-status-badge {
        position: absolute;
        top: 12px;
        right: 12px;
        padding: 4px 10px;
        border-radius: 20px;
        font-size: 0.75rem;
        font-weight: 700;
    }
    .promo-status-badge.active { background: #2ecc71; color: white; }
    .promo-status-badge.expired { background: #94a3b8; color: white; }

    /* CONTADOR REGRESSIVO EM TEMPO REAL */
    .promo-countdown-strip {
        background: #0f172a;
        color: #f8fafc;
        padding: 8px 14px;
        font-size: 0.8rem;
        font-weight: 600;
        display: flex;
        align-items: center;
        justify-content: space-between;
    }
    .promo-countdown-strip i { color: #f1c40f; }

    .promo-body {
        padding: 18px;
        display: flex;
        flex-direction: column;
        flex: 1;
    }
    .promo-title {
        font-size: 1.05rem;
        font-weight: 700;
        color: #1e293b;
        margin-bottom: 6px;
    }
    .promo-desc {
        font-size: 0.85rem;
        color: #64748b;
        margin-bottom: 12px;
        line-height: 1.4;
    }
    .promo-price-row {
        display: flex;
        align-items: baseline;
        gap: 10px;
        margin-top: auto;
        padding-top: 10px;
        border-top: 1px solid #f1f5f9;
    }
    .promo-old-price {
        font-size: 0.85rem;
        text-decoration: line-through;
        color: #94a3b8;
    }
    .promo-new-price {
        font-size: 1.25rem;
        font-weight: 800;
        color: #27ae60;
    }
    .promo-actions {
        display: flex;
        gap: 8px;
        margin-top: 15px;
    }

    /* ── FORMULÁRIOS ESTILIZADOS ── */
    .form-section-title {
        font-size: 1.05rem;
        font-weight: 700;
        color: #1e293b;
        margin-bottom: 15px;
        display: flex;
        align-items: center;
        gap: 10px;
        border-bottom: 2px solid #f1f5f9;
        padding-bottom: 8px;
    }
    .toggle-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        background: #f8fafc;
        border: 1px solid #e2e8f0;
        padding: 12px 16px;
        border-radius: 10px;
        margin-bottom: 10px;
    }
    .color-picker-box {
        display: flex;
        align-items: center;
        gap: 10px;
    }
    .color-picker-box input[type="color"] {
        width: 44px;
        height: 40px;
        border: none;
        border-radius: 8px;
        cursor: pointer;
        padding: 0;
        background: none;
    }

    /* Terminal de Balcão */
    .balcao-terminal {
        background: linear-gradient(135deg, #1e293b, #0f172a);
        color: white;
        border-radius: 20px;
        padding: 25px;
        box-shadow: 0 10px 30px rgba(0,0,0,0.25);
    }

    /* ── DARK MODE COMPLETO DA TELA FIDELIZAÇÃO & MODAIS ── */
    html.dark-theme .fid-top-nav {
        border-bottom-color: var(--border-color, #22324f);
    }
    html.dark-theme .fid-tab-btn {
        background: #131f37;
        color: #cbd5e1;
        border-color: #22324f;
    }
    html.dark-theme .fid-tab-btn:hover {
        background: #1e2c4a;
        color: #ffffff;
    }
    html.dark-theme .page-header p {
        color: #94a3b8 !important;
    }
    html.dark-theme .fid-tab-btn.active {
        background: #0d9488;
        color: #ffffff;
        border-color: #14b8a6;
    }
    html.dark-theme .fid-hub-card,
    html.dark-theme .fid-config-details,
    html.dark-theme .fid-regra-card,
    html.dark-theme .promo-card,
    html.dark-theme .fid-empty-box,
    html.dark-theme #tab-promos > .widget-card,
    html.dark-theme #tab-catalogo .widget-card,
    html.dark-theme #tab-auditoria .widget-card {
        background: var(--bg-widget, #131f37) !important;
        border-color: var(--border-color, #22324f) !important;
        color: var(--text-dark, #f1f5f9) !important;
        box-shadow: 0 8px 24px rgba(0, 0, 0, 0.28) !important;
    }
    html.dark-theme .fid-hub-card h2,
    html.dark-theme #tab-promos h3,
    html.dark-theme .promo-title,
    html.dark-theme .form-section-title,
    html.dark-theme .fid-config-details summary,
    html.dark-theme #tab-catalogo h4,
    html.dark-theme #tab-catalogo strong,
    html.dark-theme .fid-empty-box h3 {
        color: #f1f5f9 !important;
    }
    html.dark-theme .form-section-title {
        border-bottom-color: #22324f !important;
    }
    html.dark-theme .fid-hub-card p,
    html.dark-theme #tab-promos p,
    html.dark-theme .promo-desc,
    html.dark-theme #tab-catalogo p,
    html.dark-theme #tab-auditoria p,
    html.dark-theme .fid-regra-meta {
        color: #94a3b8 !important;
    }
    html.dark-theme .fid-regra-meta strong {
        color: #e2e8f0 !important;
    }
    html.dark-theme .fid-regra-status.is-ativa {
        color: #34d399 !important;
    }
    html.dark-theme .fid-presets-box {
        background: #0c1527 !important;
        border-color: #26395b !important;
    }
    html.dark-theme .fid-presets-box strong {
        color: #94a3b8 !important;
    }
    html.dark-theme .btn-preset-regra {
        background: #162440 !important;
        border-color: #283b5f !important;
        color: #e2e8f0 !important;
        transition: all 0.18s ease;
    }
    html.dark-theme .btn-preset-regra:hover {
        background: #1e3156 !important;
        border-color: #14b8a6 !important;
        color: #ffffff !important;
    }
    html.dark-theme .fid-regra-card:hover {
        border-color: #2dd4bf !important;
        transform: translateY(-2px);
    }
    html.dark-theme .fid-regra-mec-pill {
        background: rgba(148, 163, 184, 0.14) !important;
        color: #cbd5e1 !important;
    }
    html.dark-theme .fid-regra-badge-pol {
        background: rgba(20, 184, 166, 0.14) !important;
        color: #5eead4 !important;
        border-color: rgba(45, 212, 191, 0.32) !important;
    }
    html.dark-theme .fid-regra-badge-neutral {
        background: rgba(148, 163, 184, 0.14) !important;
        color: #cbd5e1 !important;
        border-color: rgba(148, 163, 184, 0.25) !important;
    }
    html.dark-theme .fid-regra-badge-ciclo {
        background: rgba(59, 130, 246, 0.18) !important;
        color: #93c5fd !important;
    }
    html.dark-theme .fid-badge-trava-tier {
        background: rgba(168, 85, 247, 0.2) !important;
        color: #d8b4fe !important;
        border-color: rgba(192, 132, 252, 0.4) !important;
    }
    html.dark-theme .fid-badge-trava-pts {
        background: rgba(234, 179, 8, 0.18) !important;
        color: #fde047 !important;
        border-color: rgba(250, 204, 21, 0.35) !important;
    }
    html.dark-theme .fid-regra-divider,
    html.dark-theme .fid-regra-actions,
    html.dark-theme .promo-price-row,
    html.dark-theme .fid-config-inner {
        border-color: #22324f !important;
    }
    html.dark-theme .fid-regra-actions .btn-secondary,
    html.dark-theme #modal-construtor-regra .btn-secondary,
    html.dark-theme #promo-modal .btn-secondary {
        background: #1e2c4a !important;
        color: #e2e8f0 !important;
        border: 1px solid #334a70 !important;
    }
    html.dark-theme .fid-regra-actions .btn-secondary:hover,
    html.dark-theme #modal-construtor-regra .btn-secondary:hover,
    html.dark-theme #promo-modal .btn-secondary:hover {
        background: #273a61 !important;
        color: #ffffff !important;
    }
    html.dark-theme .fid-btn-cartao {
        background: rgba(56, 189, 248, 0.16) !important;
        color: #7dd3fc !important;
    }
    html.dark-theme .fid-btn-excluir,
    html.dark-theme .btn-delete-promo,
    html.dark-theme #btn-remover-img-fundo-regra {
        background: rgba(239, 68, 68, 0.16) !important;
        color: #fca5a5 !important;
        border-color: rgba(248, 113, 113, 0.3) !important;
    }
    html.dark-theme .btn-edit-promo {
        background: #1e2c4a !important;
        color: #e2e8f0 !important;
        border-color: #334155 !important;
    }
    html.dark-theme .promo-banner {
        background: #0c1527 !important;
    }
    html.dark-theme .promo-banner-placeholder {
        background: linear-gradient(135deg, #0f172a, #1e293b) !important;
        color: #475569 !important;
    }
    html.dark-theme .promo-prod-tag {
        color: #60a5fa !important;
    }
    html.dark-theme .promo-new-price {
        color: #34d399 !important;
    }
    html.dark-theme #form-fidelidade-config label {
        color: #cbd5e1 !important;
    }
    html.dark-theme #form-fidelidade-config input:not([type="checkbox"]),
    html.dark-theme #form-fidelidade-config select {
        background: #091122 !important;
        color: #f1f5f9 !important;
        border-color: #26395b !important;
    }
    html.dark-theme #tab-catalogo .data-table thead tr,
    html.dark-theme #tab-catalogo .data-table tbody tr,
    html.dark-theme #tab-auditoria .data-table thead tr,
    html.dark-theme #tab-auditoria .data-table tbody tr {
        border-color: #22324f !important;
    }
    html.dark-theme #tab-catalogo .data-table th,
    html.dark-theme #tab-auditoria .data-table th {
        color: #94a3b8 !important;
    }
    html.dark-theme #tab-catalogo .data-table td,
    html.dark-theme #tab-auditoria .data-table td {
        color: #e2e8f0 !important;
    }
    html.dark-theme .fid-cat-pts {
        background: rgba(234, 179, 8, 0.18) !important;
        color: #fde047 !important;
    }
    html.dark-theme #tab-auditoria .kpi-card .card-icon[style*="fee2e2"] {
        background: rgba(239, 68, 68, 0.18) !important;
        color: #f87171 !important;
    }
    html.dark-theme .fid-cat-box,
    html.dark-theme .toggle-row {
        background: #0c1527 !important;
        border-color: #22324f !important;
        color: #cbd5e1 !important;
    }
    html.dark-theme .fid-cat-box div {
        color: #94a3b8 !important;
    }
    html.dark-theme .fid-cat-box .badge[style*="dcfce7"] {
        background: rgba(34, 197, 94, 0.18) !important;
        color: #4ade80 !important;
    }
    html.dark-theme .fid-cat-box .badge[style*="fef3c7"] {
        background: rgba(245, 158, 11, 0.18) !important;
        color: #fbbf24 !important;
    }
    html.dark-theme .fid-tier-bronze {
        background: rgba(205, 127, 50, 0.12) !important;
        border-color: rgba(205, 127, 50, 0.35) !important;
    }
    html.dark-theme .fid-tier-bronze strong,
    html.dark-theme .fid-tier-bronze span,
    html.dark-theme .fid-tier-bronze div {
        color: #fdba74 !important;
    }
    html.dark-theme .fid-tier-prata {
        background: rgba(148, 163, 184, 0.12) !important;
        border-color: rgba(148, 163, 184, 0.32) !important;
    }
    html.dark-theme .fid-tier-prata strong,
    html.dark-theme .fid-tier-prata span,
    html.dark-theme .fid-tier-prata div {
        color: #cbd5e1 !important;
    }
    html.dark-theme .fid-tier-ouro {
        background: rgba(245, 158, 11, 0.13) !important;
        border-color: rgba(250, 204, 21, 0.35) !important;
    }
    html.dark-theme .fid-tier-ouro strong,
    html.dark-theme .fid-tier-ouro span,
    html.dark-theme .fid-tier-ouro div {
        color: #fde047 !important;
    }

    /* Modais Nova Regra & Nova Promoção em Tema Escuro */
    html.dark-theme #modal-construtor-regra,
    html.dark-theme #promo-modal {
        background: rgba(4, 9, 20, 0.82) !important;
    }
    html.dark-theme #modal-construtor-regra .modal-content,
    html.dark-theme #promo-modal .modal-content {
        background: #0f1a2e !important;
        color: #f1f5f9 !important;
        border: 1px solid #26395b !important;
        box-shadow: 0 25px 60px rgba(0, 0, 0, 0.65) !important;
    }
    html.dark-theme #modal-construtor-regra h3,
    html.dark-theme #modal-construtor-regra h4,
    html.dark-theme #promo-modal h3 {
        color: #f8fafc !important;
    }
    html.dark-theme #modal-construtor-regra label,
    html.dark-theme #promo-modal label {
        color: #cbd5e1 !important;
    }
    html.dark-theme #modal-construtor-regra small,
    html.dark-theme #promo-modal small {
        color: #94a3b8 !important;
    }
    html.dark-theme #modal-card-live-preview small {
        color: rgba(255, 255, 255, 0.88) !important;
    }
    html.dark-theme #modal-construtor-regra input[type="checkbox"],
    html.dark-theme #promo-modal input[type="checkbox"],
    html.dark-theme .fid-regra-card input[type="checkbox"] {
        accent-color: #14b8a6;
    }
    html.dark-theme #modal-construtor-regra input[type="color"] {
        border: 1px solid #334a70 !important;
        background: #091122 !important;
    }
    html.dark-theme #modal-construtor-regra input:not([type="checkbox"]):not([type="color"]):not([type="file"]),
    html.dark-theme #modal-construtor-regra select,
    html.dark-theme #modal-construtor-regra textarea,
    html.dark-theme #promo-modal input:not([type="checkbox"]):not([type="color"]):not([type="file"]),
    html.dark-theme #promo-modal select,
    html.dark-theme #promo-modal textarea {
        background: #091122 !important;
        color: #f1f5f9 !important;
        border-color: #26395b !important;
    }
    html.dark-theme #modal-construtor-regra input:focus,
    html.dark-theme #modal-construtor-regra select:focus,
    html.dark-theme #promo-modal input:focus,
    html.dark-theme #promo-modal select:focus,
    html.dark-theme #promo-modal textarea:focus {
        border-color: #14b8a6 !important;
        outline: none;
    }
    html.dark-theme #modal-construtor-regra .fid-modal-header,
    html.dark-theme #modal-construtor-regra .fid-modal-footer,
    html.dark-theme #promo-modal .fid-modal-header {
        border-color: #22324f !important;
    }
    html.dark-theme .fid-modal-box-5b {
        background: rgba(20, 184, 166, 0.08) !important;
        border-color: rgba(45, 212, 191, 0.28) !important;
    }
    html.dark-theme .fid-modal-box-5b > label {
        color: #2dd4bf !important;
    }
    html.dark-theme .fid-modal-box-5c {
        background: rgba(139, 92, 246, 0.11) !important;
        border-color: rgba(167, 139, 250, 0.34) !important;
    }
    html.dark-theme .fid-modal-box-5c .fid-box-5c-title {
        color: #c4b5fd !important;
    }
    html.dark-theme #regra-trava-resumo-badge {
        background: rgba(139, 92, 246, 0.24) !important;
        color: #ddd6fe !important;
    }
    html.dark-theme .fid-tier-pill-opt {
        background: #0b1326 !important;
        border-color: rgba(167, 139, 250, 0.4) !important;
        color: #f1f5f9 !important;
    }
    html.dark-theme .fid-tier-pill-opt:hover {
        border-color: #a78bfa !important;
        background: #172340 !important;
    }
    html.dark-theme .fid-modal-box-promo-pol {
        background: rgba(225, 29, 72, 0.1) !important;
        border-color: rgba(244, 63, 94, 0.32) !important;
    }
    html.dark-theme .fid-modal-box-promo-pol > label {
        color: #fda4af !important;
    }
    html.dark-theme .fid-modal-col-preview,
    html.dark-theme #box-dias-semana {
        background: #0b1326 !important;
        border-color: #22324f !important;
    }
    html.dark-theme .fid-upload-dropzone {
        background: #131f37 !important;
        border-color: #334a70 !important;
    }
    html.dark-theme #regra-img-thumb-box {
        background: #1e2c4a !important;
        color: #94a3b8 !important;
    }
    html.dark-theme #regra-img-nome-arquivo {
        color: #e2e8f0 !important;
    }
    html.dark-theme #promo-img-input {
        background: #091122 !important;
        border-color: #334a70 !important;
        color: #cbd5e1 !important;
    }
    html.dark-theme #promo-preco-calculado {
        background: #091122 !important;
        color: #34d399 !important;
    }

    /* ── EDITOR INTERATIVO DE 10+ TIERS POR PONTUAÇÃO ── */
    .fid-tiers-toolbar {
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 10px;
        margin-bottom: 14px;
    }
    .fid-tiers-counter-pill {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 5px 12px;
        border-radius: 999px;
        font-size: 0.78rem;
        font-weight: 800;
        background: rgba(16, 185, 129, 0.14);
        color: #047857;
        border: 1px solid rgba(16, 185, 129, 0.35);
    }
    html.dark-theme .fid-tiers-counter-pill {
        background: rgba(16, 185, 129, 0.18);
        color: #34d399;
        border-color: rgba(52, 211, 153, 0.38);
    }
    .fid-tiers-preview-strip {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 6px;
        padding: 10px 12px;
        border-radius: 10px;
        background: #f8fafc;
        border: 1px dashed #cbd5e1;
        margin-bottom: 14px;
        font-size: 0.76rem;
    }
    html.dark-theme .fid-tiers-preview-strip {
        background: #0c1527;
        border-color: #26395b;
        color: #cbd5e1;
    }
    .fid-tiers-list {
        display: flex;
        flex-direction: column;
        gap: 11px;
        max-height: 620px;
        overflow-y: auto;
        padding-right: 4px;
    }
    .fid-tier-editor-card {
        border-radius: 12px;
        padding: 12px 14px;
        background: #f8fafc;
        border: 1px solid #e2e8f0;
        border-left: 5px solid #0d9488;
        transition: opacity 0.2s ease, border-color 0.2s ease, background 0.2s ease;
    }
    html.dark-theme .fid-tier-editor-card {
        background: #0c1527;
        border-color: #22324f;
    }
    .fid-tier-editor-card.is-inativo {
        opacity: 0.56;
        border-style: dashed;
        border-left-style: solid;
    }
    .fid-tier-editor-card.is-inativo:hover {
        opacity: 0.85;
    }
    .fid-tier-top-row {
        display: flex;
        align-items: center;
        gap: 10px;
        flex-wrap: wrap;
        margin-bottom: 10px;
    }
    .fid-tier-switch-wrap {
        display: inline-flex;
        align-items: center;
        gap: 7px;
        cursor: pointer;
        user-select: none;
        flex-shrink: 0;
    }
    .fid-tier-switch {
        position: relative;
        width: 38px;
        height: 21px;
        display: inline-block;
    }
    .fid-tier-switch input {
        opacity: 0;
        width: 0;
        height: 0;
    }
    .fid-tier-slider {
        position: absolute;
        inset: 0;
        background: #94a3b8;
        border-radius: 999px;
        transition: background 0.2s ease;
    }
    .fid-tier-slider::before {
        content: "";
        position: absolute;
        width: 15px;
        height: 15px;
        left: 3px;
        top: 3px;
        background: #ffffff;
        border-radius: 50%;
        transition: transform 0.2s ease;
    }
    .fid-tier-switch input:checked + .fid-tier-slider {
        background: #10b981;
    }
    .fid-tier-switch input:checked + .fid-tier-slider::before {
        transform: translateX(17px);
    }
    .fid-tier-status-lbl {
        font-size: 0.72rem;
        font-weight: 800;
        min-width: 44px;
        text-transform: uppercase;
    }
    .fid-tier-icon-chip {
        width: 32px;
        height: 32px;
        border-radius: 9px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 0.92rem;
        flex-shrink: 0;
    }
    .fid-tier-inp,
    .fid-tier-sel {
        padding: 7px 10px;
        border-radius: 8px;
        border: 1px solid #cbd5e1;
        background: #ffffff;
        color: #0f172a;
        font-size: 0.82rem;
        font-weight: 600;
        box-sizing: border-box;
    }
    html.dark-theme .fid-tier-inp,
    html.dark-theme .fid-tier-sel {
        background: #091122 !important;
        border-color: #26395b !important;
        color: #f1f5f9 !important;
    }
    html.dark-theme .fid-tier-inp:focus,
    html.dark-theme .fid-tier-sel:focus {
        border-color: #14b8a6 !important;
        outline: none;
    }
    .fid-tier-grid-fields {
        display: grid;
        grid-template-columns: 145px 105px 1fr;
        gap: 8px;
        align-items: end;
    }
    @media (max-width: 720px) {
        .fid-tier-grid-fields {
            grid-template-columns: 1fr 1fr;
        }
        .fid-tier-grid-fields > div:last-child {
            grid-column: 1 / -1;
        }
    }
    .fid-tier-field-lbl {
        display: block;
        font-size: 0.7rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.3px;
        color: #64748b;
        margin-bottom: 3px;
    }
    html.dark-theme .fid-tier-field-lbl {
        color: #94a3b8 !important;
    }
    .fid-tier-faixa-hint {
        font-size: 0.72rem;
        font-weight: 700;
        color: #0d9488;
        margin-left: auto;
        white-space: nowrap;
    }
    html.dark-theme .fid-tier-faixa-hint {
        color: #2dd4bf !important;
    }
    .fid-tiers-footer-bar {
        margin-top: 16px;
        padding-top: 14px;
        border-top: 1px solid #e2e8f0;
        display: flex;
        flex-direction: column;
        gap: 10px;
    }
    html.dark-theme .fid-tiers-footer-bar {
        border-top-color: #22324f;
    }
</style>

<?php include 'includes/_sidebar.php'; ?>

<div class="main-area">
    <div class="content-wrapper">
        <?php include 'includes/_header.php'; ?>

        <main class="main-content">

            <!-- CABEÇALHO DO CRM -->
            <div class="page-header" style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 15px;">
                <div>
                    <h1 class="main-title"><i class="fas fa-award" style="color: #f1c40f;"></i> Programa de Fidelização & Ofertas</h1>
                    <p style="color: #777;">Configure o motor de fidelidade, cartões virtuais com QR Code e promoções com limitador de tempo.</p>
                </div>
                <div style="display: flex; gap: 10px;">
                    <a href="cartao_cliente.php?loja_id=<?php echo $id_loja; ?>" target="_blank" class="btn" style="background: #34495e; color: white; display: inline-flex; align-items: center; gap: 8px; border-radius: 8px; padding: 10px 18px; text-decoration: none; font-weight: 600;">
                        <i class="fas fa-mobile-alt"></i> Ver Cartão como Cliente
                    </a>
                    <button class="btn btn-primary" id="btn-abrir-nova-promo" style="display: inline-flex; align-items: center; gap: 8px; border-radius: 8px; padding: 10px 18px;">
                        <i class="fas fa-plus-circle"></i> Criar Nova Promoção
                    </button>
                </div>
            </div>

            <!-- TABS DE NAVEGAÇÃO INTERNA DO CRM -->
            <div class="fid-top-nav">
                <a href="crm_vendas.php" class="fid-tab-btn">
                    <i class="fas fa-calculator"></i> CRM Reposição Nutricional
                </a>
                <a href="relatorio_crm.php" class="fid-tab-btn">
                    <i class="fas fa-address-card"></i> Relatório CRM por Cliente
                </a>
                <button class="fid-tab-btn active" data-tab="tab-cartao">
                    <i class="fas fa-layer-group"></i> 1. Hub de Regras & Cartões (Modular)
                </button>
                <button class="fid-tab-btn" data-tab="tab-promos">
                    <i class="fas fa-tags"></i> 2. Promoções Relâmpago (<?php echo count($promocoes); ?>)
                </button>
                <button class="fid-tab-btn" data-tab="tab-catalogo">
                    <i class="fas fa-gift"></i> 3. Catálogo & Tiers
                </button>
                <button class="fid-tab-btn" data-tab="tab-auditoria">
                    <i class="fas fa-chart-line"></i> 4. Auditoria & Balcão
                </button>
            </div>

            <!-- ════════════════════════════════════════════════════════════ -->
            <!-- ════════════════════════════════════════════════════════════ -->
            <!-- TAB 1: HUB DE REGRAS MODULARES & CARTÕES FIDELIDADE -->
            <!-- ════════════════════════════════════════════════════════════ -->
            <div class="tab-content-panel active" id="tab-cartao">
                
                <!-- TOP BAR DO HUB MODULAR -->
                <div class="widget-card fid-hub-card" style="margin-bottom: 22px; background: #ffffff; border-radius: 16px; border: 1px solid #e2e8f0; padding: 22px;">
                    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 15px; margin-bottom: 18px;">
                        <div>
                            <h2 style="font-size: 1.25rem; color: #0f172a; margin-bottom: 4px; display: flex; align-items: center; gap: 8px;">
                                <i class="fas fa-layer-group" style="color: #0d9488;"></i> Hub de Regras Modulares de Fidelidade & Descontos
                            </h2>
                            <p style="color: #64748b; font-size: 0.88rem; margin: 0;">
                                Crie múltiplos cartões e regras simultâneas: selos, cashback, pontos ou descontos por produto/serviço.
                            </p>
                        </div>
                        <div style="display: flex; gap: 10px; flex-wrap: wrap;">
                            <button type="button" class="btn btn-primary" id="btn-nova-regra-hub" style="display: inline-flex; align-items: center; gap: 8px; border-radius: 10px; padding: 12px 20px; font-weight: 700; background: #0d9488; border-color: #0d9488;">
                                <i class="fas fa-plus-circle"></i> Criar Nova Regra / Cartão
                            </button>
                        </div>
                    </div>

                    <!-- PRESETS RÁPIDOS EM 1 CLIQUE -->
                    <div class="fid-presets-box" style="background: #f8fafc; border-radius: 12px; padding: 14px 16px; border: 1px dashed #cbd5e1;">
                        <strong style="font-size: 0.8rem; color: #475569; text-transform: uppercase; letter-spacing: 0.5px; display: block; margin-bottom: 10px;">
                            <i class="fas fa-magic" style="color: #f59e0b;"></i> Modelos Prontos (Clique para criar ou pré-configurar):
                        </strong>
                        <div style="display: flex; gap: 10px; flex-wrap: wrap;" id="presets-hub-bar">
                            <button type="button" class="btn-preset-regra" data-preset="selos_classico" style="background: #ffffff; border: 1px solid #cbd5e1; border-radius: 8px; padding: 8px 14px; font-size: 0.82rem; font-weight: 600; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; color: #1e293b;">
                                <i class="fas fa-paw" style="color: #0d9488;"></i> Cartão 10 Selos (15% OFF)
                            </button>
                            <button type="button" class="btn-preset-regra" data-preset="clube_banho" style="background: #ffffff; border: 1px solid #cbd5e1; border-radius: 8px; padding: 8px 14px; font-size: 0.82rem; font-weight: 600; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; color: #1e293b;">
                                <i class="fas fa-bath" style="color: #3b82f6;"></i> Clube do Banho (Compre 5 Ganhe 1)
                            </button>
                            <button type="button" class="btn-preset-regra" data-preset="terca_dobro" style="background: #ffffff; border: 1px solid #cbd5e1; border-radius: 8px; padding: 8px 14px; font-size: 0.82rem; font-weight: 600; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; color: #1e293b;">
                                <i class="fas fa-calendar-day" style="color: #f59e0b;"></i> Terça Turbo (2x Selos)
                            </button>
                            <button type="button" class="btn-preset-regra" data-preset="cashback_5" style="background: #ffffff; border: 1px solid #cbd5e1; border-radius: 8px; padding: 8px 14px; font-size: 0.82rem; font-weight: 600; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; color: #1e293b;">
                                <i class="fas fa-coins" style="color: #10b981;"></i> Cashback VIP 5%
                            </button>
                            <button type="button" class="btn-preset-regra" data-preset="aniversario" style="background: #ffffff; border: 1px solid #cbd5e1; border-radius: 8px; padding: 8px 14px; font-size: 0.82rem; font-weight: 600; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; color: #1e293b;">
                                <i class="fas fa-birthday-cake" style="color: #ec4899;"></i> Mês Aniversariante (20% OFF)
                            </button>
                        </div>
                    </div>
                </div>

                <!-- GRADE DINÂMICA DE REGRAS CADASTRADAS -->
                <div id="grid-regras-hub" style="display: grid; grid-template-columns: repeat(auto-fill, minmax(340px, 1fr)); gap: 22px; margin-bottom: 30px;">
                    <div style="grid-column: 1 / -1; text-align: center; padding: 40px; color: #64748b;">
                        <i class="fas fa-spinner fa-spin" style="font-size: 2rem;"></i> Carregando regras de fidelidade...
                    </div>
                </div>

                <!-- SEÇÃO COLAPSÁVEL: CONFIGURAÇÕES GLOBAIS LEGADAS & ESTILO PADRÃO -->
                <details class="fid-config-details" style="background: #ffffff; border-radius: 14px; border: 1px solid #e2e8f0; padding: 18px; margin-top: 20px;">
                    <summary style="font-weight: 700; color: #334155; cursor: pointer; display: flex; align-items: center; gap: 8px;">
                        <i class="fas fa-sliders-h" style="color: #64748b;"></i> Configurações Globais & Parâmetros Base do Cartão
                    </summary>
                    <div class="fid-config-inner" style="margin-top: 18px; border-top: 1px solid #f1f5f9; padding-top: 18px;">
                        <form id="form-fidelidade-config" enctype="multipart/form-data">
                            <input type="hidden" name="acao" value="salvar_config">
                            <input type="hidden" name="instituicao_id" value="<?php echo $id_loja; ?>">

                            <div class="form-group-row" style="display: grid; grid-template-columns: 1fr 1fr; gap: 15px; margin-bottom: 15px;">
                                <div class="form-group">
                                    <label style="font-weight: 600;">Meta Padrão de Compras (Selos Base)</label>
                                    <input type="number" name="compras_para_recompensa" id="input-meta-selos" value="<?php echo htmlspecialchars($cfg['compras_para_recompensa']); ?>" min="2" max="30" class="form-control" style="width: 100%; padding: 10px; border: 1px solid #cbd5e1; border-radius: 8px;">
                                </div>
                                <div class="form-group">
                                    <label style="font-weight: 600;">Desconto Padrão Desbloqueado (%)</label>
                                    <input type="number" step="0.5" name="recompensa_valor" id="input-desc-valor" value="<?php echo htmlspecialchars($cfg['recompensa_valor']); ?>" class="form-control" style="width: 100%; padding: 10px; border: 1px solid #cbd5e1; border-radius: 8px;">
                                </div>
                            </div>

                            <div class="form-group-row" style="display: grid; grid-template-columns: 1fr 1fr; gap: 15px; margin-bottom: 15px;">
                                <div class="form-group">
                                    <label style="font-weight: 600;">Validade dos Selos/Pontos</label>
                                    <select name="validade_meses" class="form-control" style="width: 100%; padding: 10px; border: 1px solid #cbd5e1; border-radius: 8px;">
                                        <option value="3" <?php echo ($cfg['validade_meses'] == 3) ? 'selected' : ''; ?>>3 Meses</option>
                                        <option value="6" <?php echo ($cfg['validade_meses'] == 6) ? 'selected' : ''; ?>>6 Meses (Padrão)</option>
                                        <option value="12" <?php echo ($cfg['validade_meses'] == 12) ? 'selected' : ''; ?>>12 Meses (1 Ano)</option>
                                        <option value="0" <?php echo ($cfg['validade_meses'] == 0) ? 'selected' : ''; ?>>Nunca Expiram</option>
                                    </select>
                                </div>
                                <div class="form-group">
                                    <label style="font-weight: 600;">Teto Máximo de Desconto (R$)</label>
                                    <input type="number" step="1" name="limite_desconto_recompensa" value="<?php echo htmlspecialchars($cfg['limite_desconto_recompensa']); ?>" class="form-control" style="width: 100%; padding: 10px; border: 1px solid #cbd5e1; border-radius: 8px;">
                                </div>
                            </div>

                            <div class="form-group-row" style="display: grid; grid-template-columns: 1fr 1fr; gap: 15px; margin-bottom: 15px;">
                                <div class="form-group">
                                    <label style="font-weight: 600;">Imagem de Fundo do Cartão Base (VIP)</label>
                                    <input type="file" name="imagem_fundo" accept="image/jpeg,image/png,image/webp,image/gif" class="form-control" style="width: 100%; padding: 8px; border: 1px solid #cbd5e1; border-radius: 8px;">
                                    <?php if (!empty($cfg['imagem_fundo'])): ?>
                                        <label style="display: inline-flex; align-items: center; gap: 6px; margin-top: 6px; font-size: 0.78rem; color: #dc2626; cursor: pointer;">
                                            <input type="checkbox" name="remover_imagem_fundo" value="1">
                                            Remover imagem atual (<code><?php echo htmlspecialchars(basename($cfg['imagem_fundo'])); ?></code>)
                                        </label>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <div style="display: flex; justify-content: flex-end; margin-top: 15px;">
                                <button type="submit" class="btn btn-primary" id="btn-salvar-config" style="padding: 10px 20px; font-weight: 700; border-radius: 8px;">
                                    <i class="fas fa-save"></i> Salvar Parâmetros Base
                                </button>
                            </div>
                        </form>
                    </div>
                </details>

            </div>

            <!-- ════════════════════════════════════════════════════════════ -->
<!-- TAB 2: PROMOÇÕES COM TEMPORIZADOR, FOTO E DESCONTO -->
            <!-- ════════════════════════════════════════════════════════════ -->
            <div class="tab-content-panel" id="tab-promos">
                
                <div class="widget-card" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 15px; margin-bottom: 20px;">
                    <div>
                        <h3 style="margin-bottom: 4px; color: #1e293b;">
                            <i class="fas fa-stopwatch" style="color: #e11d48;"></i> Promoções Relâmpago com Temporizador
                        </h3>
                        <p style="color: #64748b; font-size: 0.9rem;">
                            Cadastre campanhas com contagem regressiva em tempo real, foto do produto e desconto percentual.
                        </p>
                    </div>
                    <button class="btn btn-primary" id="btn-criar-promo-tab" style="display: inline-flex; align-items: center; gap: 8px;">
                        <i class="fas fa-plus"></i> Nova Promoção
                    </button>
                </div>

                <!-- GRID DE CARDS DAS PROMOÇÕES -->
                <div class="promos-grid" id="promos-container">
                    <?php if (count($promocoes) > 0): ?>
                        <?php foreach ($promocoes as $pr): 
                            $agora = time();
                            $fimTs = strtotime($pr['data_fim']);
                            $expirada = ($fimTs < $agora);
                        ?>
                            <div class="promo-card" data-fim="<?php echo date('c', $fimTs); ?>">
                                <div class="promo-banner">
                                    <?php if (!empty($pr['imagem_url'])): ?>
                                        <img src="<?php echo htmlspecialchars($pr['imagem_url']); ?>" alt="Foto Promoção">
                                    <?php else: ?>
                                        <div class="promo-banner-placeholder"><i class="fas fa-paw"></i></div>
                                    <?php endif; ?>
                                    
                                    <div class="promo-badge-off">-<?php echo (int)$pr['desconto_percentual']; ?>% OFF</div>
                                    
                                    <?php if ($expirada): ?>
                                        <div class="promo-status-badge expired"><i class="fas fa-clock"></i> Expirada</div>
                                    <?php else: ?>
                                        <div class="promo-status-badge active"><i class="fas fa-bolt"></i> Ativa</div>
                                    <?php endif; ?>
                                </div>

                                <!-- STRIP COM CONTADOR REGRESSIVO EM TEMPO REAL -->
                                <div class="promo-countdown-strip">
                                    <span><i class="fas fa-hourglass-start"></i> Tempo Restante:</span>
                                    <strong class="countdown-timer" data-timestamp="<?php echo $fimTs; ?>">Calculando...</strong>
                                </div>

                                <div class="promo-body">
                                    <h4 class="promo-title"><?php echo htmlspecialchars($pr['titulo']); ?></h4>
                                    <?php if (!empty($pr['nome_produto'])): ?>
                                        <div class="promo-prod-tag" style="font-size: 0.8rem; color: #2563eb; font-weight: 600; margin-bottom: 6px;">
                                            <i class="fas fa-box"></i> <?php echo htmlspecialchars($pr['nome_produto']); ?>
                                        </div>
                                    <?php endif; ?>
                                    <p class="promo-desc"><?php echo htmlspecialchars($pr['descricao'] ?: 'Sem descrição detalhada.'); ?></p>

                                    <div class="promo-price-row">
                                        <?php if ($pr['preco_promocional'] > 0): ?>
                                            <span class="promo-old-price">De R$ <?php echo number_format($pr['preco_original'], 2, ',', '.'); ?></span>
                                            <span class="promo-new-price">Por R$ <?php echo number_format($pr['preco_promocional'], 2, ',', '.'); ?></span>
                                        <?php else: ?>
                                            <span class="promo-new-price"><?php echo (int)$pr['desconto_percentual']; ?>% de Desconto</span>
                                        <?php endif; ?>
                                    </div>

                                    <?php
                                        $polP = $pr['politica_reentrada'] ?? 'ilimitada';
                                        $polLabelMap = [
                                            'ilimitada' => '♾️ Recompra livre',
                                            'unica_vez' => '1️⃣ Única vez/cliente',
                                            'uma_por_dia' => '📅 Máx 1x ao dia',
                                            'cooldown_dias' => '⏳ Carência ' . (int)($pr['cooldown_dias'] ?? 0) . 'd',
                                        ];
                                        $polTxt = $polLabelMap[$polP] ?? $polP;
                                    ?>
                                    <div style="display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 10px; font-size: 0.74rem;">
                                        <span class="fid-regra-badge-neutral" style="background: #f1f5f9; color: #334155; padding: 3px 8px; border-radius: 12px; font-weight: 600;">
                                            <?php echo htmlspecialchars($polTxt); ?>
                                        </span>
                                        <?php if (!empty($pr['limite_usos_cliente'])): ?>
                                            <span class="fid-regra-badge-ciclo" style="background: #eff6ff; color: #1d4ed8; padding: 3px 8px; border-radius: 12px; font-weight: 600;">
                                                Máx <?php echo (int)$pr['limite_usos_cliente']; ?>x/cli
                                            </span>
                                        <?php endif; ?>
                                        <span class="fid-regra-badge-pol" style="background: #ecfdf5; color: #047857; padding: 3px 8px; border-radius: 12px; font-weight: 600;">
                                            <?php echo (int)($pr['total_usos_reais'] ?? $pr['usos_globais_atuais'] ?? 0); ?><?php echo !empty($pr['limite_usos_global']) ? '/' . (int)$pr['limite_usos_global'] : ''; ?> uso(s)
                                        </span>
                                        <?php if (!isset($pr['aplicar_automatico_pdv']) || (int)$pr['aplicar_automatico_pdv'] === 1): ?>
                                            <span class="fid-badge-trava-pts" style="background: #fef3c7; color: #92400e; padding: 3px 8px; border-radius: 12px; font-weight: 600;">
                                                ⚡ Auto no PDV
                                            </span>
                                        <?php endif; ?>
                                        <?php
                                            $prTiers = crmNormalizarTiersPermitidos($pr['tiers_permitidos'] ?? null);
                                            $prPtsMin = max(0, (int)($pr['pontos_minimos'] ?? 0));
                                        ?>
                                        <?php if (!empty($prTiers)): ?>
                                            <span class="fid-badge-trava-tier" style="background: #f3e8ff; color: #6b21a8; border: 1px solid #d8b4fe; padding: 3px 8px; border-radius: 12px; font-weight: 700;">
                                                <i class="fas fa-crown"></i> Só <?php echo htmlspecialchars(implode(', ', $prTiers)); ?>
                                            </span>
                                        <?php endif; ?>
                                        <?php if ($prPtsMin > 0): ?>
                                            <span class="fid-badge-trava-pts" style="background: #fef9c3; color: #854d0e; border: 1px solid #fde047; padding: 3px 8px; border-radius: 12px; font-weight: 700;">
                                                <i class="fas fa-star"></i> Mín. <?php echo number_format($prPtsMin, 0, ',', '.'); ?> pts
                                            </span>
                                        <?php endif; ?>
                                    </div>

                                    <div class="promo-actions">
                                        <?php 
                                            // Link WhatsApp para compartilhar
                                            $msgPromo = "🔥 *OFERTA RELÂMPAGO DO PET SHOP!* 🔥\n\n*{$pr['titulo']}*\n" . ($pr['preco_promocional'] > 0 ? "De ~R$ " . number_format($pr['preco_original'], 2, ',', '.') . "~ por apenas *R$ " . number_format($pr['preco_promocional'], 2, ',', '.') . "* (" . (int)$pr['desconto_percentual'] . "% OFF)!\n\n" : "") . "⏰ Promoção por tempo limitado até " . date('d/m/Y H:i', $fimTs) . ".\n\nGaranta a sua antes que acabe!";
                                            $linkZapPromo = "https://api.whatsapp.com/send?text=" . urlencode($msgPromo);
                                        ?>
                                        <button type="button" class="btn btn-sm btn-edit-promo" data-promo='<?php echo htmlspecialchars(json_encode($pr), ENT_QUOTES, 'UTF-8'); ?>' style="background: #f1f5f9; color: #334155; border: 1px solid #cbd5e1; padding: 8px 10px; border-radius: 6px; cursor: pointer; font-weight: 600; font-size: 0.82rem;">
                                            <i class="fas fa-edit"></i>
                                        </button>
                                        <a href="<?php echo $linkZapPromo; ?>" target="_blank" class="btn" style="flex: 1.2; text-align: center; background: #25D366; color: white; padding: 8px; border-radius: 6px; font-size: 0.82rem; font-weight: 600; text-decoration: none;">
                                            <i class="fab fa-whatsapp"></i> Divulgar WhatsApp
                                        </a>
                                        <button class="btn btn-sm btn-delete-promo" data-id="<?php echo $pr['id']; ?>" style="background: #fee2e2; color: #dc2626; border: 1px solid #fecaca; padding: 8px 12px; border-radius: 6px; cursor: pointer;">
                                            <i class="fas fa-trash-alt"></i>
                                        </button>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="fid-empty-box" style="grid-column: 1 / -1; text-align: center; padding: 60px 20px; background: white; border-radius: 16px; border: 2px dashed #cbd5e1;">
                            <i class="fas fa-bullhorn" style="font-size: 3.5rem; color: #cbd5e1; margin-bottom: 15px;"></i>
                            <h3 style="color: #475569; margin-bottom: 8px;">Nenhuma promoção cadastrada ainda</h3>
                            <p style="color: #94a3b8; max-width: 480px; margin: 0 auto 20px;">
                                Crie sua primeira oferta relâmpago com foto de produto, porcentagem de desconto e contador de tempo para atrair clientes.
                            </p>
                            <button class="btn btn-primary" onclick="abrirModalPromo()">
                                <i class="fas fa-plus"></i> Criar Primeira Promoção
                            </button>
                        </div>
                    <?php endif; ?>
                </div>

            </div>

            <!-- ════════════════════════════════════════════════════════════ -->
            <!-- TAB 3: CATÁLOGO DE RESGATE & GAMIFICAÇÃO (TIERS) -->
            <!-- ════════════════════════════════════════════════════════════ -->
            <div class="tab-content-panel" id="tab-catalogo">
                <div class="fid-grid-2col">
                    
                    <!-- 2. CATÁLOGO DE RESGATE (O QUE O CLIENTE GANHA) -->
                    <div class="widget-card">
                        <div class="form-section-title">
                            <i class="fas fa-gift" style="color: #e67e22;"></i> 2. Catálogo de Resgate (O que o cliente ganha)
                        </div>
                        <p style="color: #64748b; font-size: 0.9rem; margin-bottom: 20px;">
                            Configure os prêmios que os pontos ou selos virtuais desbloqueiam no caixa.
                        </p>

                        <div class="fid-cat-box" style="background: #f8fafc; border-radius: 12px; padding: 18px; border: 1px solid #e2e8f0; margin-bottom: 18px;">
                            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px;">
                                <strong style="font-size: 0.95rem; color: #1e293b;">
                                    <i class="fas fa-ticket-alt" style="color: #1abc9c;"></i> Desconto no Ciclo (Padrão)
                                </strong>
                                <span class="badge" style="background: #dcfce7; color: #15803d; font-weight: 700; padding: 4px 10px; border-radius: 20px;">Ativo</span>
                            </div>
                            <div style="font-size: 0.88rem; color: #475569;">
                                Ao completar <strong><?php echo $cfg['compras_para_recompensa']; ?> compras/selos</strong>, o cliente desbloqueia <strong><?php echo $cfg['recompensa_valor']; ?>% de desconto</strong> com limite máximo de <strong>R$ <?php echo number_format($cfg['limite_desconto_recompensa'], 2, ',', '.'); ?></strong>.
                            </div>
                        </div>

                        <div class="fid-cat-box" style="background: #f8fafc; border-radius: 12px; padding: 18px; border: 1px solid #e2e8f0; margin-bottom: 18px;">
                            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px;">
                                <strong style="font-size: 0.95rem; color: #1e293b;">
                                    <i class="fas fa-coins" style="color: #f1c40f;"></i> Cashback na Carteira Virtual
                                </strong>
                                <span class="badge" style="background: #fef3c7; color: #b45309; font-weight: 700; padding: 4px 10px; border-radius: 20px;">5% Ativo</span>
                            </div>
                            <div style="font-size: 0.88rem; color: #475569;">
                                5% de cada compra fica acumulado como crédito para o cliente abater no próximo banho, consulta ou ração.
                            </div>
                        </div>

                        <!-- PRODUTOS / SERVIÇOS DO ESTOQUE COMO PRÊMIO -->
                        <h4 style="font-size: 0.95rem; margin-top: 25px; margin-bottom: 10px; color: #334155;">
                            <i class="fas fa-boxes" style="color: #3b82f6;"></i> Itens do Estoque Resgatáveis com Pontos
                        </h4>
                        <table class="data-table" style="width: 100%; border-collapse: collapse; font-size: 0.88rem;">
                            <thead>
                                <tr style="border-bottom: 2px solid #e2e8f0; text-align: left;">
                                    <th style="padding: 8px;">Item / Serviço</th>
                                    <th style="padding: 8px;">Pontos p/ Trocar</th>
                                    <th style="padding: 8px;">Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr style="border-bottom: 1px solid #f1f5f9;">
                                    <td style="padding: 10px;"><strong>Banho Higiênico Completo</strong></td>
                                    <td style="padding: 10px;"><span class="fid-cat-pts" style="background: #fef08a; padding: 3px 8px; border-radius: 12px; font-weight: bold; color: #854d0e;">150 pts</span></td>
                                    <td style="padding: 10px; color: #22c55e; font-weight: 600;">Disponível</td>
                                </tr>
                                <tr style="border-bottom: 1px solid #f1f5f9;">
                                    <td style="padding: 10px;"><strong>Petisco Sachê Premium</strong></td>
                                    <td style="padding: 10px;"><span class="fid-cat-pts" style="background: #fef08a; padding: 3px 8px; border-radius: 12px; font-weight: bold; color: #854d0e;">40 pts</span></td>
                                    <td style="padding: 10px; color: #22c55e; font-weight: 600;">Disponível</td>
                                </tr>
                                <tr>
                                    <td style="padding: 10px;"><strong>Hidratação de Pelagem</strong></td>
                                    <td style="padding: 10px;"><span class="fid-cat-pts" style="background: #fef08a; padding: 3px 8px; border-radius: 12px; font-weight: bold; color: #854d0e;">90 pts</span></td>
                                    <td style="padding: 10px; color: #22c55e; font-weight: 600;">Disponível</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <!-- 3. GAMIFICAÇÃO & TIERS (10+ NÍVEIS PERSONALIZÁVEIS POR PONTOS) -->
                    <div class="widget-card">
                        <div class="form-section-title" style="justify-content: space-between; flex-wrap: wrap;">
                            <span><i class="fas fa-trophy" style="color: #f1c40f;"></i> 3. Gamificação por Níveis (Tiers)</span>
                            <span id="tiers-ativos-contador" class="fid-tiers-counter-pill">
                                <i class="fas fa-check-circle"></i> <?php echo count($tiers); ?> de <?php echo count($tiersTodos); ?> níveis ativos
                            </span>
                        </div>
                        <p style="color: #64748b; font-size: 0.87rem; margin-bottom: 14px;">
                            Escolha entre os <strong>10 níveis progressivos</strong> (ou crie níveis extras), defina a <strong>pontuação mínima (pts)</strong> de cada faixa, o multiplicador e ative apenas os níveis que deseja usar na sua loja.
                        </p>

                        <!-- BARRA DE AÇÕES RÁPIDAS DOS TIERS -->
                        <div class="fid-tiers-toolbar">
                            <div style="display: flex; gap: 7px; flex-wrap: wrap;">
                                <button type="button" class="btn btn-sm btn-preset-regra" onclick="adicionarNovoTierEditor()" style="background: #ffffff; border: 1px solid #cbd5e1; border-radius: 8px; padding: 6px 11px; font-size: 0.78rem; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 5px; color: #0f172a;">
                                    <i class="fas fa-plus-circle" style="color: #10b981;"></i> Novo Nível
                                </button>
                                <button type="button" class="btn btn-sm btn-preset-regra" onclick="ativarTodosTiersEditor(true)" style="background: #ffffff; border: 1px solid #cbd5e1; border-radius: 8px; padding: 6px 11px; font-size: 0.78rem; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 5px; color: #0f172a;">
                                    <i class="fas fa-toggle-on" style="color: #38bdf8;"></i> Ativar Todos
                                </button>
                                <button type="button" class="btn btn-sm btn-preset-regra" onclick="restaurarTiersPadraoEditor()" style="background: #ffffff; border: 1px solid #cbd5e1; border-radius: 8px; padding: 6px 11px; font-size: 0.78rem; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 5px; color: #0f172a;">
                                    <i class="fas fa-undo" style="color: #f59e0b;"></i> Restaurar 10 Padrões
                                </button>
                            </div>
                        </div>

                        <!-- ESCADA AO VIVO DOS NÍVEIS ATIVOS -->
                        <div id="tiers-escada-preview" class="fid-tiers-preview-strip"></div>

                        <!-- LISTA EDITÁVEL DE TIERS -->
                        <div id="lista-tiers-editor" class="fid-tiers-list"></div>

                        <!-- RODAPÉ DE SALVAMENTO & RECÁLCULO -->
                        <div class="fid-tiers-footer-bar">
                            <label style="display: flex; align-items: center; gap: 8px; font-size: 0.8rem; font-weight: 600; cursor: pointer;">
                                <input type="checkbox" id="chk-recalcular-tiers-clientes" checked style="accent-color: #10b981; width: 16px; height: 16px;">
                                Recalcular automaticamente o nível (tier) de todos os clientes da unidade conforme a pontuação atual ao salvar
                            </label>

                            <div id="tiers-save-feedback" style="display: none; padding: 10px 12px; border-radius: 10px; font-size: 0.82rem; font-weight: 700;"></div>

                            <div style="display: flex; justify-content: flex-end; gap: 10px;">
                                <button type="button" id="btn-salvar-tiers" onclick="salvarTiersConfig()" class="btn btn-primary" style="background: #0d9488; border-color: #0d9488; padding: 10px 20px; border-radius: 10px; font-weight: 800; display: inline-flex; align-items: center; gap: 8px; cursor: pointer;">
                                    <i class="fas fa-save"></i> Salvar Níveis (Tiers)
                                </button>
                            </div>
                        </div>
                    </div>

                </div>
            </div>

            <!-- ════════════════════════════════════════════════════════════ -->
            <!-- TAB 4: AUDITORIA, KPIS & OPERAÇÃO DE BALCÃO -->
            <!-- ════════════════════════════════════════════════════════════ -->
            <div class="tab-content-panel" id="tab-auditoria">
                
                <!-- KPIS PRINCIPAIS -->
                <div class="kpi-widgets" style="margin-bottom: 25px;">
                    <div class="widget-card kpi-card">
                        <div class="card-icon blue"><i class="fas fa-users"></i></div>
                        <div class="card-content">
                            <span class="card-value"><?php echo $total_clientes_fidelizados; ?></span>
                            <span class="card-label">Clientes Fidelizados</span>
                        </div>
                    </div>

                    <div class="widget-card kpi-card">
                        <div class="card-icon green"><i class="fas fa-stamp"></i></div>
                        <div class="card-content">
                            <span class="card-value"><?php echo $total_selos_circulando; ?></span>
                            <span class="card-label">Selos Ativos em Circulação</span>
                        </div>
                    </div>

                    <div class="widget-card kpi-card">
                        <div class="card-icon purple"><i class="fas fa-award"></i></div>
                        <div class="card-content">
                            <span class="card-value"><?php echo $total_ciclos_resgatados; ?></span>
                            <span class="card-label">Ciclos Completos (10 Compras)</span>
                        </div>
                    </div>

                    <div class="widget-card kpi-card">
                        <div class="card-icon" style="background:#fee2e2; color:#ef4444;"><i class="fas fa-hand-holding-usd"></i></div>
                        <div class="card-content">
                            <span class="card-value">R$ <?php echo number_format($total_descontos_mes, 2, ',', '.'); ?></span>
                            <span class="card-label">Descontos Cedidos este Mês</span>
                        </div>
                    </div>
                </div>

                <div class="fid-grid-2col">
                    
                    <!-- TERMINAL RÁPIDO DE BALCÃO (ATENDENTE / CAIXA) -->
                    <div class="balcao-terminal">
                        <h3 style="font-size: 1.15rem; margin-bottom: 8px; display: flex; align-items: center; gap: 8px;">
                            <i class="fas fa-cash-register" style="color: #1abc9c;"></i> Terminal Rápido de Balcão
                        </h3>
                        <p style="font-size: 0.85rem; color: #94a3b8; margin-bottom: 18px;">
                            Localize o cliente para adicionar o selo da compra ou resgatar o desconto de 10 compras.
                        </p>

                        <div class="form-group" style="margin-bottom: 15px;">
                            <label style="font-size: 0.85rem; color: #cbd5e1;">Buscar Cliente (Nome, CPF ou Telefone via Select2):</label>
                            <select id="balcao-busca" data-no-auto-select2="1" style="width: 100%;"></select>
                        </div>

                        <!-- PAINEL DO CLIENTE SELECIONADO -->
                        <div id="balcao-cliente-card" style="display: none; background: #0f172a; border-radius: 12px; padding: 16px; border: 1px solid #334155; margin-bottom: 15px;">
                            <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 10px; gap: 8px;">
                                <div>
                                    <strong id="balcao-cli-nome" style="font-size: 1.05rem; color: #f8fafc; display: block;">Nome do Cliente</strong>
                                    <small id="balcao-cli-cpf" style="color: #94a3b8;">CPF: 000.000.000-00</small>
                                </div>
                                <div style="display:flex;align-items:center;gap:6px;">
                                    <a id="balcao-btn-relatorio" href="relatorio_crm.php" class="btn btn-sm" style="background:#0284c7;color:#fff;border:none;border-radius:10px;padding:4px 9px;font-size:0.74rem;font-weight:600;text-decoration:none;display:inline-flex;align-items:center;gap:4px;" title="Abrir Relatório CRM 360°">
                                        <i class="fas fa-chart-pie"></i> Histórico
                                    </a>
                                    <span id="balcao-cli-tier" style="background: #f1c40f; color: #000; font-weight: 700; font-size: 0.75rem; padding: 3px 8px; border-radius: 12px;">Bronze</span>
                                </div>
                            </div>

                            <div style="background: #1e293b; padding: 12px; border-radius: 8px; margin-bottom: 12px; display: flex; justify-content: space-between; align-items: center;">
                                <span>Selos Base:</span>
                                <strong style="font-size: 1.2rem; color: #2ecc71;">
                                    <span id="balcao-cli-selos">0</span> / <?php echo $cfg['compras_para_recompensa']; ?>
                                </strong>
                            </div>
                            <div style="background: #1e293b; padding: 10px 12px; border-radius: 8px; margin-bottom: 14px; display: flex; justify-content: space-between; font-size: 0.82rem; color: #cbd5e1;">
                                <span>⭐ Pontos: <strong id="balcao-cli-pontos" style="color: #fbbf24;">0</strong></span>
                                <span>💰 Cashback: <strong id="balcao-cli-cashback" style="color: #34d399;">R$ 0,00</strong></span>
                            </div>

                            <div class="form-group" style="margin-bottom: 15px;">
                                <label style="font-size: 0.8rem; color: #94a3b8;">Valor da Compra (R$):</label>
                                <input type="number" step="0.01" id="balcao-valor-compra" value="50.00" style="width: 100%; padding: 8px; border-radius: 6px; border: 1px solid #334155; background: #1e293b; color: white;">
                            </div>

                            <div style="display: flex; gap: 10px;">
                                <button type="button" class="btn" id="btn-add-selo" style="flex: 1.2; background: #1abc9c; color: white; padding: 12px; border-radius: 8px; font-weight: 700; border: none; cursor: pointer;">
                                    <i class="fas fa-stamp"></i> Adicionar Selo Base
                                </button>
                                <button type="button" class="btn" id="btn-resgatar-premio" style="flex: 1; background: #e67e22; color: white; padding: 12px; border-radius: 8px; font-weight: 700; border: none; cursor: pointer; display: none;">
                                    <i class="fas fa-gift"></i> Resgatar Base
                                </button>
                            </div>

                            <!-- REGRAS MODULARES & CICLOS DO CLIENTE SELECIONADO -->
                            <div id="balcao-regras-modulares" style="margin-top: 16px; border-top: 1px solid #334155; padding-top: 12px;">
                                <div style="font-size: 0.8rem; color: #94a3b8; margin-bottom: 8px; font-weight: 600;">
                                    <i class="fas fa-layer-group" style="color: #38bdf8;"></i> Cartões Modulares & Política de Reentrada:
                                </div>
                                <div id="balcao-regras-lista" style="display: flex; flex-direction: column; gap: 8px; font-size: 0.82rem;"></div>
                            </div>
                        </div>

                    </div>

                    <!-- LOGS DE AUDITORIA & HISTÓRICO DE TRANSAÇÕES -->
                    <div class="widget-card">
                        <div class="form-section-title">
                            <i class="fas fa-history" style="color: #64748b;"></i> 5. Auditoria & Log de Transações
                        </div>
                        <p style="color: #64748b; font-size: 0.85rem; margin-bottom: 15px;">
                            Rastreabilidade completa de todas as emissões e resgates para segurança do caixa.
                        </p>

                        <div style="overflow-x: auto;">
                            <table class="data-table" style="width: 100%; font-size: 0.83rem;">
                                <thead>
                                    <tr style="border-bottom: 2px solid #e2e8f0; text-align: left;">
                                        <th style="padding: 8px;">Data/Hora</th>
                                        <th style="padding: 8px;">Cliente</th>
                                        <th style="padding: 8px;">Operação</th>
                                        <th style="padding: 8px;">Operador</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (count($transacoes_recentes) > 0): ?>
                                        <?php foreach ($transacoes_recentes as $log): ?>
                                            <tr style="border-bottom: 1px solid #f1f5f9;">
                                                <td style="padding: 8px; color: #64748b; white-space: nowrap;">
                                                    <?php echo date('d/m/Y H:i', strtotime($log['data_transacao'])); ?>
                                                </td>
                                                <td style="padding: 8px;">
                                                    <strong><?php echo htmlspecialchars($log['nome_completo']); ?></strong>
                                                </td>
                                                <td style="padding: 8px;">
                                                    <?php if ($log['tipo'] === 'acumulo_selo'): ?>
                                                        <span style="color: #059669; font-weight: 600;"><i class="fas fa-plus-circle"></i> Selo Acumulado</span>
                                                    <?php elseif ($log['tipo'] === 'resgate_recompensa'): ?>
                                                        <span style="color: #d97706; font-weight: 700;"><i class="fas fa-gift"></i> Resgate Desconto (R$ <?php echo number_format($log['valor_recompensa'], 2, ',', '.'); ?>)</span>
                                                    <?php else: ?>
                                                        <span><?php echo htmlspecialchars($log['tipo']); ?></span>
                                                    <?php endif; ?>
                                                </td>
                                                <td style="padding: 8px; color: #64748b;">
                                                    <?php echo htmlspecialchars($log['usuario_operador'] ?? 'Sistema'); ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <tr>
                                            <td colspan="4" style="text-align: center; padding: 20px; color: #94a3b8;">
                                                Nenhuma transação registrada ainda.
                                            </td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>

                </div>

            </div>

        </main>
    </div>
</div>

<!-- ════════════════════════════════════════════════════════════ -->
<!-- MODAL: CADASTRAR / EDITAR PROMOÇÃO -->
<!-- ════════════════════════════════════════════════════════════ -->
<!-- ════════════════════════════════════════════════════════════ -->
<!-- MODAL: CONSTRUTOR MODULAR DE REGRAS DE FIDELIDADE & DESCONTOS -->
<!-- ════════════════════════════════════════════════════════════ -->
<div class="modal-overlay" id="modal-construtor-regra" style="display: none; align-items: center; justify-content: center; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(15, 23, 42, 0.75); z-index: 9999; backdrop-filter: blur(4px);">
    <div class="modal-content" style="background: #ffffff; border-radius: 20px; width: 100%; max-width: 880px; max-height: 90vh; overflow-y: auto; padding: 28px; box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.35); position: relative;">
        
        <div class="fid-modal-header" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; border-bottom: 1px solid #f1f5f9; padding-bottom: 14px;">
            <div style="display: flex; align-items: center; gap: 12px;">
                <div style="width: 44px; height: 44px; border-radius: 12px; background: #0d9488; color: white; display: flex; align-items: center; justify-content: center; font-size: 1.3rem;">
                    <i class="fas fa-magic"></i>
                </div>
                <div>
                    <h3 style="margin: 0; color: #0f172a; font-size: 1.25rem; font-weight: 800;" id="modal-regra-titulo">Nova Regra de Fidelidade & Desconto</h3>
                    <small style="color: #64748b;">Configure a mecânica, condições, recompensas e visual do cartão.</small>
                </div>
            </div>
            <button type="button" class="close-modal-btn" onclick="fecharModalConstrutor()" style="background: none; border: none; font-size: 1.6rem; cursor: pointer; color: #94a3b8;">&times;</button>
        </div>

        <form id="form-salvar-regra-modular" enctype="multipart/form-data">
            <input type="hidden" name="id" id="regra-id-input" value="0">
            <input type="hidden" name="instituicao_id" value="<?php echo $id_loja; ?>">
            <input type="hidden" name="_form_politica" value="1">

            <div style="display: grid; grid-template-columns: 1.1fr 0.9fr; gap: 24px; align-items: start;">
                
                <!-- COLUNA ESQUERDA: PARÂMETROS DA REGRA -->
                <div>
                    <div style="margin-bottom: 16px;">
                        <label style="font-weight: 700; color: #1e293b; display: block; margin-bottom: 6px; font-size: 0.9rem;">
                            1. Nome da Regra / Campanha *
                        </label>
                        <input type="text" name="nome_regra" id="regra-nome-input" required placeholder="Ex: Clube do Banho VIP, Terça Turbo..." class="form-control" style="width: 100%; padding: 10px 14px; border: 1px solid #cbd5e1; border-radius: 8px; font-weight: 600; font-size: 0.95rem;">
                    </div>

                    <div style="margin-bottom: 16px;">
                        <label style="font-weight: 700; color: #1e293b; display: block; margin-bottom: 6px; font-size: 0.9rem;">
                            2. Mecânica do Programa *
                        </label>
                        <select name="tipo_mecanica" id="regra-mecanica-select" class="form-control" style="width: 100%; padding: 10px; border: 1px solid #cbd5e1; border-radius: 8px; font-weight: 600;">
                            <option value="cartao_selos">🎫 Cartão de Selos (Gamificação por Compras)</option>
                            <option value="pontos">⭐ Pontuação Financeira (R$ 1 gasto = Pontos)</option>
                            <option value="cashback">💰 Cashback (% do valor volta como crédito)</option>
                            <option value="compre_ganhe">🎁 Compre X e Ganhe Y (Ex: 5 banhos ganha 1)</option>
                            <option value="desconto_direto">🏷️ Desconto Direto / Especial</option>
                        </select>
                    </div>

                    <div style="margin-bottom: 16px;">
                        <label style="font-weight: 700; color: #1e293b; display: block; margin-bottom: 6px; font-size: 0.9rem;">
                            3. Onde se Aplica (Itens Elegíveis)
                        </label>
                        <select name="categoria_alvo" id="regra-alvo-select" class="form-control" style="width: 100%; padding: 10px; border: 1px solid #cbd5e1; border-radius: 8px;">
                            <option value="todos">🌐 Todos os Produtos e Serviços da Loja</option>
                            <option value="servicos">✂️ Apenas Serviços (Banho, Tosa, Clínica...)</option>
                            <option value="produtos">📦 Apenas Produtos (Rações, Petiscos, Farmácia...)</option>
                            <option value="item_especifico">🎯 Item Específico do Catálogo</option>
                        </select>
                    </div>

                    <div id="box-item-especifico" style="margin-bottom: 16px; display: none;">
                        <label style="font-weight: 600; color: #475569; display: block; margin-bottom: 5px; font-size: 0.85rem;">Selecione o Item Específico:</label>
                        <select name="item_alvo_id" id="regra-item-alvo-select" class="form-control" style="width: 100%; padding: 10px; border: 1px solid #cbd5e1; border-radius: 8px;">
                            <optgroup label="Serviços">
                                <?php foreach ($servicos_loja as $sv): ?>
                                    <option value="servico:<?php echo $sv['id']; ?>"><?php echo htmlspecialchars($sv['nome_servico']); ?> (R$ <?php echo number_format($sv['preco_padrao'], 2, ',', '.'); ?>)</option>
                                <?php endforeach; ?>
                            </optgroup>
                            <optgroup label="Produtos">
                                <?php foreach ($produtos_loja as $pr): ?>
                                    <option value="produto:<?php echo $pr['id']; ?>"><?php echo htmlspecialchars($pr['nome_produto']); ?> (R$ <?php echo number_format($pr['preco_venda'], 2, ',', '.'); ?>)</option>
                                <?php endforeach; ?>
                            </optgroup>
                        </select>
                    </div>

                    <div style="margin-bottom: 16px;">
                        <label style="font-weight: 700; color: #1e293b; display: block; margin-bottom: 6px; font-size: 0.9rem;">
                            4. Condição / Meta para Desbloquear
                        </label>
                        <div style="display: grid; grid-template-columns: 1.2fr 1fr; gap: 10px;">
                            <select name="condicao_tipo" id="regra-condicao-tipo" class="form-control" style="padding: 10px; border: 1px solid #cbd5e1; border-radius: 8px;">
                                <option value="quantidade_compras">Meta de Compras / Selos</option>
                                <option value="valor_minimo">Valor Mínimo da Compra</option>
                                <option value="dia_semana">Dia Específico da Semana</option>
                                <option value="aniversario">Mês de Aniversário</option>
                                <option value="sem_condicao">Sem Condição Mínima</option>
                            </select>
                            <input type="number" step="0.5" name="condicao_valor" id="regra-condicao-valor" value="10" placeholder="Meta / Valor" class="form-control" style="padding: 10px; border: 1px solid #cbd5e1; border-radius: 8px; font-weight: 700;">
                        </div>
                    </div>

                    <div id="box-dias-semana" style="margin-bottom: 16px; display: none; background: #f8fafc; padding: 12px; border-radius: 10px; border: 1px solid #e2e8f0;">
                        <label style="font-size: 0.8rem; font-weight: 700; color: #475569; display: block; margin-bottom: 6px;">Dias em que a promoção é válida:</label>
                        <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                            <label><input type="checkbox" name="dias[]" value="seg"> Seg</label>
                            <label><input type="checkbox" name="dias[]" value="ter"> Ter</label>
                            <label><input type="checkbox" name="dias[]" value="qua"> Qua</label>
                            <label><input type="checkbox" name="dias[]" value="qui"> Qui</label>
                            <label><input type="checkbox" name="dias[]" value="sex"> Sex</label>
                            <label><input type="checkbox" name="dias[]" value="sab"> Sáb</label>
                            <label><input type="checkbox" name="dias[]" value="dom"> Dom</label>
                        </div>
                    </div>

                    <div style="margin-bottom: 16px;">
                        <label style="font-weight: 700; color: #1e293b; display: block; margin-bottom: 6px; font-size: 0.9rem;">
                            5. Recompensa / Benefício ao Cliente
                        </label>
                        <div style="display: grid; grid-template-columns: 1.2fr 1fr; gap: 10px; margin-bottom: 8px;">
                            <select name="recompensa_tipo" id="regra-recompensa-tipo" class="form-control" style="padding: 10px; border: 1px solid #cbd5e1; border-radius: 8px;">
                                <option value="desconto_percentual">Desconto Percentual (%)</option>
                                <option value="desconto_fixo">Desconto em Reais (R$)</option>
                                <option value="item_gratis">Item / Serviço Grátis</option>
                                <option value="cashback">Cashback (%)</option>
                                <option value="multiplicador_pontos">Multiplicador de Pontos (Nx)</option>
                            </select>
                            <input type="number" step="0.5" name="recompensa_valor" id="regra-recompensa-valor" value="15" placeholder="Valor" class="form-control" style="padding: 10px; border: 1px solid #cbd5e1; border-radius: 8px; font-weight: 700; color: #059669;">
                        </div>
                        <div id="box-recompensa-item" style="display: none; margin-top: 8px;">
                            <select name="recompensa_item_id" id="regra-recompensa-item-select" class="form-control" style="width: 100%; padding: 10px; border: 1px solid #cbd5e1; border-radius: 8px;">
                                <optgroup label="Serviços Gratuitos">
                                    <?php foreach ($servicos_loja as $sv): ?>
                                        <option value="servico:<?php echo $sv['id']; ?>"><?php echo htmlspecialchars($sv['nome_servico']); ?></option>
                                    <?php endforeach; ?>
                                </optgroup>
                                <optgroup label="Produtos / Brindes">
                                    <?php foreach ($produtos_loja as $pr): ?>
                                        <option value="produto:<?php echo $pr['id']; ?>"><?php echo htmlspecialchars($pr['nome_produto']); ?></option>
                                    <?php endforeach; ?>
                                </optgroup>
                            </select>
                        </div>
                    </div>

                    <div style="margin-bottom: 16px;">
                        <label style="font-weight: 600; color: #475569; display: block; margin-bottom: 5px; font-size: 0.85rem;">
                            Trava de Segurança / Teto Máximo de Desconto (R$)
                        </label>
                        <input type="number" step="1" name="limite_desconto_recompensa" id="regra-limite-desconto" value="50" placeholder="Sem teto" class="form-control" style="width: 100%; padding: 10px; border: 1px solid #cbd5e1; border-radius: 8px;">
                    </div>

                    <!-- CONTROLES DE POLÍTICA DE REENTRADA, LIMITES & EMPILHAMENTO -->
                    <div class="fid-modal-box-5b" style="background: #f0fdfa; border: 1px solid #99f6e4; border-radius: 12px; padding: 14px; margin-bottom: 14px;">
                        <label style="font-weight: 700; color: #0f766e; display: block; margin-bottom: 8px; font-size: 0.88rem;">
                            <i class="fas fa-sync-alt"></i> 5B. Controle de Reentrada & Limites do Ciclo
                        </label>

                        <div style="margin-bottom: 10px;">
                            <label style="font-size: 0.78rem; font-weight: 600; color: #334155; display: block; margin-bottom: 4px;">
                                Ao comprar o produto novamente, o cliente inicia outro ciclo?
                            </label>
                            <select name="politica_reentrada" id="regra-politica-reentrada" class="form-control" style="width: 100%; padding: 9px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 0.85rem; font-weight: 600;">
                                <option value="reiniciar_apos_resgate">🔄 Reiniciar após resgate (Pausa na meta até resgatar)</option>
                                <option value="reiniciar_ao_concluir">⚡ Reiniciar automaticamente ao concluir meta</option>
                                <option value="unica_vez">1️⃣ Participação única na vida (Não inicia outro ciclo)</option>
                                <option value="cooldown_dias">⏳ Reiniciar apenas após carência (Cooldown em dias)</option>
                                <option value="ilimitada_por_compra">♾️ Recorrente imediata em toda compra elegível</option>
                            </select>
                        </div>

                        <div id="box-regra-cooldown" style="display: none; margin-bottom: 10px;">
                            <label style="font-size: 0.78rem; font-weight: 600; color: #334155; display: block; margin-bottom: 4px;">
                                Carência para iniciar novo ciclo (dias):
                            </label>
                            <input type="number" min="0" name="cooldown_dias" id="regra-cooldown-dias" value="30" class="form-control" style="width: 100%; padding: 8px; border: 1px solid #cbd5e1; border-radius: 8px;">
                        </div>

                        <div style="display: grid; grid-template-columns: 1fr 1fr 0.8fr; gap: 8px; margin-bottom: 10px;">
                            <div>
                                <label style="font-size: 0.74rem; font-weight: 600; color: #475569; display: block; margin-bottom: 3px;">Máx. ciclos/cliente:</label>
                                <input type="number" min="1" name="limite_ciclos_cliente" id="regra-limite-ciclos" placeholder="Ilimitado" class="form-control" style="width: 100%; padding: 7px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.82rem;">
                            </div>
                            <div>
                                <label style="font-size: 0.74rem; font-weight: 600; color: #475569; display: block; margin-bottom: 3px;">Limite global loja:</label>
                                <input type="number" min="1" name="limite_usos_global" id="regra-limite-global" placeholder="Ilimitado" class="form-control" style="width: 100%; padding: 7px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.82rem;">
                            </div>
                            <div>
                                <label style="font-size: 0.74rem; font-weight: 600; color: #475569; display: block; margin-bottom: 3px;">Prioridade (1=↑):</label>
                                <input type="number" min="1" name="prioridade" id="regra-prioridade" value="10" class="form-control" style="width: 100%; padding: 7px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.82rem;">
                            </div>
                        </div>

                        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin-bottom: 10px;">
                            <div>
                                <label style="font-size: 0.74rem; font-weight: 600; color: #475569; display: block; margin-bottom: 3px;">Vigência Início (Opcional):</label>
                                <input type="datetime-local" name="data_inicio" id="regra-data-inicio" class="form-control" style="width: 100%; padding: 6px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.78rem;">
                            </div>
                            <div>
                                <label style="font-size: 0.74rem; font-weight: 600; color: #475569; display: block; margin-bottom: 3px;">Vigência Fim (Opcional):</label>
                                <input type="datetime-local" name="data_fim" id="regra-data-fim" class="form-control" style="width: 100%; padding: 6px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.78rem;">
                            </div>
                        </div>

                        <div style="display: flex; flex-direction: column; gap: 5px; font-size: 0.79rem; color: #1e293b;">
                            <label style="cursor: pointer;"><input type="checkbox" name="contagem_por_item" id="regra-contagem-item" value="1"> Contar por quantidade de itens (ex: 3 un = +3 selos)</label>
                            <label style="cursor: pointer;"><input type="checkbox" name="acumular_sobra" id="regra-acumular-sobra" value="1" checked> Transferir sobra para o próximo ciclo</label>
                            <label style="cursor: pointer;"><input type="checkbox" name="auto_resgatar_pdv" id="regra-auto-resgatar" value="1" checked> Aplicar/resgatar automaticamente no PDV quando disponível</label>
                            <label style="cursor: pointer;"><input type="checkbox" name="acumular_com_outras" id="regra-acumular-outras" value="1" checked> Permitir acumular com outras regras simultâneas</label>
                        </div>
                    </div>

                    <!-- 5C. TRAVA DE ACESSO POR NÍVEL VIP E PONTUAÇÃO MÍNIMA -->
                    <div class="fid-modal-box-5c" style="background: #f5f3ff; border: 1px solid #c4b5fd; border-radius: 12px; padding: 14px; margin-bottom: 14px;">
                        <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 6px; margin-bottom: 8px;">
                            <label class="fid-box-5c-title" style="font-weight: 700; color: #5b21b6; margin: 0; font-size: 0.88rem; display: flex; align-items: center; gap: 6px;">
                                <i class="fas fa-lock"></i> 5C. Trava de Acesso por Nível VIP &amp; Pontuação
                            </label>
                            <span id="regra-trava-resumo-badge" style="font-size: 0.72rem; font-weight: 700; padding: 2px 9px; border-radius: 999px; background: #ede9fe; color: #5b21b6;">
                                Aberta para todos
                            </span>
                        </div>

                        <div style="margin-bottom: 10px;">
                            <label style="font-size: 0.76rem; font-weight: 700; color: #4c1d95; display: block; margin-bottom: 6px;">
                                <i class="fas fa-crown"></i> Níveis do cliente permitidos (deixe desmarcado para liberar a todos):
                            </label>
                            <div id="box-regra-tiers-permitidos" style="display: flex; flex-wrap: wrap; gap: 8px;">
                                <?php foreach ($tiers as $tCfg):
                                    $nomeTier = trim((string)($tCfg['nome'] ?? ''));
                                    if ($nomeTier === '') continue;
                                    $ptsTier = (int)($tCfg['pontos_minimos'] ?? $tCfg['meta'] ?? 0);
                                ?>
                                    <label class="fid-tier-pill-opt" style="display: inline-flex; align-items: center; gap: 6px; padding: 6px 11px; border-radius: 999px; background: #ffffff; border: 1.5px solid #c4b5fd; color: #1e293b; font-size: 0.78rem; font-weight: 700; cursor: pointer;">
                                        <input type="checkbox" name="tiers_permitidos[]" class="regra-tier-chk" value="<?php echo htmlspecialchars($nomeTier); ?>">
                                        <span><?php echo htmlspecialchars($nomeTier); ?></span>
                                        <small style="color: #64748b; font-weight: 600;">(≥ <?php echo number_format($ptsTier, 0, ',', '.'); ?> pts)</small>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <div>
                            <label for="regra-pontos-minimos" style="font-size: 0.76rem; font-weight: 700; color: #4c1d95; display: block; margin-bottom: 4px;">
                                <i class="fas fa-star" style="color: #d97706;"></i> Pontuação mínima exigida na carteira do cliente (pts):
                            </label>
                            <input type="number" min="0" step="1" name="pontos_minimos" id="regra-pontos-minimos" placeholder="Livre (deixe vazio ou 0 para não travar por pontos)" class="form-control" style="width: 100%; padding: 8px 10px; border: 1px solid #c4b5fd; border-radius: 8px; font-size: 0.84rem;">
                            <small style="color: #6b7280; font-size: 0.72rem; display: block; margin-top: 4px;">
                                Somente clientes que atenderem aos níveis selecionados <strong>e</strong> possuírem esta pontuação mínima poderão acessar/resgatar a campanha.
                            </small>
                        </div>
                    </div>
                </div>

                <!-- COLUNA DIREITA: VISUAL DO CARTÃO & PREVIEW EM TEMPO REAL -->
                <div class="fid-modal-col-preview" style="background: #f8fafc; border-radius: 14px; padding: 18px; border: 1px solid #e2e8f0;">
                    <h4 style="font-size: 0.95rem; font-weight: 700; color: #0f172a; margin-bottom: 12px; display: flex; align-items: center; gap: 6px;">
                        <i class="fas fa-palette" style="color: #9333ea;"></i> 6. Identidade Visual do Cartão
                    </h4>

                    <div style="margin-bottom: 12px;">
                        <label style="font-size: 0.82rem; font-weight: 600; color: #475569; display: block; margin-bottom: 4px;">Texto no Topo do Cartão:</label>
                        <input type="text" name="texto_cartao" id="regra-texto-cartao" value="Cartão Fidelidade Pet VIP" class="form-control" style="width: 100%; padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 8px;">
                    </div>

                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 12px;">
                        <div>
                            <label style="font-size: 0.82rem; font-weight: 600; color: #475569; display: block; margin-bottom: 4px;">Cor Primária:</label>
                            <input type="color" name="cor_hex" id="regra-cor-primaria" value="#0d9488" style="width: 100%; height: 38px; border: none; border-radius: 6px; cursor: pointer;">
                        </div>
                        <div>
                            <label style="font-size: 0.82rem; font-weight: 600; color: #475569; display: block; margin-bottom: 4px;">Cor Secundária:</label>
                            <input type="color" name="cor_secundaria" id="regra-cor-secundaria" value="#115e59" style="width: 100%; height: 38px; border: none; border-radius: 6px; cursor: pointer;">
                        </div>
                    </div>

                    <div style="margin-bottom: 14px;">
                        <label style="font-size: 0.82rem; font-weight: 600; color: #475569; display: block; margin-bottom: 4px;">Ícone Temático:</label>
                        <select name="icone" id="regra-icone-select" class="form-control" style="width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 8px;">
                            <option value="fas fa-paw">🐾 Patinha Pet</option>
                            <option value="fas fa-bath">🛁 Banho & Higiene</option>
                            <option value="fas fa-cut">✂️ Tosa & Estilo</option>
                            <option value="fas fa-star">⭐ Estrela VIP</option>
                            <option value="fas fa-crown">👑 Coroa Ouro</option>
                            <option value="fas fa-gift">🎁 Caixa de Presente</option>
                            <option value="fas fa-coins">💰 Moeda / Cashback</option>
                            <option value="fas fa-heart">❤️ Coração Tutor</option>
                        </select>
                    </div>

                    <div style="margin-bottom: 14px;">
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 4px;">
                            <label for="regra-imagem-fundo" style="font-size: 0.82rem; font-weight: 600; color: #475569; margin: 0;">
                                Imagem de Fundo do Cartão:
                            </label>
                            <button type="button" id="btn-remover-img-fundo-regra" style="display: none; background: #fee2e2; color: #dc2626; border: 1px solid #fecaca; border-radius: 6px; font-size: 0.72rem; font-weight: 700; padding: 2px 8px; cursor: pointer;">
                                <i class="fas fa-times"></i> Remover
                            </button>
                        </div>
                        <input type="hidden" name="remover_imagem_fundo" id="regra-remover-imagem-fundo" value="0">
                        <input type="hidden" id="regra-imagem-fundo-atual" value="">
                        <label for="regra-imagem-fundo" class="fid-upload-dropzone" style="width: 100%; box-sizing: border-box; display: flex; align-items: center; gap: 10px; padding: 8px 10px; background: #ffffff; border: 1.5px dashed #94a3b8; border-radius: 8px; cursor: pointer; transition: border-color 0.2s;">
                            <div id="regra-img-thumb-box" style="width: 40px; height: 28px; border-radius: 6px; background: #e2e8f0; display: flex; align-items: center; justify-content: center; overflow: hidden; flex-shrink: 0; color: #64748b; font-size: 0.85rem;">
                                <i class="fas fa-image"></i>
                            </div>
                            <div style="min-width: 0; flex: 1;">
                                <div id="regra-img-nome-arquivo" style="font-size: 0.78rem; font-weight: 600; color: #334155; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">
                                    Escolher imagem (JPG, PNG, WEBP)
                                </div>
                                <div style="font-size: 0.68rem; color: #64748b;">Opcional &bull; Até 5 MB</div>
                            </div>
                        </label>
                        <input type="file" name="imagem_fundo" id="regra-imagem-fundo" accept="image/jpeg,image/png,image/webp,image/gif" style="display: none;">
                    </div>

                    <!-- PREVIEW AO VIVO DO CARTÃO DENTRO DO MODAL -->
                    <div style="margin-top: 15px;">
                        <small style="font-weight: 700; color: #64748b; text-transform: uppercase; font-size: 0.72rem; display: block; margin-bottom: 6px;">
                            Pré-visualização do Cartão do Cliente:
                        </small>
                        
                        <div id="modal-card-live-preview" style="background: linear-gradient(135deg, #115e59, #0d9488); border-radius: 18px; padding: 18px 16px; color: white; box-shadow: 0 10px 25px rgba(0,0,0,0.2); position: relative; overflow: hidden; transition: all 0.3s;">
                            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
                                <div style="display: flex; align-items: center; gap: 8px;">
                                    <div id="modal-preview-icon" style="width: 32px; height: 32px; border-radius: 8px; background: rgba(255,255,255,0.2); display: flex; align-items: center; justify-content: center; font-size: 1rem;">
                                        <i class="fas fa-paw"></i>
                                    </div>
                                    <div>
                                        <div id="modal-preview-title" style="font-weight: 700; font-size: 0.92rem; line-height: 1.2;">Cartão Fidelidade Pet VIP</div>
                                        <small style="opacity: 0.85; font-size: 0.7rem; text-transform: uppercase;">Cliente VIP</small>
                                    </div>
                                </div>
                                <div style="display: flex; flex-direction: column; align-items: flex-end; gap: 4px;">
                                    <span id="modal-preview-tier-badge" style="background: rgba(255,255,255,0.25); font-size: 0.7rem; font-weight: 700; padding: 3px 8px; border-radius: 12px; white-space: nowrap;">Todos os Níveis</span>
                                    <span id="modal-preview-pts-badge" style="display: none; background: rgba(254,240,138,0.28); color: #fef08a; font-size: 0.68rem; font-weight: 800; padding: 2px 8px; border-radius: 12px; white-space: nowrap;"></span>
                                </div>
                            </div>

                            <div style="background: rgba(0,0,0,0.18); border-radius: 12px; padding: 10px; margin-bottom: 10px; font-size: 0.78rem;">
                                <div style="display: flex; justify-content: space-between; margin-bottom: 6px; font-weight: 600;">
                                    <span>Progresso do Cartão:</span>
                                    <span id="modal-preview-progress-text">3 de 10 selos</span>
                                </div>
                                <div id="modal-preview-slots" style="display: grid; grid-template-columns: repeat(5, 1fr); gap: 6px;">
                                    <!-- Slots preenchidos via JS -->
                                </div>
                            </div>

                            <div style="display: flex; justify-content: space-between; align-items: flex-end; font-size: 0.75rem;">
                                <div>
                                    <span style="opacity: 0.8; display: block; font-size: 0.65rem;">Benefício:</span>
                                    <strong id="modal-preview-benefit" style="font-size: 0.85rem; color: #fef08a;">15% de Desconto</strong>
                                </div>
                                <div style="background: white; padding: 4px; border-radius: 6px; color: #0f172a; font-size: 0.7rem; font-weight: bold;">
                                    QR CODE
                                </div>
                            </div>
                        </div>
                    </div>

                </div>

            </div>

            <div class="fid-modal-footer" style="display: flex; justify-content: flex-end; gap: 12px; margin-top: 24px; border-top: 1px solid #f1f5f9; padding-top: 18px;">
                <button type="button" class="btn btn-secondary" onclick="fecharModalConstrutor()" style="padding: 10px 18px; border-radius: 8px; font-weight: 600;">
                    Cancelar
                </button>
                <button type="submit" class="btn btn-primary" id="btn-submit-regra" style="padding: 10px 24px; border-radius: 8px; font-weight: 700; background: #0d9488; border-color: #0d9488; display: flex; align-items: center; gap: 8px;">
                    <i class="fas fa-save"></i> Salvar Regra de Fidelidade
                </button>
            </div>
        </form>

    </div>
</div>

<div class="modal-overlay" id="promo-modal" style="display: none; align-items: center; justify-content: center; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.6); z-index: 9999;">
    <div class="modal-content" style="background: white; border-radius: 16px; width: 100%; max-width: 580px; padding: 26px; box-shadow: 0 20px 40px rgba(0,0,0,0.3); max-height: 90vh; overflow-y: auto;">
        
        <div class="fid-modal-header" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; border-bottom: 1px solid #f1f5f9; padding-bottom: 12px;">
            <h3 style="margin: 0; color: #1e293b; display: flex; align-items: center; gap: 8px;">
                <i class="fas fa-tags" style="color: #e11d48;"></i> Nova Promoção com Temporizador
            </h3>
            <button class="close-modal-btn" onclick="fecharModalPromo()" style="background: none; border: none; font-size: 1.5rem; cursor: pointer; color: #94a3b8;">&times;</button>
        </div>

        <form id="form-salvar-promo" enctype="multipart/form-data">
            <input type="hidden" name="acao" value="salvar_promocao">
            <input type="hidden" name="instituicao_id" value="<?php echo $id_loja; ?>">
            <input type="hidden" name="promo_id" id="promo-id-input" value="0">
            <input type="hidden" name="_form_promo" value="1">

            <div class="form-group" style="margin-bottom: 14px;">
                <label style="font-weight: 600; display: block; margin-bottom: 4px;">Título da Promoção *</label>
                <input type="text" name="titulo" id="promo-titulo-input" required placeholder="Ex: Festival de Rações Premier - 25% OFF" style="width: 100%; padding: 10px; border: 1px solid #cbd5e1; border-radius: 8px;">
            </div>

            <div class="form-group" style="margin-bottom: 14px;">
                <label style="font-weight: 600; display: block; margin-bottom: 4px;">Vincular Produto do Estoque (Opcional)</label>
                <select name="produto_id" id="promo-produto-select" style="width: 100%; padding: 10px; border: 1px solid #cbd5e1; border-radius: 8px;">
                    <option value="">-- Todos os Produtos da Loja --</option>
                    <?php foreach ($produtos_loja as $prod): ?>
                        <option value="<?php echo $prod['id']; ?>" data-preco="<?php echo $prod['preco_venda']; ?>">
                            <?php echo htmlspecialchars($prod['nome_produto']); ?> (Preço Normal: R$ <?php echo number_format($prod['preco_venda'], 2, ',', '.'); ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group-row" style="display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-bottom: 14px;">
                <div class="form-group">
                    <label style="font-weight: 600; display: block; margin-bottom: 4px;">Desconto Percentual (%) *</label>
                    <input type="number" step="1" min="1" max="90" name="desconto_percentual" id="promo-desconto-input" value="20" required style="width: 100%; padding: 10px; border: 1px solid #cbd5e1; border-radius: 8px;">
                </div>
                <div class="form-group">
                    <label style="font-weight: 600; display: block; margin-bottom: 4px;">Preço Promocional Calculado</label>
                    <input type="text" id="promo-preco-calculado" readonly value="R$ 0,00" style="width: 100%; padding: 10px; border: 1px solid #cbd5e1; border-radius: 8px; background: #f8fafc; font-weight: 700; color: #27ae60;">
                </div>
            </div>

            <!-- CONTROLE DE REENTRADA E LIMITES NA PROMOÇÃO RELÂMPAGO -->
            <div class="fid-modal-box-promo-pol" style="background: #fff1f2; border: 1px solid #fecdd3; border-radius: 10px; padding: 12px; margin-bottom: 14px;">
                <label style="font-weight: 700; color: #be123c; display: block; margin-bottom: 6px; font-size: 0.86rem;">
                    <i class="fas fa-redo"></i> Regra de Recompra na Promoção (Inicia outra vez?)
                </label>
                <div style="display: grid; grid-template-columns: 1.4fr 0.8fr 0.8fr; gap: 8px; margin-bottom: 8px;">
                    <div>
                        <label style="font-size: 0.74rem; font-weight: 600; color: #475569;">Frequência por cliente:</label>
                        <select name="politica_reentrada" id="promo-politica-reentrada" style="width: 100%; padding: 8px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.82rem;">
                            <option value="ilimitada">♾️ Ilimitada (Toda recompra)</option>
                            <option value="unica_vez">1️⃣ Única vez por cliente</option>
                            <option value="uma_por_dia">📅 Máximo 1x por dia</option>
                            <option value="cooldown_dias">⏳ Carência em dias</option>
                        </select>
                    </div>
                    <div>
                        <label style="font-size: 0.74rem; font-weight: 600; color: #475569;">Máx/cliente:</label>
                        <input type="number" min="1" name="limite_usos_cliente" id="promo-limite-cliente" placeholder="Livre" style="width: 100%; padding: 8px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.82rem;">
                    </div>
                    <div>
                        <label style="font-size: 0.74rem; font-weight: 600; color: #475569;">Limite global:</label>
                        <input type="number" min="1" name="limite_usos_global" id="promo-limite-global" placeholder="Livre" style="width: 100%; padding: 8px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.82rem;">
                    </div>
                </div>
                <div id="box-promo-cooldown" style="display: none; margin-bottom: 8px;">
                    <label style="font-size: 0.74rem; font-weight: 600; color: #475569;">Carência entre usos (dias):</label>
                    <input type="number" min="1" name="cooldown_dias" id="promo-cooldown-dias" value="7" style="width: 100%; padding: 7px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.82rem;">
                </div>
                <div style="display: flex; gap: 14px; flex-wrap: wrap; font-size: 0.8rem; color: #1e293b;">
                    <label style="cursor: pointer;"><input type="checkbox" name="aplicar_automatico_pdv" id="promo-auto-pdv" value="1" checked> Aplicar desconto automaticamente no PDV</label>
                    <label style="cursor: pointer;"><input type="checkbox" name="ativo" id="promo-ativo-chk" value="1" checked> Campanha ativa</label>
                </div>
            </div>

            <!-- TRAVA DE ACESSO POR NÍVEL VIP E PONTUAÇÃO NA PROMOÇÃO RELÂMPAGO -->
            <div class="fid-modal-box-5c" style="background: #f5f3ff; border: 1px solid #c4b5fd; border-radius: 10px; padding: 12px; margin-bottom: 14px;">
                <label class="fid-box-5c-title" style="font-weight: 700; color: #5b21b6; display: block; margin-bottom: 6px; font-size: 0.85rem;">
                    <i class="fas fa-lock"></i> Trava de Acesso por Nível VIP &amp; Pontuação Mínima
                </label>
                <div style="margin-bottom: 8px;">
                    <small style="display: block; color: #4c1d95; font-weight: 600; margin-bottom: 5px;">
                        Níveis permitidos (desmarcado = todos os clientes):
                    </small>
                    <div id="box-promo-tiers-permitidos" style="display: flex; flex-wrap: wrap; gap: 7px;">
                        <?php foreach ($tiers as $tCfgP):
                            $nomeTierP = trim((string)($tCfgP['nome'] ?? ''));
                            if ($nomeTierP === '') continue;
                        ?>
                            <label class="fid-tier-pill-opt" style="display: inline-flex; align-items: center; gap: 5px; padding: 5px 10px; border-radius: 999px; background: #ffffff; border: 1.5px solid #c4b5fd; color: #1e293b; font-size: 0.77rem; font-weight: 700; cursor: pointer;">
                                <input type="checkbox" name="tiers_permitidos[]" class="promo-tier-chk" value="<?php echo htmlspecialchars($nomeTierP); ?>">
                                <span><?php echo htmlspecialchars($nomeTierP); ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div>
                    <label for="promo-pontos-minimos" style="font-size: 0.75rem; font-weight: 700; color: #4c1d95; display: block; margin-bottom: 4px;">
                        <i class="fas fa-star" style="color: #d97706;"></i> Pontuação mínima exigida do cliente (pts):
                    </label>
                    <input type="number" min="0" step="1" name="pontos_minimos" id="promo-pontos-minimos" placeholder="Livre (0 = sem exigência de pontos)" style="width: 100%; padding: 8px; border: 1px solid #c4b5fd; border-radius: 6px; font-size: 0.82rem;">
                </div>
            </div>

            <!-- FOTO DO PRODUTO / PROMOÇÃO -->
            <div class="form-group" style="margin-bottom: 16px;">
                <label style="font-weight: 600; display: block; margin-bottom: 4px;">
                    <i class="fas fa-camera"></i> Foto do Produto / Banner Promocional
                </label>
                <input type="file" name="imagem_promocao" id="promo-img-input" accept="image/*" style="width: 100%; padding: 8px; border: 1px dashed #cbd5e1; border-radius: 8px; background: #fdfdfd;">
                <small style="color: #64748b;">Adicione uma foto real do produto para exibir no card da promoção.</small>
            </div>

            <!-- LIMITADOR DE TEMPO (DATA INÍCIO E DATA FIM) -->
            <div class="form-group-row" style="display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-bottom: 16px;">
                <div class="form-group">
                    <label style="font-weight: 600; display: block; margin-bottom: 4px;">Data e Hora de Início *</label>
                    <input type="datetime-local" name="data_inicio" id="promo-inicio-input" required value="<?php echo date('Y-m-d\TH:i'); ?>" style="width: 100%; padding: 10px; border: 1px solid #cbd5e1; border-radius: 8px;">
                </div>
                <div class="form-group">
                    <label style="font-weight: 600; display: block; margin-bottom: 4px;">Data e Hora de Término *</label>
                    <input type="datetime-local" name="data_fim" id="promo-fim-input" required value="<?php echo date('Y-m-d\TH:i', strtotime('+3 days')); ?>" style="width: 100%; padding: 10px; border: 1px solid #cbd5e1; border-radius: 8px;">
                </div>
            </div>

            <div class="form-group" style="margin-bottom: 20px;">
                <label style="font-weight: 600; display: block; margin-bottom: 4px;">Descrição Comercial</label>
                <textarea name="descricao" id="promo-desc-input" rows="2" placeholder="Ex: Válido até durarem os estoques. Apenas para clientes VIP." style="width: 100%; padding: 10px; border: 1px solid #cbd5e1; border-radius: 8px;"></textarea>
            </div>

            <div style="display: flex; justify-content: flex-end; gap: 10px;">
                <button type="button" class="btn btn-secondary" onclick="fecharModalPromo()">Cancelar</button>
                <button type="submit" class="btn btn-primary" id="btn-submit-promo">
                    <i class="fas fa-check"></i> Salvar Promoção Relâmpago
                </button>
            </div>
        </form>

    </div>
</div>

<script>
// ══════════════════════════════════════════════════════════════════
// 1. TABS NAVIGATION INTERNA
// ══════════════════════════════════════════════════════════════════
document.querySelectorAll('.fid-tab-btn[data-tab]').forEach(btn => {
    btn.addEventListener('click', function(e) {
        e.preventDefault();
        document.querySelectorAll('.fid-tab-btn[data-tab]').forEach(b => b.classList.remove('active'));
        document.querySelectorAll('.tab-content-panel').forEach(p => p.classList.remove('active'));
        
        this.classList.add('active');
        const target = document.getElementById(this.getAttribute('data-tab'));
        if (target) target.classList.add('active');
    });
});

// ══════════════════════════════════════════════════════════════════
// 2. LIVE INTERACTIVE CARD PREVIEW (SE PRESENTE NA TELA)
// ══════════════════════════════════════════════════════════════════
const cardPreview = document.getElementById('card-preview-element');
const pickPrimaria = document.getElementById('picker-cor-primaria');
const textPrimaria = document.getElementById('text-cor-primaria');
const pickSecundaria = document.getElementById('picker-cor-secundaria');
const textSecundaria = document.getElementById('text-cor-secundaria');
const inputCardTitle = document.getElementById('input-card-title');
const previewCardTitle = document.getElementById('preview-card-title');
const inputMetaSelos = document.getElementById('input-meta-selos');
const previewStampsTotal = document.getElementById('preview-stamps-total');
const previewSlotsGrid = document.getElementById('preview-slots-grid');

if (pickPrimaria && cardPreview) {
    function updateCardGradient() {
        const c1 = pickPrimaria.value;
        const c2 = pickSecundaria ? pickSecundaria.value : '#2c3e50';
        cardPreview.style.background = `linear-gradient(135deg, ${c2}, ${c1})`;
    }

    pickPrimaria.addEventListener('input', function() {
        if (textPrimaria) textPrimaria.value = this.value;
        updateCardGradient();
    });
    if (textPrimaria) {
        textPrimaria.addEventListener('input', function() {
            pickPrimaria.value = this.value;
            updateCardGradient();
        });
    }

    if (pickSecundaria) {
        pickSecundaria.addEventListener('input', function() {
            if (textSecundaria) textSecundaria.value = this.value;
            updateCardGradient();
        });
    }
    if (textSecundaria && pickSecundaria) {
        textSecundaria.addEventListener('input', function() {
            pickSecundaria.value = this.value;
            updateCardGradient();
        });
    }
}

if (inputCardTitle && previewCardTitle) {
    inputCardTitle.addEventListener('input', function() {
        previewCardTitle.innerText = this.value || 'Cartão Fidelidade Pet VIP';
    });
}

if (inputMetaSelos && previewSlotsGrid && previewStampsTotal) {
    function renderStampsPreview() {
        const total = parseInt(inputMetaSelos.value) || 10;
        previewStampsTotal.innerText = total;
        previewSlotsGrid.innerHTML = '';
        
        const preenchidos = Math.min(6, total);
        const stampsCountEl = document.getElementById('preview-stamps-count');
        if (stampsCountEl) stampsCountEl.innerText = preenchidos;

        for (let i = 1; i <= total; i++) {
            const slot = document.createElement('div');
            const ehUltimo = (i === total);
            const cheio = (i <= preenchidos);

            slot.className = `vip-slot ${cheio ? 'filled' : ''} ${ehUltimo ? 'reward-slot' : ''}`;
            
            if (cheio) {
                slot.innerHTML = ehUltimo ? '<i class="fas fa-gift"></i>' : '<i class="fas fa-paw"></i>';
            } else {
                slot.innerHTML = ehUltimo ? '<i class="fas fa-gift" style="opacity:0.4;"></i>' : `<span>${i}</span>`;
            }
            previewSlotsGrid.appendChild(slot);
        }
    }
    inputMetaSelos.addEventListener('input', renderStampsPreview);
    renderStampsPreview();
}

// Upload de logo no preview
const inputCardLogo = document.getElementById('input-card-logo');
if (inputCardLogo) {
    inputCardLogo.addEventListener('change', function(e) {
        if (this.files && this.files[0]) {
            const reader = new FileReader();
            reader.onload = function(ev) {
                const box = document.getElementById('preview-logo-box');
                if (box) box.innerHTML = `<img src="${ev.target.result}" style="width:100%;height:100%;object-fit:cover;">`;
            };
            reader.readAsDataURL(this.files[0]);
        }
    });
}

// Renderiza QR Code no preview
const previewQrEl = document.getElementById("preview-qr");
if (previewQrEl && typeof QRCode !== 'undefined') {
    new QRCode(previewQrEl, {
        text: "PETCRM:VIP:PREVIEW:DEMO",
        width: 50,
        height: 50,
        colorDark : "#0f172a",
        colorLight : "#ffffff",
        correctLevel : QRCode.CorrectLevel.M
    });
}

// ══════════════════════════════════════════════════════════════════
// 3. SALVAR CONFIGURAÇÃO DO PROGRAMA DE FIDELIDADE
// ══════════════════════════════════════════════════════════════════
const formFidConfig = document.getElementById('form-fidelidade-config');
if (formFidConfig) {
    formFidConfig.addEventListener('submit', function(e) {
        e.preventDefault();
        const btn = document.getElementById('btn-salvar-config');
        const orig = btn ? btn.innerHTML : 'Salvar';
        if (btn) {
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Salvando...';
            btn.disabled = true;
        }

        const formData = new FormData(this);

        fetch('api_fidelidade.php', {
            method: 'POST',
            body: formData
        })
        .then(r => r.json())
        .then(res => {
            alert(res.message);
            if (btn) {
                btn.innerHTML = orig;
                btn.disabled = false;
            }
            if(res.success && res.logo_url) {
                const logoBox = document.getElementById('preview-logo-box');
                if (logoBox) logoBox.innerHTML = `<img src="${res.logo_url}" style="width:100%;height:100%;object-fit:cover;">`;
            }
        })
        .catch(err => {
            console.error(err);
            alert('Erro ao salvar configurações.');
            if (btn) {
                btn.innerHTML = orig;
                btn.disabled = false;
            }
        });
    });
}

// ══════════════════════════════════════════════════════════════════
// 4. CONTADOR REGRESSIVO EM TEMPO REAL NAS PROMOÇÕES (COUNTDOWN)
// ══════════════════════════════════════════════════════════════════
function atualizarTimers() {
    const timers = document.querySelectorAll('.countdown-timer');
    const agora = Math.floor(Date.now() / 1000);

    timers.forEach(t => {
        const fim = parseInt(t.getAttribute('data-timestamp'));
        const diff = fim - agora;

        if (diff <= 0) {
            t.innerText = "EXPIRADA";
            t.style.color = "#ef4444";
        } else {
            const dias = Math.floor(diff / 86400);
            const horas = Math.floor((diff % 86400) / 3600);
            const minutos = Math.floor((diff % 3600) / 60);
            const segundos = diff % 60;

            let texto = "";
            if (dias > 0) texto += `${dias}d `;
            texto += `${String(horas).padStart(2, '0')}h ${String(minutos).padStart(2, '0')}m ${String(segundos).padStart(2, '0')}s`;
            t.innerText = texto;
            t.style.color = "#f1c40f";
        }
    });
}
setInterval(atualizarTimers, 1000);
atualizarTimers();

// ══════════════════════════════════════════════════════════════════
// 5. MODAL DE PROMOÇÃO & CÁLCULO DE DESCONTO
// ══════════════════════════════════════════════════════════════════
const modalPromo = document.getElementById('promo-modal');
const selPromoPol = document.getElementById('promo-politica-reentrada');
const boxPromoCooldown = document.getElementById('box-promo-cooldown');
if (selPromoPol && boxPromoCooldown) {
    selPromoPol.addEventListener('change', () => {
        boxPromoCooldown.style.display = (selPromoPol.value === 'cooldown_dias') ? 'block' : 'none';
    });
}

function abrirModalPromo(dados = null) {
    const formP = document.getElementById('form-salvar-promo');
    if (formP) formP.reset();
    document.getElementById('promo-id-input').value = '0';
    document.getElementById('promo-politica-reentrada').value = 'ilimitada';
    document.getElementById('promo-auto-pdv').checked = true;
    document.getElementById('promo-ativo-chk').checked = true;
    document.querySelectorAll('.promo-tier-chk').forEach(chk => { chk.checked = false; });
    const inpPromoPtsMin = document.getElementById('promo-pontos-minimos');
    if (inpPromoPtsMin) inpPromoPtsMin.value = '';
    if (boxPromoCooldown) boxPromoCooldown.style.display = 'none';

    if (dados) {
        document.getElementById('promo-id-input').value = dados.id || '0';
        document.getElementById('promo-titulo-input').value = dados.titulo || '';
        document.getElementById('promo-produto-select').value = dados.produto_id || '';
        document.getElementById('promo-desconto-input').value = parseFloat(dados.desconto_percentual || 20);
        document.getElementById('promo-desc-input').value = dados.descricao || '';
        document.getElementById('promo-politica-reentrada').value = dados.politica_reentrada || 'ilimitada';
        document.getElementById('promo-limite-cliente').value = dados.limite_usos_cliente || '';
        document.getElementById('promo-limite-global').value = dados.limite_usos_global || '';
        document.getElementById('promo-cooldown-dias').value = dados.cooldown_dias || 7;
        document.getElementById('promo-auto-pdv').checked = (dados.aplicar_automatico_pdv === undefined || parseInt(dados.aplicar_automatico_pdv) === 1);
        document.getElementById('promo-ativo-chk').checked = (dados.ativo === undefined || parseInt(dados.ativo) === 1);
        if (dados.data_inicio) document.getElementById('promo-inicio-input').value = String(dados.data_inicio).replace(' ', 'T').slice(0, 16);
        if (dados.data_fim) document.getElementById('promo-fim-input').value = String(dados.data_fim).replace(' ', 'T').slice(0, 16);
        if (boxPromoCooldown) boxPromoCooldown.style.display = (dados.politica_reentrada === 'cooldown_dias') ? 'block' : 'none';

        let pTiersArr = [];
        if (Array.isArray(dados.tiers_permitidos)) {
            pTiersArr = dados.tiers_permitidos;
        } else if (typeof dados.tiers_permitidos === 'string' && dados.tiers_permitidos.trim() !== '') {
            try { pTiersArr = JSON.parse(dados.tiers_permitidos) || []; } catch (e) {}
        }
        const pTiersLower = pTiersArr.map(x => String(x).toLowerCase());
        document.querySelectorAll('.promo-tier-chk').forEach(chk => {
            chk.checked = pTiersLower.includes(String(chk.value).toLowerCase());
        });
        if (inpPromoPtsMin) {
            inpPromoPtsMin.value = (dados.pontos_minimos && parseInt(dados.pontos_minimos) > 0) ? parseInt(dados.pontos_minimos) : '';
        }
    }
    recalcularPrecoPromo();
    if (modalPromo) {
        modalPromo.style.display = 'flex';
        if (window.PetCrmSelect2) {
            modalPromo.querySelectorAll('select').forEach(s => window.PetCrmSelect2.sync(s));
        }
    }
}
function fecharModalPromo() {
    if (modalPromo) modalPromo.style.display = 'none';
}

const btnAbrirNovaPromo = document.getElementById('btn-abrir-nova-promo');
if (btnAbrirNovaPromo) btnAbrirNovaPromo.onclick = () => abrirModalPromo();

const btnCriarPromoTab = document.getElementById('btn-criar-promo-tab');
if (btnCriarPromoTab) btnCriarPromoTab.onclick = () => abrirModalPromo();

document.querySelectorAll('.btn-edit-promo').forEach(btn => {
    btn.addEventListener('click', function() {
        try {
            const d = JSON.parse(this.getAttribute('data-promo'));
            abrirModalPromo(d);
        } catch (e) { console.error(e); }
    });
});

// Cálculo dinâmico do desconto ao escolher produto e %
const prodSelect = document.getElementById('promo-produto-select');
const descInput = document.getElementById('promo-desconto-input');
const precoCalc = document.getElementById('promo-preco-calculado');

function recalcularPrecoPromo() {
    if (!prodSelect || !descInput || !precoCalc) return;
    const opt = (prodSelect.selectedIndex >= 0) ? prodSelect.options[prodSelect.selectedIndex] : null;
    const preco = parseFloat(opt ? opt.getAttribute('data-preco') : 0) || 0;
    const desc = parseFloat(descInput.value) || 0;

    if (preco > 0) {
        const final = Math.max(0, preco * (1 - (desc / 100)));
        precoCalc.value = 'R$ ' + final.toFixed(2).replace('.', ',');
    } else {
        precoCalc.value = desc + '% de Desconto';
    }
}
if (prodSelect) prodSelect.addEventListener('change', recalcularPrecoPromo);
if (descInput) descInput.addEventListener('input', recalcularPrecoPromo);

// Submissão da promoção com foto
const formSalvarPromo = document.getElementById('form-salvar-promo');
if (formSalvarPromo) {
    formSalvarPromo.addEventListener('submit', function(e) {
        e.preventDefault();
        const btn = document.getElementById('btn-submit-promo');
        const orig = btn ? btn.innerHTML : 'Salvar';
        if (btn) {
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Salvando...';
            btn.disabled = true;
        }

        const formData = new FormData(this);

        fetch('api_fidelidade.php', {
            method: 'POST',
            body: formData
        })
        .then(r => r.json())
        .then(res => {
            alert(res.message);
            if(res.success) {
                location.reload();
            } else if (btn) {
                btn.innerHTML = orig;
                btn.disabled = false;
            }
        })
        .catch(err => {
            alert('Erro ao salvar promoção.');
            if (btn) {
                btn.innerHTML = orig;
                btn.disabled = false;
            }
        });
    });
}

// Excluir promoção
document.querySelectorAll('.btn-delete-promo').forEach(btn => {
    btn.addEventListener('click', function() {
        if (!confirm('Deseja excluir esta promoção?')) return;
        const id = this.getAttribute('data-id');
        
        fetch('api_fidelidade.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            body: `acao=excluir_promocao&id=${id}&instituicao_id=<?php echo $id_loja; ?>`
        })
        .then(r => r.json())
        .then(res => {
            alert(res.message);
            if(res.success) location.reload();
        });
    });
});

// ══════════════════════════════════════════════════════════════════
// 6. TERMINAL RÁPIDO DE BALCÃO (SELECT2 AJAX + PONTUAR E RESGATAR)
// ══════════════════════════════════════════════════════════════════
const inputBuscaBalcao = document.getElementById('balcao-busca');
const cardCliBalcao = document.getElementById('balcao-cliente-card');
let clienteSelecionadoBalcao = null;

document.addEventListener('DOMContentLoaded', function() {
    if (inputBuscaBalcao && typeof window.jQuery !== 'undefined' && typeof window.jQuery.fn.select2 === 'function') {
        const $b = window.jQuery(inputBuscaBalcao);
        $b.select2({
            language: 'pt-BR',
            width: '100%',
            placeholder: 'Pesquise por nome, CPF ou telefone...',
            allowClear: true,
            minimumInputLength: 0,
            ajax: {
                url: 'api_fidelidade.php',
                dataType: 'json',
                delay: 200,
                data: params => ({
                    acao: 'buscar_cliente_fidelidade',
                    select2: 1,
                    q: params.term || '',
                    instituicao_id: <?php echo (int)$id_loja; ?>
                }),
                processResults: data => ({ results: data.results || [] }),
                cache: true
            }
        });
        $b.on('select2:select', function(e) {
            const d = e.params && e.params.data;
            if (d && d.cliente) {
                selecionarClienteBalcao(d.cliente);
            }
        });
        $b.on('select2:clear', function() {
            clienteSelecionadoBalcao = null;
            if (cardCliBalcao) cardCliBalcao.style.display = 'none';
        });
    }
});

function selecionarClienteBalcao(c) {
    clienteSelecionadoBalcao = c;
    const btnRel = document.getElementById('balcao-btn-relatorio');
    if (btnRel) btnRel.href = 'relatorio_crm.php?cliente_id=' + encodeURIComponent(c.id);

    const elNome = document.getElementById('balcao-cli-nome');
    if (elNome) elNome.innerText = c.nome_completo;
    const elCpf = document.getElementById('balcao-cli-cpf');
    if (elCpf) elCpf.innerText = 'CPF: ' + (c.cpf || 'Não informado');
    const elTier = document.getElementById('balcao-cli-tier');
    if (elTier) elTier.innerText = c.tier || 'Bronze';
    const elSelos = document.getElementById('balcao-cli-selos');
    if (elSelos) elSelos.innerText = c.selos || '0';
    const elPontos = document.getElementById('balcao-cli-pontos');
    if (elPontos) elPontos.innerText = c.pontos || '0';
    const elCashback = document.getElementById('balcao-cli-cashback');
    if (elCashback) elCashback.innerText = 'R$ ' + parseFloat(c.saldo_cashback || 0).toFixed(2).replace('.', ',');

    const max = parseInt(<?php echo (int)($cfg['compras_para_recompensa'] ?? 10); ?>);
    const btnResgate = document.getElementById('btn-resgatar-premio');
    if (btnResgate) {
        if (parseInt(c.selos) >= max) {
            btnResgate.style.display = 'block';
        } else {
            btnResgate.style.display = 'none';
        }
    }

    if (cardCliBalcao) cardCliBalcao.style.display = 'block';
    carregarDetalhesBalcaoCliente(c.id);
}

function carregarDetalhesBalcaoCliente(clienteId) {
    const listaEl = document.getElementById('balcao-regras-lista');
    if (!listaEl) return;
    listaEl.innerHTML = '<div style="color:#94a3b8;">Carregando regras e ciclos...</div>';

    fetch(`api_fidelidade.php?acao=detalhar_cliente_regras&cliente_id=${clienteId}&instituicao_id=<?php echo $id_loja; ?>`)
    .then(r => r.json())
    .then(res => {
        if (!res.success || !res.regras || res.regras.length === 0) {
            listaEl.innerHTML = '<div style="color:#64748b;">Nenhuma regra modular ativa na loja.</div>';
            return;
        }
        let html = '';
        res.regras.forEach(r => {
            const pronto = r.recompensa_disponivel;
            const bloq = r.bloqueado_reentrada || r.status_codigo === 'em_cooldown' || r.status_codigo === 'limite_ciclos_cliente';
            const corBadge = pronto ? '#10b981' : (bloq ? '#ef4444' : '#38bdf8');
            html += `
                <div style="background:#1e293b; border:1px solid #334155; border-radius:8px; padding:10px; display:flex; justify-content:space-between; align-items:center; gap:8px;">
                    <div>
                        <strong style="color:#f8fafc;">${r.nome_regra}</strong>
                        <div style="font-size:0.75rem; color:#94a3b8;">
                            Progresso: <strong style="color:#e2e8f0;">${r.progresso_atual}/${r.meta || '-'}</strong> &bull;
                            Ciclos: <strong style="color:#e2e8f0;">${r.ciclos_completados}</strong>
                        </div>
                        <span style="display:inline-block; margin-top:3px; font-size:0.72rem; color:${corBadge}; font-weight:700;">
                            ${r.motivo_bloqueio || r.status_label}
                        </span>
                    </div>
                    ${pronto ? `<button type="button" onclick="resgatarRegraModularBalcao(${clienteId}, ${r.id})" style="background:#f59e0b; color:#0f172a; border:none; border-radius:6px; padding:7px 10px; font-weight:700; cursor:pointer; font-size:0.76rem; white-space:nowrap;">
                        <i class="fas fa-gift"></i> Resgatar
                    </button>` : ''}
                </div>
            `;
        });
        listaEl.innerHTML = html;
    });
}

function resgatarRegraModularBalcao(clienteId, regraId) {
    if (!confirm('Confirmar o resgate desta regra modular?')) return;
    fetch('api_fidelidade.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: `acao=resgatar_regra_modular&cliente_id=${clienteId}&regra_id=${regraId}&instituicao_id=<?php echo $id_loja; ?>`
    })
    .then(r => r.json())
    .then(res => {
        alert(res.message);
        if (res.success) {
            carregarDetalhesBalcaoCliente(clienteId);
            carregarRegrasModulares();
        }
    });
}

// Botão Adicionar Selo no Balcão
const btnAddSelo = document.getElementById('btn-add-selo');
if (btnAddSelo) {
    btnAddSelo.addEventListener('click', function() {
        if (!clienteSelecionadoBalcao) return;
        const valInput = document.getElementById('balcao-valor-compra');
        const valor = valInput ? valInput.value : 0;

        this.innerText = 'Processando...';
        this.disabled = true;

        fetch('api_fidelidade.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            body: `acao=adicionar_selo&cliente_id=${clienteSelecionadoBalcao.id}&valor_compra=${valor}&instituicao_id=<?php echo $id_loja; ?>`
        })
        .then(r => r.json())
        .then(res => {
            alert(res.message);
            this.innerHTML = '<i class="fas fa-stamp"></i> Adicionar Selo';
            this.disabled = false;
            if (res.success) {
                clienteSelecionadoBalcao.selos = res.selos_atuais;
                const elSelos = document.getElementById('balcao-cli-selos');
                if (elSelos) elSelos.innerText = res.selos_atuais;
                const btnResgate = document.getElementById('btn-resgatar-premio');
                if (btnResgate && res.recompensa_disponivel) {
                    btnResgate.style.display = 'block';
                }
            }
        });
    });
}

// Botão Resgatar Prêmio no Balcão
const btnResgatarPremio = document.getElementById('btn-resgatar-premio');
if (btnResgatarPremio) {
    btnResgatarPremio.addEventListener('click', function() {
        if (!clienteSelecionadoBalcao) return;
        if (!confirm('Confirmar resgate do desconto de 10 compras para este cliente?')) return;

        this.innerText = 'Resgatando...';
        this.disabled = true;

        fetch('api_fidelidade.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            body: `acao=resgatar_recompensa&cliente_id=${clienteSelecionadoBalcao.id}&instituicao_id=<?php echo $id_loja; ?>`
        })
        .then(r => r.json())
        .then(res => {
            alert(res.message);
            this.innerHTML = '<i class="fas fa-gift"></i> Resgatar 15%';
            this.disabled = false;
            if (res.success) {
                clienteSelecionadoBalcao.selos = res.selos_restantes;
                const elSelos = document.getElementById('balcao-cli-selos');
                if (elSelos) elSelos.innerText = res.selos_restantes;
                this.style.display = 'none';
            }
        });
    });
}

// ══════════════════════════════════════════════════════════════════
// 7. GESTOR MODULAR DE REGRAS DE FIDELIDADE & PRESETS
// ══════════════════════════════════════════════════════════════════
const modalConstrutor = document.getElementById("modal-construtor-regra");
const gridRegrasHub = document.getElementById("grid-regras-hub");
let regrasModularesCarregadas = [];
let imagemFundoPreviewUrl = "";

function crmEscapeHtml(str) {
    return String(str ?? "").replace(/[&<>"']/g, s => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", "\"": "&quot;", "'": "&#39;" }[s]));
}

function crmMontarStyleBgCartao(c1, c2, imgUrl) {
    const prim = c1 || "#0d9488";
    const sec = c2 || "#115e59";
    if (imgUrl) {
        const safeUrl = String(imgUrl).replace(/["'\\\r\n()]/g, "");
        return `background-color: ${sec}; background-image: linear-gradient(135deg, rgba(15, 23, 42, 0.56), rgba(15, 23, 42, 0.72)), url('${safeUrl}'); background-size: cover; background-position: center; text-shadow: 0 1px 3px rgba(0,0,0,0.45);`;
    }
    return `background: linear-gradient(135deg, ${sec}, ${prim});`;
}

function atualizarVisualImagemFundoModal(imgUrl, nomeArquivo = "") {
    imagemFundoPreviewUrl = imgUrl || "";
    const thumbBox = document.getElementById("regra-img-thumb-box");
    const nomeEl = document.getElementById("regra-img-nome-arquivo");
    const btnRem = document.getElementById("btn-remover-img-fundo-regra");

    if (imagemFundoPreviewUrl) {
        if (thumbBox) thumbBox.innerHTML = `<img src="${crmEscapeHtml(imagemFundoPreviewUrl)}" alt="Fundo" style="width:100%;height:100%;object-fit:cover;">`;
        if (nomeEl) nomeEl.textContent = nomeArquivo || "Imagem de fundo selecionada";
        if (btnRem) btnRem.style.display = "inline-flex";
    } else {
        if (thumbBox) thumbBox.innerHTML = `<i class="fas fa-image"></i>`;
        if (nomeEl) nomeEl.textContent = "Escolher imagem (JPG, PNG, WEBP)";
        if (btnRem) btnRem.style.display = "none";
    }
    atualizarLivePreviewModal();
}

function abrirModalConstrutor(dados = null) {
    document.getElementById("form-salvar-regra-modular").reset();
    document.getElementById("regra-id-input").value = "0";
    document.getElementById("modal-regra-titulo").innerText = "Nova Regra de Fidelidade & Desconto";
    document.querySelectorAll('#box-dias-semana input[type="checkbox"]').forEach(chk => { chk.checked = false; });
    document.querySelectorAll('.regra-tier-chk').forEach(chk => { chk.checked = false; });
    const inpRegraPtsMin = document.getElementById("regra-pontos-minimos");
    if (inpRegraPtsMin) inpRegraPtsMin.value = "";

    const inpFileImg = document.getElementById("regra-imagem-fundo");
    const inpRemImg = document.getElementById("regra-remover-imagem-fundo");
    const inpAtualImg = document.getElementById("regra-imagem-fundo-atual");
    if (inpFileImg) inpFileImg.value = "";
    if (inpRemImg) inpRemImg.value = "0";
    if (inpAtualImg) inpAtualImg.value = (dados && dados.imagem_fundo) ? dados.imagem_fundo : "";

    // Defaults de política para nova regra
    document.getElementById("regra-politica-reentrada").value = "reiniciar_apos_resgate";
    document.getElementById("regra-cooldown-dias").value = "30";
    document.getElementById("regra-limite-ciclos").value = "";
    document.getElementById("regra-limite-global").value = "";
    document.getElementById("regra-prioridade").value = "10";
    document.getElementById("regra-contagem-item").checked = false;
    document.getElementById("regra-acumular-sobra").checked = true;
    document.getElementById("regra-auto-resgatar").checked = true;
    document.getElementById("regra-acumular-outras").checked = true;

    if (dados) {
        document.getElementById("modal-regra-titulo").innerText = dados.id > 0 ? "Editar Regra de Fidelidade" : "Pré-configurar Regra";
        document.getElementById("regra-id-input").value = dados.id || "0";
        document.getElementById("regra-nome-input").value = dados.nome_regra || "";
        document.getElementById("regra-mecanica-select").value = dados.tipo_mecanica || "cartao_selos";
        document.getElementById("regra-alvo-select").value = dados.categoria_alvo || "todos";
        document.getElementById("regra-condicao-tipo").value = dados.condicao_tipo || "quantidade_compras";
        document.getElementById("regra-condicao-valor").value = (dados.condicao_valor !== undefined && dados.condicao_valor !== null) ? dados.condicao_valor : "10";
        document.getElementById("regra-recompensa-tipo").value = dados.recompensa_tipo || "desconto_percentual";
        document.getElementById("regra-recompensa-valor").value = dados.recompensa_valor || "15";
        document.getElementById("regra-limite-desconto").value = dados.limite_desconto_recompensa || "";
        document.getElementById("regra-texto-cartao").value = dados.texto_cartao || dados.nome_regra || "";
        document.getElementById("regra-cor-primaria").value = dados.cor_hex || "#0d9488";
        document.getElementById("regra-cor-secundaria").value = dados.cor_secundaria || "#115e59";
        document.getElementById("regra-icone-select").value = dados.icone || "fas fa-paw";

        if (dados.item_alvo_id) {
            const pref = dados.item_alvo_tipo ? `${dados.item_alvo_tipo}:${dados.item_alvo_id}` : null;
            const selAlvoItem = document.getElementById("regra-item-alvo-select");
            if (pref && selAlvoItem.querySelector(`option[value="${pref}"]`)) {
                selAlvoItem.value = pref;
            } else {
                const matchOpt = selAlvoItem.querySelector(`option[value$=":${dados.item_alvo_id}"]`);
                if (matchOpt) selAlvoItem.value = matchOpt.value;
            }
        }
        if (dados.recompensa_item_id) {
            const prefR = dados.recompensa_item_tipo ? `${dados.recompensa_item_tipo}:${dados.recompensa_item_id}` : null;
            const selRecItem = document.getElementById("regra-recompensa-item-select");
            if (prefR && selRecItem.querySelector(`option[value="${prefR}"]`)) {
                selRecItem.value = prefR;
            } else {
                const matchOptR = selRecItem.querySelector(`option[value$=":${dados.recompensa_item_id}"]`);
                if (matchOptR) selRecItem.value = matchOptR.value;
            }
        }

        // Restaura dias da semana ativos
        let diasArr = [];
        if (Array.isArray(dados.dias_semana_ativos)) {
            diasArr = dados.dias_semana_ativos;
        } else if (typeof dados.dias_semana_ativos === 'string' && dados.dias_semana_ativos.trim() !== '') {
            try { diasArr = JSON.parse(dados.dias_semana_ativos) || []; } catch (e) {}
        }
        diasArr.forEach(d => {
            const cb = document.querySelector(`#box-dias-semana input[value="${d}"]`);
            if (cb) cb.checked = true;
        });

        // Restaura política de reentrada & limites
        document.getElementById("regra-politica-reentrada").value = dados.politica_reentrada || "reiniciar_apos_resgate";
        document.getElementById("regra-cooldown-dias").value = dados.cooldown_dias || "30";
        document.getElementById("regra-limite-ciclos").value = dados.limite_ciclos_cliente || "";
        document.getElementById("regra-limite-global").value = dados.limite_usos_global || "";
        document.getElementById("regra-prioridade").value = dados.prioridade || "10";
        document.getElementById("regra-contagem-item").checked = parseInt(dados.contagem_por_item || 0) === 1;
        document.getElementById("regra-acumular-sobra").checked = (dados.acumular_sobra === undefined || parseInt(dados.acumular_sobra) === 1);
        document.getElementById("regra-auto-resgatar").checked = (dados.auto_resgatar_pdv === undefined || parseInt(dados.auto_resgatar_pdv) === 1);
        document.getElementById("regra-acumular-outras").checked = (dados.acumular_com_outras === undefined || parseInt(dados.acumular_com_outras) === 1);
        document.getElementById("regra-data-inicio").value = dados.data_inicio ? String(dados.data_inicio).replace(' ', 'T').slice(0, 16) : "";
        document.getElementById("regra-data-fim").value = dados.data_fim ? String(dados.data_fim).replace(' ', 'T').slice(0, 16) : "";

        // Restaura trava por Nível VIP (tiers_permitidos) e Pontuação Mínima (pontos_minimos)
        let tiersRegraArr = [];
        if (Array.isArray(dados.tiers_permitidos)) {
            tiersRegraArr = dados.tiers_permitidos;
        } else if (typeof dados.tiers_permitidos === 'string' && dados.tiers_permitidos.trim() !== '') {
            try { tiersRegraArr = JSON.parse(dados.tiers_permitidos) || []; } catch (e) {}
        }
        const tiersRegraLower = tiersRegraArr.map(x => String(x).toLowerCase());
        document.querySelectorAll('.regra-tier-chk').forEach(chk => {
            chk.checked = tiersRegraLower.includes(String(chk.value).toLowerCase());
        });
        if (inpRegraPtsMin) {
            inpRegraPtsMin.value = (dados.pontos_minimos && parseInt(dados.pontos_minimos) > 0) ? parseInt(dados.pontos_minimos) : "";
        }
    }

    const imgInicial = (dados && dados.imagem_fundo) ? dados.imagem_fundo : "";
    const nomeImgInicial = imgInicial ? imgInicial.split("/").pop() : "";
    atualizarCamposDinamicosModal();
    atualizarVisualImagemFundoModal(imgInicial, nomeImgInicial);
    modalConstrutor.style.display = "flex";
    if (window.PetCrmSelect2) {
        modalConstrutor.querySelectorAll('select').forEach(s => window.PetCrmSelect2.sync(s));
    }
}

function fecharModalConstrutor() {
    if (modalConstrutor) modalConstrutor.style.display = "none";
}

const btnNovaRegraHub = document.getElementById("btn-nova-regra-hub");
if (btnNovaRegraHub) btnNovaRegraHub.onclick = () => abrirModalConstrutor();

// Condicionais de exibição nos selects do construtor
function atualizarCamposDinamicosModal() {
    const elAlvo = document.getElementById("regra-alvo-select");
    const boxItem = document.getElementById("box-item-especifico");
    if (elAlvo && boxItem) boxItem.style.display = (elAlvo.value === "item_especifico") ? "block" : "none";

    const elCondTipo = document.getElementById("regra-condicao-tipo");
    const boxDias = document.getElementById("box-dias-semana");
    if (elCondTipo && boxDias) boxDias.style.display = (elCondTipo.value === "dia_semana") ? "block" : "none";

    const elRecTipo = document.getElementById("regra-recompensa-tipo");
    const boxRec = document.getElementById("box-recompensa-item");
    if (elRecTipo && boxRec) boxRec.style.display = (elRecTipo.value === "item_gratis") ? "block" : "none";

    const elPol = document.getElementById("regra-politica-reentrada");
    const boxCool = document.getElementById("box-regra-cooldown");
    if (elPol && boxCool) boxCool.style.display = (elPol.value === "cooldown_dias") ? "block" : "none";
}

const selAlvo = document.getElementById("regra-alvo-select");
if (selAlvo) selAlvo.onchange = atualizarCamposDinamicosModal;

const selCondTipo = document.getElementById("regra-condicao-tipo");
if (selCondTipo) selCondTipo.onchange = atualizarCamposDinamicosModal;

const selRecTipo = document.getElementById("regra-recompensa-tipo");
if (selRecTipo) selRecTipo.onchange = atualizarCamposDinamicosModal;

const selPolRegra = document.getElementById("regra-politica-reentrada");
if (selPolRegra) selPolRegra.onchange = atualizarCamposDinamicosModal;

// Live Preview no Construtor
function atualizarLivePreviewModal() {
    const c1 = document.getElementById("regra-cor-primaria").value;
    const c2 = document.getElementById("regra-cor-secundaria").value;
    const icone = document.getElementById("regra-icone-select").value;
    const titulo = document.getElementById("regra-texto-cartao").value || document.getElementById("regra-nome-input").value || "Cartão Fidelidade Pet VIP";
    const meta = parseInt(document.getElementById("regra-condicao-valor").value) || 10;
    const recTipo = document.getElementById("regra-recompensa-tipo").value;
    const recVal = document.getElementById("regra-recompensa-valor").value;

    const card = document.getElementById("modal-card-live-preview");
    if (imagemFundoPreviewUrl) {
        const safeUrl = String(imagemFundoPreviewUrl).replace(/["'\\\r\n()]/g, "");
        card.style.background = "";
        card.style.backgroundColor = c2 || "#115e59";
        card.style.backgroundImage = `linear-gradient(135deg, rgba(15, 23, 42, 0.56), rgba(15, 23, 42, 0.72)), url("${safeUrl}")`;
        card.style.backgroundSize = "cover";
        card.style.backgroundPosition = "center";
        card.style.backgroundRepeat = "no-repeat";
        card.style.textShadow = "0 1px 3px rgba(0,0,0,0.45)";
    } else {
        card.style.backgroundImage = "";
        card.style.backgroundSize = "";
        card.style.backgroundPosition = "";
        card.style.backgroundRepeat = "";
        card.style.backgroundColor = "";
        card.style.textShadow = "";
        card.style.background = `linear-gradient(135deg, ${c2}, ${c1})`;
    }

    document.getElementById("modal-preview-title").innerText = titulo;
    document.getElementById("modal-preview-icon").innerHTML = `<i class="${icone}"></i>`;
    document.getElementById("modal-preview-progress-text").innerText = `3 de ${meta} selos`;

    let benefTxt = "";
    if (recTipo === "desconto_percentual") benefTxt = `${recVal}% de Desconto`;
    else if (recTipo === "desconto_fixo") benefTxt = `R$ ${recVal} de Desconto`;
    else if (recTipo === "item_gratis") benefTxt = `Item / Banho Grátis`;
    else if (recTipo === "cashback") benefTxt = `${recVal}% de Cashback`;
    else if (recTipo === "multiplicador_pontos") benefTxt = `${recVal}x Pontos`;
    document.getElementById("modal-preview-benefit").innerText = benefTxt;

    // Atualiza prévia ao vivo da trava por Nível VIP e Pontuação Mínima
    const tiersSel = Array.from(document.querySelectorAll('.regra-tier-chk:checked')).map(c => c.value);
    const ptsMinVal = parseInt((document.getElementById("regra-pontos-minimos") || {}).value || "0", 10) || 0;
    const badgeTierPrev = document.getElementById("modal-preview-tier-badge");
    const badgePtsPrev = document.getElementById("modal-preview-pts-badge");
    const badgeResumoTrava = document.getElementById("regra-trava-resumo-badge");

    if (badgeTierPrev) {
        badgeTierPrev.innerText = tiersSel.length > 0 ? `🔒 ${tiersSel.join(' · ')}` : "Todos os Níveis";
    }
    if (badgePtsPrev) {
        if (ptsMinVal > 0) {
            badgePtsPrev.style.display = "inline-block";
            badgePtsPrev.innerText = `⭐ Mín. ${ptsMinVal.toLocaleString('pt-BR')} pts`;
        } else {
            badgePtsPrev.style.display = "none";
        }
    }
    if (badgeResumoTrava) {
        const parts = [];
        if (tiersSel.length > 0) parts.push(`Só ${tiersSel.join(', ')}`);
        if (ptsMinVal > 0) parts.push(`≥ ${ptsMinVal.toLocaleString('pt-BR')} pts`);
        badgeResumoTrava.innerText = parts.length > 0 ? `🔒 Travada: ${parts.join(' + ')}` : "🔓 Aberta para todos";
    }

    // Slots
    const slotsEl = document.getElementById("modal-preview-slots");
    slotsEl.innerHTML = "";
    const totalSlots = Math.min(10, Math.max(2, meta));
    for (let i = 1; i <= totalSlots; i++) {
        const d = document.createElement("div");
        const cheio = (i <= 3);
        const ehUltimo = (i === totalSlots);
        d.style.cssText = `aspect-ratio: 1/1; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 0.7rem; font-weight: bold; border: 1.5px ${cheio ? "solid #f1c40f" : "dashed rgba(255,255,255,0.4)"}; background: ${cheio ? "#ffffff" : "rgba(255,255,255,0.15)"}; color: ${cheio ? "#d97706" : "rgba(255,255,255,0.8)"};`;
        d.innerHTML = cheio ? (ehUltimo ? `<i class="fas fa-gift"></i>` : `<i class="${icone}"></i>`) : (ehUltimo ? `<i class="fas fa-gift" style="opacity:0.4;"></i>` : `<span>${i}</span>`);
        slotsEl.appendChild(d);
    }
}

["regra-cor-primaria", "regra-cor-secundaria", "regra-icone-select", "regra-texto-cartao", "regra-nome-input", "regra-condicao-valor", "regra-recompensa-valor", "regra-recompensa-tipo", "regra-pontos-minimos"].forEach(id => {
    const el = document.getElementById(id);
    if (el) {
        el.addEventListener("input", atualizarLivePreviewModal);
        el.addEventListener("change", atualizarLivePreviewModal);
    }
});
const boxRegraTiersPermitidos = document.getElementById("box-regra-tiers-permitidos");
if (boxRegraTiersPermitidos) {
    boxRegraTiersPermitidos.addEventListener("change", (ev) => {
        if (ev.target && ev.target.classList.contains("regra-tier-chk")) {
            atualizarLivePreviewModal();
        }
    });
}

const inputRegraImagemFundo = document.getElementById("regra-imagem-fundo");
if (inputRegraImagemFundo) {
    inputRegraImagemFundo.addEventListener("change", function() {
        const inpRem = document.getElementById("regra-remover-imagem-fundo");
        const inpAtual = document.getElementById("regra-imagem-fundo-atual");
        if (this.files && this.files[0]) {
            const file = this.files[0];
            if (file.size > 5 * 1024 * 1024) {
                alert("A imagem de fundo deve ter no máximo 5 MB.");
                this.value = "";
                const fallback = (inpRem && inpRem.value === "1") ? "" : (inpAtual ? inpAtual.value : "");
                atualizarVisualImagemFundoModal(fallback, fallback ? fallback.split("/").pop() : "");
                return;
            }
            if (inpRem) inpRem.value = "0";
            const reader = new FileReader();
            reader.onload = function(ev) {
                atualizarVisualImagemFundoModal(ev.target.result, file.name);
            };
            reader.readAsDataURL(file);
        } else {
            const fallback = (inpRem && inpRem.value === "1") ? "" : (inpAtual ? inpAtual.value : "");
            atualizarVisualImagemFundoModal(fallback, fallback ? fallback.split("/").pop() : "");
        }
    });
}

const btnRemoverImgFundoRegra = document.getElementById("btn-remover-img-fundo-regra");
if (btnRemoverImgFundoRegra) {
    btnRemoverImgFundoRegra.addEventListener("click", function() {
        const inpFile = document.getElementById("regra-imagem-fundo");
        const inpRem = document.getElementById("regra-remover-imagem-fundo");
        const inpAtual = document.getElementById("regra-imagem-fundo-atual");
        if (inpFile) inpFile.value = "";
        if (inpAtual) inpAtual.value = "";
        if (inpRem) inpRem.value = "1";
        atualizarVisualImagemFundoModal("", "");
    });
}

// Presets Rápidos
document.querySelectorAll(".btn-preset-regra").forEach(btn => {
    btn.onclick = function() {
        const p = this.getAttribute("data-preset");
        let dados = {
            id: 0,
            tipo_mecanica: "cartao_selos",
            categoria_alvo: "todos",
            condicao_tipo: "quantidade_compras",
            condicao_valor: 10,
            recompensa_tipo: "desconto_percentual",
            recompensa_valor: 15,
            limite_desconto_recompensa: 50,
            cor_hex: "#0d9488",
            cor_secundaria: "#115e59",
            icone: "fas fa-paw",
            texto_cartao: "Cartão Fidelidade Pet VIP",
            nome_regra: "Cartão Tradicional 10 Selos"
        };

        if (p === "clube_banho") {
            dados.nome_regra = "Clube do Banho VIP (Compre 5 Ganhe 1)";
            dados.tipo_mecanica = "compre_ganhe";
            dados.categoria_alvo = "servicos";
            dados.condicao_tipo = "quantidade_compras";
            dados.condicao_valor = 5;
            dados.recompensa_tipo = "item_gratis";
            dados.cor_hex = "#2563eb";
            dados.cor_secundaria = "#1e3a8a";
            dados.icone = "fas fa-bath";
            dados.texto_cartao = "Clube do Banho VIP";
        } else if (p === "terca_dobro") {
            dados.nome_regra = "Terça Turbo (Desconto Especial)";
            dados.tipo_mecanica = "desconto_direto";
            dados.categoria_alvo = "todos";
            dados.condicao_tipo = "dia_semana";
            dados.condicao_valor = 1;
            dados.dias_semana_ativos = ["ter"];
            dados.politica_reentrada = "ilimitada_por_compra";
            dados.recompensa_tipo = "desconto_percentual";
            dados.recompensa_valor = 20;
            dados.cor_hex = "#f59e0b";
            dados.cor_secundaria = "#b45309";
            dados.icone = "fas fa-calendar-day";
            dados.texto_cartao = "Terça Turbo Pet";
        } else if (p === "cashback_5") {
            dados.nome_regra = "Cashback VIP 5% em Todas as Compras";
            dados.tipo_mecanica = "cashback";
            dados.categoria_alvo = "todos";
            dados.condicao_tipo = "sem_condicao";
            dados.condicao_valor = 0;
            dados.politica_reentrada = "ilimitada_por_compra";
            dados.recompensa_tipo = "cashback";
            dados.recompensa_valor = 5;
            dados.cor_hex = "#10b981";
            dados.cor_secundaria = "#047857";
            dados.icone = "fas fa-coins";
            dados.texto_cartao = "Cartão Cashback VIP";
        } else if (p === "aniversario") {
            dados.nome_regra = "Especial Mês Aniversariante (20% OFF)";
            dados.tipo_mecanica = "desconto_direto";
            dados.categoria_alvo = "todos";
            dados.condicao_tipo = "aniversario";
            dados.condicao_valor = 0;
            dados.politica_reentrada = "cooldown_dias";
            dados.cooldown_dias = 330;
            dados.recompensa_tipo = "desconto_percentual";
            dados.recompensa_valor = 20;
            dados.cor_hex = "#ec4899";
            dados.cor_secundaria = "#9d174d";
            dados.icone = "fas fa-birthday-cake";
            dados.texto_cartao = "Aniversário VIP Pet";
        }

        abrirModalConstrutor(dados);
    };
});

// Carregar Regras do Backend
function carregarRegrasModulares() {
    fetch("api_fidelidade.php?acao=listar_regras&instituicao_id=<?php echo $id_loja; ?>")
    .then(r => r.json())
    .then(res => {
        if (!res.success) {
            gridRegrasHub.innerHTML = `<div style="grid-column:1/-1;color:red;text-align:center;">Erro: ${res.message}</div>`;
            return;
        }

        regrasModularesCarregadas = res.regras || [];

        if (regrasModularesCarregadas.length === 0) {
            gridRegrasHub.innerHTML = `
                <div class="fid-empty-box" style="grid-column: 1 / -1; text-align: center; padding: 50px 20px; background: #ffffff; border-radius: 16px; border: 2px dashed #cbd5e1;">
                    <i class="fas fa-layer-group" style="font-size: 3rem; color: #94a3b8; margin-bottom: 15px;"></i>
                    <h3 style="color: #334155; margin-bottom: 6px;">Nenhuma regra personalizada ativa no momento</h3>
                    <p style="color: #64748b; max-width: 460px; margin: 0 auto 20px; font-size: 0.9rem;">
                        Clique em <strong>Criar Nova Regra</strong> ou escolha um dos <strong>Modelos Prontos</strong> acima para ativar seu primeiro cartão de fidelidade modular!
                    </p>
                    <button type="button" class="btn btn-primary" onclick="abrirModalConstrutor()" style="background:#0d9488;border-color:#0d9488;padding:10px 20px;border-radius:8px;font-weight:700;">
                        <i class="fas fa-plus"></i> Criar Primeiro Cartão
                    </button>
                </div>
            `;
            return;
        }

        let html = "";
        regrasModularesCarregadas.forEach(r => {
            const ativa = (parseInt(r.ativo) === 1);
            let mecDesc = "Cartão de Selos";
            if (r.tipo_mecanica === "pontos") mecDesc = "Pontuação por R$";
            else if (r.tipo_mecanica === "cashback") mecDesc = "Cashback";
            else if (r.tipo_mecanica === "compre_ganhe") mecDesc = "Compre & Ganhe";
            else if (r.tipo_mecanica === "desconto_direto") mecDesc = "Desconto Direto";

            let benefDesc = "";
            if (r.recompensa_tipo === "desconto_percentual") benefDesc = `${parseFloat(r.recompensa_valor)}% OFF`;
            else if (r.recompensa_tipo === "desconto_fixo") benefDesc = `R$ ${parseFloat(r.recompensa_valor).toFixed(2)} OFF`;
            else if (r.recompensa_tipo === "item_gratis") benefDesc = `Brinde / Serviço Grátis`;
            else if (r.recompensa_tipo === "cashback") benefDesc = `${parseFloat(r.recompensa_valor)}% Cashback`;
            else if (r.recompensa_tipo === "multiplicador_pontos") benefDesc = `${parseFloat(r.recompensa_valor)}x Pontos`;

            let condDesc = `A cada ${parseInt(r.condicao_valor)} compras`;
            if (r.condicao_tipo === "valor_minimo") condDesc = `Compras acima de R$ ${parseFloat(r.condicao_valor).toFixed(2)}`;
            else if (r.condicao_tipo === "dia_semana") condDesc = "Dias especiais da semana";
            else if (r.condicao_tipo === "aniversario") condDesc = "Mês de aniversário";
            else if (r.condicao_tipo === "sem_condicao") condDesc = "Sem valor mínimo";

            const polMap = {
                reiniciar_apos_resgate: "🔄 Reinicia após resgate",
                reiniciar_ao_concluir: "⚡ Auto-reinicia ao concluir",
                unica_vez: "1️⃣ Única vez por cliente",
                cooldown_dias: `⏳ Carência ${parseInt(r.cooldown_dias || 0)}d`,
                ilimitada_por_compra: "♾️ Recorrente/compra"
            };
            const polBadge = polMap[r.politica_reentrada || "reiniciar_apos_resgate"] || r.politica_reentrada;
            const exclusivBadge = parseInt(r.acumular_com_outras ?? 1) === 1 ? "Acumulável" : "Exclusiva";

            let rTiersArr = [];
            if (Array.isArray(r.tiers_permitidos)) rTiersArr = r.tiers_permitidos;
            else if (typeof r.tiers_permitidos === 'string' && r.tiers_permitidos.trim() !== '') {
                try { rTiersArr = JSON.parse(r.tiers_permitidos) || []; } catch (e) {}
            }
            const rPtsMin = parseInt(r.pontos_minimos || 0, 10) || 0;
            const badgeTravaTier = rTiersArr.length > 0
                ? `<span class="fid-badge-trava-tier" style="background:#f3e8ff; color:#6b21a8; border:1px solid #d8b4fe; padding:3px 8px; border-radius:12px; font-weight:700;"><i class="fas fa-crown"></i> Só ${crmEscapeHtml(rTiersArr.join(', '))}</span>`
                : '';
            const badgeTravaPts = rPtsMin > 0
                ? `<span class="fid-badge-trava-pts" style="background:#fef9c3; color:#854d0e; border:1px solid #fde047; padding:3px 8px; border-radius:12px; font-weight:700;"><i class="fas fa-star"></i> Mín. ${rPtsMin.toLocaleString('pt-BR')} pts</span>`
                : '';

            html += `
                <div class="widget-card fid-regra-card" style="background: #ffffff; border-radius: 16px; border: 1px solid ${ativa ? "#cbd5e1" : "#e2e8f0"}; opacity: ${ativa ? "1" : "0.75"}; box-shadow: 0 4px 16px rgba(0,0,0,0.04); display: flex; flex-direction: column;">
                    
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 14px;">
                        <span class="fid-regra-mec-pill" style="background: #f1f5f9; color: #475569; font-weight: 700; font-size: 0.75rem; padding: 4px 10px; border-radius: 20px;">
                            ${mecDesc} &bull; P${r.prioridade || 10}
                        </span>
                        
                        <label class="fid-regra-status ${ativa ? "is-ativa" : ""}" style="display: flex; align-items: center; gap: 6px; cursor: pointer; font-size: 0.8rem; font-weight: 600; color: ${ativa ? "#059669" : "#94a3b8"};">
                            <input type="checkbox" ${ativa ? "checked" : ""} onchange="alternarStatusRegra(${r.id})" style="width: 18px; height: 18px; cursor: pointer;">
                            ${ativa ? "Ativo" : "Pausado"}
                        </label>
                    </div>

                    <!-- Mini Cartão Estilizado -->
                    <div style="${crmMontarStyleBgCartao(r.cor_hex, r.cor_secundaria, r.imagem_fundo)} border-radius: 14px; padding: 14px; color: white; margin-bottom: 12px; box-shadow: 0 6px 14px rgba(0,0,0,0.15);">
                        <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 8px;">
                            <i class="${r.icone || "fas fa-paw"}" style="font-size: 1.1rem;"></i>
                            <strong style="font-size: 0.95rem;">${crmEscapeHtml(r.texto_cartao || r.nome_regra)}</strong>
                        </div>
                        <div style="font-size: 0.82rem; opacity: 0.95; display: flex; justify-content: space-between;">
                            <span>${condDesc}</span>
                            <span style="font-weight: 800; color: #fef08a;">${benefDesc}</span>
                        </div>
                    </div>

                    <!-- Badges de Reentrada & Empilhamento -->
                    <div style="display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 10px; font-size: 0.74rem;">
                        <span class="fid-regra-badge-pol" style="background: #f0fdfa; color: #0f766e; border: 1px solid #99f6e4; padding: 3px 8px; border-radius: 12px; font-weight: 600;">
                            ${polBadge}
                        </span>
                        <span class="fid-regra-badge-neutral" style="background: #f8fafc; color: #475569; border: 1px solid #cbd5e1; padding: 3px 8px; border-radius: 12px; font-weight: 600;">
                            ${exclusivBadge}
                        </span>
                        ${r.limite_ciclos_cliente ? `<span class="fid-regra-badge-ciclo" style="background:#eff6ff; color:#1d4ed8; padding:3px 8px; border-radius:12px; font-weight:600;">Máx ${r.limite_ciclos_cliente} ciclo(s)/cli</span>` : ''}
                        ${badgeTravaTier}
                        ${badgeTravaPts}
                    </div>

                    <!-- Dados e KPIs -->
                    <div class="fid-regra-meta" style="font-size: 0.85rem; color: #64748b; line-height: 1.5; margin-bottom: 14px; flex: 1;">
                        <div><strong>Alvo:</strong> ${r.categoria_alvo === "todos" ? "Todos os itens" : (r.categoria_alvo === "servicos" ? "Serviços" : (r.categoria_alvo === "produtos" ? "Produtos" : (r.item_alvo_nome || "Item específico")))}</div>
                        <div class="fid-regra-divider" style="display: flex; justify-content: space-between; margin-top: 6px; padding-top: 6px; border-top: 1px dashed #e2e8f0; font-size: 0.8rem;">
                            <span>👥 <strong>${r.total_participantes || 0}</strong> clientes</span>
                            <span>🏆 <strong>${r.total_ciclos || 0}</strong> ciclos &bull; 🌐 ${r.usos_globais_atuais || 0}${r.limite_usos_global ? '/' + r.limite_usos_global : ''}</span>
                        </div>
                    </div>

                    <!-- Ações -->
                    <div class="fid-regra-actions" style="display: flex; gap: 8px; border-top: 1px solid #f1f5f9; padding-top: 12px;">
                        <button type="button" class="btn btn-sm btn-secondary" onclick="editarRegraPorId(${r.id})" style="flex: 1; border-radius: 6px; font-weight: 600; font-size: 0.82rem;">
                            <i class="fas fa-edit"></i> Editar
                        </button>
                        <a href="cartao_cliente.php?loja_id=<?php echo $id_loja; ?>&regra_id=${r.id}" target="_blank" class="btn btn-sm fid-btn-cartao" style="background:#e0f2fe;color:#0369a1;border-radius:6px;font-weight:600;font-size:0.82rem;text-decoration:none;display:inline-flex;align-items:center;padding:6px 10px;">
                            <i class="fas fa-mobile-alt"></i> Cartão
                        </a>
                        <button type="button" class="btn btn-sm fid-btn-excluir" onclick="excluirRegra(${r.id})" style="background:#fee2e2;color:#dc2626;border:none;border-radius:6px;padding:6px 10px;cursor:pointer;">
                            <i class="fas fa-trash-alt"></i>
                        </button>
                    </div>

                </div>
            `;
        });

        gridRegrasHub.innerHTML = html;
    });
}

function alternarStatusRegra(id) {
    fetch("api_fidelidade.php", {
        method: "POST",
        headers: {"Content-Type": "application/x-www-form-urlencoded"},
        body: `acao=toggle_regra&id=${id}&instituicao_id=<?php echo $id_loja; ?>`
    })
    .then(r => r.json())
    .then(res => {
        carregarRegrasModulares();
    });
}

function editarRegraPorId(id) {
    const r = regrasModularesCarregadas.find(x => x.id == id);
    if (r) abrirModalConstrutor(r);
}

function excluirRegra(id) {
    if (!confirm("Tem certeza que deseja excluir esta regra de fidelidade? O progresso dos clientes vinculados a este cartão será resetado.")) return;
    
    fetch("api_fidelidade.php", {
        method: "POST",
        headers: {"Content-Type": "application/x-www-form-urlencoded"},
        body: `acao=excluir_regra&id=${id}&instituicao_id=<?php echo $id_loja; ?>`
    })
    .then(r => r.json())
    .then(res => {
        alert(res.message);
        carregarRegrasModulares();
    });
}

// Salvar Regra via AJAX
const formSalvarRegraMod = document.getElementById("form-salvar-regra-modular");
if (formSalvarRegraMod) {
    formSalvarRegraMod.addEventListener("submit", function(e) {
        e.preventDefault();
        const btn = document.getElementById("btn-submit-regra");
        const orig = btn ? btn.innerHTML : 'Salvar';
        if (btn) {
            btn.innerHTML = `<i class="fas fa-spinner fa-spin"></i> Gravando...`;
            btn.disabled = true;
        }

        const formData = new FormData(this);
        formData.append("acao", "salvar_regra");

        fetch("api_fidelidade.php", {
            method: "POST",
            body: formData
        })
        .then(r => r.json())
        .then(res => {
            alert(res.message);
            if (btn) {
                btn.innerHTML = orig;
                btn.disabled = false;
            }
            if (res.success) {
                fecharModalConstrutor();
                carregarRegrasModulares();
            }
        })
        .catch(err => {
            alert("Erro ao gravar regra modular.");
            if (btn) {
                btn.innerHTML = orig;
                btn.disabled = false;
            }
        });
    });
}

// Inicialização automática das regras modulares
carregarRegrasModulares();

// ══════════════════════════════════════════════════════════════════
// 8. EDITOR INTERATIVO DE 10+ NÍVEIS (TIERS) POR PONTUAÇÃO & ATIVAÇÃO
// ══════════════════════════════════════════════════════════════════
const CRM_TIERS_PADRAO_CATALOGO = <?php echo json_encode($tiersPadraoCatalogo, JSON_UNESCAPED_UNICODE); ?>;
let crmTiersEditorState = <?php echo json_encode($tiersTodos, JSON_UNESCAPED_UNICODE); ?>;

const CRM_TIER_ICONES_OPTS = [
    { val: 'fas fa-shield-alt', label: '🛡️ Escudo' },
    { val: 'fas fa-award', label: '🎖️ Insígnia' },
    { val: 'fas fa-medal', label: '🏅 Medalha' },
    { val: 'fas fa-crown', label: '👑 Coroa' },
    { val: 'fas fa-gem', label: '💎 Gema' },
    { val: 'fas fa-leaf', label: '🍃 Esmeralda' },
    { val: 'fas fa-star', label: '⭐ Estrela' },
    { val: 'fas fa-fire', label: '🔥 Fogo' },
    { val: 'fas fa-chess-queen', label: '♛ Diamante' },
    { val: 'fas fa-trophy', label: '🏆 Troféu' },
    { val: 'fas fa-paw', label: '🐾 Patinha' }
];

function formatarIntPtBr(v) {
    return new Intl.NumberFormat('pt-BR').format(Math.max(0, parseInt(v || 0, 10) || 0));
}

function renderTiersEditor() {
    const container = document.getElementById('lista-tiers-editor');
    if (!container) return;

    let html = '';
    crmTiersEditorState.forEach((t, idx) => {
        const ativo = Number(t.ativo) === 1;
        const cor = /^#[0-9a-fA-F]{6}$/.test(String(t.cor || '')) ? t.cor : '#0d9488';
        const icone = t.icone || 'fas fa-star';
        const pts = Math.max(0, parseInt(t.pontos_minimos ?? t.meta ?? 0, 10) || 0);
        const mult = parseFloat(t.multiplicador ?? 1.0) || 1.0;

        const iconeOptions = CRM_TIER_ICONES_OPTS.map(op =>
            `<option value="${op.val}" ${op.val === icone ? 'selected' : ''}>${op.label}</option>`
        ).join('');

        html += `
            <div class="fid-tier-editor-card ${ativo ? '' : 'is-inativo'}" data-tier-idx="${idx}" style="border-left-color: ${cor};">
                <div class="fid-tier-top-row">
                    <label class="fid-tier-switch-wrap" title="Ativar ou desativar este nível">
                        <span class="fid-tier-switch">
                            <input type="checkbox" class="js-tier-ativo" ${ativo ? 'checked' : ''} onchange="onTierFieldChange(${idx})">
                            <span class="fid-tier-slider"></span>
                        </span>
                        <span class="fid-tier-status-lbl" style="color: ${ativo ? '#10b981' : '#94a3b8'};">${ativo ? 'Ativo' : 'Inativo'}</span>
                    </label>

                    <span class="fid-tier-icon-chip js-tier-icon-chip" style="background: ${cor}22; color: ${cor}; border: 1px solid ${cor}55;">
                        <i class="${crmEscapeHtml(icone)}"></i>
                    </span>

                    <input type="text" class="fid-tier-inp js-tier-nome" value="${crmEscapeHtml(t.nome || '')}" placeholder="Nome do Nível" maxlength="50" style="flex: 1.2; min-width: 130px; font-weight: 800;" oninput="onTierFieldChange(${idx})">

                    <input type="color" class="js-tier-cor" value="${cor}" title="Cor do Nível" style="width: 34px; height: 32px; padding: 2px; border-radius: 7px; border: 1px solid #334a70; background: transparent; cursor: pointer;" oninput="onTierFieldChange(${idx})">

                    <select class="fid-tier-sel js-tier-icone" data-no-auto-select2="1" title="Ícone do Nível" style="width: 122px;" onchange="onTierFieldChange(${idx})">
                        ${iconeOptions}
                    </select>

                    <span class="fid-tier-faixa-hint js-tier-faixa-hint"></span>

                    <button type="button" onclick="removerTierEditor(${idx})" title="Remover este nível" class="btn btn-sm fid-btn-excluir" style="background: #fee2e2; color: #dc2626; border: none; border-radius: 7px; padding: 6px 9px; cursor: pointer;">
                        <i class="fas fa-trash-alt"></i>
                    </button>
                </div>

                <div class="fid-tier-grid-fields">
                    <div>
                        <label class="fid-tier-field-lbl"><i class="fas fa-star" style="color:#f59e0b;"></i> Pontos Mínimos (pts)</label>
                        <input type="number" min="0" step="10" class="fid-tier-inp js-tier-pts" value="${pts}" style="width: 100%; font-weight: 800;" oninput="onTierFieldChange(${idx})">
                    </div>
                    <div>
                        <label class="fid-tier-field-lbl"><i class="fas fa-bolt" style="color:#38bdf8;"></i> Multiplicador</label>
                        <input type="number" min="0.5" max="20" step="0.05" class="fid-tier-inp js-tier-mult" value="${mult.toFixed(2)}" style="width: 100%;" oninput="onTierFieldChange(${idx})">
                    </div>
                    <div>
                        <label class="fid-tier-field-lbl"><i class="fas fa-gift" style="color:#10b981;"></i> Benefícios do Nível</label>
                        <input type="text" class="fid-tier-inp js-tier-beneficio" value="${crmEscapeHtml(t.beneficio || '')}" placeholder="Ex: 1.5x pontos + brinde surpresa + fila prioritária..." maxlength="260" style="width: 100%;" oninput="onTierFieldChange(${idx})">
                    </div>
                </div>
            </div>
        `;
    });

    container.innerHTML = html;
    atualizarResumoFaixasTiers();
}

function onTierFieldChange(idx) {
    const card = document.querySelector(`#lista-tiers-editor .fid-tier-editor-card[data-tier-idx="${idx}"]`);
    if (!card || !crmTiersEditorState[idx]) return;

    const ativo = !!card.querySelector('.js-tier-ativo')?.checked;
    const nome = (card.querySelector('.js-tier-nome')?.value || '').trim();
    const cor = card.querySelector('.js-tier-cor')?.value || '#0d9488';
    const icone = card.querySelector('.js-tier-icone')?.value || 'fas fa-star';
    const pts = Math.max(0, parseInt(card.querySelector('.js-tier-pts')?.value || '0', 10) || 0);
    const mult = Math.max(0.5, parseFloat(card.querySelector('.js-tier-mult')?.value || '1') || 1.0);
    const beneficio = (card.querySelector('.js-tier-beneficio')?.value || '').trim();

    crmTiersEditorState[idx] = {
        ...crmTiersEditorState[idx],
        nome,
        cor,
        icone,
        pontos_minimos: pts,
        meta: pts,
        multiplicador: mult,
        beneficio,
        ativo: ativo ? 1 : 0
    };

    card.classList.toggle('is-inativo', !ativo);
    card.style.borderLeftColor = cor;
    const stLbl = card.querySelector('.fid-tier-status-lbl');
    if (stLbl) {
        stLbl.textContent = ativo ? 'Ativo' : 'Inativo';
        stLbl.style.color = ativo ? '#10b981' : '#94a3b8';
    }
    const chip = card.querySelector('.js-tier-icon-chip');
    if (chip) {
        chip.style.background = `${cor}22`;
        chip.style.color = cor;
        chip.style.borderColor = `${cor}55`;
        chip.innerHTML = `<i class="${crmEscapeHtml(icone)}"></i>`;
    }

    atualizarResumoFaixasTiers();
}

function atualizarResumoFaixasTiers() {
    const ativosOrdenados = crmTiersEditorState
        .map((t, idx) => ({ ...t, _idx: idx }))
        .filter(t => Number(t.ativo) === 1 && (t.nome || '').trim() !== '')
        .sort((a, b) => (parseInt(a.pontos_minimos || 0, 10) - parseInt(b.pontos_minimos || 0, 10)));

    const total = crmTiersEditorState.length;
    const qtdAtivos = ativosOrdenados.length;
    const contEl = document.getElementById('tiers-ativos-contador');
    if (contEl) {
        contEl.innerHTML = `<i class="fas fa-check-circle"></i> ${qtdAtivos} de ${total} níveis ativos`;
    }

    // Atualiza faixa calculada em cada card
    const faixasPorIdx = {};
    ativosOrdenados.forEach((t, pos) => {
        const minP = parseInt(t.pontos_minimos || 0, 10);
        const prox = ativosOrdenados[pos + 1];
        if (prox) {
            const maxP = Math.max(minP, parseInt(prox.pontos_minimos || 0, 10) - 1);
            faixasPorIdx[t._idx] = `Faixa: ${formatarIntPtBr(minP)} a ${formatarIntPtBr(maxP)} pts`;
        } else {
            faixasPorIdx[t._idx] = `A partir de ${formatarIntPtBr(minP)} pts`;
        }
    });

    document.querySelectorAll('#lista-tiers-editor .fid-tier-editor-card').forEach(card => {
        const idx = parseInt(card.getAttribute('data-tier-idx') || '-1', 10);
        const hintEl = card.querySelector('.js-tier-faixa-hint');
        if (!hintEl) return;
        if (faixasPorIdx[idx]) {
            hintEl.textContent = faixasPorIdx[idx];
            hintEl.style.opacity = '1';
        } else {
            hintEl.textContent = 'Desativado';
            hintEl.style.opacity = '0.55';
        }
    });

    // Atualiza escada visual de níveis ativos
    const escadaEl = document.getElementById('tiers-escada-preview');
    if (escadaEl) {
        if (ativosOrdenados.length === 0) {
            escadaEl.innerHTML = `<span style="color:#ef4444;font-weight:700;"><i class="fas fa-exclamation-triangle"></i> Ative pelo menos 1 nível para salvar.</span>`;
        } else {
            escadaEl.innerHTML = `<strong style="margin-right:4px;opacity:0.8;">Escada Ativa:</strong> ` + ativosOrdenados.map((t, i) => {
                const c = /^#[0-9a-fA-F]{6}$/.test(String(t.cor || '')) ? t.cor : '#0d9488';
                const seta = (i < ativosOrdenados.length - 1) ? `<i class="fas fa-chevron-right" style="opacity:0.45;font-size:0.65rem;"></i>` : '';
                return `<span style="display:inline-flex;align-items:center;gap:5px;padding:3px 9px;border-radius:999px;background:${c}22;color:${c};border:1px solid ${c}55;font-weight:700;"><i class="${crmEscapeHtml(t.icone || 'fas fa-star')}"></i> ${crmEscapeHtml(t.nome)} <small style="opacity:0.9;">(${formatarIntPtBr(t.pontos_minimos)} pts)</small></span>${seta}`;
            }).join('');
        }
    }
}

function adicionarNovoTierEditor() {
    const maiorPts = crmTiersEditorState.reduce((mx, t) => Math.max(mx, parseInt(t.pontos_minimos || 0, 10) || 0), 0);
    crmTiersEditorState.push({
        slug: 'nivel_' + (crmTiersEditorState.length + 1),
        nome: 'Novo Nível ' + (crmTiersEditorState.length + 1),
        pontos_minimos: maiorPts + 5000,
        meta: maiorPts + 5000,
        ativo: 1,
        cor: '#14b8a6',
        icone: 'fas fa-star',
        multiplicador: 2.0,
        beneficio: 'Benefícios VIP personalizados para este nível.'
    });
    renderTiersEditor();
    const listEl = document.getElementById('lista-tiers-editor');
    if (listEl) listEl.scrollTop = listEl.scrollHeight;
}

function ativarTodosTiersEditor(estado) {
    crmTiersEditorState = crmTiersEditorState.map(t => ({ ...t, ativo: estado ? 1 : 0 }));
    renderTiersEditor();
}

function restaurarTiersPadraoEditor() {
    if (!confirm('Restaurar os 10 níveis padrão (Bronze até Black Elite) com as pontuações sugeridas? Você poderá ajustar antes de salvar.')) return;
    crmTiersEditorState = CRM_TIERS_PADRAO_CATALOGO.map(t => ({ ...t }));
    renderTiersEditor();
}

function removerTierEditor(idx) {
    const t = crmTiersEditorState[idx];
    if (!t) return;
    if (crmTiersEditorState.length <= 1) {
        alert('É necessário manter pelo menos 1 nível cadastrado.');
        return;
    }
    if (!confirm(`Remover o nível "${t.nome || 'Sem nome'}" da lista? (A alteração só é aplicada ao clicar em Salvar Níveis).`)) return;
    crmTiersEditorState.splice(idx, 1);
    renderTiersEditor();
}

function sincronizarTiersNosModais(tiersAtivos) {
    const boxRegra = document.getElementById('box-regra-tiers-permitidos');
    if (boxRegra && Array.isArray(tiersAtivos)) {
        const marcadosRegra = new Set(Array.from(boxRegra.querySelectorAll('.regra-tier-chk:checked')).map(c => c.value.toLowerCase()));
        boxRegra.innerHTML = tiersAtivos.map(t => {
            const nm = String(t.nome || '').trim();
            if (!nm) return '';
            const pts = parseInt(t.pontos_minimos ?? t.meta ?? 0, 10) || 0;
            const chk = marcadosRegra.has(nm.toLowerCase()) ? 'checked' : '';
            return `<label class="fid-tier-pill-opt" style="display: inline-flex; align-items: center; gap: 6px; padding: 6px 11px; border-radius: 999px; background: #ffffff; border: 1.5px solid #c4b5fd; color: #1e293b; font-size: 0.78rem; font-weight: 700; cursor: pointer;">
                <input type="checkbox" name="tiers_permitidos[]" class="regra-tier-chk" value="${crmEscapeHtml(nm)}" ${chk}>
                <span>${crmEscapeHtml(nm)}</span>
                <small style="color: #64748b; font-weight: 600;">(≥ ${formatarIntPtBr(pts)} pts)</small>
            </label>`;
        }).join('');
    }

    const boxPromo = document.getElementById('box-promo-tiers-permitidos');
    if (boxPromo && Array.isArray(tiersAtivos)) {
        const marcadosPromo = new Set(Array.from(boxPromo.querySelectorAll('.promo-tier-chk:checked')).map(c => c.value.toLowerCase()));
        boxPromo.innerHTML = tiersAtivos.map(t => {
            const nm = String(t.nome || '').trim();
            if (!nm) return '';
            const chk = marcadosPromo.has(nm.toLowerCase()) ? 'checked' : '';
            return `<label class="fid-tier-pill-opt" style="display: inline-flex; align-items: center; gap: 5px; padding: 5px 10px; border-radius: 999px; background: #ffffff; border: 1.5px solid #c4b5fd; color: #1e293b; font-size: 0.77rem; font-weight: 700; cursor: pointer;">
                <input type="checkbox" name="tiers_permitidos[]" class="promo-tier-chk" value="${crmEscapeHtml(nm)}" ${chk}>
                <span>${crmEscapeHtml(nm)}</span>
            </label>`;
        }).join('');
    }
}

function mostrarFeedbackTiers(ok, msg) {
    const fb = document.getElementById('tiers-save-feedback');
    if (!fb) return;
    const isDark = document.documentElement.classList.contains('dark-theme');
    fb.style.display = 'block';
    fb.style.background = ok ? 'rgba(16, 185, 129, 0.16)' : 'rgba(239, 68, 68, 0.16)';
    fb.style.color = ok ? (isDark ? '#34d399' : '#047857') : (isDark ? '#fca5a5' : '#dc2626');
    fb.style.border = ok ? '1px solid rgba(16, 185, 129, 0.4)' : '1px solid rgba(239, 68, 68, 0.4)';
    fb.innerHTML = (ok ? '<i class="fas fa-check-circle"></i> ' : '<i class="fas fa-exclamation-triangle"></i> ') + crmEscapeHtml(msg);
}

function salvarTiersConfig() {
    const validos = crmTiersEditorState.filter(t => (t.nome || '').trim() !== '');
    const ativos = validos.filter(t => Number(t.ativo) === 1);
    if (ativos.length === 0) {
        mostrarFeedbackTiers(false, 'Ative pelo menos 1 nível com nome preenchido antes de salvar.');
        return;
    }

    const recalcular = !!document.getElementById('chk-recalcular-tiers-clientes')?.checked;
    const btn = document.getElementById('btn-salvar-tiers');
    const orig = btn ? btn.innerHTML : '';
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Salvando níveis...';
    }

    fetch('api_fidelidade.php?acao=salvar_tiers_config', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            instituicao_id: <?php echo (int)$id_loja; ?>,
            tiers: validos,
            recalcular_clientes: recalcular ? 1 : 0
        })
    })
    .then(r => r.json())
    .then(res => {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = orig;
        }
        if (!res.success) {
            mostrarFeedbackTiers(false, res.message || 'Erro ao salvar os níveis.');
            return;
        }
        if (Array.isArray(res.tiers)) {
            crmTiersEditorState = res.tiers;
            renderTiersEditor();
        }
        if (Array.isArray(res.tiers_ativos)) {
            sincronizarTiersNosModais(res.tiers_ativos);
        }
        mostrarFeedbackTiers(true, res.message);
    })
    .catch(() => {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = orig;
        }
        mostrarFeedbackTiers(false, 'Erro de comunicação ao salvar os níveis.');
    });
}

renderTiersEditor();

</script>

<?php include 'includes/_footer.php'; ?>
