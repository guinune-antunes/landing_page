<?php
/**
 * API do Módulo Fiscal Integrado — PetCRM ERP
 * Endpoints para Cockpit Fiscal, Filas Assíncronas (NFC-e / NF-e / NFS-e),
 * Correção em 1 Clique, Matriz Tributária, Monitor DFe / Importação XML,
 * DANFE/DANFSE Imprimível, Trilha de Auditoria Imutável e Pacote ZIP do Contador.
 */

ob_start();
ini_set('display_errors', 0);
error_reporting(E_ALL);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/conexao.php';
require_once __DIR__ . '/includes/unidades.php';
require_once __DIR__ . '/includes/motor_fiscal.php';

if (!isset($_SESSION['usuario_id'])) {
    ob_clean();
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'Sessão expirada. Faça login novamente.']);
    exit;
}

$usuarioId = (int)$_SESSION['usuario_id'];
$usuarioNome = $_SESSION['usuario_nome'] ?? 'Usuário';
$usuarioCargo = $_SESSION['usuario_cargo'] ?? 'Atendente';
$idLoja = (int)($_SESSION['instituicao_id'] ?? 0);

if ($idLoja <= 0 && $usuarioCargo === 'Admin') {
    $idLoja = (int)($_REQUEST['instituicao_id'] ?? 0);
    if ($idLoja <= 0) {
        $idLoja = (int)$pdo->query("SELECT id FROM instituicoes ORDER BY id ASC LIMIT 1")->fetchColumn();
    }
}

$rawInput = file_get_contents('php://input');
$jsonInput = json_decode($rawInput, true);
$params = is_array($jsonInput) ? array_merge($_GET, $_POST, $jsonInput) : array_merge($_GET, $_POST);
$acao = trim((string)($params['acao'] ?? ''));

// Ações de impressão e DANFE acionadas pelo PDV (Caixa) são liberadas para qualquer operador autenticado da loja
$acoesPermitidasPdv = ['imprimir_direto_nota', 'visualizar_danfe', 'listar_impressoras', 'salvar_impressora_pdv', 'baixar_xml_documento'];

// Verifica RBAC do Módulo Fiscal
$temAcessoFiscal = in_array($usuarioCargo, ['Gerente', 'Admin', 'Contador'], true)
    || in_array($acao, $acoesPermitidasPdv, true);
if (!$temAcessoFiscal && $usuarioId > 0) {
    $stP = $pdo->prepare("SELECT permissoes FROM usuarios WHERE id = ? LIMIT 1");
    $stP->execute([$usuarioId]);
    $perms = json_decode((string)$stP->fetchColumn(), true) ?: [];
    $temAcessoFiscal = !empty($perms['fiscal']) || !empty($perms['financeiro']);
}

if (!$temAcessoFiscal || $idLoja <= 0) {
    ob_clean();
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'Acesso restrito ao Módulo Fiscal (RBAC).']);
    exit;
}

$usuarioCtx = [
    'id'    => $usuarioId,
    'nome'  => $usuarioNome,
    'cargo' => $usuarioCargo,
];

