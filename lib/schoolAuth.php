<?php

require_once __DIR__ . '/loadEnv.php';
require_once __DIR__ . '/session.php';

const SCHOOL_AUTHORIZATION_URL = 'https://login.iee.ihu.gr/login';
const SCHOOL_TOKEN_URL = 'https://login.iee.ihu.gr/token';
const SCHOOL_PROFILE_URL = 'https://api.iee.ihu.gr/profile';

function schoolAuthConfig(): array {
    loadEnv();

    $required = ['SCHOOL_CLIENT_ID', 'SCHOOL_CLIENT_SECRET', 'SCHOOL_REDIRECT_URI'];
    foreach ($required as $key) {
        if (!isset($_ENV[$key]) || trim($_ENV[$key]) === '' || str_starts_with($_ENV[$key], 'your_')) {
            throw new RuntimeException('School authentication is not configured.');
        }
    }

    if (filter_var($_ENV['SCHOOL_REDIRECT_URI'], FILTER_VALIDATE_URL) === false) {
        throw new RuntimeException('School authentication redirect URI is invalid.');
    }

    return [
        'client_id' => $_ENV['SCHOOL_CLIENT_ID'],
        'client_secret' => $_ENV['SCHOOL_CLIENT_SECRET'],
        'redirect_uri' => $_ENV['SCHOOL_REDIRECT_URI'],
    ];
}

function startSchoolAuthentication(): void {
    $config = schoolAuthConfig();
    startAppSession();
    session_regenerate_id(true);

    $state = bin2hex(random_bytes(32));
    $_SESSION['school_oauth_state'] = $state;
    $_SESSION['school_oauth_started_at'] = time();

    $query = http_build_query([
        'client_id' => $config['client_id'],
        'redirect_uri' => $config['redirect_uri'],
        'response_type' => 'code',
        'scope' => 'profile',
        'state' => $state,
    ], '', '&', PHP_QUERY_RFC3986);

    header('Location: ' . SCHOOL_AUTHORIZATION_URL . '?' . $query, true, 302);
    exit;
}

function completeSchoolAuthentication(): void {
    startAppSession();

    $expectedState = $_SESSION['school_oauth_state'] ?? '';
    $startedAt = $_SESSION['school_oauth_started_at'] ?? 0;
    $receivedState = $_GET['state'] ?? '';
    unset($_SESSION['school_oauth_state'], $_SESSION['school_oauth_started_at']);

    if (!is_string($expectedState) || !is_string($receivedState)
        || $expectedState === '' || !hash_equals($expectedState, $receivedState)
        || !is_int($startedAt) || time() - $startedAt > 600) {
        redirectToSchoolLogin('state');
    }

    if (isset($_GET['error']) || !is_string($_GET['code'] ?? null) || $_GET['code'] === '') {
        redirectToSchoolLogin('denied');
    }

    $_SESSION['school_auth_stage'] = 'configuration';
    $config = schoolAuthConfig();
    $_SESSION['school_auth_stage'] = 'token';
    $tokenResponse = schoolAuthRequest(
        SCHOOL_TOKEN_URL,
        'POST',
        http_build_query([
            'client_id' => $config['client_id'],
            'client_secret' => $config['client_secret'],
            'grant_type' => 'authorization_code',
            'code' => $_GET['code'],
        ], '', '&', PHP_QUERY_RFC1738),
        ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json']
    );

    $accessToken = $tokenResponse['access_token'] ?? null;
    if (!is_string($accessToken) || $accessToken === '') {
        throw new RuntimeException('School token response did not contain an access token.');
    }

    $_SESSION['school_auth_stage'] = 'profile';
    $profile = schoolAuthRequest(
        SCHOOL_PROFILE_URL,
        'GET',
        null,
        ['Accept: application/json', 'x-access-token: ' . $accessToken]
    );

    $_SESSION['school_auth_stage'] = 'identity';
    $username = is_string($profile['uid'] ?? null) ? trim($profile['uid']) : '';
    $schoolUserId = $username !== '' ? $username : ($profile['id'] ?? null);
    $affiliation = $profile['eduPersonAffiliation'] ?? null;
    if (!is_scalar($schoolUserId) || trim((string) $schoolUserId) === ''
        || strlen((string) $schoolUserId) > 128
        || !is_string($affiliation) || strtolower($affiliation) !== 'student') {
        throw new RuntimeException('School profile is missing a valid student identity.');
    }

    if ($username === '') {
        $username = trim((string) $schoolUserId);
    }
    if (preg_match('/^[a-zA-Z0-9_]{3,30}$/D', $username) !== 1) {
        throw new RuntimeException('School profile contains an unsupported username.');
    }

    $_SESSION['school_auth_stage'] = 'database';
    require_once __DIR__ . '/db.php';
    $userId = findOrCreateSchoolUser($mysqli, (string) $schoolUserId, $username);
    $mysqli->close();

    $_SESSION['school_auth_stage'] = 'session';
    session_regenerate_id(true);
    $_SESSION['user_id'] = $userId;
    unset($_SESSION['school_auth_stage']);
    header('Location: html/lobbies.html', true, 303);
    exit;
}

