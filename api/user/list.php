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

if ($requestMethod !== 'GET') {
    $respond(405, $requestMethod . ' Method Not Allowed');
}

require_once __DIR__ . '/../../_db-connect.php';
global $conn;

header('Cache-Control: private, no-store');

$limit = 12;
$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, $limit)],
]);
$page = $page === false ? 1 : $page;
$offset = ($page - 1) * $limit;

try {
    $countResult = mysqli_query($conn, 'SELECT COUNT(*) AS `total` FROM `users`');
    if (!$countResult) {
        $respond(500, 'Unable to fetch users.');
    }
    $totalUsers = (int) mysqli_fetch_assoc($countResult)['total'];
    mysqli_free_result($countResult);

    $sql = "SELECT `id`, `name`, `email`, `phone`, `status`, `type`
            FROM `users` ORDER BY `id` ASC LIMIT $limit OFFSET $offset";
    $result = mysqli_query($conn, $sql);
    if (!$result) {
        $respond(500, 'Unable to fetch users.');
    }
    $users = mysqli_fetch_all($result, MYSQLI_ASSOC);
    mysqli_free_result($result);
} catch (mysqli_sql_exception $exception) {
    error_log('User listing failed: ' . $exception->getMessage());
    $respond(500, 'Unable to fetch users.');
}

http_response_code(200);
echo json_encode([
    'status' => 200,
    'message' => 'All users fetched.',
    'totalCount' => $totalUsers,
    'currentPage' => $page,
    'users' => $users,
]);
