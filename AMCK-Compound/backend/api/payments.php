<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/mailer.php';

requireAuth();

header('Content-Type: application/json; charset=utf-8');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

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
    return getMonthlyDueDate(
        $dueDay,
        $date->modify('first day of next month')
    );
}

try {

    /* GET: Payment history */
    if ($method === 'GET') {
        $unitId = (int)($_GET['unitId'] ?? 0);
        $tenantId = (int)($_GET['tenantId'] ?? 0);

        $sql = "
            SELECT
                p.payment_id AS id,
                p.tenant_id,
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
            WHERE 1 = 1
        ";

        $params = [];

        if ($unitId > 0) {
            $sql .= " AND u.unit_id = :unit_id";
            $params['unit_id'] = $unitId;
        }

        if ($tenantId > 0) {
            $sql .= " AND t.tenant_id = :tenant_id";
            $params['tenant_id'] = $tenantId;
        }

        $sql .= "
            ORDER BY p.payment_date DESC, p.payment_id DESC
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $payments = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $createdAt = strtotime((string)$p['created_at']);

            $payments[] = [
                'id' => (int)$p['id'],
                'tenantId' => (int)$p['tenant_id'],
                'unitId' => $p['unit_id'] !== null
                    ? (int)$p['unit_id']
                    : null,
                'unitNumber' => $p['unit_number'] ?? '',
                'tenants' => $p['tenant_name'],
                'tenantName' => $p['tenant_name'],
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

    /* POST: Mark an individual tenant as paid */
    if ($method === 'POST') {
        $data = readJsonInput();

        $tenantId = (int)(
            $data['tenantId']
            ?? $data['tenant_id']
            ?? 0
        );

        if ($tenantId <= 0) {
            paymentRespond([
                'error' => 'A valid tenant ID is required.'
            ], 400);
        }

        $pdo->beginTransaction();

        $tenantStmt = $pdo->prepare("
            SELECT
                t.tenant_id,
                t.unit_id,
                t.full_name,
                t.email,
                t.monthly_rent,
                t.due_day,
                u.unit_number,
                u.status AS unit_status
            FROM tenants t
            INNER JOIN units u
                ON u.unit_id = t.unit_id
            WHERE t.tenant_id = :tenant_id
              AND t.status = 'Active'
            LIMIT 1
            FOR UPDATE
        ");

        $tenantStmt->execute([
            'tenant_id' => $tenantId
        ]);

        $tenant = $tenantStmt->fetch(PDO::FETCH_ASSOC);

        if (!$tenant) {
            $pdo->rollBack();

            paymentRespond([
                'error' => 'Active tenant not found.'
            ], 404);
        }

        if (
            strcasecmp(
                trim((string)$tenant['unit_status']),
                'Occupied'
            ) !== 0
        ) {
            $pdo->rollBack();

            paymentRespond([
                'error' => 'The tenant unit is not occupied.'
            ], 400);
        }

        $amount = round((float)$tenant['monthly_rent'], 2);
        $dueDay = (int)$tenant['due_day'];

        if (!is_finite($amount) || $amount <= 0) {
            $pdo->rollBack();

            paymentRespond([
                'error' => 'This tenant does not have a valid monthly rent. Edit the tenant and enter the rent amount first.'
            ], 400);
        }

        if ($dueDay < 1 || $dueDay > 31) {
            $pdo->rollBack();

            paymentRespond([
                'error' => 'This tenant has an invalid due day. Set a due day from 1 to 31.'
            ], 400);
        }

        $today = new DateTimeImmutable('today');
        $todayString = $today->format('Y-m-d');

        $monthStart = $today->format('Y-m-01');
        $monthEnd = $today->format('Y-m-t');

        /* Prevent duplicate payment for this tenant this month */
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
            'tenant_id' => $tenantId,
            'month_start' => $monthStart,
            'month_end' => $monthEnd
        ]);

        if ($duplicateStmt->fetch()) {
            $pdo->rollBack();

            paymentRespond([
                'error' => 'This tenant already has a paid record for this month.'
            ], 409);
        }

        $dueDate = getMonthlyDueDate($dueDay, $today);
        $nextDue = getNextDueDate($dueDay, $today);

        $paymentMethod = trim(
            (string)($data['paymentMethod'] ?? 'Cash')
        );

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
            'tenant_id' => $tenantId,
            'amount' => $amount,
            'payment_date' => $todayString,
            'payment_method' => $paymentMethod,
            'reference_number' => $data['referenceNumber'] ?? null,
            'notes' => $data['notes'] ?? null
        ]);

        $paymentId = (int)$pdo->lastInsertId();

        $pdo->commit();

        /* Send receipt only to the tenant who paid */
        $email = trim((string)($tenant['email'] ?? ''));

        $emailsSent = 0;
        $emailsFailed = 0;
        $emailDetails = [];

        if (
            $email !== '' &&
            filter_var($email, FILTER_VALIDATE_EMAIL)
        ) {
            try {
                $sent = sendReceipt(
                    $email,
                    (string)$tenant['full_name'],
                    (string)$tenant['unit_number'],
                    $amount,
                    $dueDate,
                    $nextDue
                );

                if ($sent) {
                    $emailsSent = 1;
                    $emailDetails[] = [
                        'tenant' => $tenant['full_name'],
                        'status' => 'Sent'
                    ];
                } else {
                    $emailsFailed = 1;
                    $emailDetails[] = [
                        'tenant' => $tenant['full_name'],
                        'status' => 'Failed'
                    ];
                }

            } catch (Throwable $mailError) {
                error_log(
                    'Receipt email error: ' . $mailError->getMessage()
                );

                $emailsFailed = 1;
                $emailDetails[] = [
                    'tenant' => $tenant['full_name'],
                    'status' => 'Failed'
                ];
            }
        } else {
            $emailsFailed = 1;
            $emailDetails[] = [
                'tenant' => $tenant['full_name'],
                'status' => 'No valid email address'
            ];
        }

        paymentRespond([
            'payment' => [
                'id' => $paymentId,
                'tenantId' => $tenantId,
                'unitId' => (int)$tenant['unit_id'],
                'unitNumber' => $tenant['unit_number'],
                'tenants' => $tenant['full_name'],
                'tenantName' => $tenant['full_name'],
                'amount' => $amount,
                'dueDate' => $dueDate,
                'paidOn' => $todayString,
                'paymentDate' => $todayString,
                'paymentFor' => 'Monthly Rent',
                'paymentMethod' => $paymentMethod,
                'status' => 'Paid',
                'createdAt' => (int)(microtime(true) * 1000)
            ],
            'nextDueDate' => $nextDue,
            'emailsSent' => $emailsSent,
            'emailsFailed' => $emailsFailed,
            'emailDetails' => $emailDetails,
            'message' => 'Tenant payment recorded successfully.'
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
