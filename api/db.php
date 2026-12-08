<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/database.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'POST') {
    jsonResponse(['error' => 'Method not allowed. Use GET or POST.'], 405);
}

// Verify password before exposing database contents or workspace inventory
$providedPassword = (string) ($_SERVER['HTTP_X_DB_PASS'] ?? '');
if ($providedPassword === '' && $method === 'POST') {
    $rawBody = file_get_contents('php://input');
    if ($rawBody !== false && trim($rawBody) !== '') {
        $decoded = json_decode($rawBody, true);
        if (is_array($decoded) && isset($decoded['password'])) {
            $providedPassword = (string) $decoded['password'];
        }
    }
}

$expectedPassword = getenv('DB_ADMIN_PASSWORD') ?: ($_ENV['DB_ADMIN_PASSWORD'] ?? 'terrorbhai');

if ($providedPassword === '' || !hash_equals($expectedPassword, $providedPassword)) {
    jsonResponse([
        'error' => 'Incorrect password. Access to the studio database is locked.',
    ], 401);
}

/**
 * Formats a byte count into a human-readable string.
 */
function formatBytes(int $bytes): string
{
    if ($bytes < 1024) {
        return $bytes . ' B';
    }

    $units = ['KB', 'MB', 'GB', 'TB'];
    $value = $bytes / 1024;
    $unitIndex = 0;

    while ($value >= 1024 && $unitIndex < count($units) - 1) {
        $value /= 1024;
        $unitIndex++;
    }

    return number_format($value, 2) . ' ' . $units[$unitIndex];
}

/**
 * Scans every application file in the workspace (excluding node_modules, .git, and .env).
 */
function collectProjectFiles(string $projectRoot): array
{
    $excludedDirs = ['node_modules', '.git'];
    $items = [];
    $folderStats = [];
    $totalBytes = 0;

    $directoryIterator = new RecursiveDirectoryIterator(
        $projectRoot,
        FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_FILEINFO
    );

    $filterIterator = new RecursiveCallbackFilterIterator(
        $directoryIterator,
        static function (SplFileInfo $current) use ($excludedDirs): bool {
            if ($current->isDir()) {
                return !in_array($current->getFilename(), $excludedDirs, true);
            }
            return true;
        }
    );

    $iterator = new RecursiveIteratorIterator($filterIterator, RecursiveIteratorIterator::LEAVES_ONLY);
    $rootNormalized = rtrim(str_replace('\\', '/', $projectRoot), '/') . '/';

    /** @var SplFileInfo $fileInfo */
    foreach ($iterator as $fileInfo) {
        if (!$fileInfo->isFile()) {
            continue;
        }

        $fullPath = str_replace('\\', '/', $fileInfo->getPathname());
        $relativePath = str_starts_with($fullPath, $rootNormalized)
            ? substr($fullPath, strlen($rootNormalized))
            : $fileInfo->getFilename();

        $basename = $fileInfo->getFilename();
        if ($basename === '.env' || str_ends_with($relativePath, '/.env')) {
            continue;
        }

        $size = (int) $fileInfo->getSize();
        $totalBytes += $size;

        $slashPos = strpos($relativePath, '/');
        $topFolder = $slashPos === false ? 'root' : substr($relativePath, 0, $slashPos);

        if (!isset($folderStats[$topFolder])) {
            $folderStats[$topFolder] = [
                'name' => $topFolder,
                'count' => 0,
                'bytes' => 0,
            ];
        }
        $folderStats[$topFolder]['count']++;
        $folderStats[$topFolder]['bytes'] += $size;

        $extension = strtolower($fileInfo->getExtension());
        $mtime = $fileInfo->getMTime();

        $items[] = [
            'path' => $relativePath,
            'name' => $basename,
            'folder' => $topFolder,
            'extension' => $extension !== '' ? $extension : 'file',
            'bytes' => $size,
            'pretty' => formatBytes($size),
            'modifiedAt' => $mtime ? gmdate('c', $mtime) : null,
        ];
    }

    usort($items, static fn (array $a, array $b): int => $b['bytes'] <=> $a['bytes'] ?: strcmp($a['path'], $b['path']));

    $folders = array_values(array_map(static fn (array $folder): array => [
        'name' => $folder['name'],
        'count' => $folder['count'],
        'bytes' => $folder['bytes'],
        'pretty' => formatBytes($folder['bytes']),
    ], $folderStats));

    usort($folders, static fn (array $a, array $b): int => $b['bytes'] <=> $a['bytes']);

    return [
        'totalCount' => count($items),
        'totalBytes' => $totalBytes,
        'totalPretty' => formatBytes($totalBytes),
        'excludedDirectories' => $excludedDirs,
        'folders' => $folders,
        'items' => $items,
    ];
}

/**
 * Normalizes a database cell value for JSON presentation.
 */
function normalizeCellValue(mixed $value): mixed
{
    if (is_bool($value)) {
        return $value ? 'true' : 'false';
    }
    if ($value === null) {
        return null;
    }
    if (is_string($value)) {
        $trimmed = trim($value);
        if (
            (str_starts_with($trimmed, '[') && str_ends_with($trimmed, ']')) ||
            (str_starts_with($trimmed, '{') && str_ends_with($trimmed, '}'))
        ) {
            $decoded = json_decode($trimmed, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return $decoded;
            }
        }
    }
    return $value;
}

