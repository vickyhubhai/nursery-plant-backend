<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/database.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
    jsonError('Method not allowed.', 405);
}

$input = [];
if ($method !== 'GET') {
    $rawBody = file_get_contents('php://input');
    if ($rawBody !== false && trim($rawBody) !== '') {
        $decoded = json_decode($rawBody, true);
        if (!is_array($decoded)) {
            jsonError('Invalid JSON request body.', 400);
        }
        $input = $decoded;
    }
}

// Verify password strictly from environment variables before exposing or mutating database contents
$providedPassword = (string) ($_SERVER['HTTP_X_DB_PASS'] ?? ($input['password'] ?? ''));
$expectedHash = envVar('DB_ADMIN_PASSWORD_HASH');
$expectedPlain = envVar('DB_ADMIN_PASSWORD');

if ($expectedHash === '' && $expectedPlain === '') {
    error_log('DB inspector error: DB_ADMIN_PASSWORD (or DB_ADMIN_PASSWORD_HASH) is not configured.');
    jsonError('Database inspector authentication is not configured on the server.', 503);
}

$authorized = false;
if ($providedPassword !== '') {
    if ($expectedHash !== '') {
        $authorized = password_verify($providedPassword, $expectedHash);
    } elseif ($expectedPlain !== '') {
        $authorized = hash_equals($expectedPlain, $providedPassword);
    }
}

if (!$authorized) {
    jsonError('Incorrect password. Access to the studio database is locked.', 401);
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
        return $value;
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
 * Returns valid public table names mapped to their column metadata and primary key.
 */
function getPublicTableSchemas(PDO $pdo): array
{
    $colRows = $pdo->query(
        "SELECT
            c.table_name,
            c.column_name,
            c.data_type,
            c.udt_name,
            c.is_nullable,
            c.column_default
         FROM information_schema.columns c
         INNER JOIN information_schema.tables t
            ON t.table_schema = c.table_schema AND t.table_name = c.table_name
         WHERE c.table_schema = 'public' AND t.table_type = 'BASE TABLE'
         ORDER BY c.table_name ASC, c.ordinal_position ASC"
    )->fetchAll();

    $pkRows = $pdo->query(
        "SELECT
            kcu.table_name,
            kcu.column_name
         FROM information_schema.table_constraints tc
         INNER JOIN information_schema.key_column_usage kcu
            ON tc.constraint_name = kcu.constraint_name
            AND tc.table_schema = kcu.table_schema
         WHERE tc.constraint_type = 'PRIMARY KEY'
           AND tc.table_schema = 'public'
         ORDER BY kcu.ordinal_position ASC"
    )->fetchAll();

    $primaryKeys = [];
    foreach ($pkRows as $pk) {
        if (!isset($primaryKeys[$pk['table_name']])) {
            $primaryKeys[$pk['table_name']] = $pk['column_name'];
        }
    }

    $schemas = [];
    foreach ($colRows as $row) {
        $tableName = $row['table_name'];
        if (!isset($schemas[$tableName])) {
            $schemas[$tableName] = [
                'primaryKey' => $primaryKeys[$tableName] ?? 'id',
                'columns' => [],
            ];
        }
        $defaultExpr = $row['column_default'];
        $isAuto = is_string($defaultExpr) && (
            str_contains($defaultExpr, 'nextval(') ||
            str_contains(strtolower($defaultExpr), 'now()') ||
            str_contains(strtolower($defaultExpr), 'current_timestamp')
        );

        $schemas[$tableName]['columns'][$row['column_name']] = [
            'name' => $row['column_name'],
            'dataType' => $row['data_type'],
            'udtName' => $row['udt_name'],
            'nullable' => $row['is_nullable'] === 'YES',
            'hasDefault' => $defaultExpr !== null,
            'isAuto' => $isAuto,
        ];
    }

    return $schemas;
}

/**
 * Coerces a submitted value according to the PostgreSQL column metadata.
 *
 * @throws InvalidArgumentException
 */
function coerceColumnValue(mixed $value, array $meta): array
{
    $type = strtolower((string) ($meta['dataType'] ?? 'text'));
    $udt = strtolower((string) ($meta['udtName'] ?? ''));

    if ($value === null) {
        if (!$meta['nullable'] && !$meta['hasDefault']) {
            throw new InvalidArgumentException("Field '{$meta['name']}' is required.");
        }
        return [null, PDO::PARAM_NULL];
    }

    if ($type === 'boolean' || $udt === 'bool') {
        $bool = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($bool === null) {
            throw new InvalidArgumentException("Field '{$meta['name']}' must be true or false.");
        }
        return [$bool, PDO::PARAM_BOOL];
    }

    if ($type === 'jsonb' || $type === 'json' || $udt === 'jsonb' || $udt === 'json') {
        if (is_array($value) || is_object($value)) {
            $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded === false) {
                throw new InvalidArgumentException("Field '{$meta['name']}' contains invalid JSON.");
            }
            return [$encoded, PDO::PARAM_STR];
        }
        $trimmed = trim((string) $value);
        if ($trimmed === '') {
            return ['[]', PDO::PARAM_STR];
        }
        $decoded = json_decode($trimmed, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new InvalidArgumentException("Field '{$meta['name']}' must be valid JSON (e.g. [\"Tag\"]).");
        }
        return [json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PDO::PARAM_STR];
    }

    if (in_array($type, ['integer', 'bigint', 'smallint'], true)) {
        if ($value === '') {
            if ($meta['nullable']) {
                return [null, PDO::PARAM_NULL];
            }
            throw new InvalidArgumentException("Field '{$meta['name']}' must be a whole number.");
        }
        if (!is_numeric($value)) {
            throw new InvalidArgumentException("Field '{$meta['name']}' must be a whole number.");
        }
        return [(int) $value, PDO::PARAM_INT];
    }

    $str = (string) $value;
    if (trim($str) === '') {
        if ($meta['nullable']) {
            return [null, PDO::PARAM_NULL];
        }
        if (!$meta['hasDefault']) {
            throw new InvalidArgumentException("Field '{$meta['name']}' cannot be empty.");
        }
    }

    return [$str, PDO::PARAM_STR];
}

