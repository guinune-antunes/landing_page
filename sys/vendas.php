<?php
require_once 'includes/verifica_login.php';
require_once 'conexao.php';
require_once __DIR__ . '/includes/unidades.php';
require_once __DIR__ . '/includes/motor_fiscal.php';
require_once __DIR__ . '/includes/motor_fidelidade.php';

// Confirma a loja
$id_loja = $_SESSION['instituicao_id'] ?? null;
if (!$id_loja) {
    die("Sessão expirada. Faça login novamente.");
}

$id_loja_fid_pdv = obterInstituicaoFidelidade($pdo, (int)$id_loja);
$cfgAtividadesPdv = crmObterConfigPontuacaoAtividades($pdo, (int)$id_loja_fid_pdv);
$isGestorPdv = in_array($_SESSION['usuario_cargo'] ?? '', ['Gerente', 'Admin'], true);

$cfgFiscalPdv = fiscalObterConfigLoja($pdo, (int)$id_loja);
$impressorasPdv = fiscalListarImpressorasSistema();
$impressoraAtivaNome = $cfgFiscalPdv['impressora_nome'] ?? 'EPSON TM-T20X Receipt (Térmica 80mm)';
$impressoraAtivaLargura = (int)($cfgFiscalPdv['impressora_largura_mm'] ?? 80);

$pageTitle = 'PDV - Vendas';
$paginaAtiva = 'vendas';
include 'includes/_head.php';

// Suporte para pré-seleção vindo do CRM de Reposição
$cliente_selecionado = isset($_GET['cliente_id']) ? (int)$_GET['cliente_id'] : 0;
$produto_selecionado = isset($_GET['produto_id']) ? (int)$_GET['produto_id'] : 0;
$prodPreload = null;
if ($produto_selecionado > 0) {
    $stmtPre = $pdo->prepare("SELECT id, nome_produto, preco_venda FROM produtos WHERE id = ?");
    $stmtPre->execute([$produto_selecionado]);
    $prodPreload = $stmtPre->fetch(PDO::FETCH_ASSOC);
}

// Busca amostra inicial de clientes (para carregamento instantâneo mesmo com 10k+ cadastros; demais vêm via Select2 AJAX)
$ids_clientes = obterInstituicoesClientes($pdo, (int)$id_loja);
$in_cli = implode(',', array_fill(0, count($ids_clientes), '?'));
$sql_clientes = "SELECT id, nome_completo, telefone FROM clientes WHERE instituicao_id IN ($in_cli) ORDER BY id DESC LIMIT 30";
$stmt_clientes = $pdo->prepare($sql_clientes);
$stmt_clientes->execute($ids_clientes);
$clientes = $stmt_clientes->fetchAll(PDO::FETCH_ASSOC);

if ($cliente_selecionado > 0) {
    $jaNaLista = false;
    foreach ($clientes as $ce) {
        if ((int)$ce['id'] === $cliente_selecionado) {
            $jaNaLista = true;
            break;
        }
    }
    if (!$jaNaLista) {
        $stSel = $pdo->prepare("SELECT id, nome_completo, telefone FROM clientes WHERE id = ? AND instituicao_id IN ($in_cli) LIMIT 1");
        $stSel->execute(array_merge([$cliente_selecionado], $ids_clientes));
        $rowSel = $stSel->fetch(PDO::FETCH_ASSOC);
        if ($rowSel) {
            array_unshift($clientes, $rowSel);
        }
    }
}

// =========================================================================
// CORREÇÃO: A linha abaixo havia sido apagada acidentalmente!
$sql_produtos = "SELECT * FROM produtos WHERE instituicao_id = ? AND quantidade_estoque > 0 ORDER BY nome_produto ASC";
$stmt_produtos = $pdo->prepare($sql_produtos);
$stmt_produtos->execute([$id_loja]);
$produtos = $stmt_produtos->fetchAll(PDO::FETCH_ASSOC);

// Busca os Produtos Rápidos (Agora puxando os 12 mais novos, incluindo as rações!)
$sql_rapidos = "SELECT * FROM produtos WHERE instituicao_id = ? AND quantidade_estoque > 0 ORDER BY id DESC LIMIT 12";
$stmt_rapidos = $pdo->prepare($sql_rapidos);
$stmt_rapidos->execute([$id_loja]);
$produtosRapidos = $stmt_rapidos->fetchAll(PDO::FETCH_ASSOC);

// Busca Serviços do Catálogo da Loja (para vinculação real com regras modulares e venda_itens.servico_id)
$stServPdv = $pdo->prepare("SELECT id, nome_servico, preco_padrao FROM servicos WHERE instituicao_id = ? ORDER BY nome_servico ASC");
$stServPdv->execute([$id_loja]);
$servicosCatalogo = $stServPdv->fetchAll(PDO::FETCH_ASSOC);
// =========================================================================
?>

