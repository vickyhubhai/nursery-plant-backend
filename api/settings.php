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

    $rows = $pdo->query('SELECT setting_key, setting_value FROM site_settings ORDER BY setting_key ASC')->fetchAll();
    $settings = [];
    foreach ($rows as $row) {
        $settings[$row['setting_key']] = $row['setting_value'];
    }

    jsonSuccess($settings, 'Studio settings retrieved.');
} catch (PDOException $e) {
    error_log('Settings API error: ' . $e->getMessage());
    jsonError('Failed to load studio settings.', 500);
}
