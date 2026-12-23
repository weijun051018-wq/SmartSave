<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/ai.php';
$user = require_login();
$uid = (int)$user['id'];

// Which month to analyse (?month=YYYY-MM). Defaults to the current month; future months aren't allowed.
$month = $_GET['month'] ?? date('Y-m');
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) || $month > date('Y-m')) $month = date('Y-m');
$start = $month . '-01';
$monthLabel = date('F Y', strtotime($start));
$isCurrentMonth = $month === date('Y-m');
$prev = date('Y-m', strtotime("$start -1 month"));
$next = date('Y-m', strtotime("$start +1 month"));

$a = analyze($uid, (float)$user['monthly_budget'], $month);

// Chat history lives only in the session (never saved to the database),
// so it disappears the moment the user logs out (logout.php clears the session).
if (!isset($_SESSION['coach_chat'])) $_SESSION['coach_chat'] = [];
// Start a fresh conversation when the viewed month changes, so earlier answers about another month don't carry over.
if (($_SESSION['coach_month'] ?? null) !== $month) {
    $_SESSION['coach_chat'] = [];
    $_SESSION['coach_month'] = $month;
}

// AJAX endpoint for the chat widget below: sends/receives one JSON message at a time.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ajax'] ?? '') === '1') {
    header('Content-Type: application/json');
    if (!isset($_POST['csrf'], $_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $_POST['csrf'])) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Your session expired. Please reload the page.']);
        exit;
    }
    $coachAction = $_POST['coach_action'] ?? '';
    if ($coachAction === 'clear') {
        $_SESSION['coach_chat'] = [];
        echo json_encode(['ok' => true]);
        exit;
    }
    $msg = mb_substr(trim($_POST['message'] ?? ''), 0, 300);
    if ($msg === '') {
        echo json_encode(['ok' => false, 'error' => 'Please type a question.']);
        exit;
    }
    // Limit AI calls per user (each one uses the owner's API quota): 20 questions per hour.
    if (rate_count('chat:' . $uid, 3600) >= 20) {
        echo json_encode(['ok' => false, 'error' => 'You have reached the limit of 20 questions per hour. Please try again later.']);
        exit;
    }
    rate_hit('chat:' . $uid);
    $_SESSION['coach_chat'][] = ['role' => 'user', 'content' => $msg];
    $_SESSION['coach_chat'] = array_slice($_SESSION['coach_chat'], -12); // keep the last ~6 turns
    // The coach sees the month on screen in detail, plus a short overview of recent months so it can discuss others.
    [$ok, $reply] = ask_coach($a, $_SESSION['coach_chat'], monthly_overview($uid, (float)$user['monthly_budget']));
    if ($ok) {
        $_SESSION['coach_chat'][] = ['role' => 'assistant', 'content' => $reply];
        $_SESSION['coach_chat'] = array_slice($_SESSION['coach_chat'], -12);
        echo json_encode(['ok' => true, 'reply' => $reply]);
    } else {
        array_pop($_SESSION['coach_chat']); // don't leave an unanswered question in history
        echo json_encode(['ok' => false, 'error' => $reply]); // $reply holds the error message here
    }
    exit;
}

$chatHistory = $_SESSION['coach_chat'];
$totalSave = array_sum(array_map(fn($r) => max(0, $r['save']), $a['recs']));
$pageTitle = 'AI Insights';
include __DIR__ . '/includes/header.php';
?>
<div class="row-between">
  <h1>AI insights — <?= e($monthLabel) ?></h1>
  <form method="get" class="inline-form month-picker">
    <a class="btn small ghost" href="?month=<?= e($prev) ?>">← Prev</a>
    <label>Month
      <input type="month" name="month" value="<?= e($month) ?>" max="<?= e(date('Y-m')) ?>" onchange="this.form.submit()">
    </label>
    <a class="btn small ghost" href="?month=<?= e($next) ?>"<?= $next > date('Y-m') ? ' aria-disabled="true" style="pointer-events:none;opacity:.4"' : '' ?>>Next →</a>
  </form>
</div>
<?php if (!$isCurrentMonth): ?>
  <p class="muted" style="margin-top:-.6rem">Looking back at a completed month.</p>
<?php endif; ?>

