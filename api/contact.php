<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/schema_bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    jsonError('Method not allowed. Use POST.', 405);
}

$rawBody = file_get_contents('php://input');
$input = [];

if ($rawBody !== false && trim($rawBody) !== '') {
    $decoded = json_decode($rawBody, true);
    if (!is_array($decoded)) {
        jsonError('Invalid JSON request body.', 400);
    }
    $input = $decoded;
} elseif (!empty($_POST)) {
    $input = $_POST;
} else {
    jsonError('Request body is required.', 400);
}

// Honeypot spam check (bots filling hidden fields)
$honeypot = trim((string) ($input['website'] ?? $input['company'] ?? ''));
if ($honeypot !== '') {
    jsonError('Unable to process this submission.', 422);
}

$name = trim((string) ($input['name'] ?? ''));
$email = trim((string) ($input['email'] ?? ''));
$phone = trim((string) ($input['phone'] ?? ''));
$subject = trim((string) ($input['subject'] ?? ''));
$message = trim((string) ($input['message'] ?? ''));
$plantSlug = trim((string) ($input['plantSlug'] ?? $input['plant_slug'] ?? ''));

// Strip control characters from single-line header-like fields
$name = preg_replace('/[\r\n\t]+/', ' ', $name) ?? $name;
$phone = preg_replace('/[\r\n\t]+/', ' ', $phone) ?? $phone;
$subject = preg_replace('/[\r\n\t]+/', ' ', $subject) ?? $subject;

function strLength(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

$errors = [];

if ($name === '') {
    $errors['name'] = 'Please share your name.';
} elseif (strLength($name) < 2) {
    $errors['name'] = 'Please use at least two characters.';
} elseif (strLength($name) > 120) {
    $errors['name'] = 'Name must be 120 characters or fewer.';
}

if ($email === '') {
    $errors['email'] = 'Please add an email address.';
} elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strLength($email) > 255) {
    $errors['email'] = 'Please enter a valid email address.';
}

if ($phone !== '' && (!preg_match('/^[+\d\s().-]{7,30}$/', $phone))) {
    $errors['phone'] = 'Please enter a valid phone number, or leave it blank.';
}

if ($subject === '') {
    $errors['subject'] = 'Please add a short subject.';
} elseif (strLength($subject) < 3) {
    $errors['subject'] = 'A few more characters, please.';
} elseif (strLength($subject) > 255) {
    $errors['subject'] = 'Subject must be 255 characters or fewer.';
}

if ($message === '') {
    $errors['message'] = 'Please write a short message.';
} elseif (strLength($message) < 15) {
    $errors['message'] = 'A little more detail will help us respond well.';
} elseif (strLength($message) > 600) {
    $errors['message'] = 'Message must be 600 characters or fewer.';
}

if (!empty($errors)) {
    jsonError('Please check the highlighted fields.', 422, ['errors' => $errors]);
}

function getClientIp(): ?string
{
    $forwarded = trim((string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
    if ($forwarded !== '') {
        $parts = explode(',', $forwarded);
        $candidate = trim($parts[0]);
        if (filter_var($candidate, FILTER_VALIDATE_IP)) {
            return $candidate;
        }
    }
    $remote = $_SERVER['REMOTE_ADDR'] ?? null;
    return ($remote !== null && filter_var($remote, FILTER_VALIDATE_IP)) ? $remote : null;
}

try {
    $pdo = getDbConnection();
    ensureVerdantSchema($pdo);
    $ipAddress = getClientIp();

    // Database-backed rate limit: max 5 enquiries per IP in 10 minutes
    if ($ipAddress !== null) {
        $rateStmt = $pdo->prepare(
            "SELECT COUNT(*)
             FROM contact_inquiries
             WHERE ip_address = :ip
               AND created_at > NOW() - INTERVAL '10 minutes'"
        );
        $rateStmt->execute([':ip' => $ipAddress]);
        if ((int) $rateStmt->fetchColumn() >= 5) {
            jsonError('You have sent several enquiries recently. Please wait a few minutes before sending another.', 429);
        }
    }

    $pdo->beginTransaction();

    $resolvedPlantSlug = null;
    if ($plantSlug !== '') {
        $plantStmt = $pdo->prepare('SELECT slug FROM plants WHERE slug = :slug LIMIT 1');
        $plantStmt->execute([':slug' => $plantSlug]);
        $foundSlug = $plantStmt->fetchColumn();
        if (is_string($foundSlug) && $foundSlug !== '') {
            $resolvedPlantSlug = $foundSlug;
        }
    }

    $stmt = $pdo->prepare(
        'INSERT INTO contact_inquiries (name, email, phone, subject, message, plant_slug, ip_address)
         VALUES (:name, :email, :phone, :subject, :message, :plant_slug, :ip_address)
         RETURNING id, created_at'
    );

    $stmt->execute([
        ':name' => $name,
        ':email' => $email,
        ':phone' => $phone !== '' ? $phone : null,
        ':subject' => $subject,
        ':message' => $message,
        ':plant_slug' => $resolvedPlantSlug,
        ':ip_address' => $ipAddress,
    ]);

    $created = $stmt->fetch();
    $pdo->commit();

    jsonSuccess([
        'id' => isset($created['id']) ? (int) $created['id'] : null,
        'name' => $name,
        'email' => $email,
        'subject' => $subject,
        'plantSlug' => $resolvedPlantSlug,
        'createdAt' => $created['created_at'] ?? null,
    ], 'Thank you — your note has been received by the studio.', [], 201);
} catch (PDOException $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Contact API error: ' . $e->getMessage());
    jsonError('Unable to save your enquiry right now. Please try again shortly.', 500);
}
