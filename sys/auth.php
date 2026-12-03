<?php
ob_start();
session_start();
require 'conexao.php';
require_once __DIR__ . '/includes/unidades.php';

$isAjax = (
    strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
    || stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false
    || !empty($_POST['ajax'])
);

$responderErro = static function (string $codigo, string $mensagem) use ($isAjax): void {
    if ($isAjax) {
        ob_clean();
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success' => false,
            'erro'    => $codigo,
            'message' => $mensagem,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    header("Location: login.php?erro=" . urlencode($codigo));
    exit;
};

$extrairSaudacaoNome = static function (string $nomeCompleto): string {
    $partes = preg_split('/\s+/', trim($nomeCompleto)) ?: [];
    if (empty($partes)) {
        return 'Usuário';
    }
    $p0 = $partes[0];
    if (in_array(mb_strtolower($p0, 'UTF-8'), ['dr.', 'dra.', 'dr', 'dra', 'sr.', 'sra.'], true) && !empty($partes[1])) {
        return $p0 . ' ' . $partes[1];
    }
    return $p0;
};

$emailRaw = $_POST['email'] ?? '';
$email = is_string($emailRaw) ? filter_var(trim($emailRaw), FILTER_SANITIZE_EMAIL) : '';
$senha_digitada = $_POST['senha'] ?? '';

try {
    if ($email && $senha_digitada) {
        // 1. ADICIONADO: Coluna 'precisa_mudar_senha' incluída na busca
        //    + status da instituição (lojas bloqueadas não fazem login)
        $stmt = $pdo->prepare("SELECT u.id, u.nome, u.email, u.senha_hash, u.cargo, u.instituicao_id, u.precisa_mudar_senha, u.acesso_rede,
                                      i.ativo AS instituicao_ativa,
                                      COALESCE(NULLIF(i.nome_unidade, ''), i.nome_fantasia) AS nome_unidade_atual
                               FROM usuarios u
                               LEFT JOIN instituicoes i ON i.id = u.instituicao_id
                               WHERE u.email = ? AND u.ativo = 1");
        $stmt->execute([$email]);
        $usuario = $stmt->fetch();

        if ($usuario && password_verify($senha_digitada, $usuario['senha_hash'])) {

            // Salva os dados vitais na sessão
            $_SESSION['usuario_id'] = $usuario['id'];
            $_SESSION['usuario_nome'] = $usuario['nome'];
            $_SESSION['usuario_cargo'] = $usuario['cargo'];
            $_SESSION['usuario_acesso_rede'] = (int)($usuario['acesso_rede'] ?? 0);
            $_SESSION['instituicao_id'] = $usuario['instituicao_id'];

            // Multi-unidade: resolve as unidades permitidas (origem + vínculos + rede)
            // e define a unidade ativa. Instituição bloqueada pelo Admin do SaaS só
            // impede o login se NÃO restar nenhuma unidade ativa para o usuário.
            if (!empty($usuario['instituicao_id'])) {
                if (!definirContextoUnidades($pdo, (int)$usuario['id'], (int)$usuario['instituicao_id'])) {
                    session_unset();
                    $responderErro('bloqueado', 'Acesso suspenso: esta loja está bloqueada. Entre em contato com o suporte.');
                }
            }

            // === 2. TRAVA DE SEGURANÇA: TROCA DE SENHA OBRIGATÓRIA ===
            // Se o gerente resetou a senha, intercepta o login aqui e bloqueia
            $destino = 'dashboard.php';
            $forcarTroca = false;
            if ((int)$usuario['precisa_mudar_senha'] === 1) {
                $_SESSION['forcar_troca'] = true; // Cria uma autorização temporária
                $destino = 'trocar_senha_obrigatorio.php';
                $forcarTroca = true;
            } else {
                // Lógica de Redirecionamento (RBAC) - Só passa se não precisar trocar a senha
                switch ($usuario['cargo']) {
                    case 'Admin':
                        $destino = 'dashboard_super.php';
                        break;
                    case 'Gerente':
                        $destino = 'dashboard_gerente.php';
                        break;
                    case 'Contador':
                        $destino = 'fiscal.php?tab=contador';
                        break;
                    default:
                        // Atendentes, Tosadores, Veterinários
                        $destino = 'dashboard.php';
                        break;
                }
            }

            if ($isAjax) {
                $unidadeNome = trim((string)($_SESSION['unidade_ativa_nome'] ?? $_SESSION['instituicao_nome'] ?? $usuario['nome_unidade_atual'] ?? ''));
                ob_clean();
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'success'       => true,
                    'redirect'      => $destino,
                    'nome'          => (string)$usuario['nome'],
                    'saudacao_nome' => $extrairSaudacaoNome((string)$usuario['nome']),
                    'cargo'         => (string)$usuario['cargo'],
                    'unidade'       => $unidadeNome,
                    'forcar_troca'  => $forcarTroca,
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }

            header("Location: {$destino}");
            exit;

        } else {
            // Senha ou e-mail errados
            $responderErro('1', 'E-mail ou senha incorretos.');
        }
    } else {
        // Campos vazios
        $responderErro('vazio', 'Informe seu e-mail e sua senha para entrar.');
    }
} catch (\Throwable $th) {
    $responderErro('sistema', 'Erro temporário ao validar o login. Tente novamente.');
}

ob_end_flush();
?>
