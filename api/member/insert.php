<?php

require __DIR__ . "/../../utils/headers.php";
require __DIR__ . "/../../utils/middleware.php";

$authResult = userAuthenticateRequest();
if (!$authResult['authenticated']) {
    $data = [
        'status' => $authResult['status'],
        'message' => $authResult['message'],
    ];
    header("HTTP/1.0 " . $authResult['status']);
    echo json_encode($data);
    exit;
}

$respond = function ($status, $message) {
    http_response_code($status);
    echo json_encode(['status' => $status, 'message' => $message]);
    exit;
};

if ($requestMethod !== 'POST') {
    $respond(405, "$requestMethod Method Not Allowed");
}

require_once __DIR__ . "/../../_db-connect.php";
global $conn;

$intent = is_string($_GET['intent'] ?? null) ? strtolower(trim($_GET['intent'])) : '';
if ($intent === '') {
    $respond(400, 'intent is required.');
}
if (!in_array($intent, ['add', 'update'], true)) {
    $respond(400, "Invalid 'intent'. Allowed values are add or update.");
}

$input = $_POST ?: json_decode(file_get_contents('php://input'), true);
if (!is_array($input) || !$input) {
    $respond(400, 'Empty or invalid request data.');
}
$id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($intent === 'update' && !$id) {
    $respond(400, 'A valid id is required for update intent.');
}

$input['phone'] = $input['phone'] ?? $input['contactNo'] ?? null;
$fields = ['name', 'role', 'specialty', 'email', 'phone', 'description'];
foreach ($fields as $field) {
    if (!is_string($input[$field] ?? null)) {
        $respond(400, "$field is required.");
    }
    $input[$field] = trim($input[$field]);
    if ($input[$field] === '' && in_array($field, ['name', 'role', 'specialty', 'description'], true)) {
        $respond(400, "$field is required.");
    }
}
if (($intent === 'add' || $input['email'] !== '') && !filter_var($input['email'], FILTER_VALIDATE_EMAIL)) {
    $respond(400, 'Invalid email address.');
}

$linkedin = $input['linkedin'] ?? null;
if ($linkedin !== null) {
    if (!is_string($linkedin)) {
        $respond(400, 'Invalid LinkedIn profile URL.');
    }
    $linkedin = trim($linkedin);
    if ($linkedin !== '' && (!filter_var($linkedin, FILTER_VALIDATE_URL) ||
        !preg_match('~^https://(?:[a-z0-9-]+\.)*linkedin\.com/in/[^/?#\s]+(?:[/?#]\S*)?$~i', $linkedin))) {
        $respond(400, 'Invalid LinkedIn profile URL.');
    }
}

