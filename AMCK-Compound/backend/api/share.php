<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
requireAuth();

header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed.']);
    exit;
}

try {
    $data = readJsonInput();

    $stmt = $pdo->prepare("SELECT share_token FROM units WHERE unit_id = :id");
    $stmt->execute(['id' => (int)($data['unitId'] ?? 0)]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        http_response_code(404);
        echo json_encode(['error' => 'Unit not found.']);
        exit;
    }

    $token = $row['share_token'];

    if (!$token) {
        $token = bin2hex(random_bytes(16));
        $update = $pdo->prepare("UPDATE units SET share_token = :t WHERE unit_id = :id");
        $update->execute(['t' => $token, 'id' => (int)$data['unitId']]);
    }

    echo json_encode(['token' => $token]);
} catch (Throwable $e) {
    error_log('Share API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Unable to create the share link.']);
}