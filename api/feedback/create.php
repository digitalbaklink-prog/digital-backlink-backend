<?php

define('REQUIRE_ALLOWED_ORIGIN', true);
define('SKIP_SESSION', true);
require_once __DIR__ . '/../../utils/headers.php';

$respond = function (int $status, string $message, array $extra = []): void {
    http_response_code($status);
    echo json_encode(array_merge(['status' => $status, 'message' => $message], $extra));
    exit;
};

if ($requestMethod !== 'POST') {
    header('Allow: POST, OPTIONS');
    $respond(405, 'Method not allowed.');
}

$rawInput = file_get_contents('php://input', false, null, 0, 32769);
if ($rawInput === false || strlen($rawInput) > 32768) {
    $respond(413, 'Request body is too large.');
}
$input = json_decode($rawInput, true);
if (!is_array($input) || json_last_error() !== JSON_ERROR_NONE) {
    $respond(400, 'A valid JSON object is required.');
}
$limits = ['name' => 150, 'email' => 254, 'message' => 10000];
foreach ($limits as $field => $limit) {
    if (!isset($input[$field]) || !is_string($input[$field]) || trim($input[$field]) === '') {
        $respond(400, "$field is required and must be a non-empty string.");
    }
    $input[$field] = trim($input[$field]);
    if (strlen($input[$field]) > $limit) {
        $respond(400, "$field exceeds the maximum length of $limit bytes.");
    }
    if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $input[$field])
        || ($field !== 'message' && preg_match('/[\r\n]/', $input[$field]))) {
        $respond(400, "$field contains invalid characters.");
    }
}
if (!filter_var($input['email'], FILTER_VALIDATE_EMAIL)) {
    $respond(400, 'Please provide a valid email address.');
}
if (!isset($input['rating']) || !is_int($input['rating']) || $input['rating'] < 1 || $input['rating'] > 5) {
    $respond(400, 'rating must be an integer between 1 and 5.');
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    require_once __DIR__ . '/../../_db-connect.php';
    $createdAt = date('Y-m-d H:i:s');
    $stmt = $conn->prepare('INSERT INTO feedbacks (name, email, rating, message, created_at) VALUES (?, ?, ?, ?, ?)');
    $stmt->bind_param('ssiss', $input['name'], $input['email'], $input['rating'], $input['message'], $createdAt);
    $stmt->execute();
    $stmt->close();
} catch (Throwable $error) {
    error_log('Feedback save failed: ' . $error->getMessage());
    $respond(500, 'Your feedback could not be saved. Please try again later.');
}

require_once __DIR__ . '/../../PHPMailer/Exception.php';
require_once __DIR__ . '/../../PHPMailer/PHPMailer.php';
require_once __DIR__ . '/../../PHPMailer/SMTP.php';

$escape = static function (string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};
$template = static function (string $heading, string $content) use ($escape): string {
    return '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1.0"></head>'
        . '<body style="font-family:Poppins,Arial,sans-serif;padding:25px;color:#222;line-height:1.6">'
        . '<div style="max-width:560px;margin:auto">'
        . '<img src="https://api.digitalbacklink.com/images/logo.png" alt="Digital Backlink" width="180" style="display:block;max-width:100%;height:auto;margin:0 auto 20px;border:0">'
        . '<h2 style="font-family:SUSE,Arial,sans-serif;text-align:center;color:#0072C3">' . $escape($heading) . '</h2>'
        . $content . '<hr style="border:0;border-top:1px solid #eee;margin-top:24px">'
        . '<p style="font-size:12px;color:#666">Digital Backlink | This is an automatically generated email.</p>'
        . '</div></body></html>';
};
$createMailer = static function (string $account) {
    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = (string)getenv('SMTP_HOST');
    $mail->SMTPAuth = true;
    $mail->Username = (string)getenv('SMTP_' . $account . '_MAIL');
    $mail->Password = (string)getenv('SMTP_' . $account . '_PASSWORD');
    $mail->Port = (int)getenv('SMTP_PORT');
    $mail->SMTPSecure = $mail->Port === 587
        ? \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS
        : \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
    $mail->Timeout = 20;
    $mail->CharSet = 'UTF-8';
    $mail->setFrom($mail->Username, 'Digital Backlink');
    $mail->isHTML(true);
    return $mail;
};

