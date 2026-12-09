<?php

declare(strict_types=1);

require __DIR__ . '/common.php';

header('X-Content-Type-Options: nosniff');


function json_response(array $data, int $status = 200): never {

    http_response_code($status);

    header('Content-Type: application/json; charset=utf-8');

    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES
    );

    exit;
}


// ========================================
// PUBLIC TRACKING DATA
// ========================================

if ($_SERVER['REQUEST_METHOD'] === 'GET') {

    $token = (string)($_GET['token'] ?? '');

    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {

        json_response([
            'ok' => false,
            'message' => 'Invalid tracking link.'
        ], 404);
    }


    $session = q(
        'SELECT s.id, s.status, s.started_at, s.last_seen, u.name
         FROM sos_sessions s
         JOIN users u ON u.id=s.user_id
         WHERE s.token=? AND u.active=1
         LIMIT 1',
        [$token]
    )->fetch();


    if (!$session) {

        json_response([
            'ok' => false,
            'message' => 'Tracking session not found.'
        ], 404);
    }


    $points = q(
        'SELECT lat, lng, accuracy, recorded_at
         FROM sos_locations
         WHERE session_id=?
         ORDER BY id DESC
         LIMIT 100',
        [$session['id']]
    )->fetchAll();


    $points = array_reverse($points);


    json_response([

        'ok' => true,

        'name' => $session['name'],

        'status' => $session['status'],

        'started_at' => $session['started_at'],

        'last_seen' => $session['last_seen'],

        'locations' => $points

    ]);
}


// ========================================
// ONLY POST REQUESTS ALLOWED BELOW
// ========================================

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {

    json_response([
        'ok' => false,
        'message' => 'Method not allowed.'
    ], 405);
}


// ========================================
// AUTHENTICATION
// ========================================

$uid = (int)($_SESSION['uid'] ?? 0);

$user = $uid ? q(
    'SELECT id, role, active
     FROM users
     WHERE id=?
     LIMIT 1',
    [$uid]
)->fetch() : false;


if (
    !$user ||
    (int)$user['active'] !== 1 ||
    $user['role'] !== 'user'
) {

    json_response([
        'ok' => false,
        'message' => 'Sign in as a user first.'
    ], 401);
}


// ========================================
// CSRF VALIDATION
// ========================================

if (
    empty($_SESSION['csrf']) ||
    !hash_equals(
        (string)$_SESSION['csrf'],
        (string)($_POST['csrf'] ?? '')
    )
) {

    json_response([
        'ok' => false,
        'message' => 'Invalid security token. Refresh the page.'
    ], 403);
}


// ========================================
// REQUEST VALIDATION
// ========================================

$sessionId = filter_var(
    $_POST['session_id'] ?? '',
    FILTER_VALIDATE_INT
);

$action = (string)($_POST['action'] ?? '');


if (
    !$sessionId ||
    !in_array($action, ['update', 'stop'], true)
) {

    json_response([
        'ok' => false,
        'message' => 'Invalid tracking request.'
    ], 400);
}


// ========================================
// VERIFY SESSION OWNER
// ========================================

$session = q(
    'SELECT id, status
     FROM sos_sessions
     WHERE id=? AND user_id=?
     LIMIT 1',
    [$sessionId, $uid]
)->fetch();


if (!$session) {

    json_response([
        'ok' => false,
        'message' => 'Tracking session not found.'
    ], 404);
}


// ========================================
// STOP TRACKING
// ========================================

if ($action === 'stop') {

    q(
        'UPDATE sos_sessions
         SET status="stopped",
             stopped_at=NOW(),
             last_seen=NOW()
         WHERE id=? AND user_id=? AND status="active"',
        [$sessionId, $uid]
    );

    logevent(
        'SOS live location sharing stopped',
        $uid
    );

    json_response([
        'ok' => true,
        'status' => 'stopped'
    ]);
}


// ========================================
// CHECK ACTIVE SESSION
// ========================================

if ($session['status'] !== 'active') {

    json_response([
        'ok' => false,
        'message' => 'This tracking session is no longer active.'
    ], 409);
}


// ========================================
// GPS VALIDATION
// ========================================

$lat = filter_var(
    $_POST['lat'] ?? '',
    FILTER_VALIDATE_FLOAT
);

$lng = filter_var(
    $_POST['lng'] ?? '',
    FILTER_VALIDATE_FLOAT
);

$accuracy = filter_var(
    $_POST['accuracy'] ?? '',
    FILTER_VALIDATE_FLOAT
);


if (
    $lat === false ||
    $lng === false ||
    abs((float)$lat) > 90 ||
    abs((float)$lng) > 180
) {

    json_response([
        'ok' => false,
        'message' => 'Invalid GPS coordinates.'
    ], 422);
}


$accuracyValue = (
    $accuracy === false || $accuracy < 0
)
    ? null
    : (float)$accuracy;


// ========================================
// SAVE LOCATION
// ========================================

q(
    'INSERT INTO sos_locations
     (session_id, lat, lng, accuracy)
     VALUES (?, ?, ?, ?)',
    [
        $sessionId,
        (float)$lat,
        (float)$lng,
        $accuracyValue
    ]
);


// ========================================
// UPDATE LAST SEEN
// ========================================

q(
    'UPDATE sos_sessions
     SET last_seen=NOW()
     WHERE id=? AND user_id=? AND status="active"',
    [$sessionId, $uid]
);


json_response([
    'ok' => true,
    'message' => 'Location updated.'
]);