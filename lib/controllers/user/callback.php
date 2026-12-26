<?php

require_once __DIR__ . '/../../schoolAuth.php';

try {
    completeSchoolAuthentication();
} catch (Throwable $e) {
    error_log('School authentication callback failed: ' . $e->getMessage());
    redirectToSchoolLogin('failed');
}
