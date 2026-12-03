<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - PetCRM</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --bg-deep: #0b1326;
            --bg-card: #131f37;
            --border-card: #22324f;
            --accent: #1abc9c;
            --accent-bright: #2dd4bf;
            --accent-dark: #0d9488;
            --text-main: #f1f5f9;
            --text-muted: #94a3b8;
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
            font-family: 'Poppins', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
            min-height: 100vh;
            display: flex;
            justify-content: center;
            align-items: center;
            padding: 20px;
            background:
                radial-gradient(circle at 20% 20%, rgba(26, 188, 156, 0.14), transparent 42%),
                radial-gradient(circle at 82% 80%, rgba(56, 189, 248, 0.12), transparent 44%),
                linear-gradient(145deg, #070d1c 0%, #0b1326 52%, #111c33 100%);
            color: var(--text-main);
            overflow: hidden;
            position: relative;
        }

        /* ── CARTÃO DE LOGIN ── */
        .login-card {
            background: rgba(19, 31, 55, 0.92);
            backdrop-filter: blur(14px);
            border: 1px solid var(--border-card);
            padding: 40px 36px 34px;
            border-radius: 20px;
            width: 100%;
            max-width: 410px;
            box-shadow: 0 24px 60px rgba(0, 0, 0, 0.45);
            text-align: center;
            position: relative;
            z-index: 2;
            transition: opacity 0.4s ease, transform 0.45s cubic-bezier(0.22, 1, 0.36, 1);
        }

        .login-card.is-hiding {
            opacity: 0;
            transform: scale(0.92) translateY(-14px);
            pointer-events: none;
        }

        .login-brand {
            display: flex;
            flex-direction: column;
            align-items: center;
            margin-bottom: 26px;
        }

        .login-brand-icon {
            width: 58px;
            height: 58px;
            border-radius: 16px;
            background: linear-gradient(135deg, rgba(26, 188, 156, 0.22), rgba(13, 148, 136, 0.12));
            border: 1px solid rgba(45, 212, 191, 0.35);
            display: flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 12px;
            box-shadow: 0 10px 26px rgba(26, 188, 156, 0.18);
        }

        .login-brand-icon svg {
            width: 30px;
            height: 30px;
            fill: var(--accent-bright);
        }

        .login-card h2 {
            color: #ffffff;
            font-size: 1.5rem;
            font-weight: 800;
            letter-spacing: -0.3px;
            margin-bottom: 4px;
        }

        .login-subtitle {
            color: var(--text-muted);
            font-size: 0.84rem;
        }

        .form-group {
            margin-bottom: 16px;
            text-align: left;
        }

        .form-group label {
            display: block;
            margin-bottom: 6px;
            color: #cbd5e1;
            font-size: 0.82rem;
            font-weight: 600;
        }

        .input-wrap {
            position: relative;
        }

        .form-group input {
            width: 100%;
            padding: 12px 14px;
            background: #091122;
            border: 1px solid #26395b;
            border-radius: 10px;
            color: #f8fafc;
            font-size: 0.92rem;
            font-family: inherit;
            transition: border-color 0.2s ease, box-shadow 0.2s ease;
        }

        .form-group input:focus {
            outline: none;
            border-color: var(--accent-bright);
            box-shadow: 0 0 0 3px rgba(45, 212, 191, 0.16);
        }

        .form-group input::placeholder {
            color: #64748b;
        }

        .toggle-pass-btn {
            position: absolute;
            right: 11px;
            top: 50%;
            transform: translateY(-50%);
            background: none;
            border: none;
            color: #94a3b8;
            cursor: pointer;
            font-size: 0.78rem;
            font-weight: 600;
            font-family: inherit;
            padding: 4px 6px;
            border-radius: 6px;
        }

        .toggle-pass-btn:hover {
            color: #f1f5f9;
        }

        .btn-login {
            width: 100%;
            padding: 13px;
            margin-top: 6px;
            background: linear-gradient(135deg, #1abc9c, #0d9488);
            color: #ffffff;
            border: none;
            border-radius: 11px;
            cursor: pointer;
            font-size: 0.96rem;
            font-weight: 700;
            font-family: inherit;
            transition: transform 0.15s ease, box-shadow 0.2s ease, opacity 0.2s ease;
            box-shadow: 0 10px 24px rgba(13, 148, 136, 0.35);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 9px;
        }

        .btn-login:hover:not(:disabled) {
            transform: translateY(-1px);
            box-shadow: 0 14px 28px rgba(13, 148, 136, 0.45);
        }

        .btn-login:disabled {
            opacity: 0.78;
            cursor: wait;
        }

        .btn-spinner {
            width: 16px;
            height: 16px;
            border: 2.5px solid rgba(255, 255, 255, 0.35);
            border-top-color: #ffffff;
            border-radius: 50%;
            animation: spinBtn 0.75s linear infinite;
            display: none;
        }

        .btn-login.is-loading .btn-spinner {
            display: inline-block;
        }

        @keyframes spinBtn {
            to { transform: rotate(360deg); }
        }

        .error-msg {
            color: #fecaca;
            background: rgba(220, 38, 38, 0.18);
            border: 1px solid rgba(248, 113, 113, 0.42);
            padding: 11px 13px;
            border-radius: 10px;
            margin-bottom: 16px;
            font-size: 0.83rem;
            font-weight: 600;
            display: none;
            text-align: left;
            animation: shakeErr 0.36s ease;
        }

        @keyframes shakeErr {
            0%, 100% { transform: translateX(0); }
            20% { transform: translateX(-6px); }
            40% { transform: translateX(6px); }
            60% { transform: translateX(-4px); }
            80% { transform: translateX(4px); }
        }

        /* ═══════════════════════════════════════════════════════════════ */
        /* ANIMAÇÃO DE BOAS-VINDAS COM PATINHA (3.6 SEGUNDOS)              */
        /* ═══════════════════════════════════════════════════════════════ */
        .welcome-stage {
            position: fixed;
            inset: 0;
            z-index: 30;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 28px;
            text-align: center;
            opacity: 0;
            visibility: hidden;
            pointer-events: none;
            background:
                radial-gradient(circle at 50% 44%, rgba(26, 188, 156, 0.22), transparent 52%),
                linear-gradient(155deg, #070d1c 0%, #0b1326 55%, #0e1a31 100%);
            transition: opacity 0.45s ease, visibility 0.45s ease;
        }

        .welcome-stage.is-visible {
            opacity: 1;
            visibility: visible;
            pointer-events: auto;
        }

        .welcome-stage.is-leaving {
            opacity: 0;
            transition: opacity 0.32s ease;
        }

        /* Pegadinhas sutis andando ao fundo */
        .paw-trail {
            position: absolute;
            inset: 0;
            pointer-events: none;
            overflow: hidden;
        }

        .trail-step {
            position: absolute;
            width: 34px;
            height: 34px;
            fill: rgba(45, 212, 191, 0.22);
            opacity: 0;
            transform: scale(0.5);
        }

        .welcome-stage.is-visible .trail-step.s1 {
            left: calc(50% - 175px);
            top: calc(50% + 125px);
            transform: rotate(34deg) scale(0.75);
            animation: trailFade 1.5s ease-out 0.15s forwards;
        }
        .welcome-stage.is-visible .trail-step.s2 {
            left: calc(50% - 118px);
            top: calc(50% + 72px);
            transform: rotate(22deg) scale(0.85);
            animation: trailFade 1.5s ease-out 0.42s forwards;
        }
        .welcome-stage.is-visible .trail-step.s3 {
            left: calc(50% + 115px);
            top: calc(50% - 125px);
            transform: rotate(42deg) scale(0.8);
            animation: trailFade 1.6s ease-out 1.05s forwards;
        }
        .welcome-stage.is-visible .trail-step.s4 {
            left: calc(50% + 168px);
            top: calc(50% - 176px);
            transform: rotate(30deg) scale(0.7);
            animation: trailFade 1.6s ease-out 1.32s forwards;
        }

        @keyframes trailFade {
            0%   { opacity: 0; }
            30%  { opacity: 0.7; }
            100% { opacity: 0.12; }
        }

        /* Palco central da patinha */
        .paw-hero-wrap {
            position: relative;
            width: 170px;
            height: 170px;
            display: flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 26px;
        }

        .paw-ripple,
        .paw-ripple-2 {
            position: absolute;
            inset: 14px;
            border-radius: 50%;
            border: 2px solid rgba(45, 212, 191, 0.55);
            opacity: 0;
            transform: scale(0.55);
        }

        .welcome-stage.is-visible .paw-ripple {
            animation: pawRipple 1.65s cubic-bezier(0.16, 1, 0.3, 1) 0.18s infinite;
        }

        .welcome-stage.is-visible .paw-ripple-2 {
            animation: pawRipple 1.65s cubic-bezier(0.16, 1, 0.3, 1) 0.92s infinite;
        }

        @keyframes pawRipple {
            0%   { opacity: 0.75; transform: scale(0.65); }
            100% { opacity: 0; transform: scale(1.48); }
        }

        .paw-circle-glow {
            position: absolute;
            inset: 12px;
            border-radius: 50%;
            background: radial-gradient(circle, rgba(26, 188, 156, 0.32) 0%, rgba(13, 148, 136, 0.08) 65%, transparent 100%);
            border: 1.5px solid rgba(45, 212, 191, 0.38);
            box-shadow: 0 0 42px rgba(26, 188, 156, 0.28);
            transform: scale(0.4);
            opacity: 0;
        }

        .welcome-stage.is-visible .paw-circle-glow {
            animation: circlePop 0.65s cubic-bezier(0.34, 1.56, 0.64, 1) 0.05s forwards;
        }

        @keyframes circlePop {
            0%   { transform: scale(0.4); opacity: 0; }
            100% { transform: scale(1); opacity: 1; }
        }

        /* SVG da Patinha com carimbo + dedinhos saltando + abanadinha alegre */
        .paw-svg-main {
            position: relative;
            z-index: 3;
            width: 106px;
            height: 106px;
            overflow: visible;
            filter: drop-shadow(0 10px 22px rgba(13, 148, 136, 0.45));
        }

        .welcome-stage.is-visible .paw-svg-main {
            animation: pawPlayfulWave 1.35s ease-in-out 0.95s 2;
        }

        @keyframes pawPlayfulWave {
            0%, 100% { transform: rotate(0deg) scale(1); }
            20%      { transform: rotate(-10deg) scale(1.06); }
            45%      { transform: rotate(10deg) scale(1.08); }
            70%      { transform: rotate(-5deg) scale(1.03); }
        }

        .paw-part {
            transform-box: fill-box;
            transform-origin: center;
            opacity: 0;
            transform: scale(0.15) translateY(10px);
        }

        .welcome-stage.is-visible .paw-pad-main {
            animation: padPop 0.52s cubic-bezier(0.34, 1.56, 0.64, 1) 0.14s forwards;
        }
        .welcome-stage.is-visible .paw-toe-1 {
            animation: padPop 0.46s cubic-bezier(0.34, 1.56, 0.64, 1) 0.30s forwards;
        }
        .welcome-stage.is-visible .paw-toe-2 {
            animation: padPop 0.46s cubic-bezier(0.34, 1.56, 0.64, 1) 0.40s forwards;
        }
        .welcome-stage.is-visible .paw-toe-3 {
            animation: padPop 0.46s cubic-bezier(0.34, 1.56, 0.64, 1) 0.50s forwards;
        }
        .welcome-stage.is-visible .paw-toe-4 {
            animation: padPop 0.46s cubic-bezier(0.34, 1.56, 0.64, 1) 0.60s forwards;
        }

        @keyframes padPop {
            0%   { opacity: 0; transform: scale(0.15) translateY(10px); }
            70%  { opacity: 1; transform: scale(1.16) translateY(-2px); }
            100% { opacity: 1; transform: scale(1) translateY(0); }
        }

        /* Estrelinhas brilhando em volta da patinha */
        .paw-spark {
            position: absolute;
            width: 12px;
            height: 12px;
            z-index: 4;
            opacity: 0;
            pointer-events: none;
        }

        .paw-spark svg {
            width: 100%;
            height: 100%;
            fill: #fde047;
        }

        .welcome-stage.is-visible .sp1 { top: 10px; left: 22px; animation: sparkPop 1.4s ease-in-out 0.62s infinite; }
        .welcome-stage.is-visible .sp2 { top: 6px; right: 20px; width: 14px; height: 14px; animation: sparkPop 1.5s ease-in-out 0.85s infinite; }
        .welcome-stage.is-visible .sp3 { bottom: 20px; right: 10px; width: 10px; height: 10px; animation: sparkPop 1.3s ease-in-out 1.05s infinite; }
        .welcome-stage.is-visible .sp4 { bottom: 18px; left: 12px; width: 11px; height: 11px; animation: sparkPop 1.6s ease-in-out 0.75s infinite; }

        @keyframes sparkPop {
            0%, 100% { opacity: 0; transform: scale(0.3) rotate(0deg); }
            45%      { opacity: 1; transform: scale(1.15) rotate(35deg); }
            75%      { opacity: 0.7; transform: scale(0.85) rotate(70deg); }
        }

        /* Mensagem de boas-vindas embaixo da patinha */
        .welcome-copy {
            max-width: 460px;
            opacity: 0;
            transform: translateY(16px);
        }

        .welcome-stage.is-visible .welcome-copy {
            animation: copySlideUp 0.6s cubic-bezier(0.22, 1, 0.36, 1) 0.42s forwards;
        }

        @keyframes copySlideUp {
            to { opacity: 1; transform: translateY(0); }
        }

        .welcome-kicker {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 0.74rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 1.4px;
            color: #5eead4;
            background: rgba(20, 184, 166, 0.14);
            border: 1px solid rgba(45, 212, 191, 0.32);
            padding: 4px 12px;
            border-radius: 999px;
            margin-bottom: 12px;
        }

        .welcome-title {
            font-size: clamp(1.55rem, 3.6vw, 2.05rem);
            font-weight: 800;
            line-height: 1.22;
            color: #ffffff;
            margin-bottom: 8px;
        }

        .welcome-title span {
            background: linear-gradient(90deg, #2dd4bf, #38bdf8);
            -webkit-background-clip: text;
            background-clip: text;
            color: transparent;
        }

        .welcome-sub {
            font-size: 0.94rem;
            color: #94a3b8;
            line-height: 1.5;
            margin-bottom: 22px;
        }

        .welcome-progress-track {
            width: 240px;
            height: 5px;
            margin: 0 auto;
            border-radius: 999px;
            background: rgba(148, 163, 184, 0.2);
            overflow: hidden;
        }

        .welcome-progress-fill {
            width: 0%;
            height: 100%;
            border-radius: 999px;
            background: linear-gradient(90deg, #10b981, #2dd4bf, #38bdf8);
        }

        .welcome-stage.is-visible .welcome-progress-fill {
            animation: fillProgress 3.35s cubic-bezier(0.25, 0.85, 0.45, 1) 0.15s forwards;
        }

        @keyframes fillProgress {
            0%   { width: 0%; }
            100% { width: 100%; }
        }

        @media (prefers-reduced-motion: reduce) {
            .paw-ripple, .paw-ripple-2, .paw-spark, .paw-svg-main {
                animation: none !important;
            }
            .paw-part, .paw-circle-glow, .welcome-copy {
                opacity: 1 !important;
                transform: none !important;
            }
        }
    </style>
</head>
<body>

    <div class="login-card" id="login-card">
        <div class="login-brand">
            <div class="login-brand-icon" aria-hidden="true">
                <svg viewBox="0 0 64 64">
                    <ellipse cx="16" cy="25" rx="6.2" ry="8.5" transform="rotate(-18 16 25)"/>
                    <ellipse cx="27" cy="17" rx="6.2" ry="8.8" transform="rotate(-6 27 17)"/>
                    <ellipse cx="39" cy="17" rx="6.2" ry="8.8" transform="rotate(6 39 17)"/>
                    <ellipse cx="49" cy="26" rx="6.2" ry="8.5" transform="rotate(18 49 26)"/>
                    <path d="M32 29c-9.8 0-17 7.6-17 15.2 0 5.4 4.1 8.8 9.2 8.8 3.2 0 5.4-1.5 7.8-1.5s4.6 1.5 7.8 1.5c5.1 0 9.2-3.4 9.2-8.8C49 36.6 41.8 29 32 29z"/>
                </svg>
            </div>
            <h2>PetCRM</h2>
            <p class="login-subtitle">Acesse sua conta para gerenciar o sistema</p>
        </div>

        <?php
            $erroMsgInicial = '';
            if (isset($_GET['erro'])) {
                if ($_GET['erro'] === 'bloqueado') {
                    $erroMsgInicial = 'Acesso suspenso: esta loja está bloqueada. Entre em contato com o suporte.';
                } elseif ($_GET['erro'] === 'vazio') {
                    $erroMsgInicial = 'Informe seu e-mail e sua senha para entrar.';
                } elseif ($_GET['erro'] === 'sistema') {
                    $erroMsgInicial = 'Erro temporário ao validar o login. Tente novamente.';
                } else {
                    $erroMsgInicial = 'E-mail ou senha incorretos.';
                }
            }
        ?>
        <div class="error-msg" id="login-error-box" style="<?php echo $erroMsgInicial !== '' ? 'display: block;' : ''; ?>">
            <?php echo htmlspecialchars($erroMsgInicial); ?>
        </div>

        <form action="auth.php" method="POST" id="login-form">
            <div class="form-group">
                <label for="login-email">E-mail</label>
                <input type="email" id="login-email" name="email" placeholder="seu@email.com" autocomplete="username" required>
            </div>
            <div class="form-group">
                <label for="login-senha">Senha</label>
                <div class="input-wrap">
                    <input type="password" id="login-senha" name="senha" placeholder="Digite sua senha" autocomplete="current-password" required style="padding-right: 76px;">
                    <button type="button" class="toggle-pass-btn" id="btn-toggle-pass" aria-label="Mostrar ou ocultar senha">Mostrar</button>
                </div>
            </div>
            <button type="submit" class="btn-login" id="btn-login-submit">
                <span class="btn-spinner" aria-hidden="true"></span>
                <span id="btn-login-text">Entrar</span>
            </button>
        </form>
    </div>

    <!-- OVERLAY DE BOAS-VINDAS COM PATINHA ANIMADA (3,6 SEGUNDOS) -->
    <div class="welcome-stage" id="welcome-stage" aria-live="polite" aria-hidden="true">
        <div class="paw-trail" aria-hidden="true">
            <svg class="trail-step s1" viewBox="0 0 64 64">
                <ellipse cx="16" cy="25" rx="6" ry="8.5" transform="rotate(-18 16 25)"/>
                <ellipse cx="27" cy="17" rx="6" ry="8.8" transform="rotate(-6 27 17)"/>
                <ellipse cx="39" cy="17" rx="6" ry="8.8" transform="rotate(6 39 17)"/>
                <ellipse cx="49" cy="26" rx="6" ry="8.5" transform="rotate(18 49 26)"/>
                <path d="M32 29c-9.8 0-17 7.6-17 15.2 0 5.4 4.1 8.8 9.2 8.8 3.2 0 5.4-1.5 7.8-1.5s4.6 1.5 7.8 1.5c5.1 0 9.2-3.4 9.2-8.8C49 36.6 41.8 29 32 29z"/>
            </svg>
            <svg class="trail-step s2" viewBox="0 0 64 64">
                <ellipse cx="16" cy="25" rx="6" ry="8.5" transform="rotate(-18 16 25)"/>
                <ellipse cx="27" cy="17" rx="6" ry="8.8" transform="rotate(-6 27 17)"/>
                <ellipse cx="39" cy="17" rx="6" ry="8.8" transform="rotate(6 39 17)"/>
                <ellipse cx="49" cy="26" rx="6" ry="8.5" transform="rotate(18 49 26)"/>
                <path d="M32 29c-9.8 0-17 7.6-17 15.2 0 5.4 4.1 8.8 9.2 8.8 3.2 0 5.4-1.5 7.8-1.5s4.6 1.5 7.8 1.5c5.1 0 9.2-3.4 9.2-8.8C49 36.6 41.8 29 32 29z"/>
            </svg>
            <svg class="trail-step s3" viewBox="0 0 64 64">
                <ellipse cx="16" cy="25" rx="6" ry="8.5" transform="rotate(-18 16 25)"/>
                <ellipse cx="27" cy="17" rx="6" ry="8.8" transform="rotate(-6 27 17)"/>
                <ellipse cx="39" cy="17" rx="6" ry="8.8" transform="rotate(6 39 17)"/>
                <ellipse cx="49" cy="26" rx="6" ry="8.5" transform="rotate(18 49 26)"/>
                <path d="M32 29c-9.8 0-17 7.6-17 15.2 0 5.4 4.1 8.8 9.2 8.8 3.2 0 5.4-1.5 7.8-1.5s4.6 1.5 7.8 1.5c5.1 0 9.2-3.4 9.2-8.8C49 36.6 41.8 29 32 29z"/>
            </svg>
            <svg class="trail-step s4" viewBox="0 0 64 64">
                <ellipse cx="16" cy="25" rx="6" ry="8.5" transform="rotate(-18 16 25)"/>
                <ellipse cx="27" cy="17" rx="6" ry="8.8" transform="rotate(-6 27 17)"/>
                <ellipse cx="39" cy="17" rx="6" ry="8.8" transform="rotate(6 39 17)"/>
                <ellipse cx="49" cy="26" rx="6" ry="8.5" transform="rotate(18 49 26)"/>
                <path d="M32 29c-9.8 0-17 7.6-17 15.2 0 5.4 4.1 8.8 9.2 8.8 3.2 0 5.4-1.5 7.8-1.5s4.6 1.5 7.8 1.5c5.1 0 9.2-3.4 9.2-8.8C49 36.6 41.8 29 32 29z"/>
            </svg>
        </div>

        <div class="paw-hero-wrap" aria-hidden="true">
            <div class="paw-ripple"></div>
            <div class="paw-ripple-2"></div>
            <div class="paw-circle-glow"></div>

            <span class="paw-spark sp1"><svg viewBox="0 0 24 24"><path d="M12 2l2.4 7.2L22 12l-7.6 2.8L12 22l-2.4-7.2L2 12l7.6-2.8z"/></svg></span>
            <span class="paw-spark sp2"><svg viewBox="0 0 24 24"><path d="M12 2l2.4 7.2L22 12l-7.6 2.8L12 22l-2.4-7.2L2 12l7.6-2.8z"/></svg></span>
            <span class="paw-spark sp3"><svg viewBox="0 0 24 24"><path d="M12 2l2.4 7.2L22 12l-7.6 2.8L12 22l-2.4-7.2L2 12l7.6-2.8z"/></svg></span>
            <span class="paw-spark sp4"><svg viewBox="0 0 24 24"><path d="M12 2l2.4 7.2L22 12l-7.6 2.8L12 22l-2.4-7.2L2 12l7.6-2.8z"/></svg></span>

            <svg class="paw-svg-main" viewBox="0 0 100 100" role="img" aria-label="Patinha PetCRM">
                <defs>
                    <linearGradient id="pawGrad" x1="0%" y1="0%" x2="100%" y2="100%">
                        <stop offset="0%" stop-color="#34d399"/>
                        <stop offset="55%" stop-color="#1abc9c"/>
                        <stop offset="100%" stop-color="#0ea5e9"/>
                    </linearGradient>
                </defs>
                <!-- 4 dedinhos da patinha (surgem em sequência) -->
                <ellipse class="paw-part paw-toe-1" cx="22" cy="40" rx="9.5" ry="13.5" transform="rotate(-22 22 40)" fill="url(#pawGrad)"/>
                <ellipse class="paw-part paw-toe-2" cx="40" cy="26" rx="9.8" ry="14" transform="rotate(-7 40 26)" fill="url(#pawGrad)"/>
                <ellipse class="paw-part paw-toe-3" cx="60" cy="26" rx="9.8" ry="14" transform="rotate(7 60 26)" fill="url(#pawGrad)"/>
                <ellipse class="paw-part paw-toe-4" cx="78" cy="40" rx="9.5" ry="13.5" transform="rotate(22 78 40)" fill="url(#pawGrad)"/>
                <!-- Almofada principal da patinha -->
                <path class="paw-part paw-pad-main" fill="url(#pawGrad)" d="M50 45c-15.2 0-26.5 11.8-26.5 23.6 0 8.5 6.4 13.8 14.3 13.8 4.9 0 8.4-2.3 12.2-2.3s7.3 2.3 12.2 2.3c7.9 0 14.3-5.3 14.3-13.8C76.5 56.8 65.2 45 50 45z"/>
            </svg>
        </div>

        <div class="welcome-copy">
            <div class="welcome-kicker" id="welcome-kicker">Login efetuado com sucesso</div>
            <h1 class="welcome-title">Bem-vindo(a), <span id="welcome-user-name">PetCRM</span>!</h1>
            <p class="welcome-sub" id="welcome-subtitle">Preparando seu painel com carinho...</p>
            <div class="welcome-progress-track">
                <div class="welcome-progress-fill"></div>
            </div>
        </div>
    </div>

    <script>
        (function () {
            const form = document.getElementById('login-form');
            const loginCard = document.getElementById('login-card');
            const errBox = document.getElementById('login-error-box');
            const btnSubmit = document.getElementById('btn-login-submit');
            const btnText = document.getElementById('btn-login-text');
            const passInput = document.getElementById('login-senha');
            const togglePassBtn = document.getElementById('btn-toggle-pass');

            const welcomeStage = document.getElementById('welcome-stage');
            const welcomeUserName = document.getElementById('welcome-user-name');
            const welcomeSubtitle = document.getElementById('welcome-subtitle');
            const welcomeKicker = document.getElementById('welcome-kicker');

            if (togglePassBtn && passInput) {
                togglePassBtn.addEventListener('click', function () {
                    const mostrando = passInput.type === 'text';
                    passInput.type = mostrando ? 'password' : 'text';
                    togglePassBtn.textContent = mostrando ? 'Mostrar' : 'Ocultar';
                });
            }

            function mostrarErro(msg) {
                if (!errBox) return;
                errBox.textContent = msg || 'E-mail ou senha incorretos.';
                errBox.style.display = 'block';
                errBox.style.animation = 'none';
                void errBox.offsetWidth;
                errBox.style.animation = 'shakeErr 0.36s ease';
            }

            function obterSaudacaoPeriodo() {
                const h = new Date().getHours();
                if (h < 12) return 'Bom dia';
                if (h < 18) return 'Boa tarde';
                return 'Boa noite';
            }

            if (form) {
                form.addEventListener('submit', function (e) {
                    e.preventDefault();
                    if (errBox) errBox.style.display = 'none';

                    if (btnSubmit) {
                        btnSubmit.disabled = true;
                        btnSubmit.classList.add('is-loading');
                    }
                    if (btnText) btnText.textContent = 'Entrando...';

                    const formData = new FormData(form);
                    formData.append('ajax', '1');

                    fetch('auth.php', {
                        method: 'POST',
                        headers: {
                            'X-Requested-With': 'XMLHttpRequest',
                            'Accept': 'application/json'
                        },
                        body: formData
                    })
                    .then(async (resp) => {
                        const txt = await resp.text();
                        try {
                            return JSON.parse(txt);
                        } catch (_) {
                            throw new Error('Resposta inesperada do servidor.');
                        }
                    })
                    .then((res) => {
                        if (!res || !res.success) {
                            mostrarErro((res && res.message) ? res.message : 'E-mail ou senha incorretos.');
                            if (btnSubmit) {
                                btnSubmit.disabled = false;
                                btnSubmit.classList.remove('is-loading');
                            }
                            if (btnText) btnText.textContent = 'Entrar';
                            return;
                        }

                        // Login aprovado: inicia animação de boas-vindas com patinha (~3.6s)
                        const nomeExibicao = res.saudacao_nome || res.nome || 'PetCRM';
                        const periodo = obterSaudacaoPeriodo();
                        if (welcomeKicker) {
                            welcomeKicker.textContent = periodo + ' • Acesso liberado';
                        }
                        if (welcomeUserName) {
                            welcomeUserName.textContent = nomeExibicao;
                        }
                        if (welcomeSubtitle) {
                            if (res.forcar_troca) {
                                welcomeSubtitle.textContent = 'Redirecionando para a atualização obrigatória de senha...';
                            } else if (res.unidade) {
                                welcomeSubtitle.textContent = 'Entrando em ' + res.unidade + ' · Preparando seu painel PetCRM...';
                            } else if (res.cargo === 'Admin') {
                                welcomeSubtitle.textContent = 'Painel Super Admin · Preparando seu ambiente PetCRM...';
                            } else {
                                welcomeSubtitle.textContent = 'Preparando seu painel PetCRM...';
                            }
                        }

                        if (loginCard) loginCard.classList.add('is-hiding');
                        setTimeout(() => {
                            if (welcomeStage) {
                                welcomeStage.setAttribute('aria-hidden', 'false');
                                welcomeStage.classList.add('is-visible');
                            }
                        }, 180);

                        // Mantém a animação visível por ~3.5 segundos antes de redirecionar
                        const destinoFinal = res.redirect || 'dashboard.php';
                        setTimeout(() => {
                            if (welcomeStage) welcomeStage.classList.add('is-leaving');
                        }, 3450);

                        setTimeout(() => {
                            window.location.href = destinoFinal;
                        }, 3750);
                    })
                    .catch(() => {
                        mostrarErro('Não foi possível conectar ao servidor. Tente novamente.');
                        if (btnSubmit) {
                            btnSubmit.disabled = false;
                            btnSubmit.classList.remove('is-loading');
                        }
                        if (btnText) btnText.textContent = 'Entrar';
                    });
                });
            }
        })();
    </script>
</body>
</html>
