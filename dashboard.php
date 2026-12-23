<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/ai.php';
$user = require_login();
$uid = (int)$user['id'];

$month = $_GET['month'] ?? date('Y-m');
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) $month = date('Y-m');
$start = $month . '-01';
$prev = date('Y-m', strtotime("$start -1 month"));
$next = date('Y-m', strtotime("$start +1 month"));
$isCurrentMonth = $month === date('Y-m');

$a = analyze($uid, (float)$user['monthly_budget'], $month);

// Last 6 months (ending at the selected month) income vs expense, for the trend chart
$labels = $inc = $exp = [];
for ($i = 5; $i >= 0; $i--) {
    $ym = date('Y-m', strtotime("$start -$i month"));
    $labels[] = date('M Y', strtotime($ym . '-01'));
    $inc[] = round(month_total($uid, $ym, 'income'), 2);
    $exp[] = round(month_total($uid, $ym, 'expense'), 2);
}

$st = db()->prepare('SELECT * FROM transactions WHERE user_id = ? ORDER BY tx_date DESC, id DESC LIMIT 6');
$st->execute([$uid]);
$recent = $st->fetchAll();

$budget = (float)$user['monthly_budget'];
$budgetPct = $budget > 0 ? min(100, $a['spent'] / $budget * 100) : 0;
// Net saved uses the income actually recorded for this month (same figure as the Income and Savings rate cards),
// not the income estimated from past months.
$netShown = $a['income'] - $a['spent'];
$spentLabel = $isCurrentMonth ? 'Spent so far' : 'Spent';

// Savings rate = (income - spent) / income. Income 1000 & spent 500 -> 50%.
// If spending is higher than income the result is negative (e.g. income 1000 & spent 1500 -> -50%).
// With no income recorded for the month there is nothing to divide by, so show a dash.
if ($a['income'] > 0) {
    $ratio = round(($a['income'] - $a['spent']) / $a['income'] * 100, 1) + 0.0; // "+ 0.0" avoids "-0"
    $ratioText = rtrim(rtrim(number_format($ratio, 1, '.', ''), '0'), '.') . '%';
    $ratioClass = $ratio < 0 ? 'neg' : 'pos';
} else {
    $ratioText = '—';
    $ratioClass = '';
}
$pageTitle = 'Dashboard';
include __DIR__ . '/includes/header.php';
?>
<div class="row-between">
  <h1>Hi, <?= e(explode(' ', $user['name'])[0]) ?> 👋</h1>
  <form method="get" class="inline-form month-picker">
    <a class="btn small ghost" href="?month=<?= e($prev) ?>">← Prev</a>
    <label>Month
      <input type="month" name="month" value="<?= e($month) ?>" max="<?= e(date('Y-m')) ?>" onchange="this.form.submit()">
    </label>
    <a class="btn small ghost" href="?month=<?= e($next) ?>"<?= $next > date('Y-m') ? ' aria-disabled="true" style="pointer-events:none;opacity:.4"' : '' ?>>Next →</a>
  </form>
</div>
<p class="muted" style="margin-top:-.6rem">Showing <?= e(date('F Y', strtotime($start))) ?><?= $isCurrentMonth ? ' (current month, still in progress)' : '' ?></p>

<section class="kpis">
  <div class="kpi"><span>Income</span><strong><?= money($a['income']) ?></strong></div>
  <div class="kpi"><span><?= e($spentLabel) ?></span><strong><?= money($a['spent']) ?></strong></div>
  <div class="kpi"><span>Net saved</span><strong class="<?= $netShown < 0 ? 'neg' : 'pos' ?>"><?= money($netShown) ?></strong></div>
  <div class="kpi" title="(Income − Spent) ÷ Income"><span>Savings rate</span><strong class="<?= $ratioClass ?>"><?= e($ratioText) ?></strong></div>
</section>

