<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
requireAuth();

header('Content-Type: application/json; charset=utf-8');

try {
    $unitId = (int)($_GET['unitId'] ?? 0);

    $stmt = $pdo->prepare("
        SELECT full_name, phone, email, move_in_date, move_out_date, status
        FROM tenants
        WHERE unit_id = :unit_id OR moved_out_unit_id = :moved_out_unit_id
        ORDER BY move_in_date DESC, tenant_id DESC
    ");
    $stmt->execute(['unit_id' => $unitId, 'moved_out_unit_id' => $unitId]);

    $history = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $history[] = [
            'name' => $t['full_name'],
            'mobile' => $t['phone'] ?? '',
            'email' => $t['email'] ?? '',
            'moveInDate' => $t['move_in_date'],
            'moveOutDate' => $t['move_out_date'],
            'status' => $t['status']
        ];
    }

    echo json_encode(['history' => $history]);
} catch (Throwable $e) {
    error_log('Tenant history API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Unable to load tenant history.']);
}