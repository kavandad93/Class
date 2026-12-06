<?php
declare(strict_types=1);

/**
 * SMS.ir OTP helpers for Kadad Class.
 * The API key is read only from /home2/kadad/data.php and is never exposed to clients.
 */
function normalize_iran_mobile(string $mobile): ?string
{
    $mobile = preg_replace('/[\\s\\-()]/u', '', trim($mobile)) ?? '';
    if (str_starts_with($mobile, '+98')) $mobile = '0' . substr($mobile, 3);
    elseif (str_starts_with($mobile, '0098')) $mobile = '0' . substr($mobile, 4);
    elseif (str_starts_with($mobile, '98') && strlen($mobile) === 12) $mobile = '0' . substr($mobile, 2);
    return preg_match('/^09[0-9]{9}$/', $mobile) ? $mobile : null;
}

function sms_ir_config(): array
{
    static $config = null;
    if ($config !== null) return $config;
    $file = '/home2/kadad/data.php';
    $config = is_file($file) ? (array) require $file : [];
    return $config;
}

function send_kadad_otp(PDO $pdo, string $mobile, string $purpose): void
{
    if (!in_array($purpose, ['login', 'link'], true)) {
        throw new RuntimeException('Invalid OTP purpose.');
    }

    $check = $pdo->prepare(
        'SELECT created_at FROM phone_otps WHERE mobile=? AND purpose=? ORDER BY id DESC LIMIT 1'
    );
    $check->execute([$mobile, $purpose]);
    $last = $check->fetchColumn();
    if ($last && (time() - strtotime((string) $last)) < 60) {
        throw new InvalidArgumentException('برای ارسال دوباره کد، کمی صبر کن.');
    }

    $config = sms_ir_config();
    $apiKey = trim((string) ($config['sms_ir_api_key'] ?? ''));
    if ($apiKey === '') {
        throw new RuntimeException('SMS.ir API key is not configured.');
    }

    $code = (string) random_int(100000, 999999);
    $hash = password_hash($code, PASSWORD_DEFAULT);
    $pdo->prepare(
        'INSERT INTO phone_otps (mobile,purpose,code_hash,attempts,expires_at,created_at) VALUES (?,?,?,0,DATE_ADD(NOW(), INTERVAL 120 SECOND),NOW())'
    )->execute([$mobile, $purpose, $hash]);

    $payload = json_encode([
        'mobile' => $mobile,
        'templateId' => 671065,
        'parameters' => [['name' => 'CODE', 'value' => $code]],
    ], JSON_UNESCAPED_UNICODE);

    $ch = curl_init('https://api.sms.ir/v1/send/verify');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'X-API-KEY: ' . $apiKey],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 15,
    ]);
    $response = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($response === false || $httpCode < 200 || $httpCode >= 300) {
        $pdo->prepare('DELETE FROM phone_otps WHERE mobile=? AND purpose=?')->execute([$mobile, $purpose]);
        error_log('Kadad SMS.ir request failed: HTTP ' . $httpCode . ' ' . $curlError);
        throw new RuntimeException('ارسال پیامک انجام نشد. تنظیمات سرویس پیامک را بررسی کن.');
    }
}

function verify_kadad_otp(PDO $pdo, string $mobile, string $purpose, string $code): bool
{
    $q = $pdo->prepare(
        'SELECT id,code_hash,attempts,expires_at FROM phone_otps WHERE mobile=? AND purpose=? ORDER BY id DESC LIMIT 1'
    );
    $q->execute([$mobile, $purpose]);
    $row = $q->fetch();
    if (!$row || strtotime((string) $row['expires_at']) < time() || (int) $row['attempts'] >= 5) {
        return false;
    }

    if (!password_verify($code, (string) $row['code_hash'])) {
        $pdo->prepare('UPDATE phone_otps SET attempts=attempts+1 WHERE id=?')->execute([(int) $row['id']]);
        return false;
    }

    $pdo->prepare('DELETE FROM phone_otps WHERE mobile=? AND purpose=?')->execute([$mobile, $purpose]);
    return true;
}
