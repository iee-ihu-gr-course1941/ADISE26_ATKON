<?php

require_once __DIR__ . '/gameState.php';
require_once __DIR__ . '/../BFS.php';

function resolveLockedActiveGame(mysqli $mysqli, int $userId, ?int $requestedGameId = null): array {
    $gameId = $requestedGameId ?? findUserActiveGameId($mysqli, $userId);
    if ($gameId === null) {
        throw new RuntimeException('You are not in an active game.', 404);
    }

    $game = fetchGameRow($mysqli, $gameId, true);
    if (!$game) {
        throw new RuntimeException('Game not found.', 404);
    }

    $players = fetchGamePlayers($mysqli, $gameId, true);
    $viewerIndex = null;
    foreach ($players as $index => $player) {
        if ((int) $player['user_id'] === $userId) {
            $viewerIndex = $index;
            break;
        }
    }

    if ($viewerIndex === null) {
        throw new RuntimeException('You are not a participant in this game.', 403);
    }

    if ($game['status'] !== 'active') {
        throw new RuntimeException('This game is not active.', 409);
    }

    $botActed = applyBotTurnInTransaction($mysqli, $game, $players);
    $timeoutChanged = $botActed ? false : applyTurnTimeoutsInTransaction($mysqli, $game, $players);

    return [
        'game' => $game,
        'players' => $players,
        'viewer_index' => $viewerIndex,
        'commit_mutations' => $botActed || $timeoutChanged,
    ];
}

function finalizeOrRollbackBeforeError(mysqli $mysqli, bool $timedOut, bool &$transactionOpen): void {
    if (!$transactionOpen) {
        return;
    }

    if ($timedOut) {
        $mysqli->commit();
    } else {
        $mysqli->rollback();
    }

    $transactionOpen = false;
}

function performPawnMove(mysqli $mysqli, int $userId, int $targetX, int $targetY, ?int $requestedGameId = null): array {
    if (!isWithinBoard($targetX, $targetY)) {
        throw new RuntimeException('Target coordinates are out of bounds.', 400);
    }

    $mysqli->begin_transaction();
    $transactionOpen = true;

    try {
        $context = resolveLockedActiveGame($mysqli, $userId, $requestedGameId);
        $game = $context['game'];
        $players = $context['players'];
        $viewerIndex = $context['viewer_index'];
        $timedOut = $context['commit_mutations'];
        $viewer = $players[$viewerIndex];
        $recordStats = !isPracticeGamePlayers($players);

        if ($game['status'] !== 'active') {
            finalizeOrRollbackBeforeError($mysqli, $timedOut, $transactionOpen);
            throw new RuntimeException('This game has already finished.', 409);
        }

        if ($viewer['status'] !== 'active') {
            finalizeOrRollbackBeforeError($mysqli, $timedOut, $transactionOpen);
            throw new RuntimeException('You are no longer active in this game.', 409);
        }

        if ($game['current_turn_pawn'] !== $viewer['pawn']) {
            finalizeOrRollbackBeforeError($mysqli, $timedOut, $transactionOpen);
            throw new RuntimeException('It is not your turn.', 409);
        }

        $gameId = (int) $game['id'];
        $myPawn = (string) $viewer['pawn'];
        $walls = fetchGameWalls($mysqli, $gameId);
        $wallMap = buildWallMap($walls);

        if (!isLegalPawnMove($myPawn, $targetX, $targetY, $players, $wallMap)) {
            finalizeOrRollbackBeforeError($mysqli, $timedOut, $transactionOpen);
            throw new RuntimeException('Illegal pawn move.', 400);
        }

        $moveStmt = $mysqli->prepare(
            'UPDATE game_players
             SET x = ?, y = ?, missed_turns = 0
             WHERE game_id = ? AND pawn = ?'
        );
        $moveStmt->bind_param('iiis', $targetX, $targetY, $gameId, $myPawn);
        $moveStmt->execute();
        $moveStmt->close();

        $players[$viewerIndex]['x'] = $targetX;
        $players[$viewerIndex]['y'] = $targetY;
        $players[$viewerIndex]['missed_turns'] = 0;

        $legalWalls = null;

        if (hasPawnReachedGoal($myPawn, $targetX, $targetY)) {
            $finishStmt = $mysqli->prepare(
                "UPDATE games
                 SET status = 'finished', winner_pawn = ?, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?"
            );
            $finishStmt->bind_param('si', $myPawn, $gameId);
            $finishStmt->execute();
            $finishStmt->close();

            $game['status'] = 'finished';
            $game['winner_pawn'] = $myPawn;

            if ($recordStats) {
                incrementUserStat($mysqli, $userId, 'wins');
            }

            $loserIds = [];
            foreach ($players as $player) {
                if ($player['status'] === 'active' && (int) $player['user_id'] !== $userId) {
                    $loserIds[] = (int) $player['user_id'];
                }
            }
            sort($loserIds);
            if ($recordStats) {
                foreach ($loserIds as $loserId) {
                    incrementUserStat($mysqli, $loserId, 'losses');
                }
            }
        } else {
            $nextPawn = getNextActiveTurnPawn($players, $myPawn);
            $turnStmt = $mysqli->prepare(
                'UPDATE games
                 SET current_turn_pawn = ?, turn_started_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?'
            );
            $turnStmt->bind_param('si', $nextPawn, $gameId);
            $turnStmt->execute();
            $turnStmt->close();

            $game['current_turn_pawn'] = $nextPawn;
            $game['turn_started_ts'] = (int) $game['now_ts'];
            $legalWalls = updateLegalWalls($mysqli, $gameId);
        }

        $mysqli->commit();
        $transactionOpen = false;
        return buildGameStatePayload($mysqli, $game, $players, $walls, $userId, $legalWalls);
    } catch (Throwable $e) {
        if ($transactionOpen) {
            $mysqli->rollback();
        }
        throw $e;
    }
}

