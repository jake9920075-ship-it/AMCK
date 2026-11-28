<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

requireAuth();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$today = (new DateTimeImmutable('today'))->format('Y-m-d');
$todayObj = new DateTimeImmutable($today);
$currentMonth = substr($today, 0, 7);

function generateTenantId(): string {
  return 't' . bin2hex(random_bytes(6));
}

function nextDueFromDay(int $dueDay, string $fromIso): string {
   $dueDay = max(1, min(31, $dueDay));
   $from = new DateTimeImmutable(substr($fromIso, 0, 10));
   $thisMonth = $from->setDate((int)$from->format('Y'), (int)$from->format('m'), min($dueDay, (int)$from->format('t')))->format('Y-m-d');
   if ($thisMonth >= $from->format('Y-m-d')) {
       return $thisMonth;
   }
   $nextMonth = $from->modify('first day of next month');
   return $nextMonth->setDate((int)$nextMonth->format('Y'), (int)$nextMonth->format('m'), min($dueDay, (int)$nextMonth->format('t')))->format('Y-m-d');
}

function computeUnitStatus(array $unit, DateTimeImmutable $todayObj, string $currentMonth):
array {
   $cyclesDue = 0;
   $status = null;

  if ($unit['occupancy'] === 'occupied' && !empty($unit['due_date'])) {
      $cursor = new DateTimeImmutable((string)$unit['due_date']);
      $dueDay = max(1, min(31, (int)$unit['due_day']));

     while ($cursor < $todayObj && $cyclesDue < 600) {
       $cyclesDue++;
       $nextMonth = $cursor->modify('first day of next month');
       $cursor = $nextMonth->setDate((int)$nextMonth->format('Y'), (int)$nextMonth->format('m'), min($dueDay, (int)$nextMonth->format('t')));
      }

     if ($cyclesDue > 0) {
         $status = 'Overdue';
     } elseif (!empty($unit['last_paid_on']) && substr((string)$unit['last_paid_on'], 0, 7) === $currentMonth) {
         $status = 'Paid';
     } else {
         $status = 'Pending';
     }
  }

    return [
       'status' => $status,
       'balance' => round($cyclesDue * (float)$unit['rent'], 2)
    ];
}

function occupyUnitIfVacant(PDO $pdo, string $unitId, string $today): void {
   $stmt = $pdo->prepare("SELECT * FROM units WHERE id = :id");
   $stmt->execute(['id' => $unitId]);
   $unit = $stmt->fetch();
   if ($unit && $unit['occupancy'] === 'vacant') {
       $dueDate = nextDueFromDay((int)$unit['due_day'], $today);
       $upd = $pdo->prepare("UPDATE units SET occupancy = 'occupied', due_date = :due_date, last_paid_on = NULL WHERE id = :id");
       $upd->execute(['due_date' => $dueDate, 'id' => $unitId]);
   }
}

function vacateUnitIfNoTenants(PDO $pdo, string $unitId): void {
   if ($unitId === '') {
       return;
   }
   $countStmt = $pdo->prepare("SELECT COUNT(*) FROM tenants WHERE unit_id = :unit_id");
   $countStmt->execute(['unit_id' => $unitId]);
   if ((int)$countStmt->fetchColumn() === 0) {
       $upd = $pdo->prepare("UPDATE units SET occupancy = 'vacant', due_date = NULL, last_paid_on = NULL WHERE id = :id");
       $upd->execute(['id' => $unitId]);
   }
}
function formatTenant(array $t, ?array $u, DateTimeImmutable $todayObj, string $currentMonth): array {
  $finance = $u ? computeUnitStatus($u, $todayObj, $currentMonth) : ['status' => null, 'balance' => 0.0];
  return [
     'id' => $t['id'],
     'unitId' => $t['unit_id'],
     'unitNumber' => $u['number'] ?? '-',
     'name' => $t['name'],
     'mobile' => $t['mobile'],
     'email' => $t['email'],
     'paymentStatus' => $finance['status'],
     'balance' => $finance['balance']
  ];
}

if ($method === 'GET') {
    $id = $_GET['id'] ?? null;

  $unitsMap = [];
  foreach ($pdo->query("SELECT * FROM units")->fetchAll() as $u) {
     $unitsMap[$u['id']] = $u;
  }

  if ($id) {
      $stmt = $pdo->prepare("SELECT * FROM tenants WHERE id = :id");
      $stmt->execute(['id' => $id]);
      $t = $stmt->fetch();
      if (!$t) {
          http_response_code(404);
          echo json_encode(['error' => 'Tenant not found.']);
          exit;
      }
      echo json_encode(['tenant' => formatTenant($t, $unitsMap[$t['unit_id']] ?? null, $todayObj, $currentMonth)]);
      exit;
  }

  $stmt = $pdo->query("SELECT * FROM tenants ORDER BY name ASC");
  $result = [];
  foreach ($stmt->fetchAll() as $t) {
     $result[] = formatTenant($t, $unitsMap[$t['unit_id']] ?? null, $todayObj, $currentMonth);
  }
    echo json_encode(['tenants' => $result]);
    exit;
}

