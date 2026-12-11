<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/schema_bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    jsonError('Method not allowed. Use POST.', 405);
}

$token = extractBearerToken();
$claims = verifyAdminToken($token);
if (!$claims) {
    jsonError('Unauthorized. Admin sign-in is required to upload photographs.', 401);
}

if (empty($_FILES['image']) || !is_array($_FILES['image'])) {
    jsonError('Please choose an image file to upload.', 422);
}

$file = $_FILES['image'];
if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    jsonError('File upload failed. Please try another image.', 422);
}

$maxBytes = 5 * 1024 * 1024; // 5 MB
if (($file['size'] ?? 0) <= 0 || $file['size'] > $maxBytes) {
    jsonError('Image must be smaller than 5 MB.', 422);
}

$tmpPath = (string) ($file['tmp_name'] ?? '');
if (!is_uploaded_file($tmpPath)) {
    jsonError('Invalid uploaded file.', 422);
}

$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = (string) $finfo->file($tmpPath);
$allowedMimes = [
    'image/webp' => 'webp',
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/avif' => 'avif',
];

if (!isset($allowedMimes[$mime])) {
    jsonError('Only WebP, JPEG, PNG, and AVIF images are permitted.', 422);
}

$uploadDir = dirname(__DIR__) . '/uploads';
if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
    jsonError('Upload directory is not writable.', 500);
}

$ext = $allowedMimes[$mime];
$filename = 'verdant-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.' . $ext;
$targetPath = $uploadDir . '/' . $filename;

if (!move_uploaded_file($tmpPath, $targetPath)) {
    jsonError('Unable to save the uploaded photograph.', 500);
}

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? '';
$publicUrl = $host !== '' ? "$scheme://$host/uploads/$filename" : "/uploads/$filename";

try {
    $pdo = getDbConnection();
    ensureVerdantSchema($pdo);
    logAdminActivity($pdo, (string) $claims['sub'], 'upload_image', 'uploads', $filename, "Uploaded $filename ($mime)");
} catch (Throwable $e) {
    // Non-fatal
}

jsonSuccess([
    'filename' => $filename,
    'url' => $publicUrl,
    'path' => "/uploads/$filename",
    'mime' => $mime,
    'bytes' => (int) $file['size'],
], 'Image uploaded successfully.', [], 201);
