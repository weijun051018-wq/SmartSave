<?php
require_once __DIR__ . '/includes/bootstrap.php';
if (current_user()) redirect('dashboard.php');
$pageTitle = 'Save smarter';
include __DIR__ . '/includes/header.php';
?>
<section class="hero">
  <h1>Know where your money goes.<br>Save more, automatically.</h1>
  <p>SmartSave tracks your spending in MYR, forecasts your month-end balance, spots unusual expenses and coaches you toward your savings goals.</p>
  <p><a class="btn" href="register.php">Get started — it's free</a> <a class="btn ghost" href="login.php">I have an account</a></p>
</section>
<section class="grid3">
  <div class="card"><h3>📈 Spending forecast</h3><p>Projects your month-end spend from your daily run-rate and past months, and warns you before you blow your budget.</p></div>
  <div class="card"><h3>🔎 Anomaly detection</h3><p>Flags expenses that are statistically unusual for their category so surprises never slip by.</p></div>
  <div class="card"><h3>🎯 Goal planner</h3><p>Tells you how much to save each month for a laptop, trip or emergency fund, and whether you're on track.</p></div>
</section>
<?php include __DIR__ . '/includes/footer.php'; ?>