/**
 * Formats friendly PostgreSQL constraint violation messages.
 */
function formatPgError(PDOException $e): array
{
    $sqlState = $e->getCode();
    $msg = $e->getMessage();

    if ($sqlState === '23505') {
        return ['A record with that unique value already exists.', 409];
    }
    if ($sqlState === '23503') {
        return ['Referenced record does not exist (foreign key constraint).', 422];
    }
    if ($sqlState === '23502') {
        return ['A required database column cannot be null.', 422];
    }
    if ($sqlState === '23514') {
        return ['A field value violates a table check constraint (e.g. ratio must be landscape, portrait, or square).', 422];
    }
    if ($sqlState === '22P02') {
        return ['Invalid value format for one of the columns.', 422];
    }

    error_log('DB mutation error: ' . $msg);
    return ['Database operation failed.', 500];
}

/**
 * Handles create, update, and delete mutations against public PostgreSQL tables.
 */
function handleDatabaseMutation(string $action, array $input): never
{
    $table = trim((string) ($input['table'] ?? ''));
    if ($table === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table)) {
        jsonResponse(['error' => 'Valid table name is required.'], 400);
    }

    try {
        $pdo = getDbConnection(true);
        $schemas = getPublicTableSchemas($pdo);

        if (!isset($schemas[$table])) {
            jsonResponse(['error' => "Table '$table' was not found in the public schema."], 404);
        }

        $tableSchema = $schemas[$table];
        $columnsMeta = $tableSchema['columns'];
        $pkColumn = $tableSchema['primaryKey'];
        $qualified = sprintf('"public"."%s"', $table);

        if ($action === 'delete') {
            $pkValue = $input['pkValue'] ?? $input['id'] ?? null;
            if ($pkValue === null || $pkValue === '') {
                jsonResponse(['error' => 'Primary key value is required to delete a record.'], 400);
            }

            $pkMeta = $columnsMeta[$pkColumn] ?? ['name' => $pkColumn, 'dataType' => 'integer', 'udtName' => 'int4', 'nullable' => false, 'hasDefault' => false];
            [$coercedPk, $pkType] = coerceColumnValue($pkValue, $pkMeta);

            $stmt = $pdo->prepare(sprintf('DELETE FROM %s WHERE "%s" = :pk RETURNING "%s"', $qualified, $pkColumn, $pkColumn));
            $stmt->bindValue(':pk', $coercedPk, $pkType);
            $stmt->execute();
            $deleted = $stmt->fetchColumn();

            if ($deleted === false) {
                jsonResponse(['error' => 'Record not found or already deleted.'], 404);
            }

            jsonResponse([
                'message' => "Deleted record from $table.",
                'deletedId' => $deleted,
            ]);
        }

        $rowData = $input['data'] ?? null;
        if (!is_array($rowData)) {
            jsonResponse(['error' => 'Row data object is required.'], 400);
        }

        if ($action === 'create') {
            $insertCols = [];
            $placeholders = [];
            $bindings = [];

            foreach ($columnsMeta as $colName => $meta) {
                $provided = array_key_exists($colName, $rowData);
                $rawVal = $provided ? $rowData[$colName] : null;

                // Skip auto-generated columns when omitted or empty
                if ($meta['isAuto'] && (!$provided || $rawVal === '' || $rawVal === null)) {
                    continue;
                }

                if (!$provided) {
                    if (!$meta['nullable'] && !$meta['hasDefault']) {
                        jsonResponse(['error' => "Field '$colName' is required."], 422);
                    }
                    continue;
                }

                if ($rawVal === '' && $meta['hasDefault'] && !$meta['nullable']) {
                    continue;
                }

                [$coercedVal, $pdoType] = coerceColumnValue($rawVal, $meta);
                $param = ':col_' . $colName;
                $insertCols[] = '"' . $colName . '"';
                $placeholders[] = $param;
                $bindings[] = [$param, $coercedVal, $pdoType];
            }

            if (empty($insertCols)) {
                $sql = sprintf('INSERT INTO %s DEFAULT VALUES RETURNING *', $qualified);
            } else {
                $sql = sprintf(
                    'INSERT INTO %s (%s) VALUES (%s) RETURNING *',
                    $qualified,
                    implode(', ', $insertCols),
                    implode(', ', $placeholders)
                );
            }

            $stmt = $pdo->prepare($sql);
            foreach ($bindings as [$param, $val, $pdoType]) {
                $stmt->bindValue($param, $val, $pdoType);
            }
            $stmt->execute();
            $created = $stmt->fetch() ?: [];

            $normalized = [];
            foreach ($created as $k => $v) {
                $normalized[$k] = normalizeCellValue($v);
            }

            jsonResponse([
                'message' => "Added record to $table.",
                'row' => $normalized,
            ], 201);
        }

        if ($action === 'update') {
            $pkValue = $input['pkValue'] ?? $input['id'] ?? ($rowData[$pkColumn] ?? null);
            if ($pkValue === null || $pkValue === '') {
                jsonResponse(['error' => 'Primary key value is required to update a record.'], 400);
            }

            $setClauses = [];
            $bindings = [];

            foreach ($columnsMeta as $colName => $meta) {
                if ($colName === $pkColumn || !array_key_exists($colName, $rowData)) {
                    continue;
                }
                if ($colName === 'created_at') {
                    continue;
                }

                [$coercedVal, $pdoType] = coerceColumnValue($rowData[$colName], $meta);
                $param = ':col_' . $colName;
                $setClauses[] = sprintf('"%s" = %s', $colName, $param);
                $bindings[] = [$param, $coercedVal, $pdoType];
            }

            if (empty($setClauses)) {
                jsonResponse(['error' => 'No editable fields were provided to update.'], 400);
            }

            $pkMeta = $columnsMeta[$pkColumn] ?? ['name' => $pkColumn, 'dataType' => 'integer', 'udtName' => 'int4', 'nullable' => false, 'hasDefault' => false];
            [$coercedPk, $pkType] = coerceColumnValue($pkValue, $pkMeta);

            $sql = sprintf(
                'UPDATE %s SET %s WHERE "%s" = :__pk_value RETURNING *',
                $qualified,
                implode(', ', $setClauses),
                $pkColumn
            );

            $stmt = $pdo->prepare($sql);
            foreach ($bindings as [$param, $val, $pdoType]) {
                $stmt->bindValue($param, $val, $pdoType);
            }
            $stmt->bindValue(':__pk_value', $coercedPk, $pkType);
            $stmt->execute();

            $updated = $stmt->fetch();
            if (!$updated) {
                jsonResponse(['error' => 'Record not found.'], 404);
            }

            $normalized = [];
            foreach ($updated as $k => $v) {
                $normalized[$k] = normalizeCellValue($v);
            }

            jsonResponse([
                'message' => "Updated record in $table.",
                'row' => $normalized,
            ]);
        }

        jsonResponse(['error' => "Unsupported action '$action'."], 400);
    } catch (InvalidArgumentException $e) {
        jsonResponse(['error' => $e->getMessage()], 422);
    } catch (PDOException $e) {
        [$friendly, $code] = formatPgError($e);
        jsonResponse(['error' => $friendly], $code);
    }
}