<section class="card coach-card">
  <div class="coach-head">
    <h3>✦ Ask the AI coach</h3>
    <button type="button" class="btn small ghost" id="coachClear">New chat</button>
  </div>
  <p class="muted small">The coach is looking at <strong><?= e($monthLabel) ?></strong> and can also see a short overview of your recent months. Change the month above to look at a different one (this starts a new chat). Only summary numbers (no notes or personal details) are sent to the AI model, and the chat clears when you log out.</p>

  <div class="coach-chat" id="coachChat">
    <?php if (!$chatHistory): ?>
      <div class="coach-empty" id="coachEmpty">
        <div class="coach-empty-icon">✦</div>
        <p>Ask me anything about <?= e($monthLabel) ?> — or compare it with your other months.</p>
      </div>
    <?php else: foreach ($chatHistory as $m): ?>
      <div class="coach-msg <?= e($m['role']) ?>">
        <?php if ($m['role'] === 'assistant'): ?><div class="coach-avatar">✦</div><?php endif; ?>
        <div class="coach-bubble"><?= nl2br(e($m['content'])) ?></div>
      </div>
    <?php endforeach; endif; ?>
  </div>

  <form id="coachForm" class="coach-input-row">
    <?= csrf_field() ?>
    <input type="text" id="coachInput" name="message" maxlength="300" placeholder="Ask about your finances…" autocomplete="off">
    <button class="coach-send" type="submit" aria-label="Send">➤</button>
  </form>
</section>

<section class="grid2">
  <div class="card">
    <h3>Financial health score</h3>
    <?php if (!empty($a['no_data'])): ?>
      <p class="big">No data yet</p>
      <p class="muted">Add income or expenses for this month to see your score. <a href="transactions.php">Add one</a>.</p>
    <?php else: ?>
    <div class="score-wrap">
      <div class="score" style="--p:<?= (int)$a['score'] ?>"><span><?= (int)$a['score'] ?></span></div>
      <div>
        <p class="big"><?= e(score_label($a['score'])) ?></p>
        <?php foreach ($a['score_parts'] as $label => $pts): ?>
          <p class="muted small"><?= e($label) ?>: <?= (int)$pts ?> pts</p>
        <?php endforeach; ?>
      </div>
    </div>
    <?php endif; ?>
  </div>
  <div class="card">
    <h3><?= $isCurrentMonth ? 'This month at a glance' : e($monthLabel) . ' at a glance' ?></h3>
    <table class="plain">
      <tr><td>Income<?= $a['income_estimated'] ? ' (estimated from past months)' : '' ?></td><td class="num"><?= money($a['income_base']) ?></td></tr>
      <?php if ($isCurrentMonth): ?>
      <tr><td>Spent so far (day <?= (int)$a['day'] ?> of <?= (int)$a['days_in_month'] ?>)</td><td class="num"><?= money($a['spent']) ?></td></tr>
      <tr><td>Forecast month-end spend</td><td class="num"><?= money($a['forecast']) ?></td></tr>
      <?php else: ?>
      <tr><td>Total spent</td><td class="num"><?= money($a['spent']) ?></td></tr>
      <?php endif; ?>
      <tr><td>Savings rate</td><td class="num"><?= round($a['savings_rate'] * 100) ?>%</td></tr>
      <tr><td>Potential savings found</td><td class="num pos"><?= money($totalSave) ?></td></tr>
    </table>
  </div>
</section>

<section class="card">
  <h3>50 / 30 / 20 check</h3>
  <?php
    $rows = [
      ['Needs', $a['needs_pct'], 0.50, 'max'],
      ['Wants', $a['wants_pct'], 0.30, 'max'],
      ['Savings', max(0, $a['savings_rate']), 0.20, 'min'],
    ];
    foreach ($rows as [$label, $actual, $target, $mode]):
      $ok = $mode === 'max' ? $actual <= $target : $actual >= $target;
  ?>
    <div class="split">
      <span><?= $label ?> — <?= round($actual * 100) ?>% <small class="muted">(target <?= $mode === 'max' ? '≤' : '≥' ?> <?= round($target * 100) ?>%)</small></span>
      <div class="bar"><div class="fill <?= $ok ? '' : 'warn' ?>" style="width:<?= round(min(100, $actual * 100)) ?>%"></div></div>
    </div>
  <?php endforeach; ?>
  <?php if ($a['income_base'] <= 0): ?><p class="muted">Add your income to see this analysis.</p><?php endif; ?>
