<?php
require_once __DIR__ . '/../config.php';

// Never show PHP errors / stack traces to visitors (they can reveal file paths and database details).
// Errors are still written to the server's error log.
ini_set('display_errors', '0');
ini_set('log_errors', '1');

if (session_status() === PHP_SESSION_NONE) {
    // 'secure' is switched on automatically when the site is served over HTTPS.
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => $https]);
    session_start();
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo) return $pdo;
    $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4';
    try {
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    } catch (PDOException $ex) {
        // The technical reason goes to the server log only, not to the visitor.
        error_log('SmartSave database connection failed: ' . $ex->getMessage());
        http_response_code(500);
        exit('Database connection failed. Make sure MySQL is running in XAMPP and that the "'
            . DB_NAME . '" database has been created by importing data/schema.sql. (Details are in the server error log.)');
    }
    return $pdo;
}

function e(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function money(float $n): string
{
    return CURRENCY . ' ' . number_format($n, 2);
}

function redirect(string $to): never
{
    header('Location: ' . $to);
    exit;
}

function flash(?string $msg = null, string $type = 'ok'): ?array
{
    if ($msg !== null) {
        $_SESSION['flash'] = ['msg' => $msg, 'type' => $type];
        return null;
    }
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function csrf_check(): void
{
    $ok = isset($_POST['csrf'], $_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $_POST['csrf']);
    if (!$ok) {
        http_response_code(400);
        exit('Invalid request token. Please go back and try again.');
    }
}

function current_user(): ?array
{
    if (empty($_SESSION['uid'])) return null;
    static $user = null;
    if ($user === null) {
        $st = db()->prepare('SELECT id, name, email, monthly_budget FROM users WHERE id = ?');
        $st->execute([$_SESSION['uid']]);
        $user = $st->fetch() ?: null;
    }
    return $user;
}

function require_login(): array
{
    $u = current_user();
    if (!$u) redirect('login.php');
    return $u;
}

function valid_date(string $d): bool
{
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    return $dt && $dt->format('Y-m-d') === $d;
}


// ---- Rate limiting (stored in the database so it cannot be dodged by dropping cookies) ----

function rate_table(): void
{
    static $done = false;
    if ($done) return;
    db()->exec('CREATE TABLE IF NOT EXISTS rate_events (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        bucket VARCHAR(120) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_rate_bucket (bucket, created_at)
    ) ENGINE=InnoDB');
    $done = true;
}

/** Number of events recorded for $bucket in the last $seconds seconds. */
function rate_count(string $bucket, int $seconds): int
{
    rate_table();
    $st = db()->prepare('SELECT COUNT(*) FROM rate_events WHERE bucket = ? AND created_at >= (NOW() - INTERVAL ' . (int)$seconds . ' SECOND)');
    $st->execute([$bucket]);
    return (int)$st->fetchColumn();
}

function rate_hit(string $bucket): void
{
    rate_table();
    db()->prepare('INSERT INTO rate_events (bucket) VALUES (?)')->execute([$bucket]);
    if (random_int(1, 50) === 1) { // occasional cleanup of old rows
        db()->exec('DELETE FROM rate_events WHERE created_at < (NOW() - INTERVAL 1 DAY)');
    }
}

function rate_clear(string $bucket): void
{
    rate_table();
    db()->prepare('DELETE FROM rate_events WHERE bucket = ?')->execute([$bucket]);
}

function client_ip(): string
{
    return (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
}

/** Rejects passwords that are too easy to guess. Returns an error message, or null if the password is acceptable. */
function password_problem(string $pass): ?string
{
    if (strlen($pass) < 8) return 'Password must be at least 8 characters.';
    if (strlen($pass) > 200) return 'Password is too long (max 200 characters).';
    if (!preg_match('/[A-Za-z]/', $pass) || !preg_match('/\d/', $pass)) {
        return 'Password must contain both letters and numbers.';
    }
    $common = ['password1', 'password123', 'password12', 'qwerty123', 'abc12345', 'iloveyou1', 'welcome123', 'admin123', 'letmein123', 'a1234567', 'abcd1234', 'password1234', 'qwertyuiop1', 'p@ssw0rd'];
    if (in_array(strtolower($pass), $common, true) || preg_match('/^(.)\1+$/', $pass)) {
        return 'That password is too common. Please choose a less predictable one.';
    }
    return null;
}
