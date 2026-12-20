<?php

$controllerRoot = dirname(__DIR__) . '/lib/controllers';
$route = trim((string) ($_GET['__route'] ?? ''), '/');
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

$legacyRoutes = [
    'users.php' => $controllerRoot . '/users.php',
    'game/initiateKick.php' => $controllerRoot . '/game/initiateKick.php',
    'game/move.php' => $controllerRoot . '/game/move.php',
    'game/placeWall.php' => $controllerRoot . '/game/placeWall.php',
    'game/voteKick.php' => $controllerRoot . '/game/voteKick.php',
    'lobby/create.php' => $controllerRoot . '/lobby/create.php',
    'lobby/join.php' => $controllerRoot . '/lobby/join.php',
    'lobby/leave.php' => $controllerRoot . '/lobby/leave.php',
    'lobby/search.php' => $controllerRoot . '/lobby/search.php',
    'lobby/start.php' => $controllerRoot . '/lobby/start.php',
    'user/login.php' => $controllerRoot . '/user/login.php',
    'user/logout.php' => $controllerRoot . '/user/logout.php',
    'user/me.php' => $controllerRoot . '/user/me.php',
    'user/register.php' => $controllerRoot . '/user/register.php',
];

$versionedRoutes = [
    'v1/auth/login' => ['POST' => $controllerRoot . '/user/login.php'],
    'v1/auth/logout' => ['POST' => $controllerRoot . '/user/logout.php'],
    'v1/auth/register' => ['POST' => $controllerRoot . '/user/register.php'],
    'v1/users' => ['GET' => $controllerRoot . '/users.php'],
    'v1/users/me' => ['GET' => $controllerRoot . '/user/me.php'],
    'v1/lobbies' => [
        'GET' => $controllerRoot . '/lobby/search.php',
        'POST' => $controllerRoot . '/lobby/create.php',
    ],
    'v1/lobbies/join' => ['POST' => $controllerRoot . '/lobby/join.php'],
    'v1/lobbies/leave' => ['POST' => $controllerRoot . '/lobby/leave.php'],
    'v1/lobbies/start' => ['POST' => $controllerRoot . '/lobby/start.php'],
];

if (isset($legacyRoutes[$route])) {
    require $legacyRoutes[$route];
    exit;
}

if (isset($versionedRoutes[$route])) {
    if (!isset($versionedRoutes[$route][$method])) {
        header('Content-Type: application/json; charset=utf-8');
        header('Allow: ' . implode(', ', array_keys($versionedRoutes[$route])));
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed.']);
        exit;
    }

    require $versionedRoutes[$route][$method];
    exit;
}

header('Content-Type: application/json; charset=utf-8');
http_response_code(404);
echo json_encode(['success' => false, 'error' => 'API route not found.']);