</section>

<section class="card">
  <h3>Recommendations</h3>
  <?php if ($a['recs']): foreach ($a['recs'] as $r): ?>
    <div class="rec <?= e($r['level']) ?>">
      <strong><?= e($r['title']) ?></strong>
      <p><?= e($r['detail']) ?></p>
    </div>
  <?php endforeach; else: ?>
    <p class="muted">No data yet. <a href="transactions.php">Add one</a> to get recommendations.</p>
  <?php endif; ?>
</section>

<?php if ($a['trends']): ?>
<section class="card">
  <h3>Category trends vs your 3-month average</h3>
  <div class="table-scroll">
  <table>
    <thead><tr><th>Category</th><th class="num"><?= $isCurrentMonth ? 'This month' : e(date('M Y', strtotime($start))) ?></th><th class="num">Usual</th><th class="num">Change</th></tr></thead>
    <tbody>
    <?php foreach ($a['trends'] as $cat => $t): ?>
      <tr><td><?= e($cat) ?></td><td class="num"><?= money($t['now']) ?></td><td class="num"><?= money($t['avg']) ?></td>
        <td class="num <?= $t['pct'] > 0.3 ? 'neg' : ($t['pct'] < 0 ? 'pos' : '') ?>"><?= ($t['pct'] >= 0 ? '+' : '') . round($t['pct'] * 100) ?>%</td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</section>
<?php endif; ?>



<script>
(function () {
  const chatEl = document.getElementById('coachChat');
  const form = document.getElementById('coachForm');
  const input = document.getElementById('coachInput');
  const clearBtn = document.getElementById('coachClear');
  const csrf = form.querySelector('[name=csrf]').value;
  // The chat requests go to this page for the month on screen, so the coach analyses that month.
  const chatUrl = 'insights.php?month=<?= e($month) ?>';
  const emptyHTML = '<div class="coach-empty" id="coachEmpty"><div class="coach-empty-icon">✦</div><p>Ask me anything about <?= e($monthLabel) ?> — or compare it with your other months.</p></div>';

  function scrollBottom() { chatEl.scrollTop = chatEl.scrollHeight; }

  function addMsg(role, text) {
    document.getElementById('coachEmpty')?.remove();
    const row = document.createElement('div');
    row.className = 'coach-msg ' + role;
    if (role === 'assistant') {
      const av = document.createElement('div');
      av.className = 'coach-avatar';
      av.textContent = '✦';
      row.appendChild(av);
    }
    const bubble = document.createElement('div');
    bubble.className = 'coach-bubble';
    bubble.textContent = text;
    row.appendChild(bubble);
    chatEl.appendChild(row);
    scrollBottom();
  }

  function addTyping() {
    const row = document.createElement('div');
    row.className = 'coach-msg assistant';
    row.id = 'coachTyping';
    const av = document.createElement('div');
    av.className = 'coach-avatar';
    av.textContent = '✦';
    const bubble = document.createElement('div');
    bubble.className = 'coach-bubble coach-typing';
    bubble.innerHTML = '<span></span><span></span><span></span>';
    row.append(av, bubble);
    chatEl.appendChild(row);
    scrollBottom();
  }
  function removeTyping() { document.getElementById('coachTyping')?.remove(); }

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    const text = input.value.trim();
    if (!text) return;
    addMsg('user', text);
    input.value = '';
    input.disabled = true;
    addTyping();
    fetch(chatUrl, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams({ ajax: '1', coach_action: 'ask', message: text, csrf: csrf })
    }).then(r => r.json()).then(data => {
      removeTyping();
      if (data.ok) addMsg('assistant', data.reply);
      else addMsg('assistant', '⚠ ' + (data.error || 'Something went wrong. Please try again.'));
    }).catch(() => {
      removeTyping();
      addMsg('assistant', '⚠ Could not reach the server. Please try again.');
    }).finally(() => {
      input.disabled = false;
      input.focus();
    });
  });

  clearBtn.addEventListener('click', function () {
    fetch(chatUrl, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams({ ajax: '1', coach_action: 'clear', csrf: csrf })
    }).then(() => { chatEl.innerHTML = emptyHTML; });
  });

  scrollBottom();
})();
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
