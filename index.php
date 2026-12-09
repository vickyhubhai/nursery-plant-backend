<?php

declare(strict_types=1);

require_once __DIR__ . '/config/cors.php';

jsonResponse([
    'status' => 'ok',
    'service' => 'Verdant — Botanical Atelier PHP 8+ API',
    'endpoints' => [
        '/api/products.php',
        '/api/gallery.php',
        '/api/contact.php',
        '/api/db.php',
        '/api/admin.php',
    ],
]);
