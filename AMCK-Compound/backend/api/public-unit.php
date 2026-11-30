<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed.']);
    exit;
}

$token = (string)($_GET['token'] ?? '');

if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
    http_response_code(404);
    echo json_encode(['error' => 'Link not found.']);
    exit;
}

try {
    $stmt = $pdo->prepare("
        SELECT unit_id, unit_number, number_of_stories, number_of_rooms,
               has_sink, has_bathroom, has_laundry_area,
               monthly_rent, status, description
        FROM units
        WHERE share_token = :t
        LIMIT 1
    ");
    $stmt->execute(['t' => $token]);
    $unit = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$unit) {
        http_response_code(404);
        echo json_encode(['error' => 'Link not found.']);
        exit;
    }

    $photoStmt = $pdo->prepare("
        SELECT token FROM unit_photos
        WHERE unit_id = :id
        ORDER BY sort_order ASC, photo_id ASC
    ");
    $photoStmt->execute(['id' => (int)$unit['unit_id']]);

    echo json_encode([
        'unit' => [
            'number' => $unit['unit_number'],
            'floors' => (int)$unit['number_of_stories'],
            'bedrooms' => (int)$unit['number_of_rooms'],
            'bathrooms' => (int)$unit['has_bathroom'],
            'hasSink' => (bool)$unit['has_sink'],
            'hasLaundryArea' => (bool)$unit['has_laundry_area'],
            'rent' => (float)$unit['monthly_rent'],
            'status' => $unit['status'],
            'notes' => $unit['description'] ?? ''
        ],
        'photos' => $photoStmt->fetchAll(PDO::FETCH_COLUMN)
    ]);
} catch (Throwable $e) {
    error_log('Public unit API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Unable to load this unit.']);
}