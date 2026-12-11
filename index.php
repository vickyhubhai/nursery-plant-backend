<?php

declare(strict_types=1);

require_once __DIR__ . '/config/cors.php';

jsonSuccess([
    'service' => 'Verdant — Botanical Atelier PHP 8+ API',
    'endpoints' => [
        '/products.php',
        '/categories.php',
        '/gallery.php',
        '/services.php',
        '/faqs.php',
        '/blog.php',
        '/testimonials.php',
        '/newsletter.php',
        '/settings.php',
        '/contact.php',
        '/upload.php',
        '/admin.php',
        '/db.php',
        '/api/products.php',
        '/api/categories.php',
        '/api/gallery.php',
        '/api/services.php',
        '/api/faqs.php',
        '/api/blog.php',
        '/api/testimonials.php',
        '/api/newsletter.php',
        '/api/settings.php',
        '/api/contact.php',
        '/api/upload.php',
        '/api/admin.php',
        '/api/db.php',
    ],
], 'Verdant API is running.');