if ($method === 'POST') {
    $data = readJsonInput();
    $name = trim((string)($data['name'] ?? ''));
    $mobile = trim((string)($data['mobile'] ?? ''));
    $email = trim((string)($data['email'] ?? ''));
    $unitId = trim((string)($data['unitId'] ?? ''));

    if ($name === '') {
        http_response_code(400);
        echo json_encode(['error' => 'Tenant name is required.']);
        exit;
    }
    if (!preg_match('/^[0-9+()\-\s]{7,20}$/', $mobile)) {
        http_response_code(400);
        echo json_encode(['error' => 'Enter a valid mobile number.']);
        exit;
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        echo json_encode(['error' => 'Enter a valid email address.']);
        exit;
    }

    $unitCheck = $pdo->prepare("SELECT id FROM units WHERE id = :id");
    $unitCheck->execute(['id' => $unitId]);
    if (!$unitCheck->fetch()) {
        http_response_code(400);
        echo json_encode(['error' => 'Select a unit for this tenant.']);
        exit;
    }

    $id = generateTenantId();
    $ins = $pdo->prepare("
        INSERT INTO tenants (id, unit_id, name, mobile, email)
        VALUES (:id, :unit_id, :name, :mobile, :email)
    ");
    $ins->execute([
        'id' => $id,
        'unit_id' => $unitId,
        'name' => $name,
        'mobile' => $mobile,
        'email' => $email
  ]);

  occupyUnitIfVacant($pdo, $unitId, $today);

  $tStmt = $pdo->prepare("SELECT * FROM tenants WHERE id = :id");
  $tStmt->execute(['id' => $id]);
  $uStmt = $pdo->prepare("SELECT * FROM units WHERE id = :id");
  $uStmt->execute(['id' => $unitId]);

  http_response_code(201);
  echo json_encode([
      'id' => $id,
      'tenant' => formatTenant($tStmt->fetch(), $uStmt->fetch() ?: null, $todayObj, $currentMonth),
      'message' => 'Tenant added.'
  ]);
  exit;
}

if ($method === 'PUT' || $method === 'PATCH') {
    $data = readJsonInput();
    $id = (string)($data['id'] ?? ($_GET['id'] ?? ''));
    if ($id === '') {
        http_response_code(400);
        echo json_encode(['error' => 'Tenant ID is required.']);
        exit;
    }

  $find = $pdo->prepare("SELECT * FROM tenants WHERE id = :id");
  $find->execute(['id' => $id]);
  $existing = $find->fetch();
  if (!$existing) {
      http_response_code(404);
      echo json_encode(['error' => 'Tenant not found.']);
      exit;
  }

  $previousUnitId = (string)$existing['unit_id'];
  $name = trim((string)($data['name'] ?? ''));
  $mobile = trim((string)($data['mobile'] ?? ''));
  $email = trim((string)($data['email'] ?? ''));
  $unitId = trim((string)($data['unitId'] ?? ''));
if ($name === '') {
    http_response_code(400);
    echo json_encode(['error' => 'Tenant name is required.']);
    exit;
}
if (!preg_match('/^[0-9+()\-\s]{7,20}$/', $mobile)) {
    http_response_code(400);
    echo json_encode(['error' => 'Enter a valid mobile number.']);
    exit;
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    echo json_encode(['error' => 'Enter a valid email address.']);
    exit;
}

$unitCheck = $pdo->prepare("SELECT id FROM units WHERE id = :id");
$unitCheck->execute(['id' => $unitId]);
if (!$unitCheck->fetch()) {
    http_response_code(400);
    echo json_encode(['error' => 'Select a unit for this tenant.']);
    exit;
}

$upd = $pdo->prepare("
    UPDATE tenants
    SET unit_id = :unit_id, name = :name, mobile = :mobile, email = :email
    WHERE id = :id
"); $upd->execute([
    'unit_id' => $unitId,
    'name' => $name,
    'mobile' => $mobile,
    'email' => $email,
    'id' => $id
]);

occupyUnitIfVacant($pdo, $unitId, $today);
if ($previousUnitId !== '' && $previousUnitId !== $unitId) {
    vacateUnitIfNoTenants($pdo, $previousUnitId);
}

$tStmt = $pdo->prepare("SELECT * FROM tenants WHERE id = :id");
    $tStmt->execute(['id' => $id]);
    $uStmt = $pdo->prepare("SELECT * FROM units WHERE id = :id");
    $uStmt->execute(['id' => $unitId]);

  echo json_encode([
      'tenant' => formatTenant($tStmt->fetch(), $uStmt->fetch() ?: null, $todayObj, $currentMonth),
      'message' => 'Tenant updated.'
  ]);
  exit;
}

if ($method === 'DELETE') {
    $data = readJsonInput();
    $id = (string)($data['id'] ?? ($_GET['id'] ?? ''));
    if ($id === '') {
        http_response_code(400);
        echo json_encode(['error' => 'Tenant ID is required.']);
        exit;
    }

    $findStmt = $pdo->prepare("SELECT unit_id FROM tenants WHERE id = :id");
    $findStmt->execute(['id' => $id]);
    $tenantRow = $findStmt->fetch();
    $unitId = $tenantRow ? (string)$tenantRow['unit_id'] : '';

    $del = $pdo->prepare("DELETE FROM tenants WHERE id = :id");
    $del->execute(['id' => $id]);

    if ($unitId !== '') {
        vacateUnitIfNoTenants($pdo, $unitId);
    }

    echo json_encode(['deleted' => $del->rowCount()]);
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Method not allowed.']);