<?php include 'includes/_sidebar.php'; ?>

<div class="main-area">
    <div class="content-wrapper">
        <?php include 'includes/_header.php'; ?>

        <main class="main-content">
            
            <div class="pdv-container">
                
                <div class="pdv-left-panel">
                    
                    <div class="product-search-area">
                        <div style="display: grid; grid-template-columns: 1.3fr 1fr; gap: 10px; align-items: end;">
                            <div class="form-group" style="margin-bottom: 0;">
                                <label><i class="fas fa-search"></i> Pesquisar Produto / Serviço (Select2)</label>
                                <select id="pdv-search-select2" data-no-auto-select2="1" style="width: 100%;"></select>
                            </div>
                            <div class="form-group" style="margin-bottom: 0;">
                                <label><i class="fas fa-barcode"></i> Leitor Código / Enter</label>
                                <input type="text" id="pdv-search" class="form-control" placeholder="Bipe o código + Enter..." autofocus autocomplete="off">
                            </div>
                        </div>
                    </div>

                    <h4 style="margin-bottom: 5px; color: #555; padding-left: 5px;">Serviços & Produtos Rápidos</h4>
                    
                    <div class="services-container">

                        <?php if (!empty($servicosCatalogo)): ?>
                            <?php foreach ($servicosCatalogo as $sv): ?>
                                <div class="service-list-item" onclick="adicionarServicoCatalogo(<?php echo (int)$sv['id']; ?>, '<?php echo addslashes($sv['nome_servico']); ?>', <?php echo (float)$sv['preco_padrao']; ?>)">
                                    <div class="service-info">
                                        <div class="service-icon"><i class="fas fa-cut"></i></div>
                                        <div class="service-details">
                                            <h4><?php echo htmlspecialchars($sv['nome_servico']); ?></h4>
                                            <small>Serviço do Catálogo #<?php echo (int)$sv['id']; ?></small>
                                        </div>
                                    </div>
                                    <div class="service-price">R$ <?php echo number_format($sv['preco_padrao'], 2, ',', '.'); ?></div>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div class="service-list-item" onclick="adicionarServicoAvulso('Banho - Pequeno', 50.00)">
                                <div class="service-info">
                                    <div class="service-icon"><i class="fas fa-bath"></i></div>
                                    <div class="service-details">
                                        <h4>Banho (Pequeno Porte)</h4>
                                        <small>Serviço Avulso</small>
                                    </div>
                                </div>
                                <div class="service-price">R$ 50,00</div>
                            </div>

                            <div class="service-list-item" onclick="adicionarServicoAvulso('Banho - Grande', 80.00)">
                                <div class="service-info">
                                    <div class="service-icon"><i class="fas fa-shower"></i></div>
                                    <div class="service-details">
                                        <h4>Banho (Grande Porte)</h4>
                                        <small>Serviço Avulso</small>
                                    </div>
                                </div>
                                <div class="service-price">R$ 80,00</div>
                            </div>

                            <div class="service-list-item" onclick="adicionarServicoAvulso('Tosa Higiênica', 40.00)">
                                <div class="service-info">
                                    <div class="service-icon"><i class="fas fa-cut"></i></div>
                                    <div class="service-details">
                                        <h4>Tosa Higiênica</h4>
                                        <small>Serviço Avulso</small>
                                    </div>
                                </div>
                                <div class="service-price">R$ 40,00</div>
                            </div>

                            <div class="service-list-item" onclick="adicionarServicoAvulso('Consulta Veterinária', 120.00)">
                                <div class="service-info">
                                    <div class="service-icon" style="background:#ffebee; color:#e74c3c;"><i class="fas fa-user-md"></i></div>
                                    <div class="service-details">
                                        <h4>Consulta Veterinária</h4>
                                        <small>Clínica</small>
                                    </div>
                                </div>
                                <div class="service-price">R$ 120,00</div>
                            </div>
                        <?php endif; ?>

                        <hr style="border: 0; border-top: 1px dashed #ddd; margin: 10px 0;">

                        <?php foreach ($produtosRapidos as $prod): ?>
                            <div class="service-list-item" onclick="adicionarAoCarrinho(<?php echo $prod['id']; ?>, '<?php echo addslashes($prod['nome_produto']); ?>', <?php echo $prod['preco_venda']; ?>)">
                                <div class="service-info">
                                    <div class="service-icon" style="background:#e3f2fd; color:#3498db;"><i class="fas fa-box"></i></div>
                                    <div class="service-details">
                                        <h4><?php echo htmlspecialchars($prod['nome_produto']); ?></h4>
                                        <small>Estoque: <?php echo $prod['quantidade_estoque']; ?> un</small>
                                    </div>
                                </div>
                                <div class="service-price">R$ <?php echo number_format($prod['preco_venda'], 2, ',', '.'); ?></div>
                            </div>
                        <?php endforeach; ?>

                    </div>
                </div>

                <div class="pdv-right-panel">
                    <div class="ticket-header">
                        <div class="ticket-header-top" style="gap: 8px; flex-wrap: wrap;">
                            <span><i class="fas fa-shopping-cart"></i> PDV</span>
                            <div style="display: flex; align-items: center; gap: 6px;">
                                <button type="button" class="btn-close-register" id="btn-abrir-config-impressora" title="Impressora Configurada: <?php echo htmlspecialchars($impressoraAtivaNome); ?>" style="background: rgba(13, 148, 136, 0.14); color: #0d9488; border: 1px solid rgba(13, 148, 136, 0.35);">
                                    <i class="fas fa-print"></i> <span id="badge-impressora-topo"><?php echo (int)$impressoraAtivaLargura; ?>mm</span>
                                </button>
                                <button class="btn-close-register" id="btn-fechar-caixa">
                                    <i class="fas fa-file-invoice-dollar"></i> Fechar Caixa
                                </button>
                            </div>
                        </div>
                        <?php if (!empty($_GET['restaurar_carrinho']) && $cliente_selecionado > 0): ?>
                            <div id="pdv-retorno-cadastro-msg" style="background: rgba(16, 185, 129, 0.15); border: 1px solid #10b981; color: #047857; padding: 7px 10px; border-radius: 8px; font-size: 0.78rem; font-weight: 700; margin-bottom: 8px;">
                                <i class="fas fa-check-circle"></i> Cliente cadastrado e selecionado! Produtos restaurados no carrinho.
                            </div>
                        <?php endif; ?>
                        <div class="client-selector" style="display: flex; gap: 6px; align-items: center;">
                            <div style="flex: 1; min-width: 0;">
                                <select id="pdv-cliente" data-no-auto-select2="1" data-s2-allow-clear="1" data-placeholder="Cliente Balcão (Digite nome, WhatsApp ou pet...)">
                                    <option value="" data-telefone="" data-nome="">Cliente Balcão (Não Identificado)</option>
                                    <?php foreach ($clientes as $c): ?>
                                        <option value="<?php echo $c['id']; ?>" <?php echo ($cliente_selecionado == $c['id']) ? 'selected' : ''; ?> data-telefone="<?php echo htmlspecialchars($c['telefone'] ?? ''); ?>" data-nome="<?php echo htmlspecialchars($c['nome_completo']); ?>">
                                            <?php echo htmlspecialchars($c['nome_completo']); ?> <?php echo !empty($c['telefone']) ? ' (' . htmlspecialchars($c['telefone']) . ')' : ''; ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <button type="button" id="btn-pdv-novo-cliente-atalho" title="Cadastrar Novo Cliente e voltar para esta venda" style="background: #0d9488; color: #fff; border: none; border-radius: 8px; padding: 8px 11px; cursor: pointer; font-weight: 700; font-size: 0.8rem; white-space: nowrap;">
                                <i class="fas fa-user-plus"></i>
                            </button>
                        </div>

                        <!-- BÔNUS DE PONTUAÇÃO POR ATIVIDADE / RESPOSTA DO CLIENTE (VALORES DEFINIDOS PELO GESTOR) -->
                        <div id="pdv-box-atividades-pontos" style="margin-top: 8px; padding: 8px 10px; border-radius: 10px; background: rgba(245, 158, 11, 0.08); border: 1px solid rgba(245, 158, 11, 0.30); display: <?php echo $cliente_selecionado > 0 ? 'block' : 'none'; ?>;">
                            <div style="display: flex; justify-content: space-between; align-items: center; gap: 6px; margin-bottom: 6px;">
                                <span style="font-size: 0.72rem; font-weight: 800; color: #b45309; text-transform: uppercase; letter-spacing: 0.3px;">
                                    <i class="fas fa-star" style="color: #f59e0b;"></i> Pontos por Resposta / Atividade
                                </span>
                                <span style="font-size: 0.68rem; color: #64748b; font-weight: 600;">
                                    <i class="fas fa-lock" style="font-size: 0.62rem;"></i> Valores definidos pelo Gestor
                                    <?php if ($isGestorPdv): ?>
                                        · <a href="relatorio_crm.php?abrir_config_pontos=1" style="color: #0d9488; font-weight: 700; text-decoration: underline;">Configurar</a>
                                    <?php endif; ?>
                                </span>
                            </div>
                            <div style="display: flex; flex-wrap: wrap; gap: 5px;">
                                <?php foreach (($cfgAtividadesPdv['atividades_operador'] ?? []) as $codAt => $atCfg):
                                    if (empty($atCfg['ativo']) || (int)$atCfg['pontos'] <= 0) continue;
                                ?>
                                    <label class="pdv-pill-atividade" style="display: inline-flex; align-items: center; gap: 4px; padding: 3px 8px; border-radius: 99px; font-size: 0.71rem; font-weight: 700; background: var(--bg-widget, #ffffff); border: 1px solid var(--border-color, #cbd5e1); color: var(--text-dark, #1e293b); cursor: pointer; user-select: none; transition: all 0.18s ease;">
                                        <input type="checkbox" class="chk-pdv-atividade-pts" value="<?php echo htmlspecialchars($codAt); ?>" data-pontos="<?php echo (int)$atCfg['pontos']; ?>" data-rotulo="<?php echo htmlspecialchars($atCfg['rotulo']); ?>" style="margin: 0; accent-color: #0d9488;">
                                        <i class="<?php echo htmlspecialchars($atCfg['icone']); ?>" style="color: <?php echo htmlspecialchars($atCfg['cor']); ?>;"></i>
                                        <span><?php echo htmlspecialchars($atCfg['rotulo']); ?></span>
                                        <strong style="color: #d97706;">+<?php echo (int)$atCfg['pontos']; ?> pts</strong>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>

                    <div class="ticket-body">
                        <table class="ticket-table">
                            <thead>
                                <tr>
                                    <th>Item</th>
                                    <th width="40">Qtd</th>
                                    <th width="70">Total</th>
                                    <th width="20"></th>
                                </tr>
                            </thead>
                            <tbody id="carrinho-lista"></tbody>
                        </table>
                    </div>

                    <div class="ticket-footer">
                        <div id="pdv-crm-live-preview" style="display: none; background: #f0fdfa; border: 1px solid #99f6e4; border-radius: 8px; padding: 8px 10px; margin-bottom: 8px; font-size: 0.78rem; color: #0f766e;"></div>
                        <div class="total-display">
                            <span class="total-label">TOTAL</span>
                            <span class="total-value" id="total-venda">R$ 0,00</span>
                        </div>
                        <div class="form-group-row" style="margin-bottom: 10px;">
                            <div class="form-group">
                                <label>Desconto (R$)</label>
                                <input type="number" id="desconto-valor" value="0.00" step="0.01" min="0">
                            </div>
                            <div class="form-group">
                                <label>Pagamento</label>
                                <select id="forma-pagamento">
                                    <option value="Dinheiro">Dinheiro</option>
                                    <option value="Pix">Pix</option>
                                    <option value="Cartão Crédito">Crédito</option>
                                    <option value="Cartão Débito">Débito</option>
                                </select>
                            </div>
                        </div>
                        <div class="payment-actions">
                            <button type="button" class="btn btn-secondary" id="btn-cancelar-venda">Cancelar</button>
                            <button type="button" class="btn btn-finalize">
                                <i class="fas fa-check"></i> Finalizar
                            </button>
                        </div>
                    </div>
                </div>
            </div>

        </main>
    </div>
