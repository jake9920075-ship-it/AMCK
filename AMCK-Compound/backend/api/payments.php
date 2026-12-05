<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/mailer.php';

requireAuth();

header('Content-Type: application/json; charset=utf-8');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

/* Only administrators can add, edit, or remove tenants. */
if ($method !== 'GET') {
    requireAdmin();
}

function paymentRespond(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data);
    exit;
}

function getMonthlyDueDate(
    int $dueDay,
    DateTimeImmutable $date
): string {
    $dueDay = max(1, min(31, $dueDay));
    $day = min($dueDay, (int)$date->format('t'));

    return $date->setDate(
        (int)$date->format('Y'),
        (int)$date->format('m'),
        $day
    )->format('Y-m-d');
}

function getNextDueDate(
    int $dueDay,
    DateTimeImmutable $date
): string {
    $nextMonth = $date->modify('first day of next month');

    return getMonthlyDueDate($dueDay, $nextMonth);
}

try {

    /* GET: Retrieve payment history */
    if ($method === 'GET') {
        $unitId = (int)($_GET['unitId'] ?? 0);

        $sql = "
            SELECT
                p.payment_id AS id,
                u.unit_id,
                u.unit_number,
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
            INNER JOIN tenants t
                ON t.tenant_id = p.tenant_id
            LEFT JOIN units u
                ON u.unit_id = t.unit_id
        ";

        if ($unitId > 0) {
            $sql .= " WHERE u.unit_id = :unit_id";
        }

        $sql .= "
            ORDER BY p.payment_date DESC, p.payment_id DESC
        ";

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
                'unitId' => $p['unit_id'] !== null
                    ? (int)$p['unit_id']
                    : null,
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
                'createdAt' => $createdAt !== false
                    ? $createdAt * 1000
                    : 0
            ];
        }

        paymentRespond(['payments' => $payments]);
    }

    /* POST: Mark unit rent as paid */
    if ($method === 'POST') {
        $data = readJsonInput();

        $unitId = (int)(
            $data['unitId'] ?? $data['unit_id'] ?? 0
        );

        if ($unitId <= 0) {
            paymentRespond([
                'error' => 'A valid unit ID is required.'
            ], 400);
        }

        $pdo->beginTransaction();

        $unitStmt = $pdo->prepare("
            SELECT unit_id, unit_number, monthly_rent, status
            FROM units
            WHERE unit_id = :id
            LIMIT 1
            FOR UPDATE
        ");

        $unitStmt->execute(['id' => $unitId]);

        $unit = $unitStmt->fetch(PDO::FETCH_ASSOC);

        if (!$unit) {
            $pdo->rollBack();

            paymentRespond([
                'error' => 'Unit not found.'
            ], 404);
        }

        if (
            strcasecmp(trim((string)$unit['status']), 'Occupied') !== 0
        ) {
            $pdo->rollBack();

            paymentRespond([
                'error' => 'Only occupied units can be marked as paid.'
            ], 400);
        }

        $tenantStmt = $pdo->prepare("
            SELECT tenant_id, full_name, email, move_in_date
            FROM tenants
            WHERE unit_id = :unit_id
            ORDER BY tenant_id ASC
        ");

        $tenantStmt->execute(['unit_id' => $unitId]);

        $tenants = $tenantStmt->fetchAll(PDO::FETCH_ASSOC);

        if (!$tenants) {
            $pdo->rollBack();

            paymentRespond([
                'error' => 'No tenant is assigned to this unit. Check the tenant unit_id in the database.'
            ], 400);
        }

        $today = new DateTimeImmutable('today');
        $todayString = $today->format('Y-m-d');

        $amount = round((float)$unit['monthly_rent'], 2);

        if ($amount <= 0) {
            $pdo->rollBack();

            paymentRespond([
                'error' => 'The unit does not have a valid monthly rent.'
            ], 400);
        }

        $primaryTenant = $tenants[0];

        /* Prevent duplicate monthly rent payments */
        $duplicateStmt = $pdo->prepare("
            SELECT payment_id
            FROM payments
            WHERE tenant_id = :tenant_id
              AND payment_date BETWEEN :month_start AND :month_end
              AND payment_for = 'Monthly Rent'
              AND status = 'Paid'
            LIMIT 1
        ");

        $duplicateStmt->execute([
            'tenant_id' => $primaryTenant['tenant_id'],
            'month_start' => $today->format('Y-m-01'),
            'month_end' => $today->format('Y-m-t')
        ]);

        if ($duplicateStmt->fetch()) {
            $pdo->rollBack();

            paymentRespond([
                'error' => 'This unit already has a paid record for this month.'
            ], 409);
        }

        /* Determine the unit's monthly due day */
        $dueDay = 1;

        if (!empty($primaryTenant['move_in_date'])) {
            $moveIn = new DateTimeImmutable(
                (string)$primaryTenant['move_in_date']
            );

            $dueDay = (int)$moveIn->format('d');
        }

        $dueDate = getMonthlyDueDate($dueDay, $today);
        $nextDue = getNextDueDate($dueDay, $today);

        /* Save one full-unit rent payment */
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
            'tenant_id' => $primaryTenant['tenant_id'],
            'amount' => $amount,
            'payment_date' => $todayString,
            'payment_method' => trim(
                (string)($data['paymentMethod'] ?? 'Cash')
            ),
            'reference_number' => $data['referenceNumber'] ?? null,
            'notes' => $data['notes'] ?? null
        ]);

        $paymentId = (int)$pdo->lastInsertId();

        $pdo->commit();

        /* Send receipt to every tenant assigned to the unit */
        $emailsSent = 0;
        $emailsFailed = 0;
        $emailDetails = [];

        foreach ($tenants as $tenant) {
            $email = trim((string)($tenant['email'] ?? ''));

            if (
                $email === '' ||
                !filter_var($email, FILTER_VALIDATE_EMAIL)
            ) {
                $emailsFailed++;

                $emailDetails[] = [
                    'tenant' => $tenant['full_name'],
                    'status' => 'No valid email address'
                ];

                continue;
            }

            try {
                $sent = sendReceipt(
                    $email,
                    (string)$tenant['full_name'],
                    (string)$unit['unit_number'],
                    $amount,
                    $dueDate,
                    $nextDue
                );

                if ($sent) {
                    $emailsSent++;

                    $emailDetails[] = [
                        'tenant' => $tenant['full_name'],
                        'status' => 'Sent'
                    ];
                } else {
                    $emailsFailed++;

                    $emailDetails[] = [
                        'tenant' => $tenant['full_name'],
                        'status' => 'Failed'
                    ];
                }

            } catch (Throwable $mailError) {
                error_log(
                    'Receipt email error: ' . $mailError->getMessage()
                );

                $emailsFailed++;

                $emailDetails[] = [
                    'tenant' => $tenant['full_name'],
                    'status' => 'Failed'
                ];
            }
        }

        paymentRespond([
            'payment' => [
                'id' => $paymentId,
                'unitId' => $unitId,
                'unitNumber' => $unit['unit_number'],
                'tenants' => implode(
                    ', ',
                    array_column($tenants, 'full_name')
                ),
                'amount' => $amount,
                'dueDate' => $dueDate,
                'paidOn' => $todayString,
                'paymentDate' => $todayString,
                'paymentFor' => 'Monthly Rent',
                'status' => 'Paid',
                'createdAt' => (int)(microtime(true) * 1000)
            ],
            'nextDueDate' => $nextDue,
            'emailsSent' => $emailsSent,
            'emailsFailed' => $emailsFailed,
            'emailDetails' => $emailDetails,
            'message' => 'Payment recorded successfully.'
        ], 201);
    }

    paymentRespond([
        'error' => 'Method not allowed.'
    ], 405);

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        'Payments API error: ' . $e->getMessage()
    );

    paymentRespond([
        'error' => 'Unable to process the payment request.'
    ], 500);
}
