<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/mailer.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = $_GET['action'] ?? '';

function authRespond(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data);
    exit;
}

function createOtpTable(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS admin_login_otps (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            email VARCHAR(255) NOT NULL,
            code_hash VARCHAR(255) NOT NULL,
            expires_at DATETIME NOT NULL,
            attempts INT NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            consumed_at DATETIME NULL,
            INDEX idx_admin_otp_email (email),
            INDEX idx_admin_otp_expiry (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

createOtpTable($pdo);

/* CHECK LOGIN STATUS */
if ($method === 'GET' && ($action === 'status' || $action === '')) {
    authRespond([
        'authenticated' => !empty($_SESSION['amck_authenticated']),
        'user' => $_SESSION['amck_user'] ?? null
    ]);
}

/* REQUEST OTP */
if ($method === 'POST' && $action === 'request-otp') {
    $data = readJsonInput();

    $email = strtolower(trim((string)($data['email'] ?? '')));
    $adminEmail = strtolower(trim((string)getenv('AMCK_ADMIN_EMAIL'));

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        authRespond(['error' => 'Enter a valid Gmail address.'], 400);
    }

    if (
        $adminEmail === '' ||
        !filter_var($adminEmail, FILTER_VALIDATE_EMAIL)
    ) {
        error_log('AMCK OTP ERROR: AMCK_ADMIN_EMAIL is not configured.');
        authRespond(['error' => 'Admin email is not configured.'], 500);
    }

    if (!hash_equals($adminEmail, $email)) {
        authRespond(['error' => 'This Gmail address is not authorized.'], 403);
    }

    $now = time();

    $stmt = $pdo->prepare("
        SELECT created_at
        FROM admin_login_otps
        WHERE email = ?
        ORDER BY id DESC
        LIMIT 1
    ");
    $stmt->execute([$email]);
    $previous = $stmt->fetch();

    if ($previous) {
        $lastSent = strtotime($previous['created_at'] . ' UTC');

        if ($lastSent !== false && ($now - $lastSent) < 60) {
            $remaining = 60 - ($now - $lastSent);

            authRespond([
                'error' => "Please wait {$remaining} seconds before requesting another PIN.",
                'retryAfter' => $remaining
            ], 429);
        }
    }

    $pin = (string)random_int(100000, 999999);
    $pinHash = password_hash($pin, PASSWORD_DEFAULT);

    $expiresAt = gmdate('Y-m-d H:i:s', $now + 300);
    $createdAt = gmdate('Y-m-d H:i:s', $now);

    $pdo->prepare("
        DELETE FROM admin_login_otps
        WHERE email = ?
    ")->execute([$email]);

    $stmt = $pdo->prepare("
        INSERT INTO admin_login_otps
            (email, code_hash, expires_at, attempts, created_at)
        VALUES (?, ?, ?, 0, ?)
    ");

    $stmt->execute([
        $email,
        $pinHash,
        $expiresAt,
        $createdAt
    ]);

    $html = '
        <div style="font-family:Arial,sans-serif;max-width:520px;margin:auto;padding:24px;color:#333;">
            <h2 style="color:#d94f7b;">AMCK COMPOUND</h2>
            <h3>Admin Login Verification</h3>
            <p>You requested a login verification PIN.</p>
            <div style="background:#fff4f7;padding:20px;text-align:center;border-radius:8px;">
                <h1 style="letter-spacing:10px;color:#d94f7b;">' .
                    htmlspecialchars($pin, ENT_QUOTES, 'UTF-8') .
                '</h1>
            </div>
            <p>This PIN expires in <strong>5 minutes</strong>.</p>
            <p>If you did not request this PIN, you can ignore this email.</p>
            <hr>
            <p style="font-size:12px;color:#777;">AMCK Compound - Admin Security</p>
        </div>
    ';

    $sent = sendMail(
        $email,
        'AMCK Administrator',
        'AMCK Compound - Your Login PIN',
        $html
    );

    if (!$sent) {
        $pdo->prepare("
            DELETE FROM admin_login_otps
            WHERE email = ?
        ")->execute([$email]);

        authRespond([
            'error' => 'Unable to send the PIN. Please try again later.'
        ], 502);
    }

    authRespond([
        'success' => true,
        'message' => 'A 6-digit PIN has been sent to your Gmail address.',
        'expiresIn' => 300,
        'resendAfter' => 60
    ]);
}

/* VERIFY OTP */
if ($method === 'POST' && $action === 'verify-otp') {
    $data = readJsonInput();

    $email = strtolower(trim((string)($data['email'] ?? '')));
    $pin = trim((string)($data['pin'] ?? ''));

    $adminEmail = strtolower(trim((string)getenv('AMCK_ADMIN_EMAIL'));

    if (
        $adminEmail === '' ||
        !hash_equals($adminEmail, $email)
    ) {
        authRespond(['error' => 'Invalid email or PIN.'], 401);
    }

    if (!preg_match('/^\d{6}$/', $pin)) {
        authRespond(['error' => 'Enter the 6-digit PIN.'], 400);
    }

    $stmt = $pdo->prepare("
        SELECT *
        FROM admin_login_otps
        WHERE email = ?
          AND consumed_at IS NULL
        ORDER BY id DESC
        LIMIT 1
    ");
    $stmt->execute([$email]);
    $otp = $stmt->fetch();

    if (!$otp) {
        authRespond(['error' => 'No active PIN found. Request a new PIN.'], 401);
    }

    if (strtotime($otp['expires_at'] . ' UTC') < time()) {
        authRespond(['error' => 'Your PIN has expired. Request a new PIN.'], 401);
    }

    if ((int)$otp['attempts'] >= 5) {
        authRespond(['error' => 'Too many incorrect attempts. Request a new PIN.'], 429);
    }

    if (!password_verify($pin, $otp['code_hash'])) {
        $stmt = $pdo->prepare("
            UPDATE admin_login_otps
            SET attempts = attempts + 1
            WHERE id = ?
        ");
        $stmt->execute([$otp['id']]);

        authRespond([
            'error' => 'Incorrect PIN.',
            'attemptsRemaining' => max(0, 4 - (int)$otp['attempts'])
        ], 401);
    }

    $stmt = $pdo->prepare("
        UPDATE admin_login_otps
        SET consumed_at = UTC_TIMESTAMP()
        WHERE id = ?
          AND consumed_at IS NULL
    ");
    $stmt->execute([$otp['id']]);

    if ($stmt->rowCount() !== 1) {
        authRespond(['error' => 'This PIN has already been used.'], 401);
    }

    session_regenerate_id(true);

    $_SESSION['amck_authenticated'] = true;
    $_SESSION['amck_user'] = 'Admin';

    authRespond([
        'authenticated' => true,
        'user' => 'Admin',
        'message' => 'Login successful.'
    ]);
}

/* LOGOUT */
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

/* REJECT OLD PASSWORD LOGIN */
if ($method === 'POST' && ($action === 'login' || $action === '')) {
    authRespond([
        'error' => 'Password login is disabled. Use Gmail PIN verification.'
    ], 410);
}

authRespond([
    'error' => 'Method or action not allowed.'
], 405);
