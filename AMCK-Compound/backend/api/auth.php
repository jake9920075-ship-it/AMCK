<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/mailer.php';

header('Cache-Control: no-store, no-cache, must-revalidate');

function authRespond(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
$action = $_GET['action'] ?? '';

/* Create the OTP table if it does not exist. */
$pdo->exec("
    CREATE TABLE IF NOT EXISTS admin_login_otps (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(254) NOT NULL,
        code_hash VARCHAR(255) NOT NULL,
        expires_at DATETIME NOT NULL,
        attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL,
        consumed_at DATETIME NULL,
        INDEX idx_admin_otp_email (email),
        INDEX idx_admin_otp_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

/* Check whether the current session is authenticated. */
if ($method === 'GET' && ($action === 'status' || $action === '')) {
    authRespond([
        'authenticated' => !empty($_SESSION['amck_authenticated']),
        'user' => $_SESSION['amck_user'] ?? null
    ]);
}

/* Request a six-digit email PIN. */
if ($method === 'POST' && $action === 'request-otp') {
    $data = readJsonInput();
    $email = strtolower(trim((string)($data['email'] ?? '')));

    $adminEmail = strtolower(trim((string)getenv('AMCK_ADMIN_EMAIL')));

    if (
        $adminEmail === '' ||
        !filter_var($adminEmail, FILTER_VALIDATE_EMAIL) ||
        !preg_match('/@(gmail\.com|googlemail\.com)$/i', $adminEmail)
    ) {
        authRespond([
            'error' => 'The authorized admin Gmail is not configured correctly.'
        ], 500);
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        authRespond(['error' => 'Enter a valid Gmail address.'], 422);
    }

    /* Do not reveal whether an email is the authorized admin address. */
    if (!hash_equals($adminEmail, $email)) {
        authRespond([
            'success' => true,
            'message' => 'If this is the authorized admin email, a PIN will be sent.'
        ]);
    }

    /* Enforce a 60-second resend cooldown. */
    $cooldown = $pdo->prepare("
        SELECT id
        FROM admin_login_otps
        WHERE email = ?
          AND created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 60 SECOND)
        ORDER BY id DESC
        LIMIT 1
    ");
    $cooldown->execute([$adminEmail]);

    if ($cooldown->fetch()) {
        authRespond([
            'error' => 'Please wait 60 seconds before requesting another PIN.'
        ], 429);
    }

    $pin = (string)random_int(100000, 999999);
    $pinHash = password_hash($pin, PASSWORD_DEFAULT);

    /* Invalidate any previous unused PIN. */
    $invalidate = $pdo->prepare("
        UPDATE admin_login_otps
        SET consumed_at = UTC_TIMESTAMP()
        WHERE email = ?
          AND consumed_at IS NULL
    ");
    $invalidate->execute([$adminEmail]);

    /* Save the new PIN hash. The PIN expires in five minutes. */
    $insert = $pdo->prepare("
        INSERT INTO admin_login_otps
            (email, code_hash, expires_at, attempts, created_at)
        VALUES
            (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 5 MINUTE), 0, UTC_TIMESTAMP())
    ");
    $insert->execute([$adminEmail, $pinHash]);

    $safePin = htmlspecialchars($pin, ENT_QUOTES, 'UTF-8');

    $html = '
        <div style="font-family:Arial,sans-serif;max-width:600px;margin:auto;padding:24px;color:#333;">
            <h2 style="color:#d94f7b;">AMCK COMPOUND</h2>
            <h3>Admin Login Verification</h3>
            <p>Your one-time PIN is:</p>
            <div style="font-size:32px;font-weight:bold;letter-spacing:8px;padding:16px;background:#f7f7f7;text-align:center;">
                ' . $safePin . '
            </div>
            <p>This PIN expires in <strong>5 minutes</strong>.</p>
            <p>Do not share this PIN with anyone.</p>
            <p style="font-size:12px;color:#777;">If you did not request this PIN, you can ignore this email.</p>
        </div>
    ';

    if (!sendMail($adminEmail, 'AMCK Admin', 'AMCK Admin Login PIN', $html)) {
        $failed = $pdo->prepare("
            UPDATE admin_login_otps
            SET consumed_at = UTC_TIMESTAMP()
            WHERE id = ?
        ");
        $failed->execute([$pdo->lastInsertId()]);

        authRespond([
            'error' => 'The PIN email could not be sent. Please try again later.'
        ], 500);
    }

    authRespond([
        'success' => true,
        'message' => 'A login PIN has been sent to your email.'
    ]);
}

/* Verify the PIN and create the admin session. */
if ($method === 'POST' && $action === 'verify-otp') {
    $data = readJsonInput();

    $email = strtolower(trim((string)($data['email'] ?? '')));
    $pin = trim((string)($data['pin'] ?? ''));

    $adminEmail = strtolower(trim((string)getenv('AMCK_ADMIN_EMAIL')));

    if (
        $adminEmail === '' ||
        !filter_var($adminEmail, FILTER_VALIDATE_EMAIL) ||
        !hash_equals($adminEmail, $email)
    ) {
        authRespond(['error' => 'Invalid or expired PIN.'], 401);
    }

    if (!preg_match('/^\d{6}$/', $pin)) {
        authRespond(['error' => 'Enter the six-digit PIN.'], 422);
    }

    try {
        $pdo->beginTransaction();

        $select = $pdo->prepare("
            SELECT id, code_hash, expires_at, attempts
            FROM admin_login_otps
            WHERE email = ?
              AND consumed_at IS NULL
            ORDER BY id DESC
            LIMIT 1
            FOR UPDATE
        ");
        $select->execute([$adminEmail]);
        $otp = $select->fetch();

        if (
            !$otp ||
            (int)$otp['attempts'] >= 5 ||
            strtotime($otp['expires_at'] . ' UTC') <= time()
        ) {
            $pdo->commit();
            authRespond(['error' => 'Invalid or expired PIN.'], 401);
        }

        /* Count every verification attempt. */
        $attempts = (int)$otp['attempts'] + 1;

        $updateAttempts = $pdo->prepare("
            UPDATE admin_login_otps
            SET attempts = ?,
                consumed_at = CASE WHEN ? >= 5 THEN UTC_TIMESTAMP() ELSE consumed_at END
            WHERE id = ?
        ");
        $updateAttempts->execute([
            $attempts,
            $attempts,
            $otp['id']
        ]);

        if (!password_verify($pin, $otp['code_hash'])) {
            $pdo->commit();
            authRespond(['error' => 'Invalid or expired PIN.'], 401);
        }

        /* A correct PIN can only be used once. */
        $consume = $pdo->prepare("
            UPDATE admin_login_otps
            SET consumed_at = UTC_TIMESTAMP()
            WHERE id = ?
              AND consumed_at IS NULL
        ");
        $consume->execute([$otp['id']]);

        if ($consume->rowCount() !== 1) {
            $pdo->commit();
            authRespond(['error' => 'Invalid or expired PIN.'], 401);
        }

        $pdo->commit();

        session_regenerate_id(true);

        $_SESSION['amck_authenticated'] = true;
        $_SESSION['amck_user'] = 'Admin';

        authRespond([
            'authenticated' => true,
            'user' => 'Admin'
        ]);

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log('AMCK OTP verification error: ' . $e->getMessage());

        authRespond([
            'error' => 'Unable to verify the PIN. Please try again.'
        ], 500);
    }
}

/* Log out the admin. */
if ($method === 'POST' && $action === 'logout') {
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();

        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }

    session_destroy();

    authRespond(['authenticated' => false]);
}

authRespond([
    'error' => 'Method or action not allowed.'
], 405);