</div>

<div class="modal-overlay" id="closure-modal" style="display: none;">
    <div class="modal-content modal-lg">
        <div class="modal-header">
            <h2>Fechamento de Caixa (Hoje)</h2>
            <button class="close-modal-btn">&times;</button>
        </div>
        
        <div class="modal-body">
            <div id="closure-content">Carregando dados...</div>
        </div>
        
        <div class="modal-footer" style="justify-content: space-between;">
            <button class="btn btn-secondary close-modal-btn">Fechar</button>
            
            <div class="print-actions">
                <button class="btn btn-primary" id="btn-print-thermal" title="Cupom para Cliente">
                    <i class="fas fa-receipt"></i> Ticket (58mm/80mm)
                </button>
                
                <button class="btn btn-secondary" id="btn-print-a4" title="Relatório Gerencial">
                    <i class="fas fa-file-pdf"></i> Relatório A4
                </button>
            </div>
        </div>
    </div>
</div>

<!-- ════════════════════════════════════════════════════════════ -->
<!-- MODAL AUTOMÁTICO DO PDV: PROMOÇÃO ATIVA & CADASTRO DE CLIENTE -->
<!-- ════════════════════════════════════════════════════════════ -->
<div class="modal-overlay" id="modal-fidelidade-pdv" style="display: none; align-items: center; justify-content: center; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(15, 23, 42, 0.75); z-index: 10000; backdrop-filter: blur(4px);">
    <div class="modal-content" style="background: var(--bg-widget, #ffffff); color: var(--text-dark, #0f172a); border: 1px solid var(--border-color, #e2e8f0); border-radius: 20px; width: 100%; max-width: 540px; padding: 26px; box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.35); position: relative; animation: slideUpModal 0.25s ease-out;">
        <button type="button" class="close-modal-btn" id="btn-fechar-modal-fid" style="position: absolute; top: 18px; right: 20px; background: none; border: none; font-size: 1.5rem; color: #94a3b8; cursor: pointer;">&times;</button>
        
        <div style="display: flex; align-items: center; gap: 12px; margin-bottom: 16px;">
            <div style="width: 48px; height: 48px; border-radius: 14px; background: linear-gradient(135deg, #f59e0b, #d97706); display: flex; align-items: center; justify-content: center; color: white; font-size: 1.4rem; box-shadow: 0 6px 14px rgba(217, 119, 6, 0.3);">
                <i class="fas fa-gift"></i>
            </div>
            <div>
                <h3 style="margin: 0; font-size: 1.18rem; color: var(--text-dark, #0f172a); font-weight: 800;">Venda Elegível para Promoção!</h3>
                <small style="color: var(--text-muted, #64748b);">Os produtos escaneados se encaixam em uma promoção ativa da loja</small>
            </div>
        </div>

        <!-- Banner com a regra/promoção elegível -->
        <div id="pdv-fid-banner" style="background: linear-gradient(135deg, #0d9488, #115e59); color: white; border-radius: 14px; padding: 16px; margin-bottom: 14px; box-shadow: 0 8px 18px rgba(13, 148, 136, 0.25);">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
                <span style="background: rgba(255,255,255,0.22); font-size: 0.75rem; font-weight: 700; padding: 3px 10px; border-radius: 20px; text-transform: uppercase; letter-spacing: 0.5px;">
                    <i class="fas fa-tag"></i> Promoção Ativa
                </span>
                <span id="pdv-fid-badge-meta" style="font-size: 0.8rem; font-weight: 600; opacity: 0.95;">Benefício Disponível</span>
            </div>
            <h4 id="pdv-fid-nome-regra" style="margin: 0 0 4px 0; font-size: 1.05rem; font-weight: 700;">Promoção Especial</h4>
            <p id="pdv-fid-beneficio" style="margin: 0; font-size: 0.88rem; opacity: 0.92; line-height: 1.3;">
                Aproveite o desconto e benefícios exclusivos!
            </p>
        </div>

        <!-- Resumo em tempo real de todas regras, promoções, descontos aplicados e bloqueios -->
        <div id="pdv-fid-lista-beneficios" style="margin-bottom: 14px; display: none; font-size: 0.82rem; padding: 10px 12px; border-radius: 10px; background: rgba(13, 148, 136, 0.08); border: 1px solid rgba(13, 148, 136, 0.25);"></div>

        <div style="background: rgba(245, 158, 11, 0.10); border: 1px solid rgba(245, 158, 11, 0.35); border-radius: 12px; padding: 14px; margin-bottom: 16px;">
            <p id="pdv-fid-pergunta-texto" style="font-size: 0.96rem; color: var(--text-dark, #1e293b); font-weight: 700; margin: 0 0 6px 0;">
                <i class="fas fa-user-check" style="color: #d97706;"></i> O cliente não está cadastrado. Deseja cadastrar o cliente agora?
            </p>
            <small style="color: var(--text-muted, #64748b); font-size: 0.8rem; display: block; line-height: 1.35;">
                Ao clicar em <strong>Sim, Cadastrar Cliente</strong>, a tela de cadastro será aberta e, ao finalizar, você voltará automaticamente para o PDV com os produtos já escaneados e o cliente selecionado. Caso não queira, ele continuará como <strong>Não Identificado</strong>.
            </small>
        </div>

        <!-- Campos ocultos mantidos para compatibilidade quando o cliente já está identificado -->
        <div id="pdv-box-nome-cliente" style="display: none;">
            <input type="text" id="pdv-fid-nome" value="">
            <input type="text" id="pdv-fid-whatsapp" value="">
        </div>

        <div style="display: flex; gap: 10px; margin-top: 18px; flex-wrap: wrap;">
            <button type="button" class="btn" id="btn-pdv-recusar-fid" style="flex: 1; background: var(--bg-main, #f1f5f9); color: var(--text-dark, #475569); border: 1px solid var(--border-color, #cbd5e1); border-radius: 10px; padding: 13px; font-weight: 700; font-size: 0.88rem; cursor: pointer;">
                <i class="fas fa-user-slash"></i> Não (Manter Não Identificado)
            </button>
            <button type="button" class="btn" id="btn-pdv-ir-cadastro-cliente" style="flex: 1.5; background: #0d9488; color: #ffffff; border: none; border-radius: 10px; padding: 13px; font-weight: 800; font-size: 0.92rem; display: flex; align-items: center; justify-content: center; gap: 8px; box-shadow: 0 4px 14px rgba(13, 148, 136, 0.35); cursor: pointer;">
                <i class="fas fa-user-plus"></i> Sim, Cadastrar Cliente Agora
            </button>
            <button type="button" class="btn" id="btn-pdv-confirmar-fid" style="display: none; flex: 1.5; background: #22c55e; color: #ffffff; border: none; border-radius: 10px; padding: 13px; font-weight: 700; font-size: 0.92rem; align-items: center; justify-content: center; gap: 8px; cursor: pointer;">
                <i class="fas fa-check-circle"></i> Confirmar & Finalizar
            </button>
        </div>
    </div>