$uploads = [];
$extensions = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
foreach (['profile' => 'image', 'background' => 'coverImage'] as $key => $alias) {
    $file = $_FILES[$key] ?? $_FILES[$key . '_image'] ?? $_FILES[$alias] ?? null;
    $value = $input[$key] ?? $input[$key . '_image'] ?? $input[$alias] ?? '';
    if ($file && $file['error'] !== UPLOAD_ERR_NO_FILE) {
        if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']) || $file['size'] > 5242880) {
            $respond(400, "Invalid $key upload. Maximum size is 5 MB.");
        }
        $bytes = file_get_contents($file['tmp_name']);
    } elseif (is_string($value) && preg_match('~^data:image/(jpeg|png|webp);base64,~i', $value, $match)) {
        $bytes = base64_decode(substr($value, strlen($match[0])), true);
    } elseif ($value === '' || ($intent === 'update' && is_string($value) && !str_starts_with($value, 'data:'))) {
        // An omitted image stays empty on add and keeps its existing value on update.
        continue;
    } else {
        $respond(400, "Invalid $key image.");
    }
    $info = $bytes && strlen($bytes) <= 5242880 ? @getimagesizefromstring($bytes) : false;
    if (!$info || !isset($extensions[$info[2]])) {
        $respond(400, "Use a JPG, PNG or WebP image up to 5 MB for $key.");
    }
    $uploads[$key] = [$bytes, $extensions[$info[2]]];
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$created = [];
$removed = [];
$old = [];
try {
    $conn->begin_transaction();
    if ($intent === 'update') {
        $stmt = $conn->prepare('SELECT profile_image AS profile, background_image AS background FROM members WHERE id = ? FOR UPDATE');
        $stmt->execute([$id]);
        $old = $stmt->get_result()->fetch_assoc();
        if (!$old) {
            $conn->rollback();
            $respond(404, 'Member not found.');
        }
    }

    if ($input['email'] !== '') {
        $stmt = $conn->prepare('SELECT id FROM members WHERE email = ? AND id <> ? LIMIT 1');
        $stmt->execute([$input['email'], $intent === 'update' ? $id : 0]);
        if ($stmt->get_result()->num_rows) {
            $conn->rollback();
            $respond(400, 'A member with this email already exists.');
        }
    }

    $images = $old + ['profile' => '', 'background' => ''];
    // Keep the previous uploads in memory until commit so rollback can restore them.
    foreach ($old as $key => $filename) {
        if (!isset($uploads[$key]) || !preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/D', $filename ?? '')) {
            continue;
        }
        $previous = __DIR__ . "/images/$key/$filename";
        if (!is_file($previous)) {
            continue;
        }
        $backup = @file_get_contents($previous);
        if ($backup === false || !@unlink($previous)) {
            throw new RuntimeException("Cannot remove previous $key image.");
        }
        $removed[$previous] = $backup;
    }

    foreach ($uploads as $key => [$bytes, $extension]) {
        $dir = __DIR__ . "/images/$key";
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException("Cannot create $dir");
        }
        $images[$key] = bin2hex(random_bytes(16)) . ".$extension";
        $path = "$dir/" . $images[$key];
        $created[] = $path;
        if (@file_put_contents($path, $bytes) !== strlen($bytes)) {
            throw new RuntimeException("Cannot save $key image.");
        }
    }

    $values = array_map(fn($field) => $input[$field], $fields);
    $values[] = $images['profile'];
    $values[] = $images['background'];
    $set = 'name=?, `role`=?, specialty=?, email=?, phone=?, description=?, profile_image=?, background_image=?';
    // Older clients may omit linkedin on update. An empty string explicitly clears it.
    if ($intent === 'add' || $linkedin !== null) {
        $set .= ', linkedin=?';
        $values[] = $linkedin ?? '';
    }
    if ($intent === 'add') {
        $stmt = $conn->prepare("INSERT INTO members SET $set");
    } else {
        $stmt = $conn->prepare("UPDATE members SET $set WHERE id=?");
        $values[] = $id;
    }
    $stmt->execute($values);
    $conn->commit();
} catch (Throwable $e) {
    foreach ($created as $path) {
        @unlink($path);
    }
    foreach ($removed as $previous => $backup) {
        if (@file_put_contents($previous, $backup) !== strlen($backup)) {
            error_log("Could not restore member image: $previous");
        }
    }
    $conn->rollback();
    if ($e instanceof mysqli_sql_exception && $e->getCode() === 1062) {
        $respond(400, 'A member with this email already exists.');
    }
    error_log($e->getMessage());
    $respond(500, 'Could not save member.');
}

$message = $intent === 'add' ? 'Member added successfully.' : 'Member updated successfully.';
if ($intent === 'add') {
    $reservation = null;
    $sent = false;
    try {
        require_once __DIR__ . '/../../PHPMailer/Exception.php';
        require_once __DIR__ . '/../../PHPMailer/PHPMailer.php';
        require_once __DIR__ . '/../../PHPMailer/SMTP.php';
        require_once __DIR__ . '/../../utils/email-safety.php';

        $reservation = reserveEmailSend($conn, $input['email'], 'member_welcome');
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
        $mail->Subject = 'Welcome to the Digital Backlink team!';

        $greeting = "Dear {$input['name']},";
        $welcome = "We're delighted to welcome you to Digital Backlink as {$input['role']}. We look forward to learning from your experience in {$input['specialty']} and working together on our clients' projects.";
        $details = 'We’ve added your profile to our team directory. If you’d like to change your bio, photos, or contact details, please let your team lead know.';
        $mail->AltBody = "$greeting\n\n$welcome\n\n$details\n\nWarm regards,\nThe Digital Backlink Team";
        $mail->Body = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">'
            . '<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600&amp;family=SUSE:wght@400;500;600;700&amp;display=swap" rel="stylesheet"></head>'
            . '<body style="font-family:Poppins,Arial,sans-serif;padding:25px;color:#222;line-height:1.6"><div style="max-width:560px;margin:auto">'
            . '<img src="https://api.digitalbacklink.com/images/logo.png" alt="Digital Backlink" width="180" style="display:block;max-width:100%;height:auto;margin:0 auto 20px;border:0">'
            . '<h2 style="font-family:SUSE,Arial,sans-serif;text-align:center;color:#0072C3">Welcome to the team!</h2>'
            . '<p>' . htmlspecialchars($greeting, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>'
            . '<p>' . htmlspecialchars($welcome, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>'
            . '<p>' . $details . '</p><p>Warm regards,<br><strong>The Digital Backlink Team</strong></p></div></body></html>';
        $sent = $mail->send();
    } catch (Throwable $error) {
        error_log('Member welcome email failed: ' . $error->getMessage());
    } finally {
        if (!empty($reservation['event_id'])) {
            try {
                completeEmailSendReservation($conn, (int)$reservation['event_id'], $sent);
            } catch (Throwable $error) {
                error_log('Member welcome email tracking failed: ' . $error->getMessage());
            }
        }
    }
    $message .= $sent ? ' Welcome email sent.' : ' The welcome email could not be sent.';
}
$respond(200, $message);
