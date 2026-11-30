
<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

requireAuth();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$today = (new DateTimeImmutable('today'))->format('Y-m-d');
$todayObj = new DateTimeImmutable($today);
$currentMonth = substr($today, 0, 7);

function generateUnitId(): string {
    return 'u' . bin2hex(random_bytes(6));
}

function buildNextOccurrence(int $dueDay, string $fromIso): string {
    $dueDay = max(1, min(31, $dueDay));
    $from = new DateTimeImmutable(substr($fromIso, 0, 10));

    $thisMonth = $from->setDate(
        (int)$from->format('Y'),
        (int)$from->format('m'),
        min($dueDay, (int)$from->format('t'))
    )->format('Y-m-d');

    if ($thisMonth >= $from->format('Y-m-d')) {
        return $thisMonth;
    }

    $nextMonth = $from->modify('first day of next month');

    return $nextMonth->setDate(
        (int)$nextMonth->format('Y'),
        (int)$nextMonth->format('m'),
        min($dueDay, (int)$nextMonth->format('t'))
    )->format('Y-m-d');
}

function hydrateUnit(
    array $u,
    array $unitTenants,
    DateTimeImmutable $todayObj,
    string $currentMonth
): array {
    $isOccupied = ($u['occupancy'] === 'occupied');
    $cyclesDue = 0;
    $status = null;

    if ($isOccupied && !empty($u['due_date'])) {
        $cursor = new DateTimeImmutable((string)$u['due_date']);
        $dueDay = max(1, min(31, (int)$u['due_day']));

        while ($cursor < $todayObj && $cyclesDue < 600) {
            $cyclesDue++;
            $nextMonth = $cursor->modify('first day of next month');

            $cursor = $nextMonth->setDate(
                (int)$nextMonth->format('Y'),
                (int)$nextMonth->format('m'),
                min($dueDay, (int)$nextMonth->format('t'))
            );
        }

        if ($cyclesDue > 0) {
            $status = 'Overdue';
        } elseif (
            !empty($u['last_paid_on']) &&
            substr((string)$u['last_paid_on'], 0, 7) === $currentMonth
        ) {
            $status = 'Paid';
        } else {
            $status = 'Pending';
        }
    }

    return [
        'id' => $u['id'],
        'number' => $u['number'],
        'floors' => $u['floors'] !== null ? (int)$u['floors'] : null,
        'bedrooms' => $u['bedrooms'] !== null ? (int)$u['bedrooms'] : null,
        'bathrooms' => $u['bathrooms'] !== null ? (int)$u['bathrooms'] : null,
        'notes' => $u['notes'] ?? '',
        'rent' => (float)$u['rent'],
        'dueDay' => (int)$u['due_day'],
        'occupancy' => $u['occupancy'],
        'dueDate' => $u['due_date'],
        'lastPaidOn' => $u['last_paid_on'],
        'tenants' => $unitTenants,
        'cyclesDue' => $cyclesDue,
        'balance' => round($cyclesDue * (float)$u['rent'], 2),
        'paymentStatus' => $status
    ];
}

function loadTenantsGrouped(PDO $pdo): array {
    $stmt = $pdo->query("
        SELECT * FROM tenants
        ORDER BY first_name ASC, last_name ASC
    ");

    $grouped = [];

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $grouped[$t['unit_id']][] = [
            'id' => $t['id'],
            'unitId' => $t['unit_id'],
            'name' => trim($t['first_name'] . ' ' . $t['last_name']),
            'mobile' => $t['phone'],
            'email' => $t['email']
        ];
    }

    return $grouped;
}

/* GET: Retrieve units */
if ($method === 'GET') {
    $id = $_GET['id'] ?? null;
    $groupedTenants = loadTenantsGrouped($pdo);

    if ($id) {
        $stmt = $pdo->prepare("SELECT * FROM units WHERE id = :id");
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();

        if (!$row) {
            http_response_code(404);
            echo json_encode(['error' => 'Unit not found.']);
            exit;
        }

        $unit = hydrateUnit(
            $row,
            $groupedTenants[$row['id']] ?? [],
            $todayObj,
            $currentMonth
        );

        echo json_encode(['unit' => $unit]);
        exit;
    }

    $rows = $pdo->query("SELECT * FROM units")->fetchAll();

    usort(
        $rows,
        static fn(array $a, array $b): int =>
            strnatcasecmp((string)$a['number'], (string)$b['number'])
    );

    $units = [];

    foreach ($rows as $row) {
        $units[] = hydrateUnit(
            $row,
            $groupedTenants[$row['id']] ?? [],
            $todayObj,
            $currentMonth
        );
    }

    echo json_encode(['units' => $units]);
    exit;
}