</div>

<!-- ════════════════════════════════════════════════════════════ -->
<!-- MODAL DE CONCLUSÃO DE VENDA: IMPRESSÃO DIRETA & WHATSAPP     -->
<!-- ════════════════════════════════════════════════════════════ -->
<div class="modal-overlay" id="modal-sucesso-pdv" style="display: none; align-items: center; justify-content: center; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(15, 23, 42, 0.8); z-index: 10001; backdrop-filter: blur(5px);">
    <div class="modal-content" style="background: var(--bg-widget, #ffffff); color: var(--text-dark, #0f172a); border: 1px solid var(--border-color, #e2e8f0); border-radius: 22px; width: 100%; max-width: 520px; padding: 26px 24px; box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.4); text-align: center; animation: slideUpModal 0.25s ease-out; max-height: 92vh; overflow-y: auto;">
        <div style="width: 60px; height: 60px; border-radius: 50%; background: rgba(22, 163, 74, 0.15); color: #16a34a; font-size: 2rem; display: flex; align-items: center; justify-content: center; margin: 0 auto 12px auto;">
            <i class="fas fa-check"></i>
        </div>

        <h2 style="font-size: 1.35rem; color: var(--text-dark, #0f172a); margin-bottom: 4px; font-weight: 800;">Venda Concluída!</h2>
        <p style="color: var(--text-muted, #64748b); font-size: 0.9rem; margin-bottom: 10px;">
            Venda #<strong id="sucesso-venda-num">0</strong> finalizada no valor de <strong id="sucesso-venda-total" style="color: #10b981;">R$ 0,00</strong>.
        </p>
        <div id="sucesso-desconto-info" style="display: none; background: rgba(16, 185, 129, 0.12); color: #10b981; border: 1px solid rgba(16, 185, 129, 0.3); border-radius: 10px; padding: 8px 12px; font-size: 0.82rem; font-weight: 600; margin-bottom: 12px;"></div>
        <div id="sucesso-fiscal-info" style="display: none; background: rgba(14, 165, 233, 0.12); color: #0284c7; border: 1px solid rgba(14, 165, 233, 0.3); border-radius: 10px; padding: 9px 12px; font-size: 0.8rem; font-weight: 600; margin-bottom: 12px; text-align: left;"></div>

        <!-- Status de Impressão Direta na Impressora Configurada -->
        <div id="sucesso-print-status" style="display: none; background: rgba(16, 185, 129, 0.14); color: #10b981; border: 1px solid rgba(16, 185, 129, 0.35); border-radius: 10px; padding: 10px 12px; font-size: 0.82rem; font-weight: 700; margin-bottom: 12px; text-align: left;"></div>
        <pre id="sucesso-cupom-preview" style="display: none; background: #0f172a; color: #e2e8f0; padding: 12px; border-radius: 10px; font-size: 0.7rem; text-align: left; max-height: 200px; overflow-y: auto; margin-bottom: 12px; font-family: 'Courier New', monospace;"></pre>

        <!-- Box de Fidelidade (se o cliente participou) -->
        <div id="sucesso-box-fidelidade" style="background: var(--bg-main, #f8fafc); border: 1.5px dashed var(--border-color, #cbd5e1); border-radius: 14px; padding: 12px 14px; margin-bottom: 14px; text-align: left;">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 4px;">
                <strong style="color: var(--text-dark, #0f172a); font-size: 0.88rem; display: flex; align-items: center; gap: 6px;">
                    <i class="fas fa-stamp" style="color: #d97706;"></i> Cartão Fidelidade Carimbado!
                </strong>
                <span id="sucesso-badge-selos" style="background: rgba(245, 158, 11, 0.2); color: #d97706; font-weight: 700; font-size: 0.74rem; padding: 2px 8px; border-radius: 12px;">+1 Selo</span>
            </div>
            <div style="font-size: 0.82rem; color: var(--text-muted, #475569);">
                Cliente: <strong id="sucesso-cli-nome" style="color: var(--text-dark, #0f172a);">Maria Silva</strong><br>
                Progresso: <span id="sucesso-cli-progresso" style="font-weight: 700; color: #0d9488;">3 de 10 selos</span>
            </div>
        </div>

        <!-- Envio da Nota Fiscal e Comprovante pelo WhatsApp (Sempre disponível) -->
        <div id="sucesso-box-whatsapp" style="background: rgba(34, 197, 94, 0.08); border: 1px solid rgba(34, 197, 94, 0.28); border-radius: 14px; padding: 14px; margin-bottom: 14px; text-align: left;">
            <label style="font-size: 0.8rem; font-weight: 700; color: var(--text-dark, #0f172a); display: block; margin-bottom: 6px;">
                <i class="fab fa-whatsapp" style="color: #22c55e;"></i> Enviar Nota Fiscal (DANFE) & Comprovante no WhatsApp:
            </label>
            <div style="display: flex; gap: 8px; align-items: center;">
                <input type="text" id="sucesso-input-whatsapp" placeholder="(00) 00000-0000" maxlength="15" class="form-control" style="flex: 1; padding: 10px 12px; border-radius: 10px; border: 1.5px solid #22c55e; font-size: 0.92rem; font-weight: 700; background: var(--bg-widget, #fff); color: var(--text-dark, #0f172a);">
                <a href="#" id="btn-enviar-whatsapp-sucesso" target="_blank" class="btn" style="background: #22c55e; color: white; font-size: 0.9rem; font-weight: 800; padding: 10px 16px; border-radius: 10px; display: inline-flex; align-items: center; justify-content: center; gap: 6px; text-decoration: none; white-space: nowrap; box-shadow: 0 4px 12px rgba(34, 197, 94, 0.35);">
                    <i class="fab fa-whatsapp" style="font-size: 1.15rem;"></i> Enviar Nota
                </a>
            </div>
            <small style="color: var(--text-muted, #64748b); font-size: 0.74rem; display: block; margin-top: 5px;">
                Envia o resumo da NFC-e/NFS-e, Chave de Acesso SEFAZ e link direto do DANFE pelo WhatsApp.
            </small>
        </div>

        <!-- Botão para abrir o cartão no navegador -->
        <a href="#" id="btn-ver-cartao-sucesso" target="_blank" style="display: inline-flex; align-items: center; gap: 6px; color: #0d9488; font-weight: 600; font-size: 0.84rem; text-decoration: none; margin-bottom: 14px;">
            <i class="fas fa-external-link-alt"></i> Visualizar Cartão Virtual do Cliente
        </a>

        <div style="border-top: 1px solid var(--border-color, #f1f5f9); padding-top: 14px;">
            <div style="font-size: 0.74rem; color: var(--text-muted, #64748b); margin-bottom: 8px; display: flex; justify-content: space-between; align-items: center;">
                <span><i class="fas fa-print" style="color: #0d9488;"></i> Impressora: <strong id="sucesso-nome-impressora-cfg"><?php echo htmlspecialchars($impressoraAtivaNome); ?></strong></span>
                <button type="button" id="btn-trocar-impressora-sucesso" style="background: none; border: none; color: #0d9488; font-size: 0.74rem; font-weight: 700; cursor: pointer; text-decoration: underline;">
                    Configurar Impressora
                </button>
            </div>
            <div style="display: flex; gap: 10px;">
                <button type="button" class="btn btn-secondary" id="btn-print-cupom-sucesso" style="flex: 1.25; border-radius: 10px; padding: 12px; font-weight: 800; font-size: 0.88rem; background: #0d9488; color: #fff; border: none; cursor: pointer; display: inline-flex; align-items: center; justify-content: center; gap: 7px;">
                    <i class="fas fa-print"></i> Imprimir Nota Direto
                </button>
                <button type="button" class="btn btn-primary" id="btn-novo-atendimento" style="flex: 1; border-radius: 10px; padding: 12px; font-weight: 700; font-size: 0.88rem; background: #0f172a; border-color: #0f172a; color: #fff; cursor: pointer;">
                    <i class="fas fa-plus"></i> Nova Venda
                </button>
            </div>
        </div>
    </div>
