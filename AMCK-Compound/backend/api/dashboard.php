<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
requireAuth();

header('Content-Type: application/json; charset=utf-8');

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

    $units = $pdo->query("
        SELECT *
        FROM units
        ORDER BY CAST(unit_number AS UNSIGNED) ASC, unit_number ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $tenants = $pdo->query("
        SELECT *
        FROM tenants
        ORDER BY full_name ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $tenantsByUnit = [];

    foreach ($tenants as $tenant) {
        if ($tenant['unit_id'] === null) {
            continue;
        }

        $unitId = (int)$tenant['unit_id'];

        $tenantsByUnit[$unitId][] = [
            'id' => (int)$tenant['tenant_id'],
            'unitId' => $unitId,
            'name' => $tenant['full_name'],
            'mobile' => $tenant['phone'],
            'email' => $tenant['email'],
            'rent' => (float)($tenant['monthly_rent'] ?? 0),
            'dueDay' => (int)($tenant['due_day'] ?? 0),
            'status' => $tenant['status']
        ];
    }

    // Get this month's paid payments, grouped by unit.
    $paidStmt = $pdo->prepare("
        SELECT
            t.unit_id,
            SUM(p.amount) AS collected,
            COUNT(p.payment_id) AS payment_count
        FROM payments p
        INNER JOIN tenants t ON t.tenant_id = p.tenant_id
        WHERE p.payment_date BETWEEN :month_start AND :month_end
          AND p.status = 'Paid'
        GROUP BY t.unit_id
    ");

    $paidStmt->execute([
        'month_start' => $monthStart,
        'month_end' => $monthEnd
    ]);

    $paidByUnit = [];

    foreach ($paidStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ($row['unit_id'] !== null) {
            $paidByUnit[(int)$row['unit_id']] = [
                'collected' => (float)$row['collected'],
                'count' => (int)$row['payment_count']
            ];
        }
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
        $status = $unit['status'];
        if ($status !== 'Occupied') {
            $vacantCount++;
            continue;
        }

        $occupiedCount++;

        $unitTenants = array_values(array_filter(
            $tenantsByUnit[$unitId] ?? [],
            static fn(array $tenant): bool => $tenant['status'] === 'Active'
        ));

        // Rent is the sum of the active tenants' rent (unit rent if none set).
        $tenantRent = array_sum(array_column($unitTenants, 'rent'));
        $rent = $tenantRent > 0 ? (float)$tenantRent : (float)$unit['monthly_rent'];
        $expectedRent += $rent;

        $paidInfo = $paidByUnit[$unitId] ?? null;
        $isPaid = $paidInfo !== null;

        if ($isPaid) {
            $paidCount++;
            $collected += $paidInfo['collected'];
            continue;
        }

        // Use the move-in day as the monthly due day.
        $dueDay = 1;

        foreach ($tenants as $tenant) {
            if (
                (int)($tenant['unit_id'] ?? 0) === $unitId &&
                $tenant['status'] === 'Active'
            ) {
                if ((int)($tenant['due_day'] ?? 0) > 0) {
                    $dueDay = (int)$tenant['due_day'];
                } elseif (!empty($tenant['move_in_date'])) {
                    $dueDay = (int)(new DateTimeImmutable(
                        (string)$tenant['move_in_date']
                    ))->format('d');
                }
                break;
            }
        }

        $dueDay = max(1, min(31, $dueDay));
        $daysInMonth = (int)$today->format('t');
        $actualDueDay = min($dueDay, $daysInMonth);

        $dueDate = $today->format('Y-m-') .
            str_pad((string)$actualDueDay, 2, '0', STR_PAD_LEFT);

        $paymentStatus = $todayString > $dueDate ? 'Overdue' : 'Pending';

        if ($paymentStatus === 'Overdue') {
            $overdueCount++;
        }

        $unpaidUnits[] = [
            'id' => $unitId,
            'number' => $unit['unit_number'],
            'rent' => $rent,
            'dueDay' => $dueDay,
            'dueDate' => $dueDate,
            'paymentStatus' => $paymentStatus,
            'cyclesDue' => 1,
            'balance' => $rent,
            'tenants' => $unitTenants
        ];
    }

    usort(
        $unpaidUnits,
        static fn(array $a, array $b): int =>
            $b['balance'] <=> $a['balance']
    );

    $remaining = max(0.0, round($expectedRent - $collected, 2));

    $totalUnpaidBalance = array_reduce(
        $unpaidUnits,
        static fn(float $carry, array $item): float =>
            $carry + $item['balance'],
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
    ]);

} catch (Throwable $e) {
    error_log('Dashboard API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Unable to load dashboard data.']);
}
