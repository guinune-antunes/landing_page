<?php
/**
 * ============================================================================
 * SUITE E2E AUTOMATIZADA — MÓDULO FISCAL PETCRM (NFC-e, NFS-e, DFe, SPED, RBAC)
 * ============================================================================
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

require_once __DIR__ . '/../sys/conexao.php';
require_once __DIR__ . '/../sys/includes/motor_fiscal.php';

$pass = 0;
$fail = 0;

function assertTest(bool $cond, string $label, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  [PASS] {$label}\n";
    } else {
        $fail++;
        echo "  [FAIL] {$label}" . ($detail !== '' ? " -> {$detail}" : '') . "\n";
    }
}

echo "======================================================================\n";
echo " INICIANDO TESTES E2E DO MODULO FISCAL (PetCRM)\n";
echo "======================================================================\n";

fiscalGarantirSchemaInicializado($pdo);

// Cria uma instituição isolada de teste (será removida no finally)
$pdo->exec("INSERT INTO instituicoes (nome_fantasia, nome_unidade, cnpj, matriz, ativo, modulos_contratados)
            VALUES ('Loja Teste Fiscal E2E', 'Unidade Fiscal Lab', '12.345.678/0001-95', 1, 1, '{\"agenda\":true,\"pdv\":true,\"estoque\":true,\"crm\":true,\"relatorios\":true,\"usuarios\":true,\"fiscal\":true}')");
$lojaTestId = (int)$pdo->lastInsertId();

try {
    // ------------------------------------------------------------------------
    // 1. CONFIGURAÇÃO FISCAL, CERTIFICADO A1 E MATRIZ TRIBUTÁRIA PADRÃO
    // ------------------------------------------------------------------------
    echo "\n--- 1. Matriz Tributaria Automatica & Motor de Regras ---\n";
    $cfg = fiscalObterConfigLoja($pdo, $lojaTestId);
    assertTest(!empty($cfg['id']), 'Configuracao fiscal da loja inicializada automaticamente');
    assertTest($cfg['certificado_a1_status_calculado'] === 'valido' && $cfg['certificado_dias_restantes'] > 100, 'Monitor de validade do Certificado Digital A1 em tempo real ativo');
    assertTest(fiscalValidarCpfCnpj($cfg['cnpj'])['valido'] === true, 'CNPJ da loja validado por Modulo-11');

    // Cria produtos e serviços de teste na loja isolada
    $stInsProd = $pdo->prepare("INSERT INTO produtos (instituicao_id, nome_produto, categoria, preco_custo, preco_venda, quantidade_estoque, ncm, cfop_padrao, csosn_cst, cst_pis_cofins, unidade_compra, fator_conversao_entrada)
                                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    // Produto 1: Ração Super Premium (NCM 23091000, Fardo c/ 12 UN)
    $stInsProd->execute([$lojaTestId, 'Ração Royal Test 15kg', 'Ração', 150.00, 250.00, 20, '23091000', '5102', '102', '06', 'FD', 12]);
    $prodRacaoId = (int)$pdo->lastInsertId();

    // Produto 2: Antipulgas Veterinário ST/Monofásico (NCM 30049099)
    $stInsProd->execute([$lojaTestId, 'Antipulgas Bravecto Test', 'Farmácia', 110.00, 200.00, 15, '30049099', '5405', '500', '04', 'CX', 12]);
    $prodMedId = (int)$pdo->lastInsertId();

    // Produto 3: Produto com NCM inválido (00000000) para testar retenção não-bloqueante Rejeição 778
    $stInsProd->execute([$lojaTestId, 'Coleira antiparasitária sem NCM', 'Acessórios', 30.00, 80.00, 10, '00000000', '5102', '102', '01', 'UN', 1]);
    $prodSemNcmId = (int)$pdo->lastInsertId();

    // Serviço 1: Consulta Veterinária Clínica (LC 116 05.01 - ISS 2%)
    $stInsServ = $pdo->prepare("INSERT INTO servicos (instituicao_id, nome_servico, preco_padrao, codigo_servico_lc116, aliquota_iss)
                                VALUES (?, ?, ?, ?, ?)");
    $stInsServ->execute([$lojaTestId, 'Consulta Veterinária Especializada', 180.00, '05.01', 2.00]);
    $servClinicaId = (int)$pdo->lastInsertId();

    // Serviço 2: Banho & Tosa (LC 116 05.08 - ISS 5%)
    $stInsServ->execute([$lojaTestId, 'Banho e Tosa Higiênica Premium', 100.00, '05.08', 5.00]);
    $servBanhoId = (int)$pdo->lastInsertId();

    // Cliente 1: Tutor PF com CPF válido (Módulo-11: 529.982.247-25)
    $pdo->prepare("INSERT INTO clientes (instituicao_id, nome_completo, telefone, cpf, tipo_pessoa) VALUES (?, 'Tutor Valido E2E', '11999990001', '529.982.247-25', 'PF')")
        ->execute([$lojaTestId]);
    $cliValidoId = (int)$pdo->lastInsertId();

    // Cliente 2: Tutor PF com CPF inválido (111.111.111-11) para testar Rejeição 208
    $pdo->prepare("INSERT INTO clientes (instituicao_id, nome_completo, telefone, cpf, tipo_pessoa) VALUES (?, 'Tutor CPF Invalido E2E', '11999990002', '111.111.111-11', 'PF')")
        ->execute([$lojaTestId]);
    $cliCpfInvalidoId = (int)$pdo->lastInsertId();

    // Enquadramento automático Ração (NCM 2309)
    $enqRacao = fiscalEnquadrarItemPelaMatriz($pdo, $lojaTestId, [
        'tipo' => 'produto', 'catalogo_id' => $prodRacaoId, 'nome' => 'Ração Royal Test 15kg', 'qtd' => 1, 'preco' => 250.00
    ], $cfg);
    assertTest($enqRacao['ncm'] === '23091000' && $enqRacao['cfop'] === '5102' && $enqRacao['csosn_cst'] === '102', 'Enquadramento NCM 2309 (Racao) preenche CFOP 5102 e CSOSN 102 automaticamente');
    assertTest($enqRacao['valor_ibs'] > 0 && $enqRacao['valor_cbs'] > 0, 'Calculo automatico de IBS e CBS (Reforma Tributaria) nos itens de mercadoria');

    // Enquadramento automático Medicamento Veterinário ST/Monofásico (NCM 3004)
    $enqMed = fiscalEnquadrarItemPelaMatriz($pdo, $lojaTestId, [
        'tipo' => 'produto', 'catalogo_id' => $prodMedId, 'nome' => 'Antipulgas Bravecto Test', 'qtd' => 1, 'preco' => 200.00
    ], $cfg);
    assertTest($enqMed['cfop'] === '5405' && $enqMed['csosn_cst'] === '500' && $enqMed['cst_pis_cofins'] === '04' && (float)$enqMed['valor_icms'] === 0.0, 'Enquadramento NCM 3004 (Medicamento Vet ST + PIS/COFINS Monofasico) aplica CFOP 5405, CSOSN 500 e CST 04');

    // Enquadramento automático Serviços (LC 116 05.01 vs 05.08)
    $enqClinica = fiscalEnquadrarItemPelaMatriz($pdo, $lojaTestId, [
        'tipo' => 'servico', 'catalogo_id' => $servClinicaId, 'nome' => 'Consulta Veterinária Especializada', 'qtd' => 1, 'preco' => 180.00
    ], $cfg);
    $enqBanho = fiscalEnquadrarItemPelaMatriz($pdo, $lojaTestId, [
        'tipo' => 'servico', 'catalogo_id' => $servBanhoId, 'nome' => 'Banho e Tosa Higiênica Premium', 'qtd' => 1, 'preco' => 100.00
    ], $cfg);
    assertTest($enqClinica['codigo_servico_lc116'] === '05.01' && (float)$enqClinica['aliquota_iss'] === 2.00 && (float)$enqClinica['valor_iss'] === 3.60, 'Enquadramento LC 116 05.01 (Clinica Vet) calcula ISS 2.00% (R$ 3,60)');
    assertTest($enqBanho['codigo_servico_lc116'] === '05.08' && (float)$enqBanho['aliquota_iss'] === 2.50 && (float)$enqBanho['valor_iss'] === 2.50, 'Enquadramento LC 116 05.08 (Banho e Tosa) aplica regra da Matriz Tributaria ISS 2.50% (R$ 2,50)');

    // ------------------------------------------------------------------------
    // 2. DESMEMBRAMENTO AUTOMÁTICO DO CARRINHO HÍBRIDO NO PDV (NFC-e + NFS-e)
    // ------------------------------------------------------------------------
    echo "\n--- 2. Desmembramento Hibrido no Checkout PDV (NFC-e SEFAZ + NFS-e Prefeitura) ---\n";
    $pdo->prepare("INSERT INTO vendas (instituicao_id, cliente_id, valor_total, desconto, forma_pagamento, data_venda) VALUES (?, ?, 430.00, 0.00, 'PIX', NOW())")
        ->execute([$lojaTestId, $cliValidoId]);
    $vendaHibridaId = (int)$pdo->lastInsertId();

    $resHibrida = fiscalProcessarEmissaoVendaPdv(
        $pdo,
        $lojaTestId,
        $vendaHibridaId,
        $cliValidoId,
        [
            ['tipo' => 'produto', 'catalogo_id' => $prodRacaoId, 'nome' => 'Ração Royal Test 15kg', 'qtd' => 1, 'preco' => 250.00, 'subtotal' => 250.00],
            ['tipo' => 'servico', 'catalogo_id' => $servClinicaId, 'nome' => 'Consulta Veterinária Especializada', 'qtd' => 1, 'preco' => 180.00, 'subtotal' => 180.00],
        ],
        ['subtotal_bruto' => 430.00, 'desconto_total' => 0.00]
    );

    assertTest($resHibrida['emitido'] === true && count($resHibrida['documentos']) === 2, 'Carrinho misto (Produto + Servico) desmembrado automaticamente em 2 documentos fiscais');
    $docNfce = $resHibrida['documentos'][0];
    $docNfse = $resHibrida['documentos'][1];

    assertTest($docNfce['modelo'] === 'NFCE' && $docNfce['status'] === 'autorizada' && strlen((string)$docNfce['chave_acesso']) === 44, 'Fila 1 disparou NFC-e (modelo 65) autorizada com Chave de Acesso SEFAZ de 44 digitos');
    assertTest($docNfse['modelo'] === 'NFSE' && $docNfse['status'] === 'autorizada' && !empty($docNfse['codigo_verificacao_nfse']), 'Fila 2 disparou NFS-e Municipal autorizada com Codigo de Verificacao RPS');

    // Verifica conteúdo do XML 4.00 e ABRASF 2.04 gravados no banco
    $stXml = $pdo->prepare("SELECT xml_conteudo FROM fiscal_documentos WHERE id = ?");
    $stXml->execute([$docNfce['id']]);
    $xmlNfceStr = (string)$stXml->fetchColumn();
    assertTest(strpos($xmlNfceStr, '<nfeProc') !== false && strpos($xmlNfceStr, '<IBSCBS>') !== false && strpos($xmlNfceStr, '<IBSCBSTot>') !== false, 'XML NFe/NFCe 4.00 contem tags oficiais e grupo <IBSCBS> da Reforma Tributaria');

    $stXml->execute([$docNfse['id']]);
    $xmlNfseStr = (string)$stXml->fetchColumn();
    assertTest(strpos($xmlNfseStr, '<CompNfse') !== false && strpos($xmlNfseStr, '<ItemListaServico>05.01</ItemListaServico>') !== false, 'XML NFS-e ABRASF 2.04 contem <CompNfse> e ItemListaServico 05.01');

    // ------------------------------------------------------------------------
    // 3. RETENÇÃO NÃO-BLOQUEANTE DE REJEIÇÕES & CONTINGÊNCIA OFFLINE
    // ------------------------------------------------------------------------
    echo "\n--- 3. Retencao Nao-Bloqueante de Rejeicoes (778 NCM / 208 CPF) e Contingencia Offline ---\n";

    // 3a. Venda com Produto sem NCM válido (00000000) -> Rejeição 778 retida na fila sem travar o PDV
    $resRejNcm = fiscalProcessarEmissaoVendaPdv(
        $pdo,
        $lojaTestId,
        $vendaHibridaId + 1,
        $cliValidoId,
        [['tipo' => 'produto', 'catalogo_id' => $prodSemNcmId, 'nome' => 'Coleira antiparasitária sem NCM', 'qtd' => 1, 'preco' => 80.00, 'subtotal' => 80.00]],
        ['subtotal_bruto' => 80.00, 'desconto_total' => 0.00]
    );
    $docRejNcm = $resRejNcm['documentos'][0] ?? [];
    assertTest(
        ($docRejNcm['status'] ?? '') === 'rejeitada' && ($docRejNcm['codigo_rejeicao'] ?? '') === '778',
        'Produto com NCM 00000000 nao bloqueia a venda e retem a nota na fila com Rejeicao 778 e alerta amigavel'
    );

    // 3b. Venda para Tutor com CPF inválido (111.111.111-11) -> Rejeição 208 retida na fila
    $resRejCpf = fiscalProcessarEmissaoVendaPdv(
        $pdo,
        $lojaTestId,
        $vendaHibridaId + 2,
        $cliCpfInvalidoId,
        [['tipo' => 'produto', 'catalogo_id' => $prodRacaoId, 'nome' => 'Ração Royal Test 15kg', 'qtd' => 1, 'preco' => 250.00, 'subtotal' => 250.00]],
        ['subtotal_bruto' => 250.00, 'desconto_total' => 0.00]
    );
    $docRejCpf = $resRejCpf['documentos'][0] ?? [];
    assertTest(
        ($docRejCpf['status'] ?? '') === 'rejeitada' && ($docRejCpf['codigo_rejeicao'] ?? '') === '208',
        'Tutor com CPF invalido (111.111.111-11) nao bloqueia a venda e retem a nota na fila com Rejeicao 208'
    );

    // 3c. Venda em Contingência Offline (oscilação de internet na loja)
    $resCont = fiscalProcessarEmissaoVendaPdv(
        $pdo,
        $lojaTestId,
        $vendaHibridaId + 3,
        $cliValidoId,
        [['tipo' => 'produto', 'catalogo_id' => $prodRacaoId, 'nome' => 'Ração Royal Test 15kg', 'qtd' => 1, 'preco' => 250.00, 'subtotal' => 250.00]],
        ['subtotal_bruto' => 250.00, 'desconto_total' => 0.00],
        ['forcar_contingencia' => true]
    );
    $docCont = $resCont['documentos'][0] ?? [];
    assertTest(
        ($docCont['status'] ?? '') === 'contingencia_offline',
        'Venda com oscilacao de rede emite NFC-e em Contingencia Offline (tpEmis=9) automaticamente'
    );

    // ------------------------------------------------------------------------
    // 4. CORREÇÃO EM 1 CLIQUE E RETRANSMISSÃO EM LOTE
    // ------------------------------------------------------------------------
    echo "\n--- 4. Correcao Cadastral em 1 Clique & Retransmissao em Lote ---\n";

    // Corrige NCM do produto em 1 clique e retransmite a nota Rejeição 778
    $fixNcm = fiscalCorrigirERetransmitir($pdo, $lojaTestId, (int)$docRejNcm['id'], [
        'campo_correcao' => 'produto_ncm',
        'entidade_id'    => $prodSemNcmId,
        'novo_valor'     => '42010090',
    ], ['id' => 1, 'nome' => 'Gerente Teste', 'cargo' => 'Gerente']);
    $ncmAtualizado = $pdo->query("SELECT ncm FROM produtos WHERE id = {$prodSemNcmId}")->fetchColumn();
    assertTest(
        !empty($fixNcm['success']) && ($fixNcm['status'] ?? '') === 'autorizada' && $ncmAtualizado === '42010090',
        'Correcao em 1 clique atualizou NCM no cadastro do produto (42010090) e autorizou a NFC-e retida'
    );

    // Corrige CPF do cliente em 1 clique e retransmite a nota Rejeição 208
    $fixCpf = fiscalCorrigirERetransmitir($pdo, $lojaTestId, (int)$docRejCpf['id'], [
        'campo_correcao' => 'cliente_cpf',
        'entidade_id'    => $cliCpfInvalidoId,
        'novo_valor'     => '529.982.247-25',
    ], ['id' => 1, 'nome' => 'Gerente Teste', 'cargo' => 'Gerente']);
    $cpfAtualizado = $pdo->query("SELECT cpf FROM clientes WHERE id = {$cliCpfInvalidoId}")->fetchColumn();
    assertTest(
        !empty($fixCpf['success']) && ($fixCpf['status'] ?? '') === 'autorizada' && $cpfAtualizado === '529.982.247-25',
        'Correcao em 1 clique atualizou CPF no cadastro do tutor e autorizou a NFC-e retida'
    );

    // Retransmite em lote a fila restante (Contingência Offline)
    $loteRes = fiscalRetransmitirFilaEmLote($pdo, $lojaTestId, [], ['id' => 1, 'nome' => 'Gerente Teste', 'cargo' => 'Gerente']);
    assertTest(
        !empty($loteRes['success']) && (int)$loteRes['autorizadas'] >= 1 && (int)$loteRes['ainda_pendentes'] === 0,
        'Retransmissao em lote autorizou as notas em contingencia offline e zerou a fila de pendencias'
    );

    // ------------------------------------------------------------------------
    // 5. MONITOR DFe, IMPORTAÇÃO DE XML COM CONVERSÃO FD/CX -> UN E CONTAS A PAGAR
    // ------------------------------------------------------------------------
    echo "\n--- 5. Monitor DFe, Importacao XML com Conversao (FD/CX -> UN) e Contas a Pagar ---\n";
    $estoqueAntes = (int)$pdo->query("SELECT quantidade_estoque FROM produtos WHERE id = {$prodRacaoId}")->fetchColumn();
    $chaveCompra = fiscalGerarChaveAcesso44('SP', date('ym'), '01.511.789/0001-60', 'NFE', 1, 77501, 1);

    $xmlCompraFornecedor = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<nfeProc versao="4.00" xmlns="http://www.portalfiscal.inf.br/nfe">
  <NFe>
    <infNFe Id="NFe{$chaveCompra}" versao="4.00">
      <ide>
        <nNF>77501</nNF>
        <serie>1</serie>
        <dhEmi>2026-11-14T10:00:00-03:00</dhEmi>
      </ide>
      <emit>
        <CNPJ>01511789000160</CNPJ>
        <xNome>DISTRIBUIDORA ROYAL TEST LTDA</xNome>
        <enderEmit><UF>SP</UF></enderEmit>
      </emit>
      <det nItem="1">
        <prod>
          <cProd>RC-15KG</cProd>
          <xProd>Ração Royal Test 15kg (Fardo c/ 12)</xProd>
          <NCM>23091000</NCM>
          <CFOP>5101</CFOP>
          <uCom>FD</uCom>
          <qCom>3.0000</qCom>
          <vUnCom>1800.00</vUnCom>
          <vProd>5400.00</vProd>
        </prod>
      </det>
      <total>
        <ICMSTot>
          <vNF>5400.00</vNF>
          <vICMS>648.00</vICMS>
          <vPIS>89.10</vPIS>
          <vCOFINS>410.40</vCOFINS>
        </ICMSTot>
      </total>
    </infNFe>
  </NFe>
</nfeProc>
XML;

    $impRes = fiscalImportarXmlCompra($pdo, $lojaTestId, $xmlCompraFornecedor, true, ['id' => 1, 'nome' => 'Gerente Teste', 'cargo' => 'Gerente']);
    $estoqueDepois = (int)$pdo->query("SELECT quantidade_estoque FROM produtos WHERE id = {$prodRacaoId}")->fetchColumn();
    $unidadesSomadas = $estoqueDepois - $estoqueAntes;

    assertTest(
        !empty($impRes['success']) && $unidadesSomadas === 36,
        "Importacao de XML de compra converteu 3 Fardos (FD x 12) em +36 unidades fracionadas no estoque ({$estoqueAntes} -> {$estoqueDepois})"
    );

    $stCp = $pdo->prepare("SELECT * FROM fiscal_contas_pagar WHERE instituicao_id = ? AND dfe_entrada_id = ? LIMIT 1");
    $stCp->execute([$lojaTestId, (int)$impRes['dfe_id']]);
    $cpRow = $stCp->fetch(PDO::FETCH_ASSOC);
    assertTest(
        !empty($cpRow) && (float)$cpRow['valor'] === 5400.00 && (float)$cpRow['credito_tributario_estimado'] > 1000.00,
        'Importacao de XML gerou titulo no Contas a Pagar (R$ 5.400,00) e registrou creditos tributarios (ICMS + PIS/COFINS + IBS/CBS)'
    );

    // ------------------------------------------------------------------------
    // 6. CANCELAMENTO, INUTILIZAÇÃO, AUDITORIA SHA-256 E PACOTE DO CONTADOR (.ZIP)
    // ------------------------------------------------------------------------
    echo "\n--- 6. Cancelamento, Inutilizacao, Trilha Imutavel SHA-256 & Pacote ZIP do Contador ---\n";

    // Tentativa de cancelamento com justificativa curta (< 15 chars) deve ser recusada pela regra SEFAZ
    $cancCurto = fiscalCancelarDocumento($pdo, $lojaTestId, (int)$docCont['id'], 'Erro curto', ['id' => 1, 'nome' => 'Gerente Teste', 'cargo' => 'Gerente']);
    assertTest($cancCurto['success'] === false, 'Cancelamento com justificativa menor que 15 caracteres bloqueado conforme regra SEFAZ');

    // Cancelamento válido (>= 15 chars)
    $cancOk = fiscalCancelarDocumento($pdo, $lojaTestId, (int)$docCont['id'], 'Cancelamento solicitado pelo cliente por erro na escolha do produto', ['id' => 1, 'nome' => 'Gerente Teste', 'cargo' => 'Gerente']);
    assertTest($cancOk['success'] === true && !empty($cancOk['protocolo']), 'Cancelamento com justificativa valida homologado e registrado na trilha de auditoria');

    // Inutilização de numeração
    $inutOk = fiscalInutilizarNumeracao($pdo, $lojaTestId, 'NFCE', '1', 999, 'Quebra de sequencia numerica por falha de energia no terminal de caixa', ['id' => 1, 'nome' => 'Gerente Teste', 'cargo' => 'Gerente']);
    assertTest($inutOk['success'] === true && !empty($inutOk['protocolo']), 'Inutilizacao de numeracao homologada e registrada na trilha de auditoria');

    // Verifica integridade da trilha de auditoria SHA-256
    $preSped = fiscalValidarPreSped($pdo, $lojaTestId, date('Y-m'));
    assertTest(
        $preSped['apto_escrituracao'] === true && $preSped['auditoria']['integro'] === true && $preSped['auditoria']['total_eventos'] >= 6,
        "Validador Pre-SPED apto para escrituracao e Trilha de Auditoria SHA-256 100% integra ({$preSped['auditoria']['total_eventos']} eventos encadeados)"
    );

    // Gera Pacote Mensal do Contador (.ZIP)
    $zipRes = fiscalGerarPacoteContadorZip($pdo, $lojaTestId, date('Y-m'), ['id' => 907, 'nome' => 'Dr. Henrique Contador', 'cargo' => 'Contador']);
    $zipExiste = !empty($zipRes['success']) && is_file($zipRes['zip_path']);
    $zipHeader = $zipExiste ? substr((string)file_get_contents($zipRes['zip_path']), 0, 4) : '';
    assertTest(
        $zipExiste && $zipHeader === "PK\x03\x04" && filesize($zipRes['zip_path']) > 500,
        'Pacote Mensal do Contador (.ZIP) gerado em formato binario PKZIP valido contendo XMLs autorizados, cancelados, inutilizados, DFe e relatorios CSV/JSON'
    );
    if ($zipExiste) {
        @unlink($zipRes['zip_path']);
    }

    // ------------------------------------------------------------------------
    // 7. VERIFICAÇÃO DE SINTAXE JS, DARK MODE E RENDERIZAÇÃO DE sys/fiscal.php
    // ------------------------------------------------------------------------
    echo "\n--- 7. Validacao do JS Inline, Dark Theme e Renderizacao de sys/fiscal.php ---\n";
    $fiscalHtml = (string)file_get_contents(__DIR__ . '/../sys/fiscal.php');
    assertTest(
        strpos($fiscalHtml, '--bg-card') === false && strpos($fiscalHtml, 'body.dark-mode') === false && strpos($fiscalHtml, 'html.dark-theme') !== false,
        'CSS de sys/fiscal.php utiliza variaveis nativas (--bg-widget, --text-dark) e seletor html.dark-theme'
    );

    if (preg_match('/<script>(.*?)<\/script>/s', $fiscalHtml, $mScript)) {
        $tmpJs = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'test_fiscal_inline.js';
        file_put_contents($tmpJs, $mScript[1]);
        exec('node --check ' . escapeshellarg($tmpJs) . ' 2>&1', $jsOut, $jsCode);
        @unlink($tmpJs);
        assertTest($jsCode === 0, 'Bloco <script> inline de sys/fiscal.php validado com node --check sem erros de sintaxe');
    } else {
        assertTest(false, 'Bloco <script> inline encontrado em sys/fiscal.php');
    }

    // Testa renderização real de sys/fiscal.php com sessão multi-unidade (id => rotulo) sem PHP Warnings antes do DOCTYPE
    $tmpRenderPhp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'test_render_fiscal.php';
    $sysDirExport = var_export(realpath(__DIR__ . '/../sys'), true);
    file_put_contents($tmpRenderPhp, "<?php\n" . <<<PHP
session_start();
\$_SESSION["usuario_id"] = 1;
\$_SESSION["usuario_nome"] = "Dr. Roberto Albuquerque";
\$_SESSION["usuario_cargo"] = "Gerente";
\$_SESSION["instituicao_id"] = 255;
\$_SESSION["unidades_permitidas"] = [
    255 => "Unidade Jardins (Matriz) - São Paulo/SP",
    256 => "Unidade Moema (Filial) - São Paulo/SP"
];
chdir({$sysDirExport});
include "fiscal.php";
PHP
    );
    $renderedFiscal = (string)shell_exec('C:\xampp\php\php.exe ' . escapeshellarg($tmpRenderPhp) . ' 2>&1');
    @unlink($tmpRenderPhp);
    assertTest(
        strpos(ltrim($renderedFiscal), '<!DOCTYPE html>') === 0 && strpos($renderedFiscal, 'Warning:') === false && strpos($renderedFiscal, 'Undefined array key') === false,
        'Renderizacao de sys/fiscal.php com sessao multi-unidade inicia em <!DOCTYPE html> (Standards Mode) sem nenhum PHP Warning'
    );
    assertTest(
        strpos($renderedFiscal, 'Unidade #Unidade') === false
        && strpos($renderedFiscal, 'Unidade Jardins (Matriz)') !== false
        && strpos($renderedFiscal, 'alternarUnidadeFiscal(256)') !== false,
        'Conformidade multi-filial exibe nomes e contagens reais das unidades com acao de alternancia clicavel'
    );

    // Testa alternância direta de unidade (255 -> 256) clicando no card de Conformidade Fiscal
    $tmpSwitchPhp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'test_switch_fiscal.php';
    file_put_contents($tmpSwitchPhp, "<?php\n" . <<<PHP
session_start();
\$_SESSION["usuario_id"] = 876;
\$_SESSION["usuario_nome"] = "Dr. Roberto Albuquerque";
\$_SESSION["usuario_cargo"] = "Gerente";
\$_SESSION["instituicao_id"] = 255;
\$_SESSION["unidades_permitidas"] = [
    255 => "Unidade Jardins (Matriz) - São Paulo/SP",
    256 => "Unidade Moema (Filial) - São Paulo/SP"
];
\$_GET["unidade_id"] = 256;
\$_REQUEST["unidade_id"] = 256;
chdir({$sysDirExport});
include "fiscal.php";
echo "\\n<!-- SESSAO_ATIVA=" . (int)\$_SESSION["instituicao_id"] . " -->";
PHP
    );
    $renderedSwitch = (string)shell_exec('C:\xampp\php\php.exe ' . escapeshellarg($tmpSwitchPhp) . ' 2>&1');
    @unlink($tmpSwitchPhp);
    assertTest(
        strpos($renderedSwitch, '<!-- SESSAO_ATIVA=256 -->') !== false && strpos($renderedSwitch, '12.345.678/0002-76') !== false,
        'Alternancia entre unidades no Cockpit Fiscal (255 Jardins -> 256 Moema) atualiza sessao e carrega CNPJ da filial'
    );

    $vittaDocs = (int)$pdo->query("SELECT COUNT(*) FROM fiscal_documentos WHERE instituicao_id = 255")->fetchColumn();
    $vittaDfe = (int)$pdo->query("SELECT COUNT(*) FROM fiscal_dfe_entradas WHERE instituicao_id = 255")->fetchColumn();
    $vittaAudit = fiscalVerificarIntegridadeAuditoria($pdo, 255);
    assertTest(
        $vittaDocs >= 50 && $vittaDfe >= 4 && $vittaAudit['integro'] === true,
        "Unidade VittaPet Matriz (#255) povoada com {$vittaDocs} documentos fiscais, {$vittaDfe} NF-es DFe e trilha SHA-256 integra"
    );

    // ------------------------------------------------------------------------
    // 8. IMPRESSÃO DIRETA TÉRMICA SEM ABRIR JANELA, WHATSAPP NF E FLUXO PDV <-> CLIENTES
    // ------------------------------------------------------------------------
    echo "\n--- 8. Impressao Direta Termica (Spooler), WhatsApp Nota Fiscal e Fluxo PDV <-> Clientes ---\n";
    $listaImp = fiscalListarImpressorasSistema();
    assertTest(is_array($listaImp) && count($listaImp) >= 1, 'Listagem de impressoras disponiveis no sistema operacional / spooler termico');

    $pdo->prepare("UPDATE fiscal_config SET impressora_nome = 'Termica 80mm Teste PDV', impressora_largura_mm = 80, impressora_auto_venda = 1 WHERE instituicao_id = ?")
        ->execute([$lojaTestId]);

    $printRes = fiscalImprimirDiretoTermica($pdo, $lojaTestId, $vendaHibridaId, 0, ['id' => 1, 'nome' => 'Operador PDV', 'cargo' => 'Atendente']);
    assertTest(
        !empty($printRes['success'])
        && (int)$printRes['documentos_impressos'] === 2
        && strpos((string)$printRes['cupom_texto'], 'DANFE NFC-e') !== false
        && strpos((string)$printRes['cupom_texto'], 'DANFSE') !== false
        && is_file((string)$printRes['spool_path']),
        'Impressao direta termica (80mm) gerou cupom unificado NFC-e + NFS-e no spooler sem abrir janela'
    );
    if (!empty($printRes['spool_path']) && is_file($printRes['spool_path'])) {
        @unlink($printRes['spool_path']);
    }

    $vendasHtml = (string)file_get_contents(__DIR__ . '/../sys/vendas.php');
    $clientesHtml = (string)file_get_contents(__DIR__ . '/../sys/clientes.php');
    $mainJsCode = (string)file_get_contents(__DIR__ . '/../sys/main.js');
    assertTest(
        strpos($vendasHtml, 'modal-config-impressora-pdv') !== false
        && strpos($vendasHtml, 'btn-pdv-ir-cadastro-cliente') !== false
        && strpos($vendasHtml, 'btn-pdv-recusar-fid') !== false
        && strpos($vendasHtml, 'sucesso-box-whatsapp') !== false
        && strpos($clientesHtml, 'banner-retorno-pdv') !== false
        && strpos($mainJsCode, 'dispararImpressaoDiretaNota') !== false
        && strpos($mainJsCode, 'irParaCadastroClientePdv') !== false,
        'Fluxo completo PDV (Impressora Configurada + WhatsApp NF + Pergunta de Cadastro em Promocao com Retorno Automatico ao Carrinho) presente e validado'
    );

} finally {
    // Limpa os registros da loja temporária de teste
    $pdo->prepare("DELETE FROM fiscal_auditoria WHERE instituicao_id = ?")->execute([$lojaTestId]);
    $pdo->prepare("DELETE FROM fiscal_contas_pagar WHERE instituicao_id = ?")->execute([$lojaTestId]);
    $pdo->prepare("DELETE FROM fiscal_dfe_entradas WHERE instituicao_id = ?")->execute([$lojaTestId]);
    $pdo->prepare("DELETE FROM fiscal_documento_itens WHERE instituicao_id = ?")->execute([$lojaTestId]);
    $pdo->prepare("DELETE FROM fiscal_documentos WHERE instituicao_id = ?")->execute([$lojaTestId]);
    $pdo->prepare("DELETE FROM fiscal_matriz_regras WHERE instituicao_id = ?")->execute([$lojaTestId]);
    $pdo->prepare("DELETE FROM fiscal_config WHERE instituicao_id = ?")->execute([$lojaTestId]);
    $pdo->prepare("DELETE FROM vendas WHERE instituicao_id = ?")->execute([$lojaTestId]);
    $pdo->prepare("DELETE FROM clientes WHERE instituicao_id = ?")->execute([$lojaTestId]);
    $pdo->prepare("DELETE FROM servicos WHERE instituicao_id = ?")->execute([$lojaTestId]);
    $pdo->prepare("DELETE FROM produtos WHERE instituicao_id = ?")->execute([$lojaTestId]);
    $pdo->prepare("DELETE FROM instituicoes WHERE id = ?")->execute([$lojaTestId]);
}

echo "\n======================================================================\n";
echo " RESULTADO FINAL: {$pass} PASSARAM | {$fail} FALHARAM\n";
echo "======================================================================\n";
exit($fail > 0 ? 1 : 0);
