<?php

require 'common.php';

process_overdue();

// Get the currently logged-in user from the database
$u = q(
    'SELECT * FROM users WHERE id=? AND active=1',
    [$_SESSION['uid'] ?? 0]
)->fetch(PDO::FETCH_ASSOC);

$id = $u['id'] ?? 0;
$admin = $u && $u['role'] === 'admin';

$msg = '';
$answer = [];
$page = $_GET['p'] ?? 'home';


// ========================================
// SHARED JOURNEY PAGE
// ========================================

if (isset($_GET['share'])) {

    header('Referrer-Policy: no-referrer');

    $j = q(
        'SELECT destination,deadline,lat,lng,status
         FROM journeys WHERE token=?',
        [$_GET['share']]
    )->fetch(PDO::FETCH_ASSOC);

    echo '<!doctype html>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta http-equiv="refresh" content="30">
    <title>Shared journey</title>
    <link rel="stylesheet" href="style.css">
    <main><section><h1>Shared journey</h1>';

    if ($j) {

        echo '<p>Destination: ' . e($j['destination']) . '</p>';
        echo '<p>Status: ' . e($j['status']) . '</p>';
        echo '<p>Next check-in deadline: ' . e($j['deadline']) . '</p>';

        echo '<p><a href="https://maps.google.com/?q=' .
            e($j['lat']) . ',' . e($j['lng']) .
            '" target="_blank" rel="noreferrer">
            Open last shared location in Google Maps</a></p>';

        echo '<p>This page refreshes every 30 seconds.</p>';

    } else {

        echo '<p>Link unavailable</p>';

    }

    echo '</section></main>';

    exit;
}


// ========================================
// IMAGE EVIDENCE ACCESS
// ========================================

if (isset($_GET['image'])) {

    if (!$u) {
        http_response_code(403);
        exit('Please sign in first.');
    }

    $r = q(
        'SELECT image,mime FROM incidents
         WHERE id=? AND (user_id=? OR ?=1)',
        [$_GET['image'], $id, (int)$admin]
    )->fetch(PDO::FETCH_ASSOC);

    if ($r && $r['image']) {

        header('Content-Type: ' . $r['mime']);
        header('X-Content-Type-Options: nosniff');

        echo $r['image'];

    } else {

        http_response_code(404);

    }

    exit;
}


