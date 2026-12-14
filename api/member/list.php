<?php

require __DIR__ . "/../../utils/headers.php";

$respond = function ($status, $message) {
    http_response_code($status);
    echo json_encode(['status' => $status, 'message' => $message]);
    exit;
};

$isPublic = isset($_GET['showAll']) && $_GET['showAll'] === 'true';
if (!$isPublic) {
    require __DIR__ . "/../../utils/middleware.php";
    $authResult = userAuthenticateRequest();
    if (!$authResult['authenticated']) {
        $respond($authResult['status'], $authResult['message']);
    }
}

if ($requestMethod !== 'GET') {
    $respond(405, $requestMethod . ' Method Not Allowed');
}

require_once __DIR__ . "/../../_db-connect.php";
global $conn;

header("Cache-Control: private, no-store");

$limit = 12;
$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, $limit)],
]);
$page = $page === false ? 1 : $page;
$offset = ($page - 1) * $limit;

$search = $_GET['search'] ?? '';
if (!is_string($search)) {
    $respond(400, 'search must be a string.');
}
$search = mysqli_real_escape_string($conn, $search);
$searchCondition = $search !== '' ? " WHERE `name` LIKE '%$search%'" : '';

try {
    if (!$isPublic) {
        $countResult = mysqli_query($conn, "SELECT COUNT(*) AS `total` FROM `members`$searchCondition");
        if (!$countResult) {
            $respond(500, 'Unable to fetch members.');
        }
        $totalMembers = (int) mysqli_fetch_assoc($countResult)['total'];
        mysqli_free_result($countResult);
    }

    $columns = '`id`, `name`, `profile_image`, `background_image`, `role`, `specialty`, `linkedin`, `description`';
    if (!$isPublic) {
        $columns .= ', `email`, `phone`';
    }
    $sql = "SELECT $columns FROM `members`$searchCondition ORDER BY `id` ASC";
    if (!$isPublic) {
        $sql .= " LIMIT $limit OFFSET $offset";
    }
    $result = mysqli_query($conn, $sql);
    if (!$result) {
        $respond(500, 'Unable to fetch members.');
    }
    $members = mysqli_fetch_all($result, MYSQLI_ASSOC);
    mysqli_free_result($result);
} catch (mysqli_sql_exception $exception) {
    error_log('Member listing failed: ' . $exception->getMessage());
    $respond(500, 'Unable to fetch members.');
}

$data = [
    'status' => 200,
    'message' => 'All members fetched.',
];
if (!$isPublic) {
    $data['totalCount'] = $totalMembers;
    $data['currentPage'] = $page;
}
$data['members'] = $members;

http_response_code(200);
echo json_encode($data);
