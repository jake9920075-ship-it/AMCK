<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
requireAuth();

header('Content-Type: application/json; charset=utf-8');

const MAX_PHOTOS_PER_UNIT = 8;
const MAX_PHOTO_BYTES = 2 * 1024 * 1024;

function photoRespond(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    if ($method === 'GET') {
        $stmt = $pdo->prepare("
            SELECT photo_id, token FROM unit_photos
            WHERE unit_id = :unit_id
            ORDER BY sort_order ASC, photo_id ASC
        ");
        $stmt->execute(['unit_id' => (int)($_GET['unitId'] ?? 0)]);

        $photos = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $photos[] = ['id' => (int)$row['photo_id'], 'token' => $row['token']];
        }
        photoRespond(['photos' => $photos]);
    }

    if ($method === 'POST') {
        $data = readJsonInput();
        $unitId = (int)($data['unitId'] ?? 0);
        $image = (string)($data['image'] ?? '');

        $unit = $pdo->prepare("SELECT unit_id FROM units WHERE unit_id = :id");
        $unit->execute(['id' => $unitId]);
        if (!$unit->fetch()) {
            photoRespond(['error' => 'Unit not found.'], 404);
        }

        $count = $pdo->prepare("SELECT COUNT(*) FROM unit_photos WHERE unit_id = :id");
        $count->execute(['id' => $unitId]);
        if ((int)$count->fetchColumn() >= MAX_PHOTOS_PER_UNIT) {
            photoRespond(['error' => 'A unit can have up to ' . MAX_PHOTOS_PER_UNIT . ' photos.'], 400);
        }

        if (!preg_match('#^data:image/(?:jpeg|png|webp);base64,#', substr($image, 0, 40))) {
            photoRespond(['error' => 'Upload a JPG, PNG or WebP image.'], 400);
        }

        $binary = base64_decode(substr($image, strpos($image, ',') + 1), true);
        if ($binary === false || $binary === '') {
            photoRespond(['error' => 'The image data is invalid.'], 400);
        }
        if (strlen($binary) > MAX_PHOTO_BYTES) {
            photoRespond(['error' => 'Photo is too large (max 2 MB).'], 400);
        }

        $info = @getimagesizefromstring($binary);
        if (!$info || !in_array($info['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)) {
            photoRespond(['error' => 'That file is not a valid image.'], 400);
        }

        $token = bin2hex(random_bytes(16));

        $insert = $pdo->prepare("
            INSERT INTO unit_photos (unit_id, token, image_data)
            VALUES (:unit_id, :token, :image_data)
        ");
        $insert->bindValue(':unit_id', $unitId, PDO::PARAM_INT);
        $insert->bindValue(':token', $token);
        $insert->bindValue(':image_data', $binary, PDO::PARAM_LOB);
        $insert->execute();

        photoRespond([
            'photo' => ['id' => (int)$pdo->lastInsertId(), 'token' => $token]
        ], 201);
    }

    if ($method === 'DELETE') {
        $data = readJsonInput();
        $ids = array_values(array_unique(array_filter(
            array_map('intval', (array)($data['ids'] ?? [])),
            static fn($id) => $id > 0
        )));

        if (!$ids) {
            photoRespond(['error' => 'Photo ID(s) required.'], 400);
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $delete = $pdo->prepare("DELETE FROM unit_photos WHERE photo_id IN ($placeholders)");
        $delete->execute($ids);

        photoRespond(['deleted' => $delete->rowCount()]);
    }

    photoRespond(['error' => 'Method not allowed.'], 405);
} catch (Throwable $e) {
    error_log('Unit photos API error: ' . $e->getMessage());
    photoRespond(['error' => 'Unable to process the photo request.'], 500);
}