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
// Accept the common camelCase spelling as well as the API's snake_case key.
if (!array_key_exists('company_name', $input) && array_key_exists('companyName', $input)) {
    $input['company_name'] = $input['companyName'];
}
$limits = ['name' => 150, 'email' => 254, 'phone' => 40, 'company_name' => 200, 'service' => 200, 'message' => 10000];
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
if (!preg_match('/^\+?[0-9 ().-]{6,40}$/', $input['phone'])
    || strlen(preg_replace('/\D/', '', $input['phone'])) < 6) {
    $respond(400, 'Please provide a valid phone number.');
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

try {
    $mail = $createMailer('NOREPLY');
    // $mail->addAddress('contact.digitalbacklink@gmail.com', 'Digital Backlink');
    $mail->addAddress('mreshmi099@gmail.com', 'Digital Backlink');
    $mail->addReplyTo($input['email'], $input['name']);
    $mail->Subject = 'New website enquiry - Digital Backlink';
    $rows = '';
    $plainDetails = '';
    foreach (['name' => 'Name', 'email' => 'Email', 'phone' => 'Phone', 'company_name' => 'Company', 'service' => 'Service', 'message' => 'Message'] as $field => $label) {
        $rows .= '<tr><th style="text-align:left;vertical-align:top;padding:10px;border-bottom:1px solid #eee">' . $label
            . '</th><td style="padding:10px;border-bottom:1px solid #eee;overflow-wrap:anywhere">' . nl2br($escape($input[$field])) . '</td></tr>';
        $plainDetails .= "$label: {$input[$field]}\n";
    }
    $mail->Body = $template('New website enquiry', '<p>Hello Team,</p><p>A prospective client has contacted Digital Backlink. Please review the enquiry below and follow up with them.</p>'
        . '<table style="width:100%;border-collapse:collapse">' . $rows . '</table><p>Use Reply to respond directly to the contact person.</p>');
    $mail->AltBody = "Hello Team,\n\nA prospective client has contacted Digital Backlink.\n\n$plainDetails\nPlease follow up with them. Use Reply to respond directly to the contact person.\n\nDigital Backlink\nAutomatically generated website enquiry.";
    if (!$mail->send()) {
        throw new RuntimeException('Enquiry email was not accepted.');
    }
} catch (Throwable $error) {
    error_log('Contact enquiry email failed: ' . $error->getMessage());
    $respond(500, 'Your enquiry could not be sent. Please try again later.', ['enquiry_sent' => false, 'confirmation_sent' => false]);
}

try {
    $mail = $createMailer('SUPPORT');
    $mail->addAddress($input['email'], $input['name']);
    $mail->addCustomHeader('Auto-Submitted', 'auto-replied');
    $mail->Subject = 'Thank you for contacting Digital Backlink';
    $mail->Body = $template('Thank you for contacting us', '<p>Dear ' . $escape($input['name']) . ',</p>'
        . '<p>Thank you for reaching out to Digital Backlink and sharing your interest in our services.</p>'
        . '<p>We have received your enquiry about <strong>' . $escape($input['service']) . '</strong>. Our team will review your message and get in touch with you soon to discuss your requirements.</p>'
        . '<p>This is an automatically generated acknowledgement. Please do not reply to this email.</p>'
        . '<p>We appreciate the opportunity to connect with you.</p><p>Warm regards,<br><strong>The Digital Backlink Team</strong></p>');
    $mail->AltBody = "Dear {$input['name']},\n\nThank you for reaching out to Digital Backlink and sharing your interest in our services.\n\nWe have received your enquiry about {$input['service']}. Our team will review your message and get in touch with you soon to discuss your requirements.\n\nThis is an automatically generated acknowledgement. Please do not reply to this email.\n\nWe appreciate the opportunity to connect with you.\n\nWarm regards,\nThe Digital Backlink Team";
    if (!$mail->send()) {
        throw new RuntimeException('Confirmation email was not accepted.');
    }
} catch (Throwable $error) {
    error_log('Contact confirmation email failed: ' . $error->getMessage());
    // The enquiry was already delivered; do not encourage duplicate submissions.
    $respond(200, 'Your enquiry has been sent, but the confirmation email could not be sent. Our team will contact you soon.', ['enquiry_sent' => true, 'confirmation_sent' => false]);
}
$respond(200, 'Thank you for contacting Digital Backlink. Your enquiry and confirmation email have been sent successfully.', ['enquiry_sent' => true, 'confirmation_sent' => true]);
