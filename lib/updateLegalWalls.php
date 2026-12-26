<?php

require_once __DIR__ . '/game/gameRules.php';
require_once __DIR__ . '/BFS.php';

function initGameWallSlots(mysqli $mysqli, int $gameId): void {
    $stmt = $mysqli->prepare(
        'INSERT IGNORE INTO game_wall_slots (game_id, x, y, orientation, is_legal)
         SELECT ?, x, y, orientation, is_legal
         FROM wallslotsinit'
    );
    $stmt->bind_param('i', $gameId);
    $stmt->execute();
    $stmt->close();
}

function computeLegalWallSlots(array $walls, array $players): array {
    $wallMap = buildWallMap($walls);
    $activePlayers = [];

    foreach ($players as $player) {
        if (!isset($player['status']) || $player['status'] === 'active') {
            $activePlayers[] = [
                'pawn' => (string) $player['pawn'],
                'x' => (int) $player['x'],
                'y' => (int) $player['y'],
            ];
        }
    }

    $basePaths = [];
    $allCurrentlyReachable = true;

    foreach ($activePlayers as $index => $player) {
        $pathEdges = findPathEdgesToGoal($player['pawn'], $player['x'], $player['y'], $wallMap);
        $basePaths[$index] = $pathEdges;
        if ($pathEdges === null) {
            $allCurrentlyReachable = false;
        }
    }

    $orientations = ['H', 'V'];
    $slots = [];

    for ($x = 0; $x < QUORIDOR_WALL_GRID_SIZE; $x++) {
        for ($y = 0; $y < QUORIDOR_WALL_GRID_SIZE; $y++) {
            foreach ($orientations as $orientation) {
                if (!$allCurrentlyReachable || hasWallConflict($x, $y, $orientation, $wallMap)) {
                    $slots[$x][$y][$orientation] = 0;
                    continue;
                }

                $blockedEdges = getWallBlockedEdges($x, $y, $orientation);
                $legal = 1;
                $testWallMap = null;

                foreach ($activePlayers as $index => $player) {
                    $pathEdges = $basePaths[$index];
                    if (isset($pathEdges[$blockedEdges[0]]) || isset($pathEdges[$blockedEdges[1]])) {
                        if ($testWallMap === null) {
                            $testWallMap = $wallMap;
                            $testWallMap[$orientation][$x][$y] = true;
                        }

                        if (!hasPathToGoal($player['pawn'], $player['x'], $player['y'], $testWallMap)) {
                            $legal = 0;
                            break;
                        }
                    }
                }

                $slots[$x][$y][$orientation] = $legal;
            }
        }
    }

    return $slots;
}

function updateLegalWalls(mysqli $mysqli, int $gameId): array {
    $playersStmt = $mysqli->prepare(
        "SELECT pawn, x, y, status
         FROM game_players
         WHERE game_id = ? AND status = 'active'"
    );
    $playersStmt->bind_param('i', $gameId);
    $playersStmt->execute();
    $playersResult = $playersStmt->get_result();
    $players = [];
    while ($row = $playersResult->fetch_assoc()) {
        $players[] = $row;
    }
    $playersStmt->close();

    $wallsStmt = $mysqli->prepare(
        'SELECT x, y, orientation
         FROM game_walls
         WHERE game_id = ?'
    );
    $wallsStmt->bind_param('i', $gameId);
    $wallsStmt->execute();
    $wallsResult = $wallsStmt->get_result();
    $walls = [];
    while ($row = $wallsResult->fetch_assoc()) {
        $walls[] = $row;
    }
    $wallsStmt->close();

    $currentSlots = [];
    $slotsStmt = $mysqli->prepare(
        'SELECT x, y, orientation, is_legal
         FROM game_wall_slots
         WHERE game_id = ? AND x < 8 AND y < 8'
    );
    $slotsStmt->bind_param('i', $gameId);
    $slotsStmt->execute();
    $slotsResult = $slotsStmt->get_result();
    while ($row = $slotsResult->fetch_assoc()) {
        $currentSlots[(int) $row['x']][(int) $row['y']][$row['orientation']] = (int) $row['is_legal'];
    }
    $slotsStmt->close();

    if (!$currentSlots) {
        initGameWallSlots($mysqli, $gameId);

        $slotsStmt = $mysqli->prepare(
            'SELECT x, y, orientation, is_legal
             FROM game_wall_slots
             WHERE game_id = ? AND x < 8 AND y < 8'
        );
        $slotsStmt->bind_param('i', $gameId);
        $slotsStmt->execute();
        $slotsResult = $slotsStmt->get_result();
        while ($row = $slotsResult->fetch_assoc()) {
            $currentSlots[(int) $row['x']][(int) $row['y']][$row['orientation']] = (int) $row['is_legal'];
        }
        $slotsStmt->close();
    }

    $computedSlots = computeLegalWallSlots($walls, $players);
    $changes = [];
    $legalList = [];
    $orientations = ['H', 'V'];

    for ($y = 0; $y < QUORIDOR_WALL_GRID_SIZE; $y++) {
        for ($x = 0; $x < QUORIDOR_WALL_GRID_SIZE; $x++) {
            foreach ($orientations as $orientation) {
                $newValue = $computedSlots[$x][$y][$orientation];
                $oldValue = $currentSlots[$x][$y][$orientation] ?? null;

                if ($oldValue !== $newValue) {
                    $changes[] = [
                        'x' => $x,
                        'y' => $y,
                        'orientation' => $orientation,
                        'is_legal' => $newValue,
                    ];
                }

                if ($newValue === 1) {
                    $legalList[] = [
                        'x' => $x,
                        'y' => $y,
                        'orientation' => $orientation,
                    ];
                }
            }
        }
    }

    if ($changes) {
        $updateStmt = $mysqli->prepare(
            'UPDATE game_wall_slots
             SET is_legal = ?
             WHERE game_id = ? AND x = ? AND y = ? AND orientation = ?'
        );

        foreach ($changes as $change) {
            $updateStmt->bind_param(
                'iiiis',
                $change['is_legal'],
                $gameId,
                $change['x'],
                $change['y'],
                $change['orientation']
            );
            $updateStmt->execute();
        }

        $updateStmt->close();
    }

    return $legalList;
}

function getLegalWallSlots(mysqli $mysqli, int $gameId): array {
    $stmt = $mysqli->prepare(
        'SELECT x, y, orientation
         FROM game_wall_slots
         WHERE game_id = ? AND is_legal = 1
         ORDER BY y ASC, x ASC, orientation ASC'
    );
    $stmt->bind_param('i', $gameId);
    $stmt->execute();
    $result = $stmt->get_result();
    $slots = [];

    while ($row = $result->fetch_assoc()) {
        $slots[] = [
            'x' => (int) $row['x'],
            'y' => (int) $row['y'],
            'orientation' => $row['orientation'],
        ];
    }

    $stmt->close();
    return $slots;
}

function isWallSlotLegal(mysqli $mysqli, int $gameId, int $x, int $y, string $orientation): bool {
    if (!isValidWallCoordinate($x, $y, $orientation)) {
        return false;
    }

    $stmt = $mysqli->prepare(
        'SELECT is_legal
         FROM game_wall_slots
         WHERE game_id = ? AND x = ? AND y = ? AND orientation = ?
         LIMIT 1'
    );
    $stmt->bind_param('iiis', $gameId, $x, $y, $orientation);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $row !== null && (int) $row['is_legal'] === 1;
}
