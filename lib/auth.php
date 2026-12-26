<?php
    require_once __DIR__ . '/session.php';
    startAppSession();

    if (empty($_SESSION['user_id'])) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => "Unauthorized. Please log in."]);
        exit;
    }
?>