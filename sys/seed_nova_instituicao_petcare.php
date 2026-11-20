<?php
/**
 * ============================================================================
 * SEEDER ENTERPRISE COMPLETO — REDE PETCARE PRIME (4 UNIDADES)
 * ============================================================================
 * Cria uma nova rede multi-unidade ("Rede PetCare Prime — Hospital Veterinário & Mega Pet")
 * com 4 unidades (Matriz Batel, Filial Água Verde, Filial Ecoville e Filial Pinheiros/SP)
 * e popula 100% dos módulos do PetCRM:
 *  - Equipe completa (Gerente Geral, Gerentes de Filial, Veterinários, Tosadores, Atendentes e Contador)
 *  - Catálogo de Produtos (Rações, Medicamentos, Vacinas, Acessórios, Higiene) e Serviços
 *  - 1.600 Clientes + 2.200 Pets com dados nutricionais e fiscais válidos (CPF/CNPJ Módulo-11)
 *  - 2.400 Vendas e 4.800+ Itens (Outubro e Novembro/2026) em todas as unidades
 *  - CRM Completo: Fidelização, Regras Modulares, Promoções Relâmpago, Pontuação por Atividades,
 *    Timeline de Compras, Carteiras VIP e Esteira Preditiva de Reposição Nutricional
 *  - Agenda Clínica & Estética (passados, hoje e próximos dias)
 *  - Transferências de Estoque entre Unidades (com alçada superior) e Tarefas do Estoque
 *  - Módulo Fiscal Completo (NFC-e, NFS-e, Fila de Pendências, Monitor DFe, Contas a Pagar e Auditoria SHA-256)
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');
set_time_limit(300);

require_once __DIR__ . '/conexao.php';
require_once __DIR__ . '/includes/motor_fiscal.php';
require_once __DIR__ . '/includes/motor_fidelidade.php';
require_once __DIR__ . '/includes/motor_financeiro_bi.php';
require_once __DIR__ . '/includes/motor_nutricional.php';

echo "======================================================================\n";
echo " INICIANDO SEED DA NOVA INSTITUICAO MULTI-UNIDADE: REDE PETCARE PRIME\n";
echo "======================================================================\n";

fiscalGarantirSchemaInicializado($pdo);

// Helper para gerar CPF válido (Módulo-11) determinístico
function gerarCpfValidoSeed(int $seed): string {
    $n = sprintf('%09d', ($seed * 7919 + 135791) % 999999999);
    if (preg_match('/^(\d)\1{8}$/', $n)) {
        $n = '529982247';
    }
    $d1 = 0;
    for ($i = 0, $peso = 10; $i < 9; $i++, $peso--) {
        $d1 += ((int)$n[$i]) * $peso;
    }
    $r1 = $d1 % 11;
    $dv1 = ($r1 < 2) ? 0 : (11 - $r1);

    $d2 = 0;
    $n10 = $n . $dv1;
    for ($i = 0, $peso = 11; $i < 10; $i++, $peso--) {
        $d2 += ((int)$n10[$i]) * $peso;
    }
    $r2 = $d2 % 11;
    $dv2 = ($r2 < 2) ? 0 : (11 - $r2);

    return substr($n, 0, 3) . '.' . substr($n, 3, 3) . '.' . substr($n, 6, 3) . '-' . $dv1 . $dv2;
}

// Helper para gerar CNPJ válido (Módulo-11) a partir de 12 dígitos base
function formatarCnpjValidoSeed(string $base12): string {
    $b = preg_replace('/\D/', '', $base12);
    $b = str_pad(substr($b, 0, 12), 12, '0', STR_PAD_LEFT);
    $pesos1 = [5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2];
    $soma = 0;
    for ($i = 0; $i < 12; $i++) {
        $soma += ((int)$b[$i]) * $pesos1[$i];
    }
    $r = $soma % 11;
    $dv1 = ($r < 2) ? 0 : (11 - $r);

    $b13 = $b . $dv1;
    $pesos2 = [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2];
    $soma2 = 0;
    for ($i = 0; $i < 13; $i++) {
        $soma2 += ((int)$b13[$i]) * $pesos2[$i];
    }
    $r2 = $soma2 % 11;
    $dv2 = ($r2 < 2) ? 0 : (11 - $r2);

    $c = $b13 . $dv2;
    return substr($c, 0, 2) . '.' . substr($c, 2, 3) . '.' . substr($c, 5, 3) . '/' . substr($c, 8, 4) . '-' . substr($c, 12, 2);
}

// Limpa eventual execução anterior da Rede PetCare Prime para garantir idempotência limpa
$stRedeExist = $pdo->prepare("SELECT id FROM redes WHERE nome LIKE 'Rede PetCare Prime%' LIMIT 1");
$stRedeExist->execute();
$oldRedeId = (int)$stRedeExist->fetchColumn();
if ($oldRedeId > 0) {
    $stOldLojas = $pdo->prepare("SELECT id FROM instituicoes WHERE rede_id = ?");
    $stOldLojas->execute([$oldRedeId]);
    $oldIds = $stOldLojas->fetchAll(PDO::FETCH_COLUMN);
    if (!empty($oldIds)) {
        $inOld = implode(',', array_map('intval', $oldIds));
        $oldVendaIds = $pdo->query("SELECT id FROM vendas WHERE instituicao_id IN ($inOld)")->fetchAll(PDO::FETCH_COLUMN);
        if (!empty($oldVendaIds)) {
            $inOldV = implode(',', array_map('intval', $oldVendaIds));
            $pdo->exec("DELETE FROM venda_itens WHERE venda_id IN ($inOldV)");
        }
        $oldTransfIds = $pdo->query("SELECT id FROM transferencias_estoque WHERE rede_id = {$oldRedeId}")->fetchAll(PDO::FETCH_COLUMN);
        if (!empty($oldTransfIds)) {
            $inOldT = implode(',', array_map('intval', $oldTransfIds));
            $pdo->exec("DELETE FROM transferencias_auditoria WHERE transferencia_id IN ($inOldT)");
        }
        foreach ([
            'transferencias_estoque', 'tarefas_estoque', 'fiscal_auditoria', 'fiscal_contas_pagar',
            'fiscal_dfe_entradas', 'fiscal_documento_itens', 'fiscal_documentos', 'fiscal_matriz_regras',
            'fiscal_config', 'promocao_usos', 'promocoes', 'fidelidade_transacoes', 'cliente_progresso_regras',
            'cliente_fidelidade', 'fidelidade_regras', 'fidelidade_config', 'oportunidades_venda',
            'agendamentos', 'vendas', 'pets', 'clientes', 'servicos', 'produtos', 'usuario_unidades', 'usuarios'
        ] as $tblLimpar) {
            if ($tblLimpar === 'transferencias_estoque') {
                $pdo->exec("DELETE FROM transferencias_estoque WHERE rede_id = {$oldRedeId}");
            } else {
                $pdo->exec("DELETE FROM {$tblLimpar} WHERE instituicao_id IN ($inOld)");
            }
        }
        $pdo->exec("DELETE FROM instituicoes WHERE id IN ($inOld)");
    }
    $pdo->exec("DELETE FROM redes WHERE id = {$oldRedeId}");
}
$pdo->exec("DELETE FROM usuarios WHERE email LIKE '%@petcare.com.br'");

// ----------------------------------------------------------------------------
// 1. CRIA A REDE MULTI-UNIDADE: REDE PETCARE PRIME
// ----------------------------------------------------------------------------
$pdo->prepare("INSERT INTO redes (nome, compartilhar_clientes, compartilhar_fidelidade, ativo, data_criacao, limite_alcada_loja, exige_aprovacao_medicamentos)
               VALUES ('Rede PetCare Prime — Hospital Veterinário & Mega Pet', 1, 1, 1, NOW(), 1800.00, 1)")
    ->execute();
$redeId = (int)$pdo->lastInsertId();
echo "[+] Rede criada: Rede PetCare Prime (ID #{$redeId})\n";

// ----------------------------------------------------------------------------
// 2. CRIA AS 4 UNIDADES DA REDE (CURITIBA MATRIZ + 2 FILIAIS PR + 1 FILIAL SP)
// ----------------------------------------------------------------------------
$modulosFull = json_encode([
    'agenda'       => true,
    'clientes'     => true,
    'financeiro'   => true,
    'estoque'      => true,
    'crm_vendas'   => true,
    'relatorios'   => true,
    'equipe'       => true,
    'clinica'      => true,
    'internamento' => true,
    'fiscal'       => true,
], JSON_UNESCAPED_UNICODE);

$unidadesConfig = [
    'batel' => [
        'nome_fantasia' => 'PetCare Prime Hospital & Mega Store - Batel',
        'nome_unidade'  => 'Unidade Batel (Matriz)',
        'cnpj'          => formatarCnpjValidoSeed('341289050001'),
        'cidade'        => 'Curitiba',
        'uf'            => 'PR',
        'ibge'          => '4106902',
        'matriz'        => 1,
        'api_token'     => 'petcrm_live_petcare_batel_m01',
        'fator_escala'  => 1.00,
    ],
    'aguaverde' => [
        'nome_fantasia' => 'PetCare Prime Clínica & Estética - Água Verde',
        'nome_unidade'  => 'Unidade Água Verde (Filial)',
        'cnpj'          => formatarCnpjValidoSeed('341289050002'),
        'cidade'        => 'Curitiba',
        'uf'            => 'PR',
        'ibge'          => '4106902',
        'matriz'        => 0,
        'api_token'     => 'petcrm_live_petcare_aguaverde_f02',
        'fator_escala'  => 0.78,
    ],
    'ecoville' => [
        'nome_fantasia' => 'PetCare Prime Boutique & Spa Pet - Ecoville',
        'nome_unidade'  => 'Unidade Ecoville (Filial)',
        'cnpj'          => formatarCnpjValidoSeed('341289050003'),
        'cidade'        => 'Curitiba',
        'uf'            => 'PR',
        'ibge'          => '4106902',
        'matriz'        => 0,
        'api_token'     => 'petcrm_live_petcare_ecoville_f03',
        'fator_escala'  => 0.65,
    ],
    'pinheiros' => [
        'nome_fantasia' => 'PetCare Prime Centro Veterinário - Pinheiros',
        'nome_unidade'  => 'Unidade Pinheiros (Filial SP)',
        'cnpj'          => formatarCnpjValidoSeed('341289050004'),
        'cidade'        => 'São Paulo',
        'uf'            => 'SP',
        'ibge'          => '3550308',
        'matriz'        => 0,
        'api_token'     => 'petcrm_live_petcare_pinheiros_f04',
        'fator_escala'  => 0.85,
    ],
];

$stInsUn = $pdo->prepare("INSERT INTO instituicoes
    (nome_fantasia, cnpj, plano, api_token, modulos_contratados, ativo, data_criacao, rede_id, nome_unidade, cidade, uf, matriz)
    VALUES (?, ?, 'Enterprise', ?, ?, 1, NOW(), ?, ?, ?, ?, ?)");

$lojasIds = [];
foreach ($unidadesConfig as $slug => &$uCfg) {
    $stInsUn->execute([
        $uCfg['nome_fantasia'],
        $uCfg['cnpj'],
        $uCfg['api_token'],
        $modulosFull,
        $redeId,
        $uCfg['nome_unidade'],
        $uCfg['cidade'],
        $uCfg['uf'],
        $uCfg['matriz'],
    ]);
    $uCfg['id'] = (int)$pdo->lastInsertId();
    $lojasIds[$slug] = $uCfg['id'];
    echo "  [+] Unidade criada: {$uCfg['nome_unidade']} (ID #{$uCfg['id']} | CNPJ {$uCfg['cnpj']})\n";
}
unset($uCfg);

$idMatriz = $lojasIds['batel'];
$todasLojasIds = array_values($lojasIds);

// ----------------------------------------------------------------------------
// 3. CRIA EQUIPE COMPLETA DE FUNCIONÁRIOS E GESTORES (SENHA PADRÃO: 123456)
// ----------------------------------------------------------------------------
$senhaHashPadrao = password_hash('123456', PASSWORD_DEFAULT);
$permGerente  = json_encode(['agenda'=>true,'clientes'=>true,'financeiro'=>true,'estoque'=>true,'crm_vendas'=>true,'relatorios'=>true,'equipe'=>true,'clinica'=>true,'fiscal'=>true]);
$permVet      = json_encode(['agenda'=>true,'clientes'=>true,'clinica'=>true,'crm_vendas'=>true,'estoque'=>true]);
$permTosador  = json_encode(['agenda'=>true,'clientes'=>true,'estoque'=>true]);
$permAtend    = json_encode(['agenda'=>true,'clientes'=>true,'financeiro'=>true,'estoque'=>true,'crm_vendas'=>true]);
$permContador = json_encode(['fiscal'=>true,'relatorios'=>true]);

$equipeSeed = [
    // Gestores
    ['loja' => 'batel',     'nome' => 'Dr. Henrique Monteiro',                     'email' => 'gerente@petcare.com.br',           'cargo' => 'Gerente',     'rede' => 1, 'perm' => $permGerente],
    ['loja' => 'aguaverde', 'nome' => 'Dra. Patrícia Cordeiro',                    'email' => 'aguaverde@petcare.com.br',         'cargo' => 'Gerente',     'rede' => 1, 'perm' => $permGerente],
    ['loja' => 'ecoville',  'nome' => 'Ricardo Albuquerque',                       'email' => 'ecoville@petcare.com.br',          'cargo' => 'Gerente',     'rede' => 1, 'perm' => $permGerente],
    ['loja' => 'pinheiros', 'nome' => 'Mariana Tavares',                           'email' => 'pinheiros@petcare.com.br',         'cargo' => 'Gerente',     'rede' => 1, 'perm' => $permGerente],
    // Veterinários
    ['loja' => 'batel',     'nome' => 'Dra. Sofia Peixoto (CRMV-PR 14.220)',       'email' => 'vet.sofia@petcare.com.br',         'cargo' => 'Veterinário', 'rede' => 1, 'perm' => $permVet],
    ['loja' => 'batel',     'nome' => 'Dr. Eduardo Bittencourt (CRMV-PR 11.904)',  'email' => 'vet.eduardo@petcare.com.br',       'cargo' => 'Veterinário', 'rede' => 0, 'perm' => $permVet],
    ['loja' => 'aguaverde', 'nome' => 'Dr. Leonardo Barros (CRMV-PR 15.890)',      'email' => 'vet.leonardo@petcare.com.br',      'cargo' => 'Veterinário', 'rede' => 0, 'perm' => $permVet],
    ['loja' => 'ecoville',  'nome' => 'Dra. Helena Vasconcelos (CRMV-PR 16.410)',  'email' => 'vet.helena@petcare.com.br',        'cargo' => 'Veterinário', 'rede' => 0, 'perm' => $permVet],
    ['loja' => 'pinheiros', 'nome' => 'Dr. Gabriel Nogueira (CRMV-SP 51.300)',     'email' => 'vet.gabriel@petcare.com.br',       'cargo' => 'Veterinário', 'rede' => 0, 'perm' => $permVet],
    // Tosadores / Estética
    ['loja' => 'batel',     'nome' => 'Rafael Costa (Master Groomer)',             'email' => 'tosador.rafael@petcare.com.br',    'cargo' => 'Tosador',     'rede' => 0, 'perm' => $permTosador],
    ['loja' => 'aguaverde', 'nome' => 'Bruna Siqueira (Estética & Spa)',           'email' => 'tosadora.bruna@petcare.com.br',    'cargo' => 'Tosador',     'rede' => 0, 'perm' => $permTosador],
    ['loja' => 'ecoville',  'nome' => 'Thiago Moraes (Groomer Senior)',            'email' => 'tosador.thiago@petcare.com.br',    'cargo' => 'Tosador',     'rede' => 0, 'perm' => $permTosador],
    ['loja' => 'pinheiros', 'nome' => 'Camila Rocha (Estética Pet)',               'email' => 'tosadora.camila@petcare.com.br',   'cargo' => 'Tosador',     'rede' => 0, 'perm' => $permTosador],
    // Atendentes / Caixa PDV
    ['loja' => 'batel',     'nome' => 'Amanda Ribeiro',                            'email' => 'atendente.amanda@petcare.com.br',  'cargo' => 'Atendente',   'rede' => 0, 'perm' => $permAtend],
    ['loja' => 'batel',     'nome' => 'Gustavo Teixeira',                          'email' => 'atendente.gustavo@petcare.com.br', 'cargo' => 'Atendente',   'rede' => 0, 'perm' => $permAtend],
    ['loja' => 'aguaverde', 'nome' => 'Felipe Martins',                            'email' => 'atendente.felipe@petcare.com.br',  'cargo' => 'Atendente',   'rede' => 0, 'perm' => $permAtend],
    ['loja' => 'ecoville',  'nome' => 'Larissa Gomes',                             'email' => 'atendente.larissa@petcare.com.br', 'cargo' => 'Atendente',   'rede' => 0, 'perm' => $permAtend],
    ['loja' => 'pinheiros', 'nome' => 'Lucas Fernandes',                           'email' => 'atendente.lucas@petcare.com.br',   'cargo' => 'Atendente',   'rede' => 0, 'perm' => $permAtend],
    // Contador Externo RBAC
    ['loja' => 'batel',     'nome' => 'Dr. Marcelo Contabilidade Fiscal (CRC-PR)', 'email' => 'contador@petcare.com.br',          'cargo' => 'Contador',    'rede' => 1, 'perm' => $permContador],
];

$stInsUser = $pdo->prepare("INSERT INTO usuarios (instituicao_id, nome, email, senha_hash, cargo, permissoes, precisa_mudar_senha, ativo, data_criacao, acesso_rede)
                            VALUES (?, ?, ?, ?, ?, ?, 0, 1, NOW(), ?)");
$stInsVinculo = $pdo->prepare("INSERT IGNORE INTO usuario_unidades (usuario_id, instituicao_id, data_vinculo) VALUES (?, ?, NOW())");

$usuariosPorLoja = [];
$gestoresPorSlug = [];
foreach ($equipeSeed as $u) {
    $idL = $lojasIds[$u['loja']];
    $stInsUser->execute([$idL, $u['nome'], $u['email'], $senhaHashPadrao, $u['cargo'], $u['perm'], $u['rede']]);
    $uid = (int)$pdo->lastInsertId();
    $u['id'] = $uid;
    $usuariosPorLoja[$idL][] = $u;

    if ($u['rede'] === 1) {
        foreach ($todasLojasIds as $idUnVinc) {
            $stInsVinculo->execute([$uid, $idUnVinc]);
        }
    } else {
        $stInsVinculo->execute([$uid, $idL]);
    }

    if ($u['cargo'] === 'Gerente' && !isset($gestoresPorSlug[$u['loja']])) {
        $gestoresPorSlug[$u['loja']] = $uid;
    }
}

// Vincula Gestor Titular e Substituto em cada unidade (incluindo 1 filial com substituto em férias ativo!)
$pdo->prepare("UPDATE instituicoes SET gestor_id = ?, substituto_id = ? WHERE id = ?")
    ->execute([$gestoresPorSlug['batel'], $gestoresPorSlug['aguaverde'], $lojasIds['batel']]);
$pdo->prepare("UPDATE instituicoes SET gestor_id = ?, substituto_id = ? WHERE id = ?")
    ->execute([$gestoresPorSlug['aguaverde'], $gestoresPorSlug['batel'], $lojasIds['aguaverde']]);
$pdo->prepare("UPDATE instituicoes SET gestor_id = ?, substituto_id = ?, ausente_inicio = CURDATE(), ausente_fim = DATE_ADD(CURDATE(), INTERVAL 10 DAY) WHERE id = ?")
    ->execute([$gestoresPorSlug['ecoville'], $gestoresPorSlug['batel'], $lojasIds['ecoville']]);
$pdo->prepare("UPDATE instituicoes SET gestor_id = ?, substituto_id = ? WHERE id = ?")
    ->execute([$gestoresPorSlug['pinheiros'], $gestoresPorSlug['batel'], $lojasIds['pinheiros']]);

echo "[+] Equipe criada: " . count($equipeSeed) . " colaboradores e gestores (senha padrao: 123456)\n";

// ----------------------------------------------------------------------------
// 4. CATÁLOGO DE PRODUTOS E SERVIÇOS EM TODAS AS 4 UNIDADES
// ----------------------------------------------------------------------------
$catalogoProdutosBase = [
    // Rações Super Premium (com dados nutricionais para o CRM Preditivo)
    ['nome' => 'Ração Royal Canin Medium Adult 15kg',               'marca' => 'Royal Canin', 'cat' => 'Ração',              'custo' => 210.00, 'venda' => 339.90, 'est' => 48, 'kg' => 15.0, 'kcal' => 3850, 'ean' => '7896181210111', 'ncm' => '23091000', 'cfop' => '5102', 'csosn' => '102', 'pis' => '06', 'un_c' => 'FD', 'fat' => 12, 'dias_val' => 240],
    ['nome' => 'Ração Royal Canin Golden Retriever Adult 12kg',     'marca' => 'Royal Canin', 'cat' => 'Ração',              'custo' => 198.00, 'venda' => 319.90, 'est' => 42, 'kg' => 12.0, 'kcal' => 3900, 'ean' => '7896181210227', 'ncm' => '23091000', 'cfop' => '5102', 'csosn' => '102', 'pis' => '06', 'un_c' => 'FD', 'fat' => 12, 'dias_val' => 210],
    ['nome' => 'Ração Premier Fórmula Cães Adultos Raças Grandes 15kg','marca'=> 'Premier Pet','cat' => 'Ração',              'custo' => 165.00, 'venda' => 269.90, 'est' => 55, 'kg' => 15.0, 'kcal' => 3950, 'ean' => '7897348201118', 'ncm' => '23091000', 'cfop' => '5102', 'csosn' => '102', 'pis' => '06', 'un_c' => 'FD', 'fat' => 12, 'dias_val' => 190],
    ['nome' => 'Ração N&D Prime Cão Adulto Mini Frango & Romã 10,1kg','marca'=> 'Farmina N&D','cat' => 'Ração',              'custo' => 230.00, 'venda' => 369.90, 'est' => 36, 'kg' => 10.1, 'kcal' => 4120, 'ean' => '7898945110045', 'ncm' => '23091000', 'cfop' => '5102', 'csosn' => '102', 'pis' => '06', 'un_c' => 'FD', 'fat' => 10, 'dias_val' => 220],
    ['nome' => 'Ração Biofresh Cães Adultos Raças Pequenas 10,1kg', 'marca' => 'Biofresh',    'cat' => 'Ração',              'custo' => 185.00, 'venda' => 294.90, 'est' => 38, 'kg' => 10.1, 'kcal' => 4010, 'ean' => '7896015502014', 'ncm' => '23091000', 'cfop' => '5102', 'csosn' => '102', 'pis' => '06', 'un_c' => 'FD', 'fat' => 10, 'dias_val' => 200],
    ['nome' => 'Ração Royal Canin Feline Sterilised Gatos Castrados 7,5kg','marca'=>'Royal Canin','cat'=>'Ração',            'custo' => 172.00, 'venda' => 279.90, 'est' => 44, 'kg' => 7.5,  'kcal' => 3780, 'ean' => '7896181210883', 'ncm' => '23091000', 'cfop' => '5102', 'csosn' => '102', 'pis' => '06', 'un_c' => 'FD', 'fat' => 12, 'dias_val' => 230],
    ['nome' => 'Ração N&D Prime Gatos Castrados Salmão 7,5kg',      'marca' => 'Farmina N&D', 'cat' => 'Ração',              'custo' => 205.00, 'venda' => 329.90, 'est' => 30, 'kg' => 7.5,  'kcal' => 3980, 'ean' => '7898945110991', 'ncm' => '23091000', 'cfop' => '5102', 'csosn' => '102', 'pis' => '06', 'un_c' => 'FD', 'fat' => 10, 'dias_val' => 180],
    // Farmácia & Medicamentos Veterinários (ST / Monofásico)
    ['nome' => 'Bravecto Antipulgas e Carrapatos Cães 10 a 20kg',   'marca' => 'MSD Saúde',   'cat' => 'Medicamento',        'custo' => 145.00, 'venda' => 239.90, 'est' => 60, 'kg' => null, 'kcal' => null, 'ean' => '7891142200159', 'ncm' => '30049099', 'cfop' => '5405', 'csosn' => '500', 'pis' => '04', 'un_c' => 'CX', 'fat' => 12, 'dias_val' => 360],
    ['nome' => 'Simparic 20 a 40kg Antipulgas (Caixa 3 Comprimidos)','marca'=> 'Zoetis',      'cat' => 'Medicamento',        'custo' => 168.00, 'venda' => 269.90, 'est' => 52, 'kg' => null, 'kcal' => null, 'ean' => '7898049711023', 'ncm' => '30049099', 'cfop' => '5405', 'csosn' => '500', 'pis' => '04', 'un_c' => 'CX', 'fat' => 12, 'dias_val' => 340],
    ['nome' => 'Apoquel 16mg Dermatológico Anti-Alérgico (20 Comp.)','marca'=> 'Zoetis',      'cat' => 'Medicamento',        'custo' => 195.00, 'venda' => 315.00, 'est' => 45, 'kg' => null, 'kcal' => null, 'ean' => '7898049712501', 'ncm' => '30049099', 'cfop' => '5405', 'csosn' => '500', 'pis' => '04', 'un_c' => 'CX', 'fat' => 10, 'dias_val' => 300],
    ['nome' => 'NexGard Spectra Antiparasitário Cães 7,6 a 15kg',   'marca' => 'Boehringer',  'cat' => 'Medicamento',        'custo' => 72.00,  'venda' => 119.90, 'est' => 70, 'kg' => null, 'kcal' => null, 'ean' => '7898317700442', 'ncm' => '30049099', 'cfop' => '5405', 'csosn' => '500', 'pis' => '04', 'un_c' => 'CX', 'fat' => 24, 'dias_val' => 14], // Alerta validade próxima!
    ['nome' => 'Revolution 6% Antiparasitário Gatos 2,6 a 7,5kg',   'marca' => 'Zoetis',      'cat' => 'Medicamento',        'custo' => 64.00,  'venda' => 108.90, 'est' => 4,  'kg' => null, 'kcal' => null, 'ean' => '7898049713119', 'ncm' => '30049099', 'cfop' => '5405', 'csosn' => '500', 'pis' => '04', 'un_c' => 'CX', 'fat' => 12, 'dias_val' => 280], // Alerta estoque baixo!
    // Vacinas
    ['nome' => 'Dose Vacina V10 Importada Vanguard Plus',           'marca' => 'Zoetis',      'cat' => 'Vacina',             'custo' => 38.00,  'venda' => 95.00,  'est' => 85, 'kg' => null, 'kcal' => null, 'ean' => '7898049719005', 'ncm' => '30023090', 'cfop' => '5102', 'csosn' => '102', 'pis' => '06', 'un_c' => 'CX', 'fat' => 25, 'dias_val' => 180],
    ['nome' => 'Dose Vacina Antirrábica Importada Defensor',        'marca' => 'Zoetis',      'cat' => 'Vacina',             'custo' => 28.00,  'venda' => 75.00,  'est' => 90, 'kg' => null, 'kcal' => null, 'ean' => '7898049719012', 'ncm' => '30023090', 'cfop' => '5102', 'csosn' => '102', 'pis' => '06', 'un_c' => 'CX', 'fat' => 25, 'dias_val' => 210],
    // Acessórios & Higiene
    ['nome' => 'Peitoral Zee.Dog AirMesh Ajustável Ergonomic',      'marca' => 'Zee.Dog',     'cat' => 'Acessórios',         'custo' => 88.00,  'venda' => 159.90, 'est' => 35, 'kg' => null, 'kcal' => null, 'ean' => '7898591220144', 'ncm' => '42010090', 'cfop' => '5102', 'csosn' => '102', 'pis' => '01', 'un_c' => 'CX', 'fat' => 6,  'dias_val' => 900],
    ['nome' => 'Cama Nuvem Ortopédica Impermeável Grande',          'marca' => 'PetCare Home','cat' => 'Acessórios',         'custo' => 135.00, 'venda' => 249.90, 'est' => 22, 'kg' => null, 'kcal' => null, 'ean' => '7898591220892', 'ncm' => '94049000', 'cfop' => '5102', 'csosn' => '102', 'pis' => '01', 'un_c' => 'UN', 'fat' => 1,  'dias_val' => 900],
    ['nome' => 'Shampoo Hydra Groomers Hidratação Profunda 1L',     'marca' => 'Pet Society', 'cat' => 'Higiene & Estética', 'custo' => 54.00,  'venda' => 98.90,  'est' => 40, 'kg' => null, 'kcal' => null, 'ean' => '7898409110335', 'ncm' => '33051000', 'cfop' => '5405', 'csosn' => '500', 'pis' => '04', 'un_c' => 'CX', 'fat' => 12, 'dias_val' => 540],
    ['nome' => 'Areia Higiênica Biodegradável Viva Verde 4kg',      'marca' => 'Viva Verde',  'cat' => 'Higiene & Estética', 'custo' => 34.00,  'venda' => 64.90,  'est' => 65, 'kg' => null, 'kcal' => null, 'ean' => '7898611440028', 'ncm' => '25081000', 'cfop' => '5102', 'csosn' => '102', 'pis' => '01', 'un_c' => 'FD', 'fat' => 6,  'dias_val' => 720],
];

$catalogoServicosBase = [
    ['nome' => 'Consulta Veterinária Clínica Geral',                'preco' => 160.00, 'min' => 40, 'lc116' => '05.01', 'iss' => 2.00],
    ['nome' => 'Consulta Especializada — Dermatologia & Alergia',   'preco' => 230.00, 'min' => 50, 'lc116' => '05.01', 'iss' => 2.00],
    ['nome' => 'Check-up Preventivo Sênior (Hemograma + Ultrassom)','preco' => 340.00, 'min' => 60, 'lc116' => '05.01', 'iss' => 2.00],
    ['nome' => 'Protocolo Vacinação Anual + Avaliação Clínica',     'preco' => 145.00, 'min' => 30, 'lc116' => '05.01', 'iss' => 2.00],
    ['nome' => 'Banho Completo & Hidratação Ozonioterapia (Porte P)','preco'=> 75.00,  'min' => 60, 'lc116' => '05.08', 'iss' => 3.00],
    ['nome' => 'Banho Completo & Hidratação Ozonioterapia (Porte M/G)','preco'=>115.00,'min' => 90, 'lc116' => '05.08', 'iss' => 3.00],
    ['nome' => 'Tosa da Raça na Tesoura + Banho Terapêutico',       'preco' => 155.00, 'min' => 90, 'lc116' => '05.08', 'iss' => 3.00],
    ['nome' => 'Day Spa Relax & Desembolo Profundo Hydra',          'preco' => 170.00, 'min' => 90, 'lc116' => '05.08', 'iss' => 3.00],
];

$stInsProd = $pdo->prepare("INSERT INTO produtos
    (instituicao_id, nome_produto, marca, descricao, codigo_barras, preco_custo, preco_venda, quantidade_estoque, unidade, unidade_compra, fator_conversao_entrada, tamanho_embalagem_kg, energia_metabolizavel_kg, fornecedor, data_chegada, data_fabricacao, data_validade, categoria, ncm, cfop_padrao, csosn_cst, cst_pis_cofins)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'UN', ?, ?, ?, ?, ?, CURDATE(), DATE_SUB(CURDATE(), INTERVAL 60 DAY), DATE_ADD(CURDATE(), INTERVAL ? DAY), ?, ?, ?, ?, ?)");

$stInsServ = $pdo->prepare("INSERT INTO servicos
    (instituicao_id, nome_servico, descricao, preco_padrao, duracao_minutos_padrao, codigo_servico_lc116, codigo_tributacao_municipio, cnae_servico, aliquota_iss, retencao_iss)
    VALUES (?, ?, ?, ?, ?, ?, ?, '7500100', ?, 0)");

$produtosPorLoja = [];
$racoesPorLoja = [];
$servicosPorLoja = [];

foreach ($todasLojasIds as $idL) {
    foreach ($catalogoProdutosBase as $idxP => $pb) {
        $stInsProd->execute([
            $idL,
            $pb['nome'],
            $pb['marca'],
            "Item do catálogo oficial PetCare Prime ({$pb['cat']})",
            $pb['ean'],
            $pb['custo'],
            $pb['venda'],
            $pb['est'],
            $pb['un_c'],
            $pb['fat'],
            $pb['kg'],
            $pb['kcal'],
            $pb['marca'] . ' Distribuidora Oficial',
            $pb['dias_val'],
            $pb['cat'],
            $pb['ncm'],
            $pb['cfop'],
            $pb['csosn'],
            $pb['pis'],
        ]);
        $pid = (int)$pdo->lastInsertId();
        $rowP = array_merge($pb, ['id' => $pid]);
        $produtosPorLoja[$idL][] = $rowP;
        if ($pb['cat'] === 'Ração') {
            $racoesPorLoja[$idL][] = $rowP;
        }
    }

    foreach ($catalogoServicosBase as $sb) {
        $stInsServ->execute([
            $idL,
            $sb['nome'],
            "Serviço especializado PetCare Prime",
            $sb['preco'],
            $sb['min'],
            $sb['lc116'],
            str_replace('.', '', $sb['lc116']) . '01',
            $sb['iss'],
        ]);
        $sid = (int)$pdo->lastInsertId();
        $servicosPorLoja[$idL][] = array_merge($sb, ['id' => $sid]);
    }
}
echo "[+] Catalogo criado: " . (count($catalogoProdutosBase) * count($todasLojasIds)) . " produtos e " . (count($catalogoServicosBase) * count($todasLojasIds)) . " servicos nas 4 unidades\n";

// ----------------------------------------------------------------------------
// 5. CONFIGURAÇÃO DE FIDELIDADE, PONTUAÇÃO POR ATIVIDADES, REGRAS MODULARES & PROMOÇÕES
// ----------------------------------------------------------------------------
$tiersJson = json_encode([
    ['nome' => 'Bronze',   'meta' => 0],
    ['nome' => 'Prata',    'meta' => 500],
    ['nome' => 'Ouro VIP', 'meta' => 1500],
], JSON_UNESCAPED_UNICODE);

$pdo->prepare("INSERT INTO fidelidade_config
    (instituicao_id, ativo, tipo_programa, compras_para_recompensa, recompensa_tipo, recompensa_valor, limite_desconto_recompensa, reais_por_ponto, cashback_percentual, validade_meses, notificar_expiracao, dias_aviso_expiracao, notificar_whatsapp, notificar_email, cor_cartao_hex, cor_cartao_secundaria, estilo_cartao, texto_cartao, tiers_config, data_atualizacao)
    VALUES (?, 1, 'hibrido', 10, 'desconto_percentual', 15.00, 75.00, 10.00, 5.00, 12, 1, 7, 1, 1, '#0d9488', '#0f2d5e', 'modern_gradient', 'PetCare Prime Club VIP', ?, NOW())")
    ->execute([$idMatriz, $tiersJson]);

// Salva a Tabela de Pontos por Atividades definida pelo Gestor
crmSalvarConfigPontuacaoAtividades($pdo, $idMatriz, [
    'ativo'                     => true,
    'reais_por_ponto'           => 10.00,
    'pts_compra_concluida'      => 15,
    'pts_primeira_compra'       => 50,
    'pts_agendamento_concluido' => 30,
    'pts_reposicao_racao'       => 40,
    'atividades_operador'       => [
        'respondeu_whatsapp'  => ['pontos' => 25, 'ativo' => true],
        'retorno_campanha'    => ['pontos' => 35, 'ativo' => true],
        'avaliou_atendimento' => ['pontos' => 30, 'ativo' => true],
        'atualizou_dados_pet' => ['pontos' => 20, 'ativo' => true],
        'indicou_tutor'       => ['pontos' => 60, 'ativo' => true],
    ],
]);

// Cria 6 Regras Modulares de Fidelidade na instituição de fidelidade da rede ($idMatriz)
$regrasModularesSeed = [
    [
        'nome'     => 'Clube do Banho & Spa Prime (A cada 5 Banhos = 50% OFF + Hidratação)',
        'desc'     => 'Acumule 5 atendimentos de estética/banho e ganhe 50% de desconto no próximo.',
        'mec'      => 'cartao_selos',
        'alvo'     => 'servicos',
        'cond_t'   => 'quantidade_compras',
        'cond_v'   => 5,
        'rec_t'    => 'desconto_percentual',
        'rec_v'    => 50.00,
        'teto'     => 85.00,
        'pol'      => 'reiniciar_apos_resgate',
        'prio'     => 1,
        'cor1'     => '#0d9488',
        'cor2'     => '#0f2d5e',
        'icone'    => 'fas fa-shower',
        'texto'    => 'Passaporte Banho & Spa Prime',
    ],
    [
        'nome'     => 'Passaporte Nutrição Super Premium (6 Sacos = R$ 90 OFF)',
        'desc'     => 'Na compra de 6 sacos de ração Super Premium, ganhe R$ 90,00 de bônus no 7º saco.',
        'mec'      => 'cartao_selos',
        'alvo'     => 'produtos',
        'cond_t'   => 'quantidade_compras',
        'cond_v'   => 6,
        'rec_t'    => 'desconto_fixo',
        'rec_v'    => 90.00,
        'teto'     => 90.00,
        'pol'      => 'reiniciar_ao_concluir',
        'prio'     => 2,
        'cor1'     => '#f59e0b',
        'cor2'     => '#78350f',
        'icone'    => 'fas fa-bone',
        'texto'    => 'Clube Nutrição Super Premium',
    ],
    [
        'nome'     => 'Cashback Farmácia & Preventivos 8% de Volta',
        'desc'     => 'Compras acima de R$ 200 recebem 8% de cashback imediato na carteira digital.',
        'mec'      => 'cashback',
        'alvo'     => 'todos',
        'cond_t'   => 'valor_minimo',
        'cond_v'   => 200.00,
        'rec_t'    => 'cashback',
        'rec_v'    => 8.00,
        'teto'     => 45.00,
        'pol'      => 'ilimitada_por_compra',
        'prio'     => 3,
        'cor1'     => '#8b5cf6',
        'cor2'     => '#3b0764',
        'icone'    => 'fas fa-wallet',
        'texto'    => 'Cashback Prime Wallet',
    ],
    [
        'nome'     => 'Mês de Aniversário Pet & Tutor VIP (15% OFF)',
        'desc'     => 'Desconto especial no mês de aniversário do tutor ou do pet cadastrado.',
        'mec'      => 'desconto_direto',
        'alvo'     => 'todos',
        'cond_t'   => 'aniversario',
        'cond_v'   => 1,
        'rec_t'    => 'desconto_percentual',
        'rec_v'    => 15.00,
        'teto'     => 60.00,
        'pol'      => 'cooldown_dias',
        'prio'     => 4,
        'cor1'     => '#ec4899',
        'cor2'     => '#831843',
        'icone'    => 'fas fa-birthday-cake',
        'texto'    => 'Aniversário VIP PetCare',
    ],
    [
        'nome'     => 'Acelerador 3x Pontos Clínica & Check-up',
        'desc'     => 'Atendimentos clínicos multiplicam os pontos acumulados por 3x.',
        'mec'      => 'pontos',
        'alvo'     => 'servicos',
        'cond_t'   => 'sem_condicao',
        'cond_v'   => 0,
        'rec_t'    => 'multiplicador_pontos',
        'rec_v'    => 3.00,
        'teto'     => 500.00,
        'pol'      => 'ilimitada_por_compra',
        'prio'     => 5,
        'cor1'     => '#3b82f6',
        'cor2'     => '#1e3a8a',
        'icone'    => 'fas fa-star',
        'texto'    => 'Acelerador 3x Pontos Prime',
    ],
];

$stInsRegra = $pdo->prepare("INSERT INTO fidelidade_regras
    (instituicao_id, nome_regra, descricao, tipo_mecanica, categoria_alvo, condicao_tipo, condicao_valor, recompensa_tipo, recompensa_valor, limite_desconto_recompensa, ativo, politica_reentrada, cooldown_dias, contagem_por_item, acumular_sobra, auto_resgatar_pdv, acumular_com_outras, prioridade, cor_hex, cor_secundaria, icone, texto_cartao, data_criacao)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, 30, 1, 1, 1, 1, ?, ?, ?, ?, ?, NOW())");

$regrasIds = [];
foreach ($regrasModularesSeed as $rm) {
    $stInsRegra->execute([
        $idMatriz, $rm['nome'], $rm['desc'], $rm['mec'], $rm['alvo'],
        $rm['cond_t'], $rm['cond_v'], $rm['rec_t'], $rm['rec_v'], $rm['teto'],
        $rm['pol'], $rm['prio'], $rm['cor1'], $rm['cor2'], $rm['icone'], $rm['texto']
    ]);
    $regrasIds[] = (int)$pdo->lastInsertId();
}

// Cria Promoções Relâmpago em cada uma das 4 unidades
$stInsPromo = $pdo->prepare("INSERT INTO promocoes
    (instituicao_id, titulo, descricao, produto_id, desconto_percentual, preco_original, preco_promocional, data_inicio, data_fim, ativo, politica_reentrada, limite_usos_cliente, cooldown_dias, limite_usos_global, usos_globais_atuais, aplicar_automatico_pdv, data_criacao)
    VALUES (?, ?, ?, ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL 35 DAY), DATE_ADD(NOW(), INTERVAL 25 DAY), 1, ?, ?, ?, 500, 0, 1, NOW())");

$promosPorLoja = [];
foreach ($todasLojasIds as $idL) {
    $pLoja = $produtosPorLoja[$idL];
    $defsPromo = [
        ['tit' => 'Festival Antipulgas Bravecto 15% OFF',              'p_idx' => 7,  'pct' => 15.0, 'pol' => 'cooldown_dias', 'lim_c' => 3, 'cd' => 15],
        ['tit' => 'Quinzena Royal Canin Medium & Golden 12% OFF',      'p_idx' => 0,  'pct' => 12.0, 'pol' => 'unica_vez',     'lim_c' => 2, 'cd' => 0],
        ['tit' => 'Combo Proteção Simparic 10% OFF',                   'p_idx' => 8,  'pct' => 10.0, 'pol' => 'uma_por_dia',   'lim_c' => 4, 'cd' => 0],
        ['tit' => 'Semana Farmina N&D Super Premium 14% OFF',          'p_idx' => 3,  'pct' => 14.0, 'pol' => 'ilimitada',     'lim_c' => null, 'cd' => 0],
        ['tit' => 'Especial Dermatologia Apoquel 16mg 10% OFF',        'p_idx' => 9,  'pct' => 10.0, 'pol' => 'cooldown_dias', 'lim_c' => 3, 'cd' => 10],
    ];
    foreach ($defsPromo as $dp) {
        $prodAlvo = $pLoja[$dp['p_idx']];
        $precoOrig = (float)$prodAlvo['venda'];
        $precoPromo = round($precoOrig * (1.0 - ($dp['pct'] / 100.0)), 2);
        $stInsPromo->execute([
            $idL,
            $dp['tit'],
            "Oferta especial PetCare Prime para {$prodAlvo['nome']}",
            $prodAlvo['id'],
            $dp['pct'],
            $precoOrig,
            $precoPromo,
            $dp['pol'],
            $dp['lim_c'],
            $dp['cd'],
        ]);
        $promosPorLoja[$idL][] = [
            'id'        => (int)$pdo->lastInsertId(),
            'titulo'    => $dp['tit'],
            'produto'   => $prodAlvo,
            'pct'       => $dp['pct'],
            'preco_ori' => $precoOrig,
            'preco_pro' => $precoPromo,
            'desconto_u'=> round($precoOrig - $precoPromo, 2),
        ];
    }
}

// ----------------------------------------------------------------------------
// 6. POPULA 1.600 CLIENTES & 2.200+ PETS DISTRIBUÍDOS NAS 4 UNIDADES
// ----------------------------------------------------------------------------
$prenomes = ['Alexandre','Beatriz','Caio','Daniela','Eduardo','Fernanda','Gabriel','Helena','Igor','Juliana','Leonardo','Marcela','Natália','Otávio','Patrícia','Rafael','Sabrina','Thiago','Vanessa','Vinícius','Larissa','Gustavo','Camila','Rodrigo','Carolina','Matheus','Letícia','Bruno','Aline','Felipe','Renata','Diego'];
$sobrenomes1 = ['Albuquerque','Bittencourt','Cordeiro','Dantas','Ferreira','Guimarães','Lacerda','Machado','Medeiros','Monteiro','Nogueira','Oliveira','Peixoto','Rezende','Siqueira','Tavares','Teixeira','Vasconcelos','Vieira','Barros'];
$sobrenomes2 = ['Moreira','Cardoso','Campos','Marques','Ribeiro','Andrade','Santana','Moraes','Freitas','Borges','Carvalho','Mendes','Rocha','Lima','Costa','Serrano'];
$bairrosPr = ['Batel','Água Verde','Ecoville','Bigorrilho','Cabral','Juvevê','Mercês','Centro Cívico','Ahú','Santa Felicidade'];
$bairrosSp = ['Pinheiros','Jardins','Vila Madalena','Itaim Bibi','Moema','Perdizes','Higienópolis','Brooklin'];
$nomesPetsCaes = ['Thor','Luna','Apollo','Mel','Max','Amora','Bento','Nina','Theo','Maya','Zeus','Lola','Duke','Bella','Simba','Cacau','Zeca','Chico','Kiara','Pipoca'];
$racasCaes = [
    ['raca' => 'Golden Retriever',      'peso' => 32.5, 'porte' => 'Grande',  'fator' => 1.6],
    ['raca' => 'Shih Tzu',              'peso' => 6.2,  'porte' => 'Pequeno', 'fator' => 1.4],
    ['raca' => 'Bulldog Francês',       'peso' => 11.8, 'porte' => 'Médio',   'fator' => 1.5],
    ['raca' => 'Labrador Retriever',    'peso' => 30.0, 'porte' => 'Grande',  'fator' => 1.7],
    ['raca' => 'Spitz Alemão (Lulu)',   'peso' => 4.1,  'porte' => 'Mini',    'fator' => 1.5],
    ['raca' => 'Border Collie',         'peso' => 19.5, 'porte' => 'Médio',   'fator' => 1.8],
    ['raca' => 'Yorkshire Terrier',     'peso' => 3.5,  'porte' => 'Mini',    'fator' => 1.4],
    ['raca' => 'SRD / Porte Médio',     'peso' => 14.2, 'porte' => 'Médio',   'fator' => 1.6],
];
$nomesPetsGatos = ['Mia','Simba','Nala','Frajola','Tom','Pandora','Bóris','Olívia','Salem','Lua','Mingau','Chanel'];
$racasGatos = [
    ['raca' => 'Maine Coon',            'peso' => 6.8,  'porte' => 'Médio',   'fator' => 1.4],
    ['raca' => 'Siamês',                'peso' => 4.2,  'porte' => 'Pequeno', 'fator' => 1.3],
    ['raca' => 'Persa',                 'peso' => 4.5,  'porte' => 'Pequeno', 'fator' => 1.2],
    ['raca' => 'SRD Felino',            'peso' => 4.0,  'porte' => 'Pequeno', 'fator' => 1.3],
];

$pdo->beginTransaction();

$stInsCli = $pdo->prepare("INSERT INTO clientes
    (instituicao_id, nome_completo, cpf, tipo_pessoa, indicador_ie, telefone, data_nascimento, email, cep, logradouro, numero, bairro, cidade, estado, codigo_municipio_ibge, data_cadastro)
    VALUES (?, ?, ?, 'PF', 9, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

$stInsPet = $pdo->prepare("INSERT INTO pets
    (instituicao_id, cliente_id, nome, especie, raca, data_nascimento, peso_kg, porte, fator_manutencao, observacoes)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Paciente acompanhado pela Rede PetCare Prime')");

$clientesPorLoja = [];
$petsPorCliente = [];
$totalClientesCriados = 0;
$totalPetsCriados = 0;

$distribuicaoClientes = [
    'batel'     => 520,
    'aguaverde' => 380,
    'ecoville'  => 320,
    'pinheiros' => 380,
];

$seedCounter = 1;
foreach ($distribuicaoClientes as $slug => $qtdCliLoja) {
    $uCfg = $unidadesConfig[$slug];
    $idL = $uCfg['id'];
    $isSp = ($uCfg['uf'] === 'SP');
    $ddd = $isSp ? '11' : '41';

    for ($i = 0; $i < $qtdCliLoja; $i++, $seedCounter++) {
        $nome = $prenomes[$seedCounter % count($prenomes)]
              . ' ' . $sobrenomes1[($seedCounter * 3) % count($sobrenomes1)]
              . ' ' . $sobrenomes2[($seedCounter * 7) % count($sobrenomes2)];
        $cpf = gerarCpfValidoSeed($seedCounter + 5000);
        $tel = sprintf('(%s) 9%04d-%04d', $ddd, 8100 + ($seedCounter % 1800), 1000 + (($seedCounter * 37) % 8999));
        $mesNasc = ($seedCounter % 12) + 1;
        $diaNasc = ($seedCounter % 27) + 1;
        $anoNasc = 1968 + ($seedCounter % 35);
        $dtNasc = sprintf('%04d-%02d-%02d', $anoNasc, $mesNasc, $diaNasc);
        $emailSlug = strtolower(preg_replace('/[^a-zA-Z]/', '', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $nome) ?: 'cliente'));
        $email = substr($emailSlug, 0, 18) . $seedCounter . '@petcarecliente.com.br';
        $cep = $isSp ? sprintf('054%02d-%03d', $seedCounter % 90, $seedCounter % 900) : sprintf('804%02d-%03d', $seedCounter % 90, $seedCounter % 900);
        $bairro = $isSp ? $bairrosSp[$seedCounter % count($bairrosSp)] : $bairrosPr[$seedCounter % count($bairrosPr)];

        // Últimos 18% dos clientes cadastrados nos últimos 20 dias (para alimentar a Coorte de Aquisição & 1ª Compra!)
        if ($i >= (int)($qtdCliLoja * 0.82)) {
            $diasAtrasCad = $seedCounter % 18;
            $dtCadastro = date('Y-m-d H:i:s', strtotime("-{$diasAtrasCad} days"));
        } else {
            $diasAtrasCad = 35 + ($seedCounter % 320);
            $dtCadastro = date('Y-m-d H:i:s', strtotime("-{$diasAtrasCad} days"));
        }

        $stInsCli->execute([
            $idL,
            $nome,
            $cpf,
            $tel,
            $dtNasc,
            $email,
            $cep,
            'Av. ' . $bairro . ' Prime',
            (string)(100 + ($seedCounter % 1800)),
            $bairro,
            $uCfg['cidade'],
            $uCfg['uf'],
            $uCfg['ibge'],
            $dtCadastro,
        ]);
        $cid = (int)$pdo->lastInsertId();
        $totalClientesCriados++;

        $clientesPorLoja[$idL][] = [
            'id'            => $cid,
            'nome'          => $nome,
            'cpf'           => $cpf,
            'telefone'      => $tel,
            'data_cadastro' => $dtCadastro,
            'is_novo'       => ($i >= (int)($qtdCliLoja * 0.82)),
        ];

        // Cria 1 ou 2 pets para este cliente
        $qtdPets = ($seedCounter % 3 === 0) ? 2 : 1;
        for ($p = 0; $p < $qtdPets; $p++) {
            $isGato = (($seedCounter + $p) % 4 === 0);
            if ($isGato) {
                $pNome = $nomesPetsGatos[($seedCounter + $p) % count($nomesPetsGatos)];
                $rInfo = $racasGatos[($seedCounter + $p) % count($racasGatos)];
                $especie = 'Felina';
            } else {
                $pNome = $nomesPetsCaes[($seedCounter + $p) % count($nomesPetsCaes)];
                $rInfo = $racasCaes[($seedCounter + $p) % count($racasCaes)];
                $especie = 'Canina';
            }
            $dtNascPet = sprintf('%04d-%02d-%02d', 2018 + (($seedCounter + $p) % 7), (($seedCounter + $p) % 12) + 1, (($seedCounter + $p) % 27) + 1);
            $stInsPet->execute([
                $idL,
                $cid,
                $pNome,
                $especie,
                $rInfo['raca'],
                $dtNascPet,
                $rInfo['peso'],
                $rInfo['porte'],
                $rInfo['fator'],
            ]);
            $petId = (int)$pdo->lastInsertId();
            $totalPetsCriados++;
            $petsPorCliente[$cid][] = [
                'id'      => $petId,
                'nome'    => $pNome,
                'especie' => $especie,
                'raca'    => $rInfo['raca'],
                'peso'    => $rInfo['peso'],
                'fator'   => $rInfo['fator'],
            ];
        }
    }
}
$pdo->commit();
echo "[+] Base de clientes criada: {$totalClientesCriados} tutores e {$totalPetsCriados} pets vinculados\n";

// ----------------------------------------------------------------------------
// 7. POPULA 2.400 VENDAS (OUTUBRO E NOVEMBRO/2026), ITENS, PROMOÇÕES, CARTEIRA CRM & TIMELINE
// ----------------------------------------------------------------------------
$pdo->beginTransaction();

$stInsVenda = $pdo->prepare("INSERT INTO vendas
    (instituicao_id, cliente_id, vendedor_id, data_venda, valor_total, desconto, desconto_fidelidade, desconto_promocao, cashback_gerado, cashback_utilizado, pontos_gerados, forma_pagamento)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

$stInsItem = $pdo->prepare("INSERT INTO venda_itens
    (venda_id, produto_id, servico_id, nome_produto, quantidade, preco_unitario, subtotal)
    VALUES (?, ?, ?, ?, ?, ?, ?)");

$stInsPromoUso = $pdo->prepare("INSERT INTO promocao_usos
    (promocao_id, instituicao_id, cliente_id, venda_id, quantidade_itens, desconto_aplicado, valor_final_itens, data_uso)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?)");

$stInsTransFid = $pdo->prepare("INSERT INTO fidelidade_transacoes
    (instituicao_id, cliente_id, regra_id, promocao_id, venda_id, tipo, quantidade, valor_recompensa, descricao, usuario_operador, data_transacao)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

$stInsOportunidade = $pdo->prepare("INSERT INTO oportunidades_venda
    (instituicao_id, cliente_id, pet_id, produto_id, produto_nome, data_compra, status)
    VALUES (?, ?, ?, ?, ?, ?, ?)");

$formasPagto = ['Pix', 'Pix', 'Cartão Crédito', 'Cartão Crédito', 'Cartão Débito', 'Dinheiro'];
$atividadesBonusSeed = [
    ['rotulo' => 'Respondeu WhatsApp / Contato CRM',         'pts' => 25],
    ['rotulo' => 'Veio por Lembrete / Reposição CRM',        'pts' => 35],
    ['rotulo' => 'Respondeu Pesquisa / Avaliou Atendimento', 'pts' => 30],
    ['rotulo' => 'Atualizou Peso / Ficha do Pet',            'pts' => 20],
];

$acumuladoCli = []; // cliente_id => ['gasto'=>0, 'selos'=>0, 'ciclos'=>0, 'pontos'=>0, 'cashback'=>0, 'ultima'=>null]
$totalVendasCriadas = 0;
$totalItensCriados = 0;
$totalOportunidadesCriadas = 0;

$vendasMetaPorLoja = [
    'batel'     => 820,
    'aguaverde' => 580,
    'ecoville'  => 460,
    'pinheiros' => 560,
];

foreach ($vendasMetaPorLoja as $slug => $qtdVendasLoja) {
    $idL = $lojasIds[$slug];
    $clisLoja = $clientesPorLoja[$idL];
    $prodsLoja = $produtosPorLoja[$idL];
    $servsLoja = $servicosPorLoja[$idL];
    $promosLoja = $promosPorLoja[$idL];
    $usersLoja = $usuariosPorLoja[$idL];

    for ($v = 0; $v < $qtdVendasLoja; $v++) {
        // Distribui entre os últimos 48 dias (Outubro e Novembro/2026)
        // Concentra os primeiros 25 clientes com 6 a 10 compras cada para terem Timelines Chevron riquíssimas!
        if ($v < 180) {
            $cliIdx = $v % 24;
            $ordemCompraCli = (int)floor($v / 24);
            $diasAtras = max(0, 44 - ($ordemCompraCli * 6) - ($cliIdx % 3));
        } elseif ($v >= ($qtdVendasLoja - 65)) {
            // Garante vendas de 1ª compra para os clientes recém-cadastrados (coorte de aquisição!)
            $offsetNovo = $v - ($qtdVendasLoja - 65);
            $cliIdx = max(0, count($clisLoja) - 1 - ($offsetNovo % 60));
            $diasAtras = $offsetNovo % 16;
        } else {
            $cliIdx = ($v * 7) % count($clisLoja);
            $diasAtras = $v % 48;
        }

        $cli = $clisLoja[$cliIdx];
        $cid = $cli['id'];
        $hora = sprintf('%02d:%02d:%02d', 8 + ($v % 11), ($v * 7) % 60, ($v * 13) % 60);
        $dataVenda = date('Y-m-d', strtotime("-{$diasAtras} days")) . ' ' . $hora;
        if ($cli['is_novo'] && $dataVenda < $cli['data_cadastro']) {
            $dataVenda = $cli['data_cadastro'];
        }

        $vendedor = $usersLoja[$v % count($usersLoja)];
        $formaPag = $formasPagto[$v % count($formasPagto)];

        $itensDestaVenda = [];
        $subtotalBruto = 0.0;
        $descPromo = 0.0;
        $descFid = 0.0;
        $promoUsadaObj = null;

        // 28% das vendas utilizam uma Promoção Relâmpago ativa
        if ($v % 4 === 0) {
            $promoUsadaObj = $promosLoja[$v % count($promosLoja)];
            $pPromo = $promoUsadaObj['produto'];
            $qtdP = ($v % 9 === 0) ? 2 : 1;
            $subP = round($promoUsadaObj['preco_ori'] * $qtdP, 2);
            $descPromo = round($promoUsadaObj['desconto_u'] * $qtdP, 2);
            $itensDestaVenda[] = [
                'prod_id' => $pPromo['id'],
                'serv_id' => null,
                'nome'    => $pPromo['nome'],
                'qtd'     => $qtdP,
                'preco'   => $promoUsadaObj['preco_ori'],
                'sub'     => $subP,
                'is_racao'=> ($pPromo['cat'] === 'Ração'),
            ];
            $subtotalBruto += $subP;
        } else {
            $p1 = $prodsLoja[($v * 3) % count($prodsLoja)];
            $qtd1 = ($v % 8 === 0) ? 2 : 1;
            $sub1 = round($p1['venda'] * $qtd1, 2);
            $itensDestaVenda[] = [
                'prod_id' => $p1['id'],
                'serv_id' => null,
                'nome'    => $p1['nome'],
                'qtd'     => $qtd1,
                'preco'   => $p1['venda'],
                'sub'     => $sub1,
                'is_racao'=> ($p1['cat'] === 'Ração'),
            ];
            $subtotalBruto += $sub1;
        }

        // 45% das vendas são cestas híbridas (incluem Consulta Veterinária ou Banho & Tosa!)
        if ($v % 2 === 0 || $v % 5 === 0) {
            $sv = $servsLoja[($v * 5) % count($servsLoja)];
            $itensDestaVenda[] = [
                'prod_id' => null,
                'serv_id' => $sv['id'],
                'nome'    => $sv['nome'],
                'qtd'     => 1,
                'preco'   => $sv['preco'],
                'sub'     => $sv['preco'],
                'is_racao'=> false,
            ];
            $subtotalBruto += (float)$sv['preco'];
        }

        // 30% das vendas levam um 3º item complementar (Cross-sell: Acessório, Vacina ou Higiene)
        if ($v % 3 === 0) {
            $pExtra = $prodsLoja[12 + ($v % 6)];
            $itensDestaVenda[] = [
                'prod_id' => $pExtra['id'],
                'serv_id' => null,
                'nome'    => $pExtra['nome'],
                'qtd'     => 1,
                'preco'   => $pExtra['venda'],
                'sub'     => $pExtra['venda'],
                'is_racao'=> false,
            ];
            $subtotalBruto += (float)$pExtra['venda'];
        }

        if ($v % 6 === 0 && $descPromo == 0) {
            $descFid = round(min(45.00, $subtotalBruto * 0.10), 2);
        }

        $descTotal = round($descPromo + $descFid, 2);
        $valorLiquido = max(15.00, round($subtotalBruto - $descTotal, 2));
        $cashbackGerado = ($valorLiquido >= 200.00) ? round($valorLiquido * 0.05, 2) : 0.00;
        $cashbackUsado = ($v % 11 === 0 && !empty($acumuladoCli[$cid]['cashback']) && $acumuladoCli[$cid]['cashback'] >= 15.0) ? 15.00 : 0.00;

        // Cálculo de Pontos: Valor da Compra (1 pt / R$ 10) + Bônus Compra (+15 pts) + Bônus de Resposta/Atividade (+20 a +35 pts)
        $ptsValor = (int)floor($valorLiquido / 10.0);
        $ptsBonusCompra = 15;
        $atBonus = ($v % 2 === 0) ? $atividadesBonusSeed[$v % count($atividadesBonusSeed)] : null;
        $ptsAtiv = $atBonus ? $atBonus['pts'] : 0;
        $pontosGerados = $ptsValor + $ptsBonusCompra + $ptsAtiv;

        $stInsVenda->execute([
            $idL,
            $cid,
            $vendedor['id'],
            $dataVenda,
            $valorLiquido,
            $descTotal,
            $descFid,
            $descPromo,
            $cashbackGerado,
            $cashbackUsado,
            $pontosGerados,
            $formaPag,
        ]);
        $vendaId = (int)$pdo->lastInsertId();
        $totalVendasCriadas++;

        foreach ($itensDestaVenda as $itV) {
            $stInsItem->execute([
                $vendaId,
                $itV['prod_id'],
                $itV['serv_id'],
                $itV['nome'],
                $itV['qtd'],
                $itV['preco'],
                $itV['sub'],
            ]);
            $totalItensCriados++;
        }

        if ($promoUsadaObj !== null) {
            $stInsPromoUso->execute([
                $promoUsadaObj['id'],
                $idL,
                $cid,
                $vendaId,
                $itensDestaVenda[0]['qtd'],
                $descPromo,
                round($itensDestaVenda[0]['sub'] - $descPromo, 2),
                $dataVenda,
            ]);
            $pdo->prepare("UPDATE promocoes SET usos_globais_atuais = usos_globais_atuais + 1 WHERE id = ?")
                ->execute([$promoUsadaObj['id']]);
        }

        // Registra transações de fidelidade para os Top Clientes (Timeline e Extrato)
        if ($cliIdx < 60) {
            $stInsTransFid->execute([
                $idMatriz, $cid, $regrasIds[0], null, $vendaId,
                'acumulo_selo', 1, 0.00,
                "Selo acumulado na Venda #{$vendaId} ({$uCfg['nome_unidade']})",
                $vendedor['nome'], $dataVenda
            ]);
            if ($atBonus !== null) {
                $stInsTransFid->execute([
                    $idMatriz, $cid, null, null, $vendaId,
                    'acumulo_pontos', $atBonus['pts'], 0.00,
                    "Bônus de Atividade ({$atBonus['rotulo']}): +{$atBonus['pts']} pts concedidos pelo operador na Venda #{$vendaId}",
                    $vendedor['nome'], $dataVenda
                ]);
            }
            if ($promoUsadaObj !== null) {
                $stInsTransFid->execute([
                    $idMatriz, $cid, null, $promoUsadaObj['id'], $vendaId,
                    'promocao_relampago', 1, $descPromo,
                    "Promoção \"{$promoUsadaObj['titulo']}\" aplicada na Venda #{$vendaId}",
                    $vendedor['nome'], $dataVenda
                ]);
            }
        }

        // Acumula carteira do cliente
        if (!isset($acumuladoCli[$cid])) {
            $acumuladoCli[$cid] = ['gasto' => 0.0, 'selos' => 0, 'ciclos' => 0, 'pontos' => 0, 'cashback' => 0.0, 'ultima' => $dataVenda];
        }
        $acumuladoCli[$cid]['gasto'] = round($acumuladoCli[$cid]['gasto'] + $valorLiquido, 2);
        $acumuladoCli[$cid]['pontos'] += $pontosGerados;
        $acumuladoCli[$cid]['cashback'] = max(0.0, round($acumuladoCli[$cid]['cashback'] + $cashbackGerado - $cashbackUsado, 2));
        $acumuladoCli[$cid]['selos']++;
        if ($acumuladoCli[$cid]['selos'] >= 10) {
            $acumuladoCli[$cid]['selos'] -= 10;
            $acumuladoCli[$cid]['ciclos']++;
        }
        if ($dataVenda > $acumuladoCli[$cid]['ultima']) {
            $acumuladoCli[$cid]['ultima'] = $dataVenda;
        }
    }
}

// Persiste as Carteiras de Fidelidade (`cliente_fidelidade`) e Progresso nas Regras Modulares (`cliente_progresso_regras`)
$stInsCarteira = $pdo->prepare("INSERT INTO cliente_fidelidade
    (instituicao_id, cliente_id, selos_atuais, ciclos_completados, pontos_acumulados, saldo_cashback, tier_atual, total_gasto_historico, ultimo_acesso)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");

$stInsProgRegra = $pdo->prepare("INSERT INTO cliente_progresso_regras
    (instituicao_id, cliente_id, regra_id, progresso_atual, ciclos_completados, recompensa_disponivel, ultimo_uso, ultimo_resgate_em, bloqueado_reentrada, observacao_status)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 'ativo')");

foreach ($todasLojasIds as $idL) {
    foreach ($clientesPorLoja[$idL] as $idxC => $cli) {
        $cid = $cli['id'];
        $ac = $acumuladoCli[$cid] ?? ['gasto' => 0.0, 'selos' => 1, 'ciclos' => 0, 'pontos' => 50, 'cashback' => 0.0, 'ultima' => $cli['data_cadastro']];
        $tier = $ac['gasto'] >= 1500 ? 'Ouro VIP' : ($ac['gasto'] >= 500 ? 'Prata' : 'Bronze');
        $stInsCarteira->execute([
            $idMatriz, $cid, $ac['selos'], $ac['ciclos'], $ac['pontos'], $ac['cashback'], $tier, $ac['gasto'], $ac['ultima']
        ]);

        // Popula progresso nas regras modulares para os primeiros 120 clientes de cada unidade
        if ($idxC < 120) {
            $prog1 = ($idxC % 5) + 1;
            $pronto1 = ($prog1 >= 5) ? 1 : 0;
            $stInsProgRegra->execute([$idMatriz, $cid, $regrasIds[0], $prog1, (int)($idxC % 3), $pronto1, $ac['ultima'], $pronto1 ? null : $ac['ultima']]);

            $prog2 = ($idxC % 6) + 1;
            $pronto2 = ($prog2 >= 6) ? 1 : 0;
            $stInsProgRegra->execute([$idMatriz, $cid, $regrasIds[1], $prog2, (int)($idxC % 2), $pronto2, $ac['ultima'], $pronto2 ? null : $ac['ultima']]);
        }
    }
}

// ----------------------------------------------------------------------------
// 8. ESTEIRA PREDITIVA DE REPOSIÇÃO NUTRICIONAL (160 OPORTUNIDADES NAS 4 UNIDADES)
// ----------------------------------------------------------------------------
foreach ($todasLojasIds as $idL) {
    $clisL = $clientesPorLoja[$idL];
    $racoesL = $racoesPorLoja[$idL];
    for ($o = 0; $o < 40; $o++) {
        $cliO = $clisL[$o];
        $petO = $petsPorCliente[$cliO['id']][0];
        $racaoO = $racoesL[$o % count($racoesL)];
        $diasDur = calcularDiasRacao($petO['peso'], $petO['fator'], $racaoO['kcal'], $racaoO['kg']) ?: 30;

        // Distribui para ter oportunidades Esgotadas, Críticas (0-3d), Quentes (4-7d), Em Uso (>7d) e Venda Fechada
        if ($o < 8) {
            $diasDecorridos = $diasDur + 4 + ($o % 5); // Esgotada
            $statusOp = 'Pendente';
        } elseif ($o < 16) {
            $diasDecorridos = max(1, $diasDur - ($o % 3)); // Crítica (0 a 2 dias restantes)
            $statusOp = 'Pendente';
        } elseif ($o < 24) {
            $diasDecorridos = max(1, $diasDur - 4 - ($o % 3)); // Quente (4 a 6 dias restantes)
            $statusOp = 'Pendente';
        } elseif ($o < 32) {
            $diasDecorridos = max(2, (int)floor($diasDur * 0.45)); // Em consumo normal
            $statusOp = 'Pendente';
        } else {
            $diasDecorridos = $diasDur;
            $statusOp = 'Venda Fechada';
        }

        $dtCompraOp = date('Y-m-d 10:30:00', strtotime("-{$diasDecorridos} days"));
        $stInsOportunidade->execute([
            $idL,
            $cliO['id'],
            $petO['id'],
            $racaoO['id'],
            $racaoO['nome'],
            $dtCompraOp,
            $statusOp,
        ]);
        $totalOportunidadesCriadas++;
    }
}

$pdo->commit();
echo "[+] Vendas & CRM criados: {$totalVendasCriadas} vendas, {$totalItensCriados} itens e {$totalOportunidadesCriadas} oportunidades nutricionais\n";

// ----------------------------------------------------------------------------
// 9. AGENDA CLÍNICA & BANHO/TOSA (240 AGENDAMENTOS NAS 4 UNIDADES)
// ----------------------------------------------------------------------------
$pdo->beginTransaction();
$stInsAg = $pdo->prepare("INSERT INTO agendamentos
    (instituicao_id, cliente_id, pet_id, servico_id, servico, profissional_id, profissional, data_hora_inicio, data_hora_fim, status, observacoes)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

$statusAgList = ['Concluído', 'Concluído', 'Confirmado', 'Agendado', 'Em Atendimento'];
$totalAgendamentos = 0;

foreach ($todasLojasIds as $idL) {
    $clisL = $clientesPorLoja[$idL];
    $servsL = $servicosPorLoja[$idL];
    $usersL = $usuariosPorLoja[$idL];
    $profsL = array_values(array_filter($usersL, fn($u) => in_array($u['cargo'], ['Veterinário', 'Tosador'], true)));

    for ($a = 0; $a < 60; $a++) {
        $cliA = $clisL[$a % 50];
        $petA = $petsPorCliente[$cliA['id']][0];
        $svA = $servsL[$a % count($servsL)];
        $profA = $profsL[$a % count($profsL)];

        // Distribui entre -10 dias, HOJE (vários agendamentos hoje!) e +7 dias
        if ($a < 14) {
            $offsetDias = 0; // Hoje!
            $stAg = $statusAgList[$a % count($statusAgList)];
        } elseif ($a < 38) {
            $offsetDias = -1 * (($a % 12) + 1);
            $stAg = 'Concluído';
        } else {
            $offsetDias = ($a % 7) + 1;
            $stAg = ($a % 2 === 0) ? 'Confirmado' : 'Agendado';
        }

        $horaIni = 8 + ($a % 10);
        $minIni = ($a % 2 === 0) ? '00' : '30';
        $dtBase = date('Y-m-d', strtotime("{$offsetDias} days"));
        $dtIni = "{$dtBase} " . sprintf('%02d:%s:00', $horaIni, $minIni);
        $dtFim = date('Y-m-d H:i:s', strtotime($dtIni . " +{$svA['min']} minutes"));

        $stInsAg->execute([
            $idL,
            $cliA['id'],
            $petA['id'],
            $svA['id'],
            $svA['nome'],
            $profA['id'],
            $profA['nome'],
            $dtIni,
            $dtFim,
            $stAg,
            "Atendimento agendado para {$petA['nome']} ({$petA['raca']})",
        ]);
        $totalAgendamentos++;
    }
}
$pdo->commit();
echo "[+] Agenda povoada: {$totalAgendamentos} agendamentos clinicos e de estetica (incluindo agenda de hoje)\n";

// ----------------------------------------------------------------------------
// 10. TRANSFERÊNCIAS DE ESTOQUE ENTRE UNIDADES & TAREFAS DO ESTOQUE
// ----------------------------------------------------------------------------
$stInsTransf = $pdo->prepare("INSERT INTO transferencias_estoque
    (rede_id, origem_id, destino_id, produto_origem_id, produto_destino_id, nome_produto, quantidade, observacao, usuario_id, data_transferencia, status, aprovador_id, data_resposta, recebedor_id, data_recebimento, valor_total, exige_superior, motivo_superior)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

$stInsTransfAud = $pdo->prepare("INSERT INTO transferencias_auditoria
    (transferencia_id, usuario_id, usuario_nome, acao, de_status, para_status, detalhes, ip, data_hora)
    VALUES (?, ?, ?, ?, ?, ?, ?, '127.0.0.1', NOW())");

$pBatel0 = $produtosPorLoja[$lojasIds['batel']][0];
$pAgua0  = $produtosPorLoja[$lojasIds['aguaverde']][0];
$pBatel7 = $produtosPorLoja[$lojasIds['batel']][7]; // Bravecto (Medicamento)
$pEco7   = $produtosPorLoja[$lojasIds['ecoville']][7];
$pPin1   = $produtosPorLoja[$lojasIds['pinheiros']][1];
$pBatel1 = $produtosPorLoja[$lojasIds['batel']][1];

// Transferência 1: Recebida (Batel -> Água Verde)
$stInsTransf->execute([
    $redeId, $lojasIds['batel'], $lojasIds['aguaverde'], $pBatel0['id'], $pAgua0['id'],
    $pBatel0['nome'], 8, 'Reposição semanal de ração da Matriz para Filial Água Verde',
    $gestoresPorSlug['aguaverde'], date('Y-m-d H:i:s', strtotime('-3 days')), 'recebida',
    $gestoresPorSlug['batel'], date('Y-m-d H:i:s', strtotime('-3 days')),
    $gestoresPorSlug['aguaverde'], date('Y-m-d H:i:s', strtotime('-2 days')),
    round($pBatel0['custo'] * 8, 2), 0, null
]);
$trId1 = (int)$pdo->lastInsertId();
$stInsTransfAud->execute([$trId1, $gestoresPorSlug['aguaverde'], 'Dra. Patrícia Cordeiro', 'SOLICITACAO_CRIADA', null, 'em_transito', 'Solicitação de 8 unidades para Água Verde']);
$stInsTransfAud->execute([$trId1, $gestoresPorSlug['aguaverde'], 'Dra. Patrícia Cordeiro', 'RECEBIMENTO_CONFIRMADO', 'em_transito', 'recebida', 'Mercadoria conferida e somada ao estoque']);

// Transferência 2: Em Trânsito (Batel -> Pinheiros)
$stInsTransf->execute([
    $redeId, $lojasIds['batel'], $lojasIds['pinheiros'], $pBatel1['id'], $pPin1['id'],
    $pBatel1['nome'], 6, 'Envio expresso para campanha de fim de semana em Pinheiros',
    $gestoresPorSlug['pinheiros'], date('Y-m-d H:i:s', strtotime('-1 day')), 'em_transito',
    $gestoresPorSlug['batel'], date('Y-m-d H:i:s', strtotime('-1 day')),
    null, null, round($pBatel1['custo'] * 6, 2), 0, null
]);
$trId2 = (int)$pdo->lastInsertId();
$stInsTransfAud->execute([$trId2, $gestoresPorSlug['pinheiros'], 'Mariana Tavares', 'SOLICITACAO_CRIADA', null, 'em_transito', 'Aguardando despacho e confirmação']);

// Transferência 3: Aguardando Aprovação Superior (Medicamento Controlado > Alçada: Batel -> Ecoville)
$stInsTransf->execute([
    $redeId, $lojasIds['batel'], $lojasIds['ecoville'], $pBatel7['id'], $pEco7['id'],
    $pBatel7['nome'], 15, 'Lote de Bravecto para Festival Antipulgas da Filial Ecoville',
    $gestoresPorSlug['ecoville'], date('Y-m-d H:i:s', strtotime('-4 hours')), 'aguardando_aprovacao_superior',
    null, null, null, null, round($pBatel7['custo'] * 15, 2), 1, 'Categoria Medicamento exige aprovação do Gerente Geral + Valor R$ 2.175,00 acima da alçada de R$ 1.800,00'
]);
$trId3 = (int)$pdo->lastInsertId();
$stInsTransfAud->execute([$trId3, $gestoresPorSlug['ecoville'], 'Ricardo Albuquerque', 'RETIDA_ALCADA_SUPERIOR', null, 'aguardando_aprovacao_superior', 'Retida para aprovação do Gerente Geral da Rede']);

// Tarefas do Estoque em cada unidade
$stInsTarefa = $pdo->prepare("INSERT INTO tarefas_estoque (instituicao_id, tipo, titulo, descricao, status, data_criacao) VALUES (?, ?, ?, ?, ?, NOW())");
foreach ($todasLojasIds as $idL) {
    $stInsTarefa->execute([$idL, 'Validade', 'Auditoria de Lote: NexGard Spectra (Vencimento em 14 dias)', 'Destacar lote em campanha promocional no PDV para giro rápido sem perda.', 'Pendente']);
    $stInsTarefa->execute([$idL, 'Reposição', 'Estoque Crítico: Revolution 6% Felino (Apenas 4 un.)', 'Acionar pedido de compra junto à distribuidora Zoetis ou solicitar transferência da Matriz.', 'Pendente']);
    $stInsTarefa->execute([$idL, 'Inventário', 'Conferência Semanal de Vacinas Refrigeradas (2°C a 8°C)', 'Termômetro aferido e lotes conferidos sem divergência.', 'Resolvido']);
}
echo "[+] Logistica & Estoque: transferencias entre filiais e tarefas operacionais criadas\n";

// ----------------------------------------------------------------------------
// 11. MÓDULO FISCAL COMPLETO & DESPESAS / CONTAS A PAGAR NAS 4 UNIDADES
// ----------------------------------------------------------------------------
foreach ($unidadesConfig as $slug => $uCfg) {
    $idL = $uCfg['id'];
    $cfgF = fiscalObterConfigLoja($pdo, $idL);
    $pdo->prepare("UPDATE fiscal_config SET
        cnpj = ?, razao_social = ?, uf = ?, codigo_municipio_ibge = ?,
        impressora_nome = 'EPSON TM-T20X Receipt (Térmica 80mm)',
        impressora_caminho = '\\\\localhost\\EPSON_TMT20X',
        impressora_largura_mm = 80,
        impressora_auto_venda = 1
        WHERE instituicao_id = ?")
        ->execute([$uCfg['cnpj'], strtoupper($uCfg['nome_fantasia']) . ' LTDA', $uCfg['uf'], $uCfg['ibge'], $idL]);

    // Emite documentos fiscais (NFC-e e NFS-e) para as 25 vendas mais recentes de cada unidade
    $stVRec = $pdo->prepare("SELECT id, cliente_id, valor_total, desconto FROM vendas WHERE instituicao_id = ? ORDER BY id DESC LIMIT 25");
    $stVRec->execute([$idL]);
    foreach ($stVRec->fetchAll(PDO::FETCH_ASSOC) as $vRow) {
        $stItV = $pdo->prepare("SELECT * FROM venda_itens WHERE venda_id = ?");
        $stItV->execute([$vRow['id']]);
        $itensNormF = [];
        foreach ($stItV->fetchAll(PDO::FETCH_ASSOC) as $iv) {
            $isS = !empty($iv['servico_id']);
            $itensNormF[] = [
                'tipo'        => $isS ? 'servico' : 'produto',
                'catalogo_id' => $isS ? (int)$iv['servico_id'] : (int)$iv['produto_id'],
                'nome'        => $iv['nome_produto'],
                'qtd'         => (float)$iv['quantidade'],
                'preco'       => (float)$iv['preco_unitario'],
                'subtotal'    => (float)$iv['subtotal'],
            ];
        }
        if (!empty($itensNormF)) {
            fiscalProcessarEmissaoVendaPdv($pdo, $idL, (int)$vRow['id'], (int)$vRow['cliente_id'], $itensNormF, [
                'desconto_total' => (float)$vRow['desconto'],
                'total_liquido'  => (float)$vRow['valor_total'],
            ]);
        }
    }

    // Semeia despesas operacionais e Contas a Pagar para o DRE Gerencial
    finGarantirSchemaDespesas($pdo, $idL);
}

echo "[+] Modulo Fiscal & DRE: NFC-e, NFS-e, Monitor DFe, Contas a Pagar e Trilha SHA-256 inicializados nas 4 unidades\n";
echo "======================================================================\n";
echo " SEED CONCLUIDO COM SUCESSO!\n";
echo "======================================================================\n";
