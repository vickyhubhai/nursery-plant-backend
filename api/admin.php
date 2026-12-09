<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/database.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'POST'], true)) {
    jsonResponse(['error' => 'Method not allowed. Use GET or POST.'], 405);
}

$input = [];
if ($method === 'POST') {
    $rawBody = file_get_contents('php://input');
    if ($rawBody !== false && trim($rawBody) !== '') {
        $decoded = json_decode($rawBody, true);
        if (!is_array($decoded)) {
            jsonResponse(['error' => 'Invalid JSON request body.'], 400);
        }
        $input = $decoded;
    }
}

function base64UrlEncode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function base64UrlDecode(string $data): string|false
{
    $remainder = strlen($data) % 4;
    if ($remainder > 0) {
        $data .= str_repeat('=', 4 - $remainder);
    }
    return base64_decode(strtr($data, '-_', '+/'), true);
}

function getTokenSecret(): string
{
    $secret = getenv('ADMIN_TOKEN_SECRET') ?: ($_ENV['ADMIN_TOKEN_SECRET'] ?? '');
    if ($secret !== '') {
        return $secret;
    }
    $fallbackSeed = (getenv('ADMIN_PASSWORD') ?: getenv('DB_ADMIN_PASSWORD') ?: 'terrorbhai')
        . '|' . (getenv('DB_PASS') ?: 'verdant');
    return hash('sha256', $fallbackSeed);
}

function issueAdminToken(string $email, int $ttlSeconds = 86400): array
{
    $now = time();
    $exp = $now + $ttlSeconds;
    $payload = [
        'sub' => $email,
        'role' => 'Studio Director',
        'iat' => $now,
        'exp' => $exp,
    ];
    $encodedPayload = base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR));
    $signature = base64UrlEncode(hash_hmac('sha256', $encodedPayload, getTokenSecret(), true));

    return [
        'token' => "$encodedPayload.$signature",
        'expiresAt' => gmdate('c', $exp),
        'admin' => [
            'email' => $email,
            'role' => 'Studio Director',
        ],
    ];
}

function extractBearerToken(): string
{
    $header = $_SERVER['HTTP_AUTHORIZATION']
        ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
        ?? '';

    if ($header === '' && function_exists('getallheaders')) {
        $headers = getallheaders();
        foreach ($headers as $key => $value) {
            if (strtolower((string) $key) === 'authorization') {
                $header = (string) $value;
                break;
            }
        }
    }

    if (preg_match('/^Bearer\s+(.+)$/i', trim($header), $matches)) {
        return trim($matches[1]);
    }
    return '';
}

function verifyAdminToken(string $token): ?array
{
    if ($token === '' || !str_contains($token, '.')) {
        return null;
    }
    [$encodedPayload, $providedSig] = explode('.', $token, 2);
    if ($encodedPayload === '' || $providedSig === '') {
        return null;
    }

    $expectedSig = base64UrlEncode(hash_hmac('sha256', $encodedPayload, getTokenSecret(), true));
    if (!hash_equals($expectedSig, $providedSig)) {
        return null;
    }

    $decodedJson = base64UrlDecode($encodedPayload);
    if ($decodedJson === false) {
        return null;
    }

    $payload = json_decode($decodedJson, true);
    if (!is_array($payload) || empty($payload['sub']) || empty($payload['exp'])) {
        return null;
    }

    if ((int) $payload['exp'] < time()) {
        return null;
    }

    return $payload;
}

/**
 * Ensures the inquiry status/notes columns and admin_logs table exist
 * even on databases seeded with an older schema.sql.
 */
function ensureAdminSchema(PDO $pdo): void
{
    static $initialized = false;
    if ($initialized) {
        return;
    }

    $pdo->exec("ALTER TABLE contact_inquiries ADD COLUMN IF NOT EXISTS status VARCHAR(30) NOT NULL DEFAULT 'new'");
    $pdo->exec('ALTER TABLE contact_inquiries ADD COLUMN IF NOT EXISTS admin_notes TEXT NULL');
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS admin_logs (
            id SERIAL PRIMARY KEY,
            admin_email VARCHAR(255) NOT NULL,
            action VARCHAR(80) NOT NULL,
            entity_type VARCHAR(60) NULL,
            entity_id VARCHAR(120) NULL,
            details TEXT NULL,
            ip_address VARCHAR(45) NULL,
            created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
        )"
    );
    $initialized = true;
}

