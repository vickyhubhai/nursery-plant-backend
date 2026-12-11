<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/schema_bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    jsonError('Method not allowed. Use GET.', 405);
}

/**
 * Ensures the services table exists on first read without touching existing rows.
 */
function ensureServicesTable(PDO $pdo): void
{
    $exists = (bool) $pdo->query("SELECT to_regclass('public.services') IS NOT NULL")->fetchColumn();
    if ($exists) {
        return;
    }

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS services (
            id SERIAL PRIMARY KEY,
            number VARCHAR(10) NOT NULL UNIQUE,
            title VARCHAR(180) NOT NULL,
            strapline VARCHAR(220) NOT NULL,
            description TEXT NOT NULL,
            image VARCHAR(255) NOT NULL,
            alt TEXT NOT NULL,
            points JSONB NOT NULL DEFAULT '[]'::jsonb,
            sort_order INTEGER NOT NULL DEFAULT 0,
            created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
        )"
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_services_sort_order ON services (sort_order)');

    $seed = [
        ['01', 'Indoor plant consultation', 'The right plant, in the right place', 'We read the light, the scale and the rhythm of your space, then suggest plants that will genuinely thrive there. A calm, practical starting point — whether it is one considered corner or a whole home.', '/images/service-consult.webp', 'A bright modern room layered with large monstera and philodendron plants', ['Light and aspect assessment', 'Plant selection and placement', 'A considered materials palette'], 1],
        ['02', 'Plant care guidance', 'Confidence, one watering at a time', 'Clear, honest guidance for the plants you already have. We translate care labels into a simple routine, troubleshoot unhappy leaves, and help you understand what your plant is telling you.', '/images/service-care.webp', 'Hands repotting a healthy houseplant on a work table', ['Watering and feeding rhythms', 'Repotting and soil guidance', 'Troubleshooting plant health'], 2],
        ['03', 'Home & office greenery', 'Living texture for working spaces', 'Layered greenery for homes, studios and shared workplaces. We plan for light, maintenance and the way people actually move through a space, so the planting feels inevitable rather than added on.', '/images/service-office.webp', 'Modern living room with collected potted plants and natural furniture', ['Space-by-space planting plans', 'Low-maintenance arrangements', 'Care routines for teams'], 3],
        ['04', 'Plant styling & arrangement', 'Composition, not decoration', 'An editorial eye on pots, levels and foliage. We bring together form, texture and scale to create a considered arrangement — the kind that looks slowly collected over time.', '/images/service-arrange.webp', 'Indoor plants arranged with character along a warmly lit shelf', ['Pot and planter direction', 'Grouping and composition', 'Styling for shelves and corners'], 4],
        ['05', 'Gardening support', 'A little guidance, close to home', 'Seasonal support for balconies, terraces and the garden beyond the window. Thoughtful practical help for soil, pruning and the small habits that keep a garden growing well.', '/images/service-garden.webp', 'A gardener carefully transplanting a green plant into a new pot', ['Seasonal care conversations', 'Pruning and soil guidance', 'Balcony and terrace planting'], 5],
    ];

    $stmt = $pdo->prepare(
        'INSERT INTO services (number, title, strapline, description, image, alt, points, sort_order)
         VALUES (:number, :title, :strapline, :description, :image, :alt, :points::jsonb, :sort_order)
         ON CONFLICT (number) DO NOTHING'
    );
    foreach ($seed as [$number, $title, $strapline, $description, $image, $alt, $points, $sortOrder]) {
        $stmt->execute([
            ':number' => $number,
            ':title' => $title,
            ':strapline' => $strapline,
            ':description' => $description,
            ':image' => $image,
            ':alt' => $alt,
            ':points' => json_encode($points, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':sort_order' => $sortOrder,
        ]);
    }
}

try {
    $pdo = getDbConnection();
    ensureServicesTable($pdo);
    ensureVerdantSchema($pdo);

    $limit = 0;
    if (isset($_GET['limit']) && $_GET['limit'] !== '') {
        $rawLimit = filter_var($_GET['limit'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 50]]);
        if ($rawLimit === false) {
            jsonError('Limit must be an integer between 1 and 50.', 400);
        }
        $limit = $rawLimit;
    }

    $sql = 'SELECT id, number, title, strapline, description, image, alt, points, meta_title, meta_description
            FROM services
            WHERE visible = TRUE
            ORDER BY sort_order ASC, number ASC, id ASC';

    if ($limit > 0) {
        $sql .= ' LIMIT :limit';
    }

    $stmt = $pdo->prepare($sql);
    if ($limit > 0) {
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    }
    $stmt->execute();
    $rows = $stmt->fetchAll();

    $services = array_map(static function (array $row): array {
        $points = is_string($row['points']) ? json_decode($row['points'], true) : $row['points'];
        return [
            'id' => (int) $row['id'],
            'number' => $row['number'],
            'title' => $row['title'],
            'strapline' => $row['strapline'],
            'description' => $row['description'],
            'image' => $row['image'],
            'alt' => $row['alt'],
            'points' => is_array($points) ? $points : [],
            'metaTitle' => $row['meta_title'] ?? null,
            'metaDescription' => $row['meta_description'] ?? null,
        ];
    }, $rows);

    jsonSuccess($services, 'Services retrieved successfully.', [
        'meta' => [
            'total' => count($services),
        ],
    ]);
} catch (PDOException $e) {
    error_log('Services API error: ' . $e->getMessage());
    jsonError('Failed to load studio services.', 500);
}
