<?php

declare(strict_types=1);

/**
 * Loads environment variables from backend/.env if present,
 * without overwriting already-set process environment variables.
 */
function loadEnvFile(string $path): void
{
    if (!is_file($path) || !is_readable($path)) {
        return;
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return;
    }

    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            continue;
        }

        $separatorPos = strpos($trimmed, '=');
        if ($separatorPos === false) {
            continue;
        }

        $name = trim(substr($trimmed, 0, $separatorPos));
        $value = trim(substr($trimmed, $separatorPos + 1));

        if ($name === '') {
            continue;
        }

        if (
            (str_starts_with($value, '"') && str_ends_with($value, '"')) ||
            (str_starts_with($value, "'") && str_ends_with($value, "'"))
        ) {
            $value = substr($value, 1, -1);
        }

        if (getenv($name) === false && !array_key_exists($name, $_ENV)) {
            putenv("$name=$value");
            $_ENV[$name] = $value;
        }
    }
}

/**
 * Reads an environment variable cleanly across getenv() and $_ENV.
 */
function envVar(string $key, string $default = ''): string
{
    $val = getenv($key);
    if ($val !== false && $val !== '') {
        return (string) $val;
    }
    if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
        return (string) $_ENV[$key];
    }
    return $default;
}

/**
 * Applies strict origin-checked CORS headers and security headers to every response.
 */
function applyCors(): void
{
    loadEnvFile(dirname(__DIR__) . '/.env');

    $defaultOrigins = [
        'https://nursery-plant.netlify.app',
        'http://localhost:3000',
        'http://127.0.0.1:3000',
        'http://localhost:4173',
        'http://127.0.0.1:4173',
        'http://localhost:5173',
        'http://127.0.0.1:5173',
    ];

    $rawOrigins = envVar('CORS_ALLOWED_ORIGIN', '');
    $configuredOrigins = $rawOrigins !== ''
        ? array_values(array_filter(array_map('trim', explode(',', $rawOrigins)), static fn (string $o): bool => $o !== '' && $o !== '*'))
        : [];

    $allowedOrigins = array_values(array_unique(array_merge($defaultOrigins, $configuredOrigins)));
    $requestOrigin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));

    if ($requestOrigin !== '' && in_array($requestOrigin, $allowedOrigins, true)) {
        header("Access-Control-Allow-Origin: $requestOrigin");
    }
    header('Vary: Origin');
    header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Accept, Authorization, X-Requested-With, X-Db-Pass');
    header('Access-Control-Max-Age: 86400');

    // Security headers
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Content-Type: application/json; charset=utf-8');

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
        if ($requestOrigin !== '' && !in_array($requestOrigin, $allowedOrigins, true)) {
            http_response_code(403);
            exit;
        }
        http_response_code(204);
        exit;
    }
}

/**
 * Emits a raw JSON payload and terminates execution.
 */
function jsonResponse(array $payload, int $statusCode = 200): never
{
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Emits a standardized success JSON envelope.
 */
function jsonSuccess(mixed $data = null, string $message = 'Request successful', array $extra = [], int $statusCode = 200): never
{
    $payload = array_merge([
        'success' => true,
        'message' => $message,
        'data' => $data,
    ], $extra);

    jsonResponse($payload, $statusCode);
}

/**
 * Emits a standardized error JSON envelope (preserves `error` key for compatibility).
 */
function jsonError(string $message, int $statusCode = 400, array $extra = []): never
{
    $payload = array_merge([
        'success' => false,
        'message' => $message,
        'error' => $message,
    ], $extra);

    jsonResponse($payload, $statusCode);
}

applyCors();
