<?php
declare(strict_types=1);

/* SESSION - 30 DAYS */
$sessionLifetime = 60 * 60 * 24 * 30; // 30 days

if (session_status() === PHP_SESSION_NONE) {
    // Keep the server-side session available for 30 days.
    ini_set('session.gc_maxlifetime', (string)$sessionLifetime);

    session_set_cookie_params([
        'lifetime' => $sessionLifetime,
        'path' => '/',
        'secure' => true,
        'httponly' => true,
        'samesite' => 'None'
    ]);

    session_start();
}


/* CORS */
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

$allowedOrigins = [
    'http://localhost',
    'http://127.0.0.1',
    'http://localhost:80',
    'http://127.0.0.1:80',
    'http://localhost:3000',
    'http://localhost:5500',
    'http://127.0.0.1:5500',
    'https://amck-frontend.vercel.app'
];

if ($origin !== '') {
    if (!in_array($origin, $allowedOrigins, true)) {
        http_response_code(403);
        echo json_encode(['error' => 'Origin not allowed.']);
        exit;
    }

    header("Access-Control-Allow-Origin: {$origin}");
    header('Access-Control-Allow-Credentials: true');
    header('Vary: Origin');
}

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

/* DATABASE CONFIGURATION */
$dbHost = getenv('AMCK_DB_HOST') ?: '127.0.0.1';
$dbPort = getenv('AMCK_DB_PORT') ?: '3306';
$dbName = getenv('AMCK_DB_NAME') ?: 'amck_compound';
$dbUser = getenv('AMCK_DB_USER') ?: 'root';
$dbPass = getenv('AMCK_DB_PASS') ?: '';

$dsn = "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4";

$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
    PDO::ATTR_TIMEOUT => 10,
    PDO::ATTR_PERSISTENT => false,
    PDO::MYSQL_ATTR_SSL_CA => '/etc/ssl/certs/ca-certificates.crt',
    PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => false
];

/* CONNECT WITH RETRIES */
$pdo = null;
$lastError = null;

for ($attempt = 1; $attempt <= 3; $attempt++) {
    try {
        $pdo = new PDO($dsn, $dbUser, $dbPass, $options);
        break;
    } catch (PDOException $e) {
        $lastError = $e;

        $driverCode = (int)($e->errorInfo[1] ?? 0);

        $retryable = in_array(
            $driverCode,
            [2002, 2003, 2006, 2013],
            true
        );

        error_log(
            "AMCK database connection attempt {$attempt} failed: " .
            $e->getMessage()
        );

        if (!$retryable || $attempt === 3) {
            break;
        }

        usleep(1000000);
    }
}

if (!$pdo instanceof PDO) {
    http_response_code(500);

    echo json_encode([
        'error' => 'Database connection failed. Please try again later.'
    ]);

    exit;
}

/* JSON INPUT */
function readJsonInput(): array {
    $raw = file_get_contents('php://input');

    if ($raw === false || trim($raw) === '') {
        return [];
    }

    $decoded = json_decode($raw, true);

    if (!is_array($decoded)) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid JSON payload.']);
        exit;
    }

    return $decoded;
}

/* AUTHENTICATION */

/* AUTHENTICATION */
function requireAuth(): void {
    if (empty($_SESSION['amck_authenticated'])) {
        http_response_code(401);

        echo json_encode([
            'error' => 'Unauthorized. Please log in first.'
        ]);

        exit;
    }
}

/* ADMIN PERMISSION */
function requireAdmin(): void {
    requireAuth();

    if (($_SESSION['amck_role'] ?? '') !== 'admin') {
        http_response_code(403);

        echo json_encode([
            'error' => 'Access denied. Administrator permission required.'
        ]);

        exit;
    }
}
