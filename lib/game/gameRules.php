<?php

const QUORIDOR_BOARD_SIZE = 9;
const QUORIDOR_WALL_GRID_SIZE = 8;

function isWithinBoard(int $x, int $y): bool {
    return $x >= 0 && $x < QUORIDOR_BOARD_SIZE && $y >= 0 && $y < QUORIDOR_BOARD_SIZE;
}

function isValidWallCoordinate(int $x, int $y, string $orientation): bool {
    if ($orientation !== 'H' && $orientation !== 'V') {
        return false;
    }

    return $x >= 0 && $x < QUORIDOR_WALL_GRID_SIZE && $y >= 0 && $y < QUORIDOR_WALL_GRID_SIZE;
}

function hasPawnReachedGoal(string $pawn, int $x, int $y): bool {
    return match ($pawn) {
        'R' => $y === QUORIDOR_BOARD_SIZE - 1,
        'B' => $y === 0,
        'G' => $x === QUORIDOR_BOARD_SIZE - 1,
        'Y' => $x === 0,
        default => throw new RuntimeException("Invalid pawn '$pawn'.", 400),
    };
}

function makeEdgeKey(int $x1, int $y1, int $x2, int $y2): string {
    if ($x1 < $x2 || ($x1 === $x2 && $y1 < $y2)) {
        return "{$x1},{$y1}-{$x2},{$y2}";
    }

    return "{$x2},{$y2}-{$x1},{$y1}";
}

function buildWallMap(array $walls): array {
    $wallMap = ['H' => [], 'V' => []];

    foreach ($walls as $wall) {
        $x = (int) $wall['x'];
        $y = (int) $wall['y'];
        $orientation = (string) $wall['orientation'];

        if (isValidWallCoordinate($x, $y, $orientation)) {
            $wallMap[$orientation][$x][$y] = true;
        }
    }

    return $wallMap;
}

function isBlockedByWall(int $x1, int $y1, int $x2, int $y2, array $wallMap): bool {
    $dx = abs($x1 - $x2);
    $dy = abs($y1 - $y2);

    if ($dx + $dy !== 1) {
        return true;
    }

    if ($x1 === $x2) {
        $minY = min($y1, $y2);
        return isset($wallMap['H'][$x1][$minY]) || isset($wallMap['H'][$x1 - 1][$minY]);
    }

    $minX = min($x1, $x2);
    return isset($wallMap['V'][$minX][$y1]) || isset($wallMap['V'][$minX][$y1 - 1]);
}

function hasWallConflict(int $x, int $y, string $orientation, array $wallMap): bool {
    if (!isValidWallCoordinate($x, $y, $orientation)) {
        return true;
    }

    if (isset($wallMap['H'][$x][$y]) || isset($wallMap['V'][$x][$y])) {
        return true;
    }

    if ($orientation === 'H') {
        return isset($wallMap['H'][$x - 1][$y]) || isset($wallMap['H'][$x + 1][$y]);
    }

    return isset($wallMap['V'][$x][$y - 1]) || isset($wallMap['V'][$x][$y + 1]);
}

function getWallBlockedEdges(int $x, int $y, string $orientation): array {
    if ($orientation === 'H') {
        return [
            makeEdgeKey($x, $y, $x, $y + 1),
            makeEdgeKey($x + 1, $y, $x + 1, $y + 1),
        ];
    }

    return [
        makeEdgeKey($x, $y, $x + 1, $y),
        makeEdgeKey($x, $y + 1, $x + 1, $y + 1),
    ];
}

function getLegalPawnMoves(string $pawn, array $players, array $wallMap): array {
    $currentPlayer = null;
    $occupied = [];

    foreach ($players as $player) {
        if (isset($player['status']) && $player['status'] !== 'active') {
            continue;
        }

        $px = (int) $player['x'];
        $py = (int) $player['y'];

        if ($player['pawn'] === $pawn) {
            $currentPlayer = ['x' => $px, 'y' => $py];
        } else {
            $occupied["{$px},{$py}"] = true;
        }
    }

    if ($currentPlayer === null) {
        return [];
    }

    $x = $currentPlayer['x'];
    $y = $currentPlayer['y'];
    $directions = [
        [0, -1],
        [0, 1],
        [-1, 0],
        [1, 0],
    ];
    $moves = [];

    foreach ($directions as [$dx, $dy]) {
        $nx = $x + $dx;
        $ny = $y + $dy;

        if (!isWithinBoard($nx, $ny) || isBlockedByWall($x, $y, $nx, $ny, $wallMap)) {
            continue;
        }

        if (!isset($occupied["{$nx},{$ny}"])) {
            $moves["{$nx},{$ny}"] = ['x' => $nx, 'y' => $ny];
            continue;
        }

        $jx = $nx + $dx;
        $jy = $ny + $dy;
        $canStraightJump = isWithinBoard($jx, $jy)
            && !isBlockedByWall($nx, $ny, $jx, $jy, $wallMap)
            && !isset($occupied["{$jx},{$jy}"]);

        if ($canStraightJump) {
            $moves["{$jx},{$jy}"] = ['x' => $jx, 'y' => $jy];
            continue;
        }

        $sideDirections = [
            [-$dy, $dx],
            [$dy, -$dx],
        ];

        foreach ($sideDirections as [$sx, $sy]) {
            $diagX = $nx + $sx;
            $diagY = $ny + $sy;

            if (
                isWithinBoard($diagX, $diagY)
                && !isBlockedByWall($nx, $ny, $diagX, $diagY, $wallMap)
                && !isset($occupied["{$diagX},{$diagY}"])
            ) {
                $moves["{$diagX},{$diagY}"] = ['x' => $diagX, 'y' => $diagY];
            }
        }
    }

    return array_values($moves);
}

function isLegalPawnMove(string $pawn, int $targetX, int $targetY, array $players, array $wallMap): bool {
    if (!isWithinBoard($targetX, $targetY)) {
        return false;
    }

    $legalMoves = getLegalPawnMoves($pawn, $players, $wallMap);

    foreach ($legalMoves as $move) {
        if ($move['x'] === $targetX && $move['y'] === $targetY) {
            return true;
        }
    }

    return false;
}

function getNextActiveTurnPawn(array $players, string $currentPawn): ?string {
    $ordered = $players;
    usort($ordered, static fn(array $a, array $b): int => ((int) $a['turn_order']) <=> ((int) $b['turn_order']));

    $total = count($ordered);
    if ($total === 0) {
        return null;
    }

    $currentIndex = -1;
    foreach ($ordered as $index => $player) {
        if ($player['pawn'] === $currentPawn) {
            $currentIndex = $index;
            break;
        }
    }

    for ($offset = 1; $offset <= $total; $offset++) {
        $candidate = $ordered[($currentIndex + $offset) % $total];
        if (!isset($candidate['status']) || $candidate['status'] === 'active') {
            return (string) $candidate['pawn'];
        }
    }

    return null;
}
