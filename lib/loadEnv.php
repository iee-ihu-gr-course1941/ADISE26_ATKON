<?php
    function loadEnv() {
        $envFile = dirname(__DIR__) . '/private/.env';
        if (!file_exists($envFile)) {
            die("Error: .env file not found.");
        }

        $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $line) {
            if (strpos(trim($line), '#') === 0) {
                continue; // Skip comments
            }
            [$name, $value] = explode('=', $line, 2);
            $_ENV[trim($name)] = trim($value);
        }
    }
?>