// ========================================
// POST REQUESTS
// ========================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    try {

        // CSRF protection
        if (
            empty($_SESSION['csrf']) ||
            !hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')
        ) {
            throw new Exception('Invalid request. Please refresh the page.');
        }

        $a = $_POST['action'] ?? '';
        $p = $_POST;


        // ========================================
        // REGISTRATION
        // ========================================

        if ($a === 'register') {

            if (
                !filter_var($p['email'] ?? '', FILTER_VALIDATE_EMAIL) ||
                strlen($p['password'] ?? '') < 8
            ) {
                throw new Exception(
                    'Valid email and 8-character password required.'
                );
            }

            if (empty($p['name'])) {
                throw new Exception('Name is required.');
            }

            q(
                'INSERT INTO users(name,email,password)
                 VALUES (?,?,?)',
                [
                    trim($p['name']),
                    strtolower(trim($p['email'])),
                    password_hash($p['password'], PASSWORD_DEFAULT)
                ]
            );

            $msg = 'Registered successfully. Please sign in.';
            $page = 'login';
        }


        // ========================================
        // LOGIN
        // ========================================

        elseif ($a === 'login') {

            $email = strtolower(trim($p['email'] ?? ''));
            $password = $p['password'] ?? '';
            $portal = $p['portal'] ?? 'user';

            if (!in_array($portal, ['user', 'admin'], true)) {
                throw new Exception('Invalid login option.');
            }

            $r = q(
                'SELECT * FROM users
                 WHERE email=? AND active=1
                 LIMIT 1',
                [$email]
            )->fetch(PDO::FETCH_ASSOC);

            if (!$r || !password_verify($password, $r['password'])) {
                throw new Exception('Invalid email or password.');
            }

            // Check role against selected login portal
            if ($portal === 'admin' && $r['role'] !== 'admin') {
                throw new Exception(
                    'This account is not an administrator.'
                );
            }

            if ($portal === 'user' && $r['role'] !== 'user') {
                throw new Exception(
                    'Administrators must use the Admin login option.'
                );
            }

            // Regenerate session ID after successful authentication
            session_regenerate_id(true);

            $_SESSION['uid'] = (int)$r['id'];

            logevent('Login', $r['id']);

            header(
                'Location: index.php' .
                ($r['role'] === 'admin' ? '?p=admin' : '?p=home')
            );

            exit;
        }

        // ========================================
        // FORGOT PASSWORD: REQUEST RESET EMAIL
        // ========================================
        elseif ($a === 'forgot_password') {
            $email = strtolower(trim((string)($p['email'] ?? '')));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new Exception('Please enter a valid email address.');
            }

            // Always show the same message to avoid revealing registered accounts.
            $msg = 'If an active user account matches that email, a password reset link will be sent.';
            $account = q(
                'SELECT id,name,email FROM users WHERE email=? AND role="user" AND active=1 LIMIT 1',
                [$email]
            )->fetch(PDO::FETCH_ASSOC);

            if ($account) {
                $rawToken = bin2hex(random_bytes(32));
                $tokenHash = hash('sha256', $rawToken);
                q('DELETE FROM password_resets WHERE user_id=?', [(int)$account['id']]);
                q(
                    'INSERT INTO password_resets(user_id,token_hash,expires_at) VALUES (?,?,DATE_ADD(NOW(), INTERVAL 60 MINUTE))',
                    [(int)$account['id'], $tokenHash]
                );
                $resetUrl = rtrim((string)$c['base_url'], '/') . '/index.php?p=reset&token=' . rawurlencode($rawToken);
                if (!send_password_reset_email((string)$account['email'], (string)$account['name'], $resetUrl)) {
                    // Keep the public response generic; details are written to the PHP error log.
                    q('DELETE FROM password_resets WHERE token_hash=?', [$tokenHash]);
                }
            }
            $page = 'login';
        }

        // ========================================
        // FORGOT PASSWORD: SAVE NEW PASSWORD
        // ========================================
        elseif ($a === 'reset_password') {
            $token = (string)($p['token'] ?? '');
            $newPassword = (string)($p['password'] ?? '');
            $confirmPassword = (string)($p['confirm_password'] ?? '');
            if (strlen($newPassword) < 8) {
                throw new Exception('Password must contain at least 8 characters.');
            }
            if (!hash_equals($newPassword, $confirmPassword)) {
                throw new Exception('The passwords do not match.');
            }
            if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
                throw new Exception('This password reset link is invalid or expired.');
            }

            $tokenHash = hash('sha256', $token);
            $reset = q(
                'SELECT pr.id,pr.user_id FROM password_resets pr '
                . 'INNER JOIN users u ON u.id=pr.user_id '
                . 'WHERE pr.token_hash=? AND pr.used_at IS NULL AND pr.expires_at>NOW() '
                . 'AND u.active=1 AND u.role="user" LIMIT 1',
                [$tokenHash]
            )->fetch(PDO::FETCH_ASSOC);
            if (!$reset) {
                throw new Exception('This password reset link is invalid or expired.');
            }

            q('UPDATE users SET password=? WHERE id=?', [
                password_hash($newPassword, PASSWORD_DEFAULT), (int)$reset['user_id']
            ]);
            q('UPDATE password_resets SET used_at=NOW() WHERE id=?', [(int)$reset['id']]);
            q('DELETE FROM password_resets WHERE user_id=? AND id<>?', [(int)$reset['user_id'], (int)$reset['id']]);
            logevent('Password reset', (int)$reset['user_id']);
            $msg = 'Your password has been reset successfully. Please sign in with your new password.';
            $page = 'login';
        }

        // ========================================
        // AUTHENTICATED ACTIONS
        // ========================================
        else {

            if (!$u) {
                throw new Exception('Please sign in first.');
            }

            // Actions only an administrator can perform
            $adminActions = [
                'moderate',
                'userstatus',
                'setrole',
                'settings'
            ];

            // User-specific actions
            $userActions = [
    'profile',
    'contact',
    'delete_contact',
    'sos',
    'incident',
    'edit_incident',
    'journey',
    'checkin',
    'finish',
    'delete_journey',
    'chat'
];

            // Verify role before executing an action
            if (in_array($a, $adminActions, true) && !$admin) {
                http_response_code(403);
                throw new Exception(
                    'Access denied. Administrator permission required.'
                );
            }

            if (in_array($a, $userActions, true) && $admin) {
                http_response_code(403);
                throw new Exception(
                    'This action is not available in the administrator portal.'
                );
            }

            if ($a !== 'logout' &&
                !in_array($a, $adminActions, true) &&
                !in_array($a, $userActions, true)) {

                throw new Exception('Invalid action.');
            }


            // ========================================
            // LOGOUT
            // ========================================

            switch ($a) {

                case 'logout':

                    logevent('Logout', $id);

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

                    header('Location: index.php');
                    exit;


                // ========================================
                // USER PROFILE
                // ========================================

                case 'profile':

                    $profileName = trim((string)($p['name'] ?? ''));
                    $profileEmail = strtolower(trim((string)($p['email'] ?? '')));
                    if ($profileName === '' || (function_exists('mb_strlen') ? mb_strlen($profileName, 'UTF-8') : strlen($profileName)) > 100) {
                        throw new Exception('Please enter a name (maximum 100 characters).');
                    }
                    if (!filter_var($profileEmail, FILTER_VALIDATE_EMAIL)) {
                        throw new Exception('Please enter a valid email address.');
                    }
                    $duplicate = q(
                        'SELECT id FROM users WHERE email=? AND id<>? LIMIT 1',
                        [$profileEmail, $id]
                    )->fetchColumn();
                    if ($duplicate) {
                        throw new Exception('That email address is already used by another account.');
                    }
                    q('UPDATE users SET name=?,email=? WHERE id=?', [$profileName, $profileEmail, $id]);
                    $u['name'] = $profileName;
                    $u['email'] = $profileEmail;
                    $msg = 'Your profile has been updated successfully.';
                    break;


                // ========================================
                // TRUSTED CONTACTS
                // ========================================

                case 'contact':

                    if (!filter_var(
                        $p['email'] ?? '',
                        FILTER_VALIDATE_EMAIL
                    )) {
                        throw new Exception('Invalid email.');
                    }

                    if (!empty($p['cid'])) {

                        q(
                            'UPDATE contacts
                             SET name=?,email=?
                             WHERE id=? AND user_id=?',
                            [
                                $p['name'],
                                $p['email'],
                                $p['cid'],
                                $id
                            ]
                        );

                    } else {

                        q(
                            'INSERT INTO contacts(user_id,name,email)
                             VALUES (?,?,?)',
                            [$id, $p['name'], $p['email']]
                        );
                    }

                    break;


                case 'delete_contact':

                    q(
                        'DELETE FROM contacts
                         WHERE id=? AND user_id=?',
                        [$p['cid'], $id]
                    );

                    break;


                // ========================================
                // EMERGENCY SOS
                // ========================================

                case 'sos':

                    // SOS must still work even when GPS permission is denied.
                    $contactCount = q(
                        'SELECT COUNT(*) FROM contacts WHERE user_id=?',
                        [$id]
                    )->fetchColumn();

                    if (!$contactCount) {
                        throw new Exception(
                            'Please add at least one trusted contact first.'
                        );
                    }

                    $lat = filter_var($p['lat'] ?? '', FILTER_VALIDATE_FLOAT);
                    $lng = filter_var($p['lng'] ?? '', FILTER_VALIDATE_FLOAT);

                    $validLocation = (
                        $lat !== false &&
                        $lng !== false &&
                        abs($lat) <= 90 &&
                        abs($lng) <= 180
                    );

                    // Create a private, unguessable SOS tracking session.
                    $trackingToken = bin2hex(random_bytes(32));

                    q(
                        'INSERT INTO sos_sessions (user_id, token, status, last_seen)
                         VALUES (?, ?, "active", NOW())',
                        [$id, $trackingToken]
                    );

                    $sessionId = (int)$db->lastInsertId();

                    // Save the first GPS point when the browser supplied one.
                    if ($validLocation) {
                        q(
                            'INSERT INTO sos_locations (session_id, lat, lng, accuracy)
                             VALUES (?, ?, ?, ?)',
                            [$sessionId, $lat, $lng, null]
                        );
                    }

                    $trackingUrl = rtrim($c['base_url'], '/') .
                        '/track.php?token=' . rawurlencode($trackingToken);

                    $locationText = $validLocation
                        ? 'Initial location: https://maps.google.com/?q=' . $lat . ',' . $lng
                        : 'Initial GPS location is not available yet. If location permission is granted and the user keeps the page open, updates may appear on the live tracking page.';

                    $emailBody =
                        "EMERGENCY SOS ALERT\n\n" .
                        'Name: ' . $u['name'] . "\n" .
                        'Email: ' . $u['email'] . "\n" .
                        'Time: ' . date('d M Y, h:i A') . "\n\n" .
                        'This person may need urgent assistance. Please try to contact them immediately.' . "\n\n" .
                        $locationText . "\n\n" .
                        "LIVE LOCATION TRACKING (open this link):\n" .
                        $trackingUrl . "\n\n" .
                        'Women Shield Emergency Alert';

                    $msg = sendalert(
                        $id,
                        'EMERGENCY SOS - Women Shield',
                        $emailBody
                    );

                    logevent('Emergency SOS requested; tracking session ' . $sessionId, $id);

                    break;


                // ========================================
                // INCIDENT REPORTING
                // ========================================

                case 'incident':

                    // Validate location and required fields.
                    [$lat, $lng] = coords();

                    $description = trim((string)($p['description'] ?? ''));
                    $occurred = trim((string)($p['occurred'] ?? ''));
                    $area = trim((string)($p['area'] ?? ''));

                    if ($description === '' || $occurred === '' || $area === '') {
                        throw new Exception('Please complete all required incident details.');
                    }

                    $validCategories = ['Harassment', 'Stalking', 'Theft', 'Assault', 'Other'];
                    $inputCategory = (string)($p['category'] ?? 'Other');
                    if (!in_array($inputCategory, $validCategories, true)) {
                        $inputCategory = 'Other';
                    }

                    $sev = max(1, min(5, (int)($p['severity'] ?? 1)));
                    $incidentTimestamp = strtotime($occurred);
                    if ($incidentTimestamp === false) {
                        throw new Exception('Invalid incident date or time.');
                    }

                    // Count nearby verified reports with valid coordinates.
                    $hist = q(
                        'SELECT COUNT(*) FROM incidents
                         WHERE status="verified" AND lat IS NOT NULL AND lng IS NOT NULL
                         AND ABS(lat-?)<0.01 AND ABS(lng-?)<0.01',
                        [$lat, $lng]
                    )->fetchColumn();

                    // Send the exact JSON fields expected by the Flask /classify endpoint.
                    // The Python service must be running at config.php -> ai_url.
                    $aiPayload = [
                        'text' => $description,
                        'severity' => $sev,
                        'hour' => (int)date('H', $incidentTimestamp),
                        'history' => (int)$hist,
                        'category' => $inputCategory
                    ];

                    $aiResult = ai('/classify', $aiPayload);

                    // Validate the response before saving it. Never trust an AI category
                    // or score unless it matches the expected format and allowed range.
                    $cat = $inputCategory;
                    if (
                        isset($aiResult['category']) &&
                        is_string($aiResult['category']) &&
                        in_array($aiResult['category'], $validCategories, true)
                    ) {
                        $cat = $aiResult['category'];
                    }

                    $score = null;
                    if (
                        isset($aiResult['score']) &&
                        is_numeric($aiResult['score']) &&
                        (float)$aiResult['score'] >= 0 &&
                        (float)$aiResult['score'] <= 100
                    ) {
                        $score = (int)round((float)$aiResult['score']);
                    }

                    if (isset($aiResult['reason']) && is_string($aiResult['reason']) &&
                        trim($aiResult['reason']) !== '') {
                        $reason = trim($aiResult['reason']);
                    } else {
                        $reason = 'AI unavailable; score not calculated. Check that the Flask service is running and config.php ai_url is http://127.0.0.1:5000.';
                    }

                    // Log only response metadata, not the user's incident description.
                    if ($score === null) {
                        error_log(
                            'Women Shield incident AI did not return a valid score. Response keys: ' .
                            implode(',', array_keys($aiResult))
                        );
                    }

                    // Validate and read optional evidence image.
                    $img = null;
                    $mime = null;
                    if (isset($_FILES['image']) && $_FILES['image']['error'] !== UPLOAD_ERR_NO_FILE) {
                        $f = $_FILES['image'];
                        if ($f['error'] !== UPLOAD_ERR_OK) {
                            throw new Exception('Image upload failed.');
                        }
                        if ($f['size'] > 2000000) {
                            throw new Exception('Image must be JPG/PNG/WebP under 2 MB.');
                        }
                        $mime = mime_content_type($f['tmp_name']);
                        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
                            throw new Exception('Only JPG, PNG or WebP images are allowed.');
                        }
                        $img = file_get_contents($f['tmp_name']);
                        if ($img === false) {
                            throw new Exception('Could not read the uploaded image.');
                        }
                    }

                    // Save the report and the AI result. This is q(SQL, parameters),
                    // not q(ai(...)).
                    q(
                        'INSERT INTO incidents
                         (user_id,description,category,severity,occurred,area,lat,lng,score,reason,image,mime)
                         VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
                        [
                            $id,
                            $description,
                            $cat,
                            $sev,
                            date('Y-m-d H:i:s', $incidentTimestamp),
                            $area,
                            $lat,
                            $lng,
                            $score,
                            $reason,
                            $img,
                            $mime
                        ]
                    );

                    logevent('Incident reported; AI score: ' . ($score === null ? 'unavailable' : $score), $id);
                    $msg = $score === null
                        ? 'Incident submitted. AI scoring is currently unavailable; your report is pending verification.'
                        : 'Incident submitted successfully. AI risk score: ' . $score . '/100. Your report is pending verification.';

                    break;


                // ========================================
                // EDIT OWN PENDING INCIDENT REPORT
                // ========================================

                case 'edit_incident':

                    $reportId = filter_var($p['rid'] ?? '', FILTER_VALIDATE_INT);
                    if (!$reportId || $reportId < 1) {
                        throw new Exception('Invalid incident report.');
                    }

                    // Users may edit only their own pending reports.
                    $old = q(
                        'SELECT * FROM incidents
                         WHERE id=? AND user_id=? AND status="pending"
                         LIMIT 1',
                        [$reportId, $id]
                    )->fetch(PDO::FETCH_ASSOC);

                    if (!$old) {
                        throw new Exception('This report cannot be edited. Only your own pending reports can be edited.');
                    }

                    $description = trim((string)($p['description'] ?? ''));
                    $area = trim((string)($p['area'] ?? ''));
                    $occurred = trim((string)($p['occurred'] ?? ''));

                    if ($description === '' || $area === '' || $occurred === '') {
                        throw new Exception('Please complete all required incident details.');
                    }
                    if (mb_strlen($description) > 10000 || mb_strlen($area) > 150) {
                        throw new Exception('Description or area is too long.');
                    }

                    $validCategories = ['Harassment', 'Stalking', 'Theft', 'Assault', 'Other'];
                    $inputCategory = (string)($p['category'] ?? 'Other');
                    if (!in_array($inputCategory, $validCategories, true)) {
                        $inputCategory = 'Other';
                    }

                    $severity = max(1, min(5, (int)($p['severity'] ?? 1)));
                    $incidentTimestamp = strtotime($occurred);
                    if ($incidentTimestamp === false) {
                        throw new Exception('Invalid incident date or time.');
                    }

                    // Keep the original incident coordinates; editing text does not silently move the pin.
                    $lat = $old['lat'];
                    $lng = $old['lng'];

                    $historyCount = 0;
                    if ($lat !== null && $lng !== null) {
                        $historyCount = (int)q(
                            'SELECT COUNT(*) FROM incidents
                             WHERE id<>? AND status="verified"
                             AND lat IS NOT NULL AND lng IS NOT NULL
                             AND ABS(lat-?)<0.01 AND ABS(lng-?)<0.01',
                            [$reportId, $lat, $lng]
                        )->fetchColumn();
                    }

                    $aiResult = ai('/classify', [
                        'text' => $description,
                        'severity' => $severity,
                        'hour' => (int)date('H', $incidentTimestamp),
                        'history' => $historyCount,
                        'category' => $inputCategory
                    ]);

                    $category = $inputCategory;
                    if (isset($aiResult['category']) &&
                        is_string($aiResult['category']) &&
                        in_array($aiResult['category'], $validCategories, true)) {
                        $category = $aiResult['category'];
                    }

                    $score = null;
                    if (isset($aiResult['score']) && is_numeric($aiResult['score']) &&
                        (float)$aiResult['score'] >= 0 && (float)$aiResult['score'] <= 100) {
                        $score = (int)round((float)$aiResult['score']);
                    }

                    $reason = isset($aiResult['reason']) && is_string($aiResult['reason'])
                        ? trim($aiResult['reason'])
                        : 'AI unavailable; report updated without a new AI score.';

                    // Keep the existing evidence unless a valid replacement is uploaded.
                    $image = $old['image'];
                    $mime = $old['mime'];

                    if (isset($_FILES['image']) && $_FILES['image']['error'] !== UPLOAD_ERR_NO_FILE) {
                        $file = $_FILES['image'];
                        if ($file['error'] !== UPLOAD_ERR_OK || $file['size'] > 2000000) {
                            throw new Exception('Image must upload successfully and be under 2 MB.');
                        }
                        $newMime = mime_content_type($file['tmp_name']);
                        if (!in_array($newMime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
                            throw new Exception('Only JPG, PNG or WebP images are allowed.');
                        }
                        $image = file_get_contents($file['tmp_name']);
                        if ($image === false) {
                            throw new Exception('Could not read the uploaded image.');
                        }
                        $mime = $newMime;
                    }

                    // Save a snapshot of the previous version for audit/history.
                    q(
                        'INSERT INTO incident_edit_history
                         (incident_id,user_id,old_description,old_category,old_severity,old_occurred,old_area,edited_at)
                         VALUES (?,?,?,?,?,?,?,NOW())',
                        [$reportId, $id, $old['description'], $old['category'],
                         $old['severity'], $old['occurred'], $old['area']]
                    );

                    q(
                        'UPDATE incidents
                         SET description=?,category=?,severity=?,occurred=?,area=?,
                             score=?,reason=?,image=?,mime=?
                         WHERE id=? AND user_id=? AND status="pending"',
                        [$description, $category, $severity,
                         date('Y-m-d H:i:s', $incidentTimestamp), $area,
                         $score, $reason, $image, $mime, $reportId, $id]
                    );

                    logevent('Edited pending incident report #' . $reportId, $id);
                    $msg = 'Your report was updated. The AI score has been recalculated where available.';
                    break;


                // ========================================
                // CREATE / START JOURNEY
                // ========================================

                case 'journey':

                    $destination = trim((string)($p['destination'] ?? ''));
                    $deadlineInput = trim((string)($p['deadline'] ?? ''));

                    if ($destination === '') {
                        throw new Exception('Please enter your destination.');
                    }

                    if (function_exists('mb_strlen') ? mb_strlen($destination, 'UTF-8') > 255 : strlen($destination) > 255) {
                        throw new Exception('Destination is too long.');
                    }

                    // datetime-local values are interpreted in the configured PHP timezone.
                    $deadlineTimestamp = strtotime($deadlineInput);
                    if ($deadlineInput === '' || $deadlineTimestamp === false || $deadlineTimestamp <= time()) {
                        throw new Exception('Please select a valid future check-in deadline.');
                    }

                    $lat = filter_var($p['lat'] ?? '', FILTER_VALIDATE_FLOAT);
                    $lng = filter_var($p['lng'] ?? '', FILTER_VALIDATE_FLOAT);

                    if (
                        $lat === false ||
                        $lng === false ||
                        abs((float)$lat) > 90 ||
                        abs((float)$lng) > 180
                    ) {
                        throw new Exception('Please detect your current location first.');
                    }

                    $shareToken = bin2hex(random_bytes(32));

                    q(
                        'INSERT INTO journeys
                         (user_id, destination, deadline, lat, lng, status, token)
                         VALUES (?, ?, ?, ?, ?, "active", ?)',
                        [
                            $id,
                            $destination,
                            date('Y-m-d H:i:s', $deadlineTimestamp),
                            (float)$lat,
                            (float)$lng,
                            $shareToken
                        ]
                    );

                    $msg = 'Your journey has started successfully. Your private sharing link is ready.';
                    break;


                // ========================================
                // JOURNEY CHECK-IN
                // ========================================

                case 'checkin':

                    $journeyId = filter_var(
                        $p['jid'] ?? '',
                        FILTER_VALIDATE_INT
                    );

                    if (!$journeyId || $journeyId < 1) {
                        throw new Exception('Invalid journey.');
                    }

                    $journey = q(
                        'SELECT id, deadline, lat, lng
                         FROM journeys
                         WHERE id=? AND user_id=? AND status="active"
                         LIMIT 1',
                        [$journeyId, $id]
                    )->fetch(PDO::FETCH_ASSOC);

                    if (!$journey) {
                        throw new Exception('Active journey not found.');
                    }

                    $lat = $journey['lat'];
                    $lng = $journey['lng'];

                    $newLat = filter_var($p['lat'] ?? '', FILTER_VALIDATE_FLOAT);
                    $newLng = filter_var($p['lng'] ?? '', FILTER_VALIDATE_FLOAT);

                    if (
                        $newLat !== false &&
                        $newLng !== false &&
                        abs((float)$newLat) <= 90 &&
                        abs((float)$newLng) <= 180
                    ) {
                        $lat = (float)$newLat;
                        $lng = (float)$newLng;
                    }

                    $oldDeadline = strtotime($journey['deadline']);
                    if ($oldDeadline === false) {
                        throw new Exception('Invalid journey deadline.');
                    }

                    // Extend from the later of the current deadline or now.
                    $newDeadline = date(
                        'Y-m-d H:i:s',
                        max($oldDeadline, time()) + 1800
                    );

                    q(
                        'UPDATE journeys
                         SET lat=?, lng=?, deadline=?
                         WHERE id=? AND user_id=? AND status="active"',
                        [$lat, $lng, $newDeadline, $journeyId, $id]
                    );

                    $msg = 'Check-in successful. Your new deadline is ' .
                        date('d M Y, h:i A', strtotime($newDeadline)) . '.';

                    break;


                // ========================================
                // FINISH JOURNEY
                // ========================================

                case 'finish':

                    $journeyId = filter_var(
                        $p['jid'] ?? '',
                        FILTER_VALIDATE_INT
                    );

                    if (!$journeyId || $journeyId < 1) {
                        throw new Exception('Invalid journey.');
                    }

                    $updated = q(
                        'UPDATE journeys
                         SET status="finished", token=NULL
                         WHERE id=? AND user_id=? AND status="active"',
                        [$journeyId, $id]
                    );

                    if ($updated->rowCount() < 1) {
                        throw new Exception('Active journey not found or already ended.');
                    }

                    $msg = 'Journey sharing has ended successfully.';

                    break;


                // ========================================
                // DELETE JOURNEY HISTORY
                // ========================================

                case 'delete_journey':

                    $journeyId = filter_var(
                        $p['jid'] ?? '',
                        FILTER_VALIDATE_INT
                    );

                    if (!$journeyId || $journeyId < 1) {
                        throw new Exception('Invalid journey.');
                    }

                    $journey = q(
                        'SELECT id, status
                         FROM journeys
                         WHERE id=? AND user_id=?
                         LIMIT 1',
                        [$journeyId, $id]
                    )->fetch(PDO::FETCH_ASSOC);

                    if (!$journey) {
                        throw new Exception('Journey not found.');
                    }

                    if ($journey['status'] === 'active') {
                        throw new Exception('Please end the journey before deleting it.');
                    }

                    q(
                        'DELETE FROM journeys
                         WHERE id=? AND user_id=? AND status<>"active"',
                        [$journeyId, $id]
                    );

                    $msg = 'Journey history deleted successfully.';

                    break;


                // ========================================
                // GROQ AI CHATBOT
                // ========================================

                case 'chat':

                    $answer = ai('/chat', [
                        'question' => $p['question']
                    ]);

                    if (!$answer) {

                        $answer = [
                            'answer' =>
                            'AI unavailable. If in immediate danger, contact emergency services directly.'
                        ];
                    }

                    break;


                // ========================================
                // ADMIN: INCIDENT MODERATION
                // ========================================

                case 'moderate':

                    if (!in_array(
                        $p['status'] ?? '',
                        ['verified', 'rejected', 'pending'],
                        true
                    )) {
                        throw new Exception('Invalid report status.');
                    }

                    q(
                        'UPDATE incidents SET status=? WHERE id=?',
                        [$p['status'], $p['rid']]
                    );

                    break;


                // ========================================
                // ADMIN: USER STATUS
                // ========================================

                case 'userstatus':

                    if (!in_array(
                        (string)($p['active'] ?? ''),
                        ['0', '1'],
                        true
                    )) {
                        throw new Exception('Invalid account status.');
                    }
                    
                    // Account status update logic is handled by the administrator module.
                    break;


                // ========================================
                // ADMIN: SYSTEM SETTINGS
                // ========================================

                case 'settings':

                    $days = (int)($p['days'] ?? 0);

                    if ($days < 30 || $days > 3650) {
                        throw new Exception(
                            'Retention must be between 30 and 3650 days.'
                        );
                    }

                    q(
                        'UPDATE settings
                         SET value=?
                         WHERE name="retention_days"',
                        [$days]
                    );

                    break;
            }


            logevent($a);

            if (!$msg) {
                $msg = 'Request processed successfully.';
            }
        }

    } catch (Throwable $ex) {

        if ($ex instanceof PDOException) {

            $msg = ((string)$ex->getCode() === '23000')
                ? 'This email is already registered.'
                : 'Database operation failed.';

        } else {

            $msg = $ex->getMessage();
        }
    }
}