function performWallPlacement(
    mysqli $mysqli,
    int $userId,
    int $x,
    int $y,
    string $orientation,
    ?int $requestedGameId = null
): array {
    $orientation = strtoupper(trim($orientation));
    if (!isValidWallCoordinate($x, $y, $orientation)) {
        throw new RuntimeException('Invalid wall coordinates or orientation.', 400);
    }

    $mysqli->begin_transaction();
    $transactionOpen = true;

    try {
        $context = resolveLockedActiveGame($mysqli, $userId, $requestedGameId);
        $game = $context['game'];
        $players = $context['players'];
        $viewerIndex = $context['viewer_index'];
        $timedOut = $context['commit_mutations'];
        $viewer = $players[$viewerIndex];

        if ($game['status'] !== 'active') {
            finalizeOrRollbackBeforeError($mysqli, $timedOut, $transactionOpen);
            throw new RuntimeException('This game has already finished.', 409);
        }

        if ($viewer['status'] !== 'active') {
            finalizeOrRollbackBeforeError($mysqli, $timedOut, $transactionOpen);
            throw new RuntimeException('You are no longer active in this game.', 409);
        }

        if ($game['current_turn_pawn'] !== $viewer['pawn']) {
            finalizeOrRollbackBeforeError($mysqli, $timedOut, $transactionOpen);
            throw new RuntimeException('It is not your turn.', 409);
        }

        if ((int) $viewer['walls_left'] <= 0) {
            finalizeOrRollbackBeforeError($mysqli, $timedOut, $transactionOpen);
            throw new RuntimeException('No walls remaining.', 409);
        }

        $gameId = (int) $game['id'];
        $myPawn = (string) $viewer['pawn'];
        $walls = fetchGameWalls($mysqli, $gameId);

        if (
            (hasGameWallSlots($mysqli, $gameId) && !isWallSlotLegal($mysqli, $gameId, $x, $y, $orientation))
            || !canPlaceWall($x, $y, $orientation, $walls, $players)
        ) {
            finalizeOrRollbackBeforeError($mysqli, $timedOut, $transactionOpen);
            throw new RuntimeException('Illegal wall placement.', 400);
        }

        $insertWall = $mysqli->prepare(
            'INSERT INTO game_walls (game_id, x, y, orientation)
             VALUES (?, ?, ?, ?)'
        );
        $insertWall->bind_param('iiis', $gameId, $x, $y, $orientation);
        $insertWall->execute();
        $insertWall->close();

        $walls[] = [
            'x' => $x,
            'y' => $y,
            'orientation' => $orientation,
        ];

        $updatePlayer = $mysqli->prepare(
            'UPDATE game_players
             SET walls_left = walls_left - 1, missed_turns = 0
             WHERE game_id = ? AND pawn = ?'
        );
        $updatePlayer->bind_param('is', $gameId, $myPawn);
        $updatePlayer->execute();
        $updatePlayer->close();

        $players[$viewerIndex]['walls_left'] = (int) $players[$viewerIndex]['walls_left'] - 1;
        $players[$viewerIndex]['missed_turns'] = 0;

        $nextPawn = getNextActiveTurnPawn($players, $myPawn);
        $turnStmt = $mysqli->prepare(
            'UPDATE games
             SET current_turn_pawn = ?, turn_started_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
             WHERE id = ?'
        );
        $turnStmt->bind_param('si', $nextPawn, $gameId);
        $turnStmt->execute();
        $turnStmt->close();

        $game['current_turn_pawn'] = $nextPawn;
        $game['turn_started_ts'] = (int) $game['now_ts'];

        $legalWalls = updateLegalWalls($mysqli, $gameId);

        $mysqli->commit();
        $transactionOpen = false;
        return buildGameStatePayload($mysqli, $game, $players, $walls, $userId, $legalWalls);
    } catch (Throwable $e) {
        if ($transactionOpen) {
            $mysqli->rollback();
        }
        throw $e;
    }
}

