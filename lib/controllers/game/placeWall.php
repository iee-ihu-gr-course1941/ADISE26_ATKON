<?php
    header('Content-Type: application/json; charset=utf-8');

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Illegal request method. Use POST.']);
        exit;
    }

    require_once __DIR__ . '/../../auth.php';
    require_once __DIR__ . '/../../db.php';
    require_once __DIR__ . '/../../game.php';

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $mysqli->close();
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Request body must be valid JSON.']);
        exit;
    }

    if (
        !array_key_exists('x', $input)
        || !array_key_exists('y', $input)
        || !array_key_exists('orientation', $input)
        || is_bool($input['x'])
        || is_bool($input['y'])
        || !is_string($input['orientation'])
    ) {
        $mysqli->close();
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'x, y, and orientation are required.']);
        exit;
    }

    $x = filter_var($input['x'], FILTER_VALIDATE_INT);
    $y = filter_var($input['y'], FILTER_VALIDATE_INT);
    $orientation = strtoupper(trim($input['orientation']));
    if ($x === false || $y === false || ($orientation !== 'H' && $orientation !== 'V')) {
        $mysqli->close();
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Provide integer x, y and orientation H or V.']);
        exit;
    }

    $gameId = null;
    if (array_key_exists('game_id', $input) && $input['game_id'] !== null) {
        if (is_bool($input['game_id'])) {
            $mysqli->close();
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'game_id must be a positive integer.']);
            exit;
        }
        $validatedId = filter_var($input['game_id'], FILTER_VALIDATE_INT);
        if ($validatedId === false || $validatedId < 1) {
            $mysqli->close();
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'game_id must be a positive integer.']);
            exit;
        }
        $gameId = $validatedId;
    }

    try {
        $game = performWallPlacement($mysqli, (int) $_SESSION['user_id'], $x, $y, $orientation, $gameId);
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
        echo json_encode(['success' => false, 'error' => 'Database error while placing wall.']);
    }
?>
