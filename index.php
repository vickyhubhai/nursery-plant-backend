<?php

declare(strict_types=1);

require_once __DIR__ . '/config/cors.php';

jsonSuccess([
    'service' => 'Verdant — Botanical Atelier PHP 8+ API',
    'endpoints' => [
        '/products.php',
        '/gallery.php',
        '/services.php',
        '/contact.php',
        '/admin.php',
        '/db.php',
        '/api/products.php',
        '/api/gallery.php',
        '/api/services.php',
        '/api/contact.php',
        '/api/admin.php',
        '/api/db.php',
    ],
], 'Verdant API is running.');
