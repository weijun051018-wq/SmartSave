<?php
require_once __DIR__ . '/includes/bootstrap.php';
$user = require_login();
$uid = (int)$user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';
    if ($action === 'add') {
        $type = $_POST['type'] ?? '';
        $category = $_POST['category'] ?? '';
        $amount = round((float)($_POST['amount'] ?? 0), 2);
        $method = $_POST['method'] ?? 'Cash';
        $note = mb_substr(trim($_POST['note'] ?? ''), 0, 120);
        $date = $_POST['tx_date'] ?? '';
        $validCats = $type === 'income' ? INCOME_CATEGORIES : array_keys(CATEGORIES);
        if (!in_array($type, ['income', 'expense'], true) || !in_array($category, $validCats, true)
            || !in_array($method, PAYMENT_METHODS, true) || $amount <= 0 || $amount > 100000000 || !valid_date($date) || $date > date('Y-m-d', strtotime('+1 day'))) {
            flash('Please check the form: type, category, a positive amount and a valid date (not later than tomorrow) are required.', 'err');
        } else {
            $st = db()->prepare('INSERT INTO transactions (user_id, type, category, amount, method, note, tx_date) VALUES (?,?,?,?,?,?,?)');
            $st->execute([$uid, $type, $category, $amount, $method, $note, $date]);
            flash('Transaction added.');
        }
    } elseif ($action === 'delete') {
        $st = db()->prepare('DELETE FROM transactions WHERE id = ? AND user_id = ?');
        $st->execute([(int)($_POST['id'] ?? 0), $uid]);
        if ($st->rowCount() > 0) flash('Transaction deleted.');
        else flash('Transaction not found.', 'err');
    }
    redirect('transactions.php?month=' . urlencode($_POST['month'] ?? date('Y-m')));
}

$month = $_GET['month'] ?? date('Y-m');
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) $month = date('Y-m');
$start = $month . '-01';
$end = date('Y-m-t', strtotime($start));

$st = db()->prepare('SELECT * FROM transactions WHERE user_id = ? AND tx_date BETWEEN ? AND ? ORDER BY tx_date DESC, id DESC');
$st->execute([$uid, $start, $end]);
$rows = $st->fetchAll();

$totInc = $totExp = 0.0;
foreach ($rows as $r) { if ($r['type'] === 'income') $totInc += $r['amount']; else $totExp += $r['amount']; }
$prev = date('Y-m', strtotime("$start -1 month"));
$next = date('Y-m', strtotime("$start +1 month"));

$pageTitle = 'Transactions';
include __DIR__ . '/includes/header.php';
?>
<h1>Transactions</h1>
<section class="card">
  <h3>Add transaction</h3>
  <form method="post" class="form-grid" id="txForm">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="add">
    <input type="hidden" name="month" value="<?= e($month) ?>">
    <label>Type
      <select name="type" id="txType">
        <option value="expense">Expense</option>
        <option value="income">Income</option>
      </select>
    </label>
    <label>Category <select name="category" id="txCat"></select></label>
    <label>Amount (<?= e(CURRENCY) ?>) <input type="number" name="amount" min="0.01" step="0.01" required></label>
    <label>Payment method
      <select name="method"><?php foreach (PAYMENT_METHODS as $m): ?><option><?= e($m) ?></option><?php endforeach; ?></select>
    </label>
    <label>Date <input type="date" name="tx_date" value="<?= e(date('Y-m-d')) ?>" max="<?= e(date('Y-m-d', strtotime('+1 day'))) ?>" required></label>
    <label>Note <input name="note" maxlength="120" placeholder="e.g. Nasi lemak lunch"></label>
    <div class="form-actions"><button class="btn" type="submit">Add</button></div>
  </form>
</section>

<section class="card">
  <div class="row-between">
    <h3><?= e(date('F Y', strtotime($start))) ?></h3>
    <div>
      <a class="btn small ghost" href="?month=<?= e($prev) ?>">← Prev</a>
      <a class="btn small ghost" href="?month=<?= e($next) ?>">Next →</a>
    </div>
  </div>
  <p class="muted">Income <strong class="pos"><?= money($totInc) ?></strong> · Expenses <strong><?= money($totExp) ?></strong> · Net <strong class="<?= $totInc - $totExp < 0 ? 'neg' : 'pos' ?>"><?= money($totInc - $totExp) ?></strong></p>
  <?php if ($rows): ?>
  <div class="table-scroll">
  <table>
    <thead><tr><th>Date</th><th>Category</th><th>Note</th><th>Method</th><th class="num">Amount</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $t): ?>
      <tr>
        <td><?= e($t['tx_date']) ?></td><td><?= e($t['category']) ?></td><td><?= e($t['note']) ?></td><td><?= e($t['method']) ?></td>
        <td class="num <?= $t['type'] === 'income' ? 'pos' : '' ?>"><?= $t['type'] === 'income' ? '+' : '−' ?><?= money((float)$t['amount']) ?></td>
        <td>
          <form method="post" onsubmit="return confirm('Delete this transaction?')">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
            <input type="hidden" name="month" value="<?= e($month) ?>">
            <button class="btn small danger" type="submit">Delete</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php else: ?><p class="muted">No transactions in this month.</p><?php endif; ?>
</section>

<script>
const CATS = <?= json_encode(['expense' => array_keys(CATEGORIES), 'income' => INCOME_CATEGORIES]) ?>;
const typeSel = document.getElementById('txType'), catSel = document.getElementById('txCat');
function fillCats() {
  catSel.innerHTML = '';
  CATS[typeSel.value].forEach(c => { const o = document.createElement('option'); o.textContent = c; catSel.appendChild(o); });
}
typeSel.addEventListener('change', fillCats);
fillCats();
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