function schoolAuthRequest(string $url, string $method, ?string $body, array $headers): array {
    if (!function_exists('curl_init')) {
        throw new RuntimeException('PHP cURL is required for school authentication.');
    }

    $curl = curl_init($url);
    if ($curl === false) {
        throw new RuntimeException('Could not initialize school authentication request.');
    }

    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER => $headers,
    ];

    if ($method === 'POST') {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = $body;
    }

    curl_setopt_array($curl, $options);
    $response = curl_exec($curl);
    $curlError = curl_errno($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);

    if ($response === false || $curlError !== 0) {
        throw new RuntimeException('Could not reach the school authentication service.');
    }
    if ($status < 200 || $status >= 300) {
        throw new RuntimeException('School authentication service returned HTTP ' . $status . '.');
    }

    $data = json_decode($response, true);
    if (!is_array($data)) {
        throw new RuntimeException('School authentication service returned an invalid response.');
    }
    if (isset($data['error'])) {
        throw new RuntimeException('School authentication service rejected the request.');
    }

    return $data;
}

function findOrCreateSchoolUser(mysqli $mysqli, string $schoolUserId, string $username): int {
    $find = $mysqli->prepare('SELECT id FROM users WHERE school_user_id = ? LIMIT 1');
    $find->bind_param('s', $schoolUserId);
    $find->execute();
    $user = $find->get_result()->fetch_assoc();
    $find->close();

    if ($user) {
        return (int) $user['id'];
    }

    try {
        $passwordHash = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
        if (!is_string($passwordHash)) {
            throw new RuntimeException('Could not initialize school account.');
        }

        $insert = $mysqli->prepare('INSERT INTO users (username, password_hash, school_user_id) VALUES (?, ?, ?)');
        $insert->bind_param('sss', $username, $passwordHash, $schoolUserId);
        $insert->execute();
        $userId = (int) $insert->insert_id;
        $insert->close();
        return $userId;
    } catch (mysqli_sql_exception $e) {
        if ($e->getCode() !== 1062) {
            throw $e;
        }

        $find = $mysqli->prepare('SELECT id FROM users WHERE school_user_id = ? LIMIT 1');
        $find->bind_param('s', $schoolUserId);
        $find->execute();
        $user = $find->get_result()->fetch_assoc();
        $find->close();

        if ($user) {
            return (int) $user['id'];
        }

        $fallbackUsername = substr($username, 0, 20) . '_s_' . substr(hash('sha256', $schoolUserId), 0, 7);
        try {
            $insert = $mysqli->prepare('INSERT INTO users (username, password_hash, school_user_id) VALUES (?, ?, ?)');
            $insert->bind_param('sss', $fallbackUsername, $passwordHash, $schoolUserId);
            $insert->execute();
            $userId = (int) $insert->insert_id;
            $insert->close();
            return $userId;
        } catch (mysqli_sql_exception $retryException) {
            if ($retryException->getCode() !== 1062) {
                throw $retryException;
            }

            $find = $mysqli->prepare('SELECT id FROM users WHERE school_user_id = ? LIMIT 1');
            $find->bind_param('s', $schoolUserId);
            $find->execute();
            $user = $find->get_result()->fetch_assoc();
            $find->close();

            if ($user) {
                return (int) $user['id'];
            }

            throw new RuntimeException('School account could not be assigned a unique username.', 0, $retryException);
        }
    }
}

function redirectToSchoolLogin(string $error, ?string $stage = null): void {
    $query = ['auth_error' => $error];
    if ($stage !== null) {
        $query['auth_stage'] = $stage;
    }

    header('Location: index.html?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986), true, 303);
    exit;
}
