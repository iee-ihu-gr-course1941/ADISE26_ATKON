<?php
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Illegal request method. Use POST.']);
    exit;
}

require_once __DIR__ . '/../../auth.php';
require_once __DIR__ . '/../../db.php';
require_once __DIR__ . '/../../lobby.php';

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    $mysqli->close();
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'A JSON request body is required.']);
    exit;
}

$userId = (int) $_SESSION['user_id'];
$action = (string) ($input['action'] ?? '');

try {
    if ($action === 'add') {
        $result = addBotToLobby($mysqli, $userId, (string) ($input['difficulty'] ?? ''));
    } elseif ($action === 'remove') {
        $pawn = strtoupper((string) ($input['pawn'] ?? ''));
        removeBotFromLobby($mysqli, $userId, $pawn);
        $result = ['pawn' => $pawn];
    } elseif ($action === 'difficulty') {
        $pawn = strtoupper((string) ($input['pawn'] ?? ''));
        $difficulty = (string) ($input['difficulty'] ?? '');
        changeBotDifficulty($mysqli, $userId, $pawn, $difficulty);
        $result = ['pawn' => $pawn, 'difficulty' => $difficulty];
    } else {
        throw new RuntimeException('action must be add, remove, or difficulty.', 400);
    }

    $mysqli->close();
    http_response_code(200);
    echo json_encode(['success' => true, 'bot' => $result]);
} catch (RuntimeException $e) {
    $mysqli->close();
    http_response_code($e->getCode() ?: 400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    $mysqli->close();
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Database error while managing lobby bots.']);
}
