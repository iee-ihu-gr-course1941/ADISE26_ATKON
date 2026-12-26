<?php

require_once __DIR__ . '/lobbySupport.php';
require_once __DIR__ . '/lobbyAssignColours.php';

function lockHostLobbyForBotManagement(mysqli $mysqli, int $userId): array {
    $stmt = $mysqli->prepare(
        "SELECT g.id, g.host_user_id, g.max_players, g.status
         FROM game_players gp
         INNER JOIN games g ON g.id = gp.game_id
         WHERE gp.user_id = ? AND gp.status = 'active' AND g.status IN ('lobby', 'active')
         LIMIT 1
         FOR UPDATE"
    );
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $lobby = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$lobby) {
        throw new RuntimeException('You are not in an active lobby.', 404);
    }
    if ($lobby['status'] !== 'lobby') {
        throw new RuntimeException('Bot settings cannot be changed after the game starts.', 409);
    }
    if ((int) $lobby['host_user_id'] !== $userId) {
        throw new RuntimeException('Only the host can manage bots.', 403);
    }

    return $lobby;
}

function addBotToLobby(mysqli $mysqli, int $userId, string $difficulty): array {
    if (!in_array($difficulty, ['easy', 'normal', 'hard'], true)) {
        throw new RuntimeException('difficulty must be easy, normal, or hard.', 400);
    }

    $mysqli->begin_transaction();
    try {
        $lobby = lockHostLobbyForBotManagement($mysqli, $userId);
        $gameId = (int) $lobby['id'];
        $maxPlayers = (int) $lobby['max_players'];

        $countStmt = $mysqli->prepare(
            "SELECT COUNT(*) AS player_count
             FROM game_players
             WHERE game_id = ? AND status = 'active'"
        );
        $countStmt->bind_param('i', $gameId);
        $countStmt->execute();
        $playerCount = (int) $countStmt->get_result()->fetch_assoc()['player_count'];
        $countStmt->close();

        if ($playerCount >= $maxPlayers) {
            throw new RuntimeException('This lobby is full.', 409);
        }

        $pawn = assignLobbyColour($mysqli, $gameId, $maxPlayers);
        $config = getPawnStartingConfig($mysqli, $pawn, $maxPlayers);
        $nameStmt = $mysqli->prepare(
            "SELECT bot_name FROM game_players
             WHERE game_id = ? AND player_type = 'bot'"
        );
        $nameStmt->bind_param('i', $gameId);
        $nameStmt->execute();
        $nameResult = $nameStmt->get_result();
        $usedNames = [];
        while ($row = $nameResult->fetch_assoc()) {
            $usedNames[(string) $row['bot_name']] = true;
        }
        $nameStmt->close();

        $number = 1;
        while (isset($usedNames["Bot {$number}"])) {
            $number++;
        }
        $botName = "Bot {$number}";
        $playerType = 'bot';
        $status = 'active';
        $isReady = 1;
        $insert = $mysqli->prepare(
            'INSERT INTO game_players
                (game_id, user_id, player_type, bot_name, bot_difficulty, pawn, x, y, walls_left, is_ready, status, turn_order)
             VALUES (?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $insert->bind_param(
            'issssiiiisi',
            $gameId,
            $playerType,
            $botName,
            $difficulty,
            $pawn,
            $config['x'],
            $config['y'],
            $config['walls_left'],
            $isReady,
            $status,
            $config['turn_order']
        );
        $insert->execute();
        $insert->close();

        $touch = $mysqli->prepare('UPDATE games SET updated_at = CURRENT_TIMESTAMP WHERE id = ?');
        $touch->bind_param('i', $gameId);
        $touch->execute();
        $touch->close();
        $mysqli->commit();

        return ['bot_name' => $botName, 'pawn' => $pawn, 'difficulty' => $difficulty];
    } catch (Throwable $e) {
        $mysqli->rollback();
        throw $e;
    }
}

function removeBotFromLobby(mysqli $mysqli, int $userId, string $pawn): void {
    $mysqli->begin_transaction();
    try {
        $lobby = lockHostLobbyForBotManagement($mysqli, $userId);
        $gameId = (int) $lobby['id'];
        $delete = $mysqli->prepare(
            "DELETE FROM game_players
             WHERE game_id = ? AND pawn = ? AND player_type = 'bot' AND status = 'active'"
        );
        $delete->bind_param('is', $gameId, $pawn);
        $delete->execute();
        $deleted = $delete->affected_rows;
        $delete->close();
        if ($deleted !== 1) {
            throw new RuntimeException('Bot not found in this lobby.', 404);
        }

        $touch = $mysqli->prepare('UPDATE games SET updated_at = CURRENT_TIMESTAMP WHERE id = ?');
        $touch->bind_param('i', $gameId);
        $touch->execute();
        $touch->close();
        $mysqli->commit();
    } catch (Throwable $e) {
        $mysqli->rollback();
        throw $e;
    }
}

function changeBotDifficulty(mysqli $mysqli, int $userId, string $pawn, string $difficulty): void {
    if (!in_array($difficulty, ['easy', 'normal', 'hard'], true)) {
        throw new RuntimeException('difficulty must be easy, normal, or hard.', 400);
    }

    $mysqli->begin_transaction();
    try {
        $lobby = lockHostLobbyForBotManagement($mysqli, $userId);
        $gameId = (int) $lobby['id'];
        $update = $mysqli->prepare(
            "UPDATE game_players
             SET bot_difficulty = ?
             WHERE game_id = ? AND pawn = ? AND player_type = 'bot' AND status = 'active'"
        );
        $update->bind_param('sis', $difficulty, $gameId, $pawn);
        $update->execute();
        $updated = $update->affected_rows;
        $update->close();
        if ($updated < 1) {
            $exists = $mysqli->prepare(
                "SELECT 1 FROM game_players
                 WHERE game_id = ? AND pawn = ? AND player_type = 'bot' AND status = 'active'
                 LIMIT 1"
            );
            $exists->bind_param('is', $gameId, $pawn);
            $exists->execute();
            $found = (bool) $exists->get_result()->fetch_row();
            $exists->close();
            if (!$found) {
                throw new RuntimeException('Bot not found in this lobby.', 404);
            }
        }

        $touch = $mysqli->prepare('UPDATE games SET updated_at = CURRENT_TIMESTAMP WHERE id = ?');
        $touch->bind_param('i', $gameId);
        $touch->execute();
        $touch->close();
        $mysqli->commit();
    } catch (Throwable $e) {
        $mysqli->rollback();
        throw $e;
    }
}
