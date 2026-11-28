<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

requireAuth();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed.']);
    exit;
}

$today = (new DateTimeImmutable('today'))->format('Y-m-d');
$todayObj = new DateTimeImmutable($today);
$currentMonth = substr($today, 0, 7);

$units = $pdo->query("SELECT * FROM units")->fetchAll();
usort($units, static fn(array $a, array $b): int => strnatcasecmp((string)$a['number'], (string) $b['number']));
$tenants = $pdo->query("SELECT * FROM tenants ORDER BY name ASC")->fetchAll();
$tenantsByUnit = [];
foreach ($tenants as $t) {
   $tenantsByUnit[$t['unit_id']][] = [
      'id' => $t['id'],
      'unitId' => $t['unit_id'],
      'name' => $t['name'],
      'mobile' => $t['mobile'],
      'email' => $t['email']
   ];
}

$totalUnits = count($units);
$occupiedCount = 0;
$vacantCount = 0;
$paidCount = 0;
$overdueCount = 0;
$expectedRent = 0.0;
$unpaidUnits = [];

foreach ($units as $u) {
   $isOccupied = ($u['occupancy'] === 'occupied');
   if ($isOccupied) {
       $occupiedCount++;
       $expectedRent += (float)$u['rent'];
   } else {
       $vacantCount++;
   }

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
         $overdueCount++;
     } elseif (!empty($u['last_paid_on']) && substr((string)$u['last_paid_on'], 0, 7) === $currentMonth) {
         $status = 'Paid';
         $paidCount++;
     } else {
         $status = 'Pending';
     }
  }

    $balance = round($cyclesDue * (float)$u['rent'], 2);

    if ($balance > 0) {
        $unpaidUnits[] = [
           'id' => $u['id'],
           'number' => $u['number'],
           'rent' => (float)$u['rent'],
           'dueDay' => (int)$u['due_day'],
           'dueDate' => $u['due_date'],
           'paymentStatus' => $status,
           'cyclesDue' => $cyclesDue,
           'balance' => $balance,
           'tenants' => $tenantsByUnit[$u['id']] ?? []
        ];
    }
}

usort($unpaidUnits, static fn(array $a, array $b): int => $b['balance'] <=> $a['balance']);

$payStmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) AS collected FROM payments WHERE paid_on LIKE :month_prefix");
$payStmt->execute(['month_prefix' => $currentMonth . '%']);
$collected = (float)$payStmt->fetchColumn();
$remaining = max(0.0, round($expectedRent - $collected, 2));
$totalUnpaidBalance = array_reduce(
   $unpaidUnits,
   static fn(float $carry, array $item): float => $carry + $item['balance'],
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
