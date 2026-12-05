<?php

function generateTokenFromPayload(array $payload): string
{
    $payload['id'] = (int)$payload['id'];
    return base64_encode(json_encode($payload, JSON_THROW_ON_ERROR) . '|' . bin2hex(random_bytes(64)));
}

function validateLoginOtp(array $user, string $otp, int $now): ?array
{
    if ((int)$user['status'] !== 1) {
        return ['status' => 403, 'message' => 'Your account is currently deactivated. Please contact an administrator for assistance.'];
    }

    if ($user['auth_otp'] === null || !hash_equals((string)$user['auth_otp'], $otp)) {
        return ['status' => 401, 'message' => 'Wrong OTP. Please try again.'];
    }

    $expiry = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string)$user['expire_at']);
    if (!$expiry || $expiry->format('Y-m-d H:i:s') !== $user['expire_at'] || $expiry->getTimestamp() <= $now) {
        return ['status' => 401, 'message' => 'OTP expired. Please resend the OTP.'];
    }

    return null;
}