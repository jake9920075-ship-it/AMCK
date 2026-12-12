<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/mailer.php';

requireAuth();

header('Content-Type: application/json; charset=utf-8');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

/* Only administrators can record payments. Viewers may read them. */
if ($method !== 'GET') {
    requireAdmin();
}

function paymentRespond(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data);
    exit;
}

/* Which optional columns does the payments table have? */
function paymentColumns(PDO $pdo): array {
    $columns = [];

    foreach ($pdo->query('SHOW COLUMNS FROM payments')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $columns[strtolower((string)$row['Field'])] = true;
    }

    return $columns;
}

function dueDateForMonth(DateTimeImmutable $today, int $dueDay): string {
    $dueDay = max(1, min(31, $dueDay));
    $actual = min($dueDay, (int)$today->format('t'));

    return $today->format('Y-m-') . str_pad((string)$actual, 2, '0', STR_PAD_LEFT);
}

try {
    /* ------------------------------------------------------------------
     | GET: payment history (optionally for one unit)
     ------------------------------------------------------------------ */
    if ($method === 'GET') {
        $columns = paymentColumns($pdo);
        $dueSelect = isset($columns['due_date'])
            ? 'p.due_date AS due_date'
            : 'NULL AS due_date';

        $sql = "
            SELECT
                p.payment_id,
                p.amount,
                p.payment_date,
                {$dueSelect},
                t.full_name,
                u.unit_id,
                u.unit_number
            FROM payments p
            INNER JOIN tenants t ON t.tenant_id = p.tenant_id
            LEFT JOIN units u ON u.unit_id = COALESCE(t.unit_id, t.moved_out_unit_id)
            WHERE p.status = 'Paid'
              AND p.payment_for = 'Monthly Rent'
        ";

        $params = [];
        $unitId = (int)($_GET['unitId'] ?? 0);

        if ($unitId > 0) {
            $sql .= ' AND u.unit_id = :unit_id';
            $params['unit_id'] = $unitId;
        }

        $sql .= ' ORDER BY p.payment_date DESC, p.payment_id DESC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        // One row per unit per payment date, so a unit with two tenants
        // shows as one payment with both names.
        $grouped = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $paidOn = (string)$row['payment_date'];
            $dueDate = $row['due_date'] !== null ? (string)$row['due_date'] : $paidOn;
            $key = ($row['unit_id'] ?? '0') . '|' . $paidOn . '|' . $dueDate;

            if (!isset($grouped[$key])) {
                $grouped[$key] = [
                    'id' => (int)$row['payment_id'],
                    'unitId' => $row['unit_id'] !== null ? (int)$row['unit_id'] : null,
                    'unitNumber' => (string)($row['unit_number'] ?? '-'),
                    'tenants' => [],
                    'amount' => 0.0,
                    'paidOn' => $paidOn,
                    'dueDate' => $dueDate
                ];
            }

            $grouped[$key]['amount'] += (float)$row['amount'];
            $grouped[$key]['tenants'][] = (string)$row['full_name'];
        }

        $payments = [];

        foreach ($grouped as $payment) {
            $payment['amount'] = round($payment['amount'], 2);
            $payment['tenants'] = implode(', ', array_unique($payment['tenants']));
            $payments[] = $payment;
        }

        paymentRespond(['payments' => $payments]);
    }

    /* ------------------------------------------------------------------
     | POST: record this month's rent (by unit, or for one tenant)
     ------------------------------------------------------------------ */
    if ($method === 'POST') {
        $data = readJsonInput();

        $unitId = (int)($data['unitId'] ?? 0);
        $tenantId = (int)($data['tenantId'] ?? 0);

        if ($unitId <= 0 && $tenantId <= 0) {
            paymentRespond(['error' => 'A unit or tenant is required.'], 400);
        }

        if ($unitId > 0) {
            $stmt = $pdo->prepare("
                SELECT t.*, u.unit_number, u.monthly_rent AS unit_rent, u.due_day AS unit_due_day
                FROM tenants t
                INNER JOIN units u ON u.unit_id = t.unit_id
                WHERE t.unit_id = :id
                  AND t.status = 'Active'
                ORDER BY t.tenant_id ASC
            ");
            $stmt->execute(['id' => $unitId]);
        } else {
            $stmt = $pdo->prepare("
                SELECT t.*, u.unit_number, u.monthly_rent AS unit_rent, u.due_day AS unit_due_day
                FROM tenants t
                INNER JOIN units u ON u.unit_id = t.unit_id
                WHERE t.tenant_id = :id
                  AND t.status = 'Active'
            ");
            $stmt->execute(['id' => $tenantId]);
        }

        $tenants = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (!$tenants) {
            paymentRespond(['error' => 'No active tenant found to record a payment for.'], 404);
        }

        $today = new DateTimeImmutable('today');
        $monthStart = $today->format('Y-m-01');
        $monthEnd = $today->format('Y-m-t');

        // Skip anyone who has already paid this month.
        $alreadyStmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM payments
            WHERE tenant_id = :tenant_id
              AND status = 'Paid'
              AND payment_for = 'Monthly Rent'
              AND payment_date BETWEEN :month_start AND :month_end
        ");

        $toPay = [];

        foreach ($tenants as $tenant) {
            $alreadyStmt->execute([
                'tenant_id' => (int)$tenant['tenant_id'],
                'month_start' => $monthStart,
                'month_end' => $monthEnd
            ]);

            if ((int)$alreadyStmt->fetchColumn() === 0) {
                $toPay[] = $tenant;
            }
        }

        if (!$toPay) {
            paymentRespond(['error' => 'Rent for this month has already been paid.'], 409);
        }

        $columns = paymentColumns($pdo);
        $fields = ['tenant_id', 'amount', 'payment_date', 'status', 'payment_for'];

        if (isset($columns['due_date'])) {
            $fields[] = 'due_date';
        }

        if (isset($columns['payment_method'])) {
            $fields[] = 'payment_method';
        }

        $insert = $pdo->prepare(
            'INSERT INTO payments (' . implode(', ', $fields) . ') VALUES (:' .
            implode(', :', $fields) . ')'
        );

        $recorded = [];
        $pdo->beginTransaction();

        try {
            foreach ($toPay as $tenant) {
                $amount = (float)($tenant['monthly_rent'] ?? 0);

                if ($amount <= 0) {
                    // No rent on the tenant: share the unit's rent between those paying.
                    $amount = round((float)($tenant['unit_rent'] ?? 0) / count($toPay), 2);
                }

                $dueDay = (int)($tenant['due_day'] ?? 0);

                if ($dueDay < 1) {
                    $dueDay = (int)($tenant['unit_due_day'] ?? 1);
                }

                $dueDate = dueDateForMonth($today, $dueDay);

                $values = [
                    'tenant_id' => (int)$tenant['tenant_id'],
                    'amount' => $amount,
                    'payment_date' => $today->format('Y-m-d'),
                    'status' => 'Paid',
                    'payment_for' => 'Monthly Rent'
                ];

                if (isset($columns['due_date'])) {
                    $values['due_date'] = $dueDate;
                }

                if (isset($columns['payment_method'])) {
                    $values['payment_method'] = 'Cash';
                }

                $insert->execute($values);

                $recorded[] = [
                    'id' => (int)$pdo->lastInsertId(),
                    'tenantId' => (int)$tenant['tenant_id'],
                    'name' => (string)$tenant['full_name'],
                    'email' => trim((string)($tenant['email'] ?? '')),
                    'unitNumber' => (string)($tenant['unit_number'] ?? ''),
                    'amount' => $amount,
                    'paidOn' => $today->format('Y-m-d'),
                    'dueDate' => $dueDate
                ];
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $e;
        }

        // Email one receipt per address (never the same address twice).
        // A mail failure never undoes the payment.
       
        $emailsSent = 0;
        $emailsFailed = 0;
        $emailed = [];

        $profileLink = trim((string)($data['profileLink'] ?? ''));

        foreach ($recorded as $payment) {
            $email = strtolower($payment['email']);

            if (
                $email === '' ||
                !filter_var($email, FILTER_VALIDATE_EMAIL) ||
                isset($emailed[$email])
            ) {
                continue;
            }

            $emailed[$email] = true;

            try {
                $ok = sendReceipt(
                    $payment['email'],
                    $payment['name'],
                    $payment['unitNumber'],
                    $payment['amount'],
                    $payment['dueDate'],
                    $payment['paidOn'],
                    $profileLink
                );
            } catch (Throwable $e) {
                error_log('AMCK receipt error: ' . $e->getMessage());
                $ok = false;
            }

            if ($ok) {
                $emailsSent++;
            } else {
                $emailsFailed++;
            }
        }

        paymentRespond([
            'message' => 'Payment recorded successfully.',
            'payments' => array_map(
                static function (array $p): array {
                    unset($p['email']);
                    return $p;
                },
                $recorded
            ),
            'emailsSent' => $emailsSent,
            'emailsFailed' => $emailsFailed
        ], 201);
    }

    paymentRespond(['error' => 'Method not allowed.'], 405);

} catch (Throwable $e) {
    error_log('Payments API error: ' . $e->getMessage());
    paymentRespond(['error' => 'Unable to process the payment request.'], 500);
}
