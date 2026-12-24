<?php

require_once __DIR__ . '/../../utils/headers.php';

$respond = function (int $status, string $message): void {
    http_response_code($status);
    echo json_encode(['status' => $status, 'message' => $message]);
    exit;
};

header('Cache-Control: no-store');
if ($requestMethod !== 'POST') {
    header('Allow: POST, OPTIONS');
    $respond(405, $requestMethod . ' Method Not Allowed');
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    require_once __DIR__ . '/../../utils/middleware.php';
    require_once __DIR__ . '/../../_db-connect.php';
    $authResult = userAuthenticateRequest();
    if (!$authResult['authenticated']) {
        $respond($authResult['status'], $authResult['message']);
    }

    $rawInput = file_get_contents('php://input', false, null, 0, 32769);
    if ($rawInput === false || strlen($rawInput) > 32768) {
        $respond(413, 'Request body is too large.');
    }
    $input = json_decode($rawInput, true);
    if (!is_array($input) || json_last_error() !== JSON_ERROR_NONE) {
        $respond(400, 'A valid JSON object is required.');
    }
    foreach (['currentPassword', 'newPassword', 'confirmPassword'] as $field) {
        if (!is_string($input[$field] ?? null) || $input[$field] === '') {
            $respond(400, "$field is required and must be a non-empty string.");
        }
    }

    $userId = $authResult['userId'];
    $stmt = $conn->prepare('SELECT password FROM users WHERE id = ? LIMIT 1');
    $stmt->bind_param('s', $userId);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$user) {
        $respond(404, 'User not found.');
    }
    if (!password_verify($input['currentPassword'], $user['password'])) {
        $respond(400, 'Current password is incorrect.');
    }
    if ($input['newPassword'] !== $input['confirmPassword']) {
        $respond(400, 'New password and confirm password do not match.');
    }
    // Avoid bcrypt silently truncating passwords or rejecting null bytes.
    if (strlen($input['newPassword']) > 72 || strpos($input['newPassword'], "\0") !== false) {
        $respond(400, 'New password must be at most 72 bytes and must not contain null characters.');
    }

    $hashedPassword = password_hash($input['newPassword'], PASSWORD_DEFAULT);
    if ($hashedPassword === false) {
        throw new RuntimeException('Unable to hash password.');
    }
    // Do not overwrite a password changed by another request after verification.
    $stmt = $conn->prepare('UPDATE users SET password = ? WHERE id = ? AND BINARY password = ?');
    $stmt->bind_param('sss', $hashedPassword, $userId, $user['password']);
    $stmt->execute();
    $updated = $stmt->affected_rows;
    $stmt->close();
    if ($updated !== 1) {
        $respond(409, 'Your account changed during this request. Please try again.');
    }
} catch (Throwable $error) {
    error_log('Password change failed: ' . $error->getMessage());
    $respond(500, 'Unable to change password. Please try again later.');
}

$respond(200, 'Password changed successfully.');