// ========================================
// ROLE-BASED PAGE ACCESS
// ========================================

// Admin-only page
if ($page === 'admin' && !$admin) {

    http_response_code(403);

    $msg = 'Access denied: administrator permission required.';

    $page = 'home';
}

// Admin cannot use the normal user portal
if ($admin && in_array(
    $page,
    ['home', 'contacts', 'sos', 'incident', 'journey', 'chat'],
    true
)) {
    $page = 'admin';
}

// Logged-in users cannot return to login/register pages
if ($u && in_array(
    $page,
    ['login', 'register', 'adminlogin'],
    true
)) {
    $page = $admin ? 'admin' : 'home';
}

// Allow only known pages
$allowedPages = $admin
    ? ['admin', 'map', 'analytics', 'profile']
    : [
        'home', 'profile', 'contacts', 'sos',
        'incident', 'map', 'journey', 'analytics', 'chat'
    ];

if ($u && !in_array($page, $allowedPages, true)) {

    http_response_code(403);

    $msg = 'You do not have permission to access this page.';

    $page = $admin ? 'admin' : 'home';
}


// Get the user's current SOS tracking session for the SOS page.
$activeSosSession = null;
if ($u && !$admin && $page === 'sos') {
    $activeSosSession = q(
        'SELECT id, started_at, last_seen
         FROM sos_sessions
         WHERE user_id=? AND status="active"
         ORDER BY id DESC LIMIT 1',
        [$id]
    )->fetch(PDO::FETCH_ASSOC) ?: null;
}


