<?php

declare(strict_types=1);

// ========================================
// SESSION SECURITY
// ========================================

date_default_timezone_set('Asia/Dhaka');

if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax'
    ]);

    session_start();
}

// ========================================
// LOAD CONFIGURATION
// ========================================

$c = require __DIR__ . '/config.php';

// ========================================
// DATABASE CONNECTION
// ========================================

try {
    $db = new PDO(
        'mysql:host=' . $c['db_host'] . ';dbname=' . $c['db_name'] . ';charset=utf8mb4',
        $c['db_user'],
        $c['db_password'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        ]
    );
    $db->exec("SET time_zone = '+06:00'");
} catch (PDOException $ex) {
    error_log('Database connection error: ' . $ex->getMessage());
    http_response_code(500);
    exit('Database connection failed. Please check config.php.');
}

// ========================================
// SAFE DATABASE QUERY
// ========================================

function q(string $sql, array $args = []): PDOStatement
{
    global $db;
    $stmt = $db->prepare($sql);
    $stmt->execute($args);
    return $stmt;
}

// Password-reset tokens are stored hashed and expire after a short period.
// This lightweight migration keeps existing databases intact.
$db->exec('CREATE TABLE IF NOT EXISTS password_resets (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    token_hash CHAR(64) NOT NULL UNIQUE,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_password_resets_user (user_id),
    INDEX idx_password_resets_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

/** Send a one-time password reset link using the project's existing SMTP settings. */
function send_password_reset_email(string $to, string $name, string $url): bool
{
    global $c;
    $autoload = __DIR__ . '/vendor/autoload.php';
    if (!is_file($autoload)) {
        error_log('Password reset email not sent: PHPMailer autoload.php is missing.');
        return false;
    }

    require_once $autoload;
    if (!class_exists('PHPMailer\\PHPMailer\\PHPMailer')) {
        error_log('Password reset email not sent: PHPMailer is unavailable.');
        return false;
    }

    foreach (['smtp_host', 'smtp_port', 'smtp_user', 'smtp_password', 'mail_from'] as $key) {
        if (empty($c[$key])) {
            error_log('Password reset email not sent: SMTP configuration is incomplete (' . $key . ').');
            return false;
        }
    }

    try {
        $mail = new PHPMailer\PHPMailer\PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = (string)$c['smtp_host'];
        $mail->Port = (int)$c['smtp_port'];
        $mail->SMTPAuth = true;
        $mail->Username = (string)$c['smtp_user'];
        $mail->Password = (string)$c['smtp_password'];
        $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mail->CharSet = 'UTF-8';
        $mail->setFrom((string)$c['mail_from'], 'Women Shield');
        $mail->addAddress($to, $name);
        $mail->isHTML(true);
        $mail->Subject = 'Reset your Women Shield password';
        $safeName = htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeUrl = htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $mail->Body = '<p>Hello ' . $safeName . ',</p>'
            . '<p>We received a request to reset your Women Shield password.</p>'
            . '<p><a href="' . $safeUrl . '">Reset your password</a></p>'
            . '<p>This link expires in 60 minutes and can only be used once. '
            . 'If you did not request this, you can ignore this email.</p>';
        $mail->AltBody = "Hello $name,\n\nReset your Women Shield password using this link: $url\n\n"
            . 'This link expires in 60 minutes and can only be used once. If you did not request this, ignore this email.';
        $mail->send();
        return true;
    } catch (Throwable $ex) {
        error_log('Password reset email error: ' . $ex->getMessage());
        return false;
    }
}

// ========================================
// HTML OUTPUT SECURITY
// ========================================

function e(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// ========================================
// AUDIT LOG
// ========================================

function logevent(string $event, ?int $id = null): void
{
    $userId = $id ?? (isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : null);
    q('INSERT INTO logs(user_id,event) VALUES (?,?)', [$userId, $event]);
}

// ========================================
// PYTHON AI SERVICE
// ========================================

function ai(string $path, array $data): array
{
    global $c;

    $baseUrl = rtrim((string)($c['ai_url'] ?? ''), '/');
    if ($baseUrl === '') {
        error_log('AI URL is missing from config.php.');
        return [];
    }

    $url = $baseUrl . '/' . ltrim($path, '/');
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        error_log('AI JSON encoding failed: ' . json_last_error_msg());
        return [];
    }

    $response = false;

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 40,
            CURLOPT_NOSIGNAL => 1
        ]);

        $response = curl_exec($ch);
        $curlError = curl_error($ch);
        $httpStatus = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response === false) {
            error_log('AI CURL error: ' . $curlError);
        } elseif ($httpStatus < 200 || $httpStatus >= 300) {
            error_log('AI HTTP error: ' . $httpStatus . '; response: ' . substr((string)$response, 0, 1000));
            $response = false;
        }
    }

    // Fallback when cURL is unavailable or the cURL request failed.
    if ($response === false) {
        if (!filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
            error_log('AI fallback unavailable: allow_url_fopen is disabled.');
            return [];
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\nAccept: application/json\r\n",
                'content' => $json,
                'timeout' => 40,
                'ignore_errors' => true
            ]
        ]);
        $response = @file_get_contents($url, false, $context);
    }

    if ($response === false || $response === '') {
        error_log('AI service returned no response from ' . $url);
        return [];
    }

    $result = json_decode((string)$response, true);
    if (!is_array($result)) {
        error_log('Invalid AI JSON response: ' . substr((string)$response, 0, 1000));
        return [];
    }

    return $result;
}

