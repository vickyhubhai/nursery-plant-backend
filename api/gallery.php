<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/database.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    jsonResponse(['error' => 'Method not allowed. Use GET.'], 405);
}

$categories = [
    ['id' => 'all', 'label' => 'All photographs'],
    ['id' => 'glasshouse', 'label' => 'Under glass'],
    ['id' => 'interiors', 'label' => 'Living interiors'],
    ['id' => 'details', 'label' => 'Botanical details'],
    ['id' => 'nursery', 'label' => 'Nursery life'],
];

try {
    $pdo = getDbConnection();

    $category = trim((string) ($_GET['category'] ?? 'all'));
    $limitParam = isset($_GET['limit']) ? (int) $_GET['limit'] : 0;

    $conditions = [];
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

    if ($limitParam > 0) {
        $sql .= ' LIMIT :limit';
    }

    $stmt = $pdo->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value, PDO::PARAM_STR);
    }
    if ($limitParam > 0) {
        $stmt->bindValue(':limit', min($limitParam, 100), PDO::PARAM_INT);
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

    jsonResponse([
        'data' => $photos,
        'meta' => [
            'total' => count($photos),
            'categories' => $categories,
        ],
    ]);
} catch (PDOException $e) {
    error_log('Gallery API error: ' . $e->getMessage());
    jsonResponse(['error' => 'Failed to load gallery photographs.'], 500);
}
