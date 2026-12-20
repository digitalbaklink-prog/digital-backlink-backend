<?php

require __DIR__ . '/../../utils/headers.php';
require __DIR__ . '/../../utils/middleware.php';

$respond = function (int $status, string $message): void {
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

$inputData = $_POST ?: json_decode(file_get_contents('php://input'), true);
if (!is_array($inputData) || empty($inputData)) {
    $respond(400, 'Empty or invalid request data.');
}
if (!isset($inputData['id']) || $inputData['id'] === '') {
    $respond(400, 'id is required.');
}
if ((!is_int($inputData['id']) && !is_string($inputData['id'])) ||
    !preg_match('/^[1-9][0-9]*$/', trim((string)$inputData['id']))) {
    $respond(400, 'id must be a positive integer.');
}
$id = trim((string)$inputData['id']);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    require_once __DIR__ . '/../../_db-connect.php';
    $stmt = $conn->prepare('DELETE FROM feedbacks WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $deleted = $stmt->affected_rows;
    $stmt->close();
    if ($deleted === 0) {
        $respond(404, 'Feedback not found.');
    }
} catch (Throwable $error) {
    error_log('Feedback deletion failed: ' . $error->getMessage());
    $respond(500, 'Unable to delete feedback.');
}

$respond(200, 'Feedback deleted successfully.');
