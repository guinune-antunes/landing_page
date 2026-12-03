<?php
require 'conexao.php';
require_once __DIR__ . '/includes/unidades.php';
require_once __DIR__ . '/includes/motor_fidelidade.php';

$cliente_id = intval($_GET['cliente_id'] ?? 0);
$loja_id = intval($_GET['loja_id'] ?? 0);
$regra_id = intval($_GET['regra_id'] ?? 0);

// Se não passou loja, tenta achar pela associação do cliente ou pega a primeira
if ($loja_id <= 0 && $cliente_id > 0) {
    $stL = $pdo->prepare("SELECT instituicao_id FROM clientes WHERE id = ?");
    $stL->execute([$cliente_id]);
    $loja_id = (int)$stL->fetchColumn();
}
if ($loja_id <= 0) {
    $loja_id = (int)$pdo->query("SELECT id FROM instituicoes ORDER BY id ASC LIMIT 1")->fetchColumn() ?: 1;
}

$loja_fid_id = obterInstituicaoFidelidade($pdo, $loja_id);

// Busca a loja
$stLoja = $pdo->prepare("SELECT * FROM instituicoes WHERE id = ?");
$stLoja->execute([$loja_id]);
$loja = $stLoja->fetch(PDO::FETCH_ASSOC) ?: ['nome_fantasia' => 'Pet Shop', 'cnpj' => ''];

// Busca configuração da fidelidade
$stCfg = $pdo->prepare("SELECT * FROM fidelidade_config WHERE instituicao_id = ?");
$stCfg->execute([$loja_fid_id]);
$cfg = $stCfg->fetch(PDO::FETCH_ASSOC);

if (!$cfg) {
    $cfg = [
        'tipo_programa' => 'selos',
        'compras_para_recompensa' => 10,
        'recompensa_tipo' => 'desconto_percentual',
        'recompensa_valor' => 15,
        'cor_cartao_hex' => '#1abc9c',
        'cor_cartao_secundaria' => '#2c3e50',
        'estilo_cartao' => 'modern_gradient',
        'texto_cartao' => 'Cartão Fidelidade Pet VIP',
        'logo_cartao' => null
    ];
}

// Busca dados do cliente ou cria fictício para preview
$cliente = null;
$fid = ['selos_atuais' => 4, 'ciclos_completados' => 1, 'pontos_acumulados' => 120, 'saldo_cashback' => 0.00, 'tier_atual' => 'Prata'];
$regrasCliente = [];