function performResign(mysqli $mysqli, int $userId, ?int $requestedGameId = null): array {
    $mysqli->begin_transaction();
    $transactionOpen = true;

    try {
        $context = resolveLockedActiveGame($mysqli, $userId, $requestedGameId);
        $game = $context['game'];
        $players = $context['players'];
        $viewerIndex = $context['viewer_index'];
        $timedOut = $context['commit_mutations'];
        $viewer = $players[$viewerIndex];
        $recordStats = !isPracticeGamePlayers($players);

        if ($game['status'] !== 'active') {
            finalizeOrRollbackBeforeError($mysqli, $timedOut, $transactionOpen);
            throw new RuntimeException('This game has already finished.', 409);
        }

        if ($viewer['status'] !== 'active') {
            finalizeOrRollbackBeforeError($mysqli, $timedOut, $transactionOpen);
            throw new RuntimeException('You are no longer active in this game.', 409);
        }

        $gameId = (int) $game['id'];
        $myPawn = (string) $viewer['pawn'];

        $players[$viewerIndex]['status'] = 'kicked';
        $players[$viewerIndex]['walls_left'] = 0;

        $kickStmt = $mysqli->prepare(
            "UPDATE game_players
             SET status = 'kicked', walls_left = 0
             WHERE game_id = ? AND pawn = ?"
        );
        $kickStmt->bind_param('is', $gameId, $myPawn);
        $kickStmt->execute();
        $kickStmt->close();

        if ($recordStats) {
            incrementUserStat($mysqli, $userId, 'losses');
        }
        clearKickVotesForPawn($mysqli, $gameId, $myPawn);

        $remainingActive = getActivePlayersList($players);
        $legalWalls = null;

        if (count($remainingActive) === 1) {
            $winner = $remainingActive[0];
            $game['status'] = 'finished';
            $game['winner_pawn'] = $winner['pawn'];

            $finishStmt = $mysqli->prepare(
                "UPDATE games
                 SET status = 'finished', winner_pawn = ?, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?"
            );
            $finishStmt->bind_param('si', $winner['pawn'], $gameId);
            $finishStmt->execute();
            $finishStmt->close();

            if ($recordStats) {
                incrementUserStat($mysqli, (int) $winner['user_id'], 'wins');
            }
        } elseif (count($remainingActive) === 0) {
            $game['status'] = 'finished';
            $game['winner_pawn'] = null;

            $finishStmt = $mysqli->prepare(
                "UPDATE games
                 SET status = 'finished', winner_pawn = NULL, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?"
            );
            $finishStmt->bind_param('i', $gameId);
            $finishStmt->execute();
            $finishStmt->close();
        } else {
            if ($game['current_turn_pawn'] === $myPawn) {
                $nextPawn = getNextActiveTurnPawn($players, $myPawn);
                $turnStmt = $mysqli->prepare(
                    'UPDATE games
                     SET current_turn_pawn = ?, turn_started_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
                     WHERE id = ?'
                );
                $turnStmt->bind_param('si', $nextPawn, $gameId);
                $turnStmt->execute();
                $turnStmt->close();

                $game['current_turn_pawn'] = $nextPawn;
                $game['turn_started_ts'] = (int) $game['now_ts'];
            } else {
                $touchStmt = $mysqli->prepare(
                    'UPDATE games SET updated_at = CURRENT_TIMESTAMP WHERE id = ?'
                );
                $touchStmt->bind_param('i', $gameId);
                $touchStmt->execute();
                $touchStmt->close();
            }

            $legalWalls = updateLegalWalls($mysqli, $gameId);
        }

        $walls = fetchGameWalls($mysqli, $gameId);
        $mysqli->commit();
        $transactionOpen = false;
        return buildGameStatePayload($mysqli, $game, $players, $walls, $userId, $legalWalls);
    } catch (Throwable $e) {
        if ($transactionOpen) {
            $mysqli->rollback();
        }
        throw $e;
    }
}