function logAdminActivity(PDO $pdo, string $email, string $action, ?string $entityType = null, ?string $entityId = null, ?string $details = null): void
{
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO admin_logs (admin_email, action, entity_type, entity_id, details, ip_address)
             VALUES (:email, :action, :entity_type, :entity_id, :details, :ip)'
        );
        $stmt->execute([
            ':email' => $email,
            ':action' => $action,
            ':entity_type' => $entityType,
            ':entity_id' => $entityId,
            ':details' => $details,
            ':ip' => $_SERVER['REMOTE_ADDR'] ?? null,
        ]);
    } catch (Throwable $e) {
        error_log('Admin activity log skipped: ' . $e->getMessage());
    }
}

function slugify(string $text): string
{
    $slug = strtolower(trim($text));
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
    return trim($slug, '-');
}

function formatPlant(array $row): array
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
        'sortOrder' => (int) ($row['sort_order'] ?? 0),
        'createdAt' => $row['created_at'] ?? null,
    ];
}

$action = strtolower(trim((string) ($input['action'] ?? $_GET['action'] ?? 'overview')));

// Public login endpoint
if ($action === 'login') {
    if ($method !== 'POST') {
        jsonResponse(['error' => 'Use POST to sign in.'], 405);
    }

    $emailInput = strtolower(trim((string) ($input['email'] ?? '')));
    $passwordInput = (string) ($input['password'] ?? '');

    $expectedEmail = strtolower(trim((string) (getenv('ADMIN_EMAIL') ?: ($_ENV['ADMIN_EMAIL'] ?? 'greatlordvicky185@gmail.com'))));
    $expectedPassword = (string) (getenv('ADMIN_PASSWORD') ?: ($_ENV['ADMIN_PASSWORD'] ?? getenv('DB_ADMIN_PASSWORD') ?: 'terrorbhai'));

    $validEmail = $emailInput !== '' && (hash_equals($expectedEmail, $emailInput) || hash_equals('admin', $emailInput));
    $validPass = $passwordInput !== '' && hash_equals($expectedPassword, $passwordInput);

    if (!$validEmail || !$validPass) {
        jsonResponse(['error' => 'Invalid studio email or password.'], 401);
    }

    $ttl = !empty($input['remember']) ? 604800 : 86400; // 7 days vs 24 hours
    $session = issueAdminToken($expectedEmail, $ttl);

    try {
        $pdo = getDbConnection(true);
        ensureAdminSchema($pdo);
        logAdminActivity($pdo, $expectedEmail, 'login', 'session', null, 'Signed into Verdant Admin Dashboard');
    } catch (Throwable $e) {
        error_log('Login audit skipped: ' . $e->getMessage());
    }

    jsonResponse([
        'message' => 'Welcome back to the Verdant studio.',
        'data' => $session,
    ]);
}

// All remaining actions require a valid Bearer token
$token = extractBearerToken();
$adminClaims = verifyAdminToken($token);
if (!$adminClaims) {
    jsonResponse(['error' => 'Your admin session has expired or is unauthorized. Please sign in again.'], 401);
}
$adminEmail = (string) $adminClaims['sub'];

if ($action === 'verify') {
    jsonResponse([
        'data' => [
            'authenticated' => true,
            'admin' => [
                'email' => $adminEmail,
                'role' => $adminClaims['role'] ?? 'Studio Director',
                'expiresAt' => gmdate('c', (int) $adminClaims['exp']),
            ],
        ],
    ]);
}

$categoryLabels = [
    'tropical' => 'Tropical',
    'foliage' => 'Foliage',
    'flowering' => 'Flowering',
    'succulent' => 'Succulent',
];

