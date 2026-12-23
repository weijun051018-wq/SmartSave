<?php
// Expects $pageTitle (string) and optionally $user (array|null) to be set by the including page.
$user = $user ?? current_user();
$current = basename($_SERVER['SCRIPT_NAME']);
$flash = flash();
// Warn once when recorded spending reaches 90% of the current calendar month's budget.
// Checking the shared header covers login, new transactions, and budget changes.
$budgetWarning = null;
if ($user) {
    $warningBudgetCents = (int)round((float)$user['monthly_budget'] * 100);
    $warningMonth = date('Y-m');
    $warningKey = (int)$user['id'] . ':' . $warningMonth;
    if ($warningBudgetCents > 0) {
        $warningStart = $warningMonth . '-01';
        $warningStmt = db()->prepare("SELECT COALESCE(SUM(amount), 0) FROM transactions
            WHERE user_id = ? AND type = 'expense' AND tx_date BETWEEN ? AND ?");
        $warningStmt->execute([(int)$user['id'], $warningStart, date('Y-m-t', strtotime($warningStart))]);
        $warningSpentCents = (int)round((float)$warningStmt->fetchColumn() * 100);
        // Compare integer cents to avoid floating-point errors at exactly 90%.
        if ($warningSpentCents * 10 >= $warningBudgetCents * 9) {
            if (($_SESSION['budget_warning_90'] ?? null) !== $warningKey) {
                $budgetWarning = [
                    'spent' => $warningSpentCents / 100,
                    'budget' => $warningBudgetCents / 100,
                    'percent' => $warningSpentCents / $warningBudgetCents * 100,
                    'remaining' => ($warningBudgetCents - $warningSpentCents) / 100,
                ];
                $_SESSION['budget_warning_90'] = $warningKey;
            }
        } else {
            // Re-arm if expenses are deleted or the budget is increased.
            unset($_SESSION['budget_warning_90']);
        }
    } else {
        unset($_SESSION['budget_warning_90']);
    }
}
$avatarInitial = $user && preg_match('/^./u', trim((string)$user['name']), $initial) ? strtoupper($initial[0]) : '?';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($pageTitle ?? APP_NAME) ?> · <?= e(APP_NAME) ?></title>
<link rel="stylesheet" href="assets/style.css">
</head>
<body id="top"<?= $user ? ' class="app-shell"' : '' ?>>
<?php if ($user): ?>
<aside class="app-sidebar" aria-label="SmartSave sidebar">
  <a class="sidebar-brand" href="dashboard.php">
    <span class="sidebar-mark" aria-hidden="true">◆</span>
    <span><?= e(APP_NAME) ?><small>Personal finance</small></span>
  </a>

  <a class="sidebar-add" href="transactions.php#txForm">
    <span class="sidebar-plus" aria-hidden="true">+</span> Add transaction
  </a>

  <nav class="sidebar-nav" aria-label="Main navigation">
    <p class="sidebar-section-label">Workspace</p>
    <?php foreach ([
      'dashboard.php' => ['Dashboard', 'dashboard'],
      'transactions.php' => ['Transactions', 'transactions'],
      'goals.php' => ['Goals', 'goals'],
      'insights.php' => ['AI Insights', 'insights']
    ] as $f => [$label, $icon]): ?>
      <a href="<?= $f ?>" class="sidebar-link<?= $current === $f ? ' active' : '' ?>"<?= $current === $f ? ' aria-current="page"' : '' ?>>
        <span class="sidebar-icon icon-<?= $icon ?>" aria-hidden="true"></span>
        <span><?= $label ?></span>
      </a>
    <?php endforeach; ?>
  </nav>

  <section class="sidebar-tools" aria-label="Quick access">
    <p class="sidebar-section-label">Quick access</p>
    <a class="sidebar-link" href="goals.php#budget">
      <span class="sidebar-icon icon-sliders" aria-hidden="true"></span>
      <span>Manage budget</span><span class="sidebar-arrow" aria-hidden="true">↗</span>
    </a>
    <a class="sidebar-link" href="insights.php#top">
      <span class="sidebar-icon icon-chat" aria-hidden="true"></span>
      <span>Ask AI coach</span><span class="sidebar-arrow" aria-hidden="true">↗</span>
    </a>
  </section>

  <section class="sidebar-budget" aria-label="Monthly spending budget">
    <div class="sidebar-budget-summary">
      <span class="sidebar-icon icon-budget" aria-hidden="true"></span>
      <div class="sidebar-budget-copy">
        <div class="sidebar-budget-label">Monthly budget</div>
        <strong><?= (float)$user['monthly_budget'] > 0 ? e(money((float)$user['monthly_budget'])) : 'Not set' ?></strong>
      </div>
    </div>
    <a href="goals.php#budget"><?= (float)$user['monthly_budget'] > 0 ? 'Edit budget' : 'Set your budget' ?> <span aria-hidden="true">→</span></a>
  </section>

  <div class="sidebar-account">
    <div class="sidebar-profile">
      <span class="sidebar-avatar" aria-hidden="true"><?= e($avatarInitial) ?></span>
      <span class="sidebar-profile-name"><strong><?= e($user['name']) ?></strong><small>Personal account</small></span>
    </div>
    <form method="post" action="logout.php" class="logout-form">
      <?= csrf_field() ?><button class="sidebar-logout" type="submit"><span class="sidebar-icon icon-logout" aria-hidden="true"></span> Log out</button>
    </form>
  </div>
</aside>
<?php else: ?>
<header class="topbar">
  <a class="brand" href="index.php"><span class="logo">◆</span> <?= e(APP_NAME) ?></a>
  <nav class="auth-links">
    <a href="login.php">Log in</a>
    <a class="btn small" href="register.php">Sign up</a>
  </nav>
</header>
<?php endif; ?>
<main class="container">
<?php if ($budgetWarning !== null): ?>
  <dialog class="budget-warning-dialog" id="budgetWarningDialog" aria-labelledby="budgetWarningTitle" aria-describedby="budgetWarningMessage">
    <div class="budget-warning-icon" aria-hidden="true">!</div>
    <h2 id="budgetWarningTitle">Monthly budget warning</h2>
    <p id="budgetWarningMessage">You have used <strong><?= e(number_format($budgetWarning['percent'], 2)) ?>%</strong> of your monthly budget for <?= e(date('F Y')) ?>.</p>
    <div class="budget-warning-details">
      <div><span>Amount spent</span><strong><?= e(money($budgetWarning['spent'])) ?></strong></div>
      <div><span>Monthly budget</span><strong><?= e(money($budgetWarning['budget'])) ?></strong></div>
      <div><span><?= $budgetWarning['remaining'] < 0 ? 'Over budget' : 'Remaining budget' ?></span><strong><?= e(money(abs($budgetWarning['remaining']))) ?></strong></div>
    </div>
    <div class="bar" aria-hidden="true"><div class="fill <?= $budgetWarning['remaining'] <= 0 ? 'over' : 'warn' ?>" style="width:<?= min(100, $budgetWarning['percent']) ?>%"></div></div>
    <p class="muted"><?= $budgetWarning['remaining'] <= 0 ? 'You have reached or exceeded your budget. Review your expenses before spending more.' : 'You are approaching your spending limit. Review your expenses to stay within your budget.' ?></p>
    <form method="dialog"><button type="submit" class="btn" autofocus>Got it</button></form>
  </dialog>
  <script>
    (() => {
      const dialog = document.getElementById('budgetWarningDialog');
      if (typeof dialog.showModal === 'function') {
        dialog.showModal();
      } else {
        window.alert(dialog.innerText || dialog.textContent);
      }
    })();
  </script>
  <noscript><div class="alert err">Monthly budget warning: you have used <?= e(number_format($budgetWarning['percent'], 2)) ?>% of your monthly budget.</div></noscript>
<?php endif; ?>
<?php if ($flash): ?>
  <div class="alert <?= $flash['type'] === 'err' ? 'err' : 'ok' ?>"><?= e($flash['msg']) ?></div>
<?php endif; ?>
