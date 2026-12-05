<?php

require_once __DIR__ . '/../utils/headers.php';
require_once __DIR__ . '/../utils/user-login-helper.php';

function respondLoginStepTwo(int $status, string $message, ?array $data = null): void
{
    http_response_code($status);
    $response = ['success' => $status === 200, 'status' => $status, 'message' => $message];
    if ($data !== null) {
        $response['data'] = $data;
    }
    echo json_encode($response);
}

if ($requestMethod !== 'POST') {
    respondLoginStepTwo(405, $requestMethod . ' Method Not Allowed');
    exit;
}

$inputData = json_decode(file_get_contents('php://input'), true);
if (!is_array($inputData)
    || !isset($inputData['userId'], $inputData['otp'])
    || !(is_int($inputData['userId']) || is_string($inputData['userId']))
    || !(is_int($inputData['otp']) || is_string($inputData['otp']))) {
    respondLoginStepTwo(400, 'A valid userId and six-digit OTP are required.');
    exit;
}

$userId = filter_var($inputData['userId'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$otp = trim((string)$inputData['otp']);
if ($userId === false || !preg_match('/^[0-9]{6}$/D', $otp)) {
    respondLoginStepTwo(400, 'A valid userId and six-digit OTP are required.');
    exit;
}

$transactionStarted = false;
try {
    require __DIR__ . '/../_db-connect.php';
    if (!$conn || !mysqli_begin_transaction($conn)) {
        throw new RuntimeException('Unable to start login transaction.');
    }
    $transactionStarted = true;

    // Lock the user until token storage and OTP consumption are complete.
    $stmt = mysqli_prepare($conn, 'SELECT id, name, email, phone, status, type, auth_otp, expire_at FROM users WHERE id = ? FOR UPDATE');
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare user lookup.');
    }
    try {
        mysqli_stmt_bind_param($stmt, 'i', $userId);
        if (!mysqli_stmt_execute($stmt)) {
            throw new RuntimeException('Unable to find user.');
        }
        $result = mysqli_stmt_get_result($stmt);
        if (!$result) {
            throw new RuntimeException('Unable to read user.');
        }
        $user = mysqli_fetch_assoc($result);
    } finally {
        mysqli_stmt_close($stmt);
    }

    $validationError = $user
        ? validateLoginOtp($user, $otp, time())
        : ['status' => 404, 'message' => 'User not found.'];
    if ($validationError !== null) {
        mysqli_rollback($conn);
        $transactionStarted = false;
        respondLoginStepTwo($validationError['status'], $validationError['message']);
        exit;
    }

    $payload = [
        'id' => (int)$user['id'],
        'name' => $user['name'],
        'email' => $user['email'],
        'phone' => $user['phone'],
        'type' => ucwords(str_replace('_', ' ', (string)$user['type']))
    ];
    $authToken = generateTokenFromPayload($payload);
    $tokenExpiresAt = date('Y-m-d H:i:s', time() + 86400);

    $stmt = mysqli_prepare($conn, 'INSERT INTO user_auth_tokens (user_id, auth_token, expires_at) VALUES (?, ?, ?)');
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare auth token storage.');
    }
    try {
        mysqli_stmt_bind_param($stmt, 'iss', $userId, $authToken, $tokenExpiresAt);
        if (!mysqli_stmt_execute($stmt)) {
            throw new RuntimeException('Unable to save auth token.');
        }
    } finally {
        mysqli_stmt_close($stmt);
    }

    $stmt = mysqli_prepare($conn, 'UPDATE users SET auth_otp = NULL, expire_at = NULL WHERE id = ?');
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare OTP cleanup.');
    }
    try {
        mysqli_stmt_bind_param($stmt, 'i', $userId);
        if (!mysqli_stmt_execute($stmt) || mysqli_stmt_affected_rows($stmt) !== 1) {
            throw new RuntimeException('Unable to clear OTP.');
        }
    } finally {
        mysqli_stmt_close($stmt);
    }

    if (!mysqli_commit($conn)) {
        throw new RuntimeException('Unable to commit login transaction.');
    }
    $transactionStarted = false;

    respondLoginStepTwo(200, 'Welcome back! You have successfully logged in.', [
        'user' => $payload,
        'authToken' => $authToken
    ]);
} catch (Throwable $error) {
    if ($transactionStarted) {
        try {
            mysqli_rollback($conn);
        } catch (Throwable $rollbackError) {
            error_log('Login rollback failed: ' . $rollbackError->getMessage());
        }
    }
    error_log('Login step 2 failed: ' . $error->getMessage());
    respondLoginStepTwo(500, 'Unable to complete login. Please try again later.');
}