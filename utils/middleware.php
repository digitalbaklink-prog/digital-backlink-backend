<?php

date_default_timezone_set('Asia/Kolkata');
require_once __DIR__ . '/auth-helper.php';
require_once __DIR__ . '/../_db-connect.php';

function userAuthenticateRequest()
{
    global $conn;
    $authHeader  = getAuthorizationHeader();
    $token = null;

    if ($authHeader && preg_match('/Bearer\s(\S+)/', $authHeader, $matches)) {
        $token = $matches[1];
    }

    if (empty($token)) {
        return [
            'authenticated' => false,
            'status' => 401,
            'message' => 'Authentication required'
        ];
    }

    $escapedToken = mysqli_real_escape_string($conn, $token);
    $sql = "SELECT `id`, `user_id`, `auth_token`, `expires_at` FROM `user_auth_tokens` WHERE `auth_token`='$escapedToken'";
    $result = mysqli_query($conn, $sql);

    if (mysqli_num_rows($result) === 0) {
        return [
            'authenticated' => false,
            'status' => 401,
            'message' => 'Invalid token',
        ];
    }

    $row = mysqli_fetch_assoc($result);

    if (time() > strtotime($row['expires_at'])) {
        return [
            'authenticated' => false,
            'status' => 401,
            'message' => 'Token expired',
            'token' => $token,
            'userId' => $row['user_id']
        ];
    }

    $userId = mysqli_real_escape_string($conn, (string) $row['user_id']);
    $userSql = "SELECT * FROM `users` WHERE `id` = '$userId' LIMIT 1";
    $userResult = mysqli_query($conn, $userSql);
    if (!$userResult || mysqli_num_rows($userResult) === 0) {
        return [
            'authenticated' => false,
            'status' => 404,
            'message' => 'Invalid user reference. No account was found for the authenticated token.',
            'userId' => $row['user_id']
        ];
    }

    $user = mysqli_fetch_assoc($userResult);

    $responseData = [
        'authenticated' => true,
        'token' => $token,
        'userId' => $user['id'],
        'type' => $user['type']
    ];

    return $responseData;
}
