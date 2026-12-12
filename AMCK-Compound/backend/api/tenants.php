<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

requireAuth();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = $_GET['action'] ?? '';

if ($method !== 'GET') {
    requireAdmin();
}

/* -------------------------------------------------------
   RESPONSE AND INPUT HELPERS
------------------------------------------------------- */

function tenantRespond(array $data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

function tenantInput(): array
{
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '{}', true);

    return is_array($data) ? $data : [];
}

function tenantDueDay(array $row): int
{
    return max(1, min(31, (int)($row['due_day'] ?? 1)));
}

function tenantDateForMonth(int $day): string
{
    $today = new DateTimeImmutable('today');
    $first = $today->modify('first day of this month');
    $lastDay = (int)$first->format('t');

    $day = max(1, min($day, $lastDay));

    return $first->setDate(
        (int)$first->format('Y'),
        (int)$first->format('m'),
        $day
    )->format('Y-m-d');
}

/* -------------------------------------------------------
   PAYMENT STATUS
------------------------------------------------------- */

function tenantPaymentStatus(PDO $pdo, array $tenant): array
{
    $tenantId = (int)$tenant['tenant_id'];
    $dueDay = tenantDueDay($tenant);
    $dueDate = tenantDateForMonth($dueDay);

    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM payments
        WHERE tenant_id = ?
          AND status = 'Paid'
          AND payment_for = 'Monthly Rent'
          AND payment_date >= DATE_FORMAT(CURDATE(), '%Y-%m-01')
          AND payment_date < DATE_ADD(
              DATE_FORMAT(CURDATE(), '%Y-%m-01'),
              INTERVAL 1 MONTH
          )
    ");

    $stmt->execute([$tenantId]);

    $paid = (int)$stmt->fetchColumn() > 0;
    $today = date('Y-m-d');

    return [
        'dueDate' => $dueDate,
        'paymentStatus' => $paid
            ? 'Paid'
            : ($today > $dueDate ? 'Overdue' : 'Due')
    ];
}

/* -------------------------------------------------------
   TENANT FORMAT
------------------------------------------------------- */

function tenantFormat(PDO $pdo, array $row): array
{
    $payment = tenantPaymentStatus($pdo, $row);

    return [
        'id' => (int)$row['tenant_id'],
        'unitId' => (int)$row['unit_id'],
        'unitNumber' => (string)$row['unit_number'],
        'name' => $row['full_name'],
        'mobile' => $row['phone'],
        'email' => $row['email'],
        'moveInDate' => $row['move_in_date'],
        'moveOutDate' => $row['move_out_date'],
        'status' => $row['status'],
        'rent' => (float)$row['monthly_rent'],
        'monthlyRent' => (float)$row['monthly_rent'],
        'dueDay' => tenantDueDay($row),
        'dueDate' => $payment['dueDate'],
        'paymentStatus' => $payment['paymentStatus']
    ];
}

/* -------------------------------------------------------
   GET ONE TENANT
------------------------------------------------------- */

