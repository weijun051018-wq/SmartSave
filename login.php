<?php
require_once __DIR__ . '/includes/bootstrap.php';
if (current_user()) redirect('dashboard.php');

$error = '';
$email = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $email = strtolower(trim($_POST['email'] ?? ''));
    $pass = $_POST['password'] ?? '';

    // Brute-force throttle, stored in the database per email and per IP (a new cookie/session does not reset it).
    $emailBucket = 'login:email:' . hash('sha256', $email);
    $ipBucket = 'login:ip:' . client_ip();
    if (rate_count($emailBucket, 300) >= 5 || rate_count($ipBucket, 300) >= 25) {
        $error = 'Too many attempts. Please wait a few minutes and try again.';
    } else {
        $st = db()->prepare('SELECT id, password_hash FROM users WHERE email = ?');
        $st->execute([$email]);
        $row = $st->fetch();
        // Always run one password check so an unknown email takes as long as a known one (prevents email guessing by timing).
        if ($row) {
            $valid = password_verify($pass, $row['password_hash']);
        } else {
            password_hash($pass, PASSWORD_DEFAULT); // same cost as a real check, result unused
            $valid = false;
        }
        if ($valid) {
            session_regenerate_id(true);
            $_SESSION['uid'] = (int)$row['id'];
            // The dashboard consumes this flag exactly once after a successful login.
            $_SESSION['budget_alert_on_login'] = true;
            rate_clear($emailBucket);
            redirect('dashboard.php');
        }
        rate_hit($emailBucket);
        rate_hit($ipBucket);
        $error = 'Incorrect email or password.';
    }
}
$pageTitle = 'Log in';
include __DIR__ . '/includes/header.php';
?>
<div class="card narrow">
  <h2>Log in</h2>
  <?php if ($error): ?><div class="alert err"><?= e($error) ?></div><?php endif; ?>
  <form method="post">
    <?= csrf_field() ?>
    <label>Email <input type="email" name="email" required value="<?= e($email) ?>"></label>
    <label>Password <input type="password" name="password" required></label>
    <button class="btn" type="submit">Log in</button>
  </form>
  <p class="muted">New here? <a href="register.php">Create an account</a></p>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