</div>

<!-- ════════════════════════════════════════════════════════════ -->
<!-- MODAL DE CONFIGURAÇÃO DE IMPRESSORA TÉRMICA DO PDV           -->
<!-- ════════════════════════════════════════════════════════════ -->
<div class="modal-overlay" id="modal-config-impressora-pdv" style="display: none; align-items: center; justify-content: center; position: fixed; inset: 0; background: rgba(15, 23, 42, 0.78); z-index: 10005; backdrop-filter: blur(4px);">
    <div class="modal-content" style="background: var(--bg-widget, #ffffff); color: var(--text-dark, #0f172a); border: 1px solid var(--border-color, #e2e8f0); border-radius: 18px; width: 95%; max-width: 480px; padding: 24px;">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 14px; border-bottom: 1px solid var(--border-color, #e2e8f0); padding-bottom: 10px;">
            <h3 style="margin: 0; font-size: 1.05rem; display: flex; align-items: center; gap: 8px;">
                <i class="fas fa-print" style="color: #0d9488;"></i> Impressora de Nota Fiscal do PDV
            </h3>
            <button type="button" id="btn-fechar-config-impressora" style="background: none; border: none; font-size: 1.4rem; color: #94a3b8; cursor: pointer;">&times;</button>
        </div>
        <form id="form-config-impressora-pdv">
            <div style="margin-bottom: 12px;">
                <label style="display: block; font-size: 0.8rem; font-weight: 700; margin-bottom: 4px;">Impressora Térmica / Fiscal Padrão</label>
                <select id="cfg-pdv-impressora-nome" class="form-control" style="width: 100%; padding: 9px; border-radius: 8px; border: 1px solid var(--border-color, #cbd5e1);">
                    <?php foreach ($impressorasPdv as $imp): ?>
                        <option value="<?php echo htmlspecialchars($imp['nome']); ?>" data-caminho="<?php echo htmlspecialchars($imp['caminho']); ?>" data-largura="<?php echo (int)$imp['largura']; ?>" <?php echo $impressoraAtivaNome === $imp['nome'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($imp['nome']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="display: grid; grid-template-columns: 1.4fr 1fr; gap: 10px; margin-bottom: 12px;">
                <div>
                    <label style="display: block; font-size: 0.8rem; font-weight: 700; margin-bottom: 4px;">Porta / Spooler Local</label>
                    <input type="text" id="cfg-pdv-impressora-caminho" value="<?php echo htmlspecialchars($cfgFiscalPdv['impressora_caminho'] ?? '\\\\localhost\\EPSON_TMT20X'); ?>" class="form-control" style="width: 100%; padding: 9px; border-radius: 8px; border: 1px solid var(--border-color, #cbd5e1);">
                </div>
                <div>
                    <label style="display: block; font-size: 0.8rem; font-weight: 700; margin-bottom: 4px;">Bobina Térmica</label>
                    <select id="cfg-pdv-impressora-largura" class="form-control" style="width: 100%; padding: 9px; border-radius: 8px; border: 1px solid var(--border-color, #cbd5e1);">
                        <option value="80" <?php echo $impressoraAtivaLargura === 80 ? 'selected' : ''; ?>>80mm (48 col)</option>
                        <option value="58" <?php echo $impressoraAtivaLargura === 58 ? 'selected' : ''; ?>>58mm (32 col)</option>
                    </select>
                </div>
            </div>
            <label style="display: flex; align-items: center; gap: 8px; font-size: 0.84rem; font-weight: 600; cursor: pointer; margin-bottom: 16px;">
                <input type="checkbox" id="cfg-pdv-impressora-auto" value="1" <?php echo !empty($cfgFiscalPdv['impressora_auto_venda']) ? 'checked' : ''; ?>>
                Imprimir Nota Fiscal automaticamente ao finalizar toda venda
            </label>
            <div style="display: flex; justify-content: flex-end; gap: 8px;">
                <button type="button" id="btn-cancelar-config-impressora" class="btn btn-secondary" style="padding: 8px 14px; border-radius: 8px;">Cancelar</button>
                <button type="submit" class="btn btn-primary" style="background: #0d9488; border-color: #0d9488; padding: 8px 16px; border-radius: 8px; font-weight: 700;">
                    <i class="fas fa-save"></i> Salvar Impressora
                </button>
            </div>
        </form>
    </div>
</div>

<?php if ($prodPreload || $cliente_selecionado > 0): ?>
<script>
window.addEventListener('load', function() {
    <?php if ($prodPreload): ?>
        if (typeof window.adicionarAoCarrinho === 'function') {
            window.adicionarAoCarrinho(<?php echo (int)$prodPreload['id']; ?>, <?php echo json_encode($prodPreload['nome_produto']); ?>, <?php echo (float)$prodPreload['preco_venda']; ?>);
        }
    <?php endif; ?>
    <?php if ($cliente_selecionado > 0): ?>
        const selCli = document.getElementById('pdv-cliente');
        if (selCli) {
            selCli.value = "<?php echo $cliente_selecionado; ?>";
            selCli.dispatchEvent(new Event('change'));
        }
    <?php endif; ?>
});
</script>
<?php endif; ?>

<?php include 'includes/_footer.php'; ?>