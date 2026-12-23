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
    header('Allow: POST, OPTIONS');
    $respond(405, $requestMethod . ' Method Not Allowed');
}

$inputData = json_decode(file_get_contents('php://input'), true);
if (!is_array($inputData) || json_last_error() !== JSON_ERROR_NONE) {
    $respond(400, 'A valid JSON object is required.');
}
if (!isset($inputData['id']) || $inputData['id'] === '') {
    $respond(400, 'id is required.');
}
if ((!is_int($inputData['id']) && !is_string($inputData['id'])) ||
    !preg_match('/^[1-9][0-9]*$/', trim((string)$inputData['id']))) {
    $respond(400, 'id must be a positive integer.');
}
if (!isset($inputData['status']) || !is_bool($inputData['status'])) {
    $respond(400, 'status is required and must be a boolean (true or false).');
}
$id = trim((string)$inputData['id']);
$display = $inputData['status'] ? 1 : 0;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    require_once __DIR__ . '/../../_db-connect.php';
    $stmt = $conn->prepare('UPDATE feedbacks SET `display` = ? WHERE id = ? LIMIT 1');
    $stmt->bind_param('is', $display, $id);
    $stmt->execute();
    $updated = $stmt->affected_rows;
    $stmt->close();

    // An unchanged display value is still a successful update for an existing row.
    if ($updated === 0) {
        $stmt = $conn->prepare('SELECT id FROM feedbacks WHERE id = ? LIMIT 1');
        $stmt->bind_param('s', $id);
        $stmt->execute();
        $stmt->store_result();
        $exists = $stmt->num_rows > 0;
        $stmt->close();
        if (!$exists) {
            $respond(404, 'Feedback not found.');
        }
    }
} catch (Throwable $error) {
    error_log('Feedback status update failed: ' . $error->getMessage());
    $respond(500, 'Unable to update feedback status.');
}

$respond(200, 'Feedback status updated successfully.');
