<?php
/**
 * ============================================================================
 * EXPANSÃO VOLUMÉTRICA ENTERPRISE — REDE VITTAPET (+12.500 CLIENTES)
 * + CASOS DE APRESENTAÇÃO EM OPERAÇÃO REAL ("Apresentação 1" & "Apresentação 2")
 * ============================================================================
 * - Expande a Rede Hospitalar & Pet Center VittaPet (Matriz Jardins #255 e
 *   Filial Moema #256) com +12.500 novos clientes e volumetria proporcional em
 *   todos os módulos: Pets (~17.500), Vendas (+7.200), Itens (+12.600),
 *   Carteiras Fidelidade (+7.800), Progresso de Regras (+11.200), Transações
 *   Fidelidade (+14.000), Usos de Promoções (+650), Esteira Preditiva de Ração
 *   (+320), Agendamentos (+850) e Documentos Fiscais reais (+220 NFC-e / NFS-e).
 * - Atualiza vigência das promoções da VittaPet para Dezembro/2026 e garante a
 *   tabela de pontuação por atividades definida pelo Gestor da Unidade.
 * - Cria os dois clientes de demonstração "Apresentação 1" e "Apresentação 2"
 *   executando 100% das compras pelos motores reais de produção:
 *   motor_fidelidade.php, motor_nutricional.php e motor_fiscal.php.
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');
ini_set('memory_limit', '1024M');
set_time_limit(600);

require_once __DIR__ . '/conexao.php';
require_once __DIR__ . '/includes/unidades.php';
require_once __DIR__ . '/includes/motor_fidelidade.php';
require_once __DIR__ . '/includes/motor_nutricional.php';
require_once __DIR__ . '/includes/motor_fiscal.php';

$tInicio = microtime(true);

const VP_MATRIZ_ID = 255; // VittaPet Hospital & Mega Store - Jardins
const VP_FILIAL_ID = 256; // VittaPet Clínica & Boutique - Moema
const VP_LOJAS = [VP_MATRIZ_ID, VP_FILIAL_ID];

echo "==========================================================================\n";
echo " EXPANSAO VOLUMETRICA VITTAPET (+12.500 CLIENTES) + APRESENTACAO 1 & 2\n";
echo "==========================================================================\n";

fiscalGarantirSchemaInicializado($pdo);

// ============================================================================
// HELPERS DETERMINÍSTICOS (CPF Módulo-11, Lotes SQL, Execução Real de PDV)
// ============================================================================
function vpGerarCpfValido(int $seed): string {
    $n = sprintf('%09d', (($seed * 2654435761) & 0x7FFFFFFF) % 899999999 + 100000000);
    if (preg_match('/^(\d)\1{8}$/', $n)) {
        $n = '529982247';
    }
    $d1 = 0;
    for ($i = 0, $p = 10; $i < 9; $i++, $p--) {
        $d1 += ((int)$n[$i]) * $p;
    }
    $r1 = $d1 % 11;
    $dv1 = ($r1 < 2) ? 0 : (11 - $r1);

    $n10 = $n . $dv1;
    $d2 = 0;
    for ($i = 0, $p = 11; $i < 10; $i++, $p--) {
        $d2 += ((int)$n10[$i]) * $p;
    }
    $r2 = $d2 % 11;
    $dv2 = ($r2 < 2) ? 0 : (11 - $r2);

    return substr($n, 0, 3) . '.' . substr($n, 3, 3) . '.' . substr($n, 6, 3) . '-' . $dv1 . $dv2;
}

function vpExecutarBatchInsert(PDO $pdo, string $tabela, array $colunas, array $linhas, int $chunkSize = 500): void {
    if (empty($linhas)) {
        return;
    }
    $colsSql = implode(', ', array_map(fn($c) => "`{$c}`", $colunas));
    $numCols = count($colunas);
    $rowPlaceholder = '(' . implode(',', array_fill(0, $numCols, '?')) . ')';

    foreach (array_chunk($linhas, $chunkSize) as $chunk) {
        $placeholders = implode(', ', array_fill(0, count($chunk), $rowPlaceholder));
        $sql = "INSERT INTO `{$tabela}` ({$colsSql}) VALUES {$placeholders}";
        $params = [];
        foreach ($chunk as $row) {
            foreach ($row as $v) {
                $params[] = $v;
            }
        }
        $pdo->prepare($sql)->execute($params);
    }
}

/**
 * Executa uma venda 100% fiel ao fluxo real de produção (salvar_venda.php):
 * Motor de Fidelidade & Promoções -> Gravação Venda + Itens -> Esteira Nutricional
 * -> Execução de Benefícios & Pontos -> Emissão Fiscal NFC-e / NFS-e.
 */
