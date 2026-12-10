<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
requireAuth();

header('Content-Type: application/json; charset=utf-8');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

/* Only admins can create, update, or delete units. */
if ($method !== 'GET') {
    requireAdmin();
}
function respond(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data);
    exit;
}

function getStatus(string $status): string {
    $status = strtolower(trim($status));

    if ($status === 'occupied') return 'Occupied';
    if ($status === 'maintenance') return 'Maintenance';

    return 'Vacant';
}

function validNumber(mixed $value): int {
    return max(0, (int)$value);
}

function loadTenantsGrouped(PDO $pdo): array {
    $stmt = $pdo->query("
        SELECT tenant_id, unit_id, full_name, phone, email, move_in_date
        FROM tenants
        ORDER BY full_name ASC
    ");

    $grouped = [];

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $tenant) {
        if ($tenant['unit_id'] === null) {
            continue;
        }

        $grouped[$tenant['unit_id']][] = [
            'id' => (int)$tenant['tenant_id'],
            'unitId' => (int)$tenant['unit_id'],
            'name' => $tenant['full_name'],
            'mobile' => $tenant['phone'],
            'email' => $tenant['email'],
            'moveInDate' => $tenant['move_in_date']
        ];
    }

    return $grouped;
}

function loadUnitPaymentSummary(PDO $pdo, int $unitId): array {
    $stmt = $pdo->prepare("
        SELECT
            MAX(
                CASE
                    WHEN p.status = 'Paid'
                    THEN p.payment_date
                    ELSE NULL
                END
            ) AS last_paid_on,

            MAX(
                CASE
                    WHEN p.status = 'Paid'
                     AND YEAR(p.payment_date) = YEAR(CURDATE())
                     AND MONTH(p.payment_date) = MONTH(CURDATE())
                    THEN p.payment_date
                    ELSE NULL
                END
            ) AS paid_this_month

        FROM payments p
        INNER JOIN tenants t
            ON t.tenant_id = p.tenant_id
        WHERE t.unit_id = :unit_id
          AND p.payment_for = 'Monthly Rent'
    ");

    $stmt->execute(['unit_id' => $unitId]);

    return $stmt->fetch(PDO::FETCH_ASSOC) ?: [
        'last_paid_on' => null,
        'paid_this_month' => null
    ];
}

function getMonthlyDueDate(int $dueDay, DateTimeImmutable $date): DateTimeImmutable {
    $dueDay = max(1, min(31, $dueDay));

    return $date->setDate(
        (int)$date->format('Y'),
        (int)$date->format('m'),
        min($dueDay, (int)$date->format('t'))
    );
}

function hydrateUnit(
    array $unit,
    array $tenants = [],
    array $payment = []
): array {
    $status = strtolower(trim((string)$unit['status']));
    $rent = (float)$unit['monthly_rent'];

    // The rent due day belongs to the unit, not the tenant move-in date.
    $dueDay = max(1, min(31, (int)($unit['due_day'] ?? 1)));
    $dueDate = null;
    $lastPaidOn = $payment['last_paid_on'] ?? null;
    $cyclesDue = 0;
    $balance = 0;
    $paymentStatus = null;

    $isOccupied = $status === 'occupied' && !empty($tenants);

    if ($isOccupied) {
        $today = new DateTimeImmutable('today');
        $currentMonth = $today->modify('first day of this month');

        $currentDueDate = getMonthlyDueDate($dueDay, $currentMonth);

        $paidThisMonth = !empty($payment['paid_this_month']);

        if ($paidThisMonth) {
            $nextMonth = $today->modify('first day of next month');

            $dueDate = getMonthlyDueDate($dueDay, $nextMonth);

            $balance = 0;
            $cyclesDue = 0;
            $paymentStatus = 'Paid';
        } else {
            $dueDate = $currentDueDate;

            $balance = $rent;
            $cyclesDue = 1;

            $paymentStatus = $today > $currentDueDate
                ? 'Overdue'
                : 'Due';
        }
    }

    return [
        'id' => (int)$unit['unit_id'],
        'number' => $unit['unit_number'],

        'floors' => (int)$unit['number_of_stories'],
        'bedrooms' => (int)$unit['number_of_rooms'],
        'bathrooms' => (int)$unit['has_bathroom'],

        'notes' => $unit['description'] ?? '',

        'rent' => $rent,

        'dueDay' => $dueDay,
        'occupancy' => $status,

        'dueDate' => $dueDate !== null
            ? $dueDate->format('Y-m-d')
            : null,

        'lastPaidOn' => $lastPaidOn,

        'tenants' => $tenants,

        'cyclesDue' => $cyclesDue,
        'balance' => $balance,

        'paymentStatus' => $paymentStatus,

        'numberOfStories' => (int)$unit['number_of_stories'],
        'numberOfRooms' => (int)$unit['number_of_rooms'],
        'hasSink' => (bool)$unit['has_sink'],
        'hasBathroom' => (bool)$unit['has_bathroom'],
        'hasLaundryArea' => (bool)$unit['has_laundry_area'],

        'status' => $unit['status'],
        'monthlyRent' => $rent,
        'description' => $unit['description'] ?? ''
    ];
}

function findUnit(PDO $pdo, int $id): array|false {
    $stmt = $pdo->prepare("
        SELECT *
        FROM units
        WHERE unit_id = :id
    ");

    $stmt->execute(['id' => $id]);

    return $stmt->fetch(PDO::FETCH_ASSOC);
}

/* GET: Retrieve units */
if ($method === 'GET') {
    $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

    $groupedTenants = loadTenantsGrouped($pdo);

    if ($id > 0) {
        $unit = findUnit($pdo, $id);

        if (!$unit) {
            respond(['error' => 'Unit not found.'], 404);
        }

        $payment = loadUnitPaymentSummary($pdo, $id);

        respond([
            'unit' => hydrateUnit(
                $unit,
                $groupedTenants[$id] ?? [],
                $payment
            )
        ]);
    }

    $stmt = $pdo->query("
        SELECT * FROM units
        ORDER BY CAST(unit_number AS UNSIGNED) ASC, unit_number ASC
    ");

    $units = [];

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $unit) {
        $unitId = (int)$unit['unit_id'];

        $payment = loadUnitPaymentSummary($pdo, $unitId);

        $units[] = hydrateUnit(
            $unit,
            $groupedTenants[$unitId] ?? [],
            $payment
        );
    }

    respond(['units' => $units]);
}

/* POST: Create unit */
if ($method === 'POST') {
    $data = readJsonInput();

    $number = trim((string)($data['number'] ?? ''));

    if ($number === '') {
        respond(['error' => 'Unit number is required.'], 400);
    }

    if (!preg_match('/^[0-9]{1,2}$/', $number) || (int)$number < 1) {
        respond([
            'error' => 'Unit number must be a number from 1 to 99.'
        ], 400);
    }

    $duplicate = $pdo->prepare("
        SELECT unit_id
        FROM units
        WHERE CAST(unit_number AS UNSIGNED) = :number
    ");

    $duplicate->execute(['number' => (int)$number]);

    if ($duplicate->fetch()) {
        respond([
            'error' => "Unit {$number} already exists."
        ], 409);
    }

    $rent = (float)($data['rent'] ?? 0);

    if (!is_finite($rent) || $rent < 0) {
        respond(['error' => 'Enter a valid rent amount.'], 400);
    }

    $floors = validNumber($data['floors'] ?? 1);
    $bedrooms = validNumber($data['bedrooms'] ?? 1);

    $bathrooms = !empty($data['bathrooms']) ? 1 : 0;
    $hasSink = !empty($data['hasSink']) ? 1 : 0;
    $hasLaundry = !empty($data['hasLaundryArea']) ? 1 : 0;

    $status = getStatus((string)($data['occupancy'] ?? 'vacant'));
    $notes = trim((string)($data['notes'] ?? ''));

    $insert = $pdo->prepare("
        INSERT INTO units (
            unit_number,
            number_of_stories,
            number_of_rooms,
            has_sink,
            has_bathroom,
            has_laundry_area,
            monthly_rent,
            due_day,
            status,
            description
        ) VALUES (
            :number,
            :stories,
            :rooms,
            :sink,
            :bathroom,
            :laundry,
            :rent,
            1,
            :status,
            :description
        )
    ");

    $insert->execute([
        'number' => $number,
        'stories' => $floors,
        'rooms' => $bedrooms,
        'sink' => $hasSink,
        'bathroom' => $bathrooms,
        'laundry' => $hasLaundry,
        'rent' => round($rent, 2),
        'status' => $status,
        'description' => $notes
    ]);

    $id = (int)$pdo->lastInsertId();
    $created = findUnit($pdo, $id);

    http_response_code(201);

    respond([
        'id' => $id,
        'unit' => hydrateUnit($created),
        'message' => 'Unit created successfully.'
    ], 201);
}

/* PUT/PATCH: Update unit */
if ($method === 'PUT' || $method === 'PATCH') {
    $data = readJsonInput();

    $id = (int)($data['id'] ?? ($_GET['id'] ?? 0));

    if ($id <= 0) {
        respond(['error' => 'Valid unit ID is required.'], 400);
    }

    $unit = findUnit($pdo, $id);

    if (!$unit) {
        respond(['error' => 'Unit not found.'], 404);
    }

    $action = $data['action'] ?? 'details';

    /* Update occupancy/status */
    if ($action === 'occupancy') {
        $status = getStatus((string)($data['occupancy'] ?? 'vacant'));

        $stmt = $pdo->prepare("
            UPDATE units
            SET status = :status
            WHERE unit_id = :id
        ");

        $stmt->execute([
            'status' => $status,
            'id' => $id
        ]);
    }

    /* Update rent amount and monthly due day */
    elseif ($action === 'rent') {
        $rentRaw = $data['rent'] ?? $unit['monthly_rent'];
        $rent = filter_var($rentRaw, FILTER_VALIDATE_FLOAT);

        if ($rent === false || !is_finite((float)$rent) || (float)$rent < 0) {
            respond(['error' => 'Enter a valid rent amount.'], 400);
        }

        $storedDueDay = max(1, min(31, (int)($unit['due_day'] ?? 1)));
        $hasDueDay = array_key_exists('dueDay', $data);
        $dueDay = $hasDueDay ? (int)$data['dueDay'] : $storedDueDay;

        // The UI sends both fields. Detect which one the user actually changed:
        // a changed dueDay wins; otherwise a changed dueDate supplies the day.
        $dueDateInput = trim((string)($data['dueDate'] ?? ''));
        if ($dueDateInput !== '') {
            $parsedDueDate = DateTimeImmutable::createFromFormat('!Y-m-d', $dueDateInput);
            if (!$parsedDueDate || $parsedDueDate->format('Y-m-d') !== $dueDateInput) {
                respond(['error' => 'Enter a valid next due date.'], 400);
            }

            if (!$hasDueDay || $dueDay === $storedDueDay) {
                $dueDay = (int)$parsedDueDate->format('d');
            }
        }

        if ($dueDay < 1 || $dueDay > 31) {
            respond(['error' => 'Due day must be a number from 1 to 31.'], 400);
        }

        $stmt = $pdo->prepare("
            UPDATE units
            SET monthly_rent = :rent,
                due_day = :due_day
            WHERE unit_id = :id
        ");

        $stmt->execute([
            'rent' => round((float)$rent, 2),
            'due_day' => $dueDay,
            'id' => $id
        ]);
    }

    /* Update unit details */
    else {
        $number = trim((string)(
            $data['number'] ?? $unit['unit_number']
        ));

        if ($number === '') {
            respond(['error' => 'Unit number is required.'], 400);
        }

        if (!preg_match('/^[0-9]{1,2}$/', $number) || (int)$number < 1) {
            respond([
                'error' => 'Unit number must be a number from 1 to 99.'
            ], 400);
        }

        $duplicate = $pdo->prepare("
            SELECT unit_id
            FROM units
            WHERE CAST(unit_number AS UNSIGNED) = :number
              AND unit_id <> :id
        ");

        $duplicate->execute([
            'number' => (int)$number,
            'id' => $id
        ]);

        if ($duplicate->fetch()) {
            respond([
                'error' => "Unit {$number} already exists."
            ], 409);
        }

        $floors = validNumber(
            $data['floors'] ?? $unit['number_of_stories']
        );

        $bedrooms = validNumber(
            $data['bedrooms'] ?? $unit['number_of_rooms']
        );

        $bathrooms = array_key_exists('bathrooms', $data)
            ? (!empty($data['bathrooms']) ? 1 : 0)
            : (int)$unit['has_bathroom'];

        $hasSink = array_key_exists('hasSink', $data)
            ? (!empty($data['hasSink']) ? 1 : 0)
            : (int)$unit['has_sink'];

        $hasLaundry = array_key_exists('hasLaundryArea', $data)
            ? (!empty($data['hasLaundryArea']) ? 1 : 0)
            : (int)$unit['has_laundry_area'];

        $notes = (string)(
            $data['notes'] ?? $unit['description'] ?? ''
        );

        $stmt = $pdo->prepare("
            UPDATE units
            SET
                unit_number = :number,
                number_of_stories = :stories,
                number_of_rooms = :rooms,
                has_sink = :sink,
                has_bathroom = :bathroom,
                has_laundry_area = :laundry,
                description = :description
            WHERE unit_id = :id
        ");

        $stmt->execute([
            'number' => $number,
            'stories' => $floors,
            'rooms' => $bedrooms,
            'sink' => $hasSink,
            'bathroom' => $bathrooms,
            'laundry' => $hasLaundry,
            'description' => $notes,
            'id' => $id
        ]);
    }

    $updated = findUnit($pdo, $id);
    $groupedTenants = loadTenantsGrouped($pdo);
    $payment = loadUnitPaymentSummary($pdo, $id);

    respond([
        'unit' => hydrateUnit(
            $updated,
            $groupedTenants[$id] ?? [],
            $payment
        ),
        'message' => 'Unit updated successfully.'
    ]);
}

/* DELETE: Delete vacant units only */
if ($method === 'DELETE') {
    $data = readJsonInput();

    $ids = [];

    if (!empty($data['ids']) && is_array($data['ids'])) {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $data['ids']),
            static fn($id) => $id > 0
        )));
    } elseif (!empty($_GET['id'])) {
        $ids = [(int)$_GET['id']];
    } elseif (!empty($data['id'])) {
        $ids = [(int)$data['id']];
    }

    if (empty($ids)) {
        respond(['error' => 'Unit ID(s) required.'], 400);
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));

    $check = $pdo->prepare("
        SELECT unit_id, status
        FROM units
        WHERE unit_id IN ($placeholders)
    ");

    $check->execute($ids);

    $found = $check->fetchAll(PDO::FETCH_ASSOC);

    if (count($found) !== count($ids)) {
        respond(['error' => 'One or more units were not found.'], 404);
    }

    foreach ($found as $row) {
        if ($row['status'] !== 'Vacant') {
            respond([
                'error' => 'Only vacant units can be deleted.'
            ], 400);
        }
    }

    $delete = $pdo->prepare("
        DELETE FROM units
        WHERE unit_id IN ($placeholders)
    ");

    $delete->execute($ids);

    respond([
        'deleted' => $delete->rowCount(),
        'message' => 'Unit(s) deleted successfully.'
    ]);
}

respond(['error' => 'Method not allowed.'], 405);
