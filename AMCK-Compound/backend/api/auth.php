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

function getAllowedEmails(string $environmentKey): array {
    $value = getenv($environmentKey) ?: '';

    $emails = array_filter(array_map(
        static fn($email) => strtolower(trim($email)),
        explode(',', $value)
    ));

    return array_values(array_unique(array_filter(
        $emails,
        static fn($email) =>
            filter_var($email, FILTER_VALIDATE_EMAIL) &&
            preg_match('/@(gmail\.com|googlemail\.com)$/i', $email)
    )));
}

function getEmailRole(string $email): ?string {
    $admins = getAllowedEmails('AMCK_ADMIN_EMAILS');
    $viewers = getAllowedEmails('AMCK_VIEWER_EMAILS');

    if (in_array($email, $admins, true)) {
        return 'admin';
    }

    if (in_array($email, $viewers, true)) {
        return 'viewer';
    }

    return null;
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
$action = $_GET['action'] ?? '';

/* Create OTP table. */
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

/* Check login status. */
if ($method === 'GET' && ($action === 'status' || $action === '')) {
    authRespond([
        'authenticated' => !empty($_SESSION['amck_authenticated']),
        'user' => $_SESSION['amck_user'] ?? null,
        'email' => $_SESSION['amck_email'] ?? null,
        'role' => $_SESSION['amck_role'] ?? null
    ]);
}

/* Request OTP. */
if ($method === 'POST' && $action === 'request-otp') {
    $data = readJsonInput();
    $email = strtolower(trim((string)($data['email'] ?? '')));

    if (!filter_var($email, FILTER_VALIDATE_EMAIL) ||
        !preg_match('/@(gmail\.com|googlemail\.com)$/i', $email)) {
        authRespond(['error' => 'Enter a valid Gmail address.'], 422);
    }

    $role = getEmailRole($email);

    if ($role === null) {
        // Do not reveal which email addresses are authorized.
        authRespond([
            'success' => true,
            'message' => 'If your Gmail is approved, a PIN will be sent.'
        ]);
    }

    /* Enforce 60-second resend cooldown. */
    $cooldown = $pdo->prepare("
        SELECT id
        FROM admin_login_otps
        WHERE email = ?
          AND created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 60 SECOND)
        ORDER BY id DESC
        LIMIT 1
    ");

    $cooldown->execute([$email]);

    if ($cooldown->fetch()) {
        authRespond([
            'error' => 'Please wait 60 seconds before requesting another PIN.'
        ], 429);
    }

    $pin = (string)random_int(100000, 999999);
    $pinHash = password_hash($pin, PASSWORD_DEFAULT);

    /* Invalidate previous PINs. */
    $invalidate = $pdo->prepare("
        UPDATE admin_login_otps
        SET consumed_at = UTC_TIMESTAMP()
        WHERE email = ?
          AND consumed_at IS NULL
    ");
    $invalidate->execute([$email]);

    /* Save PIN with five-minute expiration. */
    $insert = $pdo->prepare("
        INSERT INTO admin_login_otps
            (email, code_hash, expires_at, attempts, created_at)
        VALUES
            (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 5 MINUTE), 0, UTC_TIMESTAMP())
    ");
    $insert->execute([$email, $pinHash]);

    $otpId = (int)$pdo->lastInsertId();

    $safePin = htmlspecialchars($pin, ENT_QUOTES, 'UTF-8');

    $html = '
        <div style="font-family:Arial,sans-serif;max-width:600px;margin:auto;padding:24px;color:#333;">
            <h2 style="color:#d94f7b;">AMCK COMPOUND</h2>
            <h3>Login Verification</h3>
            <p>Your one-time PIN is:</p>
            <div style="font-size:32px;font-weight:bold;letter-spacing:8px;padding:16px;background:#f7f7f7;text-align:center;">
                ' . $safePin . '
            </div>
            <p>This PIN expires in <strong>5 minutes</strong>.</p>
            <p>Do not share this PIN with anyone.</p>
        </div>
    ';

    if (!sendMail($email, 'AMCK User', 'AMCK Login PIN', $html)) {
        $failed = $pdo->prepare("
            UPDATE admin_login_otps
            SET consumed_at = UTC_TIMESTAMP()
            WHERE id = ?
        ");
        $failed->execute([$otpId]);

        authRespond([
            'error' => 'The PIN email could not be sent. Please try again later.'
        ], 500);
    }

    authRespond([
        'success' => true,
        'message' => 'A login PIN has been sent to your Gmail.'
    ]);
}

/* Verify OTP and assign role. */
if ($method === 'POST' && $action === 'verify-otp') {
    $data = readJsonInput();

    $email = strtolower(trim((string)($data['email'] ?? '')));
    $pin = trim((string)($data['pin'] ?? ''));

    $role = getEmailRole($email);

    if ($role === null) {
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

        $select->execute([$email]);
        $otp = $select->fetch();

        if (
            !$otp ||
            (int)$otp['attempts'] >= 5 ||
            strtotime($otp['expires_at'] . ' UTC') <= time()
        ) {
            $pdo->commit();
            authRespond(['error' => 'Invalid or expired PIN.'], 401);
        }

        if (!password_verify($pin, $otp['code_hash'])) {
            $attempts = (int)$otp['attempts'] + 1;

            $update = $pdo->prepare("
                UPDATE admin_login_otps
                SET attempts = ?,
                    consumed_at = CASE
                        WHEN ? >= 5 THEN UTC_TIMESTAMP()
                        ELSE consumed_at
                    END
                WHERE id = ?
            ");

            $update->execute([
                $attempts,
                $attempts,
                $otp['id']
            ]);

            $pdo->commit();

            authRespond([
                'error' => 'Invalid or expired PIN.'
            ], 401);
        }

        /* Consume the correct PIN. */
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

    /* Keep the authenticated session for 30 days. */
    $sessionLifetime = 60 * 60 * 24 * 30;

    $_SESSION['amck_authenticated'] = true;
    $_SESSION['amck_email'] = $email;
    $_SESSION['amck_role'] = $role;
    $_SESSION['amck_user'] = $role === 'admin' ? 'Admin' : 'Viewer';
    $_SESSION['amck_expires_at'] = time() + $sessionLifetime;

        authRespond([
            'authenticated' => true,
            'user' => $_SESSION['amck_user'],
            'email' => $email,
            'role' => $role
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

/* Logout. */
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