// ========================================
// HELPER FUNCTIONS
// ========================================

function loc() {

    // Use form-scoped classes rather than repeated IDs because a page can
    // contain several location forms (start journey and check-in forms).
    echo '<div class="location journey-location">
<input type="hidden" name="lat" class="journey-lat">
<input type="hidden" name="lng" class="journey-lng">

<button type="button" onclick="getJourneyLocation(this)">
    Use My Current Location
</button>

<p class="journey-location-status" role="status" aria-live="polite"></p>
    </div>';
}

function field(string $name, string $label, string $type = 'text'): void {

    echo '<label>' . e($label) .
        '<input required name="' . e($name) .
        '" type="' . e($type) . '"></label>';
}

function submit(string $s): void {

    echo '<button type="submit">' . e($s) .
        '</button></form>';
}

?>

<!doctype html>
<html lang="en">

<head>

<meta charset="utf-8">

<meta name="viewport" content="width=device-width,initial-scale=1">

<title>Women Shield</title>

<link rel="stylesheet"
href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">

<link rel="stylesheet"
href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">

<link href="https://fonts.googleapis.com/css2?family=Hind+Siliguri:wght@400;600;700&display=swap"
rel="stylesheet">

<link rel="stylesheet" href="style.css">

</head>

<body>

<header>

