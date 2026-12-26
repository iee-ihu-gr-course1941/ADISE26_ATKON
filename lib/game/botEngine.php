<?php

require_once __DIR__ . '/gameRules.php';
require_once __DIR__ . '/../BFS.php';
require_once __DIR__ . '/../updateLegalWalls.php';

function isPracticeGamePlayers(array $players): bool {
    foreach ($players as $player) {
        if (
            ($player['player_type'] ?? 'human') === 'bot'
            || (array_key_exists('user_id', $player) && $player['user_id'] === null)
        ) {
            return true;
        }
    }

    return false;
}

function isBotTurn(array $players, ?string $pawn): bool {
    if ($pawn === null) {
        return false;
    }

    foreach ($players as $player) {
        if ($player['pawn'] === $pawn && $player['status'] === 'active') {
            return ($player['player_type'] ?? 'human') === 'bot';
        }
    }

    return false;
}

function getBotBestReplyPathLength(string $pawn, array $players, array $wallMap): ?int {
    $moves = getLegalPawnMoves($pawn, $players, $wallMap);
    if (!$moves) {
        foreach ($players as $player) {
            if ($player['pawn'] === $pawn && $player['status'] === 'active') {
                $path = findPathEdgesToGoal($pawn, (int) $player['x'], (int) $player['y'], $wallMap);
                return $path === null ? null : count($path);
            }
        }
        return null;
    }

    $bestDistance = null;
    foreach ($moves as $move) {
        $path = findPathEdgesToGoal($pawn, $move['x'], $move['y'], $wallMap);
        if ($path !== null) {
            $distance = count($path);
            $bestDistance = $bestDistance === null ? $distance : min($bestDistance, $distance);
        }
    }

    return $bestDistance;
}

function chooseBotAction(string $pawn, string $difficulty, array $players, array $walls): array {
    if (!in_array($difficulty, ['easy', 'normal', 'hard'], true)) {
        throw new RuntimeException('Bot difficulty is invalid.', 500);
    }

    $botIndex = null;
    foreach ($players as $index => $player) {
        if ($player['pawn'] === $pawn && $player['status'] === 'active') {
            $botIndex = $index;
            break;
        }
    }
    if ($botIndex === null) {
        throw new RuntimeException('Active bot player was not found.', 500);
    }

    $wallMap = buildWallMap($walls);
    $legalMoves = getLegalPawnMoves($pawn, $players, $wallMap);
    foreach ($legalMoves as $move) {
        if (hasPawnReachedGoal($pawn, (int) $move['x'], (int) $move['y'])) {
            return ['type' => 'move', 'x' => (int) $move['x'], 'y' => (int) $move['y']];
        }
    }

    $baseDistances = [];
    foreach ($players as $player) {
        if ($player['status'] !== 'active') {
            continue;
        }

        $path = findPathEdgesToGoal(
            (string) $player['pawn'],
            (int) $player['x'],
            (int) $player['y'],
            $wallMap
        );
        if ($path === null) {
            throw new RuntimeException('An active player has no path to their goal.', 500);
        }
        $baseDistances[$player['pawn']] = count($path);
    }

    $opponentPawns = [];
    foreach ($players as $player) {
        if ($player['status'] === 'active' && $player['pawn'] !== $pawn) {
            $opponentPawns[] = (string) $player['pawn'];
        }
    }

    $nearestOpponentDistance = null;
    foreach ($opponentPawns as $opponentPawn) {
        $distance = $baseDistances[$opponentPawn];
        $nearestOpponentDistance = $nearestOpponentDistance === null
            ? $distance
            : min($nearestOpponentDistance, $distance);
    }

    $replyPawn = getNextActiveTurnPawn($players, $pawn);
    $replyBaselineDistance = $difficulty === 'hard'
        && $replyPawn !== null
        && $replyPawn !== $pawn
        ? getBotBestReplyPathLength($replyPawn, $players, $wallMap)
        : null;

    $bestWall = null;
    $bestWallScore = PHP_INT_MIN;
    if ((int) $players[$botIndex]['walls_left'] > 0 && $opponentPawns) {
        $threshold = ['easy' => 2, 'normal' => 1, 'hard' => 1][$difficulty];

        for ($y = 0; $y < QUORIDOR_WALL_GRID_SIZE; $y++) {
            for ($x = 0; $x < QUORIDOR_WALL_GRID_SIZE; $x++) {
                foreach (['H', 'V'] as $orientation) {
                    if (!canPlaceWallWithMap($x, $y, $orientation, $wallMap, $players)) {
                        continue;
                    }

                    $testWallMap = $wallMap;
                    $testWallMap[$orientation][$x][$y] = true;
                    $afterDistances = [];
                    foreach ($players as $player) {
                        if ($player['status'] !== 'active') {
                            continue;
                        }

                        $path = findPathEdgesToGoal(
                            (string) $player['pawn'],
                            (int) $player['x'],
                            (int) $player['y'],
                            $testWallMap
                        );
                        if ($path === null) {
                            continue 2;
                        }
                        $afterDistances[$player['pawn']] = count($path);
                    }

                    $selfPenalty = $afterDistances[$pawn] - $baseDistances[$pawn];
                    if ($difficulty !== 'hard' && $selfPenalty > 0) {
                        continue;
                    }

                    if ($difficulty === 'hard') {
                        $score = 0;
                        foreach ($opponentPawns as $opponentPawn) {
                            if ($baseDistances[$opponentPawn] <= $nearestOpponentDistance + 2) {
                                $score += max(0, $afterDistances[$opponentPawn] - $baseDistances[$opponentPawn]);
                            }
                        }

                        if ($replyBaselineDistance !== null && $replyPawn !== null && $replyPawn !== $pawn) {
                            $replyDistance = getBotBestReplyPathLength($replyPawn, $players, $testWallMap);
                            if ($replyDistance !== null) {
                                $score += 2 * max(0, $replyDistance - $replyBaselineDistance);
                            }
                        }
                        $score -= 3 * $selfPenalty;
                    } else {
                        $score = 0;
                        foreach ($opponentPawns as $opponentPawn) {
                            if ($baseDistances[$opponentPawn] === $nearestOpponentDistance) {
                                $score = max(
                                    $score,
                                    $afterDistances[$opponentPawn] - $baseDistances[$opponentPawn]
                                );
                            }
                        }
                    }

                    if ($score >= $threshold && $score > $bestWallScore) {
                        $bestWallScore = $score;
                        $bestWall = [
                            'type' => 'wall',
                            'x' => $x,
                            'y' => $y,
                            'orientation' => $orientation,
                        ];
                    }
                }
            }
        }
    }

    if ($bestWall !== null) {
        return $bestWall;
    }

    $bestMove = null;
    $bestMoveDistance = PHP_INT_MAX;
    foreach ($legalMoves as $move) {
        $path = findPathEdgesToGoal($pawn, (int) $move['x'], (int) $move['y'], $wallMap);
        if ($path === null) {
            continue;
        }
        $distance = count($path);
        if (
            $distance < $bestMoveDistance
            || ($distance === $bestMoveDistance && $bestMove !== null
                && ($move['y'] < $bestMove['y']
                    || ($move['y'] === $bestMove['y'] && $move['x'] < $bestMove['x'])))
        ) {
            $bestMoveDistance = $distance;
            $bestMove = ['type' => 'move', 'x' => (int) $move['x'], 'y' => (int) $move['y']];
        }
    }

    if ($bestMove === null) {
        throw new RuntimeException('Bot has no legal action.', 500);
    }

    return $bestMove;
}

