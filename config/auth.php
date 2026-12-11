<?php

declare(strict_types=1);

function base64UrlEncode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function base64UrlDecode(string $data): string|false
{
    $remainder = strlen($data) % 4;
    if ($remainder > 0) {
        $data .= str_repeat('=', 4 - $remainder);
    }
    return base64_decode(strtr($data, '-_', '+/'), true);
}

function getTokenSecret(): string
{
    $secret = envVar('ADMIN_TOKEN_SECRET');
    if ($secret === '') {
        error_log('Admin auth error: ADMIN_TOKEN_SECRET environment variable is not configured.');
        jsonError('Admin authentication is not configured on the server.', 503);
    }
    return $secret;
}

function issueAdminToken(string $email, string $role = 'Studio Director', int $ttlSeconds = 86400): array
{
    $now = time();
    $exp = $now + $ttlSeconds;
    $payload = [
        'sub' => $email,
        'role' => $role,
        'iat' => $now,
        'exp' => $exp,
    ];
    $encodedPayload = base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR));
    $signature = base64UrlEncode(hash_hmac('sha256', $encodedPayload, getTokenSecret(), true));

    return [
        'token' => "$encodedPayload.$signature",
        'expiresAt' => gmdate('c', $exp),
        'admin' => [
            'email' => $email,
            'role' => $role,
        ],
    ];
}

function extractBearerToken(): string
{
    $header = $_SERVER['HTTP_AUTHORIZATION']
        ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
        ?? '';

    if ($header === '' && function_exists('getallheaders')) {
        $headers = getallheaders();
        foreach ($headers as $key => $value) {
            if (strtolower((string) $key) === 'authorization') {
                $header = (string) $value;
                break;
            }
        }
    }

    if (preg_match('/^Bearer\s+(.+)$/i', trim($header), $matches)) {
        return trim($matches[1]);
    }
    return '';
}

function verifyAdminToken(string $token): ?array
{
    if ($token === '' || !str_contains($token, '.')) {
        return null;
    }
    [$encodedPayload, $providedSig] = explode('.', $token, 2);
    if ($encodedPayload === '' || $providedSig === '') {
        return null;
    }

    $expectedSig = base64UrlEncode(hash_hmac('sha256', $encodedPayload, getTokenSecret(), true));
    if (!hash_equals($expectedSig, $providedSig)) {
        return null;
    }

    $decodedJson = base64UrlDecode($encodedPayload);
    if ($decodedJson === false) {
        return null;
    }

    $payload = json_decode($decodedJson, true);
    if (!is_array($payload) || empty($payload['sub']) || empty($payload['exp'])) {
        return null;
    }

    if ((int) $payload['exp'] < time()) {
        return null;
    }

    return $payload;
}

function getClientIpAddress(): ?string
{
    $forwarded = trim((string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
    if ($forwarded !== '') {
        $candidate = trim(explode(',', $forwarded)[0]);
        if (filter_var($candidate, FILTER_VALIDATE_IP)) {
            return $candidate;
        }
    }
    $remote = $_SERVER['REMOTE_ADDR'] ?? null;
    return ($remote !== null && filter_var($remote, FILTER_VALIDATE_IP)) ? $remote : null;
}

function logAdminActivity(PDO $pdo, string $email, string $action, ?string $entityType = null, ?string $entityId = null, ?string $details = null): void
{
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO admin_logs (admin_email, action, entity_type, entity_id, details, ip_address)
             VALUES (:email, :action, :entity_type, :entity_id, :details, :ip)'
        );
        $stmt->execute([
            ':email' => $email,
            ':action' => $action,
            ':entity_type' => $entityType,
            ':entity_id' => $entityId,
            ':details' => $details,
            ':ip' => getClientIpAddress(),
        ]);
    } catch (Throwable $e) {
        error_log('Admin activity log skipped: ' . $e->getMessage());
    }
}
