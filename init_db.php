<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo 'This setup script can only be run from the command line.';
    exit(1);
}

require_once __DIR__ . '/config/cors.php';
require_once __DIR__ . '/config/database.php';

$schemaPath = __DIR__ . '/schema.sql';
if (!is_file($schemaPath) || !is_readable($schemaPath)) {
    fwrite(STDERR, "Could not read schema.sql at $schemaPath\n");
    exit(1);
}

$sql = file_get_contents($schemaPath);
if ($sql === false || trim($sql) === '') {
    fwrite(STDERR, "schema.sql is empty.\n");
    exit(1);
}

try {
    $pdo = getDbConnection();
    $pdo->exec($sql);

    $plantCount = (int) $pdo->query('SELECT COUNT(*) FROM plants')->fetchColumn();
    $galleryCount = (int) $pdo->query('SELECT COUNT(*) FROM gallery_photos')->fetchColumn();

    fwrite(STDOUT, "Database initialized successfully.\n");
    fwrite(STDOUT, "Plants seeded: $plantCount\n");
    fwrite(STDOUT, "Gallery photos seeded: $galleryCount\n");
} catch (Throwable $e) {
    fwrite(STDERR, 'Schema initialization failed: ' . $e->getMessage() . "\n");
    exit(1);
}
