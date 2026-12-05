<?php

require_once __DIR__ . '/../utils/headers.php';

if ($requestMethod === 'POST') {
    require __DIR__ . "/../_db-connect.php";
    global $conn;

    $inputData = json_decode(file_get_contents("php://input"), true);

    if (!is_array($inputData) || !isset($inputData['username'], $inputData['password']) || !is_string($inputData['username']) || !is_string($inputData['password']) || trim($inputData['username']) === '' || $inputData['password'] === '') {
        $response = [
            'success' => false,
            'status' => 400,
            'message' => 'Bad Request: No input data provided.'
        ];
        header("HTTP/1.0 400 Bad Request");
        echo json_encode($response);
        exit;
    }

    $username = mysqli_real_escape_string($conn, $inputData['username']);
    $password = $inputData['password'];

    $sql = "SELECT * FROM `users` WHERE `email`='$username' OR `phone`='$username'";
    $result = mysqli_query($conn, $sql);

    if (!$result) {
        $response = [
            'success' => false,
            'status' => 500,
            'message' => 'Database error: ' . mysqli_error($conn)
        ];
        header("HTTP/1.0 500 Internal Server Error");
        echo json_encode($response);
        exit;
    }

    if (mysqli_num_rows($result) === 0) {
        $response = [
            'success' => false,
            'status' => 404,
            'message' => 'User not found.'
        ];
        header("HTTP/1.0 404 Not Found");
        echo json_encode($response);
        exit;
    } else {
        $data = mysqli_fetch_assoc($result);
        $userId = $data['id'];
        $accountStatus = isset($data['status']) ? (int) $data['status'] : 0;

        if ($accountStatus !== 1) {
            $response = [
                'success' => false,
                'status' => 403,
                'message' => 'Your account is currently deactivated. Please contact an administrator for assistance.'
            ];
            header("HTTP/1.0 403 Forbidden");
            echo json_encode($response);
            exit;
        }
        if (password_verify($password, $data['password'])) {
            require_once __DIR__ . '/../PHPMailer/Exception.php';
            require_once __DIR__ . '/../PHPMailer/PHPMailer.php';
            require_once __DIR__ . '/../PHPMailer/SMTP.php';
            require_once __DIR__ . '/../utils/email-safety.php';

            $emailReservation = null;
            $sent = false;
            try {
                $recipient = trim((string)($data['email'] ?? ''));
                if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
                    throw new RuntimeException('Account email is invalid.');
                }

                $emailReservation = reserveEmailSend($conn, $recipient, 'otp');
                if (!$emailReservation['allowed']) {
                    header('Retry-After: ' . $emailReservation['retry_after']);
                    http_response_code(429);
                    echo json_encode([
                        'success' => false,
                        'status' => 429,
                        'message' => $emailReservation['reason']
                    ]);
                    exit;
                }

                $otp = (string)random_int(100000, 999999);
                $expiresAt = date('Y-m-d H:i:s', time() + 600);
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
                $mail->addAddress($recipient, (string)($data['name'] ?? ''));
                $mail->isHTML(true);
                $mail->Subject = 'OTP for Authentication';
                $mail->AltBody = 'Your Digital Backlink sign-in code is ' . $otp . '. It is valid for 10 minutes. If you did not request this code, please ignore this email or contact support.';
                $mail->Body = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600&amp;family=SUSE:wght@400;500;600;700&amp;display=swap" rel="stylesheet"></head><body style="font-family:SUSE,Arial,sans-serif;text-align:center;padding:25px;color:#222">'
                    . '<img src="https://api.digitalbacklink.com/images/logo.png" alt="Digital Backlink" width="180" style="display:block;width:180px;max-width:100%;height:auto;margin:0 auto 20px;border:0;"><h3 style="font-family:SUSE,Arial,sans-serif;">Verify Your Identity</h3>'
                    . '<p style="font-family:Poppins,Arial,sans-serif;">Use this one-time password to complete your sign-in. This code is valid for <strong>10 minutes</strong>.</p>'
                    . '<p style="font-family:SUSE,Arial,sans-serif;font-size:28px;letter-spacing:4px;color:#0072C3;background:#EFF1F2;padding:15px">'
                    . substr($otp, 0, 3) . ' ' . substr($otp, 3) . '</p>'
                    . '<p style="font-family:Poppins,Arial,sans-serif;">If you did not request this code, please ignore this email or contact support.</p></body></html>';
                $mail->send();
                $sent = true;

                $stmt = mysqli_prepare($conn, 'UPDATE `users` SET `auth_otp` = ?, `expire_at` = ? WHERE `id` = ?');
                if (!$stmt) {
                    throw new RuntimeException('Failed to prepare OTP update.');
                }
                try {
                    mysqli_stmt_bind_param($stmt, 'sss', $otp, $expiresAt, $userId);
                    if (!mysqli_stmt_execute($stmt)) {
                        throw new RuntimeException('Failed to save OTP.');
                    }
                } finally {
                    mysqli_stmt_close($stmt);
                }

                http_response_code(200);
                echo json_encode([
                    'success' => true,
                    'status' => 200,
                    'message' => 'OTP has been sent to your email.'
                ]);
            } catch (Throwable $error) {
                error_log('Login OTP failed: ' . $error->getMessage());
                http_response_code(500);
                echo json_encode([
                    'success' => false,
                    'status' => 500,
                    'message' => 'Unable to complete the OTP request. Please try again later.'
                ]);
            } finally {
                if (!empty($emailReservation['event_id'])) {
                    try {
                        completeEmailSendReservation($conn, (int)$emailReservation['event_id'], $sent);
                    } catch (Throwable $error) {
                        error_log('Login OTP email tracking failed: ' . $error->getMessage());
                    }
                }
            }
        } else {
            $response = [
                'success' => false,
                'status' => 401,
                'message' => 'Invalid credentials.'
            ];
            header("HTTP/1.0 401 Unauthorized");
            echo json_encode($response);
        }
    }
} else {
    $response = [
        'success' => false,
        'status' => 405,
        'message' => $requestMethod . ' Method Not Allowed',
    ];
    header("HTTP/1.0 405 Method Not Allowed");
    echo json_encode($response);
}