if ($cliente_id > 0) {
    $ids_clientes = obterInstituicoesClientes($pdo, $loja_id);
    $in_cli = implode(',', array_fill(0, count($ids_clientes), '?'));

    $stCli = $pdo->prepare("SELECT * FROM clientes WHERE id = ? AND instituicao_id IN ($in_cli)");
    $stCli->execute([$cliente_id, ...$ids_clientes]);
    $cliente = $stCli->fetch(PDO::FETCH_ASSOC);

    if ($cliente) {
        $stFid = $pdo->prepare("SELECT * FROM cliente_fidelidade WHERE cliente_id = ? AND instituicao_id = ?");
        $stFid->execute([$cliente_id, $loja_fid_id]);
        $fidReal = $stFid->fetch(PDO::FETCH_ASSOC);
        if ($fidReal) {
            $fid = $fidReal;
        } else {
            $fid = ['selos_atuais' => 0, 'ciclos_completados' => 0, 'pontos_acumulados' => 0, 'saldo_cashback' => 0.00, 'tier_atual' => 'Bronze'];
        }

        // Busca todas as regras modulares ativas da loja com progresso real deste cliente
        $stMod = $pdo->prepare("SELECT r.*, cpr.progresso_atual, cpr.ciclos_completados, cpr.recompensa_disponivel,
                                       cpr.ultimo_resgate_em, cpr.bloqueado_reentrada
                                FROM fidelidade_regras r
                                LEFT JOIN cliente_progresso_regras cpr ON cpr.regra_id = r.id AND cpr.cliente_id = ?
                                WHERE r.instituicao_id = ? AND r.ativo = 1
                                ORDER BY r.prioridade ASC, r.id DESC");
        crmGarantirColunasTravasElegibilidade($pdo);
        $stMod->execute([$cliente_id, $loja_fid_id]);
        $agoraTs = time();
        foreach ($stMod->fetchAll(PDO::FETCH_ASSOC) as $rm) {
            $progRow = ($rm['progresso_atual'] !== null || $rm['ciclos_completados'] !== null) ? $rm : null;
            $statusReentrada = crmAvaliarPoliticaReentradaRegra($rm, $progRow, $agoraTs);
            $travaCartao = crmAvaliarTravaNivelEPontos($rm, $fid, $cliente_id);
            if (!$travaCartao['elegivel']) {
                $statusReentrada['pode_participar'] = false;
                $statusReentrada['status_codigo'] = 'bloqueado_elegibilidade';
                $statusReentrada['status_label'] = 'Exclusiva (' . $travaCartao['resumo_trava'] . ')';
                $statusReentrada['motivo_bloqueio'] = $travaCartao['motivo_bloqueio'];
                $rm['recompensa_disponivel'] = 0;
            }
            $rm['_status'] = $statusReentrada;
            $rm['_trava'] = $travaCartao;
            $regrasCliente[] = $rm;
        }
    }
}

if (!$cliente) {
    $cliente = [
        'id' => 1,
        'nome_completo' => 'Mariana Lima (Exemplo)',
        'telefone' => '(41) 98765-4321',
        'cpf' => '123.456.789-00'
    ];

    // Em modo preview/demonstração, exibe as regras modulares ativas da loja
    $stModDemo = $pdo->prepare("SELECT * FROM fidelidade_regras WHERE instituicao_id = ? AND ativo = 1 ORDER BY prioridade ASC, id DESC");
    $stModDemo->execute([$loja_fid_id]);
    foreach ($stModDemo->fetchAll(PDO::FETCH_ASSOC) as $rm) {
        $metaDemo = ($rm['condicao_tipo'] === 'quantidade_compras') ? max(1, (int)$rm['condicao_valor']) : 0;
        $rm['progresso_atual'] = $metaDemo > 0 ? min(3, $metaDemo) : 0;
        $rm['ciclos_completados'] = 1;
        $rm['_status'] = ['status_label' => 'Disponível no próximo atendimento', 'motivo_bloqueio' => null];
        $regrasCliente[] = $rm;
    }
}

// Regra em foco quando o cartão é aberto a partir de uma regra específica (&regra_id=...)
$regraFoco = null;
if ($regra_id > 0) {
    foreach ($regrasCliente as $rm) {
        if ((int)$rm['id'] === $regra_id) {
            $regraFoco = $rm;
            break;
        }
    }
    if (!$regraFoco) {
        $stFoco = $pdo->prepare("SELECT * FROM fidelidade_regras WHERE id = ? AND instituicao_id = ?");
        $stFoco->execute([$regra_id, $loja_fid_id]);
        $rfRow = $stFoco->fetch(PDO::FETCH_ASSOC);
        if ($rfRow) {
            $rfRow['progresso_atual'] = ($rfRow['condicao_tipo'] === 'quantidade_compras') ? min(3, max(1, (int)$rfRow['condicao_valor'])) : 0;
            $rfRow['ciclos_completados'] = 0;
            $regraFoco = $rfRow;
        }
    }
}

function crmFormatarTextoRecompensaPhp(array $row): string {
    $tipo = $row['recompensa_tipo'] ?? '';
    $val = (float)($row['recompensa_valor'] ?? 0);
    $fmtVal = rtrim(rtrim(number_format($val, 2, ',', ''), '0'), ',');
    if ($tipo === 'desconto_percentual') {
        return "{$fmtVal}% de desconto";
    }
    if ($tipo === 'desconto_fixo') {
        return 'R$ ' . number_format($val, 2, ',', '.') . ' de desconto';
    }
    if ($tipo === 'cashback') {
        return "{$fmtVal}% de cashback";
    }
    if ($tipo === 'multiplicador_pontos') {
        return "{$fmtVal}x pontos";
    }
    return 'Item / Serviço Grátis';
}

function crmEstiloBgCartaoPhp(?string $corPrimaria, ?string $corSecundaria, ?string $imagemFundo): string {
    $c1 = htmlspecialchars($corPrimaria ?: '#0d9488', ENT_QUOTES, 'UTF-8');
    $c2 = htmlspecialchars($corSecundaria ?: '#115e59', ENT_QUOTES, 'UTF-8');
    if (!empty($imagemFundo)) {
        $safeUrl = str_replace(['"', "'", '\\', "\r", "\n", '(', ')'], '', trim($imagemFundo));
        $escapedUrl = htmlspecialchars($safeUrl, ENT_QUOTES, 'UTF-8');
        return "background-color: {$c2}; background-image: linear-gradient(135deg, rgba(15, 23, 42, 0.56), rgba(15, 23, 42, 0.72)), url('{$escapedUrl}'); background-size: cover; background-position: center; background-repeat: no-repeat; text-shadow: 0 1px 3px rgba(0,0,0,0.45);";
    }
    return "background: linear-gradient(135deg, {$c2} 0%, {$c1} 100%);";
}

$cardCorPrimaria = $regraFoco['cor_hex'] ?? ($cfg['cor_cartao_hex'] ?? '#1abc9c');
$cardCorSecundaria = $regraFoco['cor_secundaria'] ?? ($cfg['cor_cartao_secundaria'] ?? '#2c3e50');
$cardBgImagem = !empty($regraFoco) ? ($regraFoco['imagem_fundo'] ?? null) : ($cfg['imagem_fundo'] ?? null);
$cardTituloTexto = $regraFoco ? ($regraFoco['texto_cartao'] ?: $regraFoco['nome_regra']) : ($cfg['texto_cartao'] ?? 'Cartão Fidelidade Pet VIP');
$cardIcone = $regraFoco['icone'] ?? 'fas fa-paw';

if ($regraFoco) {
    $totalSelos = ($regraFoco['condicao_tipo'] === 'quantidade_compras') ? max(2, (int)$regraFoco['condicao_valor']) : 1;
    $selosAtuais = (int)($regraFoco['progresso_atual'] ?? 0);
} else {
    $totalSelos = max(2, (int)($cfg['compras_para_recompensa'] ?? 10));
    $selosAtuais = (int)($fid['selos_atuais'] ?? 0);
}
$percentualProgresso = min(100, round(($selosAtuais / max(1, $totalSelos)) * 100));

// Busca promoções ativas da loja + verifica se o cliente já usou
$stPromos = $pdo->prepare("SELECT p.*,
                          (SELECT COUNT(*) FROM promocao_usos pu WHERE pu.promocao_id = p.id AND pu.cliente_id = ?) as usos_cliente,
                          (SELECT MAX(pu.data_uso) FROM promocao_usos pu WHERE pu.promocao_id = p.id AND pu.cliente_id = ?) as ultimo_uso_cliente
                          FROM promocoes p
                          WHERE p.instituicao_id = ? AND p.ativo = 1 AND p.data_fim >= NOW()
                          ORDER BY p.id DESC LIMIT 6");
$stPromos->execute([$cliente_id, $cliente_id, $loja_id]);
$promos = $stPromos->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($cardTituloTexto); ?> - <?php echo htmlspecialchars($loja['nome_fantasia']); ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
    <style>
        :root {
            --primary: <?php echo htmlspecialchars($cardCorPrimaria); ?>;
            --secondary: <?php echo htmlspecialchars($cardCorSecundaria); ?>;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: 'Poppins', sans-serif; }
        body {
            background: linear-gradient(135deg, #1e293b 0%, #0f172a 100%);
            min-height: 100vh;
            display: flex;
            justify-content: center;
            align-items: flex-start;
            padding: 25px 15px;
            color: #333;
        }
        .pass-wrapper {
            width: 100%;
            max-width: 440px;
            display: flex;
            flex-direction: column;
            gap: 20px;
        }

        /* ── CARTÃO FIDELIDADE VIRTUAL ── */
        .vip-card {
            background: linear-gradient(135deg, var(--secondary) 0%, var(--primary) 100%);
            border-radius: 24px;
            padding: 26px 24px;
            color: #ffffff;
            box-shadow: 0 20px 40px rgba(0,0,0,0.35), 0 0 0 1px rgba(255,255,255,0.15) inset;
            position: relative;
            overflow: hidden;
            transition: transform 0.3s ease;
        }
        .vip-card > * {
            position: relative;
            z-index: 1;
        }
        .rule-visual-card {
            border-radius: 16px;
            padding: 14px 16px;
            color: #ffffff;
            margin-bottom: 10px;
            box-shadow: 0 8px 18px rgba(15, 23, 42, 0.16);
            position: relative;
            overflow: hidden;
        }
        .rule-visual-card:last-child {
            margin-bottom: 0;
        }
        .vip-card:hover {
            transform: translateY(-4px);
        }
        .vip-card::after {
            content: '';
            position: absolute;
            top: -50%;
            right: -30%;
            width: 300px;
            height: 300px;
            background: radial-gradient(circle, rgba(255,255,255,0.15) 0%, rgba(255,255,255,0) 70%);
            border-radius: 50%;
            pointer-events: none;
        }

        .card-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
        }
        .store-badge {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .store-logo-circle {
            width: 44px;
            height: 44px;
            background: rgba(255,255,255,0.2);
            backdrop-filter: blur(8px);
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.3rem;
            color: #fff;
            overflow: hidden;
        }
        .store-logo-circle img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }
        .store-info h3 {
            font-size: 1rem;
            font-weight: 700;
            line-height: 1.2;
        }
        .store-info small {
            font-size: 0.75rem;
            opacity: 0.85;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        .tier-tag {
            background: rgba(255,255,255,0.25);
            backdrop-filter: blur(10px);
            padding: 6px 14px;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: 700;
            display: flex;
            align-items: center;
            gap: 6px;
            border: 1px solid rgba(255,255,255,0.3);
        }

        /* ── GRID DE SELOS DE COMPRA ── */
        .stamps-section {
            background: rgba(0,0,0,0.18);
            backdrop-filter: blur(12px);
            border-radius: 18px;
            padding: 18px 14px;
            margin-bottom: 20px;
            border: 1px solid rgba(255,255,255,0.1);
        }
        .stamps-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-size: 0.82rem;
            margin-bottom: 12px;
            font-weight: 600;
        }
        .stamps-grid {
            display: grid;
            grid-template-columns: repeat(5, 1fr);
            gap: 10px;
            justify-items: center;
        }
        .stamp-slot {
            width: 52px;
            height: 52px;
            border-radius: 50%;
            background: rgba(255,255,255,0.15);
            border: 2px dashed rgba(255,255,255,0.4);
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            font-size: 0.75rem;
            font-weight: 700;
            color: rgba(255,255,255,0.7);
            position: relative;
            transition: all 0.3s;
        }
        .stamp-slot.stamped {
            background: #ffffff;
            border: 2px solid #f1c40f;
            color: #d35400;
            box-shadow: 0 4px 12px rgba(241, 196, 15, 0.4);
            animation: popIn 0.4s cubic-bezier(0.175, 0.885, 0.32, 1.275);
        }
        .stamp-slot.stamped i {
            font-size: 1.2rem;
            color: #e67e22;
        }
        .stamp-slot.reward-slot {
            border-color: #f1c40f;
            background: rgba(241, 196, 15, 0.25);
            color: #f1c40f;
        }
        .stamp-slot.reward-slot.stamped {
            background: linear-gradient(135deg, #f39c12, #f1c40f);
            color: #fff;
            border-color: #fff;
        }
        .stamp-slot.reward-slot.stamped i {
            color: #fff;
        }
        @keyframes popIn {
            0% { transform: scale(0.6); opacity: 0; }
            100% { transform: scale(1); opacity: 1; }
        }

        .reward-alert-box {
            background: #2ecc71;
            color: white;
            padding: 10px 14px;
            border-radius: 12px;
            margin-top: 12px;
            text-align: center;
            font-size: 0.85rem;
            font-weight: 700;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            animation: pulse 1.8s infinite;
        }
        @keyframes pulse {
            0%, 100% { transform: scale(1); }
            50% { transform: scale(1.02); }
        }

        .card-bottom {
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
            margin-top: 15px;
        }
        .client-meta small {
            font-size: 0.7rem;
            opacity: 0.8;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            display: block;
        }
        .client-meta strong {
            font-size: 1rem;
            font-weight: 600;
        }
        .card-qr-box {
            background: white;
            padding: 6px;
            border-radius: 10px;
            box-shadow: 0 4px 10px rgba(0,0,0,0.2);
        }
        #qrcode img, #qrcode canvas {
            display: block;
            width: 65px;
            height: 65px;
        }

        /* ── SEÇÃO DE AUTENTICAÇÃO NO BALCÃO ── */
        .auth-card {
            background: #ffffff;
            border-radius: 20px;
            padding: 22px;
            box-shadow: 0 10px 30px rgba(0,0,0,0.15);
            text-align: center;
        }
        .auth-card h4 {
            font-size: 1.05rem;
            margin-bottom: 8px;
            color: #1e293b;
        }
        .auth-card p {
            font-size: 0.85rem;
            color: #64748b;
            margin-bottom: 16px;
        }
        .barcode-strip {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 16px 12px;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 8px;
        }
        .barcode-lines {
            font-family: 'Courier New', monospace;
            letter-spacing: 5px;
            font-size: 1.8rem;
            font-weight: 900;
            color: #0f172a;
            user-select: none;
            background: repeating-linear-gradient(90deg, #111 0, #111 2px, transparent 2px, transparent 4px, #111 4px, #111 7px, transparent 7px, transparent 9px);
            height: 48px;
            width: 80%;
            border-radius: 4px;
        }
        .barcode-number {
            font-size: 0.85rem;
            font-weight: 700;
            color: #475569;
            letter-spacing: 2px;
        }

        /* ── PROMOÇÕES DA LOJA ── */
        .promos-card {
            background: #ffffff;
            border-radius: 20px;
            padding: 22px;
            box-shadow: 0 10px 30px rgba(0,0,0,0.15);
        }
        .promos-card h4 {
            font-size: 1.05rem;
            margin-bottom: 15px;
            color: #1e293b;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .promo-item {
            display: flex;
            gap: 14px;
            padding: 12px 0;
            border-bottom: 1px solid #f1f5f9;
            align-items: center;
        }
        .promo-item:last-child { border-bottom: none; }
        .promo-thumb {
            width: 60px;
            height: 60px;
            border-radius: 12px;
            background: #f1f5f9;
            object-fit: cover;
            flex-shrink: 0;
        }
        .promo-details h5 {
            font-size: 0.9rem;
            font-weight: 600;
            color: #1e293b;
            line-height: 1.3;
        }
        .promo-pricing {
            display: flex;
            align-items: center;
            gap: 8px;
            margin-top: 4px;
        }
        .old-price {
            text-decoration: line-through;
            font-size: 0.8rem;
            color: #94a3b8;
        }
        .new-price {
            font-size: 0.95rem;
            font-weight: 700;
            color: #e11d48;
        }
        .discount-tag {
            background: #ffe4e6;
            color: #e11d48;
            font-size: 0.75rem;
            font-weight: 700;
            padding: 2px 7px;
            border-radius: 6px;
        }

        .back-nav {
            text-align: center;
            margin-top: 10px;
        }
        .back-nav a {
            color: #94a3b8;
            font-size: 0.85rem;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .back-nav a:hover { color: #f8fafc; }
    </style>
</head>
<body>

<div class="pass-wrapper">

    <!-- 1. CARTÃO VIP VIRTUAL -->
    <div class="vip-card" style="<?php echo crmEstiloBgCartaoPhp($cardCorPrimaria, $cardCorSecundaria, $cardBgImagem); ?>">
        <div class="card-top">
            <div class="store-badge">
                <div class="store-logo-circle">
                    <?php if (!empty($cfg['logo_cartao'])): ?>
                        <img src="<?php echo htmlspecialchars($cfg['logo_cartao']); ?>" alt="Logo">
                    <?php else: ?>
                        <i class="<?php echo htmlspecialchars($cardIcone); ?>"></i>
                    <?php endif; ?>
                </div>
                <div class="store-info">
                    <h3><?php echo htmlspecialchars($loja['nome_fantasia']); ?></h3>
                    <small><?php echo htmlspecialchars($cardTituloTexto); ?></small>
                </div>
            </div>
            <div class="tier-tag">
                <i class="fas fa-crown" style="color: #f1c40f;"></i>
                <span><?php echo htmlspecialchars($fid['tier_atual'] ?? 'Bronze'); ?></span>
            </div>
        </div>

        <!-- STAMPS CONTAINER -->
        <div class="stamps-section">
            <div class="stamps-header">
                <span><i class="fas fa-stamp"></i> Progresso de Compras</span>
                <span><strong><?php echo $selosAtuais; ?></strong> / <?php echo $totalSelos; ?> Selos</span>
            </div>

            <div class="stamps-grid">
                <?php for ($s = 1; $s <= $totalSelos; $s++): 
                    $preenchido = ($s <= $selosAtuais);
                    $ehUltimo = ($s === $totalSelos);
                ?>
                    <div class="stamp-slot <?php echo $preenchido ? 'stamped' : ''; ?> <?php echo $ehUltimo ? 'reward-slot' : ''; ?>">
                        <?php if ($preenchido): ?>
                            <?php if ($ehUltimo): ?>
                                <i class="fas fa-gift"></i>
                            <?php else: ?>
                                <i class="fas fa-paw"></i>
                            <?php endif; ?>
                        <?php else: ?>
                            <?php if ($ehUltimo): ?>
                                <i class="fas fa-gift" style="opacity: 0.4;"></i>
                            <?php else: ?>
                                <span><?php echo $s; ?></span>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                <?php endfor; ?>
            </div>

            <?php if ($selosAtuais >= $totalSelos): ?>
                <div class="reward-alert-box">
                    <i class="fas fa-check-circle"></i>
                    <span>RECOMPENSA DISPONÍVEL! Resgate no próximo atendimento.</span>
                </div>
            <?php else: ?>
                <?php $cardRecompensaTexto = $regraFoco ? crmFormatarTextoRecompensaPhp($regraFoco) : crmFormatarTextoRecompensaPhp($cfg); ?>
                <div style="font-size: 0.78rem; opacity: 0.9; text-align: center; margin-top: 10px;">
                    Faltam <strong><?php echo ($totalSelos - $selosAtuais); ?> compras</strong> para desbloquear <?php echo htmlspecialchars($cardRecompensaTexto); ?>!
                </div>
            <?php endif; ?>
        </div>

        <div class="card-bottom">
            <div class="client-meta">
                <small>Titular do Cartão</small>
                <strong><?php echo htmlspecialchars($cliente['nome_completo']); ?></strong>
                <div style="font-size: 0.75rem; opacity: 0.9; margin-top: 3px;">
                    <?php if (!empty($fid['pontos_acumulados'])): ?>
                        <span>⭐ <?php echo (int)$fid['pontos_acumulados']; ?> pts</span> &bull;
                    <?php endif; ?>
                    <?php if (!empty($fid['saldo_cashback']) && (float)$fid['saldo_cashback'] > 0): ?>
                        <span>💰 R$ <?php echo number_format((float)$fid['saldo_cashback'], 2, ',', '.'); ?> cashback</span> &bull;
                    <?php endif; ?>
                    <span>ID: #<?php echo str_pad($cliente['id'], 5, '0', STR_PAD_LEFT); ?></span>
                </div>
            </div>

            <div class="card-qr-box">
                <div id="qrcode"></div>
            </div>
        </div>
    </div>

    <!-- 1B. REGRAS & CAMPANHAS ATIVAS DO CLIENTE -->
    <?php if (!empty($regrasCliente)): ?>
        <div class="promos-card">
            <h4><i class="fas fa-layer-group" style="color: #0d9488;"></i> Seus Clubes & Regras Ativas</h4>
            <?php foreach ($regrasCliente as $rm):
                $stInfo = $rm['_status'];
                $metaRm = ($rm['condicao_tipo'] === 'quantidade_compras') ? max(1, (int)$rm['condicao_valor']) : 0;
                $progRm = (int)($rm['progresso_atual'] ?? 0);
                $ciclosRm = (int)($rm['ciclos_completados'] ?? 0);
                $bgRmStyle = crmEstiloBgCartaoPhp($rm['cor_hex'] ?? '#0d9488', $rm['cor_secundaria'] ?? '#115e59', $rm['imagem_fundo'] ?? null);
                $recRmTxt = crmFormatarTextoRecompensaPhp($rm);
            ?>
                <div class="rule-visual-card" style="<?php echo $bgRmStyle; ?>">
                    <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 10px;">
                        <div style="flex: 1;">
                            <h5 style="font-size: 0.94rem; color: #ffffff; margin-bottom: 4px; display: flex; align-items: center; gap: 6px;">
                                <i class="<?php echo htmlspecialchars($rm['icone'] ?: 'fas fa-paw'); ?>"></i>
                                <span><?php echo htmlspecialchars($rm['texto_cartao'] ?: $rm['nome_regra']); ?></span>
                            </h5>
                            <div style="font-size: 0.78rem; color: rgba(255,255,255,0.92);">
                                <?php if ($metaRm > 0): ?>
                                    Progresso: <strong><?php echo $progRm; ?> / <?php echo $metaRm; ?></strong> &bull;
                                <?php endif; ?>
                                Ciclos: <strong><?php echo $ciclosRm; ?></strong>
                            </div>
                        </div>
                        <span style="background: rgba(255,255,255,0.2); backdrop-filter: blur(6px); color: #fef08a; border: 1px solid rgba(255,255,255,0.28); padding: 3px 9px; border-radius: 14px; font-size: 0.74rem; font-weight: 700; white-space: nowrap;">
                            <?php echo htmlspecialchars($recRmTxt); ?>
                        </span>
                    </div>
                    <div style="margin-top: 8px;">
                        <span style="display: inline-block; font-size: 0.72rem; font-weight: 600; padding: 2px 9px; border-radius: 10px; background: <?php echo !empty($stInfo['motivo_bloqueio']) ? 'rgba(220, 38, 38, 0.85)' : 'rgba(15, 23, 42, 0.45)'; ?>; color: #ffffff;">
                            <?php echo htmlspecialchars($stInfo['motivo_bloqueio'] ?: $stInfo['status_label']); ?>
                        </span>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <!-- 2. IDENTIFICAÇÃO RÁPIDA NO BALCÃO -->
    <div class="auth-card">
        <h4>Identificação no Balcão</h4>
        <p>Apresente o QR Code acima ou o código de barras abaixo no caixa para pontuar suas compras.</p>
        <div class="barcode-strip">
            <div class="barcode-lines"></div>
            <span class="barcode-number">PET-<?php echo str_pad($loja_id, 3, '0', STR_PAD_LEFT); ?>-<?php echo str_pad($cliente['id'], 6, '0', STR_PAD_LEFT); ?></span>
        </div>
    </div>

    <!-- 3. OFERTAS & PROMOÇÕES VIGENTES DA LOJA -->
    <?php if (!empty($promos)): ?>
        <div class="promos-card">
            <h4><i class="fas fa-fire" style="color: #e11d48;"></i> Ofertas Especiais da Semana</h4>
            <?php foreach ($promos as $p): ?>
                <div class="promo-item">
                    <?php if (!empty($p['imagem_url'])): ?>
                        <img src="<?php echo htmlspecialchars($p['imagem_url']); ?>" alt="Foto" class="promo-thumb">
                    <?php else: ?>
                        <div class="promo-thumb" style="display:flex;align-items:center;justify-content:center;color:#94a3b8;font-size:1.5rem;">
                            <i class="fas fa-tag"></i>
                        </div>
                    <?php endif; ?>
                    <div class="promo-details" style="flex: 1;">
                        <h5><?php echo htmlspecialchars($p['titulo']); ?></h5>
                        <div class="promo-pricing">
                            <?php if ($p['preco_promocional'] > 0): ?>
                                <span class="old-price">R$ <?php echo number_format($p['preco_original'], 2, ',', '.'); ?></span>
                                <span class="new-price">R$ <?php echo number_format($p['preco_promocional'], 2, ',', '.'); ?></span>
                            <?php endif; ?>
                            <span class="discount-tag">-<?php echo (int)$p['desconto_percentual']; ?>% OFF</span>
                        </div>
                        <?php
                            $polPromo = $p['politica_reentrada'] ?? 'ilimitada';
                            $usosCli = (int)($p['usos_cliente'] ?? 0);
                            $jaUsouUnica = ($polPromo === 'unica_vez' && $usosCli >= 1);
                            $limCliP = !empty($p['limite_usos_cliente']) ? (int)$p['limite_usos_cliente'] : null;
                            $atingiuLimCli = ($limCliP !== null && $usosCli >= $limCliP);
                        ?>
                        <div style="font-size: 0.73rem; margin-top: 3px; font-weight: 600; color: <?php echo ($jaUsouUnica || $atingiuLimCli) ? '#dc2626' : '#059669'; ?>;">
                            <?php if ($jaUsouUnica): ?>
                                ⛔ Já utilizada por você (válida 1x por cliente)
                            <?php elseif ($atingiuLimCli): ?>
                                ⛔ Limite de <?php echo $limCliP; ?>x utilizado por você
                            <?php elseif ($polPromo === 'unica_vez'): ?>
                                ✨ Disponível (1x por cliente)
                            <?php else: ?>
                                ✓ Disponível no caixa
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <div class="back-nav">
        <a href="fidelizacao.php"><i class="fas fa-arrow-left"></i> Voltar ao Painel do CRM</a>
    </div>

</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    // Gera o QR Code vinculado ao ID do cliente
    const qrText = "PETCRM:CLI:<?php echo $cliente['id']; ?>:LOJA:<?php echo $loja_id; ?>";
    new QRCode(document.getElementById("qrcode"), {
        text: qrText,
        width: 65,
        height: 65,
        colorDark : "#0f172a",
        colorLight : "#ffffff",
        correctLevel : QRCode.CorrectLevel.M
    });
});
</script>

</body>
</html>
