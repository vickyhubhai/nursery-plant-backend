<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/database.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    jsonResponse(['error' => 'Method not allowed. Use POST.'], 405);
}

$rawBody = file_get_contents('php://input');
$input = [];

if ($rawBody !== false && trim($rawBody) !== '') {
    $decoded = json_decode($rawBody, true);
    if (!is_array($decoded)) {
        jsonResponse(['error' => 'Invalid JSON request body.'], 400);
    }
    $input = $decoded;
} elseif (!empty($_POST)) {
    $input = $_POST;
} else {
    jsonResponse(['error' => 'Request body is required.'], 400);
}

$name = trim((string) ($input['name'] ?? ''));
$email = trim((string) ($input['email'] ?? ''));
$subject = trim((string) ($input['subject'] ?? ''));
$message = trim((string) ($input['message'] ?? ''));
$plantSlug = trim((string) ($input['plantSlug'] ?? $input['plant_slug'] ?? ''));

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
    jsonResponse([
        'error' => 'Please check the highlighted fields.',
        'errors' => $errors,
    ], 422);
}

try {
    $pdo = getDbConnection();

    $resolvedPlantSlug = null;
    if ($plantSlug !== '') {
        $plantStmt = $pdo->prepare('SELECT slug FROM plants WHERE slug = :slug LIMIT 1');
        $plantStmt->execute([':slug' => $plantSlug]);
        $foundSlug = $plantStmt->fetchColumn();
        if (is_string($foundSlug) && $foundSlug !== '') {
            $resolvedPlantSlug = $foundSlug;
        }
    }

    $ipAddress = $_SERVER['REMOTE_ADDR'] ?? null;

    $stmt = $pdo->prepare(
        'INSERT INTO contact_inquiries (name, email, subject, message, plant_slug, ip_address)
         VALUES (:name, :email, :subject, :message, :plant_slug, :ip_address)
         RETURNING id, created_at'
    );

    $stmt->execute([
        ':name' => $name,
        ':email' => $email,
        ':subject' => $subject,
        ':message' => $message,
        ':plant_slug' => $resolvedPlantSlug,
        ':ip_address' => $ipAddress,
    ]);

    $created = $stmt->fetch();

    jsonResponse([
        'message' => 'Thank you — your note has been received by the studio.',
        'data' => [
            'id' => isset($created['id']) ? (int) $created['id'] : null,
            'name' => $name,
            'email' => $email,
            'subject' => $subject,
            'plantSlug' => $resolvedPlantSlug,
            'createdAt' => $created['created_at'] ?? null,
        ],
    ], 201);
} catch (PDOException $e) {
    error_log('Contact API error: ' . $e->getMessage());
    jsonResponse(['error' => 'Unable to save your enquiry right now. Please try again shortly.'], 500);
}
