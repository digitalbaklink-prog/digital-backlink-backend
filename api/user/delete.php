<?php

require __DIR__ . '/../../utils/headers.php';
require __DIR__ . '/../../utils/middleware.php';

$respond = function ($status, $message) {
    http_response_code($status);
    echo json_encode(['status' => $status, 'message' => $message]);
    exit;
};

$authResult = userAuthenticateRequest();
if (!$authResult['authenticated']) {
    $respond($authResult['status'], $authResult['message']);
}

if ($requestMethod !== 'POST') {
    $respond(405, $requestMethod . ' Method Not Allowed');
}

require_once __DIR__ . '/../../_db-connect.php';
global $conn;

$inputData = $_POST ?: json_decode(file_get_contents('php://input'), true);
if (!is_array($inputData) || empty($inputData)) {
    $respond(400, 'Empty or invalid request data.');
}
if (!isset($inputData['id']) || $inputData['id'] === '') {
    $respond(400, 'id is required.');
}
if ((!is_int($inputData['id']) && !is_string($inputData['id'])) ||
    !preg_match('/^[1-9][0-9]*$/', trim((string) $inputData['id']))) {
    $respond(400, 'id must be a positive integer.');
}
$id = trim((string) $inputData['id']);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $conn->begin_transaction();
    $stmt = $conn->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE');
    $stmt->execute([$id]);
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$user) {
        $conn->rollback();
        $respond(404, 'User not found.');
    }

    // Remove login sessions together with the account.
    $stmt = $conn->prepare('DELETE FROM user_auth_tokens WHERE user_id = ?');
    $stmt->execute([$id]);
    $stmt->close();

    $stmt = $conn->prepare('DELETE FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    if ($stmt->affected_rows !== 1) {
        throw new RuntimeException('Expected to delete one user.');
    }
    $stmt->close();
    $conn->commit();
} catch (Throwable $error) {
    $conn->rollback();
    error_log('User deletion failed: ' . $error->getMessage());
    $respond(500, 'Unable to delete user.');
}

$respond(200, 'User deleted successfully.');
