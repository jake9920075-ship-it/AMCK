<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| CORS CONFIGURATION
|--------------------------------------------------------------------------
*/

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
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Origin not allowed.']);
        exit;
    }

    header("Access-Control-Allow-Origin: {$origin}");
    header('Access-Control-Allow-Credentials: true');
    header('Vary: Origin');
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

/*
|--------------------------------------------------------------------------
| DATABASE CONFIGURATION
|--------------------------------------------------------------------------
*/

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

/*
|--------------------------------------------------------------------------
| CONNECT WITH RETRIES
|--------------------------------------------------------------------------
*/

$pdo = null;

for ($attempt = 1; $attempt <= 3; $attempt++) {
    try {
        $pdo = new PDO($dsn, $dbUser, $dbPass, $options);
        break;
    } catch (PDOException $e) {
        $driverCode = (int)($e->errorInfo[1] ?? 0);

        error_log(
            "AMCK database connection attempt {$attempt} failed: " .
            $e->getMessage()
        );

        $retryable = in_array(
            $driverCode,
            [2002, 2003, 2006, 2013],
            true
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

/*
|--------------------------------------------------------------------------
| DATABASE-BACKED SESSION STORAGE
|--------------------------------------------------------------------------
*/

$sessionLifetime = 60 * 60 * 24 * 30;

try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS amck_sessions (
            session_id VARCHAR(128) NOT NULL PRIMARY KEY,
            session_data MEDIUMBLOB NOT NULL,
            last_activity BIGINT UNSIGNED NOT NULL,
            expires_at BIGINT UNSIGNED NOT NULL,
            INDEX idx_amck_session_expiry (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
} catch (Throwable $e) {
    error_log('AMCK session table error: ' . $e->getMessage());

    http_response_code(500);

    echo json_encode([
        'error' => 'Unable to initialize login sessions.'
    ]);

    exit;
}

class AMCKDatabaseSessionHandler implements SessionHandlerInterface {

    private PDO $pdo;
    private int $lifetime;

    public function __construct(PDO $pdo, int $lifetime) {
        $this->pdo = $pdo;
        $this->lifetime = $lifetime;
    }

    public function open(string $path, string $name): bool {
        return true;
    }

    public function close(): bool {
        return true;
    }

    public function read(string $id): string|false {
        $stmt = $this->pdo->prepare("
            SELECT session_data
            FROM amck_sessions
            WHERE session_id = ?
              AND expires_at > ?
            LIMIT 1
        ");

        $stmt->execute([$id, time()]);

        $data = $stmt->fetchColumn();

        return $data === false ? '' : (string)$data;
    }

    public function write(string $id, string $data): bool {
        $now = time();
        $expires = $now + $this->lifetime;

        $stmt = $this->pdo->prepare("
            INSERT INTO amck_sessions
                (session_id, session_data, last_activity, expires_at)
            VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                session_data = VALUES(session_data),
                last_activity = VALUES(last_activity),
                expires_at = VALUES(expires_at)
        ");

        return $stmt->execute([
            $id,
            $data,
            $now,
            $expires
        ]);
    }

    public function destroy(string $id): bool {
        $stmt = $this->pdo->prepare("
            DELETE FROM amck_sessions
            WHERE session_id = ?
        ");

        return $stmt->execute([$id]);
    }

    public function gc(int $max_lifetime): int|false {
        $stmt = $this->pdo->prepare("
            DELETE FROM amck_sessions
            WHERE expires_at < ?
        ");

        $stmt->execute([time()]);

        return $stmt->rowCount();
    }
}

/*
|--------------------------------------------------------------------------
| START SESSION
|--------------------------------------------------------------------------
*/

if (session_status() === PHP_SESSION_NONE) {

    ini_set('session.gc_maxlifetime', (string)$sessionLifetime);
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    ini_set('session.cookie_secure', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'None');

    session_set_cookie_params([
        'lifetime' => $sessionLifetime,
        'path' => '/',
        'secure' => true,
        'httponly' => true,
        'samesite' => 'None'
    ]);

    $sessionHandler = new AMCKDatabaseSessionHandler(
        $pdo,
        $sessionLifetime
    );

    if (!session_set_save_handler($sessionHandler, true)) {
        http_response_code(500);

        echo json_encode([
            'error' => 'Unable to initialize session handler.'
        ]);

        exit;
    }

    if (!session_start()) {
        http_response_code(500);

        echo json_encode([
            'error' => 'Unable to start login session.'
        ]);

        exit;
    }
}

/*
|--------------------------------------------------------------------------
| JSON INPUT
|--------------------------------------------------------------------------
*/

function readJsonInput(): array {
    $raw = file_get_contents('php://input');

    if ($raw === false || trim($raw) === '') {
        return [];
    }

    $decoded = json_decode($raw, true);

    if (!is_array($decoded)) {
        http_response_code(400);

        echo json_encode([
            'error' => 'Invalid JSON payload.'
        ]);

        exit;
    }

    return $decoded;
}

/*
|--------------------------------------------------------------------------
| AUTHENTICATION
|--------------------------------------------------------------------------
*/

function requireAuth(): void {
    if (empty($_SESSION['amck_authenticated'])) {
        http_response_code(401);

        echo json_encode([
            'error' => 'Unauthorized. Please log in first.'
        ]);

        exit;
    }

    if (
        isset($_SESSION['amck_expires_at']) &&
        time() > (int)$_SESSION['amck_expires_at']
    ) {
        $_SESSION = [];
        session_destroy();

        http_response_code(401);

        echo json_encode([
            'error' => 'Your session has expired. Please log in again.'
        ]);

        exit;
    }
}

/*
|--------------------------------------------------------------------------
| ADMIN PERMISSION
|--------------------------------------------------------------------------
*/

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
