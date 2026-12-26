<?php

require_once __DIR__ . '/../lib/game/botEngine.php';

function expectBotTest(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function botTestPlayers(array $pawns, int $wallCount): array {
    $starts = [
        'R' => [4, 0],
        'B' => [4, 8],
        'G' => [0, 4],
        'Y' => [8, 4],
    ];
    $players = [];
    foreach ($pawns as $index => $pawn) {
        $players[] = [
            'id' => $index + 1,
            'user_id' => $index === 0 ? 1 : null,
            'player_type' => $index === 0 ? 'human' : 'bot',
            'pawn' => $pawn,
            'x' => $starts[$pawn][0],
            'y' => $starts[$pawn][1],
            'walls_left' => $wallCount,
            'status' => 'active',
            'turn_order' => $index + 1,
        ];
    }

    return $players;
}

function expectLegalBotAction(array $action, string $pawn, array $players, array $walls): void {
    if ($action['type'] === 'move') {
        $legalMoves = getLegalPawnMoves($pawn, $players, buildWallMap($walls));
        foreach ($legalMoves as $move) {
            if ($move['x'] === $action['x'] && $move['y'] === $action['y']) {
                return;
            }
        }
        throw new RuntimeException('Bot selected an illegal pawn move.');
    }

    expectBotTest(
        $action['type'] === 'wall'
            && canPlaceWall($action['x'], $action['y'], $action['orientation'], $walls, $players),
        'Bot selected an illegal wall.'
    );
}

$twoPlayers = botTestPlayers(['R', 'B'], 10);
$emptyWalls = [];
foreach (['easy', 'normal', 'hard'] as $difficulty) {
    $firstAction = chooseBotAction('B', $difficulty, $twoPlayers, $emptyWalls);
    $secondAction = chooseBotAction('B', $difficulty, $twoPlayers, $emptyWalls);
    expectBotTest($firstAction === $secondAction, "{$difficulty} choices must be deterministic.");
    expectLegalBotAction($firstAction, 'B', $twoPlayers, $emptyWalls);
    if ($difficulty === 'easy') {
        expectBotTest($firstAction['type'] === 'move', 'Easy difficulty should prefer moving over a marginal wall.');
    }
}

$fourPlayers = botTestPlayers(['R', 'B', 'G', 'Y'], 5);
$fourPlayerAction = chooseBotAction('G', 'hard', $fourPlayers, $emptyWalls);
expectLegalBotAction($fourPlayerAction, 'G', $fourPlayers, $emptyWalls);

$wallScenario = [
    [
        'id' => 1,
        'user_id' => 1,
        'player_type' => 'human',
        'pawn' => 'R',
        'x' => 4,
        'y' => 7,
        'walls_left' => 10,
        'status' => 'active',
        'turn_order' => 1,
    ],
    [
        'id' => 2,
        'user_id' => null,
        'player_type' => 'bot',
        'pawn' => 'B',
        'x' => 0,
        'y' => 4,
        'walls_left' => 10,
        'status' => 'active',
        'turn_order' => 2,
    ],
];
$tacticalWall = chooseBotAction('B', 'normal', $wallScenario, $emptyWalls);
expectBotTest($tacticalWall['type'] === 'wall', 'Normal difficulty should take a safe tactical wall.');
expectLegalBotAction($tacticalWall, 'B', $wallScenario, $emptyWalls);

$winningScenario = $wallScenario;
$winningScenario[1]['x'] = 4;
$winningScenario[1]['y'] = 1;
$winningAction = chooseBotAction('B', 'normal', $winningScenario, $emptyWalls);
expectBotTest(
    $winningAction['type'] === 'move' && hasPawnReachedGoal('B', $winningAction['x'], $winningAction['y']),
    'Bot must take an immediate winning move instead of placing a wall.'
);

expectBotTest(
    isPracticeGamePlayers($fourPlayers),
    'A match containing bots must be marked as practice.'
);
expectBotTest(
    !isPracticeGamePlayers([array_merge($twoPlayers[0], ['user_id' => 1, 'player_type' => 'human']), array_merge($twoPlayers[1], ['user_id' => 2, 'player_type' => 'human'])]),
    'A human-only match must remain stats eligible.'
);

echo "Bot engine tests passed.\n";
