<?php

require_once __DIR__ . '/lobbySupport.php';
require_once __DIR__ . '/../updateLegalWalls.php';

function startLobby(mysqli $mysqli, int $userId): array {
    cleanupExpiredLobbies($mysqli);
    $mysqli->begin_transaction();

    try {
        $userStmt = $mysqli->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE');
        $userStmt->bind_param('i', $userId);
        $userStmt->execute();
        $userExists = $userStmt->get_result()->fetch_assoc();
        $userStmt->close();

        if (!$userExists) {
            throw new RuntimeException('Authenticated user was not found.', 401);
        }

        $membershipStmt = $mysqli->prepare(
            "SELECT g.id, g.room_code, g.host_user_id, g.max_players, g.status
             FROM game_players gp
             INNER JOIN games g ON g.id = gp.game_id
             WHERE gp.user_id = ? AND gp.status = 'active' AND g.status IN ('lobby', 'active')
             LIMIT 1
             FOR UPDATE"
        );
        $membershipStmt->bind_param('i', $userId);
        $membershipStmt->execute();
        $membership = $membershipStmt->get_result()->fetch_assoc();
        $membershipStmt->close();

        if (!$membership) {
            throw new RuntimeException('You are not in an active lobby.', 404);
        }

        if ($membership['status'] !== 'lobby') {
            throw new RuntimeException('This game has already started.', 409);
        }

        if ((int) $membership['host_user_id'] !== $userId) {
            throw new RuntimeException('Only the host can start the game.', 403);
        }

        $gameId = (int) $membership['id'];
        $maxPlayers = (int) $membership['max_players'];

        $playersStmt = $mysqli->prepare(
            "SELECT user_id, pawn, turn_order
             FROM game_players
             WHERE game_id = ? AND status = 'active'
             ORDER BY turn_order ASC
             FOR UPDATE"
        );
        $playersStmt->bind_param('i', $gameId);
        $playersStmt->execute();
        $playersResult = $playersStmt->get_result();
        $players = [];

        while ($player = $playersResult->fetch_assoc()) {
            $players[] = $player;
        }
        $playersStmt->close();

        $playerCount = count($players);
        if ($playerCount !== $maxPlayers) {
            throw new RuntimeException('Cannot start the game until all player slots are filled.', 409);
        }

        $startingPawn = $players[0]['pawn'];

        $updateGame = $mysqli->prepare(
            "UPDATE games
             SET status = 'active', current_turn_pawn = ?, turn_started_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
             WHERE id = ?"
        );
        $updateGame->bind_param('si', $startingPawn, $gameId);
        $updateGame->execute();
        $updateGame->close();

        initGameWallSlots($mysqli, $gameId);

        $mysqli->commit();

        return [
            'id' => $gameId,
            'room_code' => $membership['room_code'],
            'host_user_id' => $userId,
            'max_players' => $maxPlayers,
            'player_count' => $playerCount,
            'status' => 'active',
            'current_turn_pawn' => $startingPawn,
        ];
    } catch (Throwable $e) {
        $mysqli->rollback();
        throw $e;
    }
}
