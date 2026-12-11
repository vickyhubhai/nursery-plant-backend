<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/schema_bootstrap.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'POST'], true)) {
    jsonError('Method not allowed. Use GET or POST.', 405);
}

try {
    $pdo = getDbConnection();
    ensureVerdantSchema($pdo);

    if ($method === 'GET') {
        $rows = $pdo->query(
            'SELECT id, author_name, role_or_context, quote, plant_name, created_at
             FROM testimonials
             WHERE approved = TRUE
             ORDER BY created_at DESC, id DESC'
        )->fetchAll();

        $items = array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'authorName' => $r['author_name'],
            'roleOrContext' => $r['role_or_context'],
            'quote' => $r['quote'],
            'plantName' => $r['plant_name'],
            'createdAt' => $r['created_at'],
        ], $rows);

        jsonSuccess($items, 'Testimonials retrieved.');
    }

    // POST genuine visitor feedback (saved with approved = FALSE for studio moderation)
    $raw = file_get_contents('php://input');
    $input = json_decode($raw ?: '[]', true);
    if (!is_array($input)) {
        jsonError('Invalid JSON request body.', 400);
    }

    if (trim((string) ($input['website'] ?? '')) !== '') {
        jsonError('Unable to process submission.', 422);
    }

    $authorName = trim((string) ($input['authorName'] ?? ''));
    $roleOrContext = trim((string) ($input['roleOrContext'] ?? 'Studio Visitor')) ?: 'Studio Visitor';
    $quote = trim((string) ($input['quote'] ?? ''));
    $plantName = trim((string) ($input['plantName'] ?? ''));

    if (mb_strlen($authorName) < 2 || mb_strlen($authorName) > 120) {
        jsonError('Please enter your name (2–120 characters).', 422);
    }
    if (mb_strlen($quote) < 15 || mb_strlen($quote) > 600) {
        jsonError('Please share a genuine note between 15 and 600 characters.', 422);
    }

    $ip = getClientIpAddress();
    if ($ip !== null) {
        $rate = $pdo->prepare(
            "SELECT COUNT(*) FROM testimonials WHERE ip_address = :ip AND created_at > NOW() - INTERVAL '1 hour'"
        );
        $rate->execute([':ip' => $ip]);
        if ((int) $rate->fetchColumn() >= 3) {
            jsonError('You have submitted feedback recently. Please wait before submitting again.', 429);
        }
    }

    $stmt = $pdo->prepare(
        'INSERT INTO testimonials (author_name, role_or_context, quote, plant_name, approved, ip_address)
         VALUES (:author, :role, :quote, :plant, FALSE, :ip)
         RETURNING id, created_at'
    );
    $stmt->execute([
        ':author' => $authorName,
        ':role' => $roleOrContext,
        ':quote' => $quote,
        ':plant' => $plantName !== '' ? $plantName : null,
        ':ip' => $ip,
    ]);
    $created = $stmt->fetch();

    jsonSuccess([
        'id' => (int) ($created['id'] ?? 0),
        'status' => 'pending_review',
    ], 'Thank you — your note has been submitted for studio review.', [], 201);
} catch (PDOException $e) {
    error_log('Testimonials API error: ' . $e->getMessage());
    jsonError('Unable to process testimonials right now.', 500);
}
