<?php

require __DIR__ . '/../../utils/headers.php';

$respond = function (int $status, string $message): void {
    http_response_code($status);
    echo json_encode(['status' => $status, 'message' => $message]);
    exit;
};

$isPublic = isset($_GET['isPublic']) && $_GET['isPublic'] === 'true';
if (!$isPublic) {
    require __DIR__ . '/../../utils/middleware.php';
    $authResult = userAuthenticateRequest();
    if (!$authResult['authenticated']) {
        $respond($authResult['status'], $authResult['message']);
    }
}

if ($requestMethod !== 'GET') {
    header('Allow: GET, OPTIONS');
    $respond(405, $requestMethod . ' Method Not Allowed');
}

header('Cache-Control: private, no-store');

$limit = 12;
$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, $limit)],
]);
$page = $page === false ? 1 : $page;
$offset = ($page - 1) * $limit;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    require_once __DIR__ . '/../../_db-connect.php';
    $condition = $isPublic ? ' WHERE `display` = 1' : '';
    // Summarize the full matching set, independently of the requested page.
    $countResult = $conn->query("SELECT COUNT(*) AS `total`,
        COALESCE(AVG(`rating`), 0) AS `average_rating`,
        COUNT(CASE WHEN `rating` BETWEEN 4 AND 5 THEN 1 END) AS `positive`
        FROM `feedbacks`$condition");
    $counts = $countResult->fetch_assoc();
    $countResult->free();

    $columns = '`id`, `name`, `rating`, `message`, `display`, `created_at`';
    if (!$isPublic) {
        $columns .= ', `email`';
    }
    $sql = "SELECT $columns FROM `feedbacks`$condition ORDER BY `id` ASC";
    if (!$isPublic) {
        $sql .= " LIMIT $limit OFFSET $offset";
    }
    $result = $conn->query($sql);
    $feedbacks = $result->fetch_all(MYSQLI_ASSOC);
    $result->free();
} catch (Throwable $error) {
    error_log('Feedback listing failed: ' . $error->getMessage());
    $respond(500, 'Unable to fetch feedbacks.');
}

$data = [
    'status' => 200,
    'message' => 'Feedbacks fetched successfully.',
    'totalCount' => (int)$counts['total'],
    'averageRating' => round((float)$counts['average_rating'], 2),
    'positiveCount' => (int)$counts['positive'],
];
if (!$isPublic) {
    $data['currentPage'] = $page;
}
$data['feedbacks'] = $feedbacks;

http_response_code(200);
echo json_encode($data);
