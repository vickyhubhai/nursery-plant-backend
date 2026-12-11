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

    $rows = $pdo->query(
        'SELECT c.id, c.slug, c.label, c.description, c.image, c.visible, c.meta_title, c.meta_description, c.sort_order,
                COUNT(p.id) FILTER (WHERE p.visible = TRUE) AS plant_count
         FROM plant_categories c
         LEFT JOIN plants p ON p.category = c.slug
         WHERE c.visible = TRUE
         GROUP BY c.id
         ORDER BY c.sort_order ASC, c.id ASC'
    )->fetchAll();

    $categories = array_map(static fn (array $r): array => [
        'id' => $r['slug'],
        'dbId' => (int) $r['id'],
        'slug' => $r['slug'],
        'label' => $r['label'],
        'description' => $r['description'],
        'image' => $r['image'],
        'plantCount' => (int) $r['plant_count'],
        'metaTitle' => $r['meta_title'],
        'metaDescription' => $r['meta_description'],
    ], $rows);

    jsonSuccess($categories, 'Categories retrieved successfully.');
} catch (PDOException $e) {
    error_log('Categories API error: ' . $e->getMessage());
    jsonError('Failed to load plant categories.', 500);
}
