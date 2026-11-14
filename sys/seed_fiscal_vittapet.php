<?php
/**
 * ============================================================================
 * SEED REALISTA DO MÓDULO FISCAL — VITTAPET (MATRIZ JARDINS & FILIAL MOEMA)
 * ============================================================================
 * Popula documentos fiscais reais (NFC-e / NFS-e) a partir das vendas do PDV,
 * fila de pendências/contingência para teste de correção em 1 clique,
 * entradas DFe de distribuidores com conversão de Fardos/Caixas -> Unidades,
 * trilha de auditoria SHA-256 encadeada e usuário Contador RBAC.
 */

require_once __DIR__ . '/conexao.php';
require_once __DIR__ . '/includes/motor_fiscal.php';

fiscalGarantirSchemaInicializado($pdo);

/**
 * Converte os 9 primeiros dígitos de um CPF em um CPF de 11 dígitos válido (Módulo 11).
 */
function gerarCpfValidoMod11(string $raw): string {
    $d = preg_replace('/\D/', '', $raw);
    if (strlen($d) < 9 || preg_match('/^(\d)\1{8}/', $d)) {
        $d = str_pad((string)crc32($raw), 9, '3', STR_PAD_LEFT);
    }
    $base = substr($d, 0, 9);
    for ($t = 9; $t < 11; $t++) {
        $soma = 0;
        for ($c = 0; $c < $t; $c++) {
            $soma += ((int)$base[$c]) * (($t + 1) - $c);
        }
        $dig = ((10 * $soma) % 11) % 10;
        $base .= (string)$dig;
    }
    return substr($base, 0, 3) . '.' . substr($base, 3, 3) . '.' . substr($base, 6, 3) . '-' . substr($base, 9, 2);
}

