<?php

require_once __DIR__ . '/../../schoolAuth.php';

try {
    completeSchoolAuthentication();
} catch (Throwable $e) {
    $stage = is_string($_SESSION['school_auth_stage'] ?? null)
        ? $_SESSION['school_auth_stage']
        : 'callback';
    unset($_SESSION['school_auth_stage']);
    error_log('School authentication callback failed at ' . $stage . ': ' . $e->getMessage());
    redirectToSchoolLogin('failed', $stage);
}
