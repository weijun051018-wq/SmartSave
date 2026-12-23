<?php
require_once __DIR__ . '/includes/bootstrap.php';
if (current_user()) redirect('dashboard.php');

$errors = [];
$name = $email = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $name = trim($_POST['name'] ?? '');
    $email = strtolower(trim($_POST['email'] ?? ''));
    $pass = $_POST['password'] ?? '';
    $budget = (float)($_POST['monthly_budget'] ?? 0);

    if ($name === '' || mb_strlen($name) > 60) $errors[] = 'Please enter your name (max 60 characters).';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Please enter a valid email address.';
    if ($pw = password_problem($pass)) $errors[] = $pw;
    if ($budget < 0 || $budget > 10000000) $errors[] = 'Monthly budget must be zero or a positive amount.';

    if (!$errors) {
        $st = db()->prepare('SELECT 1 FROM users WHERE email = ?');
        $st->execute([$email]);
        if ($st->fetch()) {
            $errors[] = 'We could not create an account with those details. If you already registered, please log in instead.';
        } else {
            $st = db()->prepare('INSERT INTO users (name, email, password_hash, monthly_budget) VALUES (?,?,?,?)');
            $st->execute([$name, $email, password_hash($pass, PASSWORD_DEFAULT), $budget]);
            session_regenerate_id(true);
            $_SESSION['uid'] = (int)db()->lastInsertId();
            flash('Welcome to ' . APP_NAME . '! Start by adding your income and expenses.');
            redirect('dashboard.php');
        }
    }
}
$pageTitle = 'Create account';
include __DIR__ . '/includes/header.php';
?>
<div class="card narrow">
  <h2>Create your account</h2>
  <?php foreach ($errors as $er): ?><div class="alert err"><?= e($er) ?></div><?php endforeach; ?>
  <form method="post" autocomplete="off">
    <?= csrf_field() ?>
    <label>Name <input name="name" required maxlength="60" value="<?= e($name) ?>"></label>
    <label>Email <input type="email" name="email" required value="<?= e($email) ?>"></label>
    <label>Password (min 8 characters, letters and numbers) <input type="password" name="password" required minlength="8"></label>
    <label>Monthly spending budget (<?= e(CURRENCY) ?>, optional)
      <input type="number" name="monthly_budget" min="0" step="0.01" value="<?= e($_POST['monthly_budget'] ?? '') ?>" placeholder="e.g. 1200">
    </label>
    <button class="btn" type="submit">Sign up</button>
  </form>
  <p class="muted">Already registered? <a href="login.php">Log in</a></p>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
