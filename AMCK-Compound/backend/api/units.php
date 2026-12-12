<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
requireAuth();

header('Content-Type: application/json; charset=utf-8');

$method = $_SERVER['REQUEST_METHOD'] ?? '';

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
    return max(0, min(99, (int)$value));
}

function yesNoValue(mixed $value): int {
    return in_array(
        strtolower(trim((string)$value)),
        ['1', 'yes', 'true', 'on'],
        true
    ) ? 1 : 0;
}

function loadTenantsGrouped(PDO $pdo): array {
    $stmt = $pdo->query("
        SELECT
            tenant_id,
            unit_id,
            full_name,
            phone,
            email,
            move_in_date,
            monthly_rent,
            due_day,
            status
        FROM tenants
        ORDER BY full_name ASC
    ");

    $grouped = [];

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $tenant) {
        if ($tenant['unit_id'] === null) {
            continue;
        }

        $grouped[(int)$tenant['unit_id']][] = [
            'id' => (int)$tenant['tenant_id'],
            'unitId' => (int)$tenant['unit_id'],
            'name' => $tenant['full_name'],
            'mobile' => $tenant['phone'],
            'email' => $tenant['email'],
            'moveInDate' => $tenant['move_in_date'],
            'rent' => (float)$tenant['monthly_rent'],
            'monthlyRent' => (float)$tenant['monthly_rent'],
            'dueDay' => (int)$tenant['due_day'],
            'status' => $tenant['status']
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

function hydrateUnit(
    array $unit,
    array $tenants = [],
    array $payment = []
): array {
    $status = strtolower(trim((string)$unit['status']));
    $lastPaidOn = $payment['last_paid_on'] ?? null;

    $rent = 0.0;
    $balance = 0.0;
    $cyclesDue = 0;
    $dueDate = null;
    $paymentStatus = null;

    $activeTenants = array_values(array_filter(
        $tenants,
        static fn(array $tenant): bool =>
            strtolower((string)($tenant['status'] ?? '')) === 'active'
    ));

    foreach ($activeTenants as $tenant) {
        $rent += (float)($tenant['monthlyRent'] ?? 0);
    }

    $isOccupied = $status === 'occupied' && !empty($activeTenants);

    if ($isOccupied) {
        $today = new DateTimeImmutable('today');
        $statuses = [];
        $dueDates = [];

        foreach ($activeTenants as $tenant) {
            $dueDay = max(
                1,
                min(31, (int)($tenant['dueDay'] ?? 1))
            );

            $month = $today->modify('first day of this month');
            $actualDueDay = min(
                $dueDay,
                (int)$month->format('t')
            );

            $due = $month->setDate(
                (int)$month->format('Y'),
                (int)$month->format('m'),
                $actualDueDay
            );

            $dueDates[] = $due->format('Y-m-d');

            $statuses[] = $today > $due
                ? 'Overdue'
                : 'Due';

            $balance += (float)($tenant['monthlyRent'] ?? 0);
            $cyclesDue++;
        }

        sort($dueDates);
        $dueDate = $dueDates[0] ?? null;

        $paymentStatus = in_array('Overdue', $statuses, true)
            ? 'Overdue'
            : 'Due';
    }

    return [
        'id' => (int)$unit['unit_id'],
        'number' => (string)$unit['unit_number'],

        // Apartment details
        'floors' => (int)$unit['number_of_stories'],
        'bedrooms' => (int)$unit['number_of_rooms'],
        'bathrooms' => (int)$unit['number_of_bathroom'],

        'numberOfStories' => (int)$unit['number_of_stories'],
        'numberOfRooms' => (int)$unit['number_of_rooms'],
        'numberOfBathrooms' => (int)$unit['number_of_bathroom'],

        'hasSink' => (bool)$unit['has_sink'],
        'hasBathroom' => (int)$unit['number_of_bathroom'],
        'hasLaundryArea' => (bool)$unit['has_laundry_area'],

        'notes' => $unit['description'] ?? '',
        'description' => $unit['description'] ?? '',

        // Rent and payment information
        'rent' => round($rent, 2),
        'monthlyRent' => round($rent, 2),
        'dueDay' => (int)$unit['due_day'],
        'dueDate' => $dueDate,
        'lastPaidOn' => $lastPaidOn,
        'cyclesDue' => $cyclesDue,
        'balance' => round($balance, 2),
        'paymentStatus' => $paymentStatus,

        // Occupancy
        'occupancy' => $status,
        'status' => $unit['status'],

        // Tenants
        'tenants' => $tenants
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
        SELECT *
        FROM units
        ORDER BY CAST(unit_number AS UNSIGNED), unit_number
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

    if (
        $number === '' ||
        !preg_match('/^[0-9]{1,2}$/', $number) ||
        (int)$number < 1
    ) {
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

    $floors = validNumber($data['floors'] ?? 1);
    $bedrooms = validNumber($data['bedrooms'] ?? 1);
    $bathrooms = validNumber($data['bathrooms'] ?? 0);

    $hasSink = yesNoValue($data['hasSink'] ?? 0);
    $hasLaundry = yesNoValue($data['hasLaundryArea'] ?? 0);

    $status = getStatus((string)($data['occupancy'] ?? 'vacant'));
    $notes = trim((string)($data['notes'] ?? ''));

    $insert = $pdo->prepare("
        INSERT INTO units (
            unit_number,
            number_of_stories,
            number_of_rooms,
            number_of_bathroom,
            has_sink,
            has_laundry_area,
            monthly_rent,
            due_day,
            status,
            description
        ) VALUES (
            :number,
            :stories,
            :rooms,
            :bathroom,
            :sink,
            :laundry,
            0,
            1,
            :status,
            :description
        )
    ");

    $insert->execute([
        'number' => $number,
        'stories' => $floors,
        'rooms' => $bedrooms,
        'bathroom' => $bathrooms,
        'sink' => $hasSink,
        'laundry' => $hasLaundry,
        'status' => $status,
        'description' => $notes
    ]);

    $id = (int)$pdo->lastInsertId();
    $created = findUnit($pdo, $id);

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

    /* Update occupancy */
    if ($action === 'occupancy') {
        $status = getStatus(
            (string)($data['occupancy'] ?? 'vacant')
        );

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

    /* Update unit details */
    else {
        $number = trim((string)(
            $data['number'] ?? $unit['unit_number']
        ));

        if (
            $number === '' ||
            !preg_match('/^[0-9]{1,2}$/', $number) ||
            (int)$number < 1
        ) {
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
            ? validNumber($data['bathrooms'])
            : (int)$unit['number_of_bathroom'];

        $hasSink = array_key_exists('hasSink', $data)
            ? yesNoValue($data['hasSink'])
            : (int)$unit['has_sink'];

        $hasLaundry = array_key_exists('hasLaundryArea', $data)
            ? yesNoValue($data['hasLaundryArea'])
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
                number_of_bathroom = :bathroom,
                has_sink = :sink,
                has_laundry_area = :laundry,
                description = :description
            WHERE unit_id = :id
        ");

        $stmt->execute([
            'number' => $number,
            'stories' => $floors,
            'rooms' => $bedrooms,
            'bathroom' => $bathrooms,
            'sink' => $hasSink,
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
        $ids = [(int)$_GET['id'];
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
        respond([
            'error' => 'One or more units were not found.'
        ], 404);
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