// ========================================
// SEND EMAIL ALERTS
// ========================================

function sendalert(int $uid, string $subject, string $body): string
{
    global $c;

    $sent = 0;
    $total = 0;
    $autoload = __DIR__ . '/vendor/autoload.php';
    $hasMailer = is_file($autoload);

    if ($hasMailer) {
        require_once $autoload;
    }

    $contacts = q('SELECT email FROM contacts WHERE user_id=? AND email IS NOT NULL AND email<>\'\'', [$uid])->fetchAll();

    foreach ($contacts as $contact) {
        $total++;
        if ($hasMailer && class_exists('PHPMailer\\PHPMailer\\PHPMailer')) {
            try {
                $mail = new PHPMailer\PHPMailer\PHPMailer(true);
                $mail->isSMTP();
                $mail->Host = (string)$c['smtp_host'];
                $mail->Port = (int)$c['smtp_port'];
                $mail->SMTPAuth = true;
                $mail->Username = (string)$c['smtp_user'];
                $mail->Password = (string)$c['smtp_password'];
                $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
                $mail->CharSet = 'UTF-8';
                $mail->setFrom((string)$c['mail_from'], 'Women Shield');
                $mail->addAddress((string)$contact['email']);
                $mail->Subject = $subject;
                $mail->Body = $body;
                $mail->send();
                $sent++;
            } catch (Throwable $ex) {
                error_log('Email error: ' . $ex->getMessage());
            }
        } else {
            $headers = 'From: ' . (string)$c['mail_from'] . "\r\n" . 'Content-Type: text/plain; charset=UTF-8';
            if (@mail((string)$contact['email'], $subject, $body, $headers)) {
                $sent++;
            }
        }
    }

    logevent("Email accepted: $sent/$total", $uid);
    return "Your SOS request has been processed. We have attempted to notify your trusted contacts by email. Please contact emergency services directly if you are in immediate danger.";
}

// ========================================
// MISSED JOURNEY MONITORING
// ========================================

function process_overdue(): void
{
    global $c;

    // Get overdue active journeys together with the journey owner's name.
    $lateJourneys = q(
        'SELECT j.*, u.name AS user_name
         FROM journeys AS j
         LEFT JOIN users AS u ON u.id = j.user_id
         WHERE j.status = "active" AND j.deadline < NOW()'
    )->fetchAll();

    foreach ($lateJourneys as $journey) {
        // Change the status first so the same journey is not alerted twice.
        $update = q(
            'UPDATE journeys
             SET status = "missed"
             WHERE id = ? AND status = "active" AND deadline < NOW()',
            [(int)$journey['id']]
        );

        if ($update->rowCount() > 0) {
            $userName = trim((string)($journey['user_name'] ?? ''));
            if ($userName === '') {
                $userName = 'A Women Shield user';
            }

            $destination = trim((string)($journey['destination'] ?? ''));
            if ($destination === '') {
                $destination = 'Not specified';
            }

            $shareUrl = rtrim((string)$c['base_url'], '/')
                . '/index.php?share='
                . rawurlencode((string)$journey['token']);

            $subject = 'Missed Journey Check-in Alert - Women Shield';
            $body =
                "MISSED JOURNEY CHECK-IN ALERT\n\n" .
                "Hello,\n\n" .
                $userName . " has missed the scheduled check-in for their trusted journey.\n\n" .
                "Journey details:\n" .
                "User: " . $userName . "\n" .
                "Destination: " . $destination . "\n" .
                "Status: Missed check-in\n\n" .
                "Please try to contact " . $userName . " and verify their safety.\n" .
                "A missed check-in does not necessarily mean an emergency.\n\n" .
                "View shared journey:\n" .
                $shareUrl . "\n\n" .
                "Women Shield Safety System";

            sendalert((int)$journey['user_id'], $subject, $body);
        }
    }
}

// ========================================
// LOCATION VALIDATION
// ========================================

function coords(): array
{
    $lat = filter_var($_POST['lat'] ?? '', FILTER_VALIDATE_FLOAT);
    $lng = filter_var($_POST['lng'] ?? '', FILTER_VALIDATE_FLOAT);

    if ($lat === false || $lng === false || abs((float)$lat) > 90 || abs((float)$lng) > 180) {
        throw new Exception('Choose a valid location.');
    }
    return [(float)$lat, (float)$lng];
}

// ========================================
// CSRF SECURITY
// ========================================

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

function csrf(): void
{
    echo '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">';
}

// ========================================
// FORM HELPER
// ========================================

function form(string $action): void
{
    echo '<form method="post" enctype="multipart/form-data">';
    csrf();
    echo '<input type="hidden" name="action" value="' . e($action) . '">';
}

?>

