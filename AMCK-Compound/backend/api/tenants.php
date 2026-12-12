
<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

requireAuth();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

$method = $_SERVER['REQUEST_METHOD'] ?? '';
$action = $_GET['action'] ?? '';

if ($method !== 'GET') {
    requireAdmin();
}

function tenantRespond(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data);
    exit;
}

function tenantInput(): array {
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '{}', true);

    return is_array($data) ? $data : [];
}

function tenantDueDay(array $row): int {
    $day = (int)($row['due_day'] ?? 1);

    return max(1, min(31, $day));
}

function tenantDateForMonth(int $day): string {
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

function tenantPaymentStatus(PDO $pdo, array $tenant): array {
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

function tenantFormat(PDO $pdo, array $row): array {
    $payment = tenantPaymentStatus($pdo, $row);
    $dueDay = tenantDueDay($row);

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
        'dueDay' => $dueDay,
        'dueDate' => $payment['dueDate'],
        'paymentStatus' => $payment['paymentStatus']
    ];
}

function getTenant(PDO $pdo, int $id): ?array {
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

try {
    // Use the $pdo connection created by config/db.php.
    global $pdo;

    if (!$pdo instanceof PDO) {
        tenantRespond(['error' => 'Database connection unavailable.'], 500);
    }

    /* GET TENANTS */
    if ($method === 'GET') {
        if ($action === 'get' || isset($_GET['id'])) {
            $id = (int)($_GET['id'] ?? 0);

            if ($id < 1) {
                tenantRespond(['error' => 'Valid tenant ID required.'], 400);
            }

            $row = getTenant($pdo, $id);

            if (!$row) {
                tenantRespond(['error' => 'Tenant not found.'], 404);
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
        $data = tenantInput();

        $name = trim((string)($data['name'] ?? ''));
        $mobile = trim((string)($data['mobile'] ?? ''));
        $email = trim((string)($data['email'] ?? ''));
        $unitId = (int)($data['unitId'] ?? 0);
        $rent = (float)($data['rent'] ?? $data['monthlyRent'] ?? 0);
        $dueDay = (int)($data['dueDay'] ?? 0);

        if ($name === '' || $mobile === '' || $email === '' || $unitId < 1) {
            tenantRespond(['error' => 'Please complete all tenant fields.'], 422);
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            tenantRespond(['error' => 'Enter a valid email address.'], 422);
        }

        if ($rent < 0 || $dueDay < 1 || $dueDay > 31) {
            tenantRespond(['error' => 'Enter a valid rent and due day (1-31).'], 422);
        }

        $unitCheck = $pdo->prepare("
            SELECT unit_id
            FROM units
            WHERE unit_id = ?
            LIMIT 1
        ");

        $unitCheck->execute([$unitId]);

        if (!$unitCheck->fetch()) {
            tenantRespond(['error' => 'Selected unit does not exist.'], 404);
        }

        $stmt = $pdo->prepare("
            INSERT INTO tenants
                (unit_id, full_name, phone, email, monthly_rent, due_day,
                 move_in_date, status)
            VALUES (?, ?, ?, ?, ?, ?, CURDATE(), 'Active')
        ");

        $stmt->execute([
            $unitId,
            $name,
            $mobile,
            $email,
            $rent,
            $dueDay
        ]);

        $id = (int)$pdo->lastInsertId();

        $pdo->prepare("
            UPDATE units
            SET status = 'Occupied'
            WHERE unit_id = ?
        ")->execute([$unitId]);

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
        $data = tenantInput();
        $id = (int)($_GET['id'] ?? $data['id'] ?? 0);

        if ($id < 1) {
            tenantRespond(['error' => 'Valid tenant ID required.'], 400);
        }

        $old = getTenant($pdo, $id);

        if (!$old) {
            tenantRespond(['error' => 'Tenant not found.'], 404);
        }

        $name = trim((string)($data['name'] ?? ''));
        $mobile = trim((string)($data['mobile'] ?? ''));
        $email = trim((string)($data['email'] ?? ''));
        $unitId = (int)($data['unitId'] ?? 0);
        $rent = (float)($data['rent'] ?? $data['monthlyRent'] ?? 0);
        $dueDay = (int)($data['dueDay'] ?? 0);

        if ($name === '' || $mobile === '' || $email === '' || $unitId < 1) {
            tenantRespond(['error' => 'Please complete all tenant fields.'], 422);
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            tenantRespond(['error' => 'Enter a valid email address.'], 422);
        }

        if ($rent < 0 || $dueDay < 1 || $dueDay > 31) {
            tenantRespond(['error' => 'Enter a valid rent and due day (1-31).'], 422);
        }

        $unitCheck = $pdo->prepare("
            SELECT unit_id
            FROM units
            WHERE unit_id = ?
            LIMIT 1
        ");

        $unitCheck->execute([$unitId]);

        if (!$unitCheck->fetch()) {
            tenantRespond(['error' => 'Selected unit does not exist.'], 404);
        }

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
            $unitId,
            $name,
            $mobile,
            $email,
            $rent,
            $dueDay,
            $id
        ]);

        if ((int)$old['unit_id'] !== $unitId) {
            $pdo->prepare("
                UPDATE units
                SET status = 'Occupied'
                WHERE unit_id = ?
            ")->execute([$unitId]);
        }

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

        if ($id < 1 || !getTenant($pdo, $id)) {
            tenantRespond(['error' => 'Tenant not found.'], 404);
        }

        $pdo->prepare("
            UPDATE tenants
            SET status = 'Moved Out',
                move_out_date = CURDATE()
            WHERE tenant_id = ?
        ")->execute([$id]);

        tenantRespond([
            'success' => true,
            'message' => 'Tenant marked as moved out.'
        ]);
    }

    tenantRespond(['error' => 'Method not allowed.'], 405);

} catch (Throwable $e) {
    error_log('Tenants API error: ' . $e->getMessage());

    tenantRespond([
        'error' => 'Unable to process tenant request.'
    ], 500);
}
