<?php
declare(strict_types=1);

// Frontend URL from Render environment variables
$allowedOrigin = 'https://amck-frontend.vercel.app';

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

if ($origin !== '' && $origin === $allowedOrigin) {
    header("Access-Control-Allow-Origin: $origin");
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

// Cross-origin secure session configuration
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => true,
        'httponly' => true,
        'samesite' => 'None'
    ]);

    session_start();
}

// Database environment variables
$dbHost = getenv('AMCK_DB_HOST') ?: '127.0.0.1';
$dbPort = getenv('AMCK_DB_PORT') ?: '3306';
$dbName = getenv('AMCK_DB_NAME') ?: 'amck_compound';
$dbUser = getenv('AMCK_DB_USER') ?: 'root';
$dbPass = getenv('AMCK_DB_PASS') ?: '';

$dsn = "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4";

try {
    $pdo = new PDO($dsn, $dbUser, $dbPass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
    PDO::MYSQL_ATTR_SSL_CA => true
]);
} catch (PDOException $e) {
    error_log($e->getMessage());

    http_response_code(500);
    echo json_encode([
        'error' => 'Database connection failed.'
    ]);
    exit;
}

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

function requireAuth(): void {
    if (empty($_SESSION['amck_authenticated'])) {
        http_response_code(401);
        echo json_encode([
            'error' => 'Unauthorized. Please log in first.'
        ]);
        exit;
    }
}
