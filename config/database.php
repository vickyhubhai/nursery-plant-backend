<?php

declare(strict_types=1);

/**
 * Returns a shared PDO PostgreSQL connection instance.
 * Supports either DATABASE_URL or discrete DB_HOST / DB_PORT / DB_NAME / DB_USER / DB_PASS vars.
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

    $databaseUrl = getenv('DATABASE_URL') ?: ($_ENV['DATABASE_URL'] ?? '');

    if ($databaseUrl !== '') {
        $parts = parse_url($databaseUrl);
        if ($parts === false || empty($parts['host'])) {
            error_log('Invalid DATABASE_URL format.');
            if (function_exists('jsonResponse')) {
                jsonResponse(['error' => 'Invalid database configuration.'], 500);
            }
            http_response_code(500);
            echo json_encode(['error' => 'Invalid database configuration.']);
            exit;
        }

        $host = $parts['host'];
        $port = isset($parts['port']) ? (string) $parts['port'] : '5432';
        $dbname = isset($parts['path']) ? ltrim($parts['path'], '/') : 'postgres';
        $user = isset($parts['user']) ? rawurldecode($parts['user']) : 'postgres';
        $pass = isset($parts['pass']) ? rawurldecode($parts['pass']) : '';

        $queryParams = [];
        if (!empty($parts['query'])) {
            parse_str($parts['query'], $queryParams);
        }
        $sslmode = $queryParams['sslmode'] ?? (getenv('DB_SSLMODE') ?: 'prefer');
    } else {
        $host = getenv('DB_HOST') ?: '127.0.0.1';
        $port = getenv('DB_PORT') ?: '5432';
        $dbname = getenv('DB_NAME') ?: 'verdant_atelier';
        $user = getenv('DB_USER') ?: 'postgres';
        $pass = getenv('DB_PASS') ?: '';
        $sslmode = getenv('DB_SSLMODE') ?: 'prefer';
    }

    $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s;sslmode=%s', $host, $port, $dbname, $sslmode);

    try {
        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        return $pdo;
    } catch (PDOException $e) {
        error_log('Database connection failed: ' . $e->getMessage());
        if ($throwOnError) {
            throw $e;
        }
        if (function_exists('jsonResponse')) {
            jsonResponse([
                'error' => 'Unable to connect to the botanical database.',
            ], 500);
        }

        http_response_code(500);
        echo json_encode(['error' => 'Unable to connect to the botanical database.']);
        exit;
    }
}
