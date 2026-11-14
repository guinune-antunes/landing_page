<?php
/**
 * Migração Idempotente — Módulo Fiscal Integrado (PetCRM ERP)
 * - Separação híbrida: Mercadorias (NFC-e / NF-e) e Serviços (NFS-e Municipal)
 * - Matriz Tributária (NCM, LC 116, Simples Nacional / Lucro Presumido, ICMS, ISS, PIS/COFINS, IBS/CBS)
 * - Filas Assíncronas do PDV com Contingência Offline e Retenção Inteligente de Rejeições
 * - Monitor DFe (Manifestação do Destinatário), Conciliação de XML com Conversão de Unidades e Contas a Pagar
 * - Trilha de Auditoria Imutável (SHA-256 encadeado) e Perfil RBAC do Contador Externo
 */

require_once __DIR__ . '/conexao.php';

if (!function_exists('aplicarMigracaoModuloFiscal')) {
    function aplicarMigracaoModuloFiscal(PDO $pdo, bool $verbose = false): array {
        $logs = [];

        $colExists = function (string $table, string $col) use ($pdo): bool {
            $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS
                                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
            $st->execute([$table, $col]);
            return (int)$st->fetchColumn() > 0;
        };

        $addCols = function (string $table, array $definitions) use ($pdo, $colExists, &$logs, $verbose): void {
            foreach ($definitions as $col => $ddl) {
                if (!$colExists($table, $col)) {
                    $pdo->exec("ALTER TABLE `{$table}` {$ddl}");
                    $msg = "[+] {$table}.{$col} adicionada";
                } else {
                    $msg = "[ok] {$table}.{$col}";
                }
                $logs[] = $msg;
                if ($verbose) echo $msg . "\n";
            }
        };

        // 1. Estende ENUM de cargos em `usuarios` para incluir o perfil restrito `Contador`
        $pdo->exec("ALTER TABLE `usuarios`
                    MODIFY COLUMN `cargo` ENUM('Atendente','Tosador','Veterinário','Gerente','Admin','Contador') NOT NULL");
        $logs[] = "[ok] enum usuarios.cargo atualizado com Contador";
        if ($verbose) echo "[ok] enum usuarios.cargo atualizado com Contador\n";

        // 2. Habilita o módulo `fiscal` e `relatorios` nas instituições ativas que possuem JSON em modulos_contratados
        $stInst = $pdo->query("SELECT id, modulos_contratados FROM instituicoes");
        foreach ($stInst->fetchAll(PDO::FETCH_ASSOC) as $inst) {
            $mods = [];
            if (!empty($inst['modulos_contratados'])) {
                $decoded = json_decode($inst['modulos_contratados'], true);
                if (is_array($decoded)) {
                    $mods = $decoded;
                }
            }
            if (!empty($mods) && empty($mods['fiscal'])) {
                $mods['fiscal'] = true;
                $pdo->prepare("UPDATE instituicoes SET modulos_contratados = ? WHERE id = ?")
                    ->execute([json_encode($mods, JSON_UNESCAPED_UNICODE), $inst['id']]);
            }
        }

        // 3. Campos fiscais e conversão de unidades em `produtos`
        $addCols('produtos', [
            'ncm'                     => "ADD COLUMN `ncm` VARCHAR(10) NULL DEFAULT NULL AFTER `categoria`",
            'cest'                    => "ADD COLUMN `cest` VARCHAR(10) NULL DEFAULT NULL AFTER `ncm`",
            'origem_mercadoria'       => "ADD COLUMN `origem_mercadoria` TINYINT(1) NOT NULL DEFAULT 0 AFTER `cest`",
            'cfop_padrao'             => "ADD COLUMN `cfop_padrao` VARCHAR(6) NULL DEFAULT '5102' AFTER `origem_mercadoria`",
            'csosn_cst'               => "ADD COLUMN `csosn_cst` VARCHAR(6) NULL DEFAULT '102' AFTER `cfop_padrao`",
            'cst_pis_cofins'          => "ADD COLUMN `cst_pis_cofins` VARCHAR(4) NULL DEFAULT '49' AFTER `csosn_cst`",
            'unidade_compra'          => "ADD COLUMN `unidade_compra` VARCHAR(10) NULL DEFAULT 'CX' AFTER `unidade`",
            'fator_conversao_entrada' => "ADD COLUMN `fator_conversao_entrada` DECIMAL(10,3) NOT NULL DEFAULT 1.000 AFTER `unidade_compra`",
        ]);

        // 4. Campos fiscais municipais (LC 116 / ISS / CNAE) em `servicos`
        $addCols('servicos', [
            'codigo_servico_lc116'        => "ADD COLUMN `codigo_servico_lc116` VARCHAR(10) NULL DEFAULT '05.08' AFTER `duracao_minutos_padrao`",
            'codigo_tributacao_municipio' => "ADD COLUMN `codigo_tributacao_municipio` VARCHAR(20) NULL DEFAULT '0508001' AFTER `codigo_servico_lc116`",
            'cnae_servico'                => "ADD COLUMN `cnae_servico` VARCHAR(12) NULL DEFAULT '9609208' AFTER `codigo_tributacao_municipio`",
            'aliquota_iss'                => "ADD COLUMN `aliquota_iss` DECIMAL(5,2) NOT NULL DEFAULT 2.00 AFTER `cnae_servico`",
            'retencao_iss'                => "ADD COLUMN `retencao_iss` TINYINT(1) NOT NULL DEFAULT 0 AFTER `aliquota_iss`",
        ]);

        // 5. Perfil fiscal do tutor/cliente em `clientes`
        $addCols('clientes', [
            'tipo_pessoa'           => "ADD COLUMN `tipo_pessoa` ENUM('PF','PJ') NOT NULL DEFAULT 'PF' AFTER `cpf`",
            'inscricao_estadual'    => "ADD COLUMN `inscricao_estadual` VARCHAR(20) NULL DEFAULT NULL AFTER `tipo_pessoa`",
            'indicador_ie'          => "ADD COLUMN `indicador_ie` TINYINT(1) NOT NULL DEFAULT 9 AFTER `inscricao_estadual`",
            'codigo_municipio_ibge' => "ADD COLUMN `codigo_municipio_ibge` VARCHAR(10) NULL DEFAULT '3550308' AFTER `estado`",
        ]);

        // 6. Tabela `fiscal_config` — Parâmetros fiscais, séries e Certificado Digital A1 por unidade/CNPJ
        $pdo->exec("CREATE TABLE IF NOT EXISTS `fiscal_config` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `instituicao_id` INT(10) UNSIGNED NOT NULL,
            `razao_social` VARCHAR(200) NOT NULL,
            `cnpj` VARCHAR(20) NOT NULL,
            `inscricao_estadual` VARCHAR(25) NULL DEFAULT '110.042.490.114',
            `inscricao_municipal` VARCHAR(25) NULL DEFAULT '4.581.200-1',
            `cnae_principal` VARCHAR(15) NOT NULL DEFAULT '4789004',
            `codigo_municipio_ibge` VARCHAR(10) NOT NULL DEFAULT '3550308',
            `uf` VARCHAR(2) NOT NULL DEFAULT 'SP',
            `regime_tributario` ENUM('simples_nacional','simples_excesso','lucro_presumido','lucro_real') NOT NULL DEFAULT 'simples_nacional',
            `ambiente_sefaz` ENUM('homologacao','producao') NOT NULL DEFAULT 'homologacao',
            `ambiente_prefeitura` ENUM('homologacao','producao') NOT NULL DEFAULT 'homologacao',
            `serie_nfce` INT(11) NOT NULL DEFAULT 1,
            `proximo_numero_nfce` INT(11) NOT NULL DEFAULT 1001,
            `serie_nfe` INT(11) NOT NULL DEFAULT 1,
            `proximo_numero_nfe` INT(11) NOT NULL DEFAULT 501,
            `serie_nfse` VARCHAR(10) NOT NULL DEFAULT 'RPS',
            `proximo_numero_nfse` INT(11) NOT NULL DEFAULT 2001,
            `csc_id` VARCHAR(10) NULL DEFAULT '000001',
            `csc_token` VARCHAR(64) NULL DEFAULT 'CSC-HOMOLOGACAO-PETCRM-2026',
            `certificado_a1_arquivo` VARCHAR(255) NULL DEFAULT NULL,
            `certificado_a1_titular` VARCHAR(200) NULL DEFAULT NULL,
            `certificado_a1_cnpj` VARCHAR(20) NULL DEFAULT NULL,
            `certificado_a1_serial` VARCHAR(64) NULL DEFAULT NULL,
            `certificado_a1_validade` DATE NULL DEFAULT NULL,
            `certificado_a1_status` ENUM('valido','expirando','vencido','nao_configurado') NOT NULL DEFAULT 'valido',
            `contingencia_automatica` TINYINT(1) NOT NULL DEFAULT 1,
            `modo_contingencia_ativo` TINYINT(1) NOT NULL DEFAULT 0,
            `justificativa_contingencia` VARCHAR(255) NULL DEFAULT NULL,
            `emitir_automatico_pdv` TINYINT(1) NOT NULL DEFAULT 1,
            `aliquota_simples_das` DECIMAL(5,2) NOT NULL DEFAULT 6.00,
            `aliquota_ibs_padrao` DECIMAL(5,2) NOT NULL DEFAULT 0.90,
            `aliquota_cbs_padrao` DECIMAL(5,2) NOT NULL DEFAULT 0.10,
            `ultimo_nsu_dfe` VARCHAR(20) NOT NULL DEFAULT '000000000001050',
            `data_ultima_consulta_dfe` DATETIME NULL DEFAULT NULL,
            `impressora_nome` VARCHAR(140) NOT NULL DEFAULT 'EPSON TM-T20X Receipt (Térmica 80mm)',
            `impressora_caminho` VARCHAR(200) NULL DEFAULT '\\\\localhost\\EPSON_TMT20X',
            `impressora_largura_mm` INT(11) NOT NULL DEFAULT 80,
            `impressora_auto_venda` TINYINT(1) NOT NULL DEFAULT 0,
            `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uk_fiscal_cfg_inst` (`instituicao_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $addCols('fiscal_config', [
            'impressora_nome'       => "ADD COLUMN `impressora_nome` VARCHAR(140) NOT NULL DEFAULT 'EPSON TM-T20X Receipt (Térmica 80mm)' AFTER `data_ultima_consulta_dfe`",
            'impressora_caminho'    => "ADD COLUMN `impressora_caminho` VARCHAR(200) NULL DEFAULT '\\\\localhost\\EPSON_TMT20X' AFTER `impressora_nome`",
            'impressora_largura_mm' => "ADD COLUMN `impressora_largura_mm` INT(11) NOT NULL DEFAULT 80 AFTER `impressora_caminho`",
            'impressora_auto_venda' => "ADD COLUMN `impressora_auto_venda` TINYINT(1) NOT NULL DEFAULT 0 AFTER `impressora_largura_mm`",
        ]);
        $logs[] = "[ok] tabela fiscal_config";
        if ($verbose) echo "[ok] tabela fiscal_config\n";

        // 7. Tabela `fiscal_matriz_regras` — Motor de Regras Fiscais (NCM / LC 116 × Regime × Perfil do Cliente)
        $pdo->exec("CREATE TABLE IF NOT EXISTS `fiscal_matriz_regras` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `instituicao_id` INT(10) UNSIGNED NOT NULL,
            `nome_regra` VARCHAR(160) NOT NULL,
            `tipo_aplicacao` ENUM('produto','servico') NOT NULL DEFAULT 'produto',
            `ncm_prefixo` VARCHAR(10) NULL DEFAULT NULL,
            `codigo_servico_lc116` VARCHAR(10) NULL DEFAULT NULL,
            `regime_tributario` ENUM('todos','simples_nacional','lucro_presumido','lucro_real') NOT NULL DEFAULT 'todos',
            `perfil_cliente` ENUM('todos','pf_consumidor','pj_contribuinte','pj_isento') NOT NULL DEFAULT 'todos',
            `operacao_uf` ENUM('todas','interna','interestadual') NOT NULL DEFAULT 'todas',
            `cfop` VARCHAR(6) NOT NULL DEFAULT '5102',
            `csosn_cst` VARCHAR(6) NOT NULL DEFAULT '102',
            `cst_pis_cofins` VARCHAR(4) NOT NULL DEFAULT '49',
            `aliquota_icms` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
            `reducao_bc_icms` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
            `aliquota_iss` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
            `reter_iss` TINYINT(1) NOT NULL DEFAULT 0,
            `aliquota_pis` DECIMAL(5,2) NOT NULL DEFAULT 0.65,
            `aliquota_cofins` DECIMAL(5,2) NOT NULL DEFAULT 3.00,
            `aliquota_ibs` DECIMAL(5,2) NOT NULL DEFAULT 0.90,
            `aliquota_cbs` DECIMAL(5,2) NOT NULL DEFAULT 0.10,
            `cclass_trib_ibs_cbs` VARCHAR(20) NULL DEFAULT '000001',
            `prioridade` INT(11) NOT NULL DEFAULT 10,
            `ativo` TINYINT(1) NOT NULL DEFAULT 1,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_matriz_inst_tipo` (`instituicao_id`, `tipo_aplicacao`, `ativo`, `prioridade`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $logs[] = "[ok] tabela fiscal_matriz_regras";
        if ($verbose) echo "[ok] tabela fiscal_matriz_regras\n";

        // 8. Tabela `fiscal_documentos` — Filas de Emissão NFC-e, NF-e e NFS-e
        $pdo->exec("CREATE TABLE IF NOT EXISTS `fiscal_documentos` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `instituicao_id` INT(10) UNSIGNED NOT NULL,
            `venda_id` INT(10) UNSIGNED NULL DEFAULT NULL,
            `cliente_id` INT(10) UNSIGNED NULL DEFAULT NULL,
            `modelo` ENUM('NFCE','NFE','NFSE') NOT NULL DEFAULT 'NFCE',
            `serie` VARCHAR(10) NOT NULL DEFAULT '1',
            `numero_nota` INT(11) NOT NULL,
            `ambiente` ENUM('homologacao','producao') NOT NULL DEFAULT 'homologacao',
            `chave_acesso` VARCHAR(44) NULL DEFAULT NULL,
            `protocolo_autorizacao` VARCHAR(40) NULL DEFAULT NULL,
            `codigo_verificacao_nfse` VARCHAR(40) NULL DEFAULT NULL,
            `numero_rps` INT(11) NULL DEFAULT NULL,
            `status` ENUM('fila','processando','autorizada','contingencia_offline','rejeitada','cancelada','inutilizada') NOT NULL DEFAULT 'fila',
            `tipo_emissao` ENUM('normal','contingencia_offline') NOT NULL DEFAULT 'normal',
            `tomador_nome` VARCHAR(200) NULL DEFAULT 'Consumidor Final Não Identificado',
            `tomador_documento` VARCHAR(20) NULL DEFAULT NULL,
            `tomador_tipo` ENUM('PF','PJ','ANONIMO') NOT NULL DEFAULT 'ANONIMO',
            `valor_produtos` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `valor_servicos` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `valor_desconto` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `valor_total` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `base_icms` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `valor_icms` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `base_iss` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `valor_iss` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `valor_pis` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `valor_cofins` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `valor_ibs` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `valor_cbs` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `valor_aprox_tributos` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `codigo_rejeicao` VARCHAR(20) NULL DEFAULT NULL,
            `motivo_rejeicao_tecnico` VARCHAR(255) NULL DEFAULT NULL,
            `alerta_amigavel` VARCHAR(255) NULL DEFAULT NULL,
            `campo_correcao` VARCHAR(60) NULL DEFAULT NULL,
            `entidade_correcao_id` INT(10) UNSIGNED NULL DEFAULT NULL,
            `tentativas_transmissao` INT(11) NOT NULL DEFAULT 1,
            `xml_conteudo` LONGTEXT NULL,
            `xml_cancelamento` LONGTEXT NULL,
            `justificativa_cancelamento` VARCHAR(255) NULL DEFAULT NULL,
            `data_emissao` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `data_autorizacao` DATETIME NULL DEFAULT NULL,
            `data_cancelamento` DATETIME NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `idx_fdoc_inst_status` (`instituicao_id`, `status`, `modelo`),
            KEY `idx_fdoc_inst_data` (`instituicao_id`, `data_emissao`),
            KEY `idx_fdoc_venda` (`venda_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $logs[] = "[ok] tabela fiscal_documentos";
        if ($verbose) echo "[ok] tabela fiscal_documentos\n";

        // 9. Tabela `fiscal_documento_itens` — Memória de Cálculo Tributário por Item
        $pdo->exec("CREATE TABLE IF NOT EXISTS `fiscal_documento_itens` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `documento_id` INT(10) UNSIGNED NOT NULL,
            `instituicao_id` INT(10) UNSIGNED NOT NULL,
            `tipo_item` ENUM('produto','servico') NOT NULL DEFAULT 'produto',
            `produto_id` INT(10) UNSIGNED NULL DEFAULT NULL,
            `servico_id` INT(10) UNSIGNED NULL DEFAULT NULL,
            `descricao` VARCHAR(200) NOT NULL,
            `quantidade` DECIMAL(10,3) NOT NULL DEFAULT 1.000,
            `unidade` VARCHAR(10) NOT NULL DEFAULT 'UN',
            `valor_unitario` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `valor_desconto` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `valor_total` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `ncm` VARCHAR(10) NULL DEFAULT NULL,
            `cest` VARCHAR(10) NULL DEFAULT NULL,
            `codigo_servico_lc116` VARCHAR(10) NULL DEFAULT NULL,
            `cfop` VARCHAR(6) NULL DEFAULT '5102',
            `csosn_cst` VARCHAR(6) NULL DEFAULT '102',
            `cst_pis_cofins` VARCHAR(4) NULL DEFAULT '49',
            `aliquota_icms` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
            `valor_icms` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `aliquota_iss` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
            `valor_iss` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `aliquota_pis` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
            `valor_pis` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `aliquota_cofins` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
            `valor_cofins` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `aliquota_ibs` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
            `valor_ibs` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `aliquota_cbs` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
            `valor_cbs` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `regra_matriz_id` INT(10) UNSIGNED NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `idx_fdoc_item_doc` (`documento_id`),
            KEY `idx_fdoc_item_inst` (`instituicao_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $logs[] = "[ok] tabela fiscal_documento_itens";
        if ($verbose) echo "[ok] tabela fiscal_documento_itens\n";

        // 10. Tabela `fiscal_dfe_entradas` — Monitor DFe SEFAZ & Conciliação de XML de Compra
        $pdo->exec("CREATE TABLE IF NOT EXISTS `fiscal_dfe_entradas` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `instituicao_id` INT(10) UNSIGNED NOT NULL,
            `nsu` VARCHAR(20) NOT NULL,
            `chave_acesso` VARCHAR(44) NOT NULL,
            `numero_nfe` INT(11) NOT NULL,
            `serie` VARCHAR(10) NOT NULL DEFAULT '1',
            `fornecedor_cnpj` VARCHAR(20) NOT NULL,
            `fornecedor_nome` VARCHAR(200) NOT NULL,
            `fornecedor_uf` VARCHAR(2) NOT NULL DEFAULT 'SP',
            `data_emissao` DATETIME NOT NULL,
            `valor_total` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `credito_icms` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `credito_pis_cofins` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `credito_ibs_cbs` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `status_manifestacao` ENUM('sem_manifestacao','ciencia_operacao','confirmada','desconhecida','nao_realizada') NOT NULL DEFAULT 'sem_manifestacao',
            `data_manifestacao` DATETIME NULL DEFAULT NULL,
            `justificativa_manifestacao` VARCHAR(255) NULL DEFAULT NULL,
            `estoque_conciliado` TINYINT(1) NOT NULL DEFAULT 0,
            `contas_pagar_gerado` TINYINT(1) NOT NULL DEFAULT 0,
            `itens_json` LONGTEXT NULL,
            `xml_conteudo` LONGTEXT NULL,
            `criado_em` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uk_dfe_inst_chave` (`instituicao_id`, `chave_acesso`),
            KEY `idx_dfe_inst_status` (`instituicao_id`, `status_manifestacao`, `estoque_conciliado`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $logs[] = "[ok] tabela fiscal_dfe_entradas";
        if ($verbose) echo "[ok] tabela fiscal_dfe_entradas\n";

        // 11. Tabela `fiscal_contas_pagar` — Obrigações geradas a partir das NF-es de Entrada
        $pdo->exec("CREATE TABLE IF NOT EXISTS `fiscal_contas_pagar` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `instituicao_id` INT(10) UNSIGNED NOT NULL,
            `dfe_entrada_id` INT(10) UNSIGNED NULL DEFAULT NULL,
            `fornecedor_nome` VARCHAR(200) NOT NULL,
            `fornecedor_cnpj` VARCHAR(20) NULL DEFAULT NULL,
            `numero_documento` VARCHAR(40) NULL DEFAULT NULL,
            `descricao` VARCHAR(255) NOT NULL,
            `valor` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `credito_tributario_estimado` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            `data_vencimento` DATE NOT NULL,
            `data_pagamento` DATE NULL DEFAULT NULL,
            `status` ENUM('pendente','pago','cancelado') NOT NULL DEFAULT 'pendente',
            `criado_em` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_fcp_inst_venc` (`instituicao_id`, `status`, `data_vencimento`),
            KEY `idx_fcp_dfe` (`dfe_entrada_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $logs[] = "[ok] tabela fiscal_contas_pagar";
        if ($verbose) echo "[ok] tabela fiscal_contas_pagar\n";

        // 12. Tabela `fiscal_auditoria` — Trilha Imutável com Hash Encadeado SHA-256
        $pdo->exec("CREATE TABLE IF NOT EXISTS `fiscal_auditoria` (
            `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `instituicao_id` INT(10) UNSIGNED NOT NULL,
            `usuario_id` INT(10) UNSIGNED NULL DEFAULT NULL,
            `usuario_nome` VARCHAR(180) NOT NULL,
            `usuario_cargo` VARCHAR(50) NOT NULL,
            `acao` VARCHAR(80) NOT NULL,
            `entidade_tipo` VARCHAR(50) NOT NULL,
            `entidade_id` INT(10) UNSIGNED NULL DEFAULT NULL,
            `detalhes_json` LONGTEXT NULL,
            `hash_anterior` VARCHAR(64) NOT NULL,
            `hash_integridade` VARCHAR(64) NOT NULL,
            `ip_origem` VARCHAR(45) NULL DEFAULT NULL,
            `criado_em` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_faud_inst_id` (`instituicao_id`, `id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $logs[] = "[ok] tabela fiscal_auditoria";
        if ($verbose) echo "[ok] tabela fiscal_auditoria\n";

        // 13. Backfill inteligente de NCM/CFOP/CSOSN em `produtos` e LC 116/ISS em `servicos`
        $pdo->exec("UPDATE produtos SET
                    ncm = CASE
                        WHEN categoria = 'Ração' THEN '23091000'
                        WHEN categoria = 'Medicamento' THEN '30049099'
                        WHEN categoria = 'Vacina' THEN '30024999'
                        WHEN categoria = 'Higiene & Estética' THEN '33079000'
                        WHEN categoria = 'Acessórios' THEN '42010090'
                        ELSE '23099090'
                    END,
                    cfop_padrao = CASE
                        WHEN categoria IN ('Medicamento', 'Vacina', 'Higiene & Estética') THEN '5405'
                        ELSE '5102'
                    END,
                    csosn_cst = CASE
                        WHEN categoria IN ('Medicamento', 'Vacina', 'Higiene & Estética') THEN '500'
                        ELSE '102'
                    END,
                    cst_pis_cofins = CASE
                        WHEN categoria IN ('Medicamento', 'Vacina', 'Higiene & Estética') THEN '04'
                        ELSE '49'
                    END,
                    fator_conversao_entrada = CASE
                        WHEN categoria = 'Ração' AND (tamanho_embalagem_kg IS NULL OR tamanho_embalagem_kg <= 3) THEN 12.000
                        WHEN categoria = 'Ração' THEN 4.000
                        WHEN categoria IN ('Medicamento', 'Vacina') THEN 10.000
                        ELSE 6.000
                    END
                    WHERE ncm IS NULL OR ncm = ''");

        $pdo->exec("UPDATE servicos SET
                    codigo_servico_lc116 = CASE
                        WHEN nome_servico LIKE '%Banho%' OR nome_servico LIKE '%Tosa%' OR nome_servico LIKE '%Hidrata%' OR nome_servico LIKE '%Unha%' THEN '05.08'
                        ELSE '05.01'
                    END,
                    codigo_tributacao_municipio = CASE
                        WHEN nome_servico LIKE '%Banho%' OR nome_servico LIKE '%Tosa%' OR nome_servico LIKE '%Hidrata%' OR nome_servico LIKE '%Unha%' THEN '0508001'
                        ELSE '0501001'
                    END,
                    cnae_servico = CASE
                        WHEN nome_servico LIKE '%Banho%' OR nome_servico LIKE '%Tosa%' OR nome_servico LIKE '%Hidrata%' OR nome_servico LIKE '%Unha%' THEN '9609208'
                        ELSE '7500100'
                    END,
                    aliquota_iss = CASE
                        WHEN nome_servico LIKE '%Banho%' OR nome_servico LIKE '%Tosa%' OR nome_servico LIKE '%Hidrata%' OR nome_servico LIKE '%Unha%' THEN 2.50
                        ELSE 2.00
                    END
                    WHERE codigo_servico_lc116 IS NULL OR codigo_servico_lc116 = ''");

        $logs[] = "[ok] backfill fiscal de produtos (NCM/CFOP/CSOSN) e servicos (LC 116/ISS)";
        if ($verbose) echo "[ok] backfill fiscal de produtos (NCM/CFOP/CSOSN) e servicos (LC 116/ISS)\n";

        return $logs;
    }
}

if (basename(__FILE__) === basename($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    aplicarMigracaoModuloFiscal($pdo, true);
    echo "✅ Migração do Módulo Fiscal concluída em: " . DB_NAME . "\n";
}
