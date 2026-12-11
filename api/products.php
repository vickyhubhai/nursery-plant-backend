<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/schema_bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    jsonError('Method not allowed. Use GET.', 405);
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
        'metaTitle' => $row['meta_title'] ?? null,
        'metaDescription' => $row['meta_description'] ?? null,
    ];
}

try {
    $pdo = getDbConnection();
    ensureVerdantSchema($pdo);

    $catRows = $pdo->query(
        'SELECT slug, label, description, image
         FROM plant_categories
         WHERE visible = TRUE
         ORDER BY sort_order ASC, id ASC'
    )->fetchAll();

    $categories = [
        ['id' => 'all', 'label' => 'All plants', 'description' => 'The complete atelier collection'],
    ];
    $allowedCategories = ['all'];
    foreach ($catRows as $catRow) {
        $categories[] = [
            'id' => $catRow['slug'],
            'label' => $catRow['label'],
            'description' => $catRow['description'],
            'image' => $catRow['image'],
        ];
        $allowedCategories[] = $catRow['slug'];
    }
    $allowedSorts = ['curated', 'az', 'easy', 'light'];

    // Single plant lookup by slug
    $slug = trim((string) ($_GET['slug'] ?? $_GET['id'] ?? ''));
    if ($slug !== '') {
        if (!preg_match('/^[a-z0-9-]+$/i', $slug)) {
            jsonError('Invalid plant identifier format.', 400);
        }

        $stmt = $pdo->prepare(
            'SELECT id, slug, name, latin, image, alt, blurb, description, long_description,
                    difficulty, light, water, humidity, temperature, category, category_label,
                    tags, featured, beginner_friendly, low_light, size, care_note, credit,
                    meta_title, meta_description
             FROM plants
             WHERE slug = :slug AND visible = TRUE
             LIMIT 1'
        );
        $stmt->execute([':slug' => $slug]);
        $row = $stmt->fetch();

        if (!$row) {
            jsonError('Plant not found.', 404);
        }

        jsonSuccess(formatPlantRow($row), 'Plant retrieved successfully.');
    }

    // Filtered list query
    $category = trim((string) ($_GET['category'] ?? 'all'));
    $search = trim((string) ($_GET['search'] ?? $_GET['q'] ?? ''));
    $sort = trim((string) ($_GET['sort'] ?? 'curated'));
    $featuredParam = $_GET['featured'] ?? null;

    if ($category !== '' && !in_array($category, $allowedCategories, true)) {
        // Still allow matching plants even if a category slug isn't in plant_categories
        if (!preg_match('/^[a-z0-9-]+$/i', $category)) {
            jsonError('Invalid category filter.', 400);
        }
    }
    if ($sort !== '' && !in_array($sort, $allowedSorts, true)) {
        jsonError('Invalid sort option.', 400);
    }

    $limit = null;
    $page = 1;
    if (isset($_GET['limit']) && $_GET['limit'] !== '') {
        $rawLimit = filter_var($_GET['limit'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        if ($rawLimit === false) {
            jsonError('Limit must be an integer between 1 and 100.', 400);
        }
        $limit = $rawLimit;
    }
    if (isset($_GET['page']) && $_GET['page'] !== '') {
        $rawPage = filter_var($_GET['page'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($rawPage === false) {
            jsonError('Page must be a positive integer.', 400);
        }
        $page = $rawPage;
    }

    $conditions = ['visible = TRUE'];
    $params = [];

    if ($category !== '' && $category !== 'all') {
        $conditions[] = 'category = :category';
        $params[':category'] = $category;
    }

    if ($featuredParam !== null && $featuredParam !== '') {
        $isFeatured = filter_var($featuredParam, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($isFeatured === null) {
            jsonError('Invalid featured filter value.', 400);
        }
        $conditions[] = $isFeatured ? 'featured = TRUE' : 'featured = FALSE';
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

    $whereSql = !empty($conditions) ? ' WHERE ' . implode(' AND ', $conditions) : '';

    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM plants' . $whereSql);
    foreach ($params as $key => $value) {
        $countStmt->bindValue($key, $value, PDO::PARAM_STR);
    }
    $countStmt->execute();
    $totalMatching = (int) $countStmt->fetchColumn();

    $sql = 'SELECT id, slug, name, latin, image, alt, blurb, description, long_description,
                   difficulty, light, water, humidity, temperature, category, category_label,
                   tags, featured, beginner_friendly, low_light, size, care_note, credit,
                   meta_title, meta_description
            FROM plants' . $whereSql . ' ORDER BY ' . $orderBy;

    if ($limit !== null) {
        $offset = ($page - 1) * $limit;
        $sql .= ' LIMIT :limit OFFSET :offset';
    }

    $stmt = $pdo->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value, PDO::PARAM_STR);
    }
    if ($limit !== null) {
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', ($page - 1) * $limit, PDO::PARAM_INT);
    }

    $stmt->execute();
    $rows = $stmt->fetchAll();

    $plants = array_map('formatPlantRow', $rows);

    jsonSuccess($plants, 'Products retrieved successfully.', [
        'meta' => [
            'total' => $totalMatching,
            'count' => count($plants),
            'page' => $page,
            'limit' => $limit,
            'categories' => $categories,
        ],
    ]);
} catch (PDOException $e) {
    error_log('Products API error: ' . $e->getMessage());
    jsonError('Failed to load the plant collection.', 500);
}
