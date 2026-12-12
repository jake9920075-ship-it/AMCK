
<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
requireAuth();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed.']);
    exit;
}

try {
    $today = new DateTimeImmutable('today');
    $todayString = $today->format('Y-m-d');
    $monthStart = $today->format('Y-m-01');
    $monthEnd = $today->format('Y-m-t');

    // Get all units.
    $units = $pdo->query("
        SELECT unit_id, unit_number, status
        FROM units
        ORDER BY CAST(unit_number AS UNSIGNED), unit_number
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Get active tenants and their individual rent and due day.
    $tenantStmt = $pdo->query("
        SELECT
            t.tenant_id,
            t.unit_id,
            t.full_name,
            t.phone,
            t.email,
            t.status,
            t.monthly_rent,
            t.due_day
        FROM tenants t
        WHERE t.status = 'Active'
          AND t.unit_id IS NOT NULL
        ORDER BY t.full_name ASC
    ");

    $tenants = $tenantStmt->fetchAll(PDO::FETCH_ASSOC);

    // Get monthly rent payments for each tenant.
    $paidStmt = $pdo->prepare("
        SELECT
            tenant_id,
            SUM(amount) AS collected
        FROM payments
        WHERE payment_date BETWEEN :month_start AND :month_end
          AND status = 'Paid'
          AND payment_for = 'Monthly Rent'
        GROUP BY tenant_id
    ");

    $paidStmt->execute([
        'month_start' => $monthStart,
        'month_end' => $monthEnd
    ]);

    $paidByTenant = [];

    foreach ($paidStmt->fetchAll(PDO::FETCH_ASSOC) as $payment) {
        $paidByTenant[(int)$payment['tenant_id']] =
            (float)$payment['collected'];
    }

    // Group active tenants by unit.
    $tenantsByUnit = [];

    foreach ($tenants as $tenant) {
        $unitId = (int)$tenant['unit_id'];

        $tenantsByUnit[$unitId][] = $tenant;
    }

    $totalUnits = count($units);
    $occupiedCount = 0;
    $vacantCount = 0;
    $paidCount = 0;
    $overdueCount = 0;

    $expectedRent = 0.0;
    $collected = 0.0;

    $unpaidUnits = [];

    foreach ($units as $unit) {
        $unitId = (int)$unit['unit_id'];

        if ($unit['status'] !== 'Occupied') {
            $vacantCount++;
            continue;
        }

        $occupiedCount++;

        $unitTenants = $tenantsByUnit[$unitId] ?? [];

        $unpaidTenants = [];
        $unitUnpaidBalance = 0.0;
        $unitHasOverdue = false;
        $unitDueDates = [];
        $unitDueDays = [];

        foreach ($unitTenants as $tenant) {
            $tenantId = (int)$tenant['tenant_id'];

            $rent = round((float)$tenant['monthly_rent'], 2);
            $dueDay = max(1, min(31, (int)$tenant['due_day']));

            $expectedRent += $rent;

            // Adjust due day for shorter months.
            $daysInMonth = (int)$today->format('t');
            $actualDueDay = min($dueDay, $daysInMonth);

            $dueDate = $today->format('Y-m-') .
                str_pad(
                    (string)$actualDueDay,
                    2,
                    '0',
                    STR_PAD_LEFT
                );

            $tenantCollected = $paidByTenant[$tenantId] ?? 0.0;

            if ($tenantCollected > 0) {
                $paidCount++;
                $collected += $tenantCollected;
                continue;
            }

            // Due on the due date; overdue starting the next day.
            $paymentStatus = $todayString > $dueDate
                ? 'Overdue'
                : 'Pending';

            if ($paymentStatus === 'Overdue') {
                $overdueCount++;
                $unitHasOverdue = true;
            }

            $balance = $rent;

            $unitUnpaidBalance += $balance;
            $unitDueDates[] = $dueDate;
            $unitDueDays[] = $dueDay;

            $unpaidTenants[] = [
                'id' => $tenantId,
                'unitId' => $unitId,
                'name' => $tenant['full_name'],
                'mobile' => $tenant['phone'],
                'email' => $tenant['email'],
                'status' => $tenant['status'],
                'rent' => $rent,
                'monthlyRent' => $rent,
                'dueDay' => $dueDay,
                'dueDate' => $dueDate,
                'paymentStatus' => $paymentStatus,
                'balance' => $balance
            ];
        }

        // Only include units that have unpaid tenants.
        if (count($unpaidTenants) > 0) {
            sort($unitDueDates);
            sort($unitDueDays);

            $unpaidUnits[] = [
                'id' => $unitId,
                'number' => $unit['unit_number'],
                'rent' => round($unitUnpaidBalance, 2),
                'dueDay' => $unitDueDays[0],
                'dueDate' => $unitDueDates[0],
                'paymentStatus' => $unitHasOverdue
                    ? 'Overdue'
                    : 'Pending',
                'cyclesDue' => 1,
                'balance' => round($unitUnpaidBalance, 2),
                'tenants' => $unpaidTenants
            ];
        }
    }

    // Sort unpaid units by highest outstanding balance.
    usort(
        $unpaidUnits,
        static fn(array $a, array $b): int =>
            $b['balance'] <=> $a['balance']
    );

    $remaining = max(
        0.0,
        round($expectedRent - $collected, 2)
    );

    $totalUnpaidBalance = array_reduce(
        $unpaidUnits,
        static fn(float $total, array $unit): float =>
            $total + (float)$unit['balance'],
        0.0
    );

    echo json_encode([
        'stats' => [
            'total' => $totalUnits,
            'occupied' => $occupiedCount,
            'vacant' => $vacantCount,
            'paid' => $paidCount,
            'overdue' => $overdueCount,
            'expected' => round($expectedRent, 2),
            'collected' => round($collected, 2),
            'remaining' => $remaining
        ],
        'unpaidUnits' => $unpaidUnits,
        'totalUnpaidBalance' => round($totalUnpaidBalance, 2)
    ], JSON_INVALID_UTF8_SUBSTITUTE);

} catch (Throwable $e) {
    error_log('Dashboard API error: ' . $e->getMessage());

    http_response_code(500);

    echo json_encode([
        'error' => 'Unable to load dashboard data.'
    ]);
}