function getTenant(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare("
        SELECT t.*, u.unit_number
        FROM tenants t
        INNER JOIN units u ON u.unit_id = t.unit_id
        WHERE t.tenant_id = ?
        LIMIT 1
    ");

    $stmt->execute([$id]);

    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}

/* -------------------------------------------------------
   CHECK UNIT
------------------------------------------------------- */

function tenantUnitExists(PDO $pdo, int $unitId): bool
{
    $stmt = $pdo->prepare("
        SELECT unit_id
        FROM units
        WHERE unit_id = ?
        LIMIT 1
    ");

    $stmt->execute([$unitId]);

    return (bool)$stmt->fetchColumn();
}

/* -------------------------------------------------------
   UPDATE UNIT OCCUPANCY
------------------------------------------------------- */

function syncTenantUnitStatus(PDO $pdo, int $unitId): void
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM tenants
        WHERE unit_id = ?
          AND status = 'Active'
    ");

    $stmt->execute([$unitId]);

    $activeTenants = (int)$stmt->fetchColumn();

    $current = $pdo->prepare("
        SELECT status
        FROM units
        WHERE unit_id = ?
        LIMIT 1
    ");

    $current->execute([$unitId]);

    $currentStatus = $current->fetchColumn();

    if ($currentStatus === false || $currentStatus === 'Maintenance') {
        return;
    }

    if ($activeTenants > 0) {
        $newStatus = 'Occupied';
    } else {
        $newStatus = 'Vacant';
    }

    $update = $pdo->prepare("
        UPDATE units
        SET status = ?
        WHERE unit_id = ?
    ");

    $update->execute([$newStatus, $unitId]);
}

/* -------------------------------------------------------
   VALIDATE TENANT INPUT
------------------------------------------------------- */

function validateTenantInput(array $data): array
{
    $name = trim((string)($data['name'] ?? ''));
    $mobile = trim((string)($data['mobile'] ?? ''));
    $email = trim((string)($data['email'] ?? ''));
    $unitId = (int)($data['unitId'] ?? 0);

    $rent = $data['rent'] ?? $data['monthlyRent'] ?? 0;
    $dueDay = filter_var(
        $data['dueDay'] ?? null,
        FILTER_VALIDATE_INT
    );

    if (
        $name === '' ||
        $mobile === '' ||
        $email === '' ||
        $unitId < 1
    ) {
        tenantRespond([
            'error' => 'Please complete all tenant fields.'
        ], 422);
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        tenantRespond([
            'error' => 'Enter a valid email address.'
        ], 422);
    }

    if (!is_numeric($rent) || !is_finite((float)$rent) || (float)$rent <= 0) {
        tenantRespond([
            'error' => 'Enter a valid monthly rent greater than zero.'
        ], 422);
    }

    if ($dueDay === false || $dueDay < 1 || $dueDay > 31) {
        tenantRespond([
            'error' => 'Enter a valid due day between 1 and 31.'
        ], 422);
    }

    return [
        'name' => $name,
        'mobile' => $mobile,
        'email' => $email,
        'unitId' => $unitId,
        'rent' => (float)$rent,
        'dueDay' => $dueDay
    ];
}

/* -------------------------------------------------------
   MAIN API
------------------------------------------------------- */

try {
    global $pdo;

    if (!$pdo instanceof PDO) {
        tenantRespond([
            'error' => 'Database connection unavailable.'
        ], 500);
    }

    /* GET TENANTS */

    if ($method === 'GET') {

        if ($action === 'get' || isset($_GET['id'])) {
            $id = (int)($_GET['id'] ?? 0);

            if ($id < 1) {
                tenantRespond([
                    'error' => 'Valid tenant ID required.'
                ], 400);
            }

            $row = getTenant($pdo, $id);

            if (!$row) {
                tenantRespond([
                    'error' => 'Tenant not found.'
                ], 404);
            }

            tenantRespond(tenantFormat($pdo, $row));
        }

        $stmt = $pdo->query("
            SELECT t.*, u.unit_number
            FROM tenants t
            INNER JOIN units u ON u.unit_id = t.unit_id
            ORDER BY t.tenant_id DESC
        ");

        $result = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[] = tenantFormat($pdo, $row);
        }

        tenantRespond($result);
    }

    /* ADD TENANT */

    if ($method === 'POST') {
        $data = validateTenantInput(tenantInput());

        if (!tenantUnitExists($pdo, $data['unitId'])) {
            tenantRespond([
                'error' => 'Selected unit does not exist.'
            ], 404);
        }

        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            INSERT INTO tenants (
                unit_id,
                full_name,
                phone,
                email,
                monthly_rent,
                due_day,
                move_in_date,
                status
            )
            VALUES (?, ?, ?, ?, ?, ?, CURDATE(), 'Active')
        ");

        $stmt->execute([
            $data['unitId'],
            $data['name'],
            $data['mobile'],
            $data['email'],
            $data['rent'],
            $data['dueDay']
        ]);

        $id = (int)$pdo->lastInsertId();

        syncTenantUnitStatus($pdo, $data['unitId']);

        $pdo->commit();

        $row = getTenant($pdo, $id);

        tenantRespond([
            'success' => true,
            'message' => 'Tenant added successfully.',
            'id' => $id,
            'tenant' => $row ? tenantFormat($pdo, $row) : null
        ], 201);
    }

    /* UPDATE TENANT */

    if ($method === 'PUT') {
        $data = validateTenantInput(tenantInput());

        $id = (int)($_GET['id'] ?? ($_GET['tenant_id'] ?? 0));

        if ($id < 1) {
            $input = tenantInput();
            $id = (int)($input['id'] ?? $input['tenantId'] ?? 0);
            $data = validateTenantInput($input);
        }

        if ($id < 1) {
            tenantRespond([
                'error' => 'Valid tenant ID required.'
            ], 400);
        }

        $old = getTenant($pdo, $id);

        if (!$old) {
            tenantRespond([
                'error' => 'Tenant not found.'
            ], 404);
        }

        if (!tenantUnitExists($pdo, $data['unitId'])) {
            tenantRespond([
                'error' => 'Selected unit does not exist.'
            ], 404);
        }

        $oldUnitId = (int)$old['unit_id'];

        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            UPDATE tenants
            SET
                unit_id = ?,
                full_name = ?,
                phone = ?,
                email = ?,
                monthly_rent = ?,
                due_day = ?
            WHERE tenant_id = ?
        ");

        $stmt->execute([
            $data['unitId'],
            $data['name'],
            $data['mobile'],
            $data['email'],
            $data['rent'],
            $data['dueDay'],
            $id
        ]);

        syncTenantUnitStatus($pdo, $oldUnitId);

        if ($oldUnitId !== $data['unitId']) {
            syncTenantUnitStatus($pdo, $data['unitId']);
        }

        $pdo->commit();

        $row = getTenant($pdo, $id);

        tenantRespond([
            'success' => true,
            'message' => 'Tenant updated successfully.',
            'tenant' => $row ? tenantFormat($pdo, $row) : null
        ]);
    }

    /* MARK TENANT AS MOVED OUT */

    if ($method === 'DELETE') {
        $id = (int)($_GET['id'] ?? 0);

        if ($id < 1) {
            tenantRespond([
                'error' => 'Valid tenant ID required.'
            ], 400);
        }

        $old = getTenant($pdo, $id);

        if (!$old) {
            tenantRespond([
                'error' => 'Tenant not found.'
            ], 404);
        }

        $unitId = (int)$old['unit_id'];

        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            UPDATE tenants
            SET
                status = 'Moved Out',
                move_out_date = CURDATE()
            WHERE tenant_id = ?
        ");

        $stmt->execute([$id]);

        syncTenantUnitStatus($pdo, $unitId);

        $pdo->commit();

        tenantRespond([
            'success' => true,
            'message' => 'Tenant marked as moved out.'
        ]);
    }

    tenantRespond([
        'error' => 'Method not allowed.'
    ], 405);

} catch (Throwable $e) {

    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('Tenants API error: ' . $e->getMessage());

    tenantRespond([
        'error' => 'Unable to process tenant request.'
    ], 500);
}
