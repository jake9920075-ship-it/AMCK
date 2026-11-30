<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
requireAuth();

header('Content-Type: application/json; charset=utf-8');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

function paymentRespond(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data);
    exit;
}

try {
    if ($method === 'GET') {
        $unitId = isset($_GET['unitId']) ? (int)$_GET['unitId'] : 0;

        $sql = "
            SELECT
                p.payment_id AS id,
                u.unit_id AS unit_id,
                u.unit_number AS unit_number,
                t.full_name AS tenant_name,
                p.amount,
                p.payment_date,
                p.payment_for,
                p.payment_method,
                p.status,
                p.reference_number,
                p.notes,
                p.created_at
            FROM payments p
            INNER JOIN tenants t ON t.tenant_id = p.tenant_id
            LEFT JOIN units u ON u.unit_id = t.unit_id
        ";

        if ($unitId > 0) {
            $sql .= " WHERE u.unit_id = :unit_id";
        }

        $sql .= " ORDER BY p.payment_date DESC, p.payment_id DESC";

        $stmt = $pdo->prepare($sql);

        if ($unitId > 0) {
            $stmt->execute(['unit_id' => $unitId]);
        } else {
            $stmt->execute();
        }

        $payments = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $createdAt = strtotime((string)$p['created_at']);

            $payments[] = [
                'id' => (int)$p['id'],
                'unitId' => $p['unit_id'] !== null ? (int)$p['unit_id'] : null,
                'unitNumber' => $p['unit_number'] ?? '',
                'tenants' => $p['tenant_name'],
                'amount' => (float)$p['amount'],
                'dueDate' => $p['payment_date'],
                'paidOn' => $p['payment_date'],
                'paymentDate' => $p['payment_date'],
                'paymentFor' => $p['payment_for'],
                'paymentMethod' => $p['payment_method'],
                'status' => $p['status'],
                'referenceNumber' => $p['reference_number'],
                'notes' => $p['notes'],
                'createdAt' => $createdAt !== false ? $createdAt * 1000 : 0
            ];
        }

        paymentRespond(['payments' => $payments]);
    }

    if ($method === 'POST') {
        $data = readJsonInput();
        $unitId = (int)($data['unitId'] ?? $data['unit_id'] ?? 0);

        if ($unitId <= 0) {
            paymentRespond(['error' => 'A valid unit ID is required.'], 400);
        }

        $unitStmt = $pdo->prepare("
            SELECT unit_id, unit_number, monthly_rent, status
            FROM units
            WHERE unit_id = :id
            LIMIT 1
        ");
        $unitStmt->execute(['id' => $unitId]);
        $unit = $unitStmt->fetch(PDO::FETCH_ASSOC);

        if (!$unit) {
            paymentRespond(['error' => 'Unit not found.'], 404);
        }

        if ($unit['status'] !== 'Occupied') {
            paymentRespond([
                'error' => 'Only occupied units can be marked as paid.'
            ], 400);
        }

        $tenantStmt = $pdo->prepare("
            SELECT tenant_id, full_name, email
            FROM tenants
            WHERE unit_id = :unit_id
              AND status = 'Active'
            ORDER BY tenant_id ASC
        ");
        $tenantStmt->execute(['unit_id' => $unitId]);
        $tenants = $tenantStmt->fetchAll(PDO::FETCH_ASSOC);

        if (!$tenants) {
            paymentRespond([
                'error' => 'No active tenant is assigned to this unit.'
            ], 400);
        }

        $today = (new DateTimeImmutable('today'))->format('Y-m-d');
        $amount = round((float)$unit['monthly_rent'], 2);

        if ($amount <= 0) {
            paymentRespond([
                'error' => 'The unit does not have a valid monthly rent.'
            ], 400);
        }

        // Use one payment record for the unit's monthly rent.
        // The payment is associated with the first active tenant.
        $tenant = $tenants[0];

        $duplicateStmt = $pdo->prepare("
            SELECT payment_id
            FROM payments
            WHERE tenant_id = :tenant_id
              AND payment_date >= :month_start
              AND payment_date <= :month_end
              AND status = 'Paid'
            LIMIT 1
        ");

        $monthStart = date('Y-m-01');
        $monthEnd = date('Y-m-t');

        $duplicateStmt->execute([
            'tenant_id' => $tenant['tenant_id'],
            'month_start' => $monthStart,
            'month_end' => $monthEnd
        ]);

        if ($duplicateStmt->fetch()) {
            paymentRespond([
                'error' => 'This unit already has a paid record for this month.'
            ], 409);
        }

        $insert = $pdo->prepare("
            INSERT INTO payments (
                tenant_id,
                amount,
                payment_date,
                payment_for,
                payment_method,
                status,
                reference_number,
                notes
            ) VALUES (
                :tenant_id,
                :amount,
                :payment_date,
                'Monthly Rent',
                :payment_method,
                'Paid',
                :reference_number,
                :notes
            )
        ");

        $insert->execute([
            'tenant_id' => $tenant['tenant_id'],
            'amount' => $amount,
            'payment_date' => $today,
            'payment_method' => trim((string)($data['paymentMethod'] ?? 'Cash')),
            'reference_number' => $data['referenceNumber'] ?? null,
            'notes' => $data['notes'] ?? null
        ]);

        $paymentId = (int)$pdo->lastInsertId();

        paymentRespond([
            'payment' => [
                'id' => $paymentId,
                'unitId' => $unitId,
                'unitNumber' => $unit['unit_number'],
                'tenants' => implode(', ', array_column($tenants, 'full_name')),
                'amount' => $amount,
                'dueDate' => $today,
                'paidOn' => $today,
                'paymentDate' => $today,
                'status' => 'Paid',
                'createdAt' => (int)(microtime(true) * 1000)
            ],
            'message' => 'Payment recorded successfully.'
        ], 201);
    }

    paymentRespond(['error' => 'Method not allowed.'], 405);

} catch (Throwable $e) {
    error_log('Payments API error: ' . $e->getMessage());
    paymentRespond(['error' => 'Unable to process the payment request.'], 500);
}