<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
requireAuth();

header('Content-Type: application/json; charset=utf-8');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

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

function loadTenantsGrouped(PDO $pdo): array {
    $stmt = $pdo->query("
        SELECT tenant_id, unit_id, full_name, phone, email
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
            'email' => $tenant['email']
        ];
    }

    return $grouped;
}

function hydrateUnit(
    array $unit,
    array $tenants = []
): array {
    $status = strtolower((string)$unit['status']);

    return [
        'id' => (int)$unit['unit_id'],
        'number' => $unit['unit_number'],

        'floors' => (int)$unit['number_of_stories'],
        'bedrooms' => (int)$unit['number_of_rooms'],
        'bathrooms' => (int)$unit['has_bathroom'],

        'notes' => $unit['description'] ?? '',

        'rent' => (float)$unit['monthly_rent'],

        'dueDay' => 1,
        'occupancy' => $status,
        'dueDate' => null,
        'lastPaidOn' => null,

        'tenants' => $tenants,

        'cyclesDue' => 0,
        'balance' => 0,

        'paymentStatus' => null,

        'numberOfStories' => (int)$unit['number_of_stories'],
        'numberOfRooms' => (int)$unit['number_of_rooms'],
        'hasSink' => (bool)$unit['has_sink'],
        'hasBathroom' => (bool)$unit['has_bathroom'],
        'hasLaundryArea' => (bool)$unit['has_laundry_area'],

        'status' => $unit['status'],
        'monthlyRent' => (float)$unit['monthly_rent'],
        'description' => $unit['description'] ?? ''
    ];
}

function findUnit(PDO $pdo, int $id): array|false {
    $stmt = $pdo->prepare("
        SELECT * FROM units WHERE unit_id = :id
    ");

    $stmt->execute(['id' => $id]);

    return $stmt->fetch(PDO::FETCH_ASSOC);
}

function validNumber(mixed $value): int {
    return max(0, (int)$value);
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

        respond([
            'unit' => hydrateUnit(
                $unit,
                $groupedTenants[$id] ?? []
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

        $units[] = hydrateUnit(
            $unit,
            $groupedTenants[$unitId] ?? []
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
        respond(['error' => 'Unit number must be a number from 1 to 99.'], 400);
    }

    $duplicate = $pdo->prepare("
        SELECT unit_id FROM units
        WHERE CAST(unit_number AS UNSIGNED) = :number
    ");
    $duplicate->execute(['number' => (int)$number]);

    $duplicate->execute(['number' => $number]);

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
            status,
            description
        )
        VALUES (
            :number,
            :stories,
            :rooms,
            :sink,
            :bathroom,
            :laundry,
            :rent,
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

    /* Update rent */
    elseif ($action === 'rent') {
        $rent = (float)($data['rent'] ?? $unit['monthly_rent']);

        if (!is_finite($rent) || $rent < 0) {
            respond(['error' => 'Enter a valid rent amount.'], 400);
        }

        $stmt = $pdo->prepare("
            UPDATE units
            SET monthly_rent = :rent
            WHERE unit_id = :id
        ");

        $stmt->execute([
            'rent' => round($rent, 2),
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

        $duplicate = $pdo->prepare("
            SELECT unit_id FROM units
            WHERE CAST(unit_number AS UNSIGNED) = :number
            AND unit_id <> :id
        ");
        $duplicate->execute(['number' => (int)$number, 'id' => $id]);

        $duplicate->execute([
            'number' => $number,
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

    respond([
        'unit' => hydrateUnit(
            $updated,
            $groupedTenants[$id] ?? []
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