function applyBotTurnInTransaction(mysqli $mysqli, array &$game, array &$players): bool {
    $pawn = (string) $game['current_turn_pawn'];
    $botIndex = null;
    foreach ($players as $index => $player) {
        if (
            $player['pawn'] === $pawn
            && $player['status'] === 'active'
            && ($player['player_type'] ?? 'human') === 'bot'
        ) {
            $botIndex = $index;
            break;
        }
    }
    if ($botIndex === null || $game['status'] !== 'active') {
        return false;
    }

    $bot = $players[$botIndex];
    $difficulty = (string) $bot['bot_difficulty'];
    $gameId = (int) $game['id'];
    $wallsStmt = $mysqli->prepare(
        'SELECT x, y, orientation FROM game_walls WHERE game_id = ? ORDER BY id ASC'
    );
    $wallsStmt->bind_param('i', $gameId);
    $wallsStmt->execute();
    $wallsResult = $wallsStmt->get_result();
    $walls = [];
    while ($wall = $wallsResult->fetch_assoc()) {
        $walls[] = [
            'x' => (int) $wall['x'],
            'y' => (int) $wall['y'],
            'orientation' => $wall['orientation'],
        ];
    }
    $wallsStmt->close();

    $action = chooseBotAction($pawn, $difficulty, $players, $walls);
    if ($action['type'] === 'move') {
        $move = $mysqli->prepare(
            'UPDATE game_players SET x = ?, y = ?, missed_turns = 0 WHERE id = ?'
        );
        $move->bind_param('iii', $action['x'], $action['y'], $bot['id']);
        $move->execute();
        $move->close();
        $players[$botIndex]['x'] = $action['x'];
        $players[$botIndex]['y'] = $action['y'];
        $players[$botIndex]['missed_turns'] = 0;

        if (hasPawnReachedGoal($pawn, $action['x'], $action['y'])) {
            $finish = $mysqli->prepare(
                "UPDATE games SET status = 'finished', winner_pawn = ?, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?"
            );
            $finish->bind_param('si', $pawn, $gameId);
            $finish->execute();
            $finish->close();
            $game['status'] = 'finished';
            $game['winner_pawn'] = $pawn;
        }
    } else {
        $insertWall = $mysqli->prepare(
            'INSERT INTO game_walls (game_id, x, y, orientation) VALUES (?, ?, ?, ?)'
        );
        $insertWall->bind_param('iiis', $gameId, $action['x'], $action['y'], $action['orientation']);
        $insertWall->execute();
        $insertWall->close();

        $updatePlayer = $mysqli->prepare(
            'UPDATE game_players SET walls_left = walls_left - 1, missed_turns = 0 WHERE id = ?'
        );
        $updatePlayer->bind_param('i', $bot['id']);
        $updatePlayer->execute();
        $updatePlayer->close();
        $players[$botIndex]['walls_left']--;
        $players[$botIndex]['missed_turns'] = 0;
    }

    if ($game['status'] === 'active') {
        $nextPawn = getNextActiveTurnPawn($players, $pawn);
        if ($nextPawn === null) {
            throw new RuntimeException('No active player is available after the bot turn.', 500);
        }
        $turn = $mysqli->prepare(
            'UPDATE games
             SET current_turn_pawn = ?, turn_started_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
             WHERE id = ?'
        );
        $turn->bind_param('si', $nextPawn, $gameId);
        $turn->execute();
        $turn->close();
        $game['current_turn_pawn'] = $nextPawn;
        $game['turn_started_ts'] = (int) $game['now_ts'];
        updateLegalWalls($mysqli, $gameId);
    }

    return true;
}
