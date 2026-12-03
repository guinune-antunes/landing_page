<?php
session_start();
require_once 'conexao.php';
require_once __DIR__ . '/includes/unidades.php';
header('Content-Type: application/json; charset=utf-8');

// Segurança: Usuário autenticado
if (empty($_SESSION['usuario_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Sessão expirada. Faça login novamente.']);
    exit;
}

$id_loja = (int)($_SESSION['instituicao_id'] ?? 0);
$ids_permitidas = obterInstituicoesClientes($pdo, $id_loja);
if (empty($ids_permitidas) && $id_loja > 0) {
    $ids_permitidas = [$id_loja];
}
$raw = file_get_contents('php://input');
$data = json_decode($raw, true);

$idOp = (int)($data['id'] ?? 0);
$status = trim($data['status'] ?? 'Venda Fechada');

$statusPermitidos = ['Pendente', 'Venda Fechada', 'Cancelado'];
if (!$idOp || !in_array($status, $statusPermitidos, true)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Parâmetros inválidos.']);
    exit;
}

try {
    $inLojas = implode(',', array_map('intval', $ids_permitidas));
    $sql = "UPDATE oportunidades_venda SET status = ? WHERE id = ? AND instituicao_id IN ({$inLojas})";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$status, $idOp]);

    if ($stmt->rowCount() > 0) {
        echo json_encode(['success' => true, 'message' => 'Oportunidade atualizada com sucesso!']);
    } else {
        // Verifica se o registro já tinha o mesmo status dentro das unidades permitidas
        $stCheck = $pdo->prepare("SELECT id FROM oportunidades_venda WHERE id = ? AND instituicao_id IN ({$inLojas}) LIMIT 1");
        $stCheck->execute([$idOp]);
        if ($stCheck->fetchColumn()) {
            echo json_encode(['success' => true, 'message' => 'Oportunidade já estava com este status.']);
        } else {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Oportunidade não encontrada na sua unidade/rede.']);
        }
    }
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Erro ao atualizar oportunidade: ' . $e->getMessage()]);
}

