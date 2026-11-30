<?php
declare(strict_types=1);

session_cache_limiter('');
require_once __DIR__ . '/../config/db.php';

$token = (string)($_GET['t'] ?? '');

if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
    http_response_code(404);
    exit;
}

$stmt = $pdo->prepare("SELECT image_data FROM unit_photos WHERE token = :t LIMIT 1");
$stmt->execute(['t' => $token]);
$data = $stmt->fetchColumn();

if ($data === false) {
    http_response_code(404);
    exit;
}

$mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($data) ?: 'image/jpeg';

header('Content-Type: ' . $mime);
header('Cache-Control: public, max-age=31536000, immutable');
header('X-Content-Type-Options: nosniff');
header('Cross-Origin-Resource-Policy: cross-site');
echo $data;