try {
    $pdo = getDbConnection();
    ensureAdminSchema($pdo);

    if ($action === 'overview') {
        $plantsRows = $pdo->query('SELECT * FROM plants ORDER BY sort_order ASC, id ASC')->fetchAll();
        $plants = array_map('formatPlant', $plantsRows);

        $galleryRows = $pdo->query('SELECT * FROM gallery_photos ORDER BY sort_order ASC, id ASC')->fetchAll();
        $gallery = array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'src' => $r['src'],
            'alt' => $r['alt'],
            'caption' => $r['caption'],
            'location' => $r['location'],
            'credit' => $r['credit'],
            'ratio' => $r['ratio'],
            'category' => $r['category'],
            'sortOrder' => (int) ($r['sort_order'] ?? 0),
            'createdAt' => $r['created_at'] ?? null,
        ], $galleryRows);

        $inquiriesRows = $pdo->query(
            'SELECT ci.*, p.name AS plant_name
             FROM contact_inquiries ci
             LEFT JOIN plants p ON p.slug = ci.plant_slug
             ORDER BY ci.created_at DESC, ci.id DESC
             LIMIT 200'
        )->fetchAll();

        $inquiries = array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'name' => $r['name'],
            'email' => $r['email'],
            'subject' => $r['subject'],
            'message' => $r['message'],
            'plantSlug' => $r['plant_slug'],
            'plantName' => $r['plant_name'] ?? null,
            'status' => $r['status'] ?? 'new',
            'adminNotes' => $r['admin_notes'] ?? '',
            'ipAddress' => $r['ip_address'] ?? null,
            'createdAt' => $r['created_at'],
        ], $inquiriesRows);

        $logsRows = $pdo->query('SELECT * FROM admin_logs ORDER BY created_at DESC, id DESC LIMIT 40')->fetchAll();
        $logs = array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'adminEmail' => $r['admin_email'],
            'action' => $r['action'],
            'entityType' => $r['entity_type'],
            'entityId' => $r['entity_id'],
            'details' => $r['details'],
            'ipAddress' => $r['ip_address'],
            'createdAt' => $r['created_at'],
        ], $logsRows);

        $dbStats = $pdo->query(
            'SELECT
                current_database() AS database_name,
                pg_database_size(current_database()) AS total_bytes,
                pg_size_pretty(pg_database_size(current_database())) AS total_pretty'
        )->fetch();

        $tableStats = $pdo->query(
            "SELECT
                relname AS name,
                pg_size_pretty(pg_total_relation_size(relid)) AS total_pretty,
                pg_total_relation_size(relid) AS total_bytes
             FROM pg_stat_user_tables
             WHERE schemaname = 'public'
             ORDER BY pg_total_relation_size(relid) DESC"
        )->fetchAll();

        // Compute analytics
        $plantsByCategory = [];
        $featuredCount = 0;
        $beginnerCount = 0;
        $lowLightCount = 0;
        foreach ($plants as $p) {
            $plantsByCategory[$p['category']] = ($plantsByCategory[$p['category']] ?? 0) + 1;
            if ($p['featured']) $featuredCount++;
            if ($p['beginnerFriendly']) $beginnerCount++;
            if ($p['lowLight']) $lowLightCount++;
        }

        $galleryByCategory = [];
        foreach ($gallery as $g) {
            $galleryByCategory[$g['category']] = ($galleryByCategory[$g['category']] ?? 0) + 1;
        }

        $inquiriesByStatus = ['new' => 0, 'in_progress' => 0, 'replied' => 0, 'archived' => 0];
        $plantInquiryCounts = [];
        $recent7Days = 0;
        $sevenDaysAgo = time() - (7 * 86400);
        foreach ($inquiries as $inq) {
            $st = $inq['status'] ?: 'new';
            $inquiriesByStatus[$st] = ($inquiriesByStatus[$st] ?? 0) + 1;
            if (!empty($inq['plantSlug'])) {
                $key = $inq['plantName'] ?: $inq['plantSlug'];
                $plantInquiryCounts[$key] = ($plantInquiryCounts[$key] ?? 0) + 1;
            }
            if (!empty($inq['createdAt']) && strtotime((string) $inq['createdAt']) >= $sevenDaysAgo) {
                $recent7Days++;
            }
        }
        arsort($plantInquiryCounts);

        jsonResponse([
            'data' => [
                'admin' => [
                    'email' => $adminEmail,
                    'role' => $adminClaims['role'] ?? 'Studio Director',
                ],
                'analytics' => [
                    'totalPlants' => count($plants),
                    'featuredPlants' => $featuredCount,
                    'beginnerPlants' => $beginnerCount,
                    'lowLightPlants' => $lowLightCount,
                    'plantsByCategory' => $plantsByCategory,
                    'totalGallery' => count($gallery),
                    'galleryByCategory' => $galleryByCategory,
                    'totalInquiries' => count($inquiries),
                    'newInquiries' => $inquiriesByStatus['new'] ?? 0,
                    'recent7DaysInquiries' => $recent7Days,
                    'inquiriesByStatus' => $inquiriesByStatus,
                    'topEnquiredPlants' => array_slice($plantInquiryCounts, 0, 5, true),
                    'databaseName' => $dbStats['database_name'] ?? 'postgres',
                    'databaseSizePretty' => $dbStats['total_pretty'] ?? '0 B',
                    'databaseSizeBytes' => (int) ($dbStats['total_bytes'] ?? 0),
                    'tableSizes' => $tableStats,
                ],
                'plants' => $plants,
                'gallery' => $gallery,
                'inquiries' => $inquiries,
                'logs' => $logs,
            ],
        ]);
    }

    if ($action === 'create_plant' || $action === 'update_plant') {
        $d = $input['data'] ?? $input;
        $name = trim((string) ($d['name'] ?? ''));
        $latin = trim((string) ($d['latin'] ?? ''));
        $slug = trim((string) ($d['slug'] ?? '')) ?: slugify($name);
        $image = trim((string) ($d['image'] ?? '/images/monstera.webp'));
        $alt = trim((string) ($d['alt'] ?? $name));
        $blurb = trim((string) ($d['blurb'] ?? ''));
        $description = trim((string) ($d['description'] ?? $blurb));
        $category = trim((string) ($d['category'] ?? 'foliage'));
        $categoryLabel = trim((string) ($d['categoryLabel'] ?? ($categoryLabels[$category] ?? ucfirst($category))));

        if ($name === '' || $latin === '' || $slug === '' || $blurb === '') {
            jsonResponse(['error' => 'Name, latin name, slug, and blurb are required.'], 422);
        }

        $longDesc = $d['longDescription'] ?? [$description];
        if (is_string($longDesc)) {
            $longDesc = array_values(array_filter(array_map('trim', preg_split('/\R{2,}|\R/', $longDesc) ?: [])));
        }
        $tags = $d['tags'] ?? [];
        if (is_string($tags)) {
            $tags = array_values(array_filter(array_map('trim', explode(',', $tags))));
        }

        $params = [
            ':slug' => $slug,
            ':name' => $name,
            ':latin' => $latin,
            ':image' => $image,
            ':alt' => $alt,
            ':blurb' => $blurb,
            ':description' => $description,
            ':long_description' => json_encode(array_values($longDesc), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':difficulty' => trim((string) ($d['difficulty'] ?? 'Easygoing')),
            ':light' => trim((string) ($d['light'] ?? 'Bright, indirect')),
            ':water' => trim((string) ($d['water'] ?? 'Weekly')),
            ':humidity' => trim((string) ($d['humidity'] ?? 'Moderate')),
            ':temperature' => trim((string) ($d['temperature'] ?? '18–26°C')),
            ':category' => $category,
            ':category_label' => $categoryLabel,
            ':tags' => json_encode(array_values($tags), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':featured' => filter_var($d['featured'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false',
            ':beginner_friendly' => filter_var($d['beginnerFriendly'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false',
            ':low_light' => filter_var($d['lowLight'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false',
            ':size' => trim((string) ($d['size'] ?? 'Medium')),
            ':care_note' => trim((string) ($d['careNote'] ?? 'Water when the top layer of soil feels dry.')),
            ':credit' => trim((string) ($d['credit'] ?? 'Verdant Atelier')),
            ':sort_order' => (int) ($d['sortOrder'] ?? 0),
        ];

        if ($action === 'create_plant') {
            $stmt = $pdo->prepare(
                'INSERT INTO plants (
                    slug, name, latin, image, alt, blurb, description, long_description,
                    difficulty, light, water, humidity, temperature, category, category_label,
                    tags, featured, beginner_friendly, low_light, size, care_note, credit, sort_order
                ) VALUES (
                    :slug, :name, :latin, :image, :alt, :blurb, :description, :long_description::jsonb,
                    :difficulty, :light, :water, :humidity, :temperature, :category, :category_label,
                    :tags::jsonb, :featured::boolean, :beginner_friendly::boolean, :low_light::boolean,
                    :size, :care_note, :credit, :sort_order
                ) RETURNING *'
            );
            $stmt->execute($params);
            $created = formatPlant($stmt->fetch());
            logAdminActivity($pdo, $adminEmail, 'create_plant', 'plants', (string) $created['id'], "Added plant '{$created['name']}'");
            jsonResponse(['message' => "Added '{$created['name']}' to the collection.", 'data' => $created], 201);
        } else {
            $id = (int) ($d['id'] ?? $input['id'] ?? 0);
            if ($id <= 0) {
                jsonResponse(['error' => 'Plant ID is required for updates.'], 400);
            }
            $params[':id'] = $id;
            $stmt = $pdo->prepare(
                'UPDATE plants SET
                    slug = :slug, name = :name, latin = :latin, image = :image, alt = :alt,
                    blurb = :blurb, description = :description, long_description = :long_description::jsonb,
                    difficulty = :difficulty, light = :light, water = :water, humidity = :humidity,
                    temperature = :temperature, category = :category, category_label = :category_label,
                    tags = :tags::jsonb, featured = :featured::boolean,
                    beginner_friendly = :beginner_friendly::boolean, low_light = :low_light::boolean,
                    size = :size, care_note = :care_note, credit = :credit, sort_order = :sort_order
                 WHERE id = :id
                 RETURNING *'
            );
            $stmt->execute($params);
            $updatedRow = $stmt->fetch();
            if (!$updatedRow) {
                jsonResponse(['error' => 'Plant not found.'], 404);
            }
            $updated = formatPlant($updatedRow);
            logAdminActivity($pdo, $adminEmail, 'update_plant', 'plants', (string) $id, "Updated plant '{$updated['name']}'");
            jsonResponse(['message' => "Updated '{$updated['name']}'.", 'data' => $updated]);
        }
    }

    if ($action === 'toggle_plant_featured') {
        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0) {
            jsonResponse(['error' => 'Plant ID is required.'], 400);
        }
        $stmt = $pdo->prepare('UPDATE plants SET featured = NOT featured WHERE id = :id RETURNING *');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        if (!$row) {
            jsonResponse(['error' => 'Plant not found.'], 404);
        }
        $plant = formatPlant($row);
        logAdminActivity(
            $pdo,
            $adminEmail,
            'toggle_featured',
            'plants',
            (string) $id,
            ($plant['featured'] ? 'Featured' : 'Unfeatured') . " '{$plant['name']}'"
        );
        jsonResponse(['message' => "Updated featured status for '{$plant['name']}'.", 'data' => $plant]);
    }

    if ($action === 'delete_plant') {
        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0) {
            jsonResponse(['error' => 'Plant ID is required.'], 400);
        }
        $stmt = $pdo->prepare('DELETE FROM plants WHERE id = :id RETURNING name');
        $stmt->execute([':id' => $id]);
        $deletedName = $stmt->fetchColumn();
        if ($deletedName === false) {
            jsonResponse(['error' => 'Plant not found.'], 404);
        }
        logAdminActivity($pdo, $adminEmail, 'delete_plant', 'plants', (string) $id, "Deleted plant '$deletedName'");
        jsonResponse(['message' => "Deleted '$deletedName'."]);
    }

    if ($action === 'bulk_delete_plants') {
        $ids = array_values(array_filter(array_map('intval', (array) ($input['ids'] ?? [])), static fn (int $v): bool => $v > 0));
        if (empty($ids)) {
            jsonResponse(['error' => 'Select at least one plant to delete.'], 400);
        }
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("DELETE FROM plants WHERE id IN ($placeholders)");
        $stmt->execute($ids);
        $count = $stmt->rowCount();
        logAdminActivity($pdo, $adminEmail, 'bulk_delete_plants', 'plants', implode(',', $ids), "Deleted $count plants");
        jsonResponse(['message' => "Removed $count plant(s) from the collection."]);
    }

    if ($action === 'create_gallery' || $action === 'update_gallery') {
        $d = $input['data'] ?? $input;
        $src = trim((string) ($d['src'] ?? ''));
        $caption = trim((string) ($d['caption'] ?? ''));
        $location = trim((string) ($d['location'] ?? 'The studio'));
        $alt = trim((string) ($d['alt'] ?? $caption));
        $credit = trim((string) ($d['credit'] ?? 'Verdant Atelier'));
        $ratio = trim((string) ($d['ratio'] ?? 'landscape'));
        $category = trim((string) ($d['category'] ?? 'interiors'));
        $sortOrder = (int) ($d['sortOrder'] ?? 0);

        if ($src === '' || $caption === '') {
            jsonResponse(['error' => 'Image path and caption are required.'], 422);
        }
        if (!in_array($ratio, ['landscape', 'portrait', 'square'], true)) {
            jsonResponse(['error' => 'Ratio must be landscape, portrait, or square.'], 422);
        }

        $params = [
            ':src' => $src,
            ':alt' => $alt,
            ':caption' => $caption,
            ':location' => $location,
            ':credit' => $credit,
            ':ratio' => $ratio,
            ':category' => $category,
            ':sort_order' => $sortOrder,
        ];

        if ($action === 'create_gallery') {
            $stmt = $pdo->prepare(
                'INSERT INTO gallery_photos (src, alt, caption, location, credit, ratio, category, sort_order)
                 VALUES (:src, :alt, :caption, :location, :credit, :ratio, :category, :sort_order)
                 RETURNING *'
            );
            $stmt->execute($params);
            $row = $stmt->fetch();
            logAdminActivity($pdo, $adminEmail, 'create_gallery', 'gallery_photos', (string) $row['id'], "Added frame '$caption'");
            jsonResponse(['message' => "Added '$caption' to the gallery.", 'data' => $row], 201);
        } else {
            $id = (int) ($d['id'] ?? $input['id'] ?? 0);
            if ($id <= 0) {
                jsonResponse(['error' => 'Gallery photo ID is required.'], 400);
            }
            $params[':id'] = $id;
            $stmt = $pdo->prepare(
                'UPDATE gallery_photos
                 SET src = :src, alt = :alt, caption = :caption, location = :location,
                     credit = :credit, ratio = :ratio, category = :category, sort_order = :sort_order
                 WHERE id = :id
                 RETURNING *'
            );
            $stmt->execute($params);
            $row = $stmt->fetch();
            if (!$row) {
                jsonResponse(['error' => 'Gallery photograph not found.'], 404);
            }
            logAdminActivity($pdo, $adminEmail, 'update_gallery', 'gallery_photos', (string) $id, "Updated frame '$caption'");
            jsonResponse(['message' => "Updated '$caption'.", 'data' => $row]);
        }
    }

    if ($action === 'delete_gallery') {
        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0) {
            jsonResponse(['error' => 'Gallery photo ID is required.'], 400);
        }
        $stmt = $pdo->prepare('DELETE FROM gallery_photos WHERE id = :id RETURNING caption');
        $stmt->execute([':id' => $id]);
        $caption = $stmt->fetchColumn();
        if ($caption === false) {
            jsonResponse(['error' => 'Gallery photograph not found.'], 404);
        }
        logAdminActivity($pdo, $adminEmail, 'delete_gallery', 'gallery_photos', (string) $id, "Deleted frame '$caption'");
        jsonResponse(['message' => "Deleted '$caption'."]);
    }

    if ($action === 'update_inquiry') {
        $id = (int) ($input['id'] ?? 0);
        $status = trim((string) ($input['status'] ?? 'new'));
        $adminNotes = (string) ($input['adminNotes'] ?? '');

        if ($id <= 0) {
            jsonResponse(['error' => 'Enquiry ID is required.'], 400);
        }
        if (!in_array($status, ['new', 'in_progress', 'replied', 'archived'], true)) {
            jsonResponse(['error' => 'Invalid enquiry status.'], 422);
        }

        $stmt = $pdo->prepare(
            'UPDATE contact_inquiries
             SET status = :status, admin_notes = :notes
             WHERE id = :id
             RETURNING id, subject, status'
        );
        $stmt->execute([
            ':status' => $status,
            ':notes' => trim($adminNotes) !== '' ? $adminNotes : null,
            ':id' => $id,
        ]);
        $row = $stmt->fetch();
        if (!$row) {
            jsonResponse(['error' => 'Enquiry not found.'], 404);
        }
        logAdminActivity($pdo, $adminEmail, 'update_inquiry', 'contact_inquiries', (string) $id, "Marked enquiry #$id as '$status'");
        jsonResponse(['message' => "Updated enquiry #$id ($status).", 'data' => $row]);
    }

    if ($action === 'delete_inquiry') {
        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0) {
            jsonResponse(['error' => 'Enquiry ID is required.'], 400);
        }
        $stmt = $pdo->prepare('DELETE FROM contact_inquiries WHERE id = :id RETURNING subject');
        $stmt->execute([':id' => $id]);
        $subject = $stmt->fetchColumn();
        if ($subject === false) {
            jsonResponse(['error' => 'Enquiry not found.'], 404);
        }
        logAdminActivity($pdo, $adminEmail, 'delete_inquiry', 'contact_inquiries', (string) $id, "Deleted enquiry '$subject'");
        jsonResponse(['message' => "Deleted enquiry #$id."]);
    }

    jsonResponse(['error' => "Unknown admin action '$action'."], 400);
} catch (PDOException $e) {
    if ($e->getCode() === '23505') {
        jsonResponse(['error' => 'A record with that unique slug or image+caption already exists.'], 409);
    }
    error_log('Admin API error: ' . $e->getMessage());
    jsonResponse(['error' => 'Database operation failed: ' . $e->getMessage()], 500);
}
