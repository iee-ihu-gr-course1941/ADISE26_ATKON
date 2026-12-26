<?php

$controllerRoot = dirname(__DIR__) . '/lib/controllers';
$route = trim((string) ($_GET['__route'] ?? ''), '/');
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

$routes = [
    'auth/login' => ['POST' => $controllerRoot . '/user/login.php'],
    'auth/school-login' => ['GET' => $controllerRoot . '/user/schoolLogin.php'],
    'auth/callback' => ['GET' => $controllerRoot . '/user/callback.php'],
    'auth/logout' => ['POST' => $controllerRoot . '/user/logout.php'],
    'auth/register' => ['POST' => $controllerRoot . '/user/register.php'],
    'users' => ['GET' => $controllerRoot . '/users.php'],
    'users/me' => ['GET' => $controllerRoot . '/user/me.php'],
    'lobbies' => [
        'GET' => $controllerRoot . '/lobby/search.php',
        'POST' => $controllerRoot . '/lobby/create.php',
    ],
    'lobbies/join' => ['POST' => $controllerRoot . '/lobby/join.php'],
    'lobbies/leave' => ['POST' => $controllerRoot . '/lobby/leave.php'],
    'lobbies/start' => ['POST' => $controllerRoot . '/lobby/start.php'],
    'lobbies/bots' => ['POST' => $controllerRoot . '/lobby/bots.php'],
    'game/state' => ['GET' => $controllerRoot . '/game/state.php'],
    'game/move' => ['POST' => $controllerRoot . '/game/move.php'],
    'game/wall' => ['POST' => $controllerRoot . '/game/placeWall.php'],
    'game/resign' => ['POST' => $controllerRoot . '/game/resign.php'],
];

if (isset($routes[$route])) {
    if (!isset($routes[$route][$method])) {
        header('Content-Type: application/json; charset=utf-8');
        header('Allow: ' . implode(', ', array_keys($routes[$route])));
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed.']);
        exit;
    }

    require $routes[$route][$method];
    exit;
}

header('Content-Type: application/json; charset=utf-8');
http_response_code(404);
echo json_encode(['success' => false, 'error' => 'API route not found.']);
