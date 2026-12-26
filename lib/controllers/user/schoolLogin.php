<?php

require_once __DIR__ . '/../../schoolAuth.php';

try {
    startSchoolAuthentication();
} catch (Throwable $e) {
    error_log('Could not start school authentication: ' . $e->getMessage());
    redirectToSchoolLogin('configuration');
}
