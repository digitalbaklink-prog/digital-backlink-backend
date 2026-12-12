<?php

require __DIR__ . "/../../utils/headers.php";
require __DIR__ . "/../../utils/middleware.php";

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

$respond = function ($status, $message) {
    $statusTexts = [200 => 'OK', 400 => 'Bad Request', 404 => 'Not Found', 500 => 'Internal Server Error'];
    header("HTTP/1.0 $status " . ($statusTexts[$status] ?? ''));
    echo json_encode(['status' => $status, 'message' => $message]);
    exit;
};

if ($requestMethod === 'POST') {
    require_once __DIR__ . "/../../_db-connect.php";
    global $conn;

    $rawIntent = $_GET['intent'] ?? null;
    if ($rawIntent === null || trim((string) $rawIntent) === '') {
        $respond(400, 'intent is required.');
    }
    $intent = strtolower(trim((string) $rawIntent));
    if (!in_array($intent, ['add', 'update'], true)) {
        $respond(400, "Invalid 'intent'. Allowed values are add or update.");
    }

    $inputData = json_decode(file_get_contents("php://input"), true);
    if (!is_array($inputData) || empty($inputData)) {
        $respond(400, 'Empty request data');
    }

    foreach (['name', 'description'] as $field) {
        if (!array_key_exists($field, $inputData)) {
            $respond(400, "$field is required.");
        }
    }

    $name = mysqli_real_escape_string($conn, (string) $inputData['name']);
    $description = mysqli_real_escape_string($conn, (string) $inputData['description']);

    if ($intent === 'add') {
        $checkSql = "SELECT `id` FROM `services` WHERE `name`='$name' LIMIT 1";
        $checkResult = mysqli_query($conn, $checkSql);
        if (!$checkResult) {
            $respond(500, 'Database error: ' . mysqli_error($conn));
        }
        if (mysqli_num_rows($checkResult) > 0) {
            $respond(400, 'This service already exists.');
        }

        $insertSql = "INSERT INTO `services` (`name`, `description`) VALUES ('$name', '$description')";
        if (!mysqli_query($conn, $insertSql)) {
            $respond(500, 'Database error: ' . mysqli_error($conn));
        }
        $respond(200, 'Service added successfully.');
    }

    $id = mysqli_real_escape_string($conn, trim((string) ($inputData['id'] ?? '')));
    if ($id === '') {
        $respond(400, 'id is required for update intent.');
    }

    if (!mysqli_begin_transaction($conn)) {
        $respond(500, 'Database error: ' . mysqli_error($conn));
    }

    $currentSql = "SELECT `id` FROM `services` WHERE `id`='$id' LIMIT 1 FOR UPDATE";
    $currentResult = mysqli_query($conn, $currentSql);
    if (!$currentResult) {
        mysqli_rollback($conn);
        $respond(500, 'Database error: ' . mysqli_error($conn));
    }
    if (mysqli_num_rows($currentResult) === 0) {
        mysqli_rollback($conn);
        $respond(404, 'Service not found.');
    }

    $nameCheckSql = "SELECT `id` FROM `services` WHERE `name`='$name' AND `id`!='$id' LIMIT 1";
    $nameCheckResult = mysqli_query($conn, $nameCheckSql);
    if (!$nameCheckResult) {
        mysqli_rollback($conn);
        $respond(500, 'Database error: ' . mysqli_error($conn));
    }
    if (mysqli_num_rows($nameCheckResult) > 0) {
        mysqli_rollback($conn);
        $respond(400, 'This service already exists.');
    }

    $updateSql = "UPDATE `services` SET `name`='$name', `description`='$description' WHERE `id`='$id'";
    if (!mysqli_query($conn, $updateSql)) {
        mysqli_rollback($conn);
        $respond(500, 'Database error: ' . mysqli_error($conn));
    }
    if (!mysqli_commit($conn)) {
        mysqli_rollback($conn);
        $respond(500, 'Database error: ' . mysqli_error($conn));
    }

    $respond(200, 'Service updated successfully.');
} else {
    $data = [
        'status' => 405,
        'message' => $requestMethod . ' Method Not Allowed',
    ];
    header("HTTP/1.0 405 Method Not Allowed");
    echo json_encode($data);
}
