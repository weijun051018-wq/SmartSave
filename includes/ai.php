<?php
/**
 * SmartSave analysis engine.
 * Statistical / rule-based "AI": forecasting, anomaly detection (z-score), trend analysis,
 * 50/30/20 budgeting, goal projection and a 0-100 financial health score.
 * An optional LLM coach (Google Gemini API) can be layered on top - see ask_coach().
 */
require_once __DIR__ . '/bootstrap.php';

function month_bounds(string $ym): array
{
    $start = $ym . '-01';
    return [$start, date('Y-m-t', strtotime($start))];
}

/** @return array<string,float> category => total */
function sum_by_category(int $uid, string $start, string $end, string $type = 'expense'): array
{
    $st = db()->prepare('SELECT category, SUM(amount) t FROM transactions
        WHERE user_id = ? AND type = ? AND tx_date BETWEEN ? AND ? GROUP BY category ORDER BY t DESC');
    $st->execute([$uid, $type, $start, $end]);
    $out = [];
    foreach ($st->fetchAll() as $r) $out[$r['category']] = (float)$r['t'];
    return $out;
}

function month_total(int $uid, string $ym, string $type): float
{
    [$s, $e] = month_bounds($ym);
    return array_sum(sum_by_category($uid, $s, $e, $type));
}

function clamp(float $v, float $lo, float $hi): float
{
    return max($lo, min($hi, $v));
}

function analyze(int $uid, float $budget = 0.0, ?string $ym = null): array
{
    $ym = $ym ?? date('Y-m');
    $isCurrent = $ym === date('Y-m');
    [$mStart, $mEnd] = month_bounds($ym);
    $daysInMonth = (int)date('t', strtotime($mStart));
    // For a past month the "day" is the whole month (it's over); for the current month, today's day-of-month.
    $day = $isCurrent ? (int)date('j') : $daysInMonth;

    // ---- Current month ----
    $spendByCat = sum_by_category($uid, $mStart, $mEnd, 'expense');
    $spent = array_sum($spendByCat);
    $income = month_total($uid, $ym, 'income');

    // ---- Previous 3 months (history) ----
    $hist = [];
    for ($i = 1; $i <= 3; $i++) {
        $pm = date('Y-m', strtotime("$mStart -$i month"));
        $hist[$pm] = [
            'income'  => month_total($uid, $pm, 'income'),
            'expense' => month_total($uid, $pm, 'expense'),
            'cats'    => sum_by_category($uid, ...month_bounds($pm), ...['expense']),
        ];
    }
    $activeMonths = array_filter($hist, fn($m) => $m['income'] > 0 || $m['expense'] > 0);
    $nHist = count($activeMonths);
    $avgPrevSpend = $nHist ? array_sum(array_column($activeMonths, 'expense')) / $nHist : 0.0;
    $avgPrevIncome = $nHist ? array_sum(array_column($activeMonths, 'income')) / $nHist : 0.0;

    $incomeEstimated = false;
    $incomeBase = $income;
    if ($income <= 0 && $avgPrevIncome > 0) {
        $incomeBase = $avgPrevIncome;
        $incomeEstimated = true;
    }

    // ---- Forecast month-end spend (a past month is already final: forecast = actual) ----
    if (!$isCurrent) {
        $forecast = $spent;
    } else {
        $runRate = $day > 0 ? $spent / $day * $daysInMonth : 0.0;
        if ($day < 7 && $avgPrevSpend > 0) {
            $w = $day / 7;
            $forecast = $w * $runRate + (1 - $w) * $avgPrevSpend;
        } else {
            $forecast = $runRate;
        }
    }

    // ---- Needs vs wants ----
    $needs = $wants = 0.0;
    foreach ($spendByCat as $cat => $amt) {
        if ((CATEGORIES[$cat] ?? 'want') === 'need') $needs += $amt; else $wants += $amt;
    }
    $net = $incomeBase - $spent;
    // In the current month only a few days of spending exist, so rates and the score are based on the projected
    // month-end spend; otherwise day 3 of a month would always look like a 95% savings rate. A finished month uses real totals.
    $projSpent = ($isCurrent && $spent > 0) ? max($spent, $forecast) : $spent;
    $scale = $spent > 0 ? $projSpent / $spent : 1.0;
    $projNet = $incomeBase - $projSpent;
    $savingsRate = $incomeBase > 0 ? $projNet / $incomeBase : 0.0;
    $wantsPct = $incomeBase > 0 ? ($wants * $scale) / $incomeBase : 0.0;
    $needsPct = $incomeBase > 0 ? ($needs * $scale) / $incomeBase : 0.0;

    // ---- Category trend vs 3-month average ----
    $trends = [];
    foreach ($spendByCat as $cat => $amt) {
        $vals = [];
        foreach ($activeMonths as $m) $vals[] = $m['cats'][$cat] ?? 0.0;
        if (count($vals) >= 1) {
            $avg = array_sum($vals) / count($vals);
            // For a month in progress, compare with the usual spend up to the same day (not a whole month).
            $avgToDate = $isCurrent ? $avg * $day / $daysInMonth : $avg;
            if ($avg > 0 && $avgToDate > 0) $trends[$cat] = ['now' => $amt, 'avg' => $avgToDate, 'avg_full' => $avg, 'pct' => ($amt - $avgToDate) / $avgToDate];
        }
    }

    // ---- Anomaly detection (z-score per category: expenses in the viewed month vs the 120 days up to its end) ----
    $anomalies = [];
    $since = date('Y-m-d', strtotime("$mEnd -120 days"));
    $st = db()->prepare('SELECT id, category, amount, note, tx_date FROM transactions
        WHERE user_id = ? AND type = "expense" AND tx_date BETWEEN ? AND ? ORDER BY tx_date DESC');
    $st->execute([$uid, $since, $mEnd]);
    $rows = $st->fetchAll();
    $byCat = [];
    foreach ($rows as $r) $byCat[$r['category']][] = $r;
    $recentCut = $mStart; // only expenses from the viewed month can be flagged
    foreach ($byCat as $cat => $list) {
        if (count($list) < 5) continue;
        foreach ($list as $r) {
            if ($r['tx_date'] < $recentCut) continue;
            $others = array_values(array_map(fn($x) => (float)$x['amount'], array_filter($list, fn($x) => $x['id'] !== $r['id'])));
            $mean = array_sum($others) / count($others);
            $var = array_sum(array_map(fn($v) => ($v - $mean) ** 2, $others)) / count($others);
            $sd = sqrt($var);
            $amt = (float)$r['amount'];
            // If every other expense in the category was exactly the same amount (sd = 0), any big jump is unusual.
            $z = $sd > 0 ? ($amt - $mean) / $sd : ($amt > $mean ? 99.0 : 0.0);
            if ($z > 2 && $amt > 1.5 * $mean) {
                $anomalies[] = $r + ['mean' => $mean, 'z' => $z];
            }
        }
    }
    usort($anomalies, fn($a, $b) => $b['z'] <=> $a['z']);
    $anomalies = array_slice($anomalies, 0, 5);

    // ---- Goals ----
    if ($isCurrent) {
        $goalHist = $activeMonths;
    } else {
        $goalHist = [];
        $thisMonth = date('Y-m-01');
        for ($i = 1; $i <= 3; $i++) {
            $pm = date('Y-m', strtotime("$thisMonth -$i month"));
            $row = ['income' => month_total($uid, $pm, 'income'), 'expense' => month_total($uid, $pm, 'expense')];
            if ($row['income'] > 0 || $row['expense'] > 0) $goalHist[$pm] = $row;
        }
    }
    $monthlyNets = array_map(fn($m) => $m['income'] - $m['expense'], $goalHist);
    $capacity = $goalHist ? array_sum($monthlyNets) / count($goalHist) : $net;
    $st = db()->prepare('SELECT * FROM goals WHERE user_id = ? ORDER BY deadline');
    $st->execute([$uid]);
    $goals = [];
    foreach ($st->fetchAll() as $g) {
        $remaining = max(0.0, (float)$g['target_amount'] - (float)$g['saved_amount']);
        $daysLeft = (int)floor((strtotime($g['deadline']) - strtotime('today')) / 86400);
        $monthsLeft = max(1, (int)ceil($daysLeft / 30.44));
        $required = $remaining / $monthsLeft;
        if ($remaining <= 0) $status = 'done';
        elseif ($daysLeft < 0) $status = 'overdue';
        elseif ($capacity >= $required) $status = 'on_track';
        else $status = 'behind';
        $eta = null;
        if ($remaining > 0 && $capacity > 0) {
            $eta = date('M Y', strtotime('+' . (int)ceil($remaining / $capacity * 30.44) . ' days'));
        }
        $goals[] = $g + [
            'remaining' => $remaining, 'days_left' => $daysLeft, 'required_monthly' => $required,
            'status' => $status, 'eta' => $eta,
            'pct' => $g['target_amount'] > 0 ? clamp((float)$g['saved_amount'] / (float)$g['target_amount'] * 100, 0, 100) : 0,
        ];
    }

    // ---- Recommendations ----
    $recs = [];
    if ($budget > 0 && $forecast > $budget) {
        $over = $forecast - $budget;
        if ($isCurrent) {
            $recs[] = ['level' => 'warn', 'title' => 'Projected to exceed your budget',
                'detail' => sprintf('At your current pace you will spend about %s this month, %s over your %s budget. Aim to cut roughly %s per day for the rest of the month.',
                    money($forecast), money($over), money($budget), money($day < $daysInMonth ? $over / ($daysInMonth - $day) : $over)),
                'save' => $over];
        } else {
            $recs[] = ['level' => 'warn', 'title' => 'Went over budget this month',
                'detail' => sprintf('You spent %s, %s over your %s budget for %s.', money($spent), money($over), money($budget), date('F Y', strtotime($mStart))),
                'save' => $over];
        }
    }
       if ($incomeBase > 0 && $incomeEstimated && $spent <= 0) {
        $recs[] = ['level' => 'tip', 'title' => 'No income or spending recorded yet',
            'detail' => sprintf('Nothing has been recorded this month, so there is no real savings rate yet. Add this month\'s income (your usual is about %s) and expenses to get accurate advice.', money($incomeBase)), 'save' => 0];
    } elseif ($incomeBase > 0) {
        if ($savingsRate < 0) {
            $recs[] = ['level' => 'warn', 'title' => 'You are spending more than you earn',
                'detail' => sprintf('%s (%s) is above income (%s) this month. Start with the biggest "want" categories below.', $isCurrent && $projSpent > $spent ? 'Projected spending' : 'Spending', money($projSpent), money($incomeBase)), 'save' => -$projNet];
        } elseif ($savingsRate < 0.10) {
            $recs[] = ['level' => 'tip', 'title' => 'Savings rate is low',
                'detail' => sprintf('You are saving %.0f%% of income. A common target is 20%% (%s per month).', $savingsRate * 100, money($incomeBase * 0.2)), 'save' => $incomeBase * 0.1 - $projNet];
        } elseif ($savingsRate >= 0.20) {
            $recs[] = ['level' => 'good', 'title' => 'Great savings rate',
                'detail' => sprintf('You are saving %.0f%% of income. Consider moving the surplus into a goal so it does not get spent.', $savingsRate * 100), 'save' => 0];
        }
        $wantsOver = $wants * $scale - 0.30 * $incomeBase;
        if ($wantsPct > 0.30 && $wantsOver >= 1) {
            $recs[] = ['level' => 'tip', 'title' => 'Wants are above 30% of income',
                'detail' => sprintf('Discretionary spending is %.0f%% of income. Trimming it to 30%% would free about %s.', $wantsPct * 100, money($wantsOver)),
                'save' => $wantsOver];
        }
    }
    foreach ($trends as $cat => $t) {
        if ($t['pct'] > 0.30 && ($t['now'] - $t['avg']) >= 30) {
            $recs[] = ['level' => 'tip', 'title' => "$cat is trending up",
                'detail' => sprintf('%s %s is %.0f%% higher than %s (%s).', money($t['now']), $isCurrent ? 'spent so far' : 'spent', $t['pct'] * 100, $isCurrent ? 'your usual spend by this point in the month' : 'your usual monthly', money($t['avg'])),
                'save' => $t['now'] - $t['avg']];
        }
    }
    if ($spent > 0) {
        $topCat = array_key_first($spendByCat);
        $share = $spendByCat[$topCat] / $spent;
        if ($share > 0.35 && (CATEGORIES[$topCat] ?? 'want') === 'want') {
            $recs[] = ['level' => 'tip', 'title' => "$topCat dominates your spending",
                'detail' => sprintf('%.0f%% of this month\'s spending is on %s. A 15%% cut here would save about %s.', $share * 100, $topCat, money($spendByCat[$topCat] * 0.15)),
                'save' => $spendByCat[$topCat] * 0.15];
        }
    }
    if (($spendByCat['Subscriptions'] ?? 0) > 0) {
        $recs[] = ['level' => 'tip', 'title' => 'Review your subscriptions',
            'detail' => sprintf('You spend %s per month on subscriptions. Cancel anything you have not used in the last 30 days.', money($spendByCat['Subscriptions'])),
            'save' => $spendByCat['Subscriptions'] * 0.3];
    }
    foreach ($anomalies as $a) {
        $recs[] = ['level' => 'warn', 'title' => 'Unusual ' . $a['category'] . ' expense',
            'detail' => sprintf('%s on %s%s is far above your typical %s for this category.', money((float)$a['amount']), $a['tx_date'],
                $a['note'] !== '' ? ' (' . $a['note'] . ')' : '', money($a['mean'])), 'save' => 0];
    }
    foreach ($goals as $g) {
        if ($g['status'] === 'behind') {
            $recs[] = ['level' => 'warn', 'title' => 'Goal behind schedule: ' . $g['title'],
                'detail' => sprintf('You need about %s per month to reach %s by %s, but your average monthly surplus is %s.',
                    money($g['required_monthly']), money((float)$g['target_amount']), $g['deadline'], money(max(0, $capacity))), 'save' => 0];
        }
    }

    // ---- Health score (0-100) ----
    $sRate = $incomeBase > 0 ? clamp($savingsRate / 0.20, 0, 1) * 40 : 0;
    if ($budget > 0) {
        $ratio = $forecast / $budget;
        $sBudget = $ratio <= 1 ? 30 : max(0, 30 - ($ratio - 1) * 100);
    } else {
        $sBudget = 15;
    }
    $sWants = $incomeBase > 0 ? 20 * clamp(1 - ($wantsPct - 0.30) / 0.30, 0, 1) : 0;
    if ($goals) {
        $ok = count(array_filter($goals, fn($g) => in_array($g['status'], ['on_track', 'done'], true)));
        $sGoals = 10 * $ok / count($goals);
    } else {
        $sGoals = 5;
    }
    $score = (int)round($sRate + $sBudget + $sWants + $sGoals);
    $noData = ($income <= 0 && $spent <= 0);   // nothing recorded this month
    if ($noData) { $recs = []; }               // no fake suggestions for an empty month

    return [
        'ym' => $ym, 'is_current' => $isCurrent, 'day' => $day, 'days_in_month' => $daysInMonth,
        'income' => $income, 'income_base' => $incomeBase, 'income_estimated' => $incomeEstimated,
        'spent' => $spent, 'net' => $net, 'savings_rate' => $savingsRate,
        'forecast' => $forecast, 'budget' => $budget,
        'by_category' => $spendByCat, 'needs' => $needs, 'wants' => $wants,
        'needs_pct' => $needsPct, 'wants_pct' => $wantsPct,
        'trends' => $trends, 'anomalies' => $anomalies,
        'capacity' => $capacity, 'goals' => $goals,
        'recs' => $recs, 'score' => $score, 'no_data' => $noData,
        'score_parts' => ['Savings rate' => round($sRate), 'Budget' => round($sBudget), 'Needs/wants' => round($sWants), 'Goals' => round($sGoals)],
        'history' => $hist,
    ];
}

function score_label(int $score): string
{
    return $score >= 80 ? 'Excellent' : ($score >= 60 ? 'Good' : ($score >= 40 ? 'Needs attention' : 'At risk'));
}

/**
 * One compact entry per recent month (the last $n calendar months, ending with the current one), so the AI coach
 * can compare months or answer about a month other than the one on screen. Months with no data are skipped.
 * Only totals are included: no notes, dates or individual transactions.
 */
function monthly_overview(int $uid, float $budget, int $n = 6): array
{
    $out = [];
    for ($i = $n - 1; $i >= 0; $i--) {
        $ym = date('Y-m', strtotime(date('Y-m-01') . " -$i month"));
        $m = analyze($uid, $budget, $ym);
        if ($m['income'] <= 0 && $m['spent'] <= 0) continue;
        $out[] = [
            'month' => $ym,
            'status' => $m['is_current'] ? 'in progress' : 'completed',
            'income' => round($m['income'], 2),
            'spent' => round($m['spent'], 2),
            'savings_rate_pct' => $m['income'] > 0 ? round(($m['income'] - $m['spent']) / $m['income'] * 100, 1) : null,
            'health_score' => $m['score'],
            'top_spending_categories' => array_slice(array_map(fn($v) => round($v, 2), $m['by_category']), 0, 3, true),
        ];
    }
    return $out;
}

/**
 * Optional LLM coach, powered by Google Gemini. Sends only aggregated numbers
 * (no raw transactions or personal details). $a is the analysis of the month being viewed,
 * $overview (optional) is monthly_overview() so it can also discuss other months.
 * $messages is the chat history so far: [['role'=>'user'|'assistant','content'=>string], ...],
 * ending with the newest user message. Returns [ok(bool), text(string)].
 */
function ask_coach(array $a, array $messages, array $overview = []): array
{
    if (GEMINI_API_KEY === '') {
        return [false, 'AI coach is not configured. Paste a Gemini API key into GEMINI_API_KEY in config.php (see the comment above it) or set it as a server environment variable.'];
    }
    if (!$messages) {
        return [false, 'Ask a question to get started.'];
    }
    $summary = [
        'month_being_viewed' => $a['ym'],
        'month_status' => $a['is_current'] ? 'in progress (day ' . $a['day'] . ' of ' . $a['days_in_month'] . ')' : 'completed',
        'currency' => 'MYR',
        'income' => round($a['income_base'], 2),
        'income_is_estimated_from_past_months' => $a['income_estimated'],
        'spent' => round($a['spent'], 2),
        'budget' => round($a['budget'], 2),
        'savings_rate_pct' => round($a['savings_rate'] * 100, 1),
        'spending_by_category' => array_map(fn($v) => round($v, 2), $a['by_category']),
        'goals_status_as_of_today' => array_map(fn($g) => ['title' => $g['title'], 'target' => $g['target_amount'], 'saved' => $g['saved_amount'],
            'deadline' => $g['deadline'], 'status' => $g['status']], $a['goals']),
        'health_score' => $a['score'],
    ];
    if ($a['is_current']) $summary['forecast_month_end_spend'] = round($a['forecast'], 2); // meaningless once a month is over
    if ($overview) $summary['recent_months_overview'] = $overview;
    // Gemini's "contents" array uses role "model" for the assistant's turn (not "assistant"),
    // and has no separate system-message role, so the system instructions go in their own field.
    $contents = array_map(fn($m) => [
        'role' => $m['role'] === 'assistant' ? 'model' : 'user',
        'parts' => [['text' => $m['content']]],
    ], $messages);
    $payload = [
        'systemInstruction' => ['parts' => [['text' =>
            'You are a friendly personal finance coach for Malaysian university students and young professionals. '
            . 'Here is the user\'s finance summary as JSON. "month_being_viewed" is the month they have open on screen: '
            . 'answer about that month unless they ask about another one. "recent_months_overview", if present, has one entry per recent month, '
            . 'so you can compare months or answer about a different one; if they ask about a month that is not listed there, say you have no data for it. '
            . 'Summary: ' . json_encode($summary) . '. '
            . 'Give practical, specific advice in under 180 words, continuing the conversation naturally. Use MYR. '
            . 'You are not a licensed financial adviser; do not recommend specific securities.'
        ]]],
        'contents' => $contents,
        // Newer Gemini models spend part of this budget on internal "thinking" before they write the visible
        // answer, so a small limit (e.g. 600) can leave too little for the reply and cut it off mid-sentence.
        // The answer itself is kept short by the "under 180 words" instruction above; this is only a ceiling.
        'generationConfig' => ['maxOutputTokens' => 4096],
    ];
    $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . GEMINI_MODEL . ':generateContent'; // the API key is sent in a header below, not in the URL (URLs end up in logs)
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10, // fail fast if the connection itself can't be made (e.g. blocked by a firewall)
        CURLOPT_TIMEOUT => 30,        // overall cap, including a slow response after connecting
        CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4, // avoid hanging on broken IPv6 routes, a common cause of silent timeouts
        CURLOPT_HTTPHEADER => ['content-type: application/json', 'x-goog-api-key: ' . GEMINI_API_KEY],
        CURLOPT_POSTFIELDS => json_encode($payload),
    ]);
    $res = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    $errno = curl_errno($ch);
    curl_close($ch);
    if ($res === false) {
        $hint = in_array($errno, [CURLE_OPERATION_TIMEDOUT, CURLE_COULDNT_CONNECT], true)
            ? ' This usually means a firewall, antivirus or network (e.g. campus wifi) is blocking the connection to Google\'s API, not a problem with the API key.'
            : '';
        return [false, 'Could not reach the AI service: ' . $err . $hint];
    }
    $j = json_decode($res, true);

    // A reply can arrive as several "parts"; join all the visible text ones (skip internal "thought" parts)
    // instead of reading only the first, which would silently drop the rest of the answer.
    $text = '';
    foreach (($j['candidates'][0]['content']['parts'] ?? []) as $part) {
        if (!empty($part['thought'])) continue;
        $text .= $part['text'] ?? '';
    }
    $text = trim($text);
    $finish = $j['candidates'][0]['finishReason'] ?? null;

    if ($code !== 200 || $text === '') {
        $apiMsg = $j['error']['message'] ?? null;
        if (!$apiMsg && $code === 200) {
            // HTTP 200 but nothing to show: explain why (blocked prompt, safety filter, ran out of tokens...)
            $block = $j['promptFeedback']['blockReason'] ?? null;
            $apiMsg = $block ? 'the request was blocked (' . $block . ')'
                : ($finish === 'MAX_TOKENS' ? 'the model used up its length limit before writing an answer'
                : ($finish ? 'the model stopped without an answer (' . $finish . ')' : 'the reply was empty'));
        }
        return [false, 'The AI service returned an error (HTTP ' . $code . ', model "' . GEMINI_MODEL . '")' . ($apiMsg ? ': ' . $apiMsg : '.')];
    }
    if ($finish === 'MAX_TOKENS') {
        // Don't present a truncated answer as if it were complete.
        $text .= "\n\n[This reply was cut off because it hit the length limit. Type \"continue\" to get the rest.]";
    }
    return [true, $text];
}
