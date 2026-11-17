<!DOCTYPE html>
<html lang="pt-BR" class="scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#04120f">
    <meta name="description" content="PetCRM: ERP completo para clínicas veterinárias e pet shops. Agenda, PDV, estoque, CRM de fidelidade, módulo fiscal e financeiro em um só lugar.">
    <title>PetCRM - Gestão Completa para Clínicas Veterinárias</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        pet: {
                            dark: '#0a3b36',
                            light: '#189e78',
                            bg: '#e6f4f1',
                            ink: '#04120f',
                            surface: '#0a2622',
                            surface2: '#0d312c',
                            line: 'rgba(230,244,241,0.10)'
                        }
                    },
                    fontFamily: { sans: ['Manrope', 'system-ui', 'sans-serif'] }
                }
            }
        }
    </script>
    <style>
        :root {
            --pet-dark: #0a3b36;
            --pet-light: #189e78;
            --pet-bg: #e6f4f1;
            --pet-ink: #04120f;
            --pet-glow: #2bd4a3;
        }
        html { background: var(--pet-ink); }
        body {
            background: var(--pet-ink);
            color: rgba(230, 244, 241, 0.78);
            font-family: 'Manrope', system-ui, sans-serif;
            -webkit-font-smoothing: antialiased;
            min-height: 100vh;
            overflow-x: hidden;
        }

        /* Fundo ambiente fixo, estável e sem elementos animados que "vazam" entre seções */
        .ambient-bg {
            position: fixed;
            inset: 0;
            z-index: -1;
            pointer-events: none;
            background:
                radial-gradient(900px 520px at 85% -5%, rgba(24, 158, 120, 0.20), transparent 60%),
                radial-gradient(700px 480px at -5% 35%, rgba(10, 59, 54, 0.55), transparent 60%),
                radial-gradient(800px 520px at 100% 85%, rgba(24, 158, 120, 0.10), transparent 60%),
                var(--pet-ink);
        }
        .ambient-bg::after {
            content: '';
            position: absolute;
            inset: 0;
            background-image: radial-gradient(rgba(230, 244, 241, 0.07) 1px, transparent 1px);
            background-size: 28px 28px;
            -webkit-mask-image: radial-gradient(ellipse at 50% 20%, #000 0%, transparent 75%);
                    mask-image: radial-gradient(ellipse at 50% 20%, #000 0%, transparent 75%);
        }

        .container-x { width: 100%; max-width: 1200px; margin-inline: auto; padding-inline: 1.5rem; }

        /* Superfícies */
        .card {
            background: linear-gradient(180deg, rgba(13, 49, 44, 0.85), rgba(10, 38, 34, 0.85));
            border: 1px solid rgba(230, 244, 241, 0.09);
            border-radius: 28px;
        }
        .card-light {
            background: linear-gradient(145deg, #189e78, #0f7a5c);
            border-radius: 28px;
            color: #04120f;
        }
        .glass {
            background: rgba(4, 18, 15, 0.62);
            backdrop-filter: blur(14px);
            -webkit-backdrop-filter: blur(14px);
            border: 1px solid rgba(230, 244, 241, 0.12);
        }

        /* Navegação */
        .nav-wrap { position: sticky; top: 0; z-index: 60; padding: 14px 0; transition: padding .25s ease; }
        .nav-pill {
            display: flex; align-items: center; justify-content: space-between; gap: 1rem;
            padding: 10px 14px 10px 22px; border-radius: 999px;
            background: rgba(6, 28, 24, 0.72);
            backdrop-filter: blur(16px); -webkit-backdrop-filter: blur(16px);
            border: 1px solid rgba(230, 244, 241, 0.10);
            transition: box-shadow .25s ease, background .25s ease;
        }
        .nav-scrolled .nav-pill { background: rgba(4, 18, 15, 0.90); box-shadow: 0 14px 40px -14px rgba(0, 0, 0, 0.7); }
        .nav-link { font-size: .9rem; font-weight: 600; color: rgba(230, 244, 241, .72); transition: color .2s; }
        .nav-link:hover { color: #fff; }

        /* Botões */
        .btn-primary {
            display: inline-flex; align-items: center; justify-content: center; gap: .55rem;
            background: var(--pet-light); color: #fff; font-weight: 700;
            padding: .8rem 1.5rem; border-radius: 999px;
            box-shadow: 0 10px 30px -10px rgba(24, 158, 120, .75);
            transition: transform .2s ease, background .2s ease, box-shadow .2s ease;
        }
        .btn-primary:hover { background: #1fb88c; transform: translateY(-2px); box-shadow: 0 16px 36px -12px rgba(24, 158, 120, .9); }
        .btn-ghost {
            display: inline-flex; align-items: center; justify-content: center; gap: .55rem;
            color: var(--pet-bg); font-weight: 700; padding: .8rem 1.4rem; border-radius: 999px;
            border: 1px solid rgba(230, 244, 241, .22); transition: all .2s ease;
        }
        .btn-ghost:hover { background: rgba(230, 244, 241, .08); border-color: rgba(230, 244, 241, .45); }

        .eyebrow {
            display: inline-flex; align-items: center; gap: .5rem;
            font-size: .78rem; font-weight: 700; letter-spacing: .08em; text-transform: uppercase;
            color: var(--pet-glow);
            background: rgba(24, 158, 120, .12); border: 1px solid rgba(24, 158, 120, .35);
            padding: .35rem .8rem; border-radius: 999px;
        }
        .h-display { color: #fff; font-weight: 800; letter-spacing: -0.03em; line-height: 1.04; }
        .accent-text { color: var(--pet-glow); }

        /* Hero banner / vídeo */
        .hero-frame {
            border-radius: 36px; padding: 10px;
            background: linear-gradient(160deg, rgba(24, 158, 120, .45), rgba(230, 244, 241, .06) 40%, rgba(10, 59, 54, .6));
            box-shadow: 0 50px 100px -40px rgba(24, 158, 120, .45);
        }
        .hero-frame video { border-radius: 28px; display: block; width: 100%; aspect-ratio: 16/9; object-fit: cover; background: #04120f; }

        /* Abas de módulos */
        .tab-btn {
            padding: .6rem 1.1rem; border-radius: 999px; font-weight: 700; font-size: .88rem; white-space: nowrap;
            color: rgba(230, 244, 241, .7); border: 1px solid rgba(230, 244, 241, .12);
            background: rgba(230, 244, 241, .03); transition: all .2s ease; cursor: pointer;
        }
        .tab-btn:hover { color: #fff; border-color: rgba(24, 158, 120, .6); }
        .tab-btn.active { background: var(--pet-light); color: #fff; border-color: var(--pet-light); box-shadow: 0 8px 22px -8px rgba(24, 158, 120, .8); }
        .tab-panel { display: none; }
        .tab-panel.active { display: grid; animation: panelIn .35s ease both; }
        @keyframes panelIn { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: none; } }
        .tabs-scroll { scrollbar-width: none; }
        .tabs-scroll::-webkit-scrollbar { display: none; }

        .chip-float {
            position: absolute; display: flex; align-items: center; gap: .65rem;
            padding: .7rem 1rem; border-radius: 16px; font-size: .8rem; color: #fff;
        }

        /* Estatísticas */
        .stat-circle {
            aspect-ratio: 1; border-radius: 50%; display: flex; flex-direction: column; align-items: center; justify-content: center; text-align: center; padding: 1.2rem;
            background: radial-gradient(circle at 30% 25%, rgba(24, 158, 120, .22), rgba(10, 38, 34, .9) 70%);
            border: 1px solid rgba(24, 158, 120, .35);
            box-shadow: inset 0 0 40px rgba(24, 158, 120, .10), 0 30px 60px -35px rgba(24, 158, 120, .5);
            transition: transform .3s ease, border-color .3s ease;
        }
        .stat-circle:hover { transform: translateY(-6px); border-color: var(--pet-glow); }

        /* FAQ */
        details.faq { border-radius: 20px; border: 1px solid rgba(230, 244, 241, .10); background: rgba(13, 49, 44, .55); transition: border-color .2s, background .2s; }
        details.faq[open] { border-color: rgba(24, 158, 120, .55); background: rgba(13, 49, 44, .9); }
        details.faq summary { list-style: none; cursor: pointer; display: flex; align-items: center; justify-content: space-between; gap: 1rem; padding: 1.15rem 1.4rem; font-weight: 700; color: #fff; }
        details.faq summary::-webkit-details-marker { display: none; }
        .faq-icon { flex: none; width: 32px; height: 32px; border-radius: 50%; display: grid; place-items: center; background: rgba(24, 158, 120, .18); color: var(--pet-glow); transition: transform .25s ease, background .25s ease; }
        details.faq[open] .faq-icon { transform: rotate(45deg); background: var(--pet-light); color: #fff; }
        details.faq .faq-body { padding: 0 1.4rem 1.3rem; color: rgba(230, 244, 241, .72); line-height: 1.65; }

        /* Cards de recurso */
        .feature-tile { transition: transform .3s ease, border-color .3s ease; }
        .feature-tile:hover { transform: translateY(-5px); border-color: rgba(24, 158, 120, .55); }
        .icon-badge { width: 46px; height: 46px; border-radius: 14px; display: grid; place-items: center; background: rgba(24, 158, 120, .16); color: var(--pet-glow); border: 1px solid rgba(24, 158, 120, .3); }

        .cta-banner {
            position: relative; overflow: hidden; border-radius: 36px;
            background:
                radial-gradient(600px 300px at 80% 0%, rgba(43, 212, 163, .35), transparent 60%),
                linear-gradient(135deg, #0a3b36, #06231f 70%);
            border: 1px solid rgba(24, 158, 120, .4);
        }
        .paw-deco { position: absolute; color: rgba(230, 244, 241, .06); pointer-events: none; }

        /* Entrada suave ao rolar (apenas quando JS ativo) */
        .js .reveal { opacity: 0; transform: translateY(24px); transition: opacity .7s ease, transform .7s ease; }
        .js .reveal.in { opacity: 1; transform: none; }
        @media (prefers-reduced-motion: reduce) {
            .js .reveal { opacity: 1; transform: none; transition: none; }
            .tab-panel.active { animation: none; }
            html { scroll-behavior: auto; }
        }
        ::selection { background: var(--pet-light); color: #fff; }
        section[id] { scroll-margin-top: 90px; }
    </style>
    <script>document.documentElement.classList.add('js');</script>
</head>
<body class="antialiased">
    <div class="ambient-bg" aria-hidden="true"></div>

    <!-- ═════════════ NAVEGAÇÃO ═════════════ -->
    <header class="nav-wrap" id="site-nav">
        <div class="container-x">
            <nav class="nav-pill" aria-label="Navegação principal">
                <a href="#topo" class="flex items-center gap-2.5 text-white font-extrabold text-xl tracking-tight">
                    <span class="grid place-items-center w-9 h-9 rounded-full bg-pet-light">
                        <svg class="w-5 h-5 text-white" fill="currentColor" viewBox="0 0 24 24"><path d="M12 2c-1.1 0-2 .9-2 2s.9 2 2 2 2-.9 2-2-.9-2-2-2zm-5 3c-1.1 0-2 .9-2 2s.9 2 2 2 2-.9 2-2-.9-2-2-2zm10 0c-1.1 0-2 .9-2 2s.9 2 2 2 2-.9 2-2-.9-2-2-2zm-5 6c-3.87 0-7 3.13-7 7 0 1.1.9 2 2 2h10c1.1 0 2-.9 2-2 0-3.87-3.13-7-7-7z"/></svg>
                    </span>
                    PetCRM
                </a>

                <div class="hidden lg:flex items-center gap-8">
                    <a href="#modulos" class="nav-link">Módulos</a>
                    <a href="#historias" class="nav-link">Na prática</a>
                    <a href="#numeros" class="nav-link">Números</a>
                    <a href="#processo" class="nav-link">Como funciona</a>
                    <a href="#faq" class="nav-link">Dúvidas</a>
                </div>

                <div class="flex items-center gap-2 sm:gap-3">
                    <a href="sys/login.php" class="nav-link px-3 py-2">Login</a>
                    <a href="https://wa.me/554198564337?text=Ol%C3%A1!%20Gostaria%20de%20solicitar%20uma%20demonstra%C3%A7%C3%A3o%20do%20PetCRM." target="_blank" rel="noopener" class="btn-primary !py-2.5 !px-5 text-sm hidden sm:inline-flex">Solicitar demonstração</a>
                    <button id="menu-toggle" type="button" class="lg:hidden grid place-items-center w-10 h-10 rounded-full border border-pet-line text-white" aria-label="Abrir menu" aria-expanded="false">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" d="M4 7h16M4 12h16M4 17h16"/></svg>
                    </button>
                </div>
            </nav>

            <div id="mobile-menu" class="hidden lg:hidden mt-2 card !rounded-3xl p-5 space-y-1">
                <a href="#modulos" class="block py-2.5 font-semibold text-white">Módulos</a>
                <a href="#historias" class="block py-2.5 font-semibold text-white">Na prática</a>
                <a href="#numeros" class="block py-2.5 font-semibold text-white">Números</a>
                <a href="#processo" class="block py-2.5 font-semibold text-white">Como funciona</a>
                <a href="#faq" class="block py-2.5 font-semibold text-white">Dúvidas</a>
                <a href="https://wa.me/554198564337?text=Ol%C3%A1!%20Gostaria%20de%20solicitar%20uma%20demonstra%C3%A7%C3%A3o%20do%20PetCRM." target="_blank" rel="noopener" class="btn-primary w-full mt-3">Solicitar demonstração</a>
            </div>
        </div>
    </header>

    <main id="topo">
        <!-- ═════════════ HERO ═════════════ -->
        <section class="pt-10 lg:pt-16 pb-10">
            <div class="container-x">
                <div class="grid lg:grid-cols-12 gap-8 lg:gap-12 items-end">
                    <div class="lg:col-span-8 reveal">
                        <span class="eyebrow mb-6"><span class="w-1.5 h-1.5 rounded-full bg-pet-light"></span> ERP para clínicas veterinárias e pet shops</span>
                        <h1 class="h-display text-[2.6rem] sm:text-6xl lg:text-[4.6rem]">
                            Uma abordagem <span class="accent-text">humana</span><br class="hidden sm:block">
                            para gerir sua clínica
                            <svg class="inline-block w-10 sm:w-14 h-10 sm:h-12 -mt-2 text-pet-light" viewBox="0 0 64 48" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 8c22 0 38 6 44 26"/><path d="M38 30l10 6 6-11"/></svg>
                        </h1>
                    </div>
                    <div class="lg:col-span-4 reveal" style="transition-delay:.1s">
                        <p class="text-lg leading-relaxed mb-6">
                            Agenda, caixa, estoque, fidelidade, fiscal e financeiro conectados. Menos planilhas, mais tempo para o que importa: o cuidado com o pet e com o tutor.
                        </p>
                        <div class="flex flex-wrap gap-3">
                            <a href="https://wa.me/554198564337?text=Ol%C3%A1!%20Estou%20no%20site%20e%20quero%20come%C3%A7ar%20a%20usar%20o%20PetCRM." target="_blank" rel="noopener" class="btn-primary">
                                Começar agora
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14M13 6l6 6-6 6"/></svg>
                            </a>
                            <a href="#modulos" class="btn-ghost">Ver módulos</a>
                        </div>
                    </div>
                </div>

                <div class="hero-frame mt-12 reveal">
                    <div class="relative">
                        <video controls preload="metadata" poster="img/hero-clinica.jpg" playsinline>
                            <source src="./crmpet.mp4" type="video/mp4">
                            Seu navegador não suporta a tag de vídeo.
                        </video>
                        <div class="chip-float glass top-5 left-5 hidden sm:flex">
                            <span class="w-2.5 h-2.5 rounded-full bg-pet-glow animate-pulse"></span>
                            Veja o PetCRM em ação
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- ═════════════ MÓDULOS (ABAS) ═════════════ -->
        <section id="modulos" class="py-20 lg:py-28">
            <div class="container-x">
                <div class="text-center max-w-2xl mx-auto mb-10 reveal">
                    <span class="eyebrow mb-5">Parceiro de confiança</span>
                    <h2 class="h-display text-4xl lg:text-5xl mb-4">Tudo da sua operação, em um só lugar</h2>
                    <p class="text-lg">Escolha um módulo e veja como o PetCRM simplifica a rotina da recepção ao financeiro.</p>
                </div>

                <div class="flex gap-2.5 overflow-x-auto tabs-scroll pb-3 lg:justify-center reveal" role="tablist" aria-label="Módulos do PetCRM">
                    <button class="tab-btn active" role="tab" data-tab="agenda">Agenda &amp; Recepção</button>
                    <button class="tab-btn" role="tab" data-tab="pdv">Caixa (PDV)</button>
                    <button class="tab-btn" role="tab" data-tab="estoque">Estoque</button>
                    <button class="tab-btn" role="tab" data-tab="crm">CRM &amp; Fidelidade</button>
                    <button class="tab-btn" role="tab" data-tab="fiscal">Fiscal</button>
                    <button class="tab-btn" role="tab" data-tab="financeiro">Financeiro</button>
                </div>

                <div class="card mt-6 p-4 sm:p-6 lg:p-8 reveal">
                    <!-- Agenda -->
                    <div class="tab-panel active lg:grid-cols-2 gap-8 items-center" id="tab-agenda" role="tabpanel">
                        <div class="relative rounded-3xl overflow-hidden min-h-[280px]">
                            <img src="img/recepcao-agenda.jpg" alt="Recepção de clínica veterinária atendendo tutora e cachorro" class="w-full h-full object-cover absolute inset-0" loading="lazy">
                            <div class="chip-float glass bottom-4 left-4"><span class="icon-badge !w-9 !h-9 !rounded-xl"><svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3M4 11h16M5 5h14a1 1 0 011 1v14a1 1 0 01-1 1H5a1 1 0 01-1-1V6a1 1 0 011-1z"/></svg></span><span><strong class="block">Agenda do dia</strong>Banho, consulta e vacina</span></div>
                        </div>
                        <div class="space-y-5 lg:pl-4">
                            <h3 class="h-display text-3xl">Recepção organizada, sem conflito de horário</h3>
                            <p>Agende serviços por profissional, acompanhe o status do atendimento e dispare lembretes para o tutor.</p>
                            <ul class="space-y-3">
                                <li class="flex gap-3"><svg class="w-5 h-5 mt-0.5 text-pet-glow flex-none" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg><span><strong class="text-white">Agenda por profissional:</strong> veterinários e tosadores sem sobreposição.</span></li>
                                <li class="flex gap-3"><svg class="w-5 h-5 mt-0.5 text-pet-glow flex-none" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg><span><strong class="text-white">Cadastro de tutor e pet:</strong> histórico completo em um clique.</span></li>
                                <li class="flex gap-3"><svg class="w-5 h-5 mt-0.5 text-pet-glow flex-none" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg><span><strong class="text-white">Do atendimento ao caixa:</strong> o serviço realizado já segue para cobrança.</span></li>
                            </ul>
                        </div>
                    </div>

                    <!-- PDV -->
                    <div class="tab-panel lg:grid-cols-2 gap-8 items-center" id="tab-pdv" role="tabpanel">
                        <div class="relative rounded-3xl overflow-hidden min-h-[280px]">
                            <img src="img/pdv-balcao.jpg" alt="Caixa de pet shop com leitor de código de barras e impressora de cupom" class="w-full h-full object-cover absolute inset-0" loading="lazy">
                            <div class="chip-float glass bottom-4 left-4"><span class="icon-badge !w-9 !h-9 !rounded-xl"><svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 2l1.5 4M3 6h18l-2 12H5L3 6zm6 14a1 1 0 100 2 1 1 0 000-2zm8 0a1 1 0 100 2 1 1 0 000-2z"/></svg></span><span><strong class="block">Venda concluída</strong>Nota enviada no WhatsApp</span></div>
                        </div>
                        <div class="space-y-5 lg:pl-4">
                            <h3 class="h-display text-3xl">Caixa rápido, com nota e fidelidade no mesmo fluxo</h3>
                            <p>Escaneie os itens, aplique promoções automaticamente e finalize. A nota sai direto na impressora configurada ou vai para o WhatsApp do cliente.</p>
                            <ul class="space-y-3">
                                <li class="flex gap-3"><svg class="w-5 h-5 mt-0.5 text-pet-glow flex-none" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg><span><strong class="text-white">Impressão direta:</strong> cupom térmico 80/58 mm sem abrir janelas.</span></li>
                                <li class="flex gap-3"><svg class="w-5 h-5 mt-0.5 text-pet-glow flex-none" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg><span><strong class="text-white">Promoção + cadastro:</strong> o PDV oferece cadastrar o cliente na hora e volta para a venda.</span></li>
                                <li class="flex gap-3"><svg class="w-5 h-5 mt-0.5 text-pet-glow flex-none" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg><span><strong class="text-white">Carrinho híbrido:</strong> produtos e serviços na mesma comanda.</span></li>
                            </ul>
                        </div>
                    </div>

                    <!-- Estoque -->
                    <div class="tab-panel lg:grid-cols-2 gap-8 items-center" id="tab-estoque" role="tabpanel">
                        <div class="relative rounded-3xl overflow-hidden min-h-[280px]">
                            <img src="img/estoque-organizado.jpg" alt="Estoque organizado de pet shop sendo conferido em tablet" class="w-full h-full object-cover absolute inset-0" loading="lazy">
                            <div class="chip-float glass bottom-4 left-4"><span class="icon-badge !w-9 !h-9 !rounded-xl"><svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10"/></svg></span><span><strong class="block">Alerta de validade</strong>Lotes próximos do vencimento</span></div>
                        </div>
                        <div class="space-y-5 lg:pl-4">
                            <h3 class="h-display text-3xl">Estoque preciso, sem perdas por vencimento</h3>
                            <p>Acompanhe validades, quantidades e marcas. Transfira produtos entre unidades e converta fardos e caixas em unidades de venda.</p>
                            <ul class="space-y-3">
                                <li class="flex gap-3"><svg class="w-5 h-5 mt-0.5 text-pet-glow flex-none" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg><span><strong class="text-white">Gestão completa:</strong> cadastro, edição e controle de lotes e validades.</span></li>
                                <li class="flex gap-3"><svg class="w-5 h-5 mt-0.5 text-pet-glow flex-none" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg><span><strong class="text-white">Transferência entre unidades:</strong> fluxo com aprovação por alçada.</span></li>
                                <li class="flex gap-3"><svg class="w-5 h-5 mt-0.5 text-pet-glow flex-none" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg><span><strong class="text-white">Entrada por XML:</strong> importe a NF-e de compra e atualize estoque e contas a pagar.</span></li>
                            </ul>
                        </div>
                    </div>

                    <!-- CRM -->
                    <div class="tab-panel lg:grid-cols-2 gap-8 items-center" id="tab-crm" role="tabpanel">
                        <div class="relative rounded-3xl overflow-hidden min-h-[280px] bg-gradient-to-br from-pet-light to-pet-dark p-6 flex flex-col justify-center gap-4">
                            <div class="glass rounded-2xl p-5 text-white">
                                <div class="flex items-center justify-between mb-3"><strong>Cartão Fidelidade VIP</strong><span class="text-xs px-2 py-1 rounded-full bg-white/15">Nível Ouro</span></div>
                                <div class="grid grid-cols-5 gap-2">
                                    <span class="aspect-square rounded-full bg-white/90"></span><span class="aspect-square rounded-full bg-white/90"></span><span class="aspect-square rounded-full bg-white/90"></span><span class="aspect-square rounded-full bg-white/20"></span><span class="aspect-square rounded-full bg-white/20"></span>
                                    <span class="aspect-square rounded-full bg-white/20"></span><span class="aspect-square rounded-full bg-white/20"></span><span class="aspect-square rounded-full bg-white/20"></span><span class="aspect-square rounded-full bg-white/20"></span><span class="aspect-square rounded-full bg-white/20"></span>
                                </div>
                                <p class="text-xs mt-3 text-white/80">3 de 10 selos &middot; 15% de desconto no próximo ciclo</p>
                            </div>
                            <div class="glass rounded-2xl p-4 text-white text-sm flex items-center gap-3"><span class="w-2.5 h-2.5 rounded-full bg-pet-glow"></span>Promoção Relâmpago aplicada automaticamente no PDV</div>
                        </div>
                        <div class="space-y-5 lg:pl-4">
                            <h3 class="h-display text-3xl">Fidelize o tutor e saiba o retorno de cada promoção</h3>
                            <p>Monte cartões de selos, cashback e promoções por período. Acompanhe o relatório 360° de cada cliente e o ROI de cada campanha.</p>
                            <ul class="space-y-3">
                                <li class="flex gap-3"><svg class="w-5 h-5 mt-0.5 text-pet-glow flex-none" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg><span><strong class="text-white">Regras flexíveis:</strong> ciclos, carência, limites e cartão personalizado.</span></li>
                                <li class="flex gap-3"><svg class="w-5 h-5 mt-0.5 text-pet-glow flex-none" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg><span><strong class="text-white">Relatório CRM 360°:</strong> compras, pontos, cashback e promoções usadas.</span></li>
                                <li class="flex gap-3"><svg class="w-5 h-5 mt-0.5 text-pet-glow flex-none" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg><span><strong class="text-white">Vendas ativas:</strong> reposição de ração e lembretes de recompra.</span></li>
                            </ul>
                        </div>
                    </div>

                    <!-- Fiscal -->
                    <div class="tab-panel lg:grid-cols-2 gap-8 items-center" id="tab-fiscal" role="tabpanel">
                        <div class="relative rounded-3xl overflow-hidden min-h-[280px] bg-pet-surface2 p-6 flex flex-col justify-center gap-3">
                            <div class="glass rounded-2xl p-4 text-white flex items-center justify-between"><span><strong class="block">NFC-e #1042</strong><span class="text-xs text-white/70">Produtos &middot; Série 1</span></span><span class="text-xs font-bold px-3 py-1 rounded-full bg-emerald-400/20 text-emerald-300">AUTORIZADA</span></div>
                            <div class="glass rounded-2xl p-4 text-white flex items-center justify-between"><span><strong class="block">NFS-e #2087</strong><span class="text-xs text-white/70">Consulta veterinária</span></span><span class="text-xs font-bold px-3 py-1 rounded-full bg-emerald-400/20 text-emerald-300">AUTORIZADA</span></div>
                            <div class="glass rounded-2xl p-4 text-white flex items-center justify-between"><span><strong class="block">NFC-e #1043</strong><span class="text-xs text-white/70">NCM a corrigir &middot; 1 clique</span></span><span class="text-xs font-bold px-3 py-1 rounded-full bg-amber-400/20 text-amber-300">PENDENTE</span></div>
                        </div>
                        <div class="space-y-5 lg:pl-4">
                            <h3 class="h-display text-3xl">Fiscal que acompanha a venda, sem travar o caixa</h3>
                            <p>Carrinhos mistos geram automaticamente NFC-e para mercadorias e NFS-e para serviços. Erros cadastrais viram alertas simples no Cockpit Fiscal.</p>
                            <ul class="space-y-3">
                                <li class="flex gap-3"><svg class="w-5 h-5 mt-0.5 text-pet-glow flex-none" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg><span><strong class="text-white">Matriz tributária automática:</strong> CFOP, CSOSN, ISS, PIS/COFINS e IBS/CBS.</span></li>
                                <li class="flex gap-3"><svg class="w-5 h-5 mt-0.5 text-pet-glow flex-none" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg><span><strong class="text-white">Correção em 1 clique:</strong> retransmissão em lote das notas retidas.</span></li>
                                <li class="flex gap-3"><svg class="w-5 h-5 mt-0.5 text-pet-glow flex-none" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg><span><strong class="text-white">Portal do contador:</strong> perfil restrito, auditoria e pacote mensal de XMLs.</span></li>
                            </ul>
                        </div>
                    </div>

                    <!-- Financeiro -->
                    <div class="tab-panel lg:grid-cols-2 gap-8 items-center" id="tab-financeiro" role="tabpanel">
                        <div class="relative rounded-3xl overflow-hidden min-h-[280px] bg-pet-surface2 p-6 flex flex-col justify-end">
                            <div class="flex items-end gap-2 h-40 mb-5" aria-hidden="true">
                                <span class="flex-1 rounded-t-lg bg-pet-light/70" style="height:38%"></span><span class="flex-1 rounded-t-lg bg-pet-light/70" style="height:62%"></span><span class="flex-1 rounded-t-lg bg-pet-light/70" style="height:48%"></span><span class="flex-1 rounded-t-lg bg-pet-light/70" style="height:78%"></span><span class="flex-1 rounded-t-lg bg-pet-light/70" style="height:55%"></span><span class="flex-1 rounded-t-lg bg-pet-light" style="height:92%"></span><span class="flex-1 rounded-t-lg bg-pet-light/70" style="height:70%"></span>
                            </div>
                            <div class="grid grid-cols-3 gap-3 text-white">
                                <div class="glass rounded-xl p-3"><span class="text-xs text-white/70 block">Receita</span><strong>DRE</strong></div>
                                <div class="glass rounded-xl p-3"><span class="text-xs text-white/70 block">Curva</span><strong>ABC</strong></div>
                                <div class="glass rounded-xl p-3"><span class="text-xs text-white/70 block">Exportar</span><strong>PDF/CSV</strong></div>
                            </div>
                        </div>
                        <div class="space-y-5 lg:pl-4">
                            <h3 class="h-display text-3xl">Insights financeiros prontos para apresentar</h3>
                            <p>DRE gerencial, curva ABC, margem por categoria, meios de pagamento e projeção do mês. Extraia em PDF, Excel ou em modo apresentação.</p>
                            <ul class="space-y-3">
                                <li class="flex gap-3"><svg class="w-5 h-5 mt-0.5 text-pet-glow flex-none" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg><span><strong class="text-white">Visão por unidade ou rede:</strong> compare lojas e períodos.</span></li>
                                <li class="flex gap-3"><svg class="w-5 h-5 mt-0.5 text-pet-glow flex-none" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg><span><strong class="text-white">Modo apresentação:</strong> slides prontos para reunião com sócios.</span></li>
                                <li class="flex gap-3"><svg class="w-5 h-5 mt-0.5 text-pet-glow flex-none" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg><span><strong class="text-white">Contas a pagar:</strong> despesas fixas e fornecedores no mesmo painel.</span></li>
                            </ul>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- ═════════════ NA PRÁTICA (BENTO) ═════════════ -->
        <section id="historias" class="py-20 lg:py-28">
            <div class="container-x">
                <div class="flex flex-col lg:flex-row lg:items-end lg:justify-between gap-6 mb-10 reveal">
                    <h2 class="h-display text-4xl lg:text-5xl max-w-xl">Rotina real,<br><span class="accent-text">resolvida na prática.</span></h2>
                    <div class="max-w-md">
                        <p class="mb-4">Situações do dia a dia de uma clínica e como o PetCRM entra em cena para resolvê-las.</p>
                        <a href="https://wa.me/554198564337?text=Ol%C3%A1!%20Gostaria%20de%20solicitar%20uma%20demonstra%C3%A7%C3%A3o%20do%20PetCRM." target="_blank" rel="noopener" class="btn-ghost !py-2.5 text-sm">Quero ver na minha clínica</a>
                    </div>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-6 gap-4 lg:gap-5">
                    <!-- Linha 1-2: foto alta + 2 cards; abaixo deles, card largo com foto -->
                    <article class="card md:col-span-2 md:row-span-2 relative overflow-hidden min-h-[380px] reveal">
                        <img src="img/consulta-gato.jpg" alt="Veterinária examinando um gato em consulta" class="absolute inset-0 w-full h-full object-cover" loading="lazy">
                        <div class="absolute inset-0 bg-gradient-to-t from-pet-ink via-pet-ink/40 to-transparent"></div>
                        <div class="absolute bottom-0 p-6 text-white">
                            <span class="eyebrow mb-3">Clínica</span>
                            <h3 class="text-xl font-extrabold leading-snug">Prontuário e histórico do pet ao alcance da consulta</h3>
                        </div>
                    </article>

                    <article class="card-light md:col-span-2 p-7 flex flex-col justify-between min-h-[200px] reveal" style="transition-delay:.05s">
                        <span class="text-xs font-extrabold tracking-widest uppercase opacity-70">Balcão</span>
                        <div>
                            <h3 class="text-xl font-extrabold leading-snug mb-2 text-pet-ink">Cliente não cadastrado em promoção?</h3>
                            <p class="text-pet-ink/80 text-sm">O PDV pergunta, abre o cadastro e devolve a venda com o cliente já selecionado.</p>
                        </div>
                    </article>

                    <article class="card md:col-span-2 p-7 flex flex-col justify-between min-h-[200px] reveal" style="transition-delay:.1s">
                        <span class="icon-badge"><svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M17 8h2a2 2 0 012 2v6a2 2 0 01-2 2h-2v4l-4-4H9a2 2 0 01-2-2v-1m-2-1l-4 4V5a2 2 0 012-2h9a2 2 0 012 2v6a2 2 0 01-2 2H5z"/></svg></span>
                        <div>
                            <h3 class="text-lg font-extrabold text-white leading-snug mb-2">Nota no WhatsApp em segundos</h3>
                            <p class="text-sm">Resumo da venda, chave de acesso e link do DANFE enviados ao tutor.</p>
                        </div>
                    </article>

                    <article class="card md:col-span-4 overflow-hidden grid sm:grid-cols-2 reveal" style="transition-delay:.15s">
                        <div class="p-7 sm:p-8 flex flex-col justify-center">
                            <span class="eyebrow mb-4 self-start">Gestão multiunidade</span>
                            <h3 class="text-2xl font-extrabold text-white leading-snug mb-3">Matriz e filiais sob o mesmo comando</h3>
                            <p class="text-sm">Alterne entre unidades, compare resultados e transfira estoque com aprovação por alçada.</p>
                        </div>
                        <div class="relative min-h-[240px]">
                            <img src="img/equipe-gestao.jpg" alt="Equipe da clínica analisando resultados no notebook" class="absolute inset-0 w-full h-full object-cover object-center" loading="lazy">
                            <div class="absolute inset-0 bg-gradient-to-r from-pet-surface/70 via-transparent to-transparent hidden sm:block"></div>
                        </div>
                    </article>

                    <!-- Linha 3: dois cards completando as 6 colunas -->
                    <article class="card md:col-span-3 p-7 flex flex-col justify-between min-h-[200px] reveal" style="transition-delay:.05s">
                        <span class="icon-badge"><svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg></span>
                        <div>
                            <h3 class="text-lg font-extrabold text-white leading-snug mb-2">Fechamento do mês sem susto</h3>
                            <p class="text-sm">DRE, margem por categoria e projeção prontos para decidir com dados.</p>
                        </div>
                    </article>

                    <article class="card md:col-span-3 p-7 flex flex-col justify-between min-h-[200px] reveal" style="transition-delay:.1s">
                        <span class="icon-badge"><svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10"/></svg></span>
                        <div>
                            <h3 class="text-lg font-extrabold text-white leading-snug mb-2">Estoque sem perda por vencimento</h3>
                            <p class="text-sm">Alertas de validade e entrada por XML atualizando estoque e contas a pagar.</p>
                        </div>
                    </article>
                </div>
            </div>
        </section>

        <!-- ═════════════ NÚMEROS ═════════════ -->
        <section id="numeros" class="py-20 lg:py-28">
            <div class="container-x">
                <div class="text-center max-w-2xl mx-auto mb-12 reveal">
                    <h2 class="h-display text-4xl lg:text-5xl mb-4">Um nome de confiança na gestão pet</h2>
                    <p class="text-lg">Construído para a rotina de quem cuida: do balcão ao contador.</p>
                </div>
                <div class="grid grid-cols-2 lg:grid-cols-4 gap-4 sm:gap-8 max-w-4xl mx-auto">
                    <div class="stat-circle reveal"><strong class="text-3xl sm:text-5xl font-extrabold text-white"><span data-count="6">6</span></strong><span class="text-xs sm:text-sm mt-1">módulos integrados</span></div>
                    <div class="stat-circle reveal" style="transition-delay:.05s"><strong class="text-3xl sm:text-5xl font-extrabold text-white"><span data-count="2">2</span></strong><span class="text-xs sm:text-sm mt-1">notas por venda híbrida<br>(NFC-e + NFS-e)</span></div>
                    <div class="stat-circle reveal" style="transition-delay:.1s"><strong class="text-3xl sm:text-5xl font-extrabold text-white"><span data-count="10" data-suffix="k+">10k+</span></strong><span class="text-xs sm:text-sm mt-1">tutores por unidade<br>com fluidez</span></div>
                    <div class="stat-circle reveal" style="transition-delay:.15s"><strong class="text-3xl sm:text-5xl font-extrabold text-white"><span data-count="100" data-suffix="%">100%</span></strong><span class="text-xs sm:text-sm mt-1">acesso por função<br>(RBAC)</span></div>
                </div>
            </div>
        </section>

        <!-- ═════════════ COMO FUNCIONA ═════════════ -->
        <section id="processo" class="py-20 lg:py-28">
            <div class="container-x">
                <div class="flex flex-col lg:flex-row lg:items-end lg:justify-between gap-6 mb-10 reveal">
                    <h2 class="h-display text-4xl lg:text-5xl max-w-md">Tornamos o processo <span class="accent-text">simples.</span></h2>
                    <p class="max-w-md">Da implantação ao uso diário, sem complicação e com acompanhamento direto.</p>
                </div>

                <div class="grid lg:grid-cols-5 gap-5">
                    <div class="lg:col-span-3 card overflow-hidden relative min-h-[360px] reveal">
                        <img src="img/hero-clinica.jpg" alt="Veterinária com tablet atendendo um golden retriever" class="absolute inset-0 w-full h-full object-cover object-right" loading="lazy">
                        <div class="absolute inset-0 bg-gradient-to-t from-pet-ink/90 via-transparent to-transparent"></div>
                        <div class="absolute bottom-0 p-7 text-white max-w-md">
                            <h3 class="text-2xl font-extrabold mb-2">Tecnologia blindada, dados protegidos</h3>
                            <p class="text-white/80 text-sm">Senhas com hashing irreversível, chave individual por usuário e proteção contra tentativas automatizadas de invasão.</p>
                        </div>
                    </div>

                    <div class="lg:col-span-2 grid gap-5">
                        <div class="card feature-tile p-6 reveal" style="transition-delay:.05s">
                            <div class="flex items-start gap-4">
                                <span class="icon-badge flex-none font-extrabold">1</span>
                                <div><h3 class="text-white font-extrabold mb-1">Fale com a gente</h3><p class="text-sm">Solicite uma demonstração pelo WhatsApp e conte como funciona sua clínica.</p></div>
                            </div>
                        </div>
                        <div class="card feature-tile p-6 reveal" style="transition-delay:.1s">
                            <div class="flex items-start gap-4">
                                <span class="icon-badge flex-none font-extrabold">2</span>
                                <div><h3 class="text-white font-extrabold mb-1">Configure equipe e unidades</h3><p class="text-sm">Defina funções (Gerente, Veterinário, Atendente, Contador) e permissões por módulo.</p></div>
                            </div>
                        </div>
                        <div class="card feature-tile p-6 reveal" style="transition-delay:.15s">
                            <div class="flex items-start gap-4">
                                <span class="icon-badge flex-none font-extrabold">3</span>
                                <div><h3 class="text-white font-extrabold mb-1">Opere e acompanhe</h3><p class="text-sm">Venda, agende e fidelize. Os relatórios mostram o resultado em tempo real.</p></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- ═════════════ FAQ ═════════════ -->
        <section id="faq" class="py-20 lg:py-28">
            <div class="container-x">
                <div class="text-center max-w-2xl mx-auto mb-12 reveal">
                    <h2 class="h-display text-4xl lg:text-5xl mb-4">Perguntas frequentes</h2>
                    <p class="text-lg">Reunimos as dúvidas mais comuns antes de começar.</p>
                </div>

                <div class="grid lg:grid-cols-5 gap-6 items-start">
                    <div class="lg:col-span-2 card-light p-7 lg:sticky lg:top-28 reveal">
                        <span class="inline-grid place-items-center w-11 h-11 rounded-full bg-pet-ink/20 mb-4">
                            <svg class="w-5 h-5 text-pet-ink" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M8.228 9c.549-1.165 2.03-2 3.772-2 2.21 0 4 1.343 4 3 0 1.4-1.278 2.575-3.006 2.907-.542.104-.994.54-.994 1.093m0 3h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                        </span>
                        <h3 class="text-2xl font-extrabold text-pet-ink leading-snug mb-3">Ficou com alguma dúvida?</h3>
                        <p class="text-pet-ink/80 mb-6">Nossa equipe responde direto no WhatsApp e mostra o sistema funcionando para o seu cenário.</p>
                        <a href="https://wa.me/554198564337?text=Ol%C3%A1!%20Tenho%20uma%20d%C3%BAvida%20sobre%20o%20PetCRM." target="_blank" rel="noopener" class="inline-flex items-center gap-2 bg-pet-ink text-white font-bold px-6 py-3 rounded-full hover:bg-pet-dark transition-colors">Falar no WhatsApp</a>
                    </div>

                    <div class="lg:col-span-3 space-y-3 reveal">
                        <details class="faq" open>
                            <summary>Preciso instalar algum programa?<span class="faq-icon"><svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" d="M12 5v14M5 12h14"/></svg></span></summary>
                            <div class="faq-body">Não. O PetCRM é web: basta acessar pelo navegador, no computador do balcão, no notebook do gestor ou no celular.</div>
                        </details>
                        <details class="faq">
                            <summary>Funciona para mais de uma unidade?<span class="faq-icon"><svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" d="M12 5v14M5 12h14"/></svg></span></summary>
                            <div class="faq-body">Sim. Você alterna entre unidades, enxerga a rede consolidada e controla transferências de estoque entre lojas, com regras de alçada.</div>
                        </details>
                        <details class="faq">
                            <summary>E a emissão de nota fiscal?<span class="faq-icon"><svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" d="M12 5v14M5 12h14"/></svg></span></summary>
                            <div class="faq-body">O módulo fiscal separa mercadorias (NFC-e) e serviços (NFS-e), aplica a matriz tributária automaticamente e retém erros cadastrais numa fila, sem bloquear o caixa. Atualmente opera em ambiente de homologação.</div>
                        </details>
                        <details class="faq">
                            <summary>Posso limitar o que cada funcionário acessa?<span class="faq-icon"><svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" d="M12 5v14M5 12h14"/></svg></span></summary>
                            <div class="faq-body">Sim. Cada usuário tem função e permissões por módulo (Gerente, Veterinário, Atendente, Contador), editáveis a qualquer momento.</div>
                        </details>
                        <details class="faq">
                            <summary>Meus dados estão seguros?<span class="faq-icon"><svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" d="M12 5v14M5 12h14"/></svg></span></summary>
                            <div class="faq-body">As senhas usam hashing de via única, cada usuário tem credencial própria e há proteção contra tentativas de força bruta. As ações fiscais sensíveis ficam numa trilha de auditoria encadeada.</div>
                        </details>
                        <details class="faq">
                            <summary>Como solicito uma demonstração?<span class="faq-icon"><svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" d="M12 5v14M5 12h14"/></svg></span></summary>
                            <div class="faq-body">Clique em “Solicitar demonstração” e fale com a gente pelo WhatsApp. Mostramos o sistema com o cenário da sua clínica.</div>
                        </details>
                    </div>
                </div>
            </div>
        </section>

        <!-- ═════════════ CTA FINAL ═════════════ -->
        <section class="py-16 lg:py-24">
            <div class="container-x">
                <div class="cta-banner px-6 py-16 sm:py-20 text-center reveal">
                    <svg class="paw-deco w-40 h-40 -left-6 -bottom-8 rotate-[-18deg]" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2c-1.1 0-2 .9-2 2s.9 2 2 2 2-.9 2-2-.9-2-2-2zm-5 3c-1.1 0-2 .9-2 2s.9 2 2 2 2-.9 2-2-.9-2-2-2zm10 0c-1.1 0-2 .9-2 2s.9 2 2 2 2-.9 2-2-.9-2-2-2zm-5 6c-3.87 0-7 3.13-7 7 0 1.1.9 2 2 2h10c1.1 0 2-.9 2-2 0-3.87-3.13-7-7-7z"/></svg>
                    <svg class="paw-deco w-52 h-52 -right-8 -top-10 rotate-[20deg]" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2c-1.1 0-2 .9-2 2s.9 2 2 2 2-.9 2-2-.9-2-2-2zm-5 3c-1.1 0-2 .9-2 2s.9 2 2 2 2-.9 2-2-.9-2-2-2zm10 0c-1.1 0-2 .9-2 2s.9 2 2 2 2-.9 2-2-.9-2-2-2zm-5 6c-3.87 0-7 3.13-7 7 0 1.1.9 2 2 2h10c1.1 0 2-.9 2-2 0-3.87-3.13-7-7-7z"/></svg>
                    <div class="relative">
                        <h2 class="h-display text-4xl sm:text-5xl mb-4">Pronto para ter seu<br>pet shop sob controle?</h2>
                        <p class="text-lg max-w-xl mx-auto mb-8">Fale com a gente agora e veja o PetCRM funcionando para a sua clínica.</p>
                        <a href="https://wa.me/554198564337?text=Ol%C3%A1!%20Estou%20no%20site%20e%20quero%20come%C3%A7ar%20a%20usar%20o%20PetCRM." target="_blank" rel="noopener" class="btn-primary !px-9 !py-4 text-lg">Começar agora com PetCRM</a>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <!-- ═════════════ RODAPÉ ═════════════ -->
    <footer class="border-t border-pet-line pt-14 pb-8 bg-pet-ink/60">
        <div class="container-x">
            <div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-10 mb-12">
                <div>
                    <a href="#topo" class="flex items-center gap-2.5 text-white font-extrabold text-xl mb-4">
                        <span class="grid place-items-center w-9 h-9 rounded-full bg-pet-light"><svg class="w-5 h-5 text-white" fill="currentColor" viewBox="0 0 24 24"><path d="M12 2c-1.1 0-2 .9-2 2s.9 2 2 2 2-.9 2-2-.9-2-2-2zm-5 3c-1.1 0-2 .9-2 2s.9 2 2 2 2-.9 2-2-.9-2-2-2zm10 0c-1.1 0-2 .9-2 2s.9 2 2 2 2-.9 2-2-.9-2-2-2zm-5 6c-3.87 0-7 3.13-7 7 0 1.1.9 2 2 2h10c1.1 0 2-.9 2-2 0-3.87-3.13-7-7-7z"/></svg></span>
                        PetCRM
                    </a>
                    <p class="text-sm max-w-xs">Gestão completa e simplificada para clínicas veterinárias e pet shops.</p>
                </div>
                <div>
                    <h4 class="text-white font-bold mb-4">Produto</h4>
                    <ul class="space-y-2.5 text-sm">
                        <li><a href="#modulos" class="hover:text-white transition-colors">Módulos</a></li>
                        <li><a href="#historias" class="hover:text-white transition-colors">Na prática</a></li>
                        <li><a href="#processo" class="hover:text-white transition-colors">Como funciona</a></li>
                    </ul>
                </div>
                <div>
                    <h4 class="text-white font-bold mb-4">Acesso</h4>
                    <ul class="space-y-2.5 text-sm">
                        <li><a href="sys/login.php" class="hover:text-white transition-colors">Entrar no sistema</a></li>
                        <li><a href="#faq" class="hover:text-white transition-colors">Perguntas frequentes</a></li>
                    </ul>
                </div>
                <div>
                    <h4 class="text-white font-bold mb-4">Contato</h4>
                    <ul class="space-y-2.5 text-sm">
                        <li><a href="https://wa.me/554198564337" target="_blank" rel="noopener" class="hover:text-white transition-colors">WhatsApp: (41) 9856-4337</a></li>
                    </ul>
                </div>
            </div>
            <div class="border-t border-pet-line pt-6 text-sm flex flex-col sm:flex-row justify-between gap-2">
                <span>&copy; <?php echo date('Y'); ?> PetCRM. Todos os direitos reservados.</span>
                <span>Feito com cuidado para quem cuida de pets.</span>
            </div>
        </div>
    </footer>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            // Navegação: estado ao rolar
            var nav = document.getElementById('site-nav');
            function onScroll() { nav.classList.toggle('nav-scrolled', window.scrollY > 24); }
            onScroll();
            window.addEventListener('scroll', onScroll, { passive: true });

            // Menu mobile
            var toggle = document.getElementById('menu-toggle');
            var menu = document.getElementById('mobile-menu');
            toggle.addEventListener('click', function () {
                var open = menu.classList.toggle('hidden') === false;
                toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            });
            menu.querySelectorAll('a').forEach(function (a) {
                a.addEventListener('click', function () { menu.classList.add('hidden'); toggle.setAttribute('aria-expanded', 'false'); });
            });

            // Abas de módulos
            var tabs = document.querySelectorAll('.tab-btn');
            var panels = document.querySelectorAll('.tab-panel');
            tabs.forEach(function (btn) {
                btn.addEventListener('click', function () {
                    tabs.forEach(function (b) { b.classList.remove('active'); b.setAttribute('aria-selected', 'false'); });
                    panels.forEach(function (p) { p.classList.remove('active'); });
                    btn.classList.add('active');
                    btn.setAttribute('aria-selected', 'true');
                    var alvo = document.getElementById('tab-' + btn.dataset.tab);
                    if (alvo) alvo.classList.add('active');
                });
            });

            // FAQ: mantém apenas um item aberto por vez
            var faqs = document.querySelectorAll('details.faq');
            faqs.forEach(function (d) {
                d.addEventListener('toggle', function () {
                    if (d.open) faqs.forEach(function (o) { if (o !== d) o.open = false; });
                });
            });

            // Revelar ao rolar
            var reveals = document.querySelectorAll('.reveal');
            if ('IntersectionObserver' in window) {
                var io = new IntersectionObserver(function (entries) {
                    entries.forEach(function (e) {
                        if (e.isIntersecting) { e.target.classList.add('in'); io.unobserve(e.target); }
                    });
                }, { threshold: 0.12, rootMargin: '0px 0px -40px 0px' });
                reveals.forEach(function (el) { io.observe(el); });
            } else {
                reveals.forEach(function (el) { el.classList.add('in'); });
            }

            // Contadores animados
            var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            var counters = document.querySelectorAll('[data-count]');
            function runCounter(el) {
                var fim = parseInt(el.dataset.count, 10);
                var suf = el.dataset.suffix || '';
                if (reduce) { el.textContent = fim + suf; return; }
                var ini = null;
                function step(ts) {
                    if (ini === null) ini = ts;
                    var p = Math.min((ts - ini) / 1200, 1);
                    el.textContent = Math.round(fim * (1 - Math.pow(1 - p, 3))) + suf;
                    if (p < 1) requestAnimationFrame(step);
                }
                requestAnimationFrame(step);
            }
            if ('IntersectionObserver' in window) {
                var ioC = new IntersectionObserver(function (entries) {
                    entries.forEach(function (e) {
                        if (e.isIntersecting) { runCounter(e.target); ioC.unobserve(e.target); }
                    });
                }, { threshold: 0.6 });
                counters.forEach(function (c) { ioC.observe(c); });
            }
        });
    </script>
</body>
</html>