$lojas = $pdo->query("
    SELECT id, nome_fantasia, nome_unidade, cnpj, matriz
    FROM instituicoes
    WHERE nome_fantasia LIKE '%VittaPet%' OR id <= 3
    ORDER BY CASE WHEN nome_fantasia LIKE '%VittaPet%' THEN 0 ELSE 1 END, id ASC
    LIMIT 6
")->fetchAll(PDO::FETCH_ASSOC);

echo "Encontradas " . count($lojas) . " unidades para seed fiscal.\n";

// Cria ou atualiza o usuário Contador externo vinculado à VittaPet Matriz
$primeiraLojaId = !empty($lojas) ? (int)$lojas[0]['id'] : 1;
$stCheckCont = $pdo->prepare("SELECT id FROM usuarios WHERE email = 'contador@vittapet.com.br' LIMIT 1");
$stCheckCont->execute();
$contadorId = (int)$stCheckCont->fetchColumn();
$senhaHash = password_hash('123456', PASSWORD_DEFAULT);
$permContador = json_encode(['fiscal' => true, 'relatorios' => true], JSON_UNESCAPED_UNICODE);

if ($contadorId > 0) {
    $pdo->prepare("UPDATE usuarios SET cargo = 'Contador', instituicao_id = ?, permissoes = ?, acesso_rede = 1, ativo = 1 WHERE id = ?")
        ->execute([$primeiraLojaId, $permContador, $contadorId]);
} else {
    $pdo->prepare("INSERT INTO usuarios (instituicao_id, nome, email, senha_hash, cargo, permissoes, acesso_rede, ativo) VALUES (?, 'Dr. Henrique Contabilidade Fiscal (CRC-SP)', 'contador@vittapet.com.br', ?, 'Contador', ?, 1, 1)")
        ->execute([$primeiraLojaId, $senhaHash, $permContador]);
    $contadorId = (int)$pdo->lastInsertId();
}
echo "[OK] Usuario Contador RBAC garantido: contador@vittapet.com.br (senha: 123456, ID: {$contadorId}, Loja: {$primeiraLojaId})\n";

foreach ($lojas as $idx => $loja) {
    $lojaId = (int)$loja['id'];
    $nomeLoja = $loja['nome_fantasia'] . (!empty($loja['nome_unidade']) ? ' - ' . $loja['nome_unidade'] : '');

    // Garante configuração fiscal e matriz tributária padrão da unidade
    $cfg = fiscalObterConfigLoja($pdo, $lojaId);

    // Ajusta CNPJ válido (Módulo-11) e dados municipais
    $cnpjPadrao = ($idx === 0) ? '12.345.678/0001-95' : (($idx === 1) ? '12.345.678/0002-76' : '12.345.678/0001-95');
    if (!fiscalValidarCpfCnpj($cfg['cnpj'])['valido']) {
        $pdo->prepare("UPDATE fiscal_config SET cnpj = ?, inscricao_estadual = ?, inscricao_municipal = ? WHERE instituicao_id = ?")
            ->execute([$cnpjPadrao, '110.042.490.114', '4.589.201-8', $lojaId]);
        $cfg = fiscalObterConfigLoja($pdo, $lojaId);
    }

    // Normaliza os CPFs dos clientes vinculados às últimas 50 vendas da loja para que passem no Módulo-11
    $stClisVenda = $pdo->prepare("
        SELECT DISTINCT c.id, c.cpf
        FROM vendas v
        INNER JOIN clientes c ON c.id = v.cliente_id
        WHERE v.instituicao_id = ?
        ORDER BY v.id DESC
        LIMIT 80
    ");
    $stClisVenda->execute([$lojaId]);
    $stUpdCpf = $pdo->prepare("UPDATE clientes SET cpf = ? WHERE id = ?");
    foreach ($stClisVenda->fetchAll(PDO::FETCH_ASSOC) as $cRow) {
        if (!empty($cRow['cpf']) && !fiscalValidarCpfCnpj($cRow['cpf'])['valido']) {
            $stUpdCpf->execute([gerarCpfValidoMod11($cRow['cpf'] . '-' . $cRow['id']), (int)$cRow['id']]);
        }
    }

    // Se tinha menos de 45 autorizadas, limpa e re-emite a partir das 45 vendas reais
    $stAutCount = $pdo->prepare("SELECT COUNT(*) FROM fiscal_documentos WHERE instituicao_id = ? AND status = 'autorizada'");
    $stAutCount->execute([$lojaId]);
    $totalAutorizadas = (int)$stAutCount->fetchColumn();

    if ($totalAutorizadas < 50 && in_array($lojaId, [255, 256], true)) {
        $pdo->prepare("DELETE FROM fiscal_documento_itens WHERE instituicao_id = ?")->execute([$lojaId]);
        $pdo->prepare("DELETE FROM fiscal_documentos WHERE instituicao_id = ?")->execute([$lojaId]);
        $pdo->prepare("UPDATE fiscal_config SET proximo_numero_nfce = 101, proximo_numero_nfe = 501, proximo_numero_nfse = 2001 WHERE instituicao_id = ?")->execute([$lojaId]);

        // Seleciona até 45 vendas reais da unidade para gerar NFC-e e NFS-e autorizadas
        $stVendas = $pdo->prepare("
            SELECT id, cliente_id, data_venda
            FROM vendas
            WHERE instituicao_id = ?
            ORDER BY data_venda DESC, id DESC
            LIMIT 45
        ");
        $stVendas->execute([$lojaId]);
        $vendas = $stVendas->fetchAll(PDO::FETCH_ASSOC);

        $stCliOne = $pdo->prepare("SELECT id, cpf FROM clientes WHERE id = ? LIMIT 1");
        foreach ($vendas as $v) {
            if (!empty($v['cliente_id'])) {
                $stCliOne->execute([(int)$v['cliente_id']]);
                $cRow = $stCliOne->fetch(PDO::FETCH_ASSOC);
                if ($cRow && !empty($cRow['cpf']) && !fiscalValidarCpfCnpj($cRow['cpf'])['valido']) {
                    $stUpdCpf->execute([gerarCpfValidoMod11($cRow['cpf'] . '-' . $cRow['id']), (int)$cRow['id']]);
                }
            }
        }

        $geradas = 0;
        $ultimoDocNfceId = null;
        foreach (array_reverse($vendas) as $v) {
            $res = fiscalProcessarEmissaoVendaPdv($pdo, $lojaId, (int)$v['id'], [
                'silenciar_auditoria' => true,
                'data_emissao'        => $v['data_venda'],
            ]);
            if (!empty($res['documentos'])) {
                foreach ($res['documentos'] as $docCriado) {
                    $pdo->prepare("UPDATE fiscal_documentos SET data_emissao = ?, data_autorizacao = ? WHERE id = ?")
                        ->execute([$v['data_venda'], $v['data_venda'], $docCriado['id']]);
                    if ($docCriado['modelo'] === 'NFCE' && $docCriado['status'] === 'autorizada') {
                        $ultimoDocNfceId = (int)$docCriado['id'];
                    }
                    $geradas++;
                }
            }
        }

        // Cancela 1 NFC-e e inutiliza 1 numeração para que o Pacote do Contador tenha todas as pastas povoadas
        if ($ultimoDocNfceId) {
            fiscalCancelarDocumento($pdo, $lojaId, $ultimoDocNfceId, 'Cancelamento a pedido do cliente por troca de forma de pagamento no caixa', ['id' => 1, 'nome' => 'Dr. Roberto Albuquerque', 'cargo' => 'Gerente']);
        }
        fiscalInutilizarNumeracao($pdo, $lojaId, 'NFCE', (string)$cfg['serie_nfce'], 99, 'Quebra de sequência numérica por reinicialização de impressora térmica no PDV 02', ['id' => 1, 'nome' => 'Dr. Roberto Albuquerque', 'cargo' => 'Gerente']);

        echo "[OK] Loja #{$lojaId} ({$nomeLoja}): {$geradas} documentos fiscais (NFC-e / NFS-e) autorizados a partir das vendas do PDV.\n";
    }

    // Garante as 3 notas retidas na Fila de Pendências & Contingência para demonstração e 1-Click Fix
    $stPend = $pdo->prepare("SELECT COUNT(*) FROM fiscal_documentos WHERE instituicao_id = ? AND codigo_rejeicao = 'CONT-OFF'");
    $stPend->execute([$lojaId]);
    if ((int)$stPend->fetchColumn() === 0) {
        $cfg = fiscalObterConfigLoja($pdo, $lojaId);
        $stProd = $pdo->prepare("SELECT id, nome_produto AS nome, preco_venda FROM produtos WHERE instituicao_id = ? ORDER BY id ASC LIMIT 1");
        $stProd->execute([$lojaId]);
        $prod = $stProd->fetch(PDO::FETCH_ASSOC);

        $stCli = $pdo->prepare("SELECT id, nome_completo AS nome FROM clientes WHERE instituicao_id = ? ORDER BY id ASC LIMIT 1");
        $stCli->execute([$lojaId]);
        $cli = $stCli->fetch(PDO::FETCH_ASSOC);

        $prodId = $prod ? (int)$prod['id'] : 1;
        $prodNome = $prod ? $prod['nome'] : 'Ração Super Premium Adultos 15kg';
        $prodPreco = $prod ? max(89.90, (float)$prod['preco_venda']) : 249.90;
        $cliId = $cli ? (int)$cli['id'] : 1;
        $cliNome = $cli ? $cli['nome'] : 'Carlos Eduardo Mendes';

        // 1) Rejeição 778 — NCM desatualizado/ausente (00000000)
        $num1 = (int)$pdo->query("SELECT COALESCE(MAX(numero_nota), 100) + 1 FROM fiscal_documentos WHERE instituicao_id = {$lojaId} AND modelo = 'NFCE'")->fetchColumn();
        $chave1 = fiscalGerarChaveAcesso44('SP', date('ym'), $cfg['cnpj'], 'NFCE', (int)$cfg['serie_nfce'], $num1, 1);
        $pdo->prepare("
            INSERT INTO fiscal_documentos
            (instituicao_id, cliente_id, modelo, serie, numero_nota, chave_acesso, ambiente, tipo_emissao, status, codigo_rejeicao, motivo_rejeicao_tecnico, alerta_amigavel, campo_correcao, entidade_correcao_id, tomador_nome, tomador_documento, tomador_tipo, valor_produtos, valor_total, valor_ibs, valor_cbs, data_emissao)
            VALUES (?, ?, 'NFCE', ?, ?, ?, 'homologacao', 'normal', 'rejeitada', '778', 'Rejeição 778: Informado NCM inexistente [nItem:1]', ?, 'produto_ncm', ?, ?, '529.982.247-25', 'PF', ?, ?, ?, ?, NOW())
        ")->execute([
            $lojaId,
            $cliId,
            (string)$cfg['serie_nfce'],
            $num1,
            $chave1,
            "O produto \"{$prodNome}\" está com NCM ausente ou inválido (00000000). Informe um NCM de 8 dígitos (ex: 23091000 para rações) e clique em Corrigir & Retransmitir.",
            $prodId,
            $cliNome,
            $prodPreco,
            $prodPreco,
            round($prodPreco * 0.009, 2),
            round($prodPreco * 0.001, 2),
        ]);
        $docRej1 = (int)$pdo->lastInsertId();
        $pdo->prepare("
            INSERT INTO fiscal_documento_itens
            (documento_id, instituicao_id, tipo_item, produto_id, descricao, quantidade, unidade, valor_unitario, valor_total, ncm, cfop, csosn_cst, cst_pis_cofins, aliquota_ibs, valor_ibs, aliquota_cbs, valor_cbs)
            VALUES (?, ?, 'produto', ?, ?, 1, 'UN', ?, ?, '00000000', '5102', '102', '01', 0.90, ?, 0.10, ?)
        ")->execute([$docRej1, $lojaId, $prodId, $prodNome, $prodPreco, $prodPreco, round($prodPreco * 0.009, 2), round($prodPreco * 0.001, 2)]);

        // 2) Rejeição 208 — CPF do tutor inválido
        $num2 = $num1 + 1;
        $chave2 = fiscalGerarChaveAcesso44('SP', date('ym'), $cfg['cnpj'], 'NFCE', (int)$cfg['serie_nfce'], $num2, 1);
        $pdo->prepare("
            INSERT INTO fiscal_documentos
            (instituicao_id, cliente_id, modelo, serie, numero_nota, chave_acesso, ambiente, tipo_emissao, status, codigo_rejeicao, motivo_rejeicao_tecnico, alerta_amigavel, campo_correcao, entidade_correcao_id, tomador_nome, tomador_documento, tomador_tipo, valor_produtos, valor_total, valor_ibs, valor_cbs, data_emissao)
            VALUES (?, ?, 'NFCE', ?, ?, ?, 'homologacao', 'normal', 'rejeitada', '208', 'Rejeição 208: CPF do destinatário inválido', ?, 'cliente_cpf', ?, ?, '111.111.111-11', 'PF', 189.90, 189.90, 1.71, 0.19, NOW())
        ")->execute([
            $lojaId,
            $cliId,
            (string)$cfg['serie_nfce'],
            $num2,
            $chave2,
            "O documento (CPF/CNPJ) do cliente \"{$cliNome}\" é inválido (CPF com dígitos repetidos ou inválidos). Corrija o CPF abaixo ou deixe em branco para emitir como Consumidor Não Identificado.",
            $cliId,
            $cliNome,
        ]);
        $docRej2 = (int)$pdo->lastInsertId();
        $pdo->prepare("
            INSERT INTO fiscal_documento_itens
            (documento_id, instituicao_id, tipo_item, produto_id, descricao, quantidade, unidade, valor_unitario, valor_total, ncm, cfop, csosn_cst, cst_pis_cofins, aliquota_ibs, valor_ibs, aliquota_cbs, valor_cbs)
            VALUES (?, ?, 'produto', ?, 'Bravecto Antipulgas Cães 10 a 20kg', 1, 'UN', 189.90, 189.90, '30049099', '5405', '500', '04', 0.90, 1.71, 0.10, 0.19)
        ")->execute([$docRej2, $lojaId, $prodId]);

        // 3) Contingência Offline SEFAZ (tpEmis = 9)
        $num3 = $num2 + 1;
        $chave3 = fiscalGerarChaveAcesso44('SP', date('ym'), $cfg['cnpj'], 'NFCE', (int)$cfg['serie_nfce'], $num3, 9);
        $pdo->prepare("
            INSERT INTO fiscal_documentos
            (instituicao_id, cliente_id, modelo, serie, numero_nota, chave_acesso, ambiente, tipo_emissao, status, codigo_rejeicao, motivo_rejeicao_tecnico, alerta_amigavel, campo_correcao, tomador_nome, tomador_documento, tomador_tipo, valor_produtos, valor_total, valor_ibs, valor_cbs, data_emissao)
            VALUES (?, ?, 'NFCE', ?, ?, ?, 'homologacao', 'contingencia_offline', 'contingencia_offline', 'CONT-OFF', 'Emitida em Contingência Offline (tpEmis=9) por oscilação de internet no PDV', 'Nota emitida em Contingência Offline para não travar o caixa. Clique em Retransmitir para sincronizar com a SEFAZ.', 'retransmitir_contingencia', 'Consumidor Final Balcão', NULL, 'ANONIMO', 145.00, 145.00, 1.31, 0.15, NOW())
        ")->execute([
            $lojaId,
            $cliId,
            (string)$cfg['serie_nfce'],
            $num3,
            $chave3,
        ]);
        $docCont = (int)$pdo->lastInsertId();
        $pdo->prepare("
            INSERT INTO fiscal_documento_itens
            (documento_id, instituicao_id, tipo_item, produto_id, descricao, quantidade, unidade, valor_unitario, valor_total, ncm, cfop, csosn_cst, cst_pis_cofins, aliquota_ibs, valor_ibs, aliquota_cbs, valor_cbs)
            VALUES (?, ?, 'produto', ?, 'Kit Tapete Higiênico Super Absorvente 30un', 1, 'UN', 145.00, 145.00, '48189090', '5102', '102', '01', 0.90, 1.31, 0.10, 0.15)
        ")->execute([$docCont, $lojaId, $prodId]);

        $pdo->prepare("UPDATE fiscal_config SET proximo_numero_nfce = ? WHERE instituicao_id = ?")
            ->execute([$num3 + 1, $lojaId]);

        echo "[OK] Loja #{$lojaId}: 3 notas inseridas na Fila de Pendencias & Contingencia (Rej 778, Rej 208, Contingencia Offline).\n";
    }

    // Garante 4 NF-es de Entrada no Monitor DFe (Royal Canin, Zoetis, MSD Bravecto, PremierPet)
    $stDfeCount = $pdo->prepare("SELECT COUNT(*) FROM fiscal_dfe_entradas WHERE instituicao_id = ?");
    $stDfeCount->execute([$lojaId]);
    if ((int)$stDfeCount->fetchColumn() === 0) {
        $entradasSeed = [
            [
                'nsu'             => sprintf('%015d', 100401 + ($lojaId * 10)),
                'fornecedor_cnpj' => '01.511.789/0001-60',
                'fornecedor_nome' => 'ROYAL CANIN DO BRASIL INDUSTRIA E COMERCIO LTDA',
                'fornecedor_uf'   => 'SP',
                'numero_nfe'      => 88412 + ($lojaId * 10),
                'serie'           => '1',
                'valor_total'     => 6480.00,
                'credito_icms'    => 777.60,
                'credito_pis'     => 599.40,
                'credito_ibs'     => 64.80,
                'status_manif'    => 'confirmada',
                'conciliar'       => true,
                'itens'           => [
                    [
                        'nome'                  => 'FD RACAO ROYAL CANIN GOLDEN RETRIEVER ADULT 12KG (C/ 12 UN)',
                        'ncm'                   => '23091000',
                        'cfop'                  => '1102',
                        'unidade_xml'           => 'FD',
                        'qtd_xml'               => 3,
                        'fator_conversao'       => 12,
                        'qtd_estoque_convertida'=> 36,
                        'valor_unitario'        => 2160.00,
                        'valor_total'           => 6480.00,
                    ],
                ],
            ],
            [
                'nsu'             => sprintf('%015d', 100402 + ($lojaId * 10)),
                'fornecedor_cnpj' => '43.588.045/0001-31',
                'fornecedor_nome' => 'ZOETIS INDUSTRIA DE PRODUTOS VETERINARIOS LTDA',
                'fornecedor_uf'   => 'SP',
                'numero_nfe'      => 54190 + ($lojaId * 10),
                'serie'           => '2',
                'valor_total'     => 3840.00,
                'credito_icms'    => 0.00,
                'credito_pis'     => 0.00,
                'credito_ibs'     => 38.40,
                'status_manif'    => 'confirmada',
                'conciliar'       => true,
                'itens'           => [
                    [
                        'nome'                  => 'CX DISPLAY SIMPARIC 20 A 40KG ANTIPULGAS (C/ 12 UN)',
                        'ncm'                   => '30049099',
                        'cfop'                  => '1403',
                        'unidade_xml'           => 'CX',
                        'qtd_xml'               => 2,
                        'fator_conversao'       => 12,
                        'qtd_estoque_convertida'=> 24,
                        'valor_unitario'        => 1920.00,
                        'valor_total'           => 3840.00,
                    ],
                ],
            ],
            [
                'nsu'             => sprintf('%015d', 100403 + ($lojaId * 10)),
                'fornecedor_cnpj' => '03.560.974/0001-18',
                'fornecedor_nome' => 'MSD SAUDE ANIMAL LTDA (LINHA BRAVECTO)',
                'fornecedor_uf'   => 'SP',
                'numero_nfe'      => 91034 + ($lojaId * 10),
                'serie'           => '1',
                'valor_total'     => 7200.00,
                'credito_icms'    => 0.00,
                'credito_pis'     => 0.00,
                'credito_ibs'     => 72.00,
                'status_manif'    => 'ciencia_operacao',
                'conciliar'       => false,
                'itens'           => [
                    [
                        'nome'                  => 'CX BRAVECTO CAES 10 A 20KG COMPRIMIDO MASTIGAVEL (C/ 12 UN)',
                        'ncm'                   => '30049099',
                        'cfop'                  => '1403',
                        'unidade_xml'           => 'CX',
                        'qtd_xml'               => 4,
                        'fator_conversao'       => 12,
                        'qtd_estoque_convertida'=> 48,
                        'valor_unitario'        => 1800.00,
                        'valor_total'           => 7200.00,
                    ],
                ],
            ],
            [
                'nsu'             => sprintf('%015d', 100404 + ($lojaId * 10)),
                'fornecedor_cnpj' => '00.914.125/0001-55',
                'fornecedor_nome' => 'GRANDFOOD INDUSTRIA E COMERCIO LTDA (PREMIERPET)',
                'fornecedor_uf'   => 'SP',
                'numero_nfe'      => 112405 + ($lojaId * 10),
                'serie'           => '1',
                'valor_total'     => 5750.00,
                'credito_icms'    => 690.00,
                'credito_pis'     => 531.88,
                'credito_ibs'     => 57.50,
                'status_manif'    => 'sem_manifestacao',
                'conciliar'       => false,
                'itens'           => [
                    [
                        'nome'                  => 'FD RACAO PREMIER FORMULA CAES ADULTOS RACAS GRANDES 15KG (C/ 10 UN)',
                        'ncm'                   => '23091000',
                        'cfop'                  => '1102',
                        'unidade_xml'           => 'FD',
                        'qtd_xml'               => 5,
                        'fator_conversao'       => 10,
                        'qtd_estoque_convertida'=> 50,
                        'valor_unitario'        => 1150.00,
                        'valor_total'           => 5750.00,
                    ],
                ],
            ],
        ];

        $stInsDfe = $pdo->prepare("
            INSERT INTO fiscal_dfe_entradas
            (instituicao_id, nsu, chave_acesso, numero_nfe, serie, fornecedor_cnpj, fornecedor_nome, fornecedor_uf, data_emissao, valor_total, credito_icms, credito_pis_cofins, credito_ibs_cbs, status_manifestacao, data_manifestacao, estoque_conciliado, contas_pagar_gerado, itens_json, xml_conteudo)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?, ?, ?, ?, ?, NOW(), 0, 0, ?, ?)
        ");

        foreach ($entradasSeed as $e) {
            $chaveDfe = fiscalGerarChaveAcesso44('SP', date('ym'), $e['fornecedor_cnpj'], 'NFE', (int)$e['serie'], $e['numero_nfe'], 1);
            $xmlSimulado = '<?xml version="1.0" encoding="UTF-8"?><nfeProc versao="4.00" xmlns="http://www.portalfiscal.inf.br/nfe"><NFe><infNFe Id="NFe' . $chaveDfe . '"><ide><nNF>' . $e['numero_nfe'] . '</nNF><serie>' . $e['serie'] . '</serie></ide><emit><CNPJ>' . preg_replace('/\D/', '', $e['fornecedor_cnpj']) . '</CNPJ><xNome>' . htmlspecialchars($e['fornecedor_nome']) . '</xNome></emit><total><ICMSTot><vNF>' . number_format($e['valor_total'], 2, '.', '') . '</vNF></ICMSTot></total></infNFe></NFe></nfeProc>';

            $stInsDfe->execute([
                $lojaId,
                $e['nsu'],
                $chaveDfe,
                $e['numero_nfe'],
                $e['serie'],
                $e['fornecedor_cnpj'],
                $e['fornecedor_nome'],
                $e['fornecedor_uf'],
                $e['valor_total'],
                $e['credito_icms'],
                $e['credito_pis'],
                $e['credito_ibs'],
                $e['status_manif'],
                json_encode($e['itens'], JSON_UNESCAPED_UNICODE),
                $xmlSimulado,
            ]);
            $dfeId = (int)$pdo->lastInsertId();

            if ($e['conciliar']) {
                fiscalConciliarEntradaDfe($pdo, $lojaId, $dfeId, [], ['id' => 1, 'nome' => 'Dr. Roberto Albuquerque', 'cargo' => 'Gerente']);
            }
        }
        echo "[OK] Loja #{$lojaId}: 4 NF-es de Distribuidores inseridas no Monitor DFe.\n";
    }

    // Registra evento inicial na Trilha de Auditoria Imutável se estiver vazia
    $stAuditCount = $pdo->prepare("SELECT COUNT(*) FROM fiscal_auditoria WHERE instituicao_id = ?");
    $stAuditCount->execute([$lojaId]);
    if ((int)$stAuditCount->fetchColumn() === 0) {
        fiscalRegistrarAuditoria($pdo, $lojaId, 'ATIVACAO_MODULO_FISCAL', 'fiscal_config', $lojaId, [
            'regime_tributario' => $cfg['regime_tributario'],
            'cnpj'              => $cfg['cnpj'],
            'certificado_a1'    => $cfg['certificado_a1_titular'],
        ], ['id' => 1, 'nome' => 'Dr. Roberto Albuquerque', 'cargo' => 'Gerente']);
    }

    // Resumo da loja
    $stRes = $pdo->prepare("SELECT status, modelo, COUNT(*) AS qtd FROM fiscal_documentos WHERE instituicao_id = ? GROUP BY status, modelo");
    $stRes->execute([$lojaId]);
    $resumoRows = $stRes->fetchAll(PDO::FETCH_ASSOC);
    $resumoTxt = [];
    foreach ($resumoRows as $rr) {
        $resumoTxt[] = "{$rr['modelo']}/{$rr['status']}: {$rr['qtd']}";
    }
    echo "     -> Resumo Loja #{$lojaId}: " . implode(' | ', $resumoTxt) . "\n";
}

echo "\nSeed Fiscal VittaPet concluido com sucesso!\n";
