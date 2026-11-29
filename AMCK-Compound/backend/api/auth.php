
<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = $_GET['action'] ?? '';

if ($method === 'GET' && ($action === 'status' || $action === '')) {
    echo json_encode([
        'authenticated' => !empty($_SESSION['amck_authenticated']),
        'user' => $_SESSION['amck_user'] ?? null
    ]);
    exit;
}

if ($method === 'POST' && ($action === 'login' || $action === '')) {
    $data = readJsonInput();

    $password = (string)($data['password'] ?? '');
    $adminPass = getenv('AMCK_ADMIN_PASSWORD');

    if (!$adminPass) {
        http_response_code(500);
        echo json_encode([
            'error' => 'Admin password is not configured.'
        ]);
        exit;
    }

    if ($password === '' || !hash_equals($adminPass, $password)) {
        http_response_code(401);
        echo json_encode([
            'error' => 'Incorrect admin password.'
        ]);
        exit;
    }

    session_regenerate_id(true);

    $_SESSION['amck_authenticated'] = true;
    $_SESSION['amck_user'] = 'Admin';

    echo json_encode([
        'authenticated' => true,
        'user' => 'Admin'
    ]);
    exit;
}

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

    echo json_encode(['authenticated' => false]);
    exit;
}

http_response_code(405);
echo json_encode([
    'error' => 'Method or action not allowed.'
]);