<a href="index.php" class="brand">◈ Women Shield</a>

<span>Safety starts with connection</span>

</header>


<div class="layout">


<!-- ========================================
     NAVIGATION
======================================== -->

<nav>

<?php if ($u): ?>

    <?php

    $navigation = $admin
        ? [
            'admin' => 'Admin Dashboard',
            'map' => 'Safety map',
            'analytics' => 'Incident analytics',
            'profile' => 'My profile'
        ]
        : [
            'home' => 'Overview',
            'profile' => 'My profile',
            'contacts' => 'Trusted contacts',
            'sos' => 'Emergency SOS',
            'incident' => 'Report incident',
            'map' => 'Safety map',
            'journey' => 'Journey monitoring',
            'analytics' => 'Incident analytics',
            'chat' => 'AI safety assistant'
        ];

    foreach ($navigation as $k => $v) {

        echo '<a href="?p=' . e($k) .
            '" class="' .
            ($page === $k ? 'selected' : '') .
            '">' . e($v) . '</a>';
    }

    ?>

    <?php form('logout'); ?>

    <?php submit('Sign out'); ?>

<?php else: ?>

    <a href="?p=home">Home</a>

    <a href="?p=login">User</a>

    <a href="?p=adminlogin">Admin</a>

<?php endif; ?>

</nav>


<main>

<?php

if ($msg) {
    echo '<div class="notice">' . e($msg) . '</div>';
}


// ========================================
// PUBLIC PAGES
// ========================================