/**
 * Queries PostgreSQL total database storage, per-table sizes, and available rows per table.
 */
function collectDatabaseStorage(): array
{
    try {
        $pdo = getDbConnection(true);

        $dbMeta = $pdo->query(
            'SELECT
                current_database() AS database_name,
                version() AS server_version,
                pg_database_size(current_database()) AS total_bytes,
                pg_size_pretty(pg_database_size(current_database())) AS total_pretty'
        )->fetch();

        $tableRows = $pdo->query(
            "SELECT
                schemaname AS schema_name,
                relname AS table_name,
                n_live_tup AS estimated_rows,
                pg_relation_size(relid) AS table_bytes,
                pg_size_pretty(pg_relation_size(relid)) AS table_pretty,
                pg_indexes_size(relid) AS index_bytes,
                pg_size_pretty(pg_indexes_size(relid)) AS index_pretty,
                pg_total_relation_size(relid) AS total_bytes,
                pg_size_pretty(pg_total_relation_size(relid)) AS total_pretty
             FROM pg_stat_user_tables
             WHERE schemaname = 'public'
             ORDER BY pg_total_relation_size(relid) DESC, relname ASC"
        )->fetchAll();

        // Fetch column definitions for all public tables in one round-trip
        $columnsByTable = [];
        $colRows = $pdo->query(
            "SELECT table_name, column_name
             FROM information_schema.columns
             WHERE table_schema = 'public'
             ORDER BY table_name ASC, ordinal_position ASC"
        )->fetchAll();
        foreach ($colRows as $colRow) {
            $columnsByTable[$colRow['table_name']][] = $colRow['column_name'];
        }

        $tables = [];
        $tableData = [];
        $totalRows = 0;
        $tablesTotalBytes = 0;
        $rowLimit = 100;

        foreach ($tableRows as $row) {
            $schema = $row['schema_name'];
            $table = $row['table_name'];

            $validIdentifier = preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $schema)
                && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table);

            $exactRows = (int) $row['estimated_rows'];
            $columns = $columnsByTable[$table] ?? [];
            $rows = [];

            if ($validIdentifier) {
                $qualified = sprintf('"%s"."%s"', $schema, $table);
                $exactRows = (int) $pdo->query("SELECT COUNT(*) FROM $qualified")->fetchColumn();

                $orderClause = in_array('id', $columns, true) ? ' ORDER BY "id" ASC' : '';
                $dataStmt = $pdo->query("SELECT * FROM $qualified$orderClause LIMIT $rowLimit");
                $rawRecords = $dataStmt->fetchAll();

                foreach ($rawRecords as $record) {
                    $normalized = [];
                    foreach ($record as $key => $val) {
                        $normalized[$key] = normalizeCellValue($val);
                    }
                    $rows[] = $normalized;
                }
            }

            $totalBytes = (int) $row['total_bytes'];
            $totalRows += $exactRows;
            $tablesTotalBytes += $totalBytes;

            $tables[] = [
                'schema' => $schema,
                'name' => $table,
                'rows' => $exactRows,
                'tableBytes' => (int) $row['table_bytes'],
                'tablePretty' => $row['table_pretty'],
                'indexBytes' => (int) $row['index_bytes'],
                'indexPretty' => $row['index_pretty'],
                'totalBytes' => $totalBytes,
                'totalPretty' => $row['total_pretty'],
            ];

            $tableData[] = [
                'schema' => $schema,
                'name' => $table,
                'totalRows' => $exactRows,
                'returnedRows' => count($rows),
                'columns' => $columns,
                'rows' => $rows,
            ];
        }

        return [
            'connected' => true,
            'error' => null,
            'name' => $dbMeta['database_name'] ?? 'postgres',
            'version' => $dbMeta['server_version'] ?? null,
            'totalBytes' => isset($dbMeta['total_bytes']) ? (int) $dbMeta['total_bytes'] : 0,
            'totalPretty' => $dbMeta['total_pretty'] ?? '0 bytes',
            'tablesBytes' => $tablesTotalBytes,
            'tablesPretty' => formatBytes($tablesTotalBytes),
            'tableCount' => count($tables),
            'totalRows' => $totalRows,
            'tables' => $tables,
            'tableData' => $tableData,
        ];
    } catch (PDOException $e) {
        return [
            'connected' => false,
            'error' => $e->getMessage(),
            'name' => getenv('DB_NAME') ?: 'postgres',
            'version' => null,
            'totalBytes' => 0,
            'totalPretty' => '0 B',
            'tablesBytes' => 0,
            'tablesPretty' => '0 B',
            'tableCount' => 0,
            'totalRows' => 0,
            'tables' => [],
            'tableData' => [],
        ];
    }
}

$parentRoot = dirname(__DIR__, 2);
$projectRoot = is_dir($parentRoot . '/src') ? $parentRoot : dirname(__DIR__);

jsonResponse([
    'data' => [
        'generatedAt' => gmdate('c'),
        'database' => collectDatabaseStorage(),
        'files' => collectProjectFiles($projectRoot),
    ],
]);