<section class="grid2">
  <div class="card">
    <h3>Financial health — <?= e(date('F Y', strtotime($start))) ?></h3>
    <?php if (!empty($a['no_data'])): ?>
      <p class="big">No data yet</p>
      <p class="muted">Add income or expenses for this month to see your score. <a href="transactions.php">Add one</a>.</p>
    <?php else: ?>
    <div class="score-wrap">
      <div class="score" style="--p:<?= (int)$a['score'] ?>"><span><?= (int)$a['score'] ?></span></div>
      <div>
        <p class="big"><?= e(score_label($a['score'])) ?></p>
        <p class="muted">Based on savings rate, budget, needs/wants balance and goals.</p>
        <a href="insights.php">See full AI insights →</a>
      </div>
    </div>
    <?php endif; ?>
    <?php if ($budget > 0): ?>
      <h4>Budget used: <?= money($a['spent']) ?> / <?= money($budget) ?></h4>
      <div class="bar"><div class="fill <?= $budgetPct >= 100 ? 'over' : ($budgetPct >= 80 ? 'warn' : '') ?>" style="width:<?= round($budgetPct) ?>%"></div></div>
    <?php else: ?>
      <p class="muted">No monthly budget set. <a href="goals.php#budget">Set one</a> to get overspending alerts.</p>
    <?php endif; ?>
  </div>
  <div class="card">
    <h3>Spending by category — <?= e(date('F Y', strtotime($start))) ?></h3>
    <?php if ($a['by_category']): ?>
      <canvas id="catChart" height="220"></canvas>
    <?php else: ?>
      <p class="muted">No expenses recorded <?= $isCurrentMonth ? 'this month yet' : 'in ' . e(date('F Y', strtotime($start))) ?>. <a href="transactions.php?month=<?= e($month) ?>">Add one</a>.</p>
    <?php endif; ?>
  </div>
</section>

<section class="grid2">
  <div class="card">
    <h3>Income vs expenses (6 months)</h3>
    <canvas id="trendChart" height="220"></canvas>
  </div>
  <div class="card">
    <h3>Top AI suggestions</h3>
    <?php if ($a['recs']): foreach (array_slice($a['recs'], 0, 3) as $r): ?>
      <div class="rec <?= e($r['level']) ?>"><strong><?= e($r['title']) ?></strong><p><?= e($r['detail']) ?></p></div>
    <?php endforeach; else: ?>
     <p class="muted">No data yet. <a href="transactions.php">Add one</a> to get suggestions.</p>
    <?php endif; ?>
  </div>
</section>

<section class="card">
  <div class="row-between"><h3>Recent transactions</h3><a class="btn small" href="transactions.php">Add / view all</a></div>
  <?php if ($recent): ?>
  <div class="table-scroll">
  <table>
    <thead><tr><th>Date</th><th>Category</th><th>Note</th><th>Method</th><th class="num">Amount</th></tr></thead>
    <tbody>
    <?php foreach ($recent as $t): ?>
      <tr>
        <td><?= e($t['tx_date']) ?></td><td><?= e($t['category']) ?></td><td><?= e($t['note']) ?></td><td><?= e($t['method']) ?></td>
        <td class="num <?= $t['type'] === 'income' ? 'pos' : '' ?>"><?= $t['type'] === 'income' ? '+' : '−' ?><?= money((float)$t['amount']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php else: ?><p class="muted">Nothing here yet.</p><?php endif; ?>
</section>

<script src="assets/chart.umd.js"></script>
<script>
const cat = <?= json_encode(['labels' => array_keys($a['by_category']), 'data' => array_map(fn($v) => round($v, 2), array_values($a['by_category']))]) ?>;
const trend = <?= json_encode(['labels' => $labels, 'inc' => $inc, 'exp' => $exp]) ?>;
const palette = ['#2f6fed','#16a37f','#f5a524','#e5484d','#8e4ec6','#0ea5b7','#d6409f','#6b7280','#84cc16','#f97316'];
if (typeof Chart !== 'undefined' && document.getElementById('catChart')) {
  new Chart(document.getElementById('catChart'), {
    type: 'doughnut',
    data: { labels: cat.labels, datasets: [{ data: cat.data, backgroundColor: palette }] },
    options: { plugins: { legend: { position: 'right' } } }
  });
}
if (typeof Chart !== 'undefined') new Chart(document.getElementById('trendChart'), {
  type: 'bar',
  data: { labels: trend.labels, datasets: [
    { label: 'Income', data: trend.inc, backgroundColor: '#16a37f' },
    { label: 'Expenses', data: trend.exp, backgroundColor: '#e5484d' } ] },
  options: { scales: { y: { beginAtZero: true } } }
});
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
