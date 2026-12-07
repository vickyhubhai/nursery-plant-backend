<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/database.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    jsonResponse(['error' => 'Method not allowed. Use GET.'], 405);
}

/**
 * Formats a PostgreSQL plant row into the frontend JSON contract.
 */
function formatPlantRow(array $row): array
{
    $longDescription = is_string($row['long_description'])
        ? json_decode($row['long_description'], true)
        : $row['long_description'];

    $tags = is_string($row['tags'])
        ? json_decode($row['tags'], true)
        : $row['tags'];

    return [
        'id' => (int) $row['id'],
        'slug' => $row['slug'],
        'name' => $row['name'],
        'latin' => $row['latin'],
        'image' => $row['image'],
        'alt' => $row['alt'],
        'blurb' => $row['blurb'],
        'description' => $row['description'],
        'longDescription' => is_array($longDescription) ? $longDescription : [],
        'difficulty' => $row['difficulty'],
        'light' => $row['light'],
        'water' => $row['water'],
        'humidity' => $row['humidity'],
        'temperature' => $row['temperature'],
        'category' => $row['category'],
        'categoryLabel' => $row['category_label'],
        'tags' => is_array($tags) ? $tags : [],
        'featured' => filter_var($row['featured'], FILTER_VALIDATE_BOOLEAN),
        'beginnerFriendly' => filter_var($row['beginner_friendly'], FILTER_VALIDATE_BOOLEAN),
        'lowLight' => filter_var($row['low_light'], FILTER_VALIDATE_BOOLEAN),
        'size' => $row['size'],
        'careNote' => $row['care_note'],
        'credit' => $row['credit'],
    ];
}

$categories = [
    ['id' => 'all', 'label' => 'All plants', 'description' => 'The complete atelier collection'],
    ['id' => 'tropical', 'label' => 'Tropical', 'description' => 'Generous leaves for bright, humid spots'],
    ['id' => 'foliage', 'label' => 'Foliage', 'description' => 'Structure and texture, all year round'],
    ['id' => 'flowering', 'label' => 'Flowering', 'description' => 'Quiet blooms among deep green'],
    ['id' => 'succulent', 'label' => 'Succulents', 'description' => 'Sculptural forms for a sunny sill'],
];

try {
    $pdo = getDbConnection();

    // Single plant lookup by slug
    $slug = trim((string) ($_GET['slug'] ?? $_GET['id'] ?? ''));
    if ($slug !== '') {
        $stmt = $pdo->prepare(
            'SELECT id, slug, name, latin, image, alt, blurb, description, long_description,
                    difficulty, light, water, humidity, temperature, category, category_label,
                    tags, featured, beginner_friendly, low_light, size, care_note, credit
             FROM plants
             WHERE slug = :slug
             LIMIT 1'
        );
        $stmt->execute([':slug' => $slug]);
        $row = $stmt->fetch();

        if (!$row) {
            jsonResponse(['error' => 'Plant not found.'], 404);
        }

        jsonResponse(['data' => formatPlantRow($row)]);
    }

    // Filtered list query
    $category = trim((string) ($_GET['category'] ?? 'all'));
    $search = trim((string) ($_GET['search'] ?? $_GET['q'] ?? ''));
    $sort = trim((string) ($_GET['sort'] ?? 'curated'));
    $featuredParam = $_GET['featured'] ?? null;

    $conditions = [];
    $params = [];

    if ($category !== '' && $category !== 'all') {
        $conditions[] = 'category = :category';
        $params[':category'] = $category;
    }

    if ($featuredParam !== null && $featuredParam !== '') {
        $isFeatured = filter_var($featuredParam, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($isFeatured !== null) {
            $conditions[] = $isFeatured ? 'featured = TRUE' : 'featured = FALSE';
        }
    }

    if ($search !== '') {
        $conditions[] = '(
            name ILIKE :search
            OR latin ILIKE :search
            OR blurb ILIKE :search
            OR description ILIKE :search
            OR category_label ILIKE :search
            OR tags::text ILIKE :search
        )';
        $params[':search'] = '%' . $search . '%';
    }

    $orderBy = match ($sort) {
        'az' => 'name ASC',
        'easy' => 'beginner_friendly DESC, sort_order ASC',
        'light' => 'low_light DESC, sort_order ASC',
        default => 'sort_order ASC, id ASC',
    };

    $sql = 'SELECT id, slug, name, latin, image, alt, blurb, description, long_description,
                   difficulty, light, water, humidity, temperature, category, category_label,
                   tags, featured, beginner_friendly, low_light, size, care_note, credit
            FROM plants';

    if (!empty($conditions)) {
        $sql .= ' WHERE ' . implode(' AND ', $conditions);
    }

    $sql .= ' ORDER BY ' . $orderBy;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $plants = array_map('formatPlantRow', $rows);

    jsonResponse([
        'data' => $plants,
        'meta' => [
            'total' => count($plants),
            'categories' => $categories,
        ],
    ]);
} catch (PDOException $e) {
    error_log('Products API error: ' . $e->getMessage());
    jsonResponse(['error' => 'Failed to load the plant collection.'], 500);
}
