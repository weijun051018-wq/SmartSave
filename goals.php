<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/ai.php';
$user = require_login();
$uid = (int)$user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';
    if ($action === 'budget') {
        $b = round((float)($_POST['monthly_budget'] ?? 0), 2);
        if ($b < 0 || $b > 10000000) {
            flash('Budget must be zero or a positive amount.', 'err');
        } else {
            db()->prepare('UPDATE users SET monthly_budget = ? WHERE id = ?')->execute([$b, $uid]);
            flash('Monthly budget updated.');
        }
    } elseif ($action === 'add') {
        $title = mb_substr(trim($_POST['title'] ?? ''), 0, 80);
        $target = round((float)($_POST['target_amount'] ?? 0), 2);
        $saved = round((float)($_POST['saved_amount'] ?? 0), 2);
        $deadline = $_POST['deadline'] ?? '';
        if ($title === '' || $target <= 0 || $target > 100000000 || $saved < 0 || $saved > 100000000
            || !valid_date($deadline) || $deadline <= date('Y-m-d')) {
            flash('Please enter a title, a positive target (max 100,000,000) and a deadline in the future.', 'err');
        } else {
            db()->prepare('INSERT INTO goals (user_id, title, target_amount, saved_amount, deadline) VALUES (?,?,?,?,?)')
                ->execute([$uid, $title, $target, $saved, $deadline]);
            flash('Goal created.');
        }
    } elseif ($action === 'contribute') {
        $amt = round((float)($_POST['amount'] ?? 0), 2);
        if ($amt <= 0 || $amt > 100000000) {
            flash('Enter a positive amount (max 100,000,000).', 'err');
        } else {
            // The cap keeps the total inside the database column; rowCount() tells us if the goal really was ours and updated.
            $st = db()->prepare('UPDATE goals SET saved_amount = saved_amount + ? WHERE id = ? AND user_id = ? AND saved_amount + ? <= 9999999999.99');
            $st->execute([$amt, (int)($_POST['id'] ?? 0), $uid, $amt]);
            if ($st->rowCount() > 0) flash('Contribution added. Keep going!');
            else flash('Could not add that contribution: goal not found or total too large.', 'err');
        }
    } elseif ($action === 'delete') {
        $st = db()->prepare('DELETE FROM goals WHERE id = ? AND user_id = ?');
        $st->execute([(int)($_POST['id'] ?? 0), $uid]);
        if ($st->rowCount() > 0) flash('Goal deleted.');
        else flash('Goal not found.', 'err');
    }
    redirect('goals.php');
}

$user = current_user();
$a = analyze($uid, (float)$user['monthly_budget']);
$labels = ['done' => 'Completed', 'on_track' => 'On track', 'behind' => 'Behind', 'overdue' => 'Overdue'];

$pageTitle = 'Goals';
include __DIR__ . '/includes/header.php';
?>
<h1>Goals &amp; budget</h1>

<section class="card" id="budget">
  <h3>Monthly spending budget</h3>
  <form method="post" class="inline-form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="budget">
    <label>Budget (<?= e(CURRENCY) ?>) <input type="number" name="monthly_budget" min="0" step="0.01" value="<?= e((string)$user['monthly_budget']) ?>"></label>
    <button class="btn" type="submit">Save</button>
  </form>
  <?php if ($a['income_base'] > 0): ?>
    <p class="muted">Suggested 50/30/20 split of your income (<?= money($a['income_base']) ?>): needs <?= money($a['income_base'] * 0.5) ?>, wants <?= money($a['income_base'] * 0.3) ?>, savings <?= money($a['income_base'] * 0.2) ?>.</p>
  <?php endif; ?>
</section>

<section class="card">
  <h3>New savings goal</h3>
  <form method="post" class="form-grid">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="add">
    <label>Goal <input name="title" required maxlength="80" placeholder="e.g. New laptop"></label>
    <label>Target (<?= e(CURRENCY) ?>) <input type="number" name="target_amount" min="1" step="0.01" required></label>
    <label>Already saved (<?= e(CURRENCY) ?>) <input type="number" name="saved_amount" min="0" step="0.01" value="0"></label>
    <label>Deadline <input type="date" name="deadline" min="<?= e(date('Y-m-d', strtotime('+1 day'))) ?>" required></label>
    <div class="form-actions"><button class="btn" type="submit">Create goal</button></div>
  </form>
</section>

<?php if (!$a['goals']): ?>
  <p class="muted">No goals yet. Create your first one above.</p>
<?php endif; ?>
<section class="grid2">
<?php foreach ($a['goals'] as $g): ?>
  <div class="card goal">
    <div class="row-between">
      <h3><?= e($g['title']) ?></h3>
      <span class="badge <?= e($g['status']) ?>"><?= e($labels[$g['status']]) ?></span>
    </div>
    <div class="bar"><div class="fill" style="width:<?= round($g['pct']) ?>%"></div></div>
    <p><strong><?= money((float)$g['saved_amount']) ?></strong> of <?= money((float)$g['target_amount']) ?> (<?= round($g['pct']) ?>%) · due <?= e($g['deadline']) ?></p>
    <?php if ($g['status'] !== 'done'): ?>
      <p class="muted">Needs about <strong><?= money($g['required_monthly']) ?></strong>/month.
        <?= $g['eta'] ? 'At your current pace you would finish around ' . e($g['eta']) . '.' : 'Your recent monthly surplus is not enough to project a finish date.' ?></p>
    <?php endif; ?>
    <div class="row-between">
      <form method="post" class="inline-form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="contribute">
        <input type="hidden" name="id" value="<?= (int)$g['id'] ?>">
        <input type="number" name="amount" min="0.01" step="0.01" placeholder="Add <?= e(CURRENCY) ?>" required>
        <button class="btn small" type="submit">Add</button>
      </form>
      <form method="post" onsubmit="return confirm('Delete this goal?')">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="delete">
        <input type="hidden" name="id" value="<?= (int)$g['id'] ?>">
        <button class="btn small danger" type="submit">Delete</button>
      </form>
    </div>
  </div>
<?php endforeach; ?>
</section>
<?php include __DIR__ . '/includes/footer.php'; ?>
