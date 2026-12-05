<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/mailer.php';

requireAuth();

header('Content-Type: application/json; charset=utf-8');

function profileEmailRespond(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    profileEmailRespond(['error' => 'Method not allowed.'], 405);
}

try {
    $data = readJsonInput();

    $unitId = (int)($data['unitId'] ?? 0);
    $profileLink = trim((string)($data['profileLink'] ?? ''));

    if ($unitId <= 0 || $profileLink === '') {
        profileEmailRespond(['error' => 'Missing unit ID or profile link.'], 400);
    }

    $url = filter_var($profileLink, FILTER_VALIDATE_URL);

    if (!$url) {
        profileEmailRespond(['error' => 'Invalid profile link.'], 400);
    }

    $parts = parse_url($profileLink);

    if (
        ($parts['scheme'] ?? '') !== 'https' ||
        ($parts['host'] ?? '') !== 'amck-frontend.vercel.app' ||
        basename($parts['path'] ?? '') !== 'tenant-profile.html' ||
        empty($parts['query'])
    ) {
        profileEmailRespond(['error' => 'The profile link is not an approved AMCK link.'], 400);
    }

    $stmt = $pdo->prepare("
        SELECT full_name, email
        FROM tenants
        WHERE unit_id = :unit_id
        ORDER BY tenant_id ASC
    ");

    $stmt->execute(['unit_id' => $unitId]);
    $tenants = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (!$tenants) {
        profileEmailRespond(['error' => 'No tenants found for this unit.'], 404);
    }

    $unitStmt = $pdo->prepare("
        SELECT unit_number
        FROM units
        WHERE unit_id = :unit_id
        LIMIT 1
    ");

    $unitStmt->execute(['unit_id' => $unitId]);
    $unit = $unitStmt->fetch(PDO::FETCH_ASSOC);

    if (!$unit) {
        profileEmailRespond(['error' => 'Unit not found.'], 404);
    }

    $sent = 0;
    $failed = 0;
    $details = [];

    foreach ($tenants as $tenant) {
        $email = trim((string)($tenant['email'] ?? ''));

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $failed++;
            $details[] = [
                'tenant' => $tenant['full_name'],
                'status' => 'No valid email address'
            ];
            continue;
        }

        try {
            $success = sendTenantProfileLink(
                $email,
                (string)$tenant['full_name'],
                (string)$unit['unit_number'],
                $profileLink
            );

            if ($success) {
                $sent++;
                $details[] = [
                    'tenant' => $tenant['full_name'],
                    'status' => 'Sent'
                ];
            } else {
                $failed++;
                $details[] = [
                    'tenant' => $tenant['full_name'],
                    'status' => 'Failed'
                ];
            }
        } catch (Throwable $e) {
            error_log('Tenant profile email error: ' . $e->getMessage());
            $failed++;
            $details[] = [
                'tenant' => $tenant['full_name'],
                'status' => 'Failed'
            ];
        }
    }

    profileEmailRespond([
        'success' => $sent > 0,
        'emailsSent' => $sent,
        'emailsFailed' => $failed,
        'details' => $details
    ]);

} catch (Throwable $e) {
    error_log('Tenant profile email API error: ' . $e->getMessage());

    profileEmailRespond([
        'error' => 'Unable to send tenant profile email.'
    ], 500);
}

