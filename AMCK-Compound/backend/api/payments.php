<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/mailer.php';

requireAuth();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$today = (new DateTimeImmutable('today'))->format('Y-m-d');

function addOneMonth(string $isoDate, int $dueDay): string {
    $dueDay = max(1, min(31, $dueDay));
    $dt = new DateTimeImmutable(substr($isoDate, 0, 10));
    $nextMonth = $dt->modify('first day of next month');

    return $nextMonth->setDate(
        (int)$nextMonth->format('Y'),
        (int)$nextMonth->format('m'),
        min($dueDay, (int)$nextMonth->format('t'))
    )->format('Y-m-d');
}

function formatPayment(array $p): array {
    return [
        'id' => $p['id'],
        'unitId' => $p['unit_id'],
        'unitNumber' => $p['unit_number'],
        'tenants' => $p['tenants'],
        'amount' => (float)$p['amount'],
        'dueDate' => $p['due_date'],
        'paidOn' => $p['paid_on'],
        'createdAt' => (int)$p['created_at']
    ];
}

if ($method === 'GET') {

    $unitId = $_GET['unitId'] ?? null;

    if ($unitId) {
        $stmt = $pdo->prepare("
            SELECT id, unit_id, unit_number, tenants, amount,
                   due_date, paid_on, created_at
            FROM payments
            WHERE unit_id = :unit_id
            ORDER BY paid_on DESC, created_at DESC
        ");

        $stmt->execute(['unit_id' => $unitId]);

    } else {
        $stmt = $pdo->query("
            SELECT id, unit_id, unit_number, tenants, amount,
                   due_date, paid_on, created_at
            FROM payments
            ORDER BY paid_on DESC, created_at DESC
        ");
    }

    $rows = [];

    foreach ($stmt->fetchAll() as $p) {
        $rows[] = formatPayment($p);
    }

    echo json_encode(['payments' => $rows]);
    exit;
}

if ($method === 'POST') {

    $data = readJsonInput();
    $unitId = trim((string)($data['unitId'] ?? ''));

    if ($unitId === '') {
        http_response_code(400);
        echo json_encode(['error' => 'Unit ID is required.']);
        exit;
    }

    $unitStmt = $pdo->prepare("
        SELECT * FROM units WHERE id = :id
    ");

    $unitStmt->execute(['id' => $unitId]);
    $unit = $unitStmt->fetch();

    if (
        !$unit ||
        $unit['occupancy'] !== 'occupied' ||
        empty($unit['due_date'])
    ) {
        http_response_code(400);
        echo json_encode([
            'error' => 'Only occupied units can be marked as paid.'
        ]);
        exit;
    }

    $tStmt = $pdo->prepare("
        SELECT name
        FROM tenants
        WHERE unit_id = :unit_id
        ORDER BY name ASC
    ");

    $tStmt->execute(['unit_id' => $unitId]);

    $tenantNames = array_map(
        static fn(array $r): string => $r['name'],
        $tStmt->fetchAll()
    );

    $nextDue = addOneMonth(
        (string)$unit['due_date'],
        (int)$unit['due_day']
    );

    $paymentId = 'p' . bin2hex(random_bytes(6));
    $createdAt = (int)(microtime(true) * 1000);
    $amount = round((float)$unit['rent'], 2);
    $tenantsJoined = implode(', ', $tenantNames);

    // Record payment first.
    $pdo->beginTransaction();

    try {

        $ins = $pdo->prepare("
            INSERT INTO payments
            (id, unit_id, unit_number, tenants, amount,
             due_date, paid_on, created_at)
            VALUES
            (:id, :unit_id, :unit_number, :tenants, :amount,
             :due_date, :paid_on, :created_at)
        ");

        $ins->execute([
            'id' => $paymentId,
            'unit_id' => $unitId,
            'unit_number' => $unit['number'],
            'tenants' => $tenantsJoined,
            'amount' => $amount,
            'due_date' => $unit['due_date'],
            'paid_on' => $today,
            'created_at' => $createdAt
        ]);

        $upd = $pdo->prepare("
            UPDATE units
            SET due_date = :due_date,
                last_paid_on = :last_paid_on
            WHERE id = :id
        ");

        $upd->execute([
            'due_date' => $nextDue,
            'last_paid_on' => $today,
            'id' => $unitId
        ]);

        $pdo->commit();

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log('Payment recording error: ' . $e->getMessage());

        http_response_code(500);

        echo json_encode([
            'error' => 'Failed to record payment.'
        ]);

        exit;
    }

    // Send receipts AFTER successful payment recording.
    $emailsSent = 0;
    $emailsFailed = 0;

    try {

        $mailStmt = $pdo->prepare("
            SELECT name, email
            FROM tenants
            WHERE unit_id = :unit_id
        ");

        $mailStmt->execute(['unit_id' => $unitId]);

        foreach ($mailStmt->fetchAll() as $tenant) {

            $email = trim((string)($tenant['email'] ?? ''));

            if (
                $email !== '' &&
                filter_var($email, FILTER_VALIDATE_EMAIL) &&
                sendReceipt(
                    $email,
                    (string)$tenant['name'],
                    (string)$unit['number'],
                    $amount,
                    (string)$unit['due_date'],
                    $nextDue
                )
            ) {
                $emailsSent++;
            } else {
                $emailsFailed++;
            }
        }

    } catch (Throwable $e) {

        error_log('Receipt email error: ' . $e->getMessage());
        $emailsFailed++;
    }

    http_response_code(201);

    echo json_encode([
        'payment' => [
            'id' => $paymentId,
            'unitId' => $unitId,
            'unitNumber' => $unit['number'],
            'tenants' => $tenantsJoined,
            'amount' => $amount,
            'dueDate' => $unit['due_date'],
            'paidOn' => $today,
            'createdAt' => $createdAt
        ],
        'nextDueDate' => $nextDue,
        'emailsSent' => $emailsSent,
        'emailsFailed' => $emailsFailed
    ]);

    exit;
}

http_response_code(405);

echo json_encode([
    'error' => 'Method not allowed.'
]);