<?php

require_once __DIR__ . '/game/gameRules.php';

function findPathEdgesToGoal(string $pawn, int $startX, int $startY, array $wallMap): ?array {
    if (!isWithinBoard($startX, $startY)) {
        return null;
    }

    if (hasPawnReachedGoal($pawn, $startX, $startY)) {
        return [];
    }

    $startKey = $startY * QUORIDOR_BOARD_SIZE + $startX;
    $queue = [$startKey];
    $head = 0;
    $visited = [$startKey => true];
    $parent = [];
    $directions = [
        [0, -1],
        [0, 1],
        [-1, 0],
        [1, 0],
    ];
    $goalKey = null;

    while ($head < count($queue)) {
        $curr = $queue[$head++];
        $cx = $curr % QUORIDOR_BOARD_SIZE;
        $cy = intdiv($curr, QUORIDOR_BOARD_SIZE);

        foreach ($directions as [$dx, $dy]) {
            $nx = $cx + $dx;
            $ny = $cy + $dy;

            if (!isWithinBoard($nx, $ny)) {
                continue;
            }

            $nextKey = $ny * QUORIDOR_BOARD_SIZE + $nx;
            if (isset($visited[$nextKey]) || isBlockedByWall($cx, $cy, $nx, $ny, $wallMap)) {
                continue;
            }

            $visited[$nextKey] = true;
            $parent[$nextKey] = $curr;

            if (hasPawnReachedGoal($pawn, $nx, $ny)) {
                $goalKey = $nextKey;
                break 2;
            }

            $queue[] = $nextKey;
        }
    }

    if ($goalKey === null) {
        return null;
    }

    $edges = [];
    $curr = $goalKey;

    while ($curr !== $startKey) {
        $prev = $parent[$curr];
        $edges[makeEdgeKey(
            $prev % QUORIDOR_BOARD_SIZE,
            intdiv($prev, QUORIDOR_BOARD_SIZE),
            $curr % QUORIDOR_BOARD_SIZE,
            intdiv($curr, QUORIDOR_BOARD_SIZE)
        )] = true;
        $curr = $prev;
    }

    return $edges;
}

function hasPathToGoal(string $pawn, int $startX, int $startY, array $wallMap): bool {
    return findPathEdgesToGoal($pawn, $startX, $startY, $wallMap) !== null;
}

function allPlayersHavePath(array $players, array $wallMap): bool {
    foreach ($players as $player) {
        if (isset($player['status']) && $player['status'] !== 'active') {
            continue;
        }

        if (!hasPathToGoal((string) $player['pawn'], (int) $player['x'], (int) $player['y'], $wallMap)) {
            return false;
        }
    }

    return true;
}

function canPlaceWallWithMap(int $x, int $y, string $orientation, array $wallMap, array $players): bool {
    if (hasWallConflict($x, $y, $orientation, $wallMap)) {
        return false;
    }

    $wallMap[$orientation][$x][$y] = true;
    return allPlayersHavePath($players, $wallMap);
}

function canPlaceWall(int $x, int $y, string $orientation, array $walls, array $players): bool {
    $wallMap = buildWallMap($walls);
    return canPlaceWallWithMap($x, $y, $orientation, $wallMap, $players);
}
