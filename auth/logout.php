<?php

require_once __DIR__ . '/../utils/headers.php';

$respond = function (int $status, string $message): void {
    http_response_code($status);
    echo json_encode(['success' => $status === 200, 'status' => $status, 'message' => $message]);
    exit;
};

header('Cache-Control: no-store');
if ($requestMethod !== 'POST') {
    header('Allow: POST, OPTIONS');
    $respond(405, $requestMethod . ' Method Not Allowed');
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    require_once __DIR__ . '/../utils/middleware.php';
    require __DIR__ . '/../_db-connect.php';
    $authResult = userAuthenticateRequest();
    if (!$authResult['authenticated']) {
        $respond($authResult['status'], $authResult['message']);
    }

    $stmt = $conn->prepare('DELETE FROM user_auth_tokens WHERE auth_token = ? AND user_id = ?');
    $stmt->bind_param('ss', $authResult['token'], $authResult['userId']);
    $stmt->execute();
    $stmt->close();
} catch (Throwable $error) {
    error_log('Logout failed: ' . $error->getMessage());
    $respond(500, 'Unable to log out. Please try again later.');
}

if (session_status() === PHP_SESSION_ACTIVE) {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 3600,
            'path' => $params['path'],
            'domain' => $params['domain'],
            'secure' => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'] ?? 'None',
        ]);
    }
    session_destroy();
}

setcookie('authToken', '', [
    'expires' => time() - 3600,
    'path' => '/',
    'domain' => '.digitalbacklink.com',
    'secure' => true,
    'httponly' => true,
    'samesite' => 'None',
]);

$respond(200, 'Logged out successfully.');
