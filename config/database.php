<?php

declare(strict_types=1);

/**
 * Returns a shared PDO PostgreSQL connection instance using environment variables.
 * Supports either DATABASE_URL or discrete DB_HOST / DB_PORT / DB_NAME / DB_USER / DB_PASS / DB_SSLMODE.
 *
 * @throws PDOException when $throwOnError is true and connection fails
 */
function getDbConnection(bool $throwOnError = false): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    if (function_exists('loadEnvFile')) {
        loadEnvFile(dirname(__DIR__) . '/.env');
    }

    $readEnv = static function (string $key, string $default = ''): string {
        if (function_exists('envVar')) {
            return envVar($key, $default);
        }
        $val = getenv($key);
        return ($val !== false && $val !== '') ? (string) $val : ((string) ($_ENV[$key] ?? $default));
    };

    $databaseUrl = $readEnv('DATABASE_URL');

    if ($databaseUrl !== '') {
        $parts = parse_url($databaseUrl);
        if ($parts === false || empty($parts['host']) || empty($parts['path'])) {
            error_log('Database configuration error: invalid DATABASE_URL format.');
            if ($throwOnError) {
                throw new PDOException('Invalid database configuration.');
            }
            if (function_exists('jsonError')) {
                jsonError('Database configuration is invalid.', 500);
            }
            http_response_code(500);
            exit;
        }

        $host = $parts['host'];
        $port = isset($parts['port']) ? (string) $parts['port'] : '5432';
        $dbname = ltrim($parts['path'], '/');
        $user = isset($parts['user']) ? rawurldecode($parts['user']) : '';
        $pass = isset($parts['pass']) ? rawurldecode($parts['pass']) : '';

        $queryParams = [];
        if (!empty($parts['query'])) {
            parse_str($parts['query'], $queryParams);
        }
        $sslmode = $queryParams['sslmode'] ?? $readEnv('DB_SSLMODE', 'prefer');
    } else {
        $host = $readEnv('DB_HOST');
        $port = $readEnv('DB_PORT', '5432');
        $dbname = $readEnv('DB_NAME');
        $user = $readEnv('DB_USER');
        $pass = $readEnv('DB_PASS');
        $sslmode = $readEnv('DB_SSLMODE', 'prefer');
    }

    if ($host === '' || $dbname === '' || $user === '') {
        error_log('Database configuration error: missing required DB_HOST, DB_NAME, or DB_USER environment variables.');
        if ($throwOnError) {
            throw new PDOException('Database environment variables are not configured.');
        }
        if (function_exists('jsonError')) {
            jsonError('Database service is not configured.', 500);
        }
        http_response_code(500);
        exit;
    }

    $allowedSslModes = ['disable', 'allow', 'prefer', 'require', 'verify-ca', 'verify-full'];
    if (!in_array($sslmode, $allowedSslModes, true)) {
        $sslmode = 'prefer';
    }

    $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s;sslmode=%s', $host, $port, $dbname, $sslmode);

    try {
        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 5,
        ]);

        return $pdo;
    } catch (PDOException $e) {
        error_log('Database connection failed: ' . $e->getMessage());
        if ($throwOnError) {
            throw new PDOException('Unable to connect to the PostgreSQL database.', (int) $e->getCode());
        }
        if (function_exists('jsonError')) {
            jsonError('Unable to connect to the botanical database.', 500);
        }

        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Unable to connect to the botanical database.']);
        exit;
    }
}
