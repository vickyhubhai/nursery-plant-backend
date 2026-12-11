<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/schema_bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    jsonError('Method not allowed. Use GET.', 405);
}

$categories = [
    ['id' => 'all', 'label' => 'All photographs'],
    ['id' => 'glasshouse', 'label' => 'Under glass'],
    ['id' => 'interiors', 'label' => 'Living interiors'],
    ['id' => 'details', 'label' => 'Botanical details'],
    ['id' => 'nursery', 'label' => 'Nursery life'],
];

$allowedCategories = ['all', 'glasshouse', 'interiors', 'details', 'nursery'];

try {
    $pdo = getDbConnection();
    ensureVerdantSchema($pdo);

    $category = trim((string) ($_GET['category'] ?? 'all'));
    if ($category !== '' && !in_array($category, $allowedCategories, true)) {
        jsonError('Invalid gallery category filter.', 400);
    }

    $limit = 0;
    if (isset($_GET['limit']) && $_GET['limit'] !== '') {
        $rawLimit = filter_var($_GET['limit'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        if ($rawLimit === false) {
            jsonError('Limit must be an integer between 1 and 100.', 400);
        }
        $limit = $rawLimit;
    }

    $conditions = ['visible = TRUE'];
    $params = [];

    if ($category !== '' && $category !== 'all') {
        $conditions[] = 'category = :category';
        $params[':category'] = $category;
    }

    $sql = 'SELECT id, src, alt, caption, location, credit, ratio, category
            FROM gallery_photos';

    if (!empty($conditions)) {
        $sql .= ' WHERE ' . implode(' AND ', $conditions);
    }

    $sql .= ' ORDER BY sort_order ASC, id ASC';

    if ($limit > 0) {
        $sql .= ' LIMIT :limit';
    }

    $stmt = $pdo->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value, PDO::PARAM_STR);
    }
    if ($limit > 0) {
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    }

    $stmt->execute();
    $rows = $stmt->fetchAll();

    $photos = array_map(static fn (array $row): array => [
        'id' => (int) $row['id'],
        'src' => $row['src'],
        'alt' => $row['alt'],
        'caption' => $row['caption'],
        'location' => $row['location'],
        'credit' => $row['credit'],
        'ratio' => $row['ratio'],
        'category' => $row['category'],
    ], $rows);

    jsonSuccess($photos, 'Gallery photographs retrieved successfully.', [
        'meta' => [
            'total' => count($photos),
            'categories' => $categories,
        ],
    ]);
} catch (PDOException $e) {
    error_log('Gallery API error: ' . $e->getMessage());
    jsonError('Failed to load gallery photographs.', 500);
}
