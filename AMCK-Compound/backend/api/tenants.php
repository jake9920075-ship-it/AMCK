<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

requireAuth();

header('Content-Type: application/json; charset=utf-8');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

/* Only administrators can add, edit, or remove tenants. */
if ($method !== 'GET') {
    requireAdmin();
}
function tenantRespond(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data);
    exit;
}

function loadPaidUnitIds(PDO $pdo): array {
    $today = new DateTimeImmutable('today');

    $stmt = $pdo->prepare("
        SELECT DISTINCT t.unit_id
        FROM payments p
        INNER JOIN tenants t ON t.tenant_id = p.tenant_id
        WHERE p.payment_date BETWEEN :month_start AND :month_end
          AND p.status = 'Paid'
          AND t.unit_id IS NOT NULL
    ");
    $stmt->execute([
        'month_start' => $today->format('Y-m-01'),
        'month_end' => $today->format('Y-m-t')
    ]);

    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

function computePaymentStatus(array $tenant, array $paidUnitIds): ?string {
    if (($tenant['status'] ?? '') !== 'Active' || $tenant['unit_id'] === null) {
        return null;
    }

    if (in_array((int)$tenant['unit_id'], $paidUnitIds, true)) {
        return 'Paid';
    }

    $today = new DateTimeImmutable('today');
    $dueDay = (int)($tenant['due_day'] ?? 0);

    if ($dueDay < 1 && !empty($tenant['move_in_date'])) {
        $dueDay = (int)(new DateTimeImmutable((string)$tenant['move_in_date']))->format('d');
    }

    if ($dueDay < 1) {
        $dueDay = 1;
    }

    $dueDay = min(max(1, $dueDay), (int)$today->format('t'));
    $dueDate = $today->format('Y-m-') . str_pad((string)$dueDay, 2, '0', STR_PAD_LEFT);

    return $today->format('Y-m-d') > $dueDate ? 'Overdue' : 'Pending';
}

function tenantFormat(array $tenant, ?array $unit, ?string $paymentStatus = null): array {
    return [
        'id' => (int)$tenant['tenant_id'],
        'tenantId' => (int)$tenant['tenant_id'],
        'unitId' => $tenant['unit_id'] !== null ? (int)$tenant['unit_id'] : null,
        'unitNumber' => $unit['unit_number'] ?? '-',
        'name' => $tenant['full_name'],
        'fullName' => $tenant['full_name'],
        'mobile' => $tenant['phone'] ?? '',
        'phone' => $tenant['phone'] ?? '',
        'email' => $tenant['email'] ?? '',
        'moveInDate' => $tenant['move_in_date'],
        'moveOutDate' => $tenant['move_out_date'],
        'status' => $tenant['status'],
        'rent' => (float)($tenant['monthly_rent'] ?? 0),
        'monthlyRent' => (float)($tenant['monthly_rent'] ?? 0),
        'dueDay' => (int)($tenant['due_day'] ?? 1),
        'paymentStatus' => $paymentStatus,
        'balance' => 0
    ];
}

function updateUnitOccupancy(PDO $pdo, int $unitId): void {
    if ($unitId <= 0) {
        return;
    }

    $count = $pdo->prepare("
        SELECT COUNT(*)
        FROM tenants
        WHERE unit_id = :unit_id
          AND status = 'Active'
    ");
    $count->execute(['unit_id' => $unitId]);

    $activeTenants = (int)$count->fetchColumn();

    $status = $activeTenants > 0 ? 'Occupied' : 'Vacant';

    $update = $pdo->prepare("
        UPDATE units
        SET status = :status
        WHERE unit_id = :unit_id
          AND status <> 'Maintenance'
    ");
    $update->execute([
        'status' => $status,
        'unit_id' => $unitId
    ]);
}

function getTenantWithUnit(PDO $pdo, int $id): array|false {
    $stmt = $pdo->prepare("
        SELECT t.*, u.unit_number
        FROM tenants t
        LEFT JOIN units u ON u.unit_id = t.unit_id
        WHERE t.tenant_id = :id
        LIMIT 1
    ");
    $stmt->execute(['id' => $id]);

    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        return false;
    }

    $unit = $row['unit_id'] !== null
        ? ['unit_number' => $row['unit_number']]
        : null;

    return tenantFormat(
        $row,
        $unit,
        computePaymentStatus($row, loadPaidUnitIds($pdo))
    );
}

try {
    if ($method === 'GET') {
        $id = (int)($_GET['id'] ?? 0);

        if ($id > 0) {
            $tenant = getTenantWithUnit($pdo, $id);

            if (!$tenant) {
                tenantRespond(['error' => 'Tenant not found.'], 404);
            }

            tenantRespond(['tenant' => $tenant]);
        }

        $stmt = $pdo->query("
            SELECT t.*, u.unit_number
            FROM tenants t
            LEFT JOIN units u ON u.unit_id = t.unit_id
            WHERE t.status = 'Active'
            ORDER BY t.full_name ASC
        ");

        $paidUnitIds = loadPaidUnitIds($pdo);
        $result = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $unit = $row['unit_id'] !== null
                ? ['unit_number' => $row['unit_number']]
                : null;

            $result[] = tenantFormat($row, $unit, computePaymentStatus($row, $paidUnitIds));
        }

        tenantRespond(['tenants' => $result]);
    }

    if ($method === 'POST') {
        $data = readJsonInput();

        $name = trim((string)($data['name'] ?? $data['fullName'] ?? ''));
        $phone = trim((string)($data['mobile'] ?? $data['phone'] ?? ''));
        $email = trim((string)($data['email'] ?? ''));
        $unitId = (int)($data['unitId'] ?? 0);
        $rent = (float)($data['rent'] ?? $data['monthlyRent'] ?? 0);
        $dueDay = (int)($data['dueDay'] ?? 1);

        if ($name === '') {
            tenantRespond(['error' => 'Tenant name is required.'], 400);
        }

        if ($phone !== '' && !preg_match('/^[0-9+()\-\s]{7,20}$/', $phone)) {
            tenantRespond(['error' => 'Enter a valid mobile number.'], 400);
        }

        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            tenantRespond(['error' => 'Enter a valid email address.'], 400);
        }

        if ($unitId <= 0) {
            tenantRespond(['error' => 'Select a unit for this tenant.'], 400);
        }

        if ($rent < 0) {
            tenantRespond(['error' => 'Rent cannot be negative.'], 400);
        }

        if ($dueDay < 1 || $dueDay > 31) {
            tenantRespond(['error' => 'Due day must be between 1 and 31.'], 400);
        }

        $unitCheck = $pdo->prepare("
            SELECT unit_id, status
            FROM units
            WHERE unit_id = :id
        ");
        $unitCheck->execute(['id' => $unitId]);
        $unit = $unitCheck->fetch(PDO::FETCH_ASSOC);

        if (!$unit) {
            tenantRespond(['error' => 'Selected unit was not found.'], 404);
        }

        if ($unit['status'] === 'Maintenance') {
            tenantRespond(['error' => 'A unit under maintenance cannot be assigned.'], 400);
        }

        $moveInDate = trim((string)($data['moveInDate'] ?? $data['move_in_date'] ?? date('Y-m-d')));

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $moveInDate);

        if (!$date || $date->format('Y-m-d') !== $moveInDate) {
            tenantRespond(['error' => 'Enter a valid move-in date.'], 400);
        }

        $insert = $pdo->prepare("
            INSERT INTO tenants (
                unit_id,
                full_name,
                phone,
                email,
                move_in_date,
                monthly_rent,
                due_day,
                status
            ) VALUES (
                :unit_id,
                :full_name,
                :phone,
                :email,
                :move_in_date,
                :monthly_rent,
                :due_day,
                'Active'
            )
        ");

        $insert->execute([
            'unit_id' => $unitId,
            'full_name' => $name,
            'phone' => $phone !== '' ? $phone : null,
            'email' => $email !== '' ? $email : null,
            'move_in_date' => $moveInDate,
            'monthly_rent' => $rent,
            'due_day' => $dueDay
        ]);

        $id = (int)$pdo->lastInsertId();

        updateUnitOccupancy($pdo, $unitId);

        tenantRespond([
            'id' => $id,
            'tenant' => getTenantWithUnit($pdo, $id),
            'message' => 'Tenant added successfully.'
        ], 201);
    }

    if ($method === 'PUT' || $method === 'PATCH') {
        $data = readJsonInput();

        $id = (int)($data['id'] ?? $data['tenantId'] ?? $_GET['id'] ?? 0);

        if ($id <= 0) {
            tenantRespond(['error' => 'Valid tenant ID is required.'], 400);
        }

        $find = $pdo->prepare("
            SELECT *
            FROM tenants
            WHERE tenant_id = :id
        ");
        $find->execute(['id' => $id]);

        $existing = $find->fetch(PDO::FETCH_ASSOC);

        if (!$existing) {
            tenantRespond(['error' => 'Tenant not found.'], 404);
        }

        $name = trim((string)($data['name'] ?? $data['fullName'] ?? $existing['full_name']));
        $phone = trim((string)($data['mobile'] ?? $data['phone'] ?? $existing['phone'] ?? ''));
        $email = trim((string)($data['email'] ?? $existing['email'] ?? ''));
        $unitId = array_key_exists('unitId', $data)
            ? (int)$data['unitId']
            : (int)$existing['unit_id'];
        $rent = (float)($data['rent'] ?? $data['monthlyRent'] ?? $existing['monthly_rent'] ?? 0);
        $dueDay = (int)($data['dueDay'] ?? $existing['due_day'] ?? 1);

        if ($rent < 0) {
            tenantRespond(['error' => 'Rent cannot be negative.'], 400);
        }

        if ($dueDay < 1 || $dueDay > 31) {
            tenantRespond(['error' => 'Due day must be between 1 and 31.'], 400);
        }

        if ($name === '') {
            tenantRespond(['error' => 'Tenant name is required.'], 400);
        }

        if ($phone !== '' && !preg_match('/^[0-9+()\-\s]{7,20}$/', $phone)) {
            tenantRespond(['error' => 'Enter a valid mobile number.'], 400);
        }

        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            tenantRespond(['error' => 'Enter a valid email address.'], 400);
        }

        if ($unitId <= 0) {
            tenantRespond(['error' => 'Select a unit for this tenant.'], 400);
        }

        $unitCheck = $pdo->prepare("
            SELECT unit_id, status
            FROM units
            WHERE unit_id = :id
        ");
        $unitCheck->execute(['id' => $unitId]);

        $unit = $unitCheck->fetch(PDO::FETCH_ASSOC);

        if (!$unit) {
            tenantRespond(['error' => 'Selected unit was not found.'], 404);
        }

        if ($unit['status'] === 'Maintenance') {
            tenantRespond(['error' => 'A unit under maintenance cannot be assigned.'], 400);
        }

        $moveInDate = trim((string)($data['moveInDate'] ?? $data['move_in_date'] ?? $existing['move_in_date'] ?? ''));

        if ($moveInDate !== '') {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $moveInDate);

            if (!$date || $date->format('Y-m-d') !== $moveInDate) {
                tenantRespond(['error' => 'Enter a valid move-in date.'], 400);
            }
        } else {
            $moveInDate = null;
        }

        $update = $pdo->prepare("
            UPDATE tenants
            SET
                unit_id = :unit_id,
                full_name = :full_name,
                phone = :phone,
                email = :email,
                move_in_date = :move_in_date,
                monthly_rent = :monthly_rent,
                due_day = :due_day
            WHERE tenant_id = :id
        ");

        $update->execute([
            'unit_id' => $unitId,
            'full_name' => $name,
            'phone' => $phone !== '' ? $phone : null,
            'email' => $email !== '' ? $email : null,
            'move_in_date' => $moveInDate,
            'monthly_rent' => $rent,
            'due_day' => $dueDay,
            'id' => $id
        ]);

        $previousUnitId = (int)($existing['unit_id'] ?? 0);

        updateUnitOccupancy($pdo, $unitId);

        if ($previousUnitId > 0 && $previousUnitId !== $unitId) {
            updateUnitOccupancy($pdo, $previousUnitId);
        }

        tenantRespond([
            'tenant' => getTenantWithUnit($pdo, $id),
            'message' => 'Tenant updated successfully.'
        ]);
    }

    if ($method === 'DELETE') {
        $data = readJsonInput();
        $id = (int)($data['id'] ?? $data['tenantId'] ?? $_GET['id'] ?? 0);

        if ($id <= 0) {
            tenantRespond(['error' => 'Valid tenant ID is required.'], 400);
        }

        $find = $pdo->prepare("
            SELECT tenant_id, unit_id
            FROM tenants
            WHERE tenant_id = :id
        ");
        $find->execute(['id' => $id]);

        $tenant = $find->fetch(PDO::FETCH_ASSOC);

        if (!$tenant) {
            tenantRespond(['error' => 'Tenant not found.'], 404);
        }

        // Payments reference tenants, so keep payment history.
        // Mark the tenant as moved out instead of deleting the record.
        $update = $pdo->prepare("
            UPDATE tenants
            SET status = 'Moved Out',
                move_out_date = :move_out_date,
                moved_out_unit_id = unit_id,
                unit_id = NULL
            WHERE tenant_id = :id
        ");

        $update->execute([
            'move_out_date' => date('Y-m-d'),
            'id' => $id
        ]);

        $unitId = (int)($tenant['unit_id'] ?? 0);

        if ($unitId > 0) {
            updateUnitOccupancy($pdo, $unitId);
        }

        tenantRespond([
            'deleted' => 1,
            'message' => 'Tenant marked as moved out successfully.'
        ]);
    }

    tenantRespond(['error' => 'Method not allowed.'], 405);

} catch (Throwable $e) {
    error_log('Tenants API error: ' . $e->getMessage());
    tenantRespond(['error' => 'Unable to process the tenant request.'], 500);
}
