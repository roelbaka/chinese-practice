<?php
/*
 * Daily challenge API (see server/daily.php). POST JSON {a, cls, …}:
 *   today   → the day, today's and this week's leaderboard, and your state (played? streak?)
 *   start   → today's questions (without answers) and what you answered so far
 *   show    {i}         → the question is on screen now (starts its clock)
 *   answer  {i, choice} → right?, the word; after the last one your result, rank and streak
 * The time on the leaderboard is thinking time only: per question from when it was shown to the
 * answer, so reading the explanation before pressing Next doesn't count.
 * Signed out you can play too, but nothing is stored.
 */
require __DIR__ . '/../server/daily.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'POST only'], 405);
if (($_SERVER['HTTP_ORIGIN'] ?? '') !== base_url()) json_out(['error' => 'bad origin'], 403);
$in = json_decode((string)file_get_contents('php://input', false, null, 0, 10000), true);
if (!is_array($in)) json_out(['error' => 'expected JSON'], 400);

$cls = (string)($in['cls'] ?? '');
if (!isset(DAILY_CLASSES[$cls])) json_out(['error' => 'unknown class'], 400);
$day = daily_today();

resume_session();
$user = current_user();
session_write_close();

$qs = daily_questions($cls, $day, !$user);
if (!$qs) json_out(['error' => 'No words for this class yet.'], 404);

function attempt(?array $user, string $cls, string $day): ?array
{
    if (!$user) return null;
    $st = daily_table()->prepare('SELECT * FROM daily_attempts WHERE user_id = ? AND day = ? AND cls = ?');
    $st->execute([$user['id'], $day, $cls]);
    $a = $st->fetch();
    if (!$a) return null;
    $a['answers'] = json_decode($a['answers'] ?: '{}', true) ?: [];
    $a['shown'] = json_decode($a['shown'] ?? '{}', true) ?: [];
    return $a;
}

/** Leaderboard rows without user ids; your own row marked. */
function board_out(array $rows, ?array $user): array
{
    return array_map(function ($r) use ($user) {
        $r['me'] = $user && $r['uid'] === $user['id'];
        unset($r['uid']);
        return $r;
    }, $rows);
}

function result_out(array $a, ?array $user, string $cls, string $day): array
{
    $board = daily_board($cls, $day, false);
    $rank = 0;
    foreach ($board as $i => $r) if ($r['uid'] === $user['id']) $rank = $i + 1;
    return ['right' => (int)$a['correct'], 'count' => DAILY_COUNT, 'ms' => (int)$a['ms'], 'rank' => $rank, 'of' => count($board),
        'streak' => daily_streak($user['id'])];
}

switch ((string)($in['a'] ?? '')) {
    case 'today':
        $a = attempt($user, $cls, $day);
        json_out([
            'day' => $day, 'cls' => $cls, 'clsName' => DAILY_CLASSES[$cls], 'count' => count($qs),
            'lessons' => count(daily_lessons($cls, $coveredOnly)),
            'covered' => $coveredOnly,
            'board' => board_out(daily_board($cls, $day, false), $user),
            'week' => board_out(daily_board($cls, $day, true), $user),
            'you' => [
                'signedIn' => (bool)$user,
                'played' => $a && $a['finished_at'] ? result_out($a, $user, $cls, $day) : null,
                'started' => $a && !$a['finished_at'],
                'streak' => $user ? daily_streak($user['id']) : 0,
            ],
        ]);

    case 'start':
        $a = attempt($user, $cls, $day);
        if ($a && $a['finished_at']) json_out(['error' => 'You already did today\'s challenge — come back tomorrow!', 'result' => result_out($a, $user, $cls, $day)], 409);
        if ($user && !$a) {
            daily_table()->prepare('INSERT INTO daily_attempts (user_id, day, cls, started_at) VALUES (?, ?, ?, ?)')
                ->execute([$user['id'], $day, $cls, microtime(true)]);
            $a = attempt($user, $cls, $day);
        }
        $answered = [];
        foreach (($a['answers'] ?? []) as $i => $x) {
            $answered[$i] = ['c' => $x['c'], 'ok' => $x['ok'], 'right' => $qs[$i]['right'], 'word' => $qs[$i]['word']];
        }
        json_out(['questions' => array_map('daily_public', $qs, array_keys($qs)), 'answered' => (object)$answered, 'stored' => (bool)$user]);

    case 'show':
        $i = (int)($in['i'] ?? -1);
        $a = attempt($user, $cls, $day);
        if (!$a || $a['finished_at'] || !isset($qs[$i]) || isset($a['shown'][(string)$i])) json_out(['ok' => true]);
        $a['shown'][(string)$i] = microtime(true);
        daily_table()->prepare('UPDATE daily_attempts SET shown = ? WHERE user_id = ? AND day = ? AND cls = ?')
            ->execute([json_encode($a['shown'], JSON_FORCE_OBJECT), $user['id'], $day, $cls]);
        json_out(['ok' => true]);

    case 'answer':
        $i = (int)($in['i'] ?? -1);
        if (!isset($qs[$i])) json_out(['error' => 'no such question'], 400);
        $q = $qs[$i];
        $choice = (int)($in['choice'] ?? -1);
        $ok = $choice === $q['right'];
        $out = ['ok' => $ok, 'right' => $q['right'], 'word' => $q['word']];
        if ($user) {
            $a = attempt($user, $cls, $day);
            if (!$a) json_out(['error' => 'Start the challenge first.'], 409);
            if ($a['finished_at']) json_out(['error' => 'Already finished.', 'result' => result_out($a, $user, $cls, $day)], 409);
            $answers = $a['answers'];
            if (isset($answers[(string)$i])) json_out($out + ['dupe' => true, 'okBefore' => $answers[(string)$i]['ok']]);
            // This question's clock: from when it was shown (or, without that, the previous answer / the start).
            $now = microtime(true);
            $from = $a['shown'][(string)$i] ?? max([(float)$a['started_at'], ...array_map(fn($x) => (float)($x['at'] ?? 0), $answers)]);
            $answers[(string)$i] = ['c' => $choice, 'ok' => $ok, 'ms' => (int)round(min(600, max(0, $now - $from)) * 1000), 'at' => $now];
            $correct = count(array_filter($answers, fn($x) => $x['ok']));
            $done = count($answers) >= count($qs);
            daily_table()->prepare('UPDATE daily_attempts SET answers = ?, correct = ?, finished_at = ?, ms = ? WHERE user_id = ? AND day = ? AND cls = ?')
                ->execute([json_encode($answers, JSON_FORCE_OBJECT), $correct, $done ? $now : null,
                    $done ? array_sum(array_map(fn($x) => (int)$x['ms'], $answers)) : null, $user['id'], $day, $cls]);
            if ($done) $out['result'] = result_out(attempt($user, $cls, $day), $user, $cls, $day);
        }
        json_out($out);
}

json_out(['error' => 'unknown action'], 400);