$action = strtolower(trim((string) ($input['action'] ?? 'inspect')));
if ($method === 'DELETE') {
    $action = 'delete';
} elseif ($method === 'PUT' || $method === 'PATCH') {
    $action = 'update';
}

if (in_array($action, ['create', 'update', 'delete'], true)) {
    handleDatabaseMutation($action, $input);
}

/**
 * Queries PostgreSQL total database storage, per-table sizes, and rows for the active table.
 */
function collectDatabaseStorage(?string $requestedTable = null): array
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

        $tableSchemas = getPublicTableSchemas($pdo);

        // Determine which single table to load rows for (avoids N*2 remote round-trips)
        $availableNames = array_map(static fn (array $r): string => $r['table_name'], $tableRows);
        $activeTableName = null;
        if ($requestedTable !== null && in_array($requestedTable, $availableNames, true)) {
            $activeTableName = $requestedTable;
        } elseif (in_array('plants', $availableNames, true)) {
            $activeTableName = 'plants';
        } elseif (!empty($availableNames)) {
            $activeTableName = $availableNames[0];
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

            $schemaInfo = $tableSchemas[$table] ?? ['primaryKey' => 'id', 'columns' => []];
            $columnsMeta = array_values($schemaInfo['columns']);
            $columns = array_keys($schemaInfo['columns']);
            $pkColumn = $schemaInfo['primaryKey'];

            $exactRows = max(0, (int) $row['estimated_rows']);
            $rows = [];
            $isLoaded = false;

            if ($validIdentifier && $table === $activeTableName) {
                $qualified = sprintf('"%s"."%s"', $schema, $table);
                $exactRows = (int) $pdo->query("SELECT COUNT(*) FROM $qualified")->fetchColumn();

                $orderClause = in_array($pkColumn, $columns, true) ? sprintf(' ORDER BY "%s" ASC', $pkColumn) : '';
                $dataStmt = $pdo->query("SELECT * FROM $qualified$orderClause LIMIT $rowLimit");
                $rawRecords = $dataStmt->fetchAll();

                foreach ($rawRecords as $record) {
                    $normalized = [];
                    foreach ($record as $key => $val) {
                        $normalized[$key] = normalizeCellValue($val);
                    }
                    $rows[] = $normalized;
                }
                $isLoaded = true;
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
                'primaryKey' => $pkColumn,
                'totalRows' => $exactRows,
                'returnedRows' => count($rows),
                'loaded' => $isLoaded,
                'columns' => $columns,
                'columnMeta' => $columnsMeta,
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
            'activeTable' => $activeTableName,
            'tables' => $tables,
            'tableData' => $tableData,
        ];
    } catch (PDOException $e) {
        error_log('DB inspector connection error: ' . $e->getMessage());
        return [
            'connected' => false,
            'error' => 'Unable to query PostgreSQL database.',
            'name' => envVar('DB_NAME', 'postgres'),
            'version' => null,
            'totalBytes' => 0,
            'totalPretty' => '0 B',
            'tablesBytes' => 0,
            'tablesPretty' => '0 B',
            'tableCount' => 0,
            'totalRows' => 0,
            'activeTable' => null,
            'tables' => [],
            'tableData' => [],
        ];
    }
}

$requestedTable = isset($input['table']) ? trim((string) $input['table']) : (isset($_GET['table']) ? trim((string) $_GET['table']) : null);
if ($requestedTable === '') {
    $requestedTable = null;
}

$parentRoot = dirname(__DIR__, 2);
$projectRoot = is_dir($parentRoot . '/src') ? $parentRoot : dirname(__DIR__);

jsonSuccess([
    'generatedAt' => gmdate('c'),
    'database' => collectDatabaseStorage($requestedTable),
    'files' => collectProjectFiles($projectRoot),
], 'Database and workspace storage retrieved.');
