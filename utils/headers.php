<?php
date_default_timezone_set('Asia/Kolkata');
require_once __DIR__ . '/env.php';
loadEnv(__DIR__ . '/../.env');
$isProduction = in_array(strtolower((string)getenv('APP_ENV')), ['production', 'prod'], true);
ini_set('display_errors', $isProduction ? '0' : '1');
ini_set('display_startup_errors', $isProduction ? '0' : '1');
ini_set('log_errors', '1');
error_reporting(E_ALL);
ini_set('session.cookie_samesite', 'None');
ini_set('session.cookie_secure', 'true');
session_set_cookie_params([
    'lifetime' => 86400,
    'path' => '/',
    'domain' => '.educonnekt.in',
    'secure' => true,
    'httponly' => true,
    'samesite' => 'None'
]);
if (!defined('SKIP_SESSION') || !SKIP_SESSION) {
    session_start();
}
$allowedOrigins = [
    'http://localhost:3000',
    'http://digitalbacklink.com',
    'https://digitalbacklink.com',
];
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (defined('REQUIRE_ALLOWED_ORIGIN') && REQUIRE_ALLOWED_ORIGIN
    && !in_array($origin, $allowedOrigins, true)) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['status' => 403, 'message' => 'Request origin is not allowed.']);
    exit;
}
if (in_array($origin, $allowedOrigins, true)) {
    header("Access-Control-Allow-Origin: $origin");
    header('Vary: Origin', false);
}
header('Access-Control-Allow-Credentials: true');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Content-Type: application/json');
header('Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With');
header("Access-Control-Expose-Headers: X-Token-Refreshed, X-New-Token");

$requestMethod = $_SERVER["REQUEST_METHOD"];

if ($requestMethod == 'OPTIONS') {
    header('HTTP/1.1 200 OK');
    exit();
}
