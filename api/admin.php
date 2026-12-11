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
        'visible' => filter_var($row['visible'] ?? true, FILTER_VALIDATE_BOOLEAN),
        'size' => $row['size'],
        'careNote' => $row['care_note'],
        'credit' => $row['credit'],
        'metaTitle' => $row['meta_title'] ?? '',
        'metaDescription' => $row['meta_description'] ?? '',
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

    $emailInput = strtolower(trim((string) ($input['email'] ?? '')));
    $passwordInput = (string) ($input['password'] ?? '');

    $pdo = null;
    $clientIp = getClientIpAddress();
    try {
        $pdo = getDbConnection(true);
        ensureVerdantSchema($pdo);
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

    $authenticatedEmail = '';
    $authenticatedRole = 'Studio Director';
    $authenticated = false;

    // 1. Check DB admin_users if available
    if ($pdo instanceof PDO && $emailInput !== '' && $passwordInput !== '') {
        try {
            $userStmt = $pdo->prepare('SELECT id, email, role, password_hash, active FROM admin_users WHERE email = :email LIMIT 1');
            $userStmt->execute([':email' => $emailInput]);
            $dbAdmin = $userStmt->fetch();
            if ($dbAdmin && filter_var($dbAdmin['active'], FILTER_VALIDATE_BOOLEAN) && password_verify($passwordInput, (string) $dbAdmin['password_hash'])) {
                $authenticated = true;
                $authenticatedEmail = (string) $dbAdmin['email'];
                $authenticatedRole = (string) ($dbAdmin['role'] ?: 'Studio Editor');
                $upd = $pdo->prepare('UPDATE admin_users SET last_login_at = NOW() WHERE id = :id');
                $upd->execute([':id' => $dbAdmin['id']]);
            }
        } catch (Throwable $e) {
            error_log('DB admin user lookup skipped: ' . $e->getMessage());
        }
    }

    // 2. Check .env superadmin fallback
    if (!$authenticated && $expectedEmail !== '' && ($expectedHash !== '' || $expectedPlain !== '')) {
        $validEmail = $emailInput !== '' && hash_equals($expectedEmail, $emailInput);
        $validPass = false;
        if ($passwordInput !== '') {
            if ($expectedHash !== '') {
                $validPass = password_verify($passwordInput, $expectedHash);
            } elseif ($expectedPlain !== '') {
                $validPass = hash_equals($expectedPlain, $passwordInput);
            }
        }
        if ($validEmail && $validPass) {
            $authenticated = true;
            $authenticatedEmail = $expectedEmail;
            $authenticatedRole = 'Studio Director';
        }
    } elseif (!$authenticated && $expectedEmail === '' && $expectedHash === '' && $expectedPlain === '') {
        jsonError('Admin authentication is not configured on the server.', 503);
    }

    if (!$authenticated) {
        if ($pdo instanceof PDO) {
            logAdminActivity($pdo, $emailInput !== '' ? $emailInput : 'unknown', 'login_failed', 'session', null, 'Failed admin login attempt');
        }
        jsonError('Invalid studio email or password.', 401);
    }

    $ttl = !empty($input['remember']) ? 604800 : 86400;
    $session = issueAdminToken($authenticatedEmail, $authenticatedRole, $ttl);

    if ($pdo instanceof PDO) {
        logAdminActivity($pdo, $authenticatedEmail, 'login', 'session', null, 'Signed into Verdant Admin Dashboard');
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
$adminRole = (string) ($adminClaims['role'] ?? 'Studio Director');

if ($action === 'verify') {
    jsonSuccess([
        'authenticated' => true,
        'admin' => [
            'email' => $adminEmail,
            'role' => $adminRole,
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
    ensureVerdantSchema($pdo);

    if ($action === 'overview') {
        $plantsRows = $pdo->query('SELECT * FROM plants ORDER BY sort_order ASC, id ASC')->fetchAll();
        $plants = array_map('formatPlant', $plantsRows);

        $catRows = $pdo->query(
            'SELECT c.*, COUNT(p.id) AS plant_count
             FROM plant_categories c
             LEFT JOIN plants p ON p.category = c.slug
             GROUP BY c.id
             ORDER BY c.sort_order ASC, c.id ASC'
        )->fetchAll();
        $categories = array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'slug' => $r['slug'],
            'label' => $r['label'],
            'description' => $r['description'],
            'image' => $r['image'],
            'visible' => filter_var($r['visible'], FILTER_VALIDATE_BOOLEAN),
            'metaTitle' => $r['meta_title'] ?? '',
            'metaDescription' => $r['meta_description'] ?? '',
            'sortOrder' => (int) $r['sort_order'],
            'plantCount' => (int) $r['plant_count'],
        ], $catRows);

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
            'visible' => filter_var($r['visible'] ?? true, FILTER_VALIDATE_BOOLEAN),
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
                'visible' => filter_var($r['visible'] ?? true, FILTER_VALIDATE_BOOLEAN),
                'metaTitle' => $r['meta_title'] ?? '',
                'metaDescription' => $r['meta_description'] ?? '',
                'sortOrder' => (int) ($r['sort_order'] ?? 0),
                'createdAt' => $r['created_at'] ?? null,
            ];
        }, $serviceRows);

        $faqRows = $pdo->query('SELECT * FROM faqs ORDER BY sort_order ASC, id ASC')->fetchAll();
        $faqs = array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'question' => $r['question'],
            'answer' => $r['answer'],
            'category' => $r['category'],
            'visible' => filter_var($r['visible'], FILTER_VALIDATE_BOOLEAN),
            'sortOrder' => (int) $r['sort_order'],
        ], $faqRows);

        $blogRows = $pdo->query('SELECT * FROM blog_posts ORDER BY published_at DESC, id DESC')->fetchAll();
        $blogPosts = array_map(static function (array $r): array {
            $content = is_string($r['content']) ? json_decode($r['content'], true) : $r['content'];
            return [
                'id' => (int) $r['id'],
                'slug' => $r['slug'],
                'title' => $r['title'],
                'author' => $r['author'],
                'category' => $r['category'],
                'excerpt' => $r['excerpt'],
                'content' => is_array($content) ? $content : [],
                'featuredImage' => $r['featured_image'],
                'alt' => $r['alt'],
                'published' => filter_var($r['published'], FILTER_VALIDATE_BOOLEAN),
                'metaTitle' => $r['meta_title'] ?? '',
                'metaDescription' => $r['meta_description'] ?? '',
                'publishedAt' => $r['published_at'],
            ];
        }, $blogRows);

        $testimonialRows = $pdo->query('SELECT * FROM testimonials ORDER BY created_at DESC, id DESC')->fetchAll();
        $testimonials = array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'authorName' => $r['author_name'],
            'roleOrContext' => $r['role_or_context'],
            'quote' => $r['quote'],
            'plantName' => $r['plant_name'] ?? '',
            'approved' => filter_var($r['approved'], FILTER_VALIDATE_BOOLEAN),
            'createdAt' => $r['created_at'],
        ], $testimonialRows);

        $inquiriesRows = $pdo->query(
            'SELECT ci.*, p.name AS plant_name
             FROM contact_inquiries ci
             LEFT JOIN plants p ON p.slug = ci.plant_slug
             ORDER BY ci.created_at DESC, ci.id DESC
             LIMIT 300'
        )->fetchAll();

        $inquiries = array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'name' => $r['name'],
            'email' => $r['email'],
            'phone' => $r['phone'] ?? '',
            'subject' => $r['subject'],
            'message' => $r['message'],
            'plantSlug' => $r['plant_slug'],
            'plantName' => $r['plant_name'] ?? null,
            'status' => $r['status'] ?? 'new',
            'adminNotes' => $r['admin_notes'] ?? '',
            'ipAddress' => $r['ip_address'] ?? null,
            'createdAt' => $r['created_at'],
        ], $inquiriesRows);

        $subRows = $pdo->query('SELECT id, email, name, status, created_at FROM newsletter_subscribers ORDER BY created_at DESC, id DESC LIMIT 500')->fetchAll();
        $subscribers = array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'email' => $r['email'],
            'name' => $r['name'] ?? '',
            'status' => $r['status'],
            'createdAt' => $r['created_at'],
        ], $subRows);

        $settingsRows = $pdo->query('SELECT setting_key, setting_value FROM site_settings ORDER BY setting_key ASC')->fetchAll();
        $settings = [];
        foreach ($settingsRows as $sr) {
            $settings[$sr['setting_key']] = $sr['setting_value'];
        }

        $adminUserRows = $pdo->query('SELECT id, email, full_name, role, active, last_login_at, created_at FROM admin_users ORDER BY id ASC')->fetchAll();
        $adminUsers = array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'email' => $r['email'],
            'fullName' => $r['full_name'],
            'role' => $r['role'],
            'active' => filter_var($r['active'], FILTER_VALIDATE_BOOLEAN),
            'lastLoginAt' => $r['last_login_at'],
            'createdAt' => $r['created_at'],
        ], $adminUserRows);

        $logsRows = $pdo->query('SELECT * FROM admin_logs ORDER BY created_at DESC, id DESC LIMIT 60')->fetchAll();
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
               AND relname IN (
                 'plants', 'plant_categories', 'services', 'gallery_photos',
                 'faqs', 'blog_posts', 'testimonials', 'contact_inquiries',
                 'newsletter_subscribers', 'site_settings', 'admin_users', 'admin_logs'
               )
             ORDER BY pg_total_relation_size(relid) DESC"
        )->fetchAll();

        // Real 14-day inquiry trend from DB
        $trendRows = $pdo->query(
            "SELECT TO_CHAR(d::date, 'Mon DD') AS day_label,
                    d::date AS day_date,
                    COUNT(ci.id) AS count
             FROM generate_series(CURRENT_DATE - INTERVAL '13 days', CURRENT_DATE, '1 day') AS d
             LEFT JOIN contact_inquiries ci ON ci.created_at::date = d::date
             GROUP BY d::date
             ORDER BY d::date ASC"
        )->fetchAll();
        $inquiryDailyTrend = array_map(static fn (array $r): array => [
            'day' => $r['day_label'],
            'inquiries' => (int) $r['count'],
        ], $trendRows);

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
                'role' => $adminRole,
            ],
            'analytics' => [
                'totalPlants' => count($plants),
                'featuredPlants' => $featuredCount,
                'beginnerPlants' => $beginnerCount,
                'lowLightPlants' => $lowLightCount,
                'plantsByCategory' => $plantsByCategory,
                'totalCategories' => count($categories),
                'totalGallery' => count($gallery),
                'galleryByCategory' => $galleryByCategory,
                'totalServices' => count($services),
                'totalFaqs' => count($faqs),
                'totalBlogPosts' => count($blogPosts),
                'publishedBlogPosts' => count(array_filter($blogPosts, static fn (array $b): bool => $b['published'])),
                'totalTestimonials' => count($testimonials),
                'pendingTestimonials' => count(array_filter($testimonials, static fn (array $t): bool => !$t['approved'])),
                'totalSubscribers' => count($subscribers),
                'activeSubscribers' => count(array_filter($subscribers, static fn (array $s): bool => $s['status'] === 'active')),
                'totalInquiries' => count($inquiries),
                'newInquiries' => $inquiriesByStatus['new'] ?? 0,
                'pendingInquiries' => ($inquiriesByStatus['new'] ?? 0) + ($inquiriesByStatus['in_progress'] ?? 0),
                'resolvedInquiries' => ($inquiriesByStatus['replied'] ?? 0) + ($inquiriesByStatus['archived'] ?? 0),
                'recent7DaysInquiries' => $recent7Days,
                'inquiriesByStatus' => $inquiriesByStatus,
                'inquiryDailyTrend' => $inquiryDailyTrend,
                'topEnquiredPlants' => array_slice($plantInquiryCounts, 0, 5, true),
                'databaseName' => $dbStats['database_name'] ?? 'postgres',
                'databaseSizePretty' => $dbStats['total_pretty'] ?? '0 B',
                'databaseSizeBytes' => (int) ($dbStats['total_bytes'] ?? 0),
                'tableSizes' => $tableStats,
            ],
            'plants' => $plants,
            'categories' => $categories,
            'gallery' => $gallery,
            'services' => $services,
            'faqs' => $faqs,
            'blogPosts' => $blogPosts,
            'testimonials' => $testimonials,
            'inquiries' => $inquiries,
            'subscribers' => $subscribers,
            'settings' => $settings,
            'adminUsers' => $adminUsers,
            'logs' => $logs,
        ], 'Admin overview loaded.');
    }

    // --- PLANT CRUD ---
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

        $catStmt = $pdo->prepare('SELECT label FROM plant_categories WHERE slug = :slug LIMIT 1');
        $catStmt->execute([':slug' => $category]);
        $dbCatLabel = $catStmt->fetchColumn();
        $categoryLabel = trim((string) ($d['categoryLabel'] ?? ($dbCatLabel ?: ($categoryLabels[$category] ?? ucfirst($category)))));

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
            ':visible' => filter_var($d['visible'] ?? true, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false',
            ':size' => trim((string) ($d['size'] ?? 'Medium')),
            ':care_note' => trim((string) ($d['careNote'] ?? 'Water when the top layer of soil feels dry.')),
            ':credit' => trim((string) ($d['credit'] ?? 'Verdant Atelier')),
            ':meta_title' => trim((string) ($d['metaTitle'] ?? '')) ?: null,
            ':meta_description' => trim((string) ($d['metaDescription'] ?? '')) ?: null,
            ':sort_order' => (int) ($d['sortOrder'] ?? 0),
        ];

        if ($action === 'create_plant') {
            $stmt = $pdo->prepare(
                'INSERT INTO plants (
                    slug, name, latin, image, alt, blurb, description, long_description,
                    difficulty, light, water, humidity, temperature, category, category_label,
                    tags, featured, beginner_friendly, low_light, visible, size, care_note, credit,
                    meta_title, meta_description, sort_order
                ) VALUES (
                    :slug, :name, :latin, :image, :alt, :blurb, :description, :long_description::jsonb,
                    :difficulty, :light, :water, :humidity, :temperature, :category, :category_label,
                    :tags::jsonb, :featured::boolean, :beginner_friendly::boolean, :low_light::boolean,
                    :visible::boolean, :size, :care_note, :credit, :meta_title, :meta_description, :sort_order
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
                    visible = :visible::boolean, size = :size, care_note = :care_note, credit = :credit,
                    meta_title = :meta_title, meta_description = :meta_description, sort_order = :sort_order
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
        if ($id <= 0) jsonError('Plant ID is required.', 400);
        $stmt = $pdo->prepare('UPDATE plants SET featured = NOT featured WHERE id = :id RETURNING *');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        if (!$row) jsonError('Plant not found.', 404);
        $plant = formatPlant($row);
        logAdminActivity($pdo, $adminEmail, 'toggle_featured', 'plants', (string) $id, ($plant['featured'] ? 'Featured' : 'Unfeatured') . " '{$plant['name']}'");
        jsonSuccess($plant, "Updated featured status for '{$plant['name']}'.");
    }

    if ($action === 'toggle_plant_visible') {
        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0) jsonError('Plant ID is required.', 400);
        $stmt = $pdo->prepare('UPDATE plants SET visible = NOT visible WHERE id = :id RETURNING *');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        if (!$row) jsonError('Plant not found.', 404);
        $plant = formatPlant($row);
        logAdminActivity($pdo, $adminEmail, 'toggle_visible', 'plants', (string) $id, ($plant['visible'] ? 'Published' : 'Hidden') . " '{$plant['name']}'");
        jsonSuccess($plant, "Updated visibility for '{$plant['name']}'.");
    }

    if ($action === 'delete_plant') {
        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0) jsonError('Plant ID is required.', 400);
        $stmt = $pdo->prepare('DELETE FROM plants WHERE id = :id RETURNING name');
        $stmt->execute([':id' => $id]);
        $deletedName = $stmt->fetchColumn();
        if ($deletedName === false) jsonError('Plant not found.', 404);
        logAdminActivity($pdo, $adminEmail, 'delete_plant', 'plants', (string) $id, "Deleted plant '$deletedName'");
        jsonSuccess(null, "Deleted '$deletedName'.");
    }

    if ($action === 'bulk_delete_plants') {
        $ids = array_values(array_filter(array_map('intval', (array) ($input['ids'] ?? [])), static fn (int $v): bool => $v > 0));
        if (empty($ids)) jsonError('Select at least one plant to delete.', 400);
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("DELETE FROM plants WHERE id IN ($placeholders)");
        $stmt->execute($ids);
        $count = $stmt->rowCount();
        logAdminActivity($pdo, $adminEmail, 'bulk_delete_plants', 'plants', implode(',', $ids), "Deleted $count plants");
        jsonSuccess(null, "Removed $count plant(s) from the collection.");
    }

    // --- CATEGORY CRUD ---
    if ($action === 'create_category' || $action === 'update_category') {
        $d = $input['data'] ?? $input;
        $label = trim((string) ($d['label'] ?? ''));
        $slug = slugify((string) ($d['slug'] ?? $label));
        $description = trim((string) ($d['description'] ?? ''));
        $image = trim((string) ($d['image'] ?? '/images/gallery-vines.webp'));
        $visible = filter_var($d['visible'] ?? true, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';
        $metaTitle = trim((string) ($d['metaTitle'] ?? '')) ?: null;
        $metaDesc = trim((string) ($d['metaDescription'] ?? '')) ?: null;
        $sortOrder = (int) ($d['sortOrder'] ?? 0);

        if ($label === '' || $slug === '') {
            jsonError('Category label and slug are required.', 422);
        }

        if ($action === 'create_category') {
            $stmt = $pdo->prepare(
                'INSERT INTO plant_categories (slug, label, description, image, visible, meta_title, meta_description, sort_order)
                 VALUES (:slug, :label, :description, :image, :visible::boolean, :meta_title, :meta_description, :sort_order)
                 RETURNING *'
            );
            $stmt->execute([
                ':slug' => $slug,
                ':label' => $label,
                ':description' => $description,
                ':image' => $image,
                ':visible' => $visible,
                ':meta_title' => $metaTitle,
                ':meta_description' => $metaDesc,
                ':sort_order' => $sortOrder,
            ]);
            $row = $stmt->fetch();
            logAdminActivity($pdo, $adminEmail, 'create_category', 'plant_categories', (string) $row['id'], "Created category '$label'");
            jsonSuccess($row, "Added category '$label'.", [], 201);
        } else {
            $id = (int) ($d['id'] ?? $input['id'] ?? 0);
            if ($id <= 0) jsonError('Category ID is required.', 400);

            $prevStmt = $pdo->prepare('SELECT slug FROM plant_categories WHERE id = :id LIMIT 1');
            $prevStmt->execute([':id' => $id]);
            $oldSlug = $prevStmt->fetchColumn();
            if ($oldSlug === false) jsonError('Category not found.', 404);

            $pdo->beginTransaction();
            $stmt = $pdo->prepare(
                'UPDATE plant_categories
                 SET slug = :slug, label = :label, description = :description, image = :image,
                     visible = :visible::boolean, meta_title = :meta_title, meta_description = :meta_description,
                     sort_order = :sort_order
                 WHERE id = :id RETURNING *'
            );
            $stmt->execute([
                ':slug' => $slug,
                ':label' => $label,
                ':description' => $description,
                ':image' => $image,
                ':visible' => $visible,
                ':meta_title' => $metaTitle,
                ':meta_description' => $metaDesc,
                ':sort_order' => $sortOrder,
                ':id' => $id,
            ]);
            $row = $stmt->fetch();

            // Cascade category slug/label updates to linked plants to protect referential integrity
            $updPlants = $pdo->prepare('UPDATE plants SET category = :new_slug, category_label = :new_label WHERE category = :old_slug');
            $updPlants->execute([':new_slug' => $slug, ':new_label' => $label, ':old_slug' => $oldSlug]);
            $pdo->commit();

            logAdminActivity($pdo, $adminEmail, 'update_category', 'plant_categories', (string) $id, "Updated category '$label'");
            jsonSuccess($row, "Updated category '$label'.");
        }
    }

    if ($action === 'delete_category') {
        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0) jsonError('Category ID is required.', 400);
        $catStmt = $pdo->prepare('SELECT slug, label FROM plant_categories WHERE id = :id LIMIT 1');
        $catStmt->execute([':id' => $id]);
        $cat = $catStmt->fetch();
        if (!$cat) jsonError('Category not found.', 404);

        $countStmt = $pdo->prepare('SELECT COUNT(*) FROM plants WHERE category = :slug');
        $countStmt->execute([':slug' => $cat['slug']]);
        $linkedCount = (int) $countStmt->fetchColumn();
        if ($linkedCount > 0) {
            jsonError("Cannot delete '{$cat['label']}' because $linkedCount plant(s) belong to it. Reassign those plants first.", 409);
        }

        $del = $pdo->prepare('DELETE FROM plant_categories WHERE id = :id');
        $del->execute([':id' => $id]);
        logAdminActivity($pdo, $adminEmail, 'delete_category', 'plant_categories', (string) $id, "Deleted category '{$cat['label']}'");
        jsonSuccess(null, "Deleted category '{$cat['label']}'.");
    }

    // --- GALLERY CRUD ---
    if ($action === 'create_gallery' || $action === 'update_gallery') {
        $d = $input['data'] ?? $input;
        $src = trim((string) ($d['src'] ?? ''));
        $caption = trim((string) ($d['caption'] ?? ''));
        $location = trim((string) ($d['location'] ?? 'The studio'));
        $alt = trim((string) ($d['alt'] ?? $caption));
        $credit = trim((string) ($d['credit'] ?? 'Verdant Atelier'));
        $ratio = trim((string) ($d['ratio'] ?? 'landscape'));
        $category = trim((string) ($d['category'] ?? 'interiors'));
        $visible = filter_var($d['visible'] ?? true, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';
        $sortOrder = (int) ($d['sortOrder'] ?? 0);

        if ($src === '' || $caption === '') jsonError('Image path and caption are required.', 422);
        if (!in_array($ratio, ['landscape', 'portrait', 'square'], true)) jsonError('Ratio must be landscape, portrait, or square.', 422);

        $params = [
            ':src' => $src,
            ':alt' => $alt,
            ':caption' => $caption,
            ':location' => $location,
            ':credit' => $credit,
            ':ratio' => $ratio,
            ':category' => $category,
            ':visible' => $visible,
            ':sort_order' => $sortOrder,
        ];

        if ($action === 'create_gallery') {
            $stmt = $pdo->prepare(
                'INSERT INTO gallery_photos (src, alt, caption, location, credit, ratio, category, visible, sort_order)
                 VALUES (:src, :alt, :caption, :location, :credit, :ratio, :category, :visible::boolean, :sort_order)
                 RETURNING *'
            );
            $stmt->execute($params);
            $row = $stmt->fetch();
            logAdminActivity($pdo, $adminEmail, 'create_gallery', 'gallery_photos', (string) $row['id'], "Added frame '$caption'");
            jsonSuccess($row, "Added '$caption' to the gallery.", [], 201);
        } else {
            $id = (int) ($d['id'] ?? $input['id'] ?? 0);
            if ($id <= 0) jsonError('Gallery photo ID is required.', 400);
            $params[':id'] = $id;
            $stmt = $pdo->prepare(
                'UPDATE gallery_photos
                 SET src = :src, alt = :alt, caption = :caption, location = :location,
                     credit = :credit, ratio = :ratio, category = :category, visible = :visible::boolean, sort_order = :sort_order
                 WHERE id = :id
                 RETURNING *'
            );
            $stmt->execute($params);
            $row = $stmt->fetch();
            if (!$row) jsonError('Gallery photograph not found.', 404);
            logAdminActivity($pdo, $adminEmail, 'update_gallery', 'gallery_photos', (string) $id, "Updated frame '$caption'");
            jsonSuccess($row, "Updated '$caption'.");
        }
    }

    if ($action === 'delete_gallery') {
        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0) jsonError('Gallery photo ID is required.', 400);
        $stmt = $pdo->prepare('DELETE FROM gallery_photos WHERE id = :id RETURNING caption');
        $stmt->execute([':id' => $id]);
        $caption = $stmt->fetchColumn();
        if ($caption === false) jsonError('Gallery photograph not found.', 404);
        logAdminActivity($pdo, $adminEmail, 'delete_gallery', 'gallery_photos', (string) $id, "Deleted frame '$caption'");
        jsonSuccess(null, "Deleted '$caption'.");
    }

    // --- SERVICES CRUD ---
    if ($action === 'create_service' || $action === 'update_service') {
        $d = $input['data'] ?? $input;
        $number = trim((string) ($d['number'] ?? ''));
        $title = trim((string) ($d['title'] ?? ''));
        $strapline = trim((string) ($d['strapline'] ?? ''));
        $description = trim((string) ($d['description'] ?? ''));
        $image = trim((string) ($d['image'] ?? '/images/service-consult.webp'));
        $alt = trim((string) ($d['alt'] ?? $title));
        $visible = filter_var($d['visible'] ?? true, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';
        $metaTitle = trim((string) ($d['metaTitle'] ?? '')) ?: null;
        $metaDesc = trim((string) ($d['metaDescription'] ?? '')) ?: null;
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
            ':visible' => $visible,
            ':meta_title' => $metaTitle,
            ':meta_description' => $metaDesc,
            ':sort_order' => $sortOrder,
        ];

        if ($action === 'create_service') {
            $stmt = $pdo->prepare(
                'INSERT INTO services (number, title, strapline, description, image, alt, points, visible, meta_title, meta_description, sort_order)
                 VALUES (:number, :title, :strapline, :description, :image, :alt, :points::jsonb, :visible::boolean, :meta_title, :meta_description, :sort_order)
                 RETURNING *'
            );
            $stmt->execute($params);
            $row = $stmt->fetch();
            logAdminActivity($pdo, $adminEmail, 'create_service', 'services', (string) $row['id'], "Added service '$title'");
            jsonSuccess($row, "Added service '$title'.", [], 201);
        } else {
            $id = (int) ($d['id'] ?? $input['id'] ?? 0);
            if ($id <= 0) jsonError('Service ID is required.', 400);
            $params[':id'] = $id;
            $stmt = $pdo->prepare(
                'UPDATE services
                 SET number = :number, title = :title, strapline = :strapline, description = :description,
                     image = :image, alt = :alt, points = :points::jsonb, visible = :visible::boolean,
                     meta_title = :meta_title, meta_description = :meta_description, sort_order = :sort_order
                 WHERE id = :id
                 RETURNING *'
            );
            $stmt->execute($params);
            $row = $stmt->fetch();
            if (!$row) jsonError('Service not found.', 404);
            logAdminActivity($pdo, $adminEmail, 'update_service', 'services', (string) $id, "Updated service '$title'");
            jsonSuccess($row, "Updated service '$title'.");
        }
    }

    if ($action === 'delete_service') {
        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0) jsonError('Service ID is required.', 400);
        $stmt = $pdo->prepare('DELETE FROM services WHERE id = :id RETURNING title');
        $stmt->execute([':id' => $id]);
        $title = $stmt->fetchColumn();
        if ($title === false) jsonError('Service not found.', 404);
        logAdminActivity($pdo, $adminEmail, 'delete_service', 'services', (string) $id, "Deleted service '$title'");
        jsonSuccess(null, "Deleted service '$title'.");
    }

    // --- FAQ CRUD ---
    if ($action === 'create_faq' || $action === 'update_faq') {
        $d = $input['data'] ?? $input;
        $question = trim((string) ($d['question'] ?? ''));
        $answer = trim((string) ($d['answer'] ?? ''));
        $category = trim((string) ($d['category'] ?? 'care'));
        $visible = filter_var($d['visible'] ?? true, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';
        $sortOrder = (int) ($d['sortOrder'] ?? 0);

        if ($question === '' || $answer === '') jsonError('Question and answer are required.', 422);

        if ($action === 'create_faq') {
            $stmt = $pdo->prepare(
                'INSERT INTO faqs (question, answer, category, visible, sort_order)
                 VALUES (:q, :a, :cat, :visible::boolean, :sort_order) RETURNING *'
            );
            $stmt->execute([':q' => $question, ':a' => $answer, ':cat' => $category, ':visible' => $visible, ':sort_order' => $sortOrder]);
            $row = $stmt->fetch();
            logAdminActivity($pdo, $adminEmail, 'create_faq', 'faqs', (string) $row['id'], "Added FAQ '$question'");
            jsonSuccess($row, 'FAQ created.', [], 201);
        } else {
            $id = (int) ($d['id'] ?? $input['id'] ?? 0);
            if ($id <= 0) jsonError('FAQ ID is required.', 400);
            $stmt = $pdo->prepare(
                'UPDATE faqs SET question = :q, answer = :a, category = :cat, visible = :visible::boolean, sort_order = :sort_order
                 WHERE id = :id RETURNING *'
            );
            $stmt->execute([':q' => $question, ':a' => $answer, ':cat' => $category, ':visible' => $visible, ':sort_order' => $sortOrder, ':id' => $id]);
            $row = $stmt->fetch();
            if (!$row) jsonError('FAQ not found.', 404);
            logAdminActivity($pdo, $adminEmail, 'update_faq', 'faqs', (string) $id, "Updated FAQ #$id");
            jsonSuccess($row, 'FAQ updated.');
        }
    }

    if ($action === 'delete_faq') {
        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0) jsonError('FAQ ID is required.', 400);
        $stmt = $pdo->prepare('DELETE FROM faqs WHERE id = :id RETURNING question');
        $stmt->execute([':id' => $id]);
        if ($stmt->fetchColumn() === false) jsonError('FAQ not found.', 404);
        logAdminActivity($pdo, $adminEmail, 'delete_faq', 'faqs', (string) $id, "Deleted FAQ #$id");
        jsonSuccess(null, 'FAQ deleted.');
    }

    // --- BLOG CRUD ---
    if ($action === 'create_blog' || $action === 'update_blog') {
        $d = $input['data'] ?? $input;
        $title = trim((string) ($d['title'] ?? ''));
        $slug = slugify((string) ($d['slug'] ?? $title));
        $author = trim((string) ($d['author'] ?? 'Verdant Studio')) ?: 'Verdant Studio';
        $category = trim((string) ($d['category'] ?? 'Plant Care'));
        $excerpt = trim((string) ($d['excerpt'] ?? ''));
        $featuredImage = trim((string) ($d['featuredImage'] ?? '/images/gallery-greenhouse.webp'));
        $alt = trim((string) ($d['alt'] ?? $title));
        $published = filter_var($d['published'] ?? true, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';
        $metaTitle = trim((string) ($d['metaTitle'] ?? '')) ?: null;
        $metaDesc = trim((string) ($d['metaDescription'] ?? '')) ?: null;
        $content = $d['content'] ?? [];
        if (is_string($content)) {
            $content = array_values(array_filter(array_map('trim', preg_split('/\R{2,}|\R/', $content) ?: [])));
        }

        if ($title === '' || $slug === '' || $excerpt === '') jsonError('Title, slug, and excerpt are required.', 422);

        $params = [
            ':slug' => $slug,
            ':title' => $title,
            ':author' => $author,
            ':category' => $category,
            ':excerpt' => $excerpt,
            ':content' => json_encode(array_values($content), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':featured_image' => $featuredImage,
            ':alt' => $alt,
            ':published' => $published,
            ':meta_title' => $metaTitle,
            ':meta_description' => $metaDesc,
        ];

        if ($action === 'create_blog') {
            $stmt = $pdo->prepare(
                'INSERT INTO blog_posts (slug, title, author, category, excerpt, content, featured_image, alt, published, meta_title, meta_description)
                 VALUES (:slug, :title, :author, :category, :excerpt, :content::jsonb, :featured_image, :alt, :published::boolean, :meta_title, :meta_description)
                 RETURNING *'
            );
            $stmt->execute($params);
            $row = $stmt->fetch();
            logAdminActivity($pdo, $adminEmail, 'create_blog', 'blog_posts', (string) $row['id'], "Published journal post '$title'");
            jsonSuccess($row, "Added article '$title'.", [], 201);
        } else {
            $id = (int) ($d['id'] ?? $input['id'] ?? 0);
            if ($id <= 0) jsonError('Article ID is required.', 400);
            $params[':id'] = $id;
            $stmt = $pdo->prepare(
                'UPDATE blog_posts
                 SET slug = :slug, title = :title, author = :author, category = :category, excerpt = :excerpt,
                     content = :content::jsonb, featured_image = :featured_image, alt = :alt,
                     published = :published::boolean, meta_title = :meta_title, meta_description = :meta_description
                 WHERE id = :id RETURNING *'
            );
            $stmt->execute($params);
            $row = $stmt->fetch();
            if (!$row) jsonError('Article not found.', 404);
            logAdminActivity($pdo, $adminEmail, 'update_blog', 'blog_posts', (string) $id, "Updated journal post '$title'");
            jsonSuccess($row, "Updated article '$title'.");
        }
    }

    if ($action === 'delete_blog') {
        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0) jsonError('Article ID is required.', 400);
        $stmt = $pdo->prepare('DELETE FROM blog_posts WHERE id = :id RETURNING title');
        $stmt->execute([':id' => $id]);
        $title = $stmt->fetchColumn();
        if ($title === false) jsonError('Article not found.', 404);
        logAdminActivity($pdo, $adminEmail, 'delete_blog', 'blog_posts', (string) $id, "Deleted journal post '$title'");
        jsonSuccess(null, "Deleted article '$title'.");
    }

    // --- TESTIMONIALS CRUD ---
    if ($action === 'create_testimonial' || $action === 'update_testimonial') {
        $d = $input['data'] ?? $input;
        $authorName = trim((string) ($d['authorName'] ?? ''));
        $roleOrContext = trim((string) ($d['roleOrContext'] ?? 'Studio Visitor')) ?: 'Studio Visitor';
        $quote = trim((string) ($d['quote'] ?? ''));
        $plantName = trim((string) ($d['plantName'] ?? '')) ?: null;
        $approved = filter_var($d['approved'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';

        if ($authorName === '' || $quote === '') jsonError('Author name and quote are required.', 422);

        if ($action === 'create_testimonial') {
            $stmt = $pdo->prepare(
                'INSERT INTO testimonials (author_name, role_or_context, quote, plant_name, approved)
                 VALUES (:author, :role, :quote, :plant, :approved::boolean) RETURNING *'
            );
            $stmt->execute([':author' => $authorName, ':role' => $roleOrContext, ':quote' => $quote, ':plant' => $plantName, ':approved' => $approved]);
            $row = $stmt->fetch();
            logAdminActivity($pdo, $adminEmail, 'create_testimonial', 'testimonials', (string) $row['id'], "Added testimonial from '$authorName'");
            jsonSuccess($row, 'Testimonial saved.', [], 201);
        } else {
            $id = (int) ($d['id'] ?? $input['id'] ?? 0);
            if ($id <= 0) jsonError('Testimonial ID is required.', 400);
            $stmt = $pdo->prepare(
                'UPDATE testimonials SET author_name = :author, role_or_context = :role, quote = :quote, plant_name = :plant, approved = :approved::boolean
                 WHERE id = :id RETURNING *'
            );
            $stmt->execute([':author' => $authorName, ':role' => $roleOrContext, ':quote' => $quote, ':plant' => $plantName, ':approved' => $approved, ':id' => $id]);
            $row = $stmt->fetch();
            if (!$row) jsonError('Testimonial not found.', 404);
            logAdminActivity($pdo, $adminEmail, 'update_testimonial', 'testimonials', (string) $id, "Updated testimonial #$id");
            jsonSuccess($row, 'Testimonial updated.');
        }
    }

    if ($action === 'delete_testimonial') {
        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0) jsonError('Testimonial ID is required.', 400);
        $stmt = $pdo->prepare('DELETE FROM testimonials WHERE id = :id RETURNING author_name');
        $stmt->execute([':id' => $id]);
        if ($stmt->fetchColumn() === false) jsonError('Testimonial not found.', 404);
        logAdminActivity($pdo, $adminEmail, 'delete_testimonial', 'testimonials', (string) $id, "Deleted testimonial #$id");
        jsonSuccess(null, 'Testimonial deleted.');
    }

    // --- INQUIRY MANAGEMENT ---
    if ($action === 'update_inquiry') {
        $id = (int) ($input['id'] ?? 0);
        $status = trim((string) ($input['status'] ?? 'new'));
        $adminNotes = (string) ($input['adminNotes'] ?? '');

        if ($id <= 0) jsonError('Enquiry ID is required.', 400);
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
        if (!$row) jsonError('Enquiry not found.', 404);
        logAdminActivity($pdo, $adminEmail, 'update_inquiry', 'contact_inquiries', (string) $id, "Marked enquiry #$id as '$status'");
        jsonSuccess($row, "Updated enquiry #$id ($status).");
    }

    if ($action === 'delete_inquiry') {
        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0) jsonError('Enquiry ID is required.', 400);
        $stmt = $pdo->prepare('DELETE FROM contact_inquiries WHERE id = :id RETURNING subject');
        $stmt->execute([':id' => $id]);
        $subject = $stmt->fetchColumn();
        if ($subject === false) jsonError('Enquiry not found.', 404);
        logAdminActivity($pdo, $adminEmail, 'delete_inquiry', 'contact_inquiries', (string) $id, "Deleted enquiry '$subject'");
        jsonSuccess(null, "Deleted enquiry #$id.");
    }

    // --- NEWSLETTER SUBSCRIBERS ---
    if ($action === 'update_subscriber') {
        $id = (int) ($input['id'] ?? 0);
        $status = trim((string) ($input['status'] ?? 'active'));
        if ($id <= 0 || !in_array($status, ['active', 'unsubscribed'], true)) {
            jsonError('Valid subscriber ID and status are required.', 422);
        }
        $stmt = $pdo->prepare('UPDATE newsletter_subscribers SET status = :status WHERE id = :id RETURNING id, email, status');
        $stmt->execute([':status' => $status, ':id' => $id]);
        $row = $stmt->fetch();
        if (!$row) jsonError('Subscriber not found.', 404);
        logAdminActivity($pdo, $adminEmail, 'update_subscriber', 'newsletter_subscribers', (string) $id, "Set subscriber status to '$status'");
        jsonSuccess($row, 'Subscriber updated.');
    }

    if ($action === 'delete_subscriber') {
        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0) jsonError('Subscriber ID is required.', 400);
        $stmt = $pdo->prepare('DELETE FROM newsletter_subscribers WHERE id = :id RETURNING email');
        $stmt->execute([':id' => $id]);
        if ($stmt->fetchColumn() === false) jsonError('Subscriber not found.', 404);
        logAdminActivity($pdo, $adminEmail, 'delete_subscriber', 'newsletter_subscribers', (string) $id, "Removed subscriber #$id");
        jsonSuccess(null, 'Subscriber removed.');
    }

    // --- HOMEPAGE CONTENT & WEBSITE SETTINGS ---
    if ($action === 'update_settings') {
        $settingsInput = $input['settings'] ?? $input['data'] ?? [];
        if (!is_array($settingsInput) || empty($settingsInput)) {
            jsonError('Settings object is required.', 422);
        }
        $stmt = $pdo->prepare(
            'INSERT INTO site_settings (setting_key, setting_value, updated_at)
             VALUES (:key, :val, NOW())
             ON CONFLICT (setting_key) DO UPDATE SET setting_value = EXCLUDED.setting_value, updated_at = NOW()'
        );
        foreach ($settingsInput as $k => $v) {
            if (!is_string($k) || !preg_match('/^[a-z0-9_]{2,80}$/', $k)) continue;
            $stmt->execute([':key' => $k, ':val' => trim((string) $v)]);
        }
        logAdminActivity($pdo, $adminEmail, 'update_settings', 'site_settings', null, 'Updated homepage content & website settings');
        jsonSuccess(null, 'Studio settings saved.');
    }

    // --- ADMIN PROFILE & USERS ---
    if ($action === 'create_admin_user') {
        $d = $input['data'] ?? $input;
        $email = strtolower(trim((string) ($d['email'] ?? '')));
        $fullName = trim((string) ($d['fullName'] ?? 'Studio Editor')) ?: 'Studio Editor';
        $role = trim((string) ($d['role'] ?? 'Studio Editor')) ?: 'Studio Editor';
        $password = (string) ($d['password'] ?? '');

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) jsonError('Valid email address is required.', 422);
        if (strlen($password) < 8) jsonError('Password must be at least 8 characters.', 422);

        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare(
            'INSERT INTO admin_users (email, full_name, role, password_hash, active)
             VALUES (:email, :full_name, :role, :hash, TRUE)
             RETURNING id, email, full_name, role, active, created_at'
        );
        $stmt->execute([':email' => $email, ':full_name' => $fullName, ':role' => $role, ':hash' => $hash]);
        $row = $stmt->fetch();
        logAdminActivity($pdo, $adminEmail, 'create_admin_user', 'admin_users', (string) $row['id'], "Added admin user '$email'");
        jsonSuccess($row, "Created admin account for $email.", [], 201);
    }

    if ($action === 'toggle_admin_user') {
        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0) jsonError('Admin user ID is required.', 400);
        $stmt = $pdo->prepare('UPDATE admin_users SET active = NOT active WHERE id = :id RETURNING id, email, active');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        if (!$row) jsonError('Admin user not found.', 404);
        logAdminActivity($pdo, $adminEmail, 'toggle_admin_user', 'admin_users', (string) $id, "Toggled admin account '{$row['email']}'");
        jsonSuccess($row, 'Admin account updated.');
    }

    if ($action === 'change_password') {
        $newPassword = (string) ($input['newPassword'] ?? '');
        if (strlen($newPassword) < 8) jsonError('New password must be at least 8 characters.', 422);
        $hash = password_hash($newPassword, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare(
            'INSERT INTO admin_users (email, full_name, role, password_hash, active)
             VALUES (:email, :name, :role, :hash, TRUE)
             ON CONFLICT (email) DO UPDATE SET password_hash = EXCLUDED.password_hash'
        );
        $stmt->execute([':email' => $adminEmail, ':name' => $adminRole, ':role' => $adminRole, ':hash' => $hash]);
        logAdminActivity($pdo, $adminEmail, 'change_password', 'admin_users', $adminEmail, 'Updated studio password hash');
        jsonSuccess(null, 'Password updated in studio admin registry.');
    }

    jsonError("Unknown admin action '$action'.", 400);
} catch (PDOException $e) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($e->getCode() === '23505') {
        jsonError('A record with that unique identifier already exists.', 409);
    }
    error_log('Admin API error: ' . $e->getMessage());
    jsonError('Database operation failed.', 500);
}