if (!$u) {

?>

<section class="hero">

<small>YOUR SAFETY COMPANION</small>

<h1>Move with confidence.<br>Stay connected.</h1>

<p>
Emergency contacts, incident insights and trusted
safety guidance in one place.
</p>

</section>


<?php if ($page === 'login'): ?>

<div class="auth">

<section>

<h2>User sign in</h2>

<?php form('login'); ?>

<?php field('email', 'Email', 'email'); ?>

<?php field('password', 'Password', 'password'); ?>

<?php submit('Sign in'); ?>

<p class="switch">
<a href="?p=forgot">Forgot password?</a>
</p>

<p class="switch">
New user?
<a href="?p=register">Register first</a>
</p>

<p class="switch">
<a href="?p=home">← Choose another option</a>
</p>

</section>

</div>


<?php elseif ($page === 'forgot'): ?>

<div class="auth">
<section>
<h2>Forgot password</h2>
<p>Enter the email address linked to your Women Shield user account. If it matches an active account, we will send a reset link.</p>
<?php form('forgot_password'); ?>
<?php field('email', 'Registered email', 'email'); ?>
<?php submit('Send reset link'); ?>
<p class="switch"><a href="?p=login">← Back to sign in</a></p>
</section>
</div>

<?php elseif ($page === 'reset'): ?>

<?php
$resetToken = (string)($_GET['token'] ?? '');
$resetTokenValid = false;
if (preg_match('/^[a-f0-9]{64}$/', $resetToken)) {
    $resetTokenValid = (bool)q(
        'SELECT pr.id FROM password_resets pr INNER JOIN users u ON u.id=pr.user_id '
        . 'WHERE pr.token_hash=? AND pr.used_at IS NULL AND pr.expires_at>NOW() '
        . 'AND u.active=1 AND u.role="user" LIMIT 1',
        [hash('sha256', $resetToken)]
    )->fetchColumn();
}
?>
<div class="auth">
<section>
<h2>Set a new password</h2>
<?php if ($resetTokenValid): ?>
<?php form('reset_password'); ?>
<input type="hidden" name="token" value="<?=e($resetToken)?>">
<?php field('password', 'New Password (at least 8 characters)', 'password'); ?>
<?php field('confirm_password', 'Confirm new password', 'password'); ?>
<?php submit('Reset password'); ?>
<?php else: ?>
<p>This password reset link is invalid, expired, or has already been used.</p>
<p class="switch"><a href="?p=forgot">Request a new reset link</a></p>
<?php endif; ?>
</section>
</div>

<?php elseif ($page === 'register'): ?>

<div class="auth">

<section>

<h2>Create user account</h2>

<?php form('register'); ?>

<?php field('name', 'Full name'); ?>

<?php field('email', 'Email', 'email'); ?>

<?php field('password', 'Password (at least 8 characters)', 'password'); ?>

<?php submit('Register'); ?>

<p class="switch">
Already have an account?
<a href="?p=login">Sign in</a>
</p>

</section>

</div>


<?php elseif ($page === 'adminlogin'): ?>

<div class="auth">

<section>

<h2>Admin sign in</h2>

<p>Only administrators can sign in here.</p>

<?php form('login'); ?>

<input type="hidden" name="portal" value="admin">

<?php field('email', 'Admin email', 'email'); ?>

<?php field('password', 'Password', 'password'); ?>

<?php submit('Sign in as admin'); ?>

<p class="switch">
Admin accounts are created by an existing administrator.
</p>

<p class="switch">
<a href="?p=home">← Choose another option</a>
</p>

</section>

</div>


<?php else: ?>

<h2 class="choose">Who are you?</h2>

<div class="roles">

<a class="role-card" href="?p=login">

<span class="role-icon">👤</span>

<h2>User</h2>

<p>
Send SOS alerts, report incidents, use the safety map,
share journeys and ask the AI assistant.
</p>

<span class="role-go">Continue as user →</span>

</a>


<a class="role-card" href="?p=adminlogin">

<span class="role-icon">🛡️</span>

<h2>Admin</h2>

<p>
Review reports, manage users and roles,
and monitor system activity.
</p>

<span class="role-go">Continue as admin →</span>

</a>

</div>

<?php endif; ?>


<?php

// ========================================
// AUTHENTICATED USER / ADMIN PAGES
// ========================================

} else {

switch ($page) {


// ========================================
// USER HOME
// ========================================

case 'home':

?>

<section class="hero">

<small>PERSONAL SAFETY DASHBOARD</small>

<h1>Hello, <?=e($u['name'])?></h1>

<p>
Stay informed. Stay connected.
Take control of your safety.
</p>

<a class="danger" href="?p=sos">Emergency SOS</a>

</section>


<div class="cards">

<?php

foreach ([
    'contacts' => 'Trusted contacts',
    'incident' => 'Report an incident',
    'map' => 'Explore safety map',
    'journey' => 'Monitor a journey',
    'analytics' => 'Explore trends',
    'chat' => 'Ask AI assistant'
] as $k => $v) {

    echo '<section><h2>' . e($v) .
        '</h2><a href="?p=' . e($k) .
        '">Open module →</a></section>';
}

?>

</div>

<?php

break;


// ========================================
// PROFILE
// ========================================

case 'profile':

?>

<section>

<h1>My profile</h1>

<?php form('profile'); ?>

<label>Full name
<input name="name" type="text" maxlength="100" required value="<?=e($u['name'])?>">
</label>

<label>Email address
<input name="email" type="email" maxlength="190" required value="<?=e($u['email'])?>">
</label>

<?php submit('Save profile'); ?>

</section>

<?php

break;


// ========================================
// TRUSTED CONTACTS
// ========================================

case 'contacts':

?>

<section>

<h1>Trusted contacts</h1>

<?php form('contact'); ?>

<?php field('name', 'Name'); ?>

<?php field('email', 'Email', 'email'); ?>

<?php submit('Add contact'); ?>


<?php foreach (
    q('SELECT * FROM contacts WHERE user_id=?', [$id])
    as $r
): ?>

<?php form('contact'); ?>

<input type="hidden" name="cid" value="<?=e($r['id'])?>">

<input name="name" value="<?=e($r['name'])?>">

<input name="email" type="email" value="<?=e($r['email'])?>">

<?php submit('Update'); ?>


<?php form('delete_contact'); ?>

<input type="hidden" name="cid" value="<?=e($r['id'])?>">

<?php submit('Delete'); ?>

<?php endforeach; ?>

</section>

<?php

break;


// ========================================
// EMERGENCY SOS
// ========================================

case 'sos':

?>

<section>

<h1>Emergency SOS</h1>

<p>
In immediate danger, call emergency services directly.
Email may be delayed.
</p>

<a href="tel:999">Call 999</a>

<form method="post" id="sos-form" data-sos-form>
    <?php csrf(); ?>
    <input type="hidden" name="action" value="sos">
    <input type="hidden" name="lat" id="sos-lat" value="">
    <input type="hidden" name="lng" id="sos-lng" value="">

    <button type="submit" id="sos-submit" class="danger">
        Send Emergency SOS to Trusted Contacts
    </button>

    <p id="sos-status" role="status" aria-live="polite">
        Press once. Women Shield will attempt to detect your location and send an SOS email.
    </p>
</form>

<?php if ($activeSosSession): ?>
    <div id="sos-tracking"
         data-session-id="<?=e($activeSosSession['id'])?>">
        <p id="tracking-status" role="status" aria-live="polite">
            SOS tracking is active. Keep this page open and allow location access for updates.
        </p>
        <button type="button" id="sos-stop" class="secondary">
            Stop live location sharing
        </button>
    </div>
<?php endif; ?>

</section>

<?php

break;


// ========================================
// INCIDENT REPORTING
// ========================================

case 'incident':

?>

<section>

<h1>Report incident</h1>

<?php form('incident'); ?>

<label>
Description
<textarea name="description" required></textarea>
</label>


<label>
Category (AI may suggest another)

<select name="category">

<option>Harassment</option>
<option>Stalking</option>
<option>Theft</option>
<option>Assault</option>
<option>Other</option>

</select>

</label>


<label>
Severity

<select name="severity">

<?php for ($i = 1; $i <= 5; $i++) echo "<option>$i</option>"; ?>

</select>

</label>


<?php field('occurred', 'Incident time', 'datetime-local'); ?>

<?php field('area', 'Area'); ?>

<!-- Incident location is collected automatically from the browser GPS. -->
<div class="location-box" style="margin: 16px 0;">
    <input type="hidden" name="lat" id="incident-lat" value="">
    <input type="hidden" name="lng" id="incident-lng" value="">

    <button type="button" id="incident-locate" class="secondary">
        Detect My Current Location
    </button>

    <p id="incident-location-status" role="status" aria-live="polite">
        Detect your current location before submitting the incident report.
    </p>
</div>

<label>
Optional evidence image

<input type="file"
name="image"
accept="image/png,image/jpeg,image/webp">

</label>


<?php submit('Submit report'); ?>

<script>
(() => {
    const button = document.getElementById('incident-locate');
    const latInput = document.getElementById('incident-lat');
    const lngInput = document.getElementById('incident-lng');
    const status = document.getElementById('incident-location-status');

    if (!button || !latInput || !lngInput || !status) return;

    const incidentForm = button.closest('form');
    if (!incidentForm) return;

    button.addEventListener('click', () => {
        if (!navigator.geolocation) {
            status.textContent = 'This browser does not support location detection.';
            status.style.color = '#b42318';
            return;
        }

        button.disabled = true;
        button.textContent = 'Detecting location...';
        status.textContent = 'Please allow location access when your browser asks.';
        status.style.color = '';

        navigator.geolocation.getCurrentPosition(
            (position) => {
                const latitude = position.coords.latitude;
                const longitude = position.coords.longitude;

                latInput.value = String(latitude);
                lngInput.value = String(longitude);

                button.disabled = false;
                button.textContent = 'Location Detected — Detect Again';
                status.textContent =
                    'Location detected successfully. Estimated accuracy: ' +
                    Math.round(position.coords.accuracy) + ' metres.';
                status.style.color = '#16803c';
            },
            (error) => {
                latInput.value = '';
                lngInput.value = '';
                button.disabled = false;
                button.textContent = 'Try Detecting Location Again';

                const messages = {
                    1: 'Location permission was denied. Allow location access in your browser settings and try again.',
                    2: 'Your location is unavailable. Check GPS/location services and try again.',
                    3: 'Location detection timed out. Please try again.'
                };

                status.textContent = messages[error.code] || 'Unable to detect your location. Please try again.';
                status.style.color = '#b42318';
            },
            {
                enableHighAccuracy: true,
                timeout: 15000,
                maximumAge: 0
            }
        );
    });

    incidentForm.addEventListener('submit', (event) => {
        const latitude = Number(latInput.value);
        const longitude = Number(lngInput.value);
        const valid = latInput.value !== '' && lngInput.value !== '' &&
            Number.isFinite(latitude) && Number.isFinite(longitude) &&
            Math.abs(latitude) <= 90 && Math.abs(longitude) <= 180;

        if (!valid) {
            event.preventDefault();
            status.textContent = 'Please detect your current location before submitting this report.';
            status.style.color = '#b42318';
            button.focus();
        }
    });
})();
</script>

<h2>My reports</h2>

<?php foreach (
    q('SELECT * FROM incidents WHERE user_id=? ORDER BY id DESC', [$id])
    as $r
): ?>

<article class="my-report-card">
    <strong><?=e($r['category'])?></strong> ·
    <?=e(ucfirst($r['status']))?> ·
    Score <?=e($r['score'] ?? 'Unavailable')?>

    <p><?=nl2br(e($r['description']))?></p>
    <p><small><?=e($r['area'])?> · <?=e($r['occurred'])?></small></p>
    <p><?=e($r['reason'])?></p>

    <?php if ($r['status'] === 'pending'): ?>
        <button type="button" class="secondary report-edit-toggle"
                aria-expanded="false"
                aria-controls="edit-report-<?=e($r['id'])?>">
            Edit report
        </button>

        <div id="edit-report-<?=e($r['id'])?>" class="report-edit-panel" hidden>
            <?php form('edit_incident'); ?>
            <input type="hidden" name="rid" value="<?=e($r['id'])?>">

            <label>Description
                <textarea name="description" required><?=e($r['description'])?></textarea>
            </label>

            <label>Category
                <select name="category">
                    <?php foreach (['Harassment','Stalking','Theft','Assault','Other'] as $categoryOption): ?>
                        <option value="<?=e($categoryOption)?>" <?=$r['category']===$categoryOption?'selected':''?>>
                            <?=e($categoryOption)?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>

            <label>Severity
                <select name="severity">
                    <?php for ($severityOption=1; $severityOption<=5; $severityOption++): ?>
                        <option value="<?=$severityOption?>" <?=(int)$r['severity']===$severityOption?'selected':''?>>
                            <?=$severityOption?>
                        </option>
                    <?php endfor; ?>
                </select>
            </label>

            <label>Incident time
                <input type="datetime-local" name="occurred" required
                       value="<?=e(date('Y-m-d\TH:i', strtotime($r['occurred'])))?>">
            </label>

            <label>Area
                <input name="area" maxlength="150" required value="<?=e($r['area'])?>">
            </label>

            <label>Replace evidence image (optional)
                <input type="file" name="image" accept="image/png,image/jpeg,image/webp">
            </label>

            <p><small>The originally reported GPS location will be retained.</small></p>
            <button type="submit">Save changes</button>
        </form>
        </div>
    <?php else: ?>
        <p><small>This report is <?=e($r['status'])?> and cannot be edited. Contact an administrator if a correction is needed.</small></p>
    <?php endif; ?>
</article>

<?php endforeach; ?>

</section>

<?php

break;


// ========================================
// SAFETY MAP AND ANALYTICS
// ========================================

case 'map':
case 'analytics':

$rows = q(
    'SELECT category,status,area,
     ROUND(lat,2) lat,ROUND(lng,2) lng,
     score,reason,occurred
     FROM incidents
     WHERE status IN ("verified","pending")'
)->fetchAll(PDO::FETCH_ASSOC);

?>

<section>

<h1><?=$page === 'map' ? 'Safety map' : 'Incident analytics'?></h1>

<p>
Reported incidents only. Pending reports are unverified.
Locations are approximate; absence of reports does not mean safety.
</p>

<?php

if ($page === 'map') {

    echo '<div id="map"></div>';

} else {

    echo '<canvas id="category"></canvas>
          <canvas id="time"></canvas>
          <canvas id="area"></canvas>';
}

?>

</section>


<script type="application/json" id="data"><?=json_encode(
    $rows,
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
)?></script>

<?php

break;


// ========================================
// JOURNEY MONITORING
// ========================================

case 'journey':

    $journeys = q(
        'SELECT * FROM journeys WHERE user_id=? ORDER BY id DESC',
        [$id]
    )->fetchAll(PDO::FETCH_ASSOC);

?>

<style>
.journey-history {
    background: #fff;
    border: 1px solid #e5e1ed;
    border-radius: 16px;
    padding: 18px;
    margin-top: 24px;
}
.journey-history h2 {
    font-size: 19px;
    margin: 0 0 14px;
    color: #25213b;
}
.journey-history-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 15px;
    padding: 20px 0;
    border-bottom: 1px solid #eeeaf3;
}
.journey-history-row:last-child { border-bottom: none; }
.journey-info { min-width: 0; flex: 1; }
.journey-title {
    font-size: 16px;
    font-weight: 700;
    color: #25213b;
    overflow-wrap: anywhere;
}
.journey-date { font-size: 13px; color: #777; margin-top: 7px; }
.journey-badge {
    display: inline-block;
    font-size: 12px;
    font-weight: 700;
    padding: 4px 10px;
    border-radius: 20px;
    margin-left: 7px;
}
.journey-finished { color: #16804a; background: #dcf5e8; }
.journey-missed { color: #cf3030; background: #ffe1e1; }
.journey-active { color: #6744b5; background: #eee6ff; }
.journey-delete-form { margin: 0; flex-shrink: 0; }
.journey-delete-btn {
    background: #fff !important;
    color: #df4444 !important;
    border: 1px solid #df4444 !important;
    border-radius: 22px !important;
    padding: 7px 15px !important;
    width: auto !important;
    font-size: 13px !important;
    font-weight: 600;
    cursor: pointer;
    box-shadow: none !important;
}
.journey-delete-btn:hover { background: #fff0f0 !important; }
.journey-actions { margin-top: 12px; }
.journey-actions form { margin: 10px 0 0; }
.journey-empty { color: #777; margin: 8px 0 2px; }
@media(max-width: 500px) {
    .journey-history-row { gap: 8px; }
    .journey-delete-btn { padding: 6px 10px !important; }
}
</style>

<section>
    <h1>Trusted journey</h1>

    <?php form('journey'); ?>
    <?php field('destination', 'Destination'); ?>
    <?php field('deadline', 'Next check-in deadline', 'datetime-local'); ?>
    <?php loc(); ?>
    <?php submit('Start and share journey'); ?>

    <div class="journey-history">
        <h2>Journey History</h2>

        <?php if (!$journeys): ?>
            <p class="journey-empty">No journey history available.</p>
        <?php else: ?>
            <?php foreach ($journeys as $r): ?>
                <div class="journey-history-row">
                    <div class="journey-info">
                        <div class="journey-title">
                            <?=e($r['destination'])?>
                            <span class="journey-badge journey-<?=e($r['status'])?>">
                                <?=e(ucfirst($r['status']))?>
                            </span>
                        </div>

                        <div class="journey-date">
                            <?=e(date('d M Y, g:i A', strtotime($r['deadline'])))?>
                        </div>

                        <?php if ($r['status'] === 'active'): ?>
                            <div class="journey-actions">
                                <p><a href="?share=<?=e($r['token'])?>" target="_blank" rel="noopener noreferrer">Private sharing link</a></p>

                                <?php form('checkin'); ?>
                                <input type="hidden" name="jid" value="<?=e($r['id'])?>">
                                <?php loc(); ?>
                                <?php submit('Check in (+30 minutes)'); ?>

                                <?php form('finish'); ?>
                                <input type="hidden" name="jid" value="<?=e($r['id'])?>">
                                <?php submit('End sharing'); ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <?php if ($r['status'] !== 'active'): ?>
                        <?php form('delete_journey'); ?>
                        <input type="hidden" name="jid" value="<?=e($r['id'])?>">
                        <button type="submit"
                                class="journey-delete-btn"
                                onclick="return confirm('Are you sure you want to permanently delete this journey history?');">
                            Delete
                        </button>
                        </form>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</section>

<?php

break;


// ========================================
// GROQ AI CHATBOT
// ========================================

case 'chat':

?>

<section>

<h1>AI safety assistant</h1>

<p>
Ask in English, বাংলা or Banglish.
Do not enter identifying details.
Questions are sent to Groq.
</p>

<?php form('chat'); ?>

<textarea name="question"
required
placeholder="How can I stay safer while travelling?"></textarea>

<?php submit('Ask assistant'); ?>


<?php if ($answer): ?>

<article>
<?=nl2br(e($answer['answer'] ?? 'No answer'))?>
</article>

<?php if (!empty($answer['why'])): ?>

<p class="why">
Why am I seeing this?
<?=e($answer['why'])?>
</p>

<?php endif; ?>


<?php foreach ($answer['sources'] ?? [] as $s): ?>

<p>
<a href="<?=e($s['url'])?>"
target="_blank"
rel="noreferrer">
<?=e($s['title'])?>
</a>
</p>

<?php endforeach; ?>

<?php endif; ?>

</section>

<?php

break;


// ========================================
// ADMIN DASHBOARD
// ========================================

case 'admin':

if (!$admin) {

    http_response_code(403);

    exit('Forbidden');

}

include 'admin_panel.php';

break;

}

}

?>


<footer>
Women Shield supports decisions; it does not guarantee
protection or replace emergency services.
</footer>

</main>

</div>


<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script src="app.js?v=11"></script>
<script>
// Form-scoped journey GPS handler. This supports multiple location buttons
// on the same page without duplicate element IDs or updating the wrong form.
window.getJourneyLocation = function (button) {
    const form = button ? button.closest('form') : null;
    if (!form) return;

    const latInput = form.querySelector('input[name="lat"]');
    const lngInput = form.querySelector('input[name="lng"]');
    const status = button.parentElement.querySelector('.journey-location-status');

    if (!latInput || !lngInput || !status) return;

    if (!navigator.geolocation) {
        status.textContent = 'This browser does not support location detection.';
        status.style.color = '#b42318';
        return;
    }

    button.disabled = true;
    button.textContent = 'Detecting location...';
    status.textContent = 'Please allow location access when your browser asks.';
    status.style.color = '';

    navigator.geolocation.getCurrentPosition(
        function (position) {
            latInput.value = String(position.coords.latitude);
            lngInput.value = String(position.coords.longitude);
            button.disabled = false;
            button.textContent = 'Location Detected — Detect Again';
            status.textContent = 'Location detected successfully. Accuracy: ' +
                Math.round(position.coords.accuracy) + ' metres.';
            status.style.color = '#16803c';
        },
        function (error) {
            latInput.value = '';
            lngInput.value = '';
            button.disabled = false;
            button.textContent = 'Try Detecting Location Again';

            const messages = {
                1: 'Location permission was denied. Allow location access in browser settings and try again.',
                2: 'Your location is unavailable. Check GPS/location services and try again.',
                3: 'Location detection timed out. Please try again.'
            };
            status.textContent = messages[error.code] || 'Unable to detect your location. Please try again.';
            status.style.color = '#b42318';
        },
        {
            enableHighAccuracy: true,
            timeout: 15000,
            maximumAge: 0
        }
    );
};
</script>

</body>
</html>