<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/schema_bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    jsonError('Method not allowed. Use GET.', 405);
}

try {
    $pdo = getDbConnection();
    ensureVerdantSchema($pdo);

    $category = trim((string) ($_GET['category'] ?? 'all'));
    $search = trim((string) ($_GET['search'] ?? $_GET['q'] ?? ''));

    $conditions = ['visible = TRUE'];
    $params = [];

    if ($category !== '' && $category !== 'all') {
        $conditions[] = 'category = :category';
        $params[':category'] = $category;
    }

    if ($search !== '') {
        $conditions[] = '(question ILIKE :search OR answer ILIKE :search)';
        $params[':search'] = '%' . $search . '%';
    }

    $sql = 'SELECT id, question, answer, category, sort_order
            FROM faqs
            WHERE ' . implode(' AND ', $conditions) . '
            ORDER BY sort_order ASC, id ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $faqs = array_map(static fn (array $r): array => [
        'id' => (int) $r['id'],
        'question' => $r['question'],
        'answer' => $r['answer'],
        'category' => $r['category'],
        'sortOrder' => (int) $r['sort_order'],
    ], $rows);

    jsonSuccess($faqs, 'FAQs retrieved successfully.');
} catch (PDOException $e) {
    error_log('FAQs API error: ' . $e->getMessage());
    jsonError('Failed to load FAQs.', 500);
}
