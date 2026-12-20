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
    $countResult = mysqli_query($conn, "SELECT COUNT(*) AS `total`,
            COUNT(CASE WHEN `status` = 1 THEN 1 END) AS `active`,
            COUNT(CASE WHEN `status` = 0 THEN 1 END) AS `inactive`
            FROM `users` WHERE `type` = 'employee'");
    if (!$countResult) {
        $respond(500, 'Unable to fetch users.');
    }
    $counts = mysqli_fetch_assoc($countResult);
    $totalUsers = (int) $counts['total'];
    $activeUsers = (int) $counts['active'];
    $inactiveUsers = (int) $counts['inactive'];
    mysqli_free_result($countResult);

    $sql = "SELECT `id`, `name`, `email`, `phone`, `status`, `type`
            FROM `users` WHERE `type` = 'employee'
            ORDER BY `id` ASC LIMIT $limit OFFSET $offset";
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
    'activeCount' => $activeUsers,
    'inactiveCount' => $inactiveUsers,
    'currentPage' => $page,
    'users' => $users,
]);
