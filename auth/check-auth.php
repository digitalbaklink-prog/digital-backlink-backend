<?php

require __DIR__ . "/../utils/headers.php";
require __DIR__ . "/../utils/middleware.php";

$authResult = userAuthenticateRequest();
if (!$authResult['authenticated']) {
    $data = [
        'status' => $authResult['status'],
        'message' => $authResult['message'],
    ];
    header("HTTP/1.0 " . $authResult['status']);
    echo json_encode($data);
    exit;
}

if ($requestMethod === 'GET') {
    require __DIR__ . "/../_db-connect.php";
    global $conn;
    $userId = mysqli_real_escape_string($conn, $authResult['userId']);

    $userSql = "SELECT `id`, `name`, `email`, `phone`, `status`, `type` FROM `users` WHERE `id` = '$userId' LIMIT 1";
    $userResult = mysqli_query($conn, $userSql);

    if ($userResult && mysqli_num_rows($userResult) > 0) {
        $userRow = mysqli_fetch_assoc($userResult);
        $allowedRoles = ['super_admin', 'employee'];
        if (!in_array($userRow['type'], $allowedRoles)) {
            $data = [
                'status' => 403,
                'message' => "You don't have the permission"
            ];
            header("HTTP/1.0 403 Forbidden");
            echo json_encode($data);
            exit;
        }

        $user = [
            "id" => $userRow['id'],
            "name" => $userRow['name'],
            "email" => $userRow['email'],
            "phone" => $userRow['phone'],
            "status" => (bool)$userRow['status'],
            "type" => ucwords(str_replace('_', ' ', (string)$userRow['type']))
        ];

        $data = [
            'status' => 200,
            'message' => 'Authenticated',
            'user' => $user
        ];
        header("HTTP/1.0 200 Authenticated");
        echo json_encode($data);
    } else {
        $data = [
            'status' => 404,
            'message' => 'User not found'
        ];
        header("HTTP/1.0 404 Not Found");
        echo json_encode($data);
    }
} else {
    $data = [
        'status' => 405,
        'message' => $requestMethod . ' Method Not Allowed',
    ];
    header("HTTP/1.0 405 Method Not Allowed");
    echo json_encode($data);
}