function vpExecutarVendaRealOperacao(PDO $pdo, array $spec): array {
    $idLoja        = (int)$spec['instituicao_id'];
    $idLojaFid     = VP_MATRIZ_ID; // Rede 6 compartilha fidelidade na Matriz #255
    $clienteId     = (int)$spec['cliente_id'];
    $vendedorId    = (int)$spec['vendedor_id'];
    $operadorNome  = (string)$spec['operador_nome'];
    $dataVenda     = (string)$spec['data_venda'];
    $formaPag      = (string)$spec['forma_pagamento'];
    $descontoMan   = (float)($spec['desconto_manual'] ?? 0.0);
    $usarCashback  = (float)($spec['usar_cashback'] ?? 0.0);
    $atividades    = $spec['atividades_resposta'] ?? [];
    $petExplicito  = !empty($spec['pet_id']) ? (int)$spec['pet_id'] : null;
    $itensBrutos   = $spec['itens'];
    $tsVenda       = strtotime($dataVenda);

    // 1. Avalia carrinho completo pelo motor real com o timestamp histórico da venda
    $opcoesCrm = [
        'agora_ts'              => $tsVenda,
        'atividades_resposta'   => $atividades,
        'usar_cashback'         => $usarCashback,
        'participar_fidelidade' => 1,
    ];
    $eval = crmAvaliarCarrinhoCompleto(
        $pdo,
        $idLoja,
        $idLojaFid,
        VP_LOJAS,
        $itensBrutos,
        $clienteId,
        $descontoMan,
        $opcoesCrm
    );

    $itensNorm = crmNormalizarCarrinho($itensBrutos);

    // 2. Grava cabeçalho da venda com os valores exatos calculados pelo motor
    $pdo->prepare("
        INSERT INTO vendas (
            instituicao_id, cliente_id, vendedor_id, data_venda,
            valor_total, desconto, desconto_fidelidade, desconto_promocao,
            cashback_gerado, cashback_utilizado, pontos_gerados, forma_pagamento
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ")->execute([
        $idLoja,
        $clienteId,
        $vendedorId,
        $dataVenda,
        $eval['total_liquido'],
        $eval['desconto_total'],
        $eval['desconto_fidelidade'],
        $eval['desconto_promocao'],
        $eval['cashback_gerado'],
        $eval['cashback_utilizado'],
        $eval['pontos_gerados'],
        $formaPag
    ]);
    $vendaId = (int)$pdo->lastInsertId();

    // 3. Grava itens da venda e renova esteira preditiva nutricional de ração
    $stItem = $pdo->prepare("
        INSERT INTO venda_itens (venda_id, produto_id, servico_id, nome_produto, quantidade, preco_unitario, subtotal)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ");
    $stProdRacao = $pdo->prepare("SELECT tamanho_embalagem_kg FROM produtos WHERE id = ? LIMIT 1");

    foreach ($itensNorm as $it) {
        $prodId = ($it['tipo'] === 'produto' && $it['catalogo_id']) ? (int)$it['catalogo_id'] : null;
        $servId = ($it['tipo'] === 'servico' && $it['catalogo_id']) ? (int)$it['catalogo_id'] : null;

        $stItem->execute([
            $vendaId,
            $prodId,
            $servId,
            $it['nome'],
            $it['qtd'],
            $it['preco'],
            $it['subtotal']
        ]);

        if ($prodId) {
            $stProdRacao->execute([$prodId]);
            $embKg = $stProdRacao->fetchColumn();
            if ($embKg && (float)$embKg > 0) {
                $petAlvo = $petExplicito;
                if (!$petAlvo) {
                    $stPet = $pdo->prepare("SELECT id FROM pets WHERE cliente_id = ? ORDER BY id ASC LIMIT 1");
                    $stPet->execute([$clienteId]);
                    $petAlvo = (int)$stPet->fetchColumn();
                }
                if ($petAlvo > 0) {
                    $pdo->prepare("UPDATE oportunidades_venda SET status = 'Venda Fechada' WHERE pet_id = ? AND status = 'Pendente'")
                        ->execute([$petAlvo]);
                    $pdo->prepare("
                        INSERT INTO oportunidades_venda (instituicao_id, cliente_id, pet_id, produto_id, produto_nome, data_compra, status)
                        VALUES (?, ?, ?, ?, ?, ?, 'Pendente')
                    ")->execute([$idLoja, $clienteId, $petAlvo, $prodId, $it['nome'], $dataVenda]);
                }
            }
        }
    }

    // 4. Persiste execução real de benefícios no CRM (selos, regras, pontos, cashback, tier, promo_usos, transações)
    $execRes = crmExecutarBeneficiosVenda($pdo, $idLoja, $idLojaFid, $vendaId, $clienteId, $eval, $operadorNome, $opcoesCrm);

    // 5. Emite documentos fiscais reais (NFC-e para produtos / NFS-e para serviços) com data da venda
    $fiscalRes = fiscalProcessarEmissaoVendaPdv($pdo, $idLoja, $vendaId, $clienteId, $itensNorm, $eval, [
        'data_emissao'   => $dataVenda,
        'forcar_emissao' => true,
    ]);

    return [
        'venda_id' => $vendaId,
        'eval'     => $eval,
        'crm'      => $execRes,
        'fiscal'   => $fiscalRes,
    ];
}

// ============================================================================
// PASSO 1: GARANTIR PROMOÇÕES ATIVAS EM DEZEMBRO/2026, CONFIG DO GESTOR E ESTOQUE
// ============================================================================
echo "\n[1/5] Atualizando vigencia das promocoes, configuracao de pontos do Gestor e estoques VittaPet...\n";

// 1A. Estende todas as 6 promoções da VittaPet até 31/12/2026 e amplia teto global para suportar nova volumetria
$pdo->exec("
    UPDATE promocoes
    SET data_fim = '2026-12-31 23:59:59',
        ativo = 1,
        limite_usos_global = CASE WHEN limite_usos_global IS NOT NULL AND limite_usos_global < 2000 THEN 5000 ELSE limite_usos_global END
    WHERE instituicao_id IN (255, 256)
");

// 1B. Persiste explicitamente a tabela oficial de Pontuação por Atividades do Gestor da VittaPet (reais_por_ponto = 1.00)
$cfgGestorAtual = crmObterConfigPontuacaoAtividades($pdo, VP_MATRIZ_ID);
crmSalvarConfigPontuacaoAtividades($pdo, VP_MATRIZ_ID, [
    'ativo'                     => true,
    'reais_por_ponto'           => 1.00,
    'pts_compra_concluida'      => 15,
    'pts_primeira_compra'       => 50,
    'pts_agendamento_concluido' => 30,
    'pts_reposicao_racao'       => 40,
    'atividades_operador'       => [
        'respondeu_whatsapp'  => ['rotulo' => 'Respondeu WhatsApp / Contato CRM',         'pontos' => 25, 'ativo' => true],
        'retorno_campanha'    => ['rotulo' => 'Veio por Lembrete / Reposição CRM',        'pontos' => 35, 'ativo' => true],
        'avaliou_atendimento' => ['rotulo' => 'Respondeu Pesquisa / Avaliou Atendimento', 'pontos' => 30, 'ativo' => true],
        'atualizou_dados_pet' => ['rotulo' => 'Atualizou Peso / Ficha do Pet',            'pontos' => 20, 'ativo' => true],
        'indicou_tutor'       => ['rotulo' => 'Indicou Novo Cliente / Tutor',             'pontos' => 60, 'ativo' => true],
    ],
]);

// 1C. Reabastece estoques mínimos das duas unidades da VittaPet para níveis operacionais realistas
$pdo->exec("UPDATE produtos SET quantidade_estoque = GREATEST(quantidade_estoque, 45) WHERE instituicao_id = 255");
$pdo->exec("UPDATE produtos SET quantidade_estoque = GREATEST(quantidade_estoque, 30) WHERE instituicao_id = 256");

// Carrega catálogos, equipe e promoções da VittaPet
$produtosPorLoja = [255 => [], 256 => []];
$racoesPorLoja   = [255 => [], 256 => []];
$prodPorId       = [];
foreach ($pdo->query("SELECT * FROM produtos WHERE instituicao_id IN (255, 256) ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $pr) {
    $lid = (int)$pr['instituicao_id'];
    $produtosPorLoja[$lid][] = $pr;
    $prodPorId[(int)$pr['id']] = $pr;
    if (!empty($pr['tamanho_embalagem_kg']) && (float)$pr['tamanho_embalagem_kg'] > 0 && stripos($pr['nome_produto'], 'teste') === false) {
        $racoesPorLoja[$lid][] = $pr;
    }
}

$servicosPorLoja = [255 => [], 256 => []];
$servPorId       = [];
foreach ($pdo->query("SELECT * FROM servicos WHERE instituicao_id IN (255, 256) ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $sv) {
    $lid = (int)$sv['instituicao_id'];
    $servicosPorLoja[$lid][] = $sv;
    $servPorId[(int)$sv['id']] = $sv;
}

$promosPorLoja = [255 => [], 256 => []];
foreach ($pdo->query("SELECT * FROM promocoes WHERE instituicao_id IN (255, 256) AND ativo = 1")->fetchAll(PDO::FETCH_ASSOC) as $pm) {
    $promosPorLoja[(int)$pm['instituicao_id']][] = $pm;
}

$regrasAtivas = $pdo->query("SELECT * FROM fidelidade_regras WHERE instituicao_id = 255 AND ativo = 1 ORDER BY prioridade ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);

$vendedoresLoja = [
    255 => [
        ['id' => 880, 'nome' => 'Juliana Vasconcelos'],
        ['id' => 876, 'nome' => 'Dr. Roberto Albuquerque'],
        ['id' => 878, 'nome' => 'Dra. Camila Toledo (CRMV-SP 48.912)'],
        ['id' => 879, 'nome' => 'Lucas Faria (Master Groomer)'],
    ],
    256 => [
        ['id' => 877, 'nome' => 'Fernanda Medeiros'],
        ['id' => 878, 'nome' => 'Dra. Camila Toledo (CRMV-SP 48.912)'],
        ['id' => 876, 'nome' => 'Dr. Roberto Albuquerque'],
    ],
];

// ============================================================================
// PASSO 2: EXPANSÃO VOLUMÉTRICA EM LOTE (+12.500 CLIENTES E TODOS OS MÓDULOS)
// ============================================================================
$qtdClientesAtual = (int)$pdo->query("SELECT COUNT(*) FROM clientes WHERE instituicao_id IN (255, 256)")->fetchColumn();
$forceBulk = in_array('--force-bulk', $argv ?? [], true);

if ($qtdClientesAtual >= 22000 && !$forceBulk) {
    echo "\n[2/5] Expansao em lote ja aplicada anteriormente (VittaPet possui {$qtdClientesAtual} clientes). Pulando bulk (use --force-bulk para repetir).\n";
} else {
    $qtdNovosClientes = 12500;
    echo "\n[2/5] Inserindo +{$qtdNovosClientes} novos clientes na VittaPet (65% Jardins / 35% Moema) e escalando todos os modulos...\n";

    mt_srand(20261202);

    $primeirosNomes = [
        'Lucas','Mateus','Gabriel','Pedro','Rafael','Bruno','Felipe','Gustavo','Thiago','Rodrigo',
        'Marcelo','André','Eduardo','Leonardo','Vinícius','Henrique','Daniel','Caio','Diego','Fernando',
        'Ricardo','Alexandre','Renato','Fábio','Maurício','Sérgio','Paulo','Carlos','João','Matheus',
        'Mariana','Camila','Beatriz','Fernanda','Juliana','Amanda','Larissa','Gabriela','Patrícia','Aline',
        'Letícia','Carolina','Isabela','Natália','Vanessa','Renata','Priscila','Tatiana','Daniela','Bruna',
        'Ana Clara','Sofia','Helena','Laura','Valentina','Alice','Manuela','Júlia','Giovanna','Bianca',
        'Rafaela','Bárbara','Débora','Cristiane','Luciana','Adriana','Simone','Mônica','Cláudia','Elaine'
    ];
    $sobrenomes = [
        'Silva','Santos','Oliveira','Souza','Rodrigues','Ferreira','Alves','Pereira','Lima','Gomes',
        'Costa','Ribeiro','Martins','Carvalho','Almeida','Lopes','Soares','Fernandes','Vieira','Barbosa',
        'Rocha','Dias','Nascimento','Andrade','Moreira','Nunes','Marques','Machado','Mendes','Freitas',
        'Cardoso','Ramos','Gonçalves','Santana','Teixeira','Moura','Monteiro','Azevedo','Cavalcanti','Castro',
        'Pinto','Correia','Campos','Duarte','Nogueira','Tavares','Borges','Araújo','Melo','Cunha'
    ];
    $bairrosPorLoja = [
        255 => [
            ['Jardim Paulista', '01424-001', 'Alameda Lorena'],
            ['Jardim América',  '01426-002', 'Rua Oscar Freire'],
            ['Cerqueira César', '01414-000', 'Rua Haddock Lobo'],
            ['Higienópolis',    '01241-001', 'Avenida Angélica'],
            ['Pinheiros',       '05419-001', 'Rua dos Pinheiros'],
            ['Itaim Bibi',      '04531-001', 'Rua Joaquim Floriano'],
            ['Perdizes',        '05014-000', 'Rua Cardoso de Almeida'],
        ],
        256 => [
            ['Moema',                '04077-001', 'Avenida Ibirapuera'],
            ['Vila Nova Conceição',  '04510-001', 'Rua Afonso Braz'],
            ['Brooklin',             '04561-002', 'Rua Joaquim Nabuco'],
            ['Campo Belo',           '04615-001', 'Rua Vieira de Morais'],
            ['Vila Olímpia',         '04551-000', 'Rua Funchal'],
            ['Vila Mariana',         '04119-001', 'Rua Domingos de Morais'],
            ['Planalto Paulista',    '04065-001', 'Avenida Indianópolis'],
        ],
    ];
    $nomesCaes = [
        'Thor','Luke','Max','Bob','Zeus','Apollo','Theo','Billy','Fred','Toby','Bento','Bruce','Simba','Chico','Bolt',
        'Luna','Mel','Amora','Nina','Bella','Lola','Maya','Frida','Cacau','Pipoca','Pandora','Kiara','Malu','Belinha','Sofia'
    ];
    $nomesGatos = [
        'Milo','Oliver','Simba','Leo','Loki','Gato','Tom','Chico','Frajola','Bolinha','Mingau','Romeu',
        'Mia','Nina','Luna','Chloe','Lili','Amora','Nala','Frida','Jade','Pérola','Bela','Safira'
    ];
    $racasCaes = [
        ['Golden Retriever', 'Grande', 31.5, 1.6],
        ['Labrador Retriever', 'Grande', 30.0, 1.6],
        ['Bulldog Francês', 'Pequeno', 12.0, 1.6],
        ['Shih Tzu', 'Pequeno', 6.5, 1.5],
        ['Spitz Alemão', 'Pequeno', 4.2, 1.6],
        ['Yorkshire Terrier', 'Pequeno', 3.8, 1.6],
        ['Poodle Toy', 'Pequeno', 5.4, 1.6],
        ['Border Collie', 'Médio', 19.5, 1.8],
        ['Beagle', 'Médio', 13.5, 1.7],
        ['SRD (Vira-Lata)', 'Médio', 15.0, 1.6],
        ['Dachshund (Salsicha)', 'Pequeno', 8.5, 1.5],
        ['Pastor Alemão', 'Grande', 35.0, 1.8],
        ['Pug', 'Pequeno', 8.0, 1.4],
        ['Maltês', 'Pequeno', 4.5, 1.5],
        ['Cocker Spaniel', 'Médio', 13.0, 1.6],
        ['Lhasa Apso', 'Pequeno', 6.8, 1.5],
    ];
    $racasGatos = [
        ['SRD (Pelo Curto Brasileiro)', 'Pequeno', 4.4, 1.2],
        ['Siamês', 'Pequeno', 4.0, 1.3],
        ['Persa', 'Pequeno', 4.8, 1.2],
        ['Maine Coon', 'Médio', 7.2, 1.4],
        ['Ragdoll', 'Médio', 6.0, 1.2],
        ['British Shorthair', 'Pequeno', 5.2, 1.2],
        ['Angorá', 'Pequeno', 4.2, 1.3],
    ];

    $pdo->beginTransaction();
    try {
        // 2A. Inserção dos 12.500 Clientes em lotes de 500
        $clientesRows = [];
        $metaClientes = []; // [idx => [loja, data_cad]]
        $tsBaseAntigo = strtotime('2024-05-01 09:00:00');
        $tsMeio       = strtotime('2026-10-31 19:00:00');
        $tsNovIni     = strtotime('2026-11-03 09:00:00');
        $tsAgora      = strtotime('2026-12-02 18:30:00');

        for ($i = 0; $i < $qtdNovosClientes; $i++) {
            $lojaId = ($i < 8125) ? VP_MATRIZ_ID : VP_FILIAL_ID;
            $fn = $primeirosNomes[mt_rand(0, count($primeirosNomes) - 1)];
            $sn1 = $sobrenomes[mt_rand(0, count($sobrenomes) - 1)];
            $sn2 = $sobrenomes[mt_rand(0, count($sobrenomes) - 1)];
            if ($sn2 === $sn1) {
                $sn2 = $sobrenomes[($i + 7) % count($sobrenomes)];
            }
            $nomeCompleto = "{$fn} {$sn1} {$sn2}";
            $cpf = vpGerarCpfValido(700000 + $i);
            $tel = sprintf('(11) 9%04d-%04d', 4000 + (($i * 37) % 5999), 1000 + (($i * 97) % 8999));
            $slug = strtolower(preg_replace('/[^a-z]/i', '', iconv('UTF-8', 'ASCII//TRANSLIT', $fn . '.' . $sn1)));
            $email = ($slug ?: 'tutor') . '.' . (20000 + $i) . '@cliente-vittapet.com.br';

            $anoNasc = mt_rand(1965, 2003);
            $mesNasc = mt_rand(1, 12);
            $diaNasc = mt_rand(1, 28);
            $dataNasc = sprintf('%04d-%02d-%02d', $anoNasc, $mesNasc, $diaNasc);

            $endList = $bairrosPorLoja[$lojaId];
            $end = $endList[$i % count($endList)];
            $numero = (string)mt_rand(45, 2890);

            // ~10% (~1.250 clientes) cadastrados nos últimos 30 dias (03/11 a 02/12/2026) para enriquecer a Coorte de Aquisição
            if ($i % 10 === 0) {
                $tsCad = mt_rand($tsNovIni, $tsAgora);
            } else {
                $tsCad = mt_rand($tsBaseAntigo, $tsMeio);
            }
            $dataCad = date('Y-m-d H:i:s', $tsCad);

            $clientesRows[] = [
                $lojaId, $nomeCompleto, $cpf, 'PF', 9, $tel, $dataNasc, $email,
                $end[1], $end[2], $numero, $end[0], 'São Paulo', 'SP', '3550308', $dataCad
            ];
            $metaClientes[$i] = ['loja' => $lojaId, 'ts_cad' => $tsCad, 'data_cad' => $dataCad];
        }

        $maxCliAntes = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM clientes")->fetchColumn();
        vpExecutarBatchInsert($pdo, 'clientes', [
            'instituicao_id', 'nome_completo', 'cpf', 'tipo_pessoa', 'indicador_ie',
            'telefone', 'data_nascimento', 'email', 'cep', 'logradouro', 'numero',
            'bairro', 'cidade', 'estado', 'codigo_municipio_ibge', 'data_cadastro'
        ], $clientesRows, 500);

        $novosCliIds = $pdo->query("SELECT id, instituicao_id, data_cadastro FROM clientes WHERE id > {$maxCliAntes} AND instituicao_id IN (255, 256) ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $qtdCliInseridos = count($novosCliIds);
        echo "  -> [OK] {$qtdCliInseridos} clientes inseridos.\n";

        // 2B. Inserção de ~17.500 Pets (1 a 2 pets por cliente)
        $petsRows = [];
        $cliPrimeiroPetIdx = []; // mapeia cliente_id -> dados do 1º pet
        $petSeq = 0;

        foreach ($novosCliIds as $idxC => $cRow) {
            $cid = (int)$cRow['id'];
            $lid = (int)$cRow['instituicao_id'];
            $numPets = ($idxC % 10 < 4) ? 2 : 1; // média exata 1.40 pets/cliente => 17.500 pets

            for ($p = 0; $p < $numPets; $p++) {
                $isGato = (mt_rand(1, 100) <= 32);
                if ($isGato) {
                    $especie = 'Gato';
                    $nomePet = $nomesGatos[mt_rand(0, count($nomesGatos) - 1)];
                    $rInfo   = $racasGatos[mt_rand(0, count($racasGatos) - 1)];
                } else {
                    $especie = 'Cão';
                    $nomePet = $nomesCaes[mt_rand(0, count($nomesCaes) - 1)];
                    $rInfo   = $racasCaes[mt_rand(0, count($racasCaes) - 1)];
                }
                $pesoKg = round(max(2.0, $rInfo[2] + (mt_rand(-15, 15) / 10.0)), 2);
                $fator  = $rInfo[3];
                $nascPet = sprintf('%04d-%02d-%02d', mt_rand(2017, 2026), mt_rand(1, 12), mt_rand(1, 28));

                $petsRows[] = [
                    $lid, $cid, $nomePet, $especie, $rInfo[0], $nascPet, $pesoKg, $rInfo[1], $fator,
                    $isGato ? 'Gato indoor vacinado' : 'Check-up anual em dia'
                ];
                if ($p === 0) {
                    $cliPrimeiroPetIdx[$cid] = [
                        'seq'   => $petSeq,
                        'peso'  => $pesoKg,
                        'fator' => $fator,
                        'especie' => $especie,
                    ];
                }
                $petSeq++;
            }
        }

        $maxPetAntes = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM pets")->fetchColumn();
        vpExecutarBatchInsert($pdo, 'pets', [
            'instituicao_id', 'cliente_id', 'nome', 'especie', 'raca',
            'data_nascimento', 'peso_kg', 'porte', 'fator_manutencao', 'observacoes'
        ], $petsRows, 500);

        $novosPetsMap = []; // cliente_id => ['id' => pet_id, 'peso_kg' => ..., 'fator_manutencao' => ...]
        $stPetsNovos = $pdo->query("SELECT id, cliente_id, peso_kg, fator_manutencao FROM pets WHERE id > {$maxPetAntes} ORDER BY id ASC");
        while ($prw = $stPetsNovos->fetch(PDO::FETCH_ASSOC)) {
            $pcid = (int)$prw['cliente_id'];
            if (!isset($novosPetsMap[$pcid])) {
                $novosPetsMap[$pcid] = [
                    'id'    => (int)$prw['id'],
                    'peso'  => (float)$prw['peso_kg'],
                    'fator' => (float)$prw['fator_manutencao'],
                ];
            }
        }
        $qtdPetsInseridos = $petSeq;
        echo "  -> [OK] {$qtdPetsInseridos} pets inseridos.\n";

        // 2C. Inserção proporcional de +7.200 Vendas (Setembro a 02/Dez/2026) + ~12.600 Itens + Promoções + Transações
        $qtdNovasVendas = 7200;
        $vendasRows     = [];
        $vendasMeta     = []; // guarda detalhes para criar venda_itens, promocao_usos, oportunidades e fidelidade

        $formasPag = ['Pix', 'Cartão Crédito', 'Cartão Crédito', 'Cartão Débito', 'Dinheiro', 'Pix'];
        $ativLista = [
            ['cod' => 'respondeu_whatsapp',  'rot' => 'Respondeu WhatsApp / Contato CRM',         'pts' => 25],
            ['cod' => 'retorno_campanha',    'rot' => 'Veio por Lembrete / Reposição CRM',        'pts' => 35],
            ['cod' => 'avaliou_atendimento', 'rot' => 'Respondeu Pesquisa / Avaliou Atendimento', 'pts' => 30],
            ['cod' => 'atualizou_dados_pet', 'rot' => 'Atualizou Peso / Ficha do Pet',            'pts' => 20],
            ['cod' => 'indicou_tutor',       'rot' => 'Indicou Novo Cliente / Tutor',             'pts' => 60],
        ];

        // Separa índices de clientes recentes (nov/dez) vs antigos para gerar 1ª compra real na coorte de aquisição
        $cliRecentesIdx = [];
        $cliAntigosIdx  = [];
        foreach ($novosCliIds as $kIdx => $cRow) {
            if ($cRow['data_cadastro'] >= '2026-11-03 00:00:00') {
                $cliRecentesIdx[] = $kIdx;
            } else {
                $cliAntigosIdx[] = $kIdx;
            }
        }

        // Acumuladores por cliente para manter cliente_fidelidade 100% coerente com as vendas
        $cliStats = []; // [cid => ['gasto' => float, 'pts' => int, 'cb' => float, 'selos' => int, 'compras' => int, 'last_dt' => str]]
        $cliPromoCount = []; // ["promoId:cid" => int]
        $promoGlobalDelta = []; // [promoId => int]

        $tsSetIni = strtotime('2026-09-01 08:30:00');
        $tsNov14  = strtotime('2026-11-14 08:30:00');
        $tsDez01  = strtotime('2026-12-01 08:30:00');
        $tsDez02  = strtotime('2026-12-02 20:30:00');

        for ($v = 0; $v < $qtdNovasVendas; $v++) {
            // 65% Jardins, 35% Moema — e ~900 vendas para clientes recém-cadastrados em Nov/Dez (Coorte de 1ª compra)
            if ($v < 900 && !empty($cliRecentesIdx)) {
                $cRow = $novosCliIds[$cliRecentesIdx[$v % count($cliRecentesIdx)]];
                $cid  = (int)$cRow['id'];
                $lid  = (int)$cRow['instituicao_id'];
                $tsCadC = strtotime($cRow['data_cadastro']);
                $tsVenda = mt_rand($tsCadC + 120, min($tsDez02, $tsCadC + 86400 * 5));
            } else {
                $cRow = $novosCliIds[$cliAntigosIdx[mt_rand(0, count($cliAntigosIdx) - 1)]];
                $cid  = (int)$cRow['id'];
                $lid  = (int)$cRow['instituicao_id'];
                // Distribuição temporal realista: 20% Set-Out, 65% 14/Nov-30/Nov, 15% 01-02/Dez (hoje!)
                $rDt = mt_rand(1, 100);
                if ($rDt <= 15) {
                    $tsVenda = mt_rand($tsDez01, $tsDez02);
                } elseif ($rDt <= 80) {
                    $tsVenda = mt_rand($tsNov14, strtotime('2026-11-30 20:30:00'));
                } else {
                    $tsVenda = mt_rand($tsSetIni, strtotime('2026-11-13 20:30:00'));
                }
            }

            $dataVenda = date('Y-m-d H:i:s', $tsVenda);
            $vendList  = $vendedoresLoja[$lid];
            $vend      = $vendList[mt_rand(0, count($vendList) - 1)];
            $formaPag  = $formasPag[mt_rand(0, count($formasPag) - 1)];

            // Monta cesta de 1 a 3 itens (mix realista de produtos + serviços)
            $qtdItensCesta = (mt_rand(1, 100) <= 45) ? 1 : ((mt_rand(1, 100) <= 70) ? 2 : 3);
            $itensVenda = [];
            $subtotalBruto = 0.0;
            $subtotalProdutos = 0.0;
            $promoUsada = null;
            $descPromo = 0.0;
            $racaoComprada = null;

            // ~10% das vendas (~700 vendas) incluem item em promoção ativa
            $querPromo = (mt_rand(1, 100) <= 10) && !empty($promosPorLoja[$lid]) && $tsVenda >= strtotime('2026-11-06 14:00:00');
            if ($querPromo) {
                $pmCand = $promosPorLoja[$lid][mt_rand(0, count($promosPorLoja[$lid]) - 1)];
                $pKey = $pmCand['id'] . ':' . $cid;
                $limC = $pmCand['limite_usos_cliente'] ? (int)$pmCand['limite_usos_cliente'] : 99;
                if (($cliPromoCount[$pKey] ?? 0) < $limC && isset($prodPorId[(int)$pmCand['produto_id']])) {
                    $prObj = $prodPorId[(int)$pmCand['produto_id']];
                    $precoU = (float)$prObj['preco_venda'];
                    $sub = round($precoU, 2);
                    $itensVenda[] = [
                        'prod_id' => (int)$prObj['id'],
                        'serv_id' => null,
                        'nome'    => $prObj['nome_produto'],
                        'qtd'     => 1,
                        'preco'   => $precoU,
                        'sub'     => $sub,
                    ];
                    $subtotalBruto += $sub;
                    $subtotalProdutos += $sub;
                    $descPromo = round($sub * ((float)$pmCand['desconto_percentual'] / 100.0), 2);
                    $promoUsada = [
                        'promocao_id' => (int)$pmCand['id'],
                        'titulo'      => $pmCand['titulo'],
                        'qtd'         => 1,
                        'desconto'    => $descPromo,
                        'valor_final' => round($sub - $descPromo, 2),
                    ];
                    $cliPromoCount[$pKey] = ($cliPromoCount[$pKey] ?? 0) + 1;
                    $promoGlobalDelta[(int)$pmCand['id']] = ($promoGlobalDelta[(int)$pmCand['id']] ?? 0) + 1;
                    if (!empty($prObj['tamanho_embalagem_kg'])) {
                        $racaoComprada = $prObj;
                    }
                    $qtdItensCesta = max(1, $qtdItensCesta);
                }
            }

            while (count($itensVenda) < $qtdItensCesta) {
                $ehServico = (mt_rand(1, 100) <= 32) && !empty($servicosPorLoja[$lid]);
                if ($ehServico) {
                    $svObj = $servicosPorLoja[$lid][mt_rand(0, count($servicosPorLoja[$lid]) - 1)];
                    $precoU = (float)$svObj['preco_padrao'];
                    $itensVenda[] = [
                        'prod_id' => null,
                        'serv_id' => (int)$svObj['id'],
                        'nome'    => $svObj['nome_servico'],
                        'qtd'     => 1,
                        'preco'   => $precoU,
                        'sub'     => $precoU,
                    ];
                    $subtotalBruto += $precoU;
                } else {
                    $prObj = $produtosPorLoja[$lid][mt_rand(0, count($produtosPorLoja[$lid]) - 1)];
                    $qtdI = (mt_rand(1, 100) <= 15) ? 2 : 1;
                    $precoU = (float)$prObj['preco_venda'];
                    $sub = round($precoU * $qtdI, 2);
                    $itensVenda[] = [
                        'prod_id' => (int)$prObj['id'],
                        'serv_id' => null,
                        'nome'    => $prObj['nome_produto'],
                        'qtd'     => $qtdI,
                        'preco'   => $precoU,
                        'sub'     => $sub,
                    ];
                    $subtotalBruto += $sub;
                    $subtotalProdutos += $sub;
                    if (!$racaoComprada && !empty($prObj['tamanho_embalagem_kg']) && stripos($prObj['nome_produto'], 'teste') === false) {
                        $racaoComprada = $prObj;
                    }
                }
            }

            $subtotalBruto = round($subtotalBruto, 2);
            $descFid = (mt_rand(1, 100) <= 8) ? round(min(45.0, $subtotalBruto * 0.10), 2) : 0.0;
            $descTotal = round($descPromo + $descFid, 2);
            $valorLiquido = max(10.0, round($subtotalBruto - $descTotal, 2));

            // Cashback regra #31 (7% em produtos acima de R$ 180, teto R$ 40)
            $cbGerado = ($subtotalProdutos >= 180.0) ? round(min(40.0, $subtotalProdutos * 0.07), 2) : 0.0;
            $cbUsado = 0.0;

            // Pontuação coerente com a tabela do Gestor (reais_por_ponto = 1.00, compra = +15, atividade opcional)
            $ptsValor = (int)floor($valorLiquido / 1.0);
            $ptsBonus = 15;
            $ehPrimeira = !isset($cliStats[$cid]);
            $ptsPrimeira = $ehPrimeira ? 50 : 0;
            $ativEscolhida = (mt_rand(1, 100) <= 30) ? $ativLista[mt_rand(0, count($ativLista) - 1)] : null;
            $ptsAtiv = $ativEscolhida ? (int)$ativEscolhida['pts'] : 0;
            $pontosGerados = $ptsValor + $ptsBonus + $ptsPrimeira + $ptsAtiv;

            $vendasRows[] = [
                $lid, $cid, $vend['id'], $dataVenda, $valorLiquido, $descTotal,
                $descFid, $descPromo, $cbGerado, $cbUsado, $pontosGerados, $formaPag
            ];
            $vendasMeta[] = [
                'loja_id'       => $lid,
                'cliente_id'    => $cid,
                'operador'      => $vend['nome'],
                'data_venda'    => $dataVenda,
                'valor_liquido' => $valorLiquido,
                'pts_total'     => $pontosGerados,
                'pts_base'      => $ptsValor + $ptsBonus,
                'pts_primeira'  => $ptsPrimeira,
                'ativ'          => $ativEscolhida,
                'cb_gerado'     => $cbGerado,
                'promo'         => $promoUsada,
                'itens'         => $itensVenda,
                'racao'         => $racaoComprada,
            ];

            if (!isset($cliStats[$cid])) {
                $cliStats[$cid] = ['gasto' => 0.0, 'pts' => 0, 'cb' => 0.0, 'selos' => 0, 'compras' => 0, 'last_dt' => $dataVenda];
            }
            $cliStats[$cid]['gasto'] = round($cliStats[$cid]['gasto'] + $valorLiquido, 2);
            $cliStats[$cid]['pts'] += $pontosGerados;
            $cliStats[$cid]['cb'] = round($cliStats[$cid]['cb'] + $cbGerado, 2);
            $cliStats[$cid]['selos'] = min(10, $cliStats[$cid]['selos'] + 1);
            $cliStats[$cid]['compras']++;
            if ($dataVenda > $cliStats[$cid]['last_dt']) {
                $cliStats[$cid]['last_dt'] = $dataVenda;
            }
        }

        $maxVendaAntes = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM vendas")->fetchColumn();
        vpExecutarBatchInsert($pdo, 'vendas', [
            'instituicao_id', 'cliente_id', 'vendedor_id', 'data_venda', 'valor_total', 'desconto',
            'desconto_fidelidade', 'desconto_promocao', 'cashback_gerado', 'cashback_utilizado',
            'pontos_gerados', 'forma_pagamento'
        ], $vendasRows, 500);

        $novasVendaIds = $pdo->query("SELECT id FROM vendas WHERE id > {$maxVendaAntes} ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
        echo "  -> [OK] " . count($novasVendaIds) . " vendas inseridas.\n";

        // 2D. Inserção de venda_itens, promocao_usos e fidelidade_transacoes das novas vendas
        $vendaItensRows = [];
        $promoUsosRows  = [];
        $fidTransRows   = [];
        $vendasRecentesParaFiscal = [];

        foreach ($novasVendaIds as $idxV => $vid) {
            $vid = (int)$vid;
            $vm = $vendasMeta[$idxV];

            foreach ($vm['itens'] as $it) {
                $vendaItensRows[] = [
                    $vid, $it['prod_id'], $it['serv_id'], $it['nome'], $it['qtd'], $it['preco'], $it['sub']
                ];
            }

            if ($vm['promo']) {
                $promoUsosRows[] = [
                    $vm['promo']['promocao_id'], $vm['loja_id'], $vm['cliente_id'], $vid,
                    $vm['promo']['qtd'], $vm['promo']['desconto'], $vm['promo']['valor_final'], $vm['data_venda']
                ];
                $fidTransRows[] = [
                    VP_MATRIZ_ID, $vm['cliente_id'], null, $vm['promo']['promocao_id'], $vid,
                    'promocao_relampago', $vm['promo']['qtd'], $vm['promo']['desconto'],
                    "Promoção \"{$vm['promo']['titulo']}\" aplicada na venda #{$vid}", $vm['operador'], $vm['data_venda']
                ];
            }

            // Transação base de pontos
            $fidTransRows[] = [
                VP_MATRIZ_ID, $vm['cliente_id'], null, null, $vid,
                'acumulo_pontos', $vm['pts_base'], 0.00,
                "Pontuação de compra cadastrada (+{$vm['pts_base']} pts — Venda #{$vid})",
                $vm['operador'], $vm['data_venda']
            ];

            if ($vm['pts_primeira'] > 0) {
                $fidTransRows[] = [
                    VP_MATRIZ_ID, $vm['cliente_id'], null, null, $vid,
                    'acumulo_pontos', $vm['pts_primeira'], 0.00,
                    "Bônus 1ª Compra / Cadastro Concluído: +{$vm['pts_primeira']} pts (Venda #{$vid})",
                    $vm['operador'], $vm['data_venda']
                ];
            }

            if ($vm['ativ']) {
                $fidTransRows[] = [
                    VP_MATRIZ_ID, $vm['cliente_id'], null, null, $vid,
                    'acumulo_pontos', $vm['ativ']['pts'], 0.00,
                    "Bônus de Atividade ({$vm['ativ']['rot']}): +{$vm['ativ']['pts']} pts concedidos pelo operador na Venda #{$vid}",
                    $vm['operador'], $vm['data_venda']
                ];
            }

            if ($vm['cb_gerado'] > 0) {
                $fidTransRows[] = [
                    VP_MATRIZ_ID, $vm['cliente_id'], 31, null, $vid,
                    'bonus_acelerador', 1, $vm['cb_gerado'],
                    "Regra \"Cashback Turbinado Farmácia Pet (7%)\" na venda #{$vid}",
                    $vm['operador'], $vm['data_venda']
                ];
            }

            if ($vm['data_venda'] >= '2026-11-28 00:00:00' && count($vendasRecentesParaFiscal) < 220) {
                $vendasRecentesParaFiscal[] = ['venda_id' => $vid, 'loja_id' => $vm['loja_id'], 'data' => $vm['data_venda']];
            }
        }

        vpExecutarBatchInsert($pdo, 'venda_itens', [
            'venda_id', 'produto_id', 'servico_id', 'nome_produto', 'quantidade', 'preco_unitario', 'subtotal'
        ], $vendaItensRows, 500);

        vpExecutarBatchInsert($pdo, 'promocao_usos', [
            'promocao_id', 'instituicao_id', 'cliente_id', 'venda_id',
            'quantidade_itens', 'desconto_aplicado', 'valor_final_itens', 'data_uso'
        ], $promoUsosRows, 500);

        foreach ($promoGlobalDelta as $pid => $delta) {
            $pdo->prepare("UPDATE promocoes SET usos_globais_atuais = usos_globais_atuais + ? WHERE id = ?")
                ->execute([$delta, $pid]);
        }

        vpExecutarBatchInsert($pdo, 'fidelidade_transacoes', [
            'instituicao_id', 'cliente_id', 'regra_id', 'promocao_id', 'venda_id',
            'tipo', 'quantidade', 'valor_recompensa', 'descricao', 'usuario_operador', 'data_transacao'
        ], $fidTransRows, 500);

        echo "  -> [OK] " . count($vendaItensRows) . " itens, " . count($promoUsosRows) . " usos de promocao e " . count($fidTransRows) . " transacoes CRM inseridos.\n";

        // 2E. Carteiras cliente_fidelidade (+7.800) e cliente_progresso_regras (+11.200)
        $walletsRows = [];
        $progRows    = [];
        $walletsCriadas = 0;

        foreach ($novosCliIds as $idxC => $cRow) {
            $cid = (int)$cRow['id'];
            $temVenda = isset($cliStats[$cid]);

            if ($temVenda) {
                $st = $cliStats[$cid];
                // Clientes antigos podem ter histórico adicional pré-setembro
                $gastoExtra = ($cRow['data_cadastro'] < '2026-08-01 00:00:00' && mt_rand(1, 100) <= 55)
                    ? round(mt_rand(350, 2200) + (mt_rand(0, 99) / 100.0), 2)
                    : 0.0;
                $gastoTotal = round($st['gasto'] + $gastoExtra, 2);
                $pontos     = $st['pts'] + (int)floor($gastoExtra);
                $cbSaldo    = round($st['cb'] + ($gastoExtra > 0 ? round($gastoExtra * 0.03, 2) : 0.0), 2);
                $selos      = min(10, $st['selos'] + ($gastoExtra > 0 ? mt_rand(2, 7) : 0));
                $ciclos     = ($gastoTotal >= 1800) ? mt_rand(1, 3) : (($gastoTotal >= 900) ? mt_rand(0, 1) : 0);
                $lastDt     = $st['last_dt'];
            } elseif ($walletsCriadas < 7800 && ($idxC % 3 !== 0)) {
                $gastoTotal = round(mt_rand(120, 2400) + (mt_rand(0, 99) / 100.0), 2);
                $pontos     = (int)floor($gastoTotal) + mt_rand(15, 120);
                $cbSaldo    = round(mt_rand(0, 8500) / 100.0, 2);
                $selos      = mt_rand(1, 10);
                $ciclos     = ($gastoTotal >= 1800) ? mt_rand(1, 2) : 0;
                $lastDt     = date('Y-m-d H:i:s', mt_rand(strtotime('2026-06-01'), strtotime('2026-11-30')));
            } else {
                continue;
            }

            $tier = ($gastoTotal >= 1800.0) ? 'Ouro VIP' : (($gastoTotal >= 600.0) ? 'Prata' : 'Bronze');
            $walletsRows[] = [
                VP_MATRIZ_ID, $cid, $selos, $ciclos, $pontos, $cbSaldo, $tier, $gastoTotal, $lastDt
            ];
            $walletsCriadas++;

            // Progresso em regras modulares #6 (Banho & Tosa VIP) e #7 (Clube da Ração Super Premium)
            if (count($progRows) < 11200) {
                $p6 = mt_rand(1, 10);
                $rec6 = ($p6 >= 10) ? 1 : 0;
                $progRows[] = [
                    VP_MATRIZ_ID, $cid, 6, $p6, ($rec6 ? mt_rand(0, 2) : 0), $rec6,
                    $lastDt, null, null, 0, $rec6 ? 'desbloquear_recompensa' : 'acumular'
                ];
                if ($idxC % 2 === 0 && count($progRows) < 11200) {
                    $p7 = mt_rand(1, 10);
                    $rec7 = ($p7 >= 10) ? 1 : 0;
                    $progRows[] = [
                        VP_MATRIZ_ID, $cid, 7, $p7, ($rec7 ? mt_rand(0, 2) : 0), $rec7,
                        $lastDt, null, null, 0, $rec7 ? 'desbloquear_recompensa' : 'acumular'
                    ];
                }
            }
        }

        vpExecutarBatchInsert($pdo, 'cliente_fidelidade', [
            'instituicao_id', 'cliente_id', 'selos_atuais', 'ciclos_completados',
            'pontos_acumulados', 'saldo_cashback', 'tier_atual', 'total_gasto_historico', 'ultimo_acesso'
        ], $walletsRows, 500);

        vpExecutarBatchInsert($pdo, 'cliente_progresso_regras', [
            'instituicao_id', 'cliente_id', 'regra_id', 'progresso_atual', 'ciclos_completados',
            'recompensa_disponivel', 'ultimo_uso', 'ultimo_resgate_em', 'ultima_venda_id',
            'bloqueado_reentrada', 'observacao_status'
        ], $progRows, 500);

        echo "  -> [OK] " . count($walletsRows) . " carteiras VIP e " . count($progRows) . " progressos de regras inseridos.\n";

        // 2F. Esteira Preditiva Nutricional (+320 oportunidades calculadas com motor_nutricional.php)
        $oportRows = [];
        $hojeBase = new DateTime('2026-12-02 12:00:00');
        for ($o = 0; $o < 320; $o++) {
            $cRow = $novosCliIds[($o * 31) % $qtdCliInseridos];
            $cid  = (int)$cRow['id'];
            $lid  = (int)$cRow['instituicao_id'];
            $pet  = $novosPetsMap[$cid] ?? null;
            if (!$pet || empty($racoesPorLoja[$lid])) {
                continue;
            }
            $racao = $racoesPorLoja[$lid][$o % count($racoesPorLoja[$lid])];
            $diasDur = calcularDiasRacao(
                $pet['peso'],
                $pet['fator'],
                (float)$racao['energia_metabolizavel_kg'],
                (float)$racao['tamanho_embalagem_kg']
            );
            if (!$diasDur || $diasDur < 10) {
                $diasDur = 30;
            }

            // Distribuição realista: 20% Esgotadas (-8..-1d), 22% Críticas (0..3d), 20% Quentes (4..7d), 23% Em Consumo (8..25d), 15% Histórico (Venda Fechada)
            $mod = $o % 20;
            if ($mod < 4) {
                $diasRest = -mt_rand(1, 8);
                $statusOp = 'Pendente';
            } elseif ($mod < 8) {
                $diasRest = mt_rand(0, 3);
                $statusOp = 'Pendente';
            } elseif ($mod < 12) {
                $diasRest = mt_rand(4, 7);
                $statusOp = 'Pendente';
            } elseif ($mod < 17) {
                $diasRest = mt_rand(8, min(25, max(9, (int)$diasDur - 2)));
                $statusOp = 'Pendente';
            } else {
                $diasRest = -mt_rand(15, 45);
                $statusOp = 'Venda Fechada';
            }

            $diasAtras = (int)$diasDur - $diasRest;
            $dtCompraOp = (clone $hojeBase)->modify("-{$diasAtras} days")->format('Y-m-d H:i:s');
            $oportRows[] = [
                $lid, $cid, $pet['id'], (int)$racao['id'], $racao['nome_produto'], $dtCompraOp, $statusOp
            ];
        }
        vpExecutarBatchInsert($pdo, 'oportunidades_venda', [
            'instituicao_id', 'cliente_id', 'pet_id', 'produto_id', 'produto_nome', 'data_compra', 'status'
        ], $oportRows, 500);
        echo "  -> [OK] " . count($oportRows) . " oportunidades nutricionais preditivas inseridas.\n";

        // 2G. Agendamentos Clínicos & Estética (+850 agendamentos entre Out/Nov/Dez 2026)
        $agendRows = [];
        $profs = [
            255 => [
                ['id' => 878, 'nome' => 'Dra. Camila Toledo (CRMV-SP 48.912)', 'serv_idx' => [0, 1, 2]],
                ['id' => 879, 'nome' => 'Lucas Faria (Master Groomer)',         'serv_idx' => [3, 4, 5, 6, 7]],
            ],
            256 => [
                ['id' => 878, 'nome' => 'Dra. Camila Toledo (CRMV-SP 48.912)', 'serv_idx' => [0, 1, 2]],
                ['id' => 877, 'nome' => 'Fernanda Medeiros',                   'serv_idx' => [3, 4, 5, 6, 7]],
            ],
        ];
        for ($a = 0; $a < 850; $a++) {
            $cRow = $novosCliIds[($a * 13) % $qtdCliInseridos];
            $cid  = (int)$cRow['id'];
            $lid  = (int)$cRow['instituicao_id'];
            $pet  = $novosPetsMap[$cid] ?? null;
            if (!$pet || empty($servicosPorLoja[$lid])) {
                continue;
            }
            $prof = $profs[$lid][$a % count($profs[$lid])];
            $svIdx = $prof['serv_idx'][$a % count($prof['serv_idx'])];
            $sv = $servicosPorLoja[$lid][$svIdx] ?? $servicosPorLoja[$lid][0];

            // 70% passados (Concluído / Cancelado), 10% hoje (02/12), 20% próximos 10 dias (Confirmado / Agendado)
            $rAg = $a % 10;
            if ($rAg < 7) {
                $diaOffset = -mt_rand(1, 55);
                $statusAg = (mt_rand(1, 100) <= 92) ? 'Concluído' : 'Cancelado';
            } elseif ($rAg === 7) {
                $diaOffset = 0;
                $statusAg = (mt_rand(1, 100) <= 60) ? 'Concluído' : 'Confirmado';
            } else {
                $diaOffset = mt_rand(1, 10);
                $statusAg = (mt_rand(1, 100) <= 65) ? 'Confirmado' : 'Agendado';
            }
            $hora = mt_rand(9, 17);
            $min  = ($a % 2 === 0) ? 0 : 30;
            $dtIni = (new DateTime('2026-12-02'))->modify("{$diaOffset} days")->setTime($hora, $min, 0);
            $dur   = max(30, (int)$sv['duracao_minutos_padrao']);
            $dtFim = (clone $dtIni)->modify("+{$dur} minutes");

            $agendRows[] = [
                $lid, $cid, $pet['id'], (int)$sv['id'], $sv['nome_servico'],
                $prof['id'], $prof['nome'], $dtIni->format('Y-m-d H:i:s'), $dtFim->format('Y-m-d H:i:s'),
                $statusAg, 'Agendamento padrão VittaPet'
            ];
        }
        vpExecutarBatchInsert($pdo, 'agendamentos', [
            'instituicao_id', 'cliente_id', 'pet_id', 'servico_id', 'servico',
            'profissional_id', 'profissional', 'data_hora_inicio', 'data_hora_fim', 'status', 'observacoes'
        ], $agendRows, 500);
        echo "  -> [OK] " . count($agendRows) . " agendamentos inseridos.\n";

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    // 2H. Emissão de +220 Documentos Fiscais reais (NFC-e / NFS-e) para as vendas recentes de Nov/Dez 2026
    echo "  -> Emitindo " . count($vendasRecentesParaFiscal) . " documentos fiscais reais (NFC-e / NFS-e) para vendas recentes...\n";
    $docsEmitidos = 0;
    foreach ($vendasRecentesParaFiscal as $vf) {
        try {
            $resF = fiscalProcessarEmissaoVendaPdv($pdo, $vf['loja_id'], $vf['venda_id'], null, [], [], [
                'data_emissao'   => $vf['data'],
                'forcar_emissao' => true,
            ]);
            if (!empty($resF['documentos'])) {
                $docsEmitidos += count($resF['documentos']);
            }
        } catch (Throwable $eF) {
            // Não interrompe carga em lote
        }
    }
    echo "  -> [OK] {$docsEmitidos} documentos fiscais reais emitidos.\n";
}

// ============================================================================
// PASSO 3: LIMPEZA IDEMPOTENTE E CRIAÇÃO DOS CASOS "APRESENTAÇÃO 1" & "APRESENTAÇÃO 2"
// ============================================================================
echo "\n[3/5] Criando casos de demonstracao em operacao real: 'Apresentacao 1' e 'Apresentacao 2'...\n";

// Remove execuções anteriores apenas de "Apresentação 1" e "Apresentação 2"
$stOldAp = $pdo->query("SELECT id FROM clientes WHERE nome_completo IN ('Apresentação 1', 'Apresentação 2') AND instituicao_id IN (255, 256)");
$oldApIds = array_map('intval', $stOldAp->fetchAll(PDO::FETCH_COLUMN));
if (!empty($oldApIds)) {
    $inAp = implode(',', $oldApIds);
    $vApIds = array_map('intval', $pdo->query("SELECT id FROM vendas WHERE cliente_id IN ({$inAp})")->fetchAll(PDO::FETCH_COLUMN));
    if (!empty($vApIds)) {
        $inVAp = implode(',', $vApIds);
        $dApIds = array_map('intval', $pdo->query("SELECT id FROM fiscal_documentos WHERE venda_id IN ({$inVAp})")->fetchAll(PDO::FETCH_COLUMN));
        if (!empty($dApIds)) {
            $inDAp = implode(',', $dApIds);
            $pdo->exec("DELETE FROM fiscal_documento_itens WHERE documento_id IN ({$inDAp})");
            $pdo->exec("DELETE FROM fiscal_documentos WHERE id IN ({$inDAp})");
        }
        $pdo->exec("DELETE FROM venda_itens WHERE venda_id IN ({$inVAp})");
    }
    // Restaura usos_globais_atuais antes de deletar promocao_usos dos clientes de apresentação
    $stRevP = $pdo->query("SELECT promocao_id, COUNT(*) qtd FROM promocao_usos WHERE cliente_id IN ({$inAp}) GROUP BY promocao_id");
    foreach ($stRevP->fetchAll(PDO::FETCH_ASSOC) as $rp) {
        $pdo->prepare("UPDATE promocoes SET usos_globais_atuais = GREATEST(0, usos_globais_atuais - ?) WHERE id = ?")
            ->execute([(int)$rp['qtd'], (int)$rp['promocao_id']]);
    }
    foreach (['promocao_usos', 'fidelidade_transacoes', 'cliente_progresso_regras', 'cliente_fidelidade', 'oportunidades_venda', 'agendamentos', 'vendas', 'pets'] as $tAp) {
        $pdo->exec("DELETE FROM {$tAp} WHERE cliente_id IN ({$inAp})");
    }
    $pdo->exec("DELETE FROM clientes WHERE id IN ({$inAp})");
}

// Helper para montar item bruto a partir de produto_id ou servico_id real
$itemProd = function (int $prodId, int $qtd = 1) use ($prodPorId): array {
    $p = $prodPorId[$prodId];
    return [
        'id'        => $prodId,
        'tipo'      => 'produto',
        'nome'      => $p['nome_produto'],
        'categoria' => $p['categoria'],
        'qtd'       => $qtd,
        'preco'     => (float)$p['preco_venda'],
    ];
};
$itemServ = function (int $servId, int $qtd = 1) use ($servPorId): array {
    $s = $servPorId[$servId];
    return [
        'id'         => $servId,
        'servico_id' => $servId,
        'tipo'       => 'servico',
        'nome'       => $s['nome_servico'],
        'categoria'  => 'Serviços',
        'qtd'        => $qtd,
        'preco'      => (float)$s['preco_padrao'],
    ];
};

// ----------------------------------------------------------------------------
// CASO 1: "Apresentação 1" — Cliente VIP Ouro, Multi-Unidade (Jardins + Moema),
// Aniversariante de Dezembro, 10 compras na Timeline Chevron, Recompensa Pronta
// para Resgate (10/10 selos), Cashback ganho + usado, Bônus de Operador + Terça
// em Dobro e Ração CRÍTICA do Thor (acaba em 2 dias: 04/12/2026)!
// ----------------------------------------------------------------------------
$cpfAp1 = vpGerarCpfValido(999101);
$pdo->prepare("
    INSERT INTO clientes (
        instituicao_id, nome_completo, cpf, tipo_pessoa, indicador_ie,
        telefone, data_nascimento, email, cep, logradouro, numero, bairro,
        cidade, estado, codigo_municipio_ibge, data_cadastro
    ) VALUES (?, 'Apresentação 1', ?, 'PF', 9, '(11) 99101-2026', '1988-12-15',
              'apresentacao1@vittapet.demo.br', '01424-001', 'Alameda Lorena', '1420',
              'Jardim Paulista', 'São Paulo', 'SP', '3550308', '2026-08-10 10:15:00')
")->execute([VP_MATRIZ_ID, $cpfAp1]);
$ap1Id = (int)$pdo->lastInsertId();

// Pets de Apresentação 1: Thor (Golden Retriever 32kg, fator 1.6 -> 31 dias p/ 12kg) e Luna (Persa 4.5kg, fator 1.2 -> 110 dias p/ 7.5kg)
$pdo->prepare("
    INSERT INTO pets (instituicao_id, cliente_id, nome, especie, raca, data_nascimento, peso_kg, porte, fator_manutencao, observacoes)
    VALUES (?, ?, 'Thor', 'Cão', 'Golden Retriever', '2022-05-10', 32.00, 'Grande', 1.60, 'Adulto castrado — Ração Royal Canin Golden 12kg (consumo ~386 g/dia)')
")->execute([VP_MATRIZ_ID, $ap1Id]);
$ap1ThorId = (int)$pdo->lastInsertId();

$pdo->prepare("
    INSERT INTO pets (instituicao_id, cliente_id, nome, especie, raca, data_nascimento, peso_kg, porte, fator_manutencao, observacoes)
    VALUES (?, ?, 'Luna', 'Gato', 'Persa', '2023-04-22', 4.50, 'Pequeno', 1.20, 'Gata indoor castrada — Ração Royal Canin Indoor 7.5kg (consumo ~68 g/dia)')
")->execute([VP_MATRIZ_ID, $ap1Id]);
$ap1LunaId = (int)$pdo->lastInsertId();

$comprasAp1 = [
    // 1. Estreia (Sexta, Jardins) -> +50 pts 1ª Compra + 20 pts Atualizou Ficha + Cashback 7% + Oportunidade Thor #1
    [
        'instituicao_id'      => VP_MATRIZ_ID,
        'cliente_id'          => $ap1Id,
        'vendedor_id'         => 880,
        'operador_nome'       => 'Juliana Vasconcelos',
        'data_venda'          => '2026-08-14 10:30:00',
        'forma_pagamento'     => 'Cartão Crédito',
        'pet_id'              => $ap1ThorId,
        'atividades_resposta' => ['atualizou_dados_pet'],
        'itens'               => [$itemProd(1023, 1), $itemServ(1, 1)],
    ],
    // 2. Banho & Simparic (Quarta, Jardins) -> Avaliou atendimento (+30 pts) + Cashback 7%
    [
        'instituicao_id'      => VP_MATRIZ_ID,
        'cliente_id'          => $ap1Id,
        'vendedor_id'         => 879,
        'operador_nome'       => 'Lucas Faria (Master Groomer)',
        'data_venda'          => '2026-09-02 15:10:00',
        'forma_pagamento'     => 'Pix',
        'atividades_resposta' => ['avaliou_atendimento'],
        'itens'               => [$itemServ(5, 1), $itemProd(1033, 1)],
    ],
    // 3. Reposição Thor #2 (Segunda, Jardins) -> Veio por Lembrete (+35) + Respondeu WhatsApp (+25)
    [
        'instituicao_id'      => VP_MATRIZ_ID,
        'cliente_id'          => $ap1Id,
        'vendedor_id'         => 880,
        'operador_nome'       => 'Juliana Vasconcelos',
        'data_venda'          => '2026-09-14 11:20:00',
        'forma_pagamento'     => 'Pix',
        'pet_id'              => $ap1ThorId,
        'atividades_resposta' => ['retorno_campanha', 'respondeu_whatsapp'],
        'itens'               => [$itemProd(1023, 1), $itemProd(1047, 1)],
    ],
    // 4. Visita à Filial Moema (Sexta, Moema #256) -> Compartilhamento Multi-Unidade
    [
        'instituicao_id'      => VP_FILIAL_ID,
        'cliente_id'          => $ap1Id,
        'vendedor_id'         => 877,
        'operador_nome'       => 'Fernanda Medeiros',
        'data_venda'          => '2026-09-25 16:40:00',
        'forma_pagamento'     => 'Cartão Débito',
        'atividades_resposta' => ['avaliou_atendimento'],
        'itens'               => [$itemServ(16, 1), $itemProd(1050, 1)],
    ],
    // 5. Reposição Thor #3 + Vacina (Sábado, Jardins) -> Respondeu WhatsApp (+25)
    [
        'instituicao_id'      => VP_MATRIZ_ID,
        'cliente_id'          => $ap1Id,
        'vendedor_id'         => 878,
        'operador_nome'       => 'Dra. Camila Toledo (CRMV-SP 48.912)',
        'data_venda'          => '2026-10-03 10:15:00',
        'forma_pagamento'     => 'Cartão Crédito',
        'pet_id'              => $ap1ThorId,
        'atividades_resposta' => ['respondeu_whatsapp'],
        'itens'               => [$itemProd(1023, 1), $itemProd(1045, 1)],
    ],
    // 6. Ração da gata Luna + Banho P (Quinta, Jardins) -> Cria oportunidade da Luna (110 dias -> 02/02/2027)
    [
        'instituicao_id'      => VP_MATRIZ_ID,
        'cliente_id'          => $ap1Id,
        'vendedor_id'         => 880,
        'operador_nome'       => 'Juliana Vasconcelos',
        'data_venda'          => '2026-10-15 14:05:00',
        'forma_pagamento'     => 'Pix',
        'pet_id'              => $ap1LunaId,
        'atividades_resposta' => ['atualizou_dados_pet'],
        'itens'               => [$itemProd(1027, 1), $itemServ(4, 1)],
    ],
    // 7. Terça Pet em Dobro (2026-11-03, Terça!) + Promoção Royal Canin 12% OFF (#15) + Promo Bravecto 15% OFF (#16)
    //    Reposição Atual do Thor: 03/11 + 31 dias = 04/12/2026 -> Faltam 2 dias (CRÍTICA!)
    [
        'instituicao_id'      => VP_MATRIZ_ID,
        'cliente_id'          => $ap1Id,
        'vendedor_id'         => 880,
        'operador_nome'       => 'Juliana Vasconcelos',
        'data_venda'          => '2026-11-03 14:20:00',
        'forma_pagamento'     => 'Pix',
        'pet_id'              => $ap1ThorId,
        'atividades_resposta' => ['retorno_campanha', 'respondeu_whatsapp'],
        'itens'               => [$itemProd(1023, 1), $itemProd(1035, 1)],
    ],
    // 8. Filial Moema + Promo Spa Hydra 18% OFF (#18) + Indicou Novo Tutor (+60 pts) (Quinta, 12/11/2026)
    [
        'instituicao_id'      => VP_FILIAL_ID,
        'cliente_id'          => $ap1Id,
        'vendedor_id'         => 877,
        'operador_nome'       => 'Fernanda Medeiros',
        'data_venda'          => '2026-11-12 11:45:00',
        'forma_pagamento'     => 'Cartão Crédito',
        'atividades_resposta' => ['indicou_tutor'],
        'itens'               => [$itemProd(1048, 1), $itemServ(14, 1), $itemProd(1052, 1)],
    ],
    // 9. Consulta Dermatologia + Apoquel com USO DE CASHBACK (R$ 25,00) (Sexta, Jardins)
    [
        'instituicao_id'      => VP_MATRIZ_ID,
        'cliente_id'          => $ap1Id,
        'vendedor_id'         => 878,
        'operador_nome'       => 'Dra. Camila Toledo (CRMV-SP 48.912)',
        'data_venda'          => '2026-11-20 16:00:00',
        'forma_pagamento'     => 'Cartão Crédito',
        'usar_cashback'       => 25.00,
        'atividades_resposta' => ['avaliou_atendimento'],
        'itens'               => [$itemServ(2, 1), $itemProd(1039, 1)],
    ],
    // 10. 10ª Compra em DEZEMBRO (2026-12-01, Terça -> Mês de Aniversário 10% OFF #33 + Terça 2x Pontos #32 + 10/10 Selos Prontos p/ Resgate!)
    [
        'instituicao_id'      => VP_MATRIZ_ID,
        'cliente_id'          => $ap1Id,
        'vendedor_id'         => 876,
        'operador_nome'       => 'Dr. Roberto Albuquerque',
        'data_venda'          => '2026-12-01 15:30:00',
        'forma_pagamento'     => 'Pix',
        'atividades_resposta' => ['respondeu_whatsapp'],
        'itens'               => [$itemServ(5, 1), $itemProd(1053, 1)],
    ],
];

$resVendasAp1 = [];
foreach ($comprasAp1 as $specV) {
    $resVendasAp1[] = vpExecutarVendaRealOperacao($pdo, $specV);
}

// Agendamentos reais de Apresentação 1 (1 passado concluído + 1 próximo confirmado para 05/12)
$pdo->prepare("
    INSERT INTO agendamentos (instituicao_id, cliente_id, pet_id, servico_id, servico, profissional_id, profissional, data_hora_inicio, data_hora_fim, status, observacoes)
    VALUES
    (255, ?, ?, 2, 'Consulta Especializada - Dermatologia', 878, 'Dra. Camila Toledo (CRMV-SP 48.912)', '2026-11-20 15:00:00', '2026-11-20 16:00:00', 'Concluído', 'Avaliação dermatológica Thor — prescrito Apoquel 16mg'),
    (255, ?, ?, 5, 'Banho Completo & Hidratação (Porte M/G)', 879, 'Lucas Faria (Master Groomer)', '2026-12-05 10:00:00', '2026-12-05 11:00:00', 'Confirmado', 'Banho VIP + entrega prevista da reposição de ração Royal Canin Golden 12kg')
")->execute([$ap1Id, $ap1ThorId, $ap1Id, $ap1ThorId]);

// ----------------------------------------------------------------------------
// CASO 2: "Apresentação 2" — Cliente Recém-Cadastrado (Coorte de Aquisição
// Nov/Dez), 1ª Compra atraída por Promoção Relâmpago, Tier Prata em ascensão,
// 5/10 Selos, 5 etapas na Timeline Chevron (incluindo compra HOJE 02/12/2026)
// e Ração do Max ESGOTADA (-1 dia — acabou em 01/12/2026)!
// ----------------------------------------------------------------------------
$cpfAp2 = vpGerarCpfValido(999202);
$pdo->prepare("
    INSERT INTO clientes (
        instituicao_id, nome_completo, cpf, tipo_pessoa, indicador_ie,
        telefone, data_nascimento, email, cep, logradouro, numero, bairro,
        cidade, estado, codigo_municipio_ibge, data_cadastro
    ) VALUES (?, 'Apresentação 2', ?, 'PF', 9, '(11) 99202-2026', '1994-06-22',
              'apresentacao2@vittapet.demo.br', '01426-001', 'Rua Oscar Freire', '845',
              'Jardim Paulista', 'São Paulo', 'SP', '3550308', '2026-11-04 10:50:00')
")->execute([VP_MATRIZ_ID, $cpfAp2]);
$ap2Id = (int)$pdo->lastInsertId();

// Pet de Apresentação 2: Max (Bulldog Francês 12.0 kg, fator 1.8 -> Hills 6kg dura 27 dias!)
$pdo->prepare("
    INSERT INTO pets (instituicao_id, cliente_id, nome, especie, raca, data_nascimento, peso_kg, porte, fator_manutencao, observacoes)
    VALUES (?, ?, 'Max', 'Cão', 'Bulldog Francês', '2024-03-18', 12.00, 'Pequeno', 1.80, 'Adulto ativo — Ração Hills Science Diet Mini 6kg (consumo ~216 g/dia)')
")->execute([VP_MATRIZ_ID, $ap2Id]);
$ap2MaxId = (int)$pdo->lastInsertId();

$comprasAp2 = [
    // 1. 1ª Compra + Cadastro atraído pela Promoção Bravecto 15% OFF (#16) (Quarta, 04/11/2026)
    //    Ração Hills 6kg para Max: 04/11 + 27 dias = 01/12/2026 -> ESGOTADA (-1 dia em 02/12/2026)!
    [
        'instituicao_id'      => VP_MATRIZ_ID,
        'cliente_id'          => $ap2Id,
        'vendedor_id'         => 880,
        'operador_nome'       => 'Juliana Vasconcelos',
        'data_venda'          => '2026-11-04 11:20:00',
        'forma_pagamento'     => 'Pix',
        'pet_id'              => $ap2MaxId,
        'atividades_resposta' => ['atualizou_dados_pet'],
        'itens'               => [$itemProd(1025, 1), $itemProd(1035, 1)],
    ],
    // 2. Banho Porte P + Vacinação V10 (Quinta, 12/11/2026) -> Respondeu WhatsApp (+25) + Avaliou (+30)
    [
        'instituicao_id'      => VP_MATRIZ_ID,
        'cliente_id'          => $ap2Id,
        'vendedor_id'         => 878,
        'operador_nome'       => 'Dra. Camila Toledo (CRMV-SP 48.912)',
        'data_venda'          => '2026-11-12 10:00:00',
        'forma_pagamento'     => 'Cartão Débito',
        'atividades_resposta' => ['respondeu_whatsapp', 'avaliou_atendimento'],
        'itens'               => [$itemServ(4, 1), $itemServ(3, 1)],
    ],
    // 3. Simparic (Promo #5 10% OFF!) + Shampoo Hydra (Quinta, 19/11/2026) -> Veio por Lembrete (+35) + Sobe para Tier Prata!
    [
        'instituicao_id'      => VP_MATRIZ_ID,
        'cliente_id'          => $ap2Id,
        'vendedor_id'         => 880,
        'operador_nome'       => 'Juliana Vasconcelos',
        'data_venda'          => '2026-11-19 17:15:00',
        'forma_pagamento'     => 'Cartão Crédito',
        'atividades_resposta' => ['retorno_campanha'],
        'itens'               => [$itemProd(1033, 1), $itemProd(1047, 1)],
    ],
    // 4. Visita à Filial Moema + Promo Spa Hydra 18% OFF (#18) (Quinta, 26/11/2026) -> Multi-Unidade
    [
        'instituicao_id'      => VP_FILIAL_ID,
        'cliente_id'          => $ap2Id,
        'vendedor_id'         => 877,
        'operador_nome'       => 'Fernanda Medeiros',
        'data_venda'          => '2026-11-26 14:50:00',
        'forma_pagamento'     => 'Pix',
        'atividades_resposta' => ['respondeu_whatsapp'],
        'itens'               => [$itemServ(15, 1), $itemProd(1048, 1)],
    ],
    // 5. Compra de HOJE (Quarta, 02/12/2026, Jardins) -> Consulta + Nexgard + Condicionador + Indicou Tutor (+60) + Avaliou (+30)
    [
        'instituicao_id'      => VP_MATRIZ_ID,
        'cliente_id'          => $ap2Id,
        'vendedor_id'         => 876,
        'operador_nome'       => 'Dr. Roberto Albuquerque',
        'data_venda'          => '2026-12-02 11:30:00',
        'forma_pagamento'     => 'Cartão Crédito',
        'atividades_resposta' => ['indicou_tutor', 'avaliou_atendimento'],
        'itens'               => [$itemServ(1, 1), $itemProd(1037, 1), $itemProd(1049, 1)],
    ],
];

$resVendasAp2 = [];
foreach ($comprasAp2 as $specV) {
    $resVendasAp2[] = vpExecutarVendaRealOperacao($pdo, $specV);
}

// Agendamentos reais de Apresentação 2 (1 concluído hoje + 1 confirmado para amanhã 03/12)
$pdo->prepare("
    INSERT INTO agendamentos (instituicao_id, cliente_id, pet_id, servico_id, servico, profissional_id, profissional, data_hora_inicio, data_hora_fim, status, observacoes)
    VALUES
    (255, ?, ?, 1, 'Consulta Veterinária Geral', 878, 'Dra. Camila Toledo (CRMV-SP 48.912)', '2026-12-02 10:30:00', '2026-12-02 11:15:00', 'Concluído', 'Revisão clínica do Max — peso atualizado para 12,0 kg'),
    (255, ?, ?, 4, 'Banho Completo & Hidratação (Porte P)', 879, 'Lucas Faria (Master Groomer)', '2026-12-03 14:00:00', '2026-12-03 14:45:00', 'Confirmado', 'Banho do Max + oportunidade ativa para oferecer nova Ração Hills 6kg')
")->execute([$ap2Id, $ap2MaxId, $ap2Id, $ap2MaxId]);

// ============================================================================
// PASSO 4: AUDITORIA E RELATÓRIO DE CONFERÊNCIA DOS VOLUMES E DOS 2 CASOS
// ============================================================================
echo "\n[4/5] Conferencia de volumetria final da Rede VittaPet (Unidades 255 & 256):\n";
foreach (['clientes','pets','vendas','agendamentos','oportunidades_venda','cliente_fidelidade','cliente_progresso_regras','fidelidade_transacoes','promocao_usos','fiscal_documentos'] as $tbl) {
    $cnt = (int)$pdo->query("SELECT COUNT(*) FROM {$tbl} WHERE instituicao_id IN (255, 256)")->fetchColumn();
    echo "  - " . str_pad($tbl, 26) . ": " . number_format($cnt, 0, ',', '.') . "\n";
}
$viTotal = (int)$pdo->query("SELECT COUNT(*) FROM venda_itens vi JOIN vendas v ON v.id = vi.venda_id WHERE v.instituicao_id IN (255, 256)")->fetchColumn();
echo "  - " . str_pad('venda_itens', 26) . ": " . number_format($viTotal, 0, ',', '.') . "\n";

echo "\n[5/5] AUDITORIA MATEMATICA EXATA — APRESENTACAO 1 & APRESENTACAO 2:\n";
foreach (['Apresentação 1' => $ap1Id, 'Apresentação 2' => $ap2Id] as $label => $cid) {
    $cli = $pdo->query("SELECT * FROM clientes WHERE id = {$cid}")->fetch(PDO::FETCH_ASSOC);
    $fid = $pdo->query("SELECT * FROM cliente_fidelidade WHERE instituicao_id = 255 AND cliente_id = {$cid}")->fetch(PDO::FETCH_ASSOC);
    $sumV = $pdo->query("
        SELECT COUNT(*) qtd,
               ROUND(SUM(valor_total), 2) soma_liquido,
               ROUND(SUM(desconto_promocao), 2) soma_promo,
               ROUND(SUM(desconto_fidelidade), 2) soma_fid,
               ROUND(SUM(cashback_gerado), 2) soma_cb_ger,
               ROUND(SUM(cashback_utilizado), 2) soma_cb_uso,
               SUM(pontos_gerados) soma_pts
        FROM vendas WHERE cliente_id = {$cid}
    ")->fetch(PDO::FETCH_ASSOC);
    $petsC = $pdo->query("SELECT * FROM pets WHERE cliente_id = {$cid}")->fetchAll(PDO::FETCH_ASSOC);
    $opsC  = $pdo->query("
        SELECT o.*, p.nome AS pet_nome, p.peso_kg, p.fator_manutencao, pr.tamanho_embalagem_kg, pr.energia_metabolizavel_kg
        FROM oportunidades_venda o
        JOIN pets p ON p.id = o.pet_id
        JOIN produtos pr ON pr.id = o.produto_id
        WHERE o.cliente_id = {$cid}
        ORDER BY o.data_compra ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
    $regrasC = $pdo->query("
        SELECT r.id, r.nome_regra, r.condicao_valor, cpr.progresso_atual, cpr.ciclos_completados, cpr.recompensa_disponivel, cpr.observacao_status
        FROM cliente_progresso_regras cpr
        JOIN fidelidade_regras r ON r.id = cpr.regra_id
        WHERE cpr.cliente_id = {$cid}
        ORDER BY r.prioridade, r.id
    ")->fetchAll(PDO::FETCH_ASSOC);
    $docsC = $pdo->query("SELECT id, modelo, serie, numero_nota, status, valor_total, data_emissao FROM fiscal_documentos WHERE cliente_id = {$cid} ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    $vendasDet = $pdo->query("SELECT id, instituicao_id, data_venda, valor_total, desconto_promocao, desconto_fidelidade, cashback_gerado, cashback_utilizado, pontos_gerados, forma_pagamento FROM vendas WHERE cliente_id = {$cid} ORDER BY data_venda ASC")->fetchAll(PDO::FETCH_ASSOC);

    echo "\n--------------------------------------------------------------------------\n";
    echo " {$label} (ID: {$cid}) | CPF: {$cli['cpf']} | Tel: {$cli['telefone']} | Nasc: {$cli['data_nascimento']}\n";
    echo " Tier: {$fid['tier_atual']} | Selos: {$fid['selos_atuais']}/10 | Pontos Carteira: {$fid['pontos_acumulados']} (Soma Vendas: {$sumV['soma_pts']})\n";
    echo " Gasto Historico: R$ {$fid['total_gasto_historico']} (Soma Vendas: R$ {$sumV['soma_liquido']})\n";
    echo " Cashback Saldo: R$ {$fid['saldo_cashback']} (Gerado: R$ {$sumV['soma_cb_ger']} - Usado: R$ {$sumV['soma_cb_uso']})\n";
    echo " Descontos: Promo R$ {$sumV['soma_promo']} | Fidelidade R$ {$sumV['soma_fid']} | Docs Fiscais: " . count($docsC) . "\n";

    $okPts   = ((int)$fid['pontos_acumulados'] === (int)$sumV['soma_pts']);
    $okGasto = (abs((float)$fid['total_gasto_historico'] - (float)$sumV['soma_liquido']) < 0.01);
    $okCb    = (abs((float)$fid['saldo_cashback'] - ((float)$sumV['soma_cb_ger'] - (float)$sumV['soma_cb_uso'])) < 0.01);
    echo " CONFERENCIA EXATA -> Pontos: " . ($okPts ? 'OK' : 'DIVERGENTE')
       . " | Gasto: " . ($okGasto ? 'OK' : 'DIVERGENTE')
       . " | Cashback: " . ($okCb ? 'OK' : 'DIVERGENTE') . "\n";

    echo " Compras (" . count($vendasDet) . "):\n";
    foreach ($vendasDet as $idx => $vd) {
        echo sprintf(
            "   #%02d Venda #%d [%s | Loja %d] Liquido: R$ %7.2f | Promo: -%5.2f | Fid: -%5.2f | CB+: %5.2f | CB-: %5.2f | +%d pts\n",
            $idx + 1, $vd['id'], $vd['data_venda'], $vd['instituicao_id'],
            $vd['valor_total'], $vd['desconto_promocao'], $vd['desconto_fidelidade'],
            $vd['cashback_gerado'], $vd['cashback_utilizado'], $vd['pontos_gerados']
        );
    }

    echo " Regras Modulares:\n";
    foreach ($regrasC as $rc) {
        echo "   - [{$rc['id']}] {$rc['nome_regra']}: {$rc['progresso_atual']}/{$rc['condicao_valor']} | Ciclos: {$rc['ciclos_completados']} | Pronta: {$rc['recompensa_disponivel']} ({$rc['observacao_status']})\n";
    }

    echo " Esteira Nutricional:\n";
    foreach ($opsC as $op) {
        $diasD = (int)calcularDiasRacao($op['peso_kg'], $op['fator_manutencao'], $op['energia_metabolizavel_kg'], $op['tamanho_embalagem_kg']);
        $dtFim = date('Y-m-d', strtotime($op['data_compra'] . " +{$diasD} days"));
        $diffD = (int)(new DateTime('2026-12-02'))->diff(new DateTime($dtFim))->format('%r%a');
        echo "   - Pet {$op['pet_nome']} ({$op['peso_kg']}kg, f={$op['fator_manutencao']}) | {$op['produto_nome']} | Compra: {$op['data_compra']} | Dur: {$diasD}d | Fim: {$dtFim} (Restam: {$diffD}d) | Status: {$op['status']}\n";
    }
}

$duracao = round(microtime(true) - $tInicio, 2);
echo "\n==========================================================================\n";
echo " CONCLUIDO COM SUCESSO EM {$duracao}s!\n";
echo "==========================================================================\n";