try {
    fiscalGarantirSchemaInicializado($pdo);

    // ════════════════════════════════════════════════════════════════════
    // 0. IMPRESSÃO DIRETA NA IMPRESSORA TÉRMICA CONFIGURADA (PDV / COCKPIT)
    // ════════════════════════════════════════════════════════════════════
    if ($acao === 'imprimir_direto_nota') {
        $vendaId = (int)($params['venda_id'] ?? 0);
        $docId   = (int)($params['documento_id'] ?? ($params['id'] ?? 0));
        $resPrint = fiscalImprimirDiretoTermica($pdo, $idLoja, $vendaId, $docId, $usuarioCtx);
        ob_clean();
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($resPrint);
        exit;
    }

    if ($acao === 'listar_impressoras') {
        $cfg = fiscalObterConfigLoja($pdo, $idLoja);
        ob_clean();
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success'     => true,
            'impressoras' => fiscalListarImpressorasSistema(),
            'atual'       => [
                'impressora_nome'       => $cfg['impressora_nome'] ?? 'EPSON TM-T20X Receipt (Térmica 80mm)',
                'impressora_caminho'    => $cfg['impressora_caminho'] ?? '\\\\localhost\\EPSON_TMT20X',
                'impressora_largura_mm' => (int)($cfg['impressora_largura_mm'] ?? 80),
                'impressora_auto_venda' => (int)($cfg['impressora_auto_venda'] ?? 0),
            ],
        ]);
        exit;
    }

    if ($acao === 'salvar_impressora_pdv') {
        $cfgAtual = fiscalObterConfigLoja($pdo, $idLoja);
        $impNome = trim((string)($params['impressora_nome'] ?? ($cfgAtual['impressora_nome'] ?? 'EPSON TM-T20X Receipt (Térmica 80mm)')));
        $impCaminho = trim((string)($params['impressora_caminho'] ?? ($cfgAtual['impressora_caminho'] ?? '\\\\localhost\\EPSON_TMT20X')));
        $impLargura = (int)($params['impressora_largura_mm'] ?? 80);
        if (!in_array($impLargura, [58, 80], true)) {
            $impLargura = 80;
        }
        $impAuto = !empty($params['impressora_auto_venda']) ? 1 : 0;

        $pdo->prepare("UPDATE fiscal_config SET impressora_nome = ?, impressora_caminho = ?, impressora_largura_mm = ?, impressora_auto_venda = ? WHERE instituicao_id = ?")
            ->execute([$impNome, $impCaminho, $impLargura, $impAuto, $idLoja]);

        fiscalRegistrarAuditoria($pdo, $idLoja, 'CONFIG_IMPRESSORA_PDV', 'fiscal_config', (int)$cfgAtual['id'], [
            'impressora_nome'       => $impNome,
            'impressora_caminho'    => $impCaminho,
            'impressora_largura_mm' => $impLargura,
            'impressora_auto_venda' => $impAuto,
        ], $usuarioCtx);

        ob_clean();
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success'               => true,
            'message'               => "Impressora '{$impNome}' ({$impLargura}mm) configurada com sucesso para o PDV!",
            'impressora_nome'       => $impNome,
            'impressora_caminho'    => $impCaminho,
            'impressora_largura_mm' => $impLargura,
            'impressora_auto_venda' => $impAuto,
        ]);
        exit;
    }

    // ════════════════════════════════════════════════════════════════════
    // 1. DOWNLOAD DIRETO DE XML INDIVIDUAL
    // ════════════════════════════════════════════════════════════════════
    if ($acao === 'baixar_xml_documento') {
        $docId = (int)($params['id'] ?? 0);
        $tipoXml = ($params['tipo'] ?? 'autorizado') === 'cancelamento' ? 'cancelamento' : 'autorizado';

        $st = $pdo->prepare("SELECT * FROM fiscal_documentos WHERE id = ? AND instituicao_id = ? LIMIT 1");
        $st->execute([$docId, $idLoja]);
        $doc = $st->fetch(PDO::FETCH_ASSOC);
        if (!$doc) {
            http_response_code(404);
            exit('Documento fiscal não encontrado.');
        }

        $cfg = fiscalObterConfigLoja($pdo, $idLoja);
        $stIt = $pdo->prepare("SELECT * FROM fiscal_documento_itens WHERE documento_id = ? ORDER BY id ASC");
        $stIt->execute([$docId]);
        $itens = $stIt->fetchAll(PDO::FETCH_ASSOC);

        $xml = ($tipoXml === 'cancelamento' && !empty($doc['xml_cancelamento']))
            ? $doc['xml_cancelamento']
            : (!empty($doc['xml_conteudo']) ? $doc['xml_conteudo'] : fiscalGerarXmlDocumento($doc, $itens, $cfg));

        $ident = $doc['chave_acesso'] ?: ($doc['modelo'] . '_' . $doc['serie'] . '_' . $doc['numero_nota']);
        ob_clean();
        header('Content-Type: application/xml; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $ident . '.xml"');
        echo $xml;
        exit;
    }

    // ════════════════════════════════════════════════════════════════════
    // 2. VISUALIZAÇÃO IMPRIMÍVEL DO DANFE (NFC-e / NF-e) OU DANFSE (NFS-e)
    // ════════════════════════════════════════════════════════════════════
    if ($acao === 'visualizar_danfe') {
        $docId = (int)($params['id'] ?? 0);
        $st = $pdo->prepare("SELECT * FROM fiscal_documentos WHERE id = ? AND instituicao_id = ? LIMIT 1");
        $st->execute([$docId, $idLoja]);
        $doc = $st->fetch(PDO::FETCH_ASSOC);
        if (!$doc) {
            http_response_code(404);
            exit('Documento não encontrado.');
        }

        $cfg = fiscalObterConfigLoja($pdo, $idLoja);
        $stIt = $pdo->prepare("SELECT * FROM fiscal_documento_itens WHERE documento_id = ? ORDER BY id ASC");
        $stIt->execute([$docId]);
        $itens = $stIt->fetchAll(PDO::FETCH_ASSOC);

        ob_clean();
        header('Content-Type: text/html; charset=utf-8');
        $tituloDoc = $doc['modelo'] === 'NFSE' ? 'DANFSE - Documento Auxiliar da NFS-e Municipal' : 'DANFE NFC-e - Documento Auxiliar da Nota Fiscal de Consumidor Eletrônica';
        ?>
        <!DOCTYPE html>
        <html lang="pt-br">
        <head>
            <meta charset="UTF-8">
            <title><?php echo htmlspecialchars($doc['modelo'] . ' #' . $doc['numero_nota']); ?></title>
            <style>
                body { font-family: 'Courier New', monospace; background: #f1f5f9; padding: 20px; color: #0f172a; }
                .cupom { max-width: 420px; margin: 0 auto; background: #fff; padding: 22px; border: 1px solid #cbd5e1; box-shadow: 0 10px 25px rgba(0,0,0,0.08); }
                .center { text-align: center; }
                .divider { border-top: 1px dashed #64748b; margin: 10px 0; }
                table { width: 100%; border-collapse: collapse; font-size: 12px; }
                th, td { text-align: left; padding: 3px 0; }
                .right { text-align: right; }
                .badge { display: inline-block; padding: 3px 8px; border-radius: 4px; font-weight: bold; font-size: 11px; }
                .no-print { text-align: center; margin-bottom: 14px; }
                @media print { .no-print { display: none; } body { background: #fff; padding: 0; } .cupom { box-shadow: none; border: none; } }
            </style>
        </head>
        <body>
            <div class="no-print">
                <button onclick="window.print()" style="padding:8px 16px;background:#0d9488;color:#fff;border:none;border-radius:6px;cursor:pointer;font-weight:bold;">🖨️ Imprimir Documento</button>
                <a href="api_fiscal.php?acao=baixar_xml_documento&id=<?php echo (int)$doc['id']; ?>" style="padding:8px 14px;background:#1e293b;color:#fff;text-decoration:none;border-radius:6px;font-size:13px;margin-left:6px;">⬇️ Baixar XML</a>
            </div>
            <div class="cupom">
                <div class="center">
                    <strong style="font-size:14px;"><?php echo htmlspecialchars($cfg['razao_social']); ?></strong><br>
                    <small>CNPJ: <?php echo htmlspecialchars($cfg['cnpj']); ?> | IE: <?php echo htmlspecialchars($cfg['inscricao_estadual'] ?? 'ISENTO'); ?></small><br>
                    <small><?php echo htmlspecialchars($tituloDoc); ?></small>
                </div>
                <div class="divider"></div>
                <div style="font-size:12px;">
                    <strong>Documento:</strong> <?php echo htmlspecialchars($doc['modelo']); ?> Nº <?php echo (int)$doc['numero_nota']; ?> (Série <?php echo htmlspecialchars($doc['serie']); ?>)<br>
                    <strong>Emissão:</strong> <?php echo date('d/m/Y H:i:s', strtotime($doc['data_emissao'])); ?><br>
                    <strong>Status:</strong> <?php echo strtoupper(htmlspecialchars($doc['status'])); ?><br>
                    <strong>Tomador/Dest.:</strong> <?php echo htmlspecialchars($doc['tomador_nome']); ?>
                    <?php if (!empty($doc['tomador_documento'])): ?>
                        (<?php echo htmlspecialchars($doc['tomador_documento']); ?>)
                    <?php endif; ?>
                </div>
                <div class="divider"></div>
                <table>
                    <thead>
                        <tr>
                            <th>Item / Fiscal</th>
                            <th class="right">Qtd</th>
                            <th class="right">Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($itens as $it): ?>
                            <tr>
                                <td>
                                    <?php echo htmlspecialchars($it['descricao']); ?><br>
                                    <small style="color:#475569;">
                                        <?php if ($doc['modelo'] === 'NFSE'): ?>
                                            LC 116: <?php echo htmlspecialchars($it['codigo_servico_lc116'] ?: '-'); ?> | ISS: <?php echo number_format((float)$it['aliquota_iss'], 2, ',', '.'); ?>%
                                        <?php else: ?>
                                            NCM: <?php echo htmlspecialchars($it['ncm'] ?: '-'); ?> | CFOP: <?php echo htmlspecialchars($it['cfop']); ?> | CSOSN/CST: <?php echo htmlspecialchars($it['csosn_cst']); ?>
                                        <?php endif; ?>
                                    </small>
                                </td>
                                <td class="right"><?php echo number_format((float)$it['quantidade'], 0, ',', '.'); ?></td>
                                <td class="right">R$ <?php echo number_format((float)$it['valor_total'], 2, ',', '.'); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <div class="divider"></div>
                <div style="font-size:12px;">
                    <div style="display:flex;justify-content:space-between;"><span>Descontos:</span><span>-R$ <?php echo number_format((float)$doc['valor_desconto'], 2, ',', '.'); ?></span></div>
                    <div style="display:flex;justify-content:space-between;font-weight:bold;font-size:14px;margin-top:4px;"><span>VALOR TOTAL:</span><span>R$ <?php echo number_format((float)$doc['valor_total'], 2, ',', '.'); ?></span></div>
                </div>
                <div class="divider"></div>
                <div style="font-size:11px;line-height:1.4;">
                    <strong>Memória Tributária (Lei 12.741/2012 & Reforma EC 132):</strong><br>
                    ICMS: R$ <?php echo number_format((float)$doc['valor_icms'], 2, ',', '.'); ?> |
                    ISS: R$ <?php echo number_format((float)$doc['valor_iss'], 2, ',', '.'); ?> |
                    PIS/COFINS: R$ <?php echo number_format((float)$doc['valor_pis'] + (float)$doc['valor_cofins'], 2, ',', '.'); ?><br>
                    IBS Estadual/Mun.: R$ <?php echo number_format((float)$doc['valor_ibs'], 2, ',', '.'); ?> |
                    CBS Federal: R$ <?php echo number_format((float)$doc['valor_cbs'], 2, ',', '.'); ?><br>
                    Tributos Aprox. Total: R$ <?php echo number_format((float)$doc['valor_aprox_tributos'], 2, ',', '.'); ?>
                </div>
                <div class="divider"></div>
                <div class="center" style="font-size:11px;word-break:break-all;">
                    <?php if ($doc['modelo'] === 'NFSE'): ?>
                        <strong>Código de Verificação NFS-e:</strong> <?php echo htmlspecialchars($doc['codigo_verificacao_nfse'] ?: 'PENDENTE'); ?><br>
                        <strong>Protocolo Prefeitura:</strong> <?php echo htmlspecialchars($doc['protocolo_autorizacao'] ?: 'AGUARDANDO'); ?>
                    <?php else: ?>
                        <strong>Chave de Acesso (44 dígitos):</strong><br>
                        <?php echo htmlspecialchars(trim(chunk_split($doc['chave_acesso'] ?? '', 4, ' '))); ?><br><br>
                        <strong>Protocolo SEFAZ:</strong> <?php echo htmlspecialchars($doc['protocolo_autorizacao'] ?: 'EM FILA / CONTINGÊNCIA'); ?>
                    <?php endif; ?>
                </div>
            </div>
        </body>
        </html>
        <?php
        exit;
    }

    // ════════════════════════════════════════════════════════════════════
    // 3. DOWNLOAD EM 1 CLIQUE DO PACOTE MENSAL DO CONTADOR (.ZIP)
    // ════════════════════════════════════════════════════════════════════
    if ($acao === 'exportar_pacote_contador') {
        $competencia = trim((string)($params['competencia'] ?? date('Y-m')));
        $resZip = fiscalGerarPacoteContadorZip($pdo, $idLoja, $competencia, $usuarioCtx);
        if (empty($resZip['success']) || empty($resZip['zip_path']) || !is_file($resZip['zip_path'])) {
            ob_clean();
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => $resZip['message'] ?? 'Erro ao gerar pacote ZIP.']);
            exit;
        }

        ob_clean();
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $resZip['zip_filename'] . '"');
        header('Content-Length: ' . filesize($resZip['zip_path']));
        readfile($resZip['zip_path']);
        @unlink($resZip['zip_path']);
        exit;
    }

    // Demais respostas em JSON
    ob_clean();
    header('Content-Type: application/json; charset=utf-8');

    // ════════════════════════════════════════════════════════════════════
    // 4. DETALHAR DOCUMENTO FISCAL (MODAL DE INSPEÇÃO / XML / ITENS)
    // ════════════════════════════════════════════════════════════════════
    if ($acao === 'detalhar_documento') {
        $docId = (int)($params['id'] ?? 0);
        $st = $pdo->prepare("SELECT * FROM fiscal_documentos WHERE id = ? AND instituicao_id = ? LIMIT 1");
        $st->execute([$docId, $idLoja]);
        $doc = $st->fetch(PDO::FETCH_ASSOC);
        if (!$doc) {
            echo json_encode(['success' => false, 'message' => 'Documento fiscal não encontrado.']);
            exit;
        }

        $stIt = $pdo->prepare("SELECT * FROM fiscal_documento_itens WHERE documento_id = ? ORDER BY id ASC");
        $stIt->execute([$docId]);
        $itens = $stIt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'success'   => true,
            'documento' => $doc,
            'itens'     => $itens,
        ]);
        exit;
    }

    // ════════════════════════════════════════════════════════════════════
    // 5. CORREÇÃO CADASTRAL EM 1 CLIQUE + RETRANSMISSÃO IMEDIATA
    // ════════════════════════════════════════════════════════════════════
    if ($acao === 'corrigir_e_retransmitir') {
        if ($usuarioCargo === 'Contador') {
            echo json_encode(['success' => false, 'message' => 'Perfil Contador possui acesso de auditoria/alíquotas. A correção operacional de clientes/produtos deve ser acionada pelo Gerente.']);
            exit;
        }
        $docId = (int)($params['documento_id'] ?? ($params['id'] ?? 0));
        $res = fiscalCorrigirERetransmitir($pdo, $idLoja, $docId, [
            'campo_correcao' => $params['campo_correcao'] ?? null,
            'entidade_id'    => $params['entidade_id'] ?? null,
            'novo_valor'     => $params['novo_valor'] ?? '',
        ], $usuarioCtx);
        echo json_encode($res);
        exit;
    }

    // ════════════════════════════════════════════════════════════════════
    // 6. RETRANSMISSÃO INDIVIDUAL OU EM LOTE DA FILA DE PENDÊNCIAS
    // ════════════════════════════════════════════════════════════════════
    if ($acao === 'retransmitir_documento') {
        $docId = (int)($params['documento_id'] ?? ($params['id'] ?? 0));
        $res = fiscalRetransmitirDocumento($pdo, $idLoja, $docId, $usuarioCtx);
        echo json_encode($res);
        exit;
    }

    if ($acao === 'retransmitir_lote') {
        $ids = isset($params['ids']) && is_array($params['ids']) ? $params['ids'] : [];
        $res = fiscalRetransmitirFilaEmLote($pdo, $idLoja, $ids, $usuarioCtx);
        echo json_encode($res);
        exit;
    }

    // ════════════════════════════════════════════════════════════════════
    // 7. CANCELAMENTO E INUTILIZAÇÃO DE NUMERAÇÃO (AUDITADOS)
    // ════════════════════════════════════════════════════════════════════
    if ($acao === 'cancelar_documento') {
        $docId = (int)($params['documento_id'] ?? ($params['id'] ?? 0));
        $justificativa = trim((string)($params['justificativa'] ?? ''));
        $res = fiscalCancelarDocumento($pdo, $idLoja, $docId, $justificativa, $usuarioCtx);
        echo json_encode($res);
        exit;
    }

    if ($acao === 'inutilizar_numeracao') {
        $modelo = trim((string)($params['modelo'] ?? 'NFCE'));
        $serie = trim((string)($params['serie'] ?? '1'));
        $numero = (int)($params['numero_nota'] ?? 0);
        $just = trim((string)($params['justificativa'] ?? ''));
        if ($numero <= 0) {
            echo json_encode(['success' => false, 'message' => 'Informe um número de nota válido para inutilizar.']);
            exit;
        }
        $res = fiscalInutilizarNumeracao($pdo, $idLoja, $modelo, $serie, $numero, $just, $usuarioCtx);
        echo json_encode($res);
        exit;
    }

    // ════════════════════════════════════════════════════════════════════
    // 8. MATRIZ TRIBUTÁRIA: CRIAR/EDITAR/EXCLUIR REGRA & SIMULADOR AO VIVO
    // ════════════════════════════════════════════════════════════════════
    if ($acao === 'salvar_regra_matriz') {
        $regraId = (int)($params['id'] ?? 0);
        $nomeRegra = trim((string)($params['nome_regra'] ?? ''));
        if ($nomeRegra === '') {
            echo json_encode(['success' => false, 'message' => 'O nome da regra tributária é obrigatório.']);
            exit;
        }

        $tipoAplicacao = ($params['tipo_aplicacao'] ?? 'produto') === 'servico' ? 'servico' : 'produto';
        $ncmPrefixo = $tipoAplicacao === 'produto' ? (trim((string)($params['ncm_prefixo'] ?? '*')) ?: '*') : null;
        $codLc116 = $tipoAplicacao === 'servico' ? (trim((string)($params['codigo_servico_lc116'] ?? '05.08')) ?: '05.08') : null;
        $regime = in_array($params['regime_tributario'] ?? 'todos', ['todos', 'simples_nacional', 'lucro_presumido', 'lucro_real'], true)
            ? $params['regime_tributario'] : 'todos';
        $perfilCli = in_array($params['perfil_cliente'] ?? 'todos', ['todos', 'pf_consumidor', 'pj_contribuinte', 'pj_isento'], true)
            ? $params['perfil_cliente'] : 'todos';
        $opUf = in_array($params['operacao_uf'] ?? 'todas', ['todas', 'interna', 'interestadual'], true)
            ? $params['operacao_uf'] : 'todas';

        $cfop = trim((string)($params['cfop'] ?? ($tipoAplicacao === 'servico' ? '5933' : '5102')));
        $csosn = trim((string)($params['csosn_cst'] ?? '102'));
        $cstPisCofins = trim((string)($params['cst_pis_cofins'] ?? '49'));
        $aliqIcms = (float)str_replace(',', '.', (string)($params['aliquota_icms'] ?? 0));
        $aliqIss = (float)str_replace(',', '.', (string)($params['aliquota_iss'] ?? 0));
        $aliqPis = (float)str_replace(',', '.', (string)($params['aliquota_pis'] ?? 0.65));
        $aliqCofins = (float)str_replace(',', '.', (string)($params['aliquota_cofins'] ?? 3.00));
        $aliqIbs = (float)str_replace(',', '.', (string)($params['aliquota_ibs'] ?? 0.90));
        $aliqCbs = (float)str_replace(',', '.', (string)($params['aliquota_cbs'] ?? 0.10));
        $cclassTrib = trim((string)($params['cclass_trib_ibs_cbs'] ?? '000001'));
        $prioridade = max(1, (int)($params['prioridade'] ?? 10));

        if ($regraId > 0) {
            $pdo->prepare("UPDATE fiscal_matriz_regras SET
                nome_regra = ?, tipo_aplicacao = ?, ncm_prefixo = ?, codigo_servico_lc116 = ?,
                regime_tributario = ?, perfil_cliente = ?, operacao_uf = ?, cfop = ?, csosn_cst = ?, cst_pis_cofins = ?,
                aliquota_icms = ?, aliquota_iss = ?, aliquota_pis = ?, aliquota_cofins = ?,
                aliquota_ibs = ?, aliquota_cbs = ?, cclass_trib_ibs_cbs = ?, prioridade = ?
                WHERE id = ? AND instituicao_id = ?")
                ->execute([
                    $nomeRegra, $tipoAplicacao, $ncmPrefixo, $codLc116,
                    $regime, $perfilCli, $opUf, $cfop, $csosn, $cstPisCofins,
                    $aliqIcms, $aliqIss, $aliqPis, $aliqCofins,
                    $aliqIbs, $aliqCbs, $cclassTrib, $prioridade,
                    $regraId, $idLoja,
                ]);
        } else {
            $pdo->prepare("INSERT INTO fiscal_matriz_regras
                (instituicao_id, nome_regra, tipo_aplicacao, ncm_prefixo, codigo_servico_lc116,
                 regime_tributario, perfil_cliente, operacao_uf, cfop, csosn_cst, cst_pis_cofins,
                 aliquota_icms, aliquota_iss, aliquota_pis, aliquota_cofins, aliquota_ibs, aliquota_cbs, cclass_trib_ibs_cbs, prioridade, ativo)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)")
                ->execute([
                    $idLoja, $nomeRegra, $tipoAplicacao, $ncmPrefixo, $codLc116,
                    $regime, $perfilCli, $opUf, $cfop, $csosn, $cstPisCofins,
                    $aliqIcms, $aliqIss, $aliqPis, $aliqCofins, $aliqIbs, $aliqCbs, $cclassTrib, $prioridade,
                ]);
            $regraId = (int)$pdo->lastInsertId();
        }

        $hashAudit = fiscalRegistrarAuditoria($pdo, $idLoja, 'ALTERACAO_MATRIZ_TRIBUTARIA', 'fiscal_matriz_regras', $regraId, [
            'nome_regra'     => $nomeRegra,
            'tipo_aplicacao' => $tipoAplicacao,
            'ncm_lc116'      => $ncmPrefixo ?: $codLc116,
            'cfop'           => $cfop,
            'csosn_cst'      => $csosn,
            'icms'           => $aliqIcms,
            'iss'            => $aliqIss,
            'ibs'            => $aliqIbs,
            'cbs'            => $aliqCbs,
        ], $usuarioCtx);

        echo json_encode([
            'success'        => true,
            'regra_id'       => $regraId,
            'hash_auditoria' => $hashAudit,
            'message'        => 'Regra da Matriz Tributária salva e auditada com sucesso!',
        ]);
        exit;
    }

    if ($acao === 'excluir_regra_matriz') {
        $regraId = (int)($params['id'] ?? 0);
        $pdo->prepare("DELETE FROM fiscal_matriz_regras WHERE id = ? AND instituicao_id = ?")->execute([$regraId, $idLoja]);
        fiscalRegistrarAuditoria($pdo, $idLoja, 'EXCLUSAO_REGRA_MATRIZ', 'fiscal_matriz_regras', $regraId, ['id' => $regraId], $usuarioCtx);
        echo json_encode(['success' => true, 'message' => 'Regra removida da Matriz Tributária.']);
        exit;
    }

    if ($acao === 'simular_enquadramento') {
        $cfg = fiscalObterConfigLoja($pdo, $idLoja);
        $tipo = ($params['tipo'] ?? 'produto') === 'servico' ? 'servico' : 'produto';
        $valor = max(1.0, (float)str_replace(',', '.', (string)($params['valor'] ?? 100)));
        $ncm = trim((string)($params['ncm'] ?? '23091000'));
        $lc116 = trim((string)($params['codigo_servico_lc116'] ?? '05.01'));
        $ufDest = strtoupper(trim((string)($params['uf_destino'] ?? ($cfg['uf'] ?? 'SP'))));
        $docCli = ($params['perfil_cliente'] ?? 'pf') === 'pj' ? '11.222.333/0001-81' : '';
        $indIe = ($params['perfil_cliente'] ?? 'pf') === 'pj' ? 1 : 9;

        $sim = fiscalEnquadrarItemPelaMatriz($pdo, $idLoja, [
            'tipo'                 => $tipo,
            'nome'                 => $tipo === 'servico' ? 'Simulação de Serviço' : 'Simulação de Mercadoria',
            'quantidade'           => 1,
            'valor_unitario'       => $valor,
            'ncm'                  => $ncm,
            'codigo_servico_lc116' => $lc116,
        ], $cfg, [
            'cpf'          => $docCli,
            'indicador_ie' => $indIe,
            'estado'       => $ufDest,
        ]);

        echo json_encode(['success' => true, 'simulacao' => $sim]);
        exit;
    }

    // ════════════════════════════════════════════════════════════════════
    // 9. CONFIGURAÇÃO FISCAL DA UNIDADE & CERTIFICADO DIGITAL A1
    // ════════════════════════════════════════════════════════════════════
    if ($acao === 'salvar_config_fiscal') {
        if ($usuarioCargo === 'Contador') {
            echo json_encode(['success' => false, 'message' => 'Apenas o Gerente da unidade pode alterar certificados e credenciais SEFAZ.']);
            exit;
        }
        $cfgAtual = fiscalObterConfigLoja($pdo, $idLoja);

        $razaoSocial = trim((string)($params['razao_social'] ?? $cfgAtual['razao_social']));
        $cnpj = trim((string)($params['cnpj'] ?? $cfgAtual['cnpj']));
        $ie = trim((string)($params['inscricao_estadual'] ?? $cfgAtual['inscricao_estadual']));
        $im = trim((string)($params['inscricao_municipal'] ?? $cfgAtual['inscricao_municipal']));
        $uf = strtoupper(trim((string)($params['uf'] ?? $cfgAtual['uf'])));
        $regime = in_array($params['regime_tributario'] ?? '', ['simples_nacional', 'simples_excesso', 'lucro_presumido', 'lucro_real'], true)
            ? $params['regime_tributario'] : $cfgAtual['regime_tributario'];
        $ambSefaz = ($params['ambiente_sefaz'] ?? 'homologacao') === 'producao' ? 'producao' : 'homologacao';
        $ambPref = ($params['ambiente_prefeitura'] ?? 'homologacao') === 'producao' ? 'producao' : 'homologacao';
        $serieNfce = max(1, (int)($params['serie_nfce'] ?? $cfgAtual['serie_nfce']));
        $serieNfe = max(1, (int)($params['serie_nfe'] ?? $cfgAtual['serie_nfe']));
        $serieNfse = trim((string)($params['serie_nfse'] ?? $cfgAtual['serie_nfse']));
        $cscId = trim((string)($params['csc_id'] ?? $cfgAtual['csc_id']));
        $cscToken = trim((string)($params['csc_token'] ?? $cfgAtual['csc_token']));
        $aliqDas = (float)str_replace(',', '.', (string)($params['aliquota_simples_das'] ?? $cfgAtual['aliquota_simples_das']));
        $aliqIbs = (float)str_replace(',', '.', (string)($params['aliquota_ibs_padrao'] ?? $cfgAtual['aliquota_ibs_padrao']));
        $aliqCbs = (float)str_replace(',', '.', (string)($params['aliquota_cbs_padrao'] ?? $cfgAtual['aliquota_cbs_padrao']));
        $modoContingencia = !empty($params['modo_contingencia_ativo']) ? 1 : 0;
        $emitirAutoPdv = isset($params['emitir_automatico_pdv']) ? ((int)!empty($params['emitir_automatico_pdv'])) : 1;
        $certValidade = !empty($params['certificado_a1_validade']) ? $params['certificado_a1_validade'] : $cfgAtual['certificado_a1_validade'];
        $certTitular = trim((string)($params['certificado_a1_titular'] ?? ($cfgAtual['certificado_a1_titular'] ?: $razaoSocial)));
        $impNome = trim((string)($params['impressora_nome'] ?? ($cfgAtual['impressora_nome'] ?? 'EPSON TM-T20X Receipt (Térmica 80mm)')));
        $impCaminho = trim((string)($params['impressora_caminho'] ?? ($cfgAtual['impressora_caminho'] ?? '\\\\localhost\\EPSON_TMT20X')));
        $impLargura = (int)($params['impressora_largura_mm'] ?? ($cfgAtual['impressora_largura_mm'] ?? 80));
        if (!in_array($impLargura, [58, 80], true)) {
            $impLargura = 80;
        }
        $impAutoVenda = isset($params['impressora_auto_venda']) ? ((int)!empty($params['impressora_auto_venda'])) : (int)($cfgAtual['impressora_auto_venda'] ?? 0);

        // Se enviou novo arquivo .pfx/.p12 de Certificado A1
        if (isset($_FILES['certificado_pfx']) && $_FILES['certificado_pfx']['error'] === UPLOAD_ERR_OK) {
            $certValidade = date('Y-m-d', strtotime('+365 days'));
            $certTitular = $razaoSocial . ' (ICP-Brasil A1)';
        }

        $pdo->prepare("UPDATE fiscal_config SET
            razao_social = ?, cnpj = ?, inscricao_estadual = ?, inscricao_municipal = ?, uf = ?,
            regime_tributario = ?, ambiente_sefaz = ?, ambiente_prefeitura = ?,
            serie_nfce = ?, serie_nfe = ?, serie_nfse = ?, csc_id = ?, csc_token = ?,
            aliquota_simples_das = ?, aliquota_ibs_padrao = ?, aliquota_cbs_padrao = ?,
            modo_contingencia_ativo = ?, emitir_automatico_pdv = ?,
            certificado_a1_titular = ?, certificado_a1_validade = ?, certificado_a1_status = 'valido',
            impressora_nome = ?, impressora_caminho = ?, impressora_largura_mm = ?, impressora_auto_venda = ?
            WHERE instituicao_id = ?")
            ->execute([
                $razaoSocial, $cnpj, $ie, $im, $uf,
                $regime, $ambSefaz, $ambPref,
                $serieNfce, $serieNfe, $serieNfse, $cscId, $cscToken,
                $aliqDas, $aliqIbs, $aliqCbs,
                $modoContingencia, $emitirAutoPdv,
                $certTitular, $certValidade,
                $impNome, $impCaminho, $impLargura, $impAutoVenda,
                $idLoja,
            ]);

        fiscalRegistrarAuditoria($pdo, $idLoja, 'ALTERACAO_CONFIG_FISCAL', 'fiscal_config', (int)$cfgAtual['id'], [
            'regime_tributario'      => $regime,
            'ambiente_sefaz'         => $ambSefaz,
            'modo_contingencia_ativo'=> $modoContingencia,
            'certificado_validade'   => $certValidade,
        ], $usuarioCtx);

        echo json_encode([
            'success' => true,
            'message' => 'Configurações fiscais e parâmetros do Certificado A1 atualizados com sucesso!',
            'config'  => fiscalObterConfigLoja($pdo, $idLoja),
        ]);
        exit;
    }

    // ════════════════════════════════════════════════════════════════════
    // 10. MONITOR DFe: MANIFESTAÇÃO, CONCILIAÇÃO DE UNIDADES E UPLOAD XML
    // ════════════════════════════════════════════════════════════════════
    if ($acao === 'manifestar_dfe') {
        $dfeId = (int)($params['dfe_id'] ?? ($params['id'] ?? 0));
        $statusManif = trim((string)($params['status_manifestacao'] ?? 'ciencia_operacao'));
        $just = trim((string)($params['justificativa'] ?? ''));
        $res = fiscalManifestarDfe($pdo, $idLoja, $dfeId, $statusManif, $just ?: null, $usuarioCtx);
        echo json_encode($res);
        exit;
    }

    if ($acao === 'conciliar_dfe') {
        if ($usuarioCargo === 'Contador') {
            echo json_encode(['success' => false, 'message' => 'A entrada física no estoque e geração de Contas a Pagar deve ser executada pelo Gerente/Estoque.']);
            exit;
        }
        $dfeId = (int)($params['dfe_id'] ?? ($params['id'] ?? 0));
        $conversoes = isset($params['conversoes']) && is_array($params['conversoes']) ? $params['conversoes'] : [];
        $res = fiscalConciliarEntradaDfe($pdo, $idLoja, $dfeId, $conversoes, $usuarioCtx);
        echo json_encode($res);
        exit;
    }

    if ($acao === 'importar_xml_compra') {
        if ($usuarioCargo === 'Contador') {
            echo json_encode(['success' => false, 'message' => 'A importação de compra com entrada em estoque é restrita à gestão operacional da loja.']);
            exit;
        }
        $xmlContent = '';
        if (isset($_FILES['xml_arquivo']) && $_FILES['xml_arquivo']['error'] === UPLOAD_ERR_OK) {
            $xmlContent = (string)file_get_contents($_FILES['xml_arquivo']['tmp_name']);
        } elseif (!empty($params['xml_conteudo'])) {
            $xmlContent = (string)$params['xml_conteudo'];
        }
        $autoConciliar = !isset($params['auto_conciliar']) || !empty($params['auto_conciliar']);
        $res = fiscalImportarXmlCompra($pdo, $idLoja, $xmlContent, $autoConciliar, $usuarioCtx);
        echo json_encode($res);
        exit;
    }

    if ($acao === 'pagar_conta_fiscal') {
        $contaId = (int)($params['id'] ?? 0);
        $pdo->prepare("UPDATE fiscal_contas_pagar SET status = 'pago', data_pagamento = CURDATE() WHERE id = ? AND instituicao_id = ?")
            ->execute([$contaId, $idLoja]);
        fiscalRegistrarAuditoria($pdo, $idLoja, 'BAIXA_CONTA_PAGAR_DFE', 'fiscal_contas_pagar', $contaId, ['id' => $contaId], $usuarioCtx);
        echo json_encode(['success' => true, 'message' => 'Título de compra baixado como pago!']);
        exit;
    }

    // ════════════════════════════════════════════════════════════════════
    // 11. VALIDADOR PRÉ-SPED & INTEGRIDADE DA AUDITORIA
    // ════════════════════════════════════════════════════════════════════
    if ($acao === 'validar_pre_sped') {
        $competencia = trim((string)($params['competencia'] ?? date('Y-m')));
        $validacao = fiscalValidarPreSped($pdo, $idLoja, $competencia);
        echo json_encode(['success' => true, 'validacao' => $validacao]);
        exit;
    }

    echo json_encode(['success' => false, 'message' => 'Ação fiscal não reconhecida: ' . $acao]);
} catch (Throwable $e) {
    ob_clean();
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'Erro interno no motor fiscal: ' . $e->getMessage()]);
}