// Feedback is already saved. Attempt both emails independently to avoid duplicate submissions.
$confirmationSent = false;
$notificationSent = false;
try {
    $mail = $createMailer('SUPPORT');
    $mail->addAddress($input['email'], $input['name']);
    $mail->addCustomHeader('Auto-Submitted', 'auto-replied');
    $mail->Subject = 'Thank you for your feedback - Digital Backlink';
    $mail->Body = $template('Thank you for your feedback', '<p>Dear ' . $escape($input['name']) . ',</p>'
        . '<p>Thank you for taking the time to share your feedback with Digital Backlink.</p>'
        . '<p>We have received your feedback and appreciate your perspective. Your comments help us understand your experience and identify opportunities to improve our services.</p>'
        . '<p>Our team will review your submission carefully. Thank you for helping us serve you better.</p>'
        . '<p>Warm regards,<br><strong>The Digital Backlink Team</strong></p>');
    $mail->AltBody = "Dear {$input['name']},\n\nThank you for taking the time to share your feedback with Digital Backlink.\n\nWe have received your feedback and appreciate your perspective. Your comments help us understand your experience and identify opportunities to improve our services.\n\nOur team will review your submission carefully. Thank you for helping us serve you better.\n\nWarm regards,\nThe Digital Backlink Team";
    $confirmationSent = $mail->send();
    if (!$confirmationSent) {
        throw new RuntimeException('Feedback confirmation email was not accepted.');
    }
} catch (Throwable $error) {
    error_log('Feedback confirmation email failed: ' . $error->getMessage());
}

try {
    $mail = $createMailer('NOREPLY');
    $mail->addAddress('contact.digitalbacklink@gmail.com', 'Digital Backlink');
    $mail->addReplyTo($input['email'], $input['name']);
    $mail->Subject = 'New feedback awaiting review - Digital Backlink';
    $rows = '';
    $plainDetails = '';
    foreach (['name' => 'Name', 'email' => 'Email', 'rating' => 'Rating', 'message' => 'Message'] as $field => $label) {
        $value = $field === 'rating' ? $input[$field] . ' / 5' : $input[$field];
        $rows .= '<tr><th style="text-align:left;vertical-align:top;padding:10px;border-bottom:1px solid #eee">' . $label
            . '</th><td style="padding:10px;border-bottom:1px solid #eee;overflow-wrap:anywhere">' . nl2br($escape($value)) . '</td></tr>';
        $plainDetails .= "$label: $value\n";
    }
    $mail->Body = $template('New feedback awaiting review', '<p>Hello Team,</p>'
        . '<p>' . $escape($input['name']) . ' has submitted feedback to Digital Backlink.</p>'
        . '<table style="width:100%;border-collapse:collapse">' . $rows . '</table>'
        . '<p>Please sign in to the admin portal to review this submission and decide whether it should be displayed on the website. Update its display status after completing your review.</p>'
        . '<p>Warm regards,<br><strong>The Digital Backlink Team</strong></p>');
    $mail->AltBody = "Hello Team,\n\n{$input['name']} has submitted feedback to Digital Backlink.\n\n$plainDetails\nPlease sign in to the admin portal to review this submission and decide whether it should be displayed on the website. Update its display status after completing your review.\n\nWarm regards,\nThe Digital Backlink Team";
    $notificationSent = $mail->send();
    if (!$notificationSent) {
        throw new RuntimeException('Feedback notification email was not accepted.');
    }
} catch (Throwable $error) {
    error_log('Feedback notification email failed: ' . $error->getMessage());
}

$message = 'Thank you for your feedback. Your submission has been saved successfully.';
if (!$confirmationSent || !$notificationSent) {
    $message .= ' One or more notification emails could not be sent.';
}
$respond(200, $message, ['feedback_saved' => true, 'confirmation_sent' => $confirmationSent, 'notification_sent' => $notificationSent]);
