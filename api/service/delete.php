<?php

require __DIR__ . "/../../utils/headers.php";
require __DIR__ . "/../../utils/middleware.php";

$authResult = userAuthenticateRequest();
if (!$authResult['authenticated']) {
    header("HTTP/1.0 " . $authResult['status']);
    echo json_encode(['status' => $authResult['status'], 'message' => $authResult['message']]);
    exit;
}

$respond = function ($status, $message) {
    http_response_code($status);
    echo json_encode(['status' => $status, 'message' => $message]);
    exit;
};

if ($requestMethod !== 'POST') {
    $respond(405, $requestMethod . ' Method Not Allowed');
}

require_once __DIR__ . "/../../_db-connect.php";
global $conn;

$inputData = json_decode(file_get_contents("php://input"), true);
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

try {
    $statement = mysqli_prepare($conn, "DELETE FROM `services` WHERE `id` = ? LIMIT 1");
    if (!$statement) {
        $respond(500, 'Unable to delete service.');
    }
    mysqli_stmt_bind_param($statement, 's', $id);
    if (!mysqli_stmt_execute($statement)) {
        mysqli_stmt_close($statement);
        $respond(500, 'Unable to delete service.');
    }
    $deletedRows = mysqli_stmt_affected_rows($statement);
    mysqli_stmt_close($statement);
} catch (mysqli_sql_exception $exception) {
    error_log('Service deletion failed: ' . $exception->getMessage());
    $respond(500, 'Unable to delete service.');
}

if ($deletedRows === 0) {
    $respond(404, 'Service not found.');
}

$respond(200, 'Service deleted successfully.');
