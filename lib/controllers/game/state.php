<?php
    header('Content-Type: application/json; charset=utf-8');

    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Illegal request method. Use GET.']);
        exit;
    }

    require_once __DIR__ . '/../../auth.php';
    require_once __DIR__ . '/../../db.php';
    require_once __DIR__ . '/../../game.php';

    $gameId = null;
    if (isset($_GET['game_id']) && $_GET['game_id'] !== '') {
        $validatedId = filter_var($_GET['game_id'], FILTER_VALIDATE_INT);
        if ($validatedId === false || $validatedId < 1) {
            $mysqli->close();
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'game_id must be a positive integer.']);
            exit;
        }
        $gameId = $validatedId;
    }

    try {
        $game = getGameStateForUser($mysqli, (int) $_SESSION['user_id'], $gameId);
        $mysqli->close();

        http_response_code(200);
        echo json_encode([
            'success' => true,
            'game' => $game,
        ]);
    } catch (RuntimeException $e) {
        $mysqli->close();
        http_response_code($e->getCode() ?: 400);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    } catch (Throwable $e) {
        $mysqli->close();
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Database error while loading game state.']);
    }
?>
