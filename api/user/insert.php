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
if ($requestMethod !== 'POST') {
    $respond(405, "$requestMethod Method Not Allowed");
}

require_once __DIR__ . '/../../_db-connect.php';
global $conn;

$intent = is_string($_GET['intent'] ?? null) ? strtolower(trim($_GET['intent'])) : '';
if ($intent === '') {
    $respond(400, 'intent is required.');
}
if (!in_array($intent, ['add', 'update'], true)) {
    $respond(400, "Invalid 'intent'. Allowed values are add or update.");
}

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input) || !$input) {
    $respond(400, 'Empty or invalid request data.');
}
foreach (['name', 'email', 'phone'] as $field) {
    if (!is_string($input[$field] ?? null) || trim($input[$field]) === '') {
        $respond(400, "$field is required and must be a non-empty string.");
    }
}
if (!filter_var($input['email'], FILTER_VALIDATE_EMAIL)) {
    $respond(400, 'Invalid email address.');
}
if (!isset($input['status']) || !is_int($input['status']) || !in_array($input['status'], [0, 1], true)) {
    $respond(400, 'status must be an integer: 0 or 1.');
}
$id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($intent === 'update' && !$id) {
    $respond(400, 'A valid id is required for update intent.');
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $conn->begin_transaction();
    if ($intent === 'update') {
        $stmt = $conn->prepare("SELECT id FROM users WHERE id = ? AND type = 'employee' FOR UPDATE");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $exists = $stmt->get_result()->num_rows > 0;
        $stmt->close();
        if (!$exists) {
            $conn->rollback();
            $respond(404, 'Employee not found.');
        }
    }

    $excludeId = $intent === 'update' ? $id : 0;
    $stmt = $conn->prepare('SELECT id FROM users WHERE (email = ? OR phone = ?) AND id <> ? LIMIT 1');
    $stmt->bind_param('ssi', $input['email'], $input['phone'], $excludeId);
    $stmt->execute();
    $duplicate = $stmt->get_result()->num_rows > 0;
    $stmt->close();
    if ($duplicate) {
        $conn->rollback();
        $respond(400, 'A user with this email or phone already exists.');
    }

    if ($intent === 'add') {
        $plainPassword = bin2hex(random_bytes(10));
        $hashedPassword = password_hash($plainPassword, PASSWORD_DEFAULT);
        $stmt = $conn->prepare("INSERT INTO users (name, email, phone, password, status, type) VALUES (?, ?, ?, ?, ?, 'employee')");
        $stmt->bind_param('ssssi', $input['name'], $input['email'], $input['phone'], $hashedPassword, $input['status']);
    } else {
        $stmt = $conn->prepare("UPDATE users SET name = ?, email = ?, phone = ?, status = ?, type = 'employee' WHERE id = ? AND type = 'employee'");
        $stmt->bind_param('sssii', $input['name'], $input['email'], $input['phone'], $input['status'], $id);
    }
    $stmt->execute();
    $stmt->close();
    $conn->commit();
} catch (Throwable $error) {
    $conn->rollback();
    if ($error instanceof mysqli_sql_exception && $error->getCode() === 1062) {
        $respond(400, 'A user with this email or phone already exists.');
    }
    error_log('Employee save failed: ' . $error->getMessage());
    $respond(500, 'Could not save employee.');
}

if ($intent === 'update') {
    $respond(200, 'Employee updated successfully.');
}

// Send after commit so an email failure does not roll back a created account.
$reservation = null;
$sent = false;
try {
    require_once __DIR__ . '/../../PHPMailer/Exception.php';
    require_once __DIR__ . '/../../PHPMailer/PHPMailer.php';
    require_once __DIR__ . '/../../PHPMailer/SMTP.php';
    require_once __DIR__ . '/../../utils/email-safety.php';

    $reservation = reserveEmailSend($conn, $input['email'], 'employee_welcome');
    if (!$reservation['allowed']) {
        throw new RuntimeException($reservation['reason']);
    }

    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = getenv('SMTP_HOST');
    $mail->SMTPAuth = true;
    $mail->Username = getenv('SMTP_NOREPLY_MAIL');
    $mail->Password = getenv('SMTP_NOREPLY_PASSWORD');
    $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
    $mail->Port = (int)getenv('SMTP_PORT');
    $mail->CharSet = 'UTF-8';
    $mail->setFrom(getenv('SMTP_NOREPLY_MAIL'), 'Digital Backlink');
    $mail->addAddress($input['email'], $input['name']);
    $mail->isHTML(true);
    $mail->Subject = 'Your Digital Backlink account has been created';

    $escape = fn($value) => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $mail->Body = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">'
        . '<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600&amp;family=SUSE:wght@400;500;600;700&amp;display=swap" rel="stylesheet"></head>'
        . '<body style="font-family:Poppins,Arial,sans-serif;padding:25px;color:#222;line-height:1.6"><div style="max-width:560px;margin:auto">'
        . '<img src="https://api.digitalbacklink.com/images/logo.png" alt="Digital Backlink" width="180" style="display:block;max-width:100%;height:auto;margin:0 auto 20px;border:0">'
        . '<h2 style="font-family:SUSE,Arial,sans-serif;text-align:center;color:#0072C3">Welcome to the team!</h2>'
        . '<p>Dear ' . $escape($input['name']) . ',</p>'
        . '<p>Your Digital Backlink employee account has been created successfully.</p>'
        . '<p>You can use either your email address or phone number as your username.</p>'
        . '<p>Username: <strong>' . $escape($input['email']) . ' / ' . $escape($input['phone']) . '</strong><br>'
        . 'Password: <strong>' . $escape($plainPassword) . '</strong></p>'
        . '<p>Please keep your login details secure.</p>'
        . '<p>Warm regards,<br><strong>The Digital Backlink Team</strong></p></div></body></html>';
    $mail->AltBody = "Dear {$input['name']},\n\nYour Digital Backlink employee account has been created successfully."
        . "\nUse either your email address or phone number as your username."
        . "\nUsername: {$input['email']} / {$input['phone']}\nPassword: $plainPassword"
        . "\n\nPlease keep your login details secure.\n\nWarm regards,\nThe Digital Backlink Team";
    $sent = $mail->send();
} catch (Throwable $error) {
    error_log('Employee account email failed: ' . $error->getMessage());
} finally {
    if (!empty($reservation['event_id'])) {
        try {
            completeEmailSendReservation($conn, (int)$reservation['event_id'], $sent);
        } catch (Throwable $error) {
            error_log('Employee account email tracking failed: ' . $error->getMessage());
        }
    }
}

$respond(200, $sent
    ? 'Employee created successfully. Account details have been emailed to the user.'
    : 'Employee created successfully, but the account email could not be sent.');
