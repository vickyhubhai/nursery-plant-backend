<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/schema_bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    jsonError('Method not allowed. Use POST.', 405);
}

$raw = file_get_contents('php://input');
$input = json_decode($raw ?: '[]', true);
if (!is_array($input)) {
    jsonError('Invalid JSON request body.', 400);
}

if (trim((string) ($input['website'] ?? '')) !== '') {
    jsonError('Unable to process subscription.', 422);
}

$email = strtolower(trim((string) ($input['email'] ?? '')));
$name = trim((string) ($input['name'] ?? ''));

if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
    jsonError('Please enter a valid email address.', 422);
}

try {
    $pdo = getDbConnection();
    ensureVerdantSchema($pdo);
    $ip = getClientIpAddress();

    if ($ip !== null) {
        $rate = $pdo->prepare(
            "SELECT COUNT(*) FROM newsletter_subscribers WHERE ip_address = :ip AND created_at > NOW() - INTERVAL '10 minutes'"
        );
        $rate->execute([':ip' => $ip]);
        if ((int) $rate->fetchColumn() >= 5) {
            jsonError('Too many subscription attempts. Please wait a few minutes.', 429);
        }
    }

    $existing = $pdo->prepare('SELECT id, status FROM newsletter_subscribers WHERE email = :email LIMIT 1');
    $existing->execute([':email' => $email]);
    $row = $existing->fetch();

    if ($row) {
        if ($row['status'] !== 'active') {
            $upd = $pdo->prepare("UPDATE newsletter_subscribers SET status = 'active' WHERE id = :id");
            $upd->execute([':id' => $row['id']]);
            jsonSuccess(['email' => $email, 'subscribed' => true], 'Welcome back — your seasonal botanical notes subscription is active.');
        }
        jsonSuccess(['email' => $email, 'subscribed' => true, 'alreadySubscribed' => true], 'You are already subscribed to Verdant seasonal notes.');
    }

    $stmt = $pdo->prepare(
        "INSERT INTO newsletter_subscribers (email, name, status, ip_address)
         VALUES (:email, :name, 'active', :ip)
         RETURNING id, created_at"
    );
    $stmt->execute([
        ':email' => $email,
        ':name' => $name !== '' ? mb_substr($name, 0, 120) : null,
        ':ip' => $ip,
    ]);
    $created = $stmt->fetch();

    jsonSuccess([
        'id' => (int) ($created['id'] ?? 0),
        'email' => $email,
        'subscribed' => true,
    ], 'Thank you — you are subscribed to seasonal notes from Verdant.', [], 201);
} catch (PDOException $e) {
    error_log('Newsletter API error: ' . $e->getMessage());
    jsonError('Unable to save your subscription right now.', 500);
}