/* POST: Create unit */
if ($method === 'POST') {
    $data = readJsonInput();
    $number = trim((string)($data['number'] ?? ''));

    if ($number === '') {
        http_response_code(400);
        echo json_encode(['error' => 'Unit number is required.']);
        exit;
    }

    $dupStmt = $pdo->prepare(
        "SELECT id FROM units WHERE LOWER(number) = LOWER(:number)"
    );
    $dupStmt->execute(['number' => $number]);

    if ($dupStmt->fetch()) {
        http_response_code(409);
        echo json_encode(['error' => "Unit {$number} already exists."]);
        exit;
    }

    $rent = isset($data['rent']) && $data['rent'] !== ''
        ? (float)$data['rent']
        : 0.0;

    $dueDay = isset($data['dueDay']) && $data['dueDay'] !== ''
        ? (int)$data['dueDay']
        : 1;

    if (!is_finite($rent) || $rent < 0) {
        http_response_code(400);
        echo json_encode(['error' => 'Enter a valid rent amount.']);
        exit;
    }

    if ($dueDay < 1 || $dueDay > 31) {
        http_response_code(400);
        echo json_encode(['error' => 'Due day must be a whole number from 1 to 31.']);
        exit;
    }

    $occupancy = (($data['occupancy'] ?? 'vacant') === 'occupied')
        ? 'occupied'
        : 'vacant';

    $dueDate = ($occupancy === 'occupied')
        ? buildNextOccurrence($dueDay, $today)
        : null;

    $floors = (isset($data['floors']) && $data['floors'] !== '')
        ? max(0, (int)$data['floors'])
        : null;

    $bedrooms = (isset($data['bedrooms']) && $data['bedrooms'] !== '')
        ? max(0, (int)$data['bedrooms'])
        : null;

    $bathrooms = (isset($data['bathrooms']) && $data['bathrooms'] !== '')
        ? max(0, (int)$data['bathrooms'])
        : null;

    $notes = trim((string)($data['notes'] ?? ''));

    $id = generateUnitId();

    $insert = $pdo->prepare("
        INSERT INTO units (
            id, number, floors, bedrooms, bathrooms, notes,
            rent, due_day, occupancy, due_date, last_paid_on
        )
        VALUES (
            :id, :number, :floors, :bedrooms, :bathrooms, :notes,
            :rent, :due_day, :occupancy, :due_date, NULL
        )
    ");

    $insert->execute([
        'id' => $id,
        'number' => $number,
        'floors' => $floors,
        'bedrooms' => $bedrooms,
        'bathrooms' => $bathrooms,
        'notes' => $notes,
        'rent' => round($rent, 2),
        'due_day' => $dueDay,
        'occupancy' => $occupancy,
        'due_date' => $dueDate
    ]);

    $createdStmt = $pdo->prepare("SELECT * FROM units WHERE id = :id");
    $createdStmt->execute(['id' => $id]);
    $createdRow = $createdStmt->fetch();

    http_response_code(201);

    echo json_encode([
        'id' => $id,
        'unit' => hydrateUnit($createdRow, [], $todayObj, $currentMonth),
        'message' => 'Unit created.'
    ]);

    exit;
}

/* PUT/PATCH: Update unit */
if ($method === 'PUT' || $method === 'PATCH') {
    $data = readJsonInput();
    $id = (string)($data['id'] ?? ($_GET['id'] ?? ''));

    if ($id === '') {
        http_response_code(400);
        echo json_encode(['error' => 'Unit ID is required.']);
        exit;
    }

    $findStmt = $pdo->prepare("SELECT * FROM units WHERE id = :id");
    $findStmt->execute(['id' => $id]);
    $unit = $findStmt->fetch();

    if (!$unit) {
        http_response_code(404);
        echo json_encode(['error' => 'Unit not found.']);
        exit;
    }

    $action = $data['action'] ?? 'details';

    if ($action === 'occupancy') {
        $target = (($data['occupancy'] ?? '') === 'occupied')
            ? 'occupied'
            : 'vacant';

        if ($target === 'vacant') {
            $delTenants = $pdo->prepare(
                "DELETE FROM tenants WHERE unit_id = :unit_id"
            );
            $delTenants->execute(['unit_id' => $id]);

            $upd = $pdo->prepare("
                UPDATE units
                SET occupancy = 'vacant',
                    due_date = NULL,
                    last_paid_on = NULL
                WHERE id = :id
            ");

            $upd->execute(['id' => $id]);
        } else {
            $dueDate = buildNextOccurrence((int)$unit['due_day'], $today);

            $upd = $pdo->prepare("
                UPDATE units
                SET occupancy = 'occupied',
                    due_date = :due_date,
                    last_paid_on = NULL
                WHERE id = :id
            ");

            $upd->execute([
                'due_date' => $dueDate,
                'id' => $id
            ]);
        }
    } elseif ($action === 'rent') {
        $rent = (float)($data['rent'] ?? $unit['rent']);
        $dueDay = (int)($data['dueDay'] ?? $unit['due_day']);
        $newDate = trim((string)($data['dueDate'] ?? ''));

        if (!is_finite($rent) || $rent < 0) {
            http_response_code(400);
            echo json_encode(['error' => 'Enter a valid rent amount.']);
            exit;
        }

        if ($dueDay < 1 || $dueDay > 31) {
            http_response_code(400);
            echo json_encode(['error' => 'Due day must be a whole number from 1 to 31.']);
            exit;
        }

        $dueDate = $unit['due_date'];

        if (!empty($dueDate) && $newDate !== '' && $newDate !== $dueDate) {
            $dt = DateTimeImmutable::createFromFormat('Y-m-d', $newDate);

            if (!$dt || $dt->format('Y-m-d') !== $newDate) {
                http_response_code(400);
                echo json_encode(['error' => 'Enter a valid due date.']);
                exit;
            }

            $dueDate = $newDate;
            $dueDay = (int)$dt->format('j');
        } elseif ($dueDay !== (int)$unit['due_day'] && !empty($dueDate)) {
            $cur = new DateTimeImmutable((string)$dueDate);

            $dueDate = $cur->setDate(
                (int)$cur->format('Y'),
                (int)$cur->format('m'),
                min($dueDay, (int)$cur->format('t'))
            )->format('Y-m-d');
        }

        $upd = $pdo->prepare("
            UPDATE units
            SET rent = :rent,
                due_day = :due_day,
                due_date = :due_date
            WHERE id = :id
        ");

        $upd->execute([
            'rent' => round($rent, 2),
            'due_day' => $dueDay,
            'due_date' => $dueDate,
            'id' => $id
        ]);
    } else {
        $number = trim((string)($data['number'] ?? ''));

        if ($number === '') {
            http_response_code(400);
            echo json_encode(['error' => 'Unit number is required.']);
            exit;
        }

        $dupStmt = $pdo->prepare("
            SELECT id FROM units
            WHERE LOWER(number) = LOWER(:number) AND id <> :id
        ");

        $dupStmt->execute([
            'number' => $number,
            'id' => $id
        ]);

        if ($dupStmt->fetch()) {
            http_response_code(409);
            echo json_encode(['error' => "Unit {$number} already exists."]);
            exit;
        }

        $floors = (isset($data['floors']) && $data['floors'] !== '')
            ? max(0, (int)$data['floors'])
            : null;

        $bedrooms = (isset($data['bedrooms']) && $data['bedrooms'] !== '')
            ? max(0, (int)$data['bedrooms'])
            : null;

        $bathrooms = (isset($data['bathrooms']) && $data['bathrooms'] !== '')
            ? max(0, (int)$data['bathrooms'])
            : null;

        $notes = trim((string)($data['notes'] ?? ''));

        $upd = $pdo->prepare("
            UPDATE units
            SET number = :number,
                floors = :floors,
                bedrooms = :bedrooms,
                bathrooms = :bathrooms,
                notes = :notes
            WHERE id = :id
        ");

        $upd->execute([
            'number' => $number,
            'floors' => $floors,
            'bedrooms' => $bedrooms,
            'bathrooms' => $bathrooms,
            'notes' => $notes,
            'id' => $id
        ]);
    }

    $updatedStmt = $pdo->prepare("SELECT * FROM units WHERE id = :id");
    $updatedStmt->execute(['id' => $id]);
    $updatedRow = $updatedStmt->fetch();

    $groupedTenants = loadTenantsGrouped($pdo);

    echo json_encode([
        'unit' => hydrateUnit(
            $updatedRow,
            $groupedTenants[$id] ?? [],
            $todayObj,
            $currentMonth
        ),
        'message' => 'Unit updated.'
    ]);

    exit;
}

/* DELETE: Delete vacant units */
if ($method === 'DELETE') {
    $data = readJsonInput();
    $ids = [];

    if (!empty($data['ids']) && is_array($data['ids'])) {
        $ids = array_values(array_filter(array_map('strval', $data['ids'])));
    } elseif (!empty($_GET['id'])) {
        $ids = [(string)$_GET['id']];
    } elseif (!empty($data['id'])) {
        $ids = [(string)$data['id']];
    }

    if (empty($ids)) {
        http_response_code(400);
        echo json_encode(['error' => 'Unit ID(s) required.']);
        exit;
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));

    $checkStmt = $pdo->prepare("
        SELECT id, occupancy FROM units
        WHERE id IN ({$placeholders})
    ");

    $checkStmt->execute($ids);
    $found = $checkStmt->fetchAll();

    foreach ($found as $row) {
        if ($row['occupancy'] !== 'vacant') {
            http_response_code(400);
            echo json_encode(['error' => 'Only vacant units can be deleted.']);
            exit;
        }
    }

    $delStmt = $pdo->prepare("
        DELETE FROM units WHERE id IN ({$placeholders})
    ");

    $delStmt->execute($ids);

    echo json_encode(['deleted' => $delStmt->rowCount()]);
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Method not allowed.']);
