<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/schema_bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    jsonError('Method not allowed. Use GET.', 405);
}

function formatBlogPost(array $r): array
{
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
        'metaTitle' => $r['meta_title'],
        'metaDescription' => $r['meta_description'],
        'publishedAt' => $r['published_at'],
    ];
}

try {
    $pdo = getDbConnection();
    ensureVerdantSchema($pdo);

    $slug = trim((string) ($_GET['slug'] ?? ''));
    if ($slug !== '') {
        if (!preg_match('/^[a-z0-9-]+$/i', $slug)) {
            jsonError('Invalid article slug.', 400);
        }
        $stmt = $pdo->prepare('SELECT * FROM blog_posts WHERE slug = :slug AND published = TRUE LIMIT 1');
        $stmt->execute([':slug' => $slug]);
        $row = $stmt->fetch();
        if (!$row) {
            jsonError('Article not found.', 404);
        }
        jsonSuccess(formatBlogPost($row), 'Article retrieved successfully.');
    }

    $category = trim((string) ($_GET['category'] ?? 'all'));
    $search = trim((string) ($_GET['search'] ?? $_GET['q'] ?? ''));

    $conditions = ['published = TRUE'];
    $params = [];

    if ($category !== '' && $category !== 'all') {
        $conditions[] = 'category = :category';
        $params[':category'] = $category;
    }
    if ($search !== '') {
        $conditions[] = '(title ILIKE :search OR excerpt ILIKE :search OR category ILIKE :search)';
        $params[':search'] = '%' . $search . '%';
    }

    $stmt = $pdo->prepare(
        'SELECT * FROM blog_posts WHERE ' . implode(' AND ', $conditions) . ' ORDER BY published_at DESC, id DESC'
    );
    $stmt->execute($params);
    $posts = array_map('formatBlogPost', $stmt->fetchAll());

    jsonSuccess($posts, 'Botanical journal posts retrieved.');
} catch (PDOException $e) {
    error_log('Blog API error: ' . $e->getMessage());
    jsonError('Failed to load botanical journal articles.', 500);
}
