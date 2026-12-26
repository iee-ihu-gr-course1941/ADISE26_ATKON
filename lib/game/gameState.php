<?php

require_once __DIR__ . '/gameRules.php';
require_once __DIR__ . '/../updateLegalWalls.php';
require_once __DIR__ . '/../lobby/lobbyAssignColours.php';
require_once __DIR__ . '/botEngine.php';

const QUORIDOR_TURN_SECONDS = 30;
const QUORIDOR_MAX_MISSED_TURNS = 2;

function fetchGameRow(mysqli $mysqli, int $gameId, bool $forUpdate = false): ?array {
    $sql = 'SELECT
                id,
                room_code,
                host_user_id,
                max_players,
                is_public,
                status,
                current_turn_pawn,
                winner_pawn,
                UNIX_TIMESTAMP(COALESCE(turn_started_at, updated_at)) AS turn_started_ts,
                UNIX_TIMESTAMP(CURRENT_TIMESTAMP) AS now_ts
            FROM games
            WHERE id = ?
            LIMIT 1';

    if ($forUpdate) {
        $sql .= ' FOR UPDATE';
    }

    $stmt = $mysqli->prepare($sql);
    $stmt->bind_param('i', $gameId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $row ?: null;
}

function fetchGamePlayers(mysqli $mysqli, int $gameId, bool $forUpdate = false): array {
    $sql = 'SELECT
                gp.id,
                gp.user_id,
                COALESCE(u.username, gp.bot_name) AS username,
                gp.player_type,
                gp.bot_difficulty,
                gp.pawn,
                gp.x,
                gp.y,
                gp.walls_left,
                gp.status,
                gp.missed_turns,
                gp.turn_order
            FROM game_players gp
            LEFT JOIN users u ON u.id = gp.user_id
            WHERE gp.game_id = ?
            ORDER BY gp.turn_order ASC';

    if ($forUpdate) {
        $sql .= ' FOR UPDATE';
    }

    $stmt = $mysqli->prepare($sql);
    $stmt->bind_param('i', $gameId);
    $stmt->execute();
    $result = $stmt->get_result();
    $players = [];

    while ($row = $result->fetch_assoc()) {
        $players[] = [
            'id' => (int) $row['id'],
            'user_id' => $row['user_id'] === null ? null : (int) $row['user_id'],
            'username' => $row['username'],
            'player_type' => $row['player_type'],
            'bot_difficulty' => $row['bot_difficulty'],
            'pawn' => $row['pawn'],
            'x' => (int) $row['x'],
            'y' => (int) $row['y'],
            'walls_left' => (int) $row['walls_left'],
            'status' => $row['status'],
            'missed_turns' => (int) $row['missed_turns'],
            'turn_order' => (int) $row['turn_order'],
        ];
    }

    $stmt->close();
    return $players;
}

function fetchGameWalls(mysqli $mysqli, int $gameId): array {
    $stmt = $mysqli->prepare(
        'SELECT x, y, orientation
         FROM game_walls
         WHERE game_id = ?
         ORDER BY id ASC'
    );
    $stmt->bind_param('i', $gameId);
    $stmt->execute();
    $result = $stmt->get_result();
    $walls = [];

    while ($row = $result->fetch_assoc()) {
        $walls[] = [
            'x' => (int) $row['x'],
            'y' => (int) $row['y'],
            'orientation' => $row['orientation'],
        ];
    }

    $stmt->close();
    return $walls;
}

function findUserActiveGameId(mysqli $mysqli, int $userId): ?int {
    $stmt = $mysqli->prepare(
        "SELECT g.id
         FROM game_players gp
         INNER JOIN games g ON g.id = gp.game_id
         WHERE gp.user_id = ? AND gp.status = 'active' AND g.status = 'active'
         LIMIT 1"
    );
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $row ? (int) $row['id'] : null;
}

function userBelongsToGame(mysqli $mysqli, int $gameId, int $userId): bool {
    $stmt = $mysqli->prepare(
        'SELECT 1
         FROM game_players
         WHERE game_id = ? AND user_id = ?
         LIMIT 1'
    );
    $stmt->bind_param('ii', $gameId, $userId);
    $stmt->execute();
    $exists = (bool) $stmt->get_result()->fetch_row();
    $stmt->close();

    return $exists;
}

function incrementUserStat(mysqli $mysqli, int $userId, string $column): void {
    if ($column !== 'wins' && $column !== 'losses') {
        throw new RuntimeException('Invalid stat column.', 500);
    }

    $stmt = $mysqli->prepare("UPDATE users SET {$column} = {$column} + 1 WHERE id = ?");
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $stmt->close();
}

function getActivePlayersList(array $players): array {
    $active = [];
    foreach ($players as $player) {
        if ($player['status'] === 'active') {
            $active[] = $player;
        }
    }
    return $active;
}

function hasGameWallSlots(mysqli $mysqli, int $gameId): bool {
    $stmt = $mysqli->prepare(
        'SELECT 1
         FROM game_wall_slots
         WHERE game_id = ?
         LIMIT 1'
    );
    $stmt->bind_param('i', $gameId);
    $stmt->execute();
    $exists = (bool) $stmt->get_result()->fetch_row();
    $stmt->close();

    return $exists;
}

function clearKickVotesForPawn(mysqli $mysqli, int $gameId, string $pawn): void {
    $stmt = $mysqli->prepare(
        'DELETE FROM game_kick_votes
         WHERE game_id = ? AND (target_pawn = ? OR voter_pawn = ?)'
    );
    $stmt->bind_param('iss', $gameId, $pawn, $pawn);
    $stmt->execute();
    $stmt->close();
}

function applyTurnTimeoutsInTransaction(mysqli $mysqli, array &$game, array &$players): bool {
    if ($game['status'] !== 'active') {
        return false;
    }

    $turnStartedTs = (int) $game['turn_started_ts'];
    $nowTs = (int) $game['now_ts'];

    if ($nowTs - $turnStartedTs < QUORIDOR_TURN_SECONDS) {
        return false;
    }

    $recordStats = !isPracticeGamePlayers($players);
    $gameId = (int) $game['id'];
    $changed = false;
    $needsWallUpdate = false;

    while ($game['status'] === 'active' && ($nowTs - $turnStartedTs) >= QUORIDOR_TURN_SECONDS) {
        $changed = true;
        $turnStartedTs += QUORIDOR_TURN_SECONDS;
        $currentPawn = (string) $game['current_turn_pawn'];

        $currentIndex = null;
        foreach ($players as $index => $player) {
            if ($player['pawn'] === $currentPawn && $player['status'] === 'active') {
                $currentIndex = $index;
                break;
            }
        }

        if ($currentIndex === null) {
            $remainingActive = getActivePlayersList($players);
            if (count($remainingActive) === 1) {
                $winner = $remainingActive[0];
                $game['status'] = 'finished';
                $game['winner_pawn'] = $winner['pawn'];
                $finishStmt = $mysqli->prepare(
                    "UPDATE games
                     SET status = 'finished', winner_pawn = ?, turn_started_at = FROM_UNIXTIME(?), updated_at = CURRENT_TIMESTAMP
                     WHERE id = ?"
                );
                $finishStmt->bind_param('sii', $winner['pawn'], $turnStartedTs, $gameId);
                $finishStmt->execute();
                $finishStmt->close();
                if ($recordStats) {
                    incrementUserStat($mysqli, (int) $winner['user_id'], 'wins');
                }
                break;
            }

            if (count($remainingActive) === 0) {
                $game['status'] = 'finished';
                $game['winner_pawn'] = null;
                $finishStmt = $mysqli->prepare(
                    "UPDATE games
                     SET status = 'finished', winner_pawn = NULL, turn_started_at = FROM_UNIXTIME(?), updated_at = CURRENT_TIMESTAMP
                     WHERE id = ?"
                );
                $finishStmt->bind_param('ii', $turnStartedTs, $gameId);
                $finishStmt->execute();
                $finishStmt->close();
                break;
            }

            $game['current_turn_pawn'] = getNextActiveTurnPawn($players, $currentPawn);
            continue;
        }

        if (($players[$currentIndex]['player_type'] ?? 'human') === 'bot') {
            applyBotTurnInTransaction($mysqli, $game, $players);
            return true;
        }

        $players[$currentIndex]['missed_turns'] = (int) $players[$currentIndex]['missed_turns'] + 1;
        $missedTurns = $players[$currentIndex]['missed_turns'];

        if ($missedTurns >= QUORIDOR_MAX_MISSED_TURNS) {
            $players[$currentIndex]['status'] = 'kicked';
            $players[$currentIndex]['walls_left'] = 0;

            $kickStmt = $mysqli->prepare(
                "UPDATE game_players
                 SET status = 'kicked', walls_left = 0, missed_turns = ?
                 WHERE game_id = ? AND pawn = ?"
            );
            $kickStmt->bind_param('iis', $missedTurns, $gameId, $currentPawn);
            $kickStmt->execute();
            $kickStmt->close();

            if ($recordStats) {
                incrementUserStat($mysqli, (int) $players[$currentIndex]['user_id'], 'losses');
            }
            clearKickVotesForPawn($mysqli, $gameId, $currentPawn);

            $remainingActive = getActivePlayersList($players);
            if (count($remainingActive) === 1) {
                $winner = $remainingActive[0];
                $game['status'] = 'finished';
                $game['winner_pawn'] = $winner['pawn'];

                $finishStmt = $mysqli->prepare(
                    "UPDATE games
                     SET status = 'finished', winner_pawn = ?, turn_started_at = FROM_UNIXTIME(?), updated_at = CURRENT_TIMESTAMP
                     WHERE id = ?"
                );
                $finishStmt->bind_param('sii', $winner['pawn'], $turnStartedTs, $gameId);
                $finishStmt->execute();
                $finishStmt->close();

                if ($recordStats) {
                    incrementUserStat($mysqli, (int) $winner['user_id'], 'wins');
                }
                break;
            }

            if (count($remainingActive) === 0) {
                $game['status'] = 'finished';
                $game['winner_pawn'] = null;

                $finishStmt = $mysqli->prepare(
                    "UPDATE games
                     SET status = 'finished', winner_pawn = NULL, turn_started_at = FROM_UNIXTIME(?), updated_at = CURRENT_TIMESTAMP
                     WHERE id = ?"
                );
                $finishStmt->bind_param('ii', $turnStartedTs, $gameId);
                $finishStmt->execute();
                $finishStmt->close();
                break;
            }

            $needsWallUpdate = true;
            $game['current_turn_pawn'] = getNextActiveTurnPawn($players, $currentPawn);
        } else {
            $missStmt = $mysqli->prepare(
                'UPDATE game_players
                 SET missed_turns = ?
                 WHERE game_id = ? AND pawn = ?'
            );
            $missStmt->bind_param('iis', $missedTurns, $gameId, $currentPawn);
            $missStmt->execute();
            $missStmt->close();

            $game['current_turn_pawn'] = getNextActiveTurnPawn($players, $currentPawn);
        }
    }

    $game['turn_started_ts'] = $turnStartedTs;

    if ($changed && $game['status'] === 'active') {
        $nextPawn = (string) $game['current_turn_pawn'];
        $updateGameStmt = $mysqli->prepare(
            'UPDATE games
             SET current_turn_pawn = ?, turn_started_at = FROM_UNIXTIME(?), updated_at = CURRENT_TIMESTAMP
             WHERE id = ?'
        );
        $updateGameStmt->bind_param('sii', $nextPawn, $turnStartedTs, $gameId);
        $updateGameStmt->execute();
        $updateGameStmt->close();

        if ($needsWallUpdate) {
            updateLegalWalls($mysqli, $gameId);
        }
    }

    return $changed;
}

function buildGameStatePayload(
    mysqli $mysqli,
    array $game,
    array $players,
    array $walls,
    int $viewerUserId,
    ?array $precomputedLegalWalls = null
): array {
    $viewerPlayer = null;
    $formattedPlayers = [];

    foreach ($players as $player) {
        if ((int) $player['user_id'] === $viewerUserId) {
            $viewerPlayer = $player;
        }

        $formattedPlayers[] = [
            'user_id' => $player['user_id'] === null ? null : (int) $player['user_id'],
            'username' => $player['username'],
            'is_bot' => ($player['player_type'] ?? 'human') === 'bot',
            'pawn' => $player['pawn'],
            'colour' => getLobbyColourName($player['pawn']),
            'x' => (int) $player['x'],
            'y' => (int) $player['y'],
            'walls_left' => (int) $player['walls_left'],
            'status' => $player['status'],
            'missed_turns' => (int) $player['missed_turns'],
            'turn_order' => (int) $player['turn_order'],
        ];
    }

    $isActiveGame = $game['status'] === 'active';
    $myPawn = $viewerPlayer ? $viewerPlayer['pawn'] : null;
    $myStatus = $viewerPlayer ? $viewerPlayer['status'] : null;
    $isMyTurn = $isActiveGame
        && $viewerPlayer !== null
        && $myStatus === 'active'
        && $game['current_turn_pawn'] === $myPawn;

    $legalMoves = [];
    $legalWalls = [];

    if ($isMyTurn) {
        $wallMap = buildWallMap($walls);
        $legalMoves = getLegalPawnMoves($myPawn, $players, $wallMap);

        if ((int) $viewerPlayer['walls_left'] > 0) {
            if ($precomputedLegalWalls !== null) {
                $legalWalls = $precomputedLegalWalls;
            } else {
                $legalWalls = getLegalWallSlots($mysqli, (int) $game['id']);
                if (!$legalWalls && !hasGameWallSlots($mysqli, (int) $game['id'])) {
                    $legalWalls = updateLegalWalls($mysqli, (int) $game['id']);
                }
            }
        }
    }

    $turnSecondsLeft = 0;
    if ($isActiveGame) {
        $elapsed = max(0, (int) $game['now_ts'] - (int) $game['turn_started_ts']);
        $turnSecondsLeft = max(0, QUORIDOR_TURN_SECONDS - $elapsed);
    }

    return [
        'id' => (int) $game['id'],
        'room_code' => $game['room_code'],
        'host_user_id' => (int) $game['host_user_id'],
        'max_players' => (int) $game['max_players'],
        'is_public' => (bool) $game['is_public'],
        'status' => $game['status'],
        'is_practice' => isPracticeGamePlayers($players),
        'current_turn_pawn' => $game['current_turn_pawn'],
        'winner_pawn' => $game['winner_pawn'],
        'turn_duration_seconds' => QUORIDOR_TURN_SECONDS,
        'turn_seconds_left' => $turnSecondsLeft,
        'max_missed_turns' => QUORIDOR_MAX_MISSED_TURNS,
        'my_pawn' => $myPawn,
        'my_status' => $myStatus,
        'is_my_turn' => $isMyTurn,
        'players' => $formattedPlayers,
        'walls' => $walls,
        'legal_moves' => $legalMoves,
        'legal_walls' => $legalWalls,
    ];
}

function getGameStateForUser(mysqli $mysqli, int $userId, ?int $requestedGameId = null): array {
    if ($requestedGameId !== null) {
        if (!userBelongsToGame($mysqli, $requestedGameId, $userId)) {
            throw new RuntimeException('Game not found or access denied.', 404);
        }
        $gameId = $requestedGameId;
    } else {
        $gameId = findUserActiveGameId($mysqli, $userId);
        if ($gameId === null) {
            throw new RuntimeException('No active game found.', 404);
        }
    }

    $game = fetchGameRow($mysqli, $gameId, false);
    if (!$game || $game['status'] === 'lobby') {
        throw new RuntimeException('Game is not active.', 404);
    }

    $players = fetchGamePlayers($mysqli, $gameId, false);
    $botTurn = isBotTurn($players, $game['current_turn_pawn']);
    $turnExpired = ((int) $game['now_ts'] - (int) $game['turn_started_ts']) >= QUORIDOR_TURN_SECONDS;

    if ($game['status'] === 'active' && ($botTurn || $turnExpired)) {
        $mysqli->begin_transaction();
        try {
            $lockedGame = fetchGameRow($mysqli, $gameId, true);
            if (!$lockedGame) {
                throw new RuntimeException('Game not found.', 404);
            }
            $lockedPlayers = fetchGamePlayers($mysqli, $gameId, true);
            $botActed = applyBotTurnInTransaction($mysqli, $lockedGame, $lockedPlayers);
            if (!$botActed) {
                applyTurnTimeoutsInTransaction($mysqli, $lockedGame, $lockedPlayers);
            }
            $mysqli->commit();
            $game = $lockedGame;
            $players = $lockedPlayers;
        } catch (Throwable $e) {
            $mysqli->rollback();
            throw $e;
        }
    }

    $walls = fetchGameWalls($mysqli, $gameId);
    return buildGameStatePayload($mysqli, $game, $players, $walls, $userId);
}
