<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/database.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'POST'], true)) {
    jsonError('Method not allowed. Use GET or POST.', 405);
}

$input = [];
if ($method === 'POST') {
    $rawBody = file_get_contents('php://input');
    if ($rawBody !== false && trim($rawBody) !== '') {
        $decoded = json_decode($rawBody, true);
        if (!is_array($decoded)) {
            jsonError('Invalid JSON request body.', 400);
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
    $secret = envVar('ADMIN_TOKEN_SECRET');
    if ($secret === '') {
        error_log('Admin auth error: ADMIN_TOKEN_SECRET environment variable is not configured.');
        jsonError('Admin authentication is not configured on the server.', 503);
    }
    return $secret;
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

function getClientIpAddress(): ?string
{
    $forwarded = trim((string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
    if ($forwarded !== '') {
        $candidate = trim(explode(',', $forwarded)[0]);
        if (filter_var($candidate, FILTER_VALIDATE_IP)) {
            return $candidate;
        }
    }
    $remote = $_SERVER['REMOTE_ADDR'] ?? null;
    return ($remote !== null && filter_var($remote, FILTER_VALIDATE_IP)) ? $remote : null;
}

/**
 * Ensures admin support columns/tables exist non-destructively.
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
            ':ip' => getClientIpAddress(),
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
        jsonError('Use POST to sign in.', 405);
    }

    $expectedEmail = strtolower(trim(envVar('ADMIN_EMAIL')));
    $expectedHash = envVar('ADMIN_PASSWORD_HASH');
    $expectedPlain = envVar('ADMIN_PASSWORD');

    if ($expectedEmail === '' || ($expectedHash === '' && $expectedPlain === '')) {
        error_log('Admin auth error: ADMIN_EMAIL and ADMIN_PASSWORD (or ADMIN_PASSWORD_HASH) must be configured.');
        jsonError('Admin authentication is not configured on the server.', 503);
    }

    $emailInput = strtolower(trim((string) ($input['email'] ?? '')));
    $passwordInput = (string) ($input['password'] ?? '');

    $pdo = null;
    $clientIp = getClientIpAddress();
    try {
        $pdo = getDbConnection(true);
        ensureAdminSchema($pdo);
        if ($clientIp !== null) {
            $rateStmt = $pdo->prepare(
                "SELECT COUNT(*) FROM admin_logs
                 WHERE action = 'login_failed'
                   AND ip_address = :ip
                   AND created_at > NOW() - INTERVAL '10 minutes'"
            );
            $rateStmt->execute([':ip' => $clientIp]);
            if ((int) $rateStmt->fetchColumn() >= 10) {
                jsonError('Too many failed sign-in attempts. Please wait 10 minutes before trying again.', 429);
            }
        }
    } catch (Throwable $e) {
        error_log('Login rate-limit check skipped: ' . $e->getMessage());
    }

    $validEmail = $emailInput !== '' && hash_equals($expectedEmail, $emailInput);
    $validPass = false;
    if ($passwordInput !== '') {
        if ($expectedHash !== '') {
            $validPass = password_verify($passwordInput, $expectedHash);
        } elseif ($expectedPlain !== '') {
            $validPass = hash_equals($expectedPlain, $passwordInput);
        }
    }

    if (!$validEmail || !$validPass) {
        if ($pdo instanceof PDO) {
            logAdminActivity($pdo, $emailInput !== '' ? $emailInput : 'unknown', 'login_failed', 'session', null, 'Failed admin login attempt');
        }
        jsonError('Invalid studio email or password.', 401);
    }

    $ttl = !empty($input['remember']) ? 604800 : 86400;
    $session = issueAdminToken($expectedEmail, $ttl);

    if ($pdo instanceof PDO) {
        logAdminActivity($pdo, $expectedEmail, 'login', 'session', null, 'Signed into Verdant Admin Dashboard');
    }

    jsonSuccess($session, 'Welcome back to the Verdant studio.');
}

// All remaining actions require a valid Bearer token
$token = extractBearerToken();
$adminClaims = verifyAdminToken($token);
if (!$adminClaims) {
    jsonError('Your admin session has expired or is unauthorized. Please sign in again.', 401);
}
$adminEmail = (string) $adminClaims['sub'];

if ($action === 'verify') {
    jsonSuccess([
        'authenticated' => true,
        'admin' => [
            'email' => $adminEmail,
            'role' => $adminClaims['role'] ?? 'Studio Director',
            'expiresAt' => gmdate('c', (int) $adminClaims['exp']),
        ],
    ], 'Session verified.');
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

        $serviceRows = $pdo->query('SELECT * FROM services ORDER BY sort_order ASC, number ASC, id ASC')->fetchAll();
        $services = array_map(static function (array $r): array {
            $points = is_string($r['points']) ? json_decode($r['points'], true) : $r['points'];
            return [
                'id' => (int) $r['id'],
                'number' => $r['number'],
                'title' => $r['title'],
                'strapline' => $r['strapline'],
                'description' => $r['description'],
                'image' => $r['image'],
                'alt' => $r['alt'],
                'points' => is_array($points) ? $points : [],
                'sortOrder' => (int) ($r['sort_order'] ?? 0),
                'createdAt' => $r['created_at'] ?? null,
            ];
        }, $serviceRows);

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

        jsonSuccess([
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
                'totalServices' => count($services),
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
            'services' => $services,
            'inquiries' => $inquiries,
            'logs' => $logs,
        ], 'Admin overview loaded.');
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
            jsonError('Name, latin name, slug, and blurb are required.', 422);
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
            jsonSuccess($created, "Added '{$created['name']}' to the collection.", [], 201);
        } else {
            $id = (int) ($d['id'] ?? $input['id'] ?? 0);
            if ($id <= 0) {
                jsonError('Plant ID is required for updates.', 400);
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
                jsonError('Plant not found.', 404);
            }
            $updated = formatPlant($updatedRow);
            logAdminActivity($pdo, $adminEmail, 'update_plant', 'plants', (string) $id, "Updated plant '{$updated['name']}'");
            jsonSuccess($updated, "Updated '{$updated['name']}'.");
        }
    }

    if ($action === 'toggle_plant_featured') {
        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0) {
            jsonError('Plant ID is required.', 400);
        }
        $stmt = $pdo->prepare('UPDATE plants SET featured = NOT featured WHERE id = :id RETURNING *');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        if (!$row) {
            jsonError('Plant not found.', 404);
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
        jsonSuccess($plant, "Updated featured status for '{$plant['name']}'.");
    }

    if ($action === 'delete_plant') {
        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0) {
            jsonError('Plant ID is required.', 400);
        }
        $stmt = $pdo->prepare('DELETE FROM plants WHERE id = :id RETURNING name');
        $stmt->execute([':id' => $id]);
        $deletedName = $stmt->fetchColumn();
        if ($deletedName === false) {
            jsonError('Plant not found.', 404);
        }
        logAdminActivity($pdo, $adminEmail, 'delete_plant', 'plants', (string) $id, "Deleted plant '$deletedName'");
        jsonSuccess(null, "Deleted '$deletedName'.");
    }

    if ($action === 'bulk_delete_plants') {
        $ids = array_values(array_filter(array_map('intval', (array) ($input['ids'] ?? [])), static fn (int $v): bool => $v > 0));
        if (empty($ids)) {
            jsonError('Select at least one plant to delete.', 400);
        }
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("DELETE FROM plants WHERE id IN ($placeholders)");
        $stmt->execute($ids);
        $count = $stmt->rowCount();
        logAdminActivity($pdo, $adminEmail, 'bulk_delete_plants', 'plants', implode(',', $ids), "Deleted $count plants");
        jsonSuccess(null, "Removed $count plant(s) from the collection.");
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
            jsonError('Image path and caption are required.', 422);
        }
        if (!in_array($ratio, ['landscape', 'portrait', 'square'], true)) {
            jsonError('Ratio must be landscape, portrait, or square.', 422);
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
            jsonSuccess($row, "Added '$caption' to the gallery.", [], 201);
        } else {
            $id = (int) ($d['id'] ?? $input['id'] ?? 0);
            if ($id <= 0) {
                jsonError('Gallery photo ID is required.', 400);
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
                jsonError('Gallery photograph not found.', 404);
            }
            logAdminActivity($pdo, $adminEmail, 'update_gallery', 'gallery_photos', (string) $id, "Updated frame '$caption'");
            jsonSuccess($row, "Updated '$caption'.");
        }
    }

    if ($action === 'delete_gallery') {
        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0) {
            jsonError('Gallery photo ID is required.', 400);
        }
        $stmt = $pdo->prepare('DELETE FROM gallery_photos WHERE id = :id RETURNING caption');
        $stmt->execute([':id' => $id]);
        $caption = $stmt->fetchColumn();
        if ($caption === false) {
            jsonError('Gallery photograph not found.', 404);
        }
        logAdminActivity($pdo, $adminEmail, 'delete_gallery', 'gallery_photos', (string) $id, "Deleted frame '$caption'");
        jsonSuccess(null, "Deleted '$caption'.");
    }

    if ($action === 'create_service' || $action === 'update_service') {
        $d = $input['data'] ?? $input;
        $number = trim((string) ($d['number'] ?? ''));
        $title = trim((string) ($d['title'] ?? ''));
        $strapline = trim((string) ($d['strapline'] ?? ''));
        $description = trim((string) ($d['description'] ?? ''));
        $image = trim((string) ($d['image'] ?? '/images/service-consult.webp'));
        $alt = trim((string) ($d['alt'] ?? $title));
        $sortOrder = (int) ($d['sortOrder'] ?? 0);
        $points = $d['points'] ?? [];
        if (is_string($points)) {
            $points = array_values(array_filter(array_map('trim', explode(',', $points))));
        }

        if ($number === '' || $title === '' || $description === '') {
            jsonError('Service number, title, and description are required.', 422);
        }

        $params = [
            ':number' => $number,
            ':title' => $title,
            ':strapline' => $strapline,
            ':description' => $description,
            ':image' => $image,
            ':alt' => $alt,
            ':points' => json_encode(array_values($points), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':sort_order' => $sortOrder,
        ];

        if ($action === 'create_service') {
            $stmt = $pdo->prepare(
                'INSERT INTO services (number, title, strapline, description, image, alt, points, sort_order)
                 VALUES (:number, :title, :strapline, :description, :image, :alt, :points::jsonb, :sort_order)
                 RETURNING *'
            );
            $stmt->execute($params);
            $row = $stmt->fetch();
            logAdminActivity($pdo, $adminEmail, 'create_service', 'services', (string) $row['id'], "Added service '$title'");
            jsonSuccess($row, "Added service '$title'.", [], 201);
        } else {
            $id = (int) ($d['id'] ?? $input['id'] ?? 0);
            if ($id <= 0) {
                jsonError('Service ID is required.', 400);
            }
            $params[':id'] = $id;
            $stmt = $pdo->prepare(
                'UPDATE services
                 SET number = :number, title = :title, strapline = :strapline, description = :description,
                     image = :image, alt = :alt, points = :points::jsonb, sort_order = :sort_order
                 WHERE id = :id
                 RETURNING *'
            );
            $stmt->execute($params);
            $row = $stmt->fetch();
            if (!$row) {
                jsonError('Service not found.', 404);
            }
            logAdminActivity($pdo, $adminEmail, 'update_service', 'services', (string) $id, "Updated service '$title'");
            jsonSuccess($row, "Updated service '$title'.");
        }
    }

    if ($action === 'delete_service') {
        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0) {
            jsonError('Service ID is required.', 400);
        }
        $stmt = $pdo->prepare('DELETE FROM services WHERE id = :id RETURNING title');
        $stmt->execute([':id' => $id]);
        $title = $stmt->fetchColumn();
        if ($title === false) {
            jsonError('Service not found.', 404);
        }
        logAdminActivity($pdo, $adminEmail, 'delete_service', 'services', (string) $id, "Deleted service '$title'");
        jsonSuccess(null, "Deleted service '$title'.");
    }

    if ($action === 'update_inquiry') {
        $id = (int) ($input['id'] ?? 0);
        $status = trim((string) ($input['status'] ?? 'new'));
        $adminNotes = (string) ($input['adminNotes'] ?? '');

        if ($id <= 0) {
            jsonError('Enquiry ID is required.', 400);
        }
        if (!in_array($status, ['new', 'in_progress', 'replied', 'archived'], true)) {
            jsonError('Invalid enquiry status.', 422);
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
            jsonError('Enquiry not found.', 404);
        }
        logAdminActivity($pdo, $adminEmail, 'update_inquiry', 'contact_inquiries', (string) $id, "Marked enquiry #$id as '$status'");
        jsonSuccess($row, "Updated enquiry #$id ($status).");
    }

    if ($action === 'delete_inquiry') {
        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0) {
            jsonError('Enquiry ID is required.', 400);
        }
        $stmt = $pdo->prepare('DELETE FROM contact_inquiries WHERE id = :id RETURNING subject');
        $stmt->execute([':id' => $id]);
        $subject = $stmt->fetchColumn();
        if ($subject === false) {
            jsonError('Enquiry not found.', 404);
        }
        logAdminActivity($pdo, $adminEmail, 'delete_inquiry', 'contact_inquiries', (string) $id, "Deleted enquiry '$subject'");
        jsonSuccess(null, "Deleted enquiry #$id.");
    }

    jsonError("Unknown admin action '$action'.", 400);
} catch (PDOException $e) {
    if ($e->getCode() === '23505') {
        jsonError('A record with that unique identifier already exists.', 409);
    }
    error_log('Admin API error: ' . $e->getMessage());
    jsonError('Database operation failed.', 500);
}
