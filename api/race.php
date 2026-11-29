<?php
/*
 * Word race API (see server/race.php). All calls: POST JSON {a: action, …}, or GET ?a=state&c=CODE.
 *   create  {dir, lesson, target, mix:{type: %, …}, teams?, sents?:[{zh,py,en,tiles,tpy}]}  → {code, host}
 *   join    {c, name}                                            → {pid, token}
 *   start   {c, host}          restart {c, host}
 *   state   {c, pid?, token?}  → race, standings, and your question when you're playing
 *   answer  {c, pid, token, n, choice}                           → right?, the word, your next question
 *
 * Speed round (mode "speed", create also takes count and seconds): everyone answers the same
 * question; state carries the phase (question / reveal), the time left and, after each question,
 * the right answer, how many chose each option and the scores. The starter moves on with
 *   next    {c, host}           (question → reveal → next question … → finished)
 * and in a speed round `answer` takes n = the question number (qi) and only says it was received.
 * For a sentence to put in order, `answer` takes order (the shown words by index) instead of choice.
 * With teams: true players are put in two teams; state carries the team standings.
 */
require __DIR__ . '/../server/race.php';

$method = $_SERVER['REQUEST_METHOD'];
if ($method === 'POST') {
    // Same-site only (the page itself), like api/progress.php.
    if (($_SERVER['HTTP_ORIGIN'] ?? '') !== base_url()) json_out(['error' => 'bad origin'], 403);
    $in = json_decode((string)file_get_contents('php://input', false, null, 0, 20000), true);
    if (!is_array($in)) json_out(['error' => 'expected JSON'], 400);
} else {
    $in = $_GET;
}
$action = (string)($in['a'] ?? '');

if ($action === 'create' && $method === 'POST') {
    $dir = (string)($in['dir'] ?? '');
    $lesson = (string)($in['lesson'] ?? '');
    $found = race_lesson_words($dir, $lesson);
    if (!$found || count($found['words']) < 4) json_out(['error' => 'This lesson has too few words for a race.'], 400);
    $target = max(3, min(50, (int)($in['target'] ?? 12)));
    $mode = ($in['mode'] ?? '') === 'speed' ? 'speed' : 'streak';
    $mix = [];
    foreach (RACE_TYPES as $t) $mix[$t] = max(0, min(100, (int)($in['mix'][$t] ?? 0)));
    if (array_sum($mix) !== 100) json_out(['error' => 'The question mix must add up to 100%.'], 400);
    $sents = race_clean_sentences($in['sents'] ?? []);
    $sentencePct = array_sum(array_map(fn($t) => $mix[$t], RACE_SENTENCE_TYPES));
    if ($sentencePct === 100 && !$sents) json_out(['error' => 'This lesson has no sentences for “fill the gap” or “build the sentence”. Pick another lesson or add word questions.'], 400);
    $meta = [
        'code' => race_new_code(),
        'host' => bin2hex(random_bytes(16)),
        'dir' => $dir,
        'lesson' => $lesson,
        'title' => $found['title'],
        'words' => $found['words'],
        'target' => $target,
        'mix' => $mix,
        'sents' => $sents,
        'teams' => !empty($in['teams']) ? 2 : 0,
        'mode' => $mode,
        'count' => max(3, min(30, (int)($in['count'] ?? 10))),
        'seconds' => max(5, min(60, (int)($in['seconds'] ?? 15))),
        'status' => 'lobby',
        'round' => 1,
        'createdAt' => time(),
    ];
    race_save_meta($meta);
    json_out(['code' => $meta['code'], 'host' => $meta['host']]);
}

$code = race_clean_code($in['c'] ?? '');
$meta = $code ? race_meta($code) : null;
if (!$meta) json_out(['error' => 'No race with that code (or it has expired).'], 404);

function player_or_fail(string $code, array $in): array
{
    $pid = (string)($in['pid'] ?? '');
    $raw = $pid !== '' ? redis()->hGet(race_key($code, 'players'), $pid) : false;
    $p = $raw ? json_decode($raw, true) : null;
    if (!$p || !hash_equals($p['token'], (string)($in['token'] ?? ''))) json_out(['error' => 'not in this race'], 403);
    return [$pid, $p];
}

function host_or_fail(array $meta, array $in): void
{
    if (!hash_equals($meta['host'], (string)($in['host'] ?? ''))) json_out(['error' => 'only the starter can do this'], 403);
}

switch ($action) {
    case 'join':
        if ($method !== 'POST') break;
        $name = trim(preg_replace('/\s+/u', ' ', (string)($in['name'] ?? '')));
        $name = mb_substr($name, 0, 20);
        if ($name === '') json_out(['error' => 'Type your name.'], 400);
        $players = race_players($code);
        if (count($players) >= RACE_MAX_PLAYERS) json_out(['error' => 'This race is full.'], 400);
        foreach ($players as $p) {
            if (mb_strtolower($p['name']) === mb_strtolower($name)) json_out(['error' => 'That name is taken in this race — pick another.'], 400);
        }
        $pid = bin2hex(random_bytes(6));
        $p = [
            'name' => $name, 'token' => bin2hex(random_bytes(16)), 'joined' => microtime(true),
            'streak' => 0, 'best' => 0, 'right' => 0, 'wrong' => 0, 'round' => $meta['round'],
            'q' => race_new_question($meta, null),
        ];
        if (!empty($meta['teams'])) $p['team'] = race_pick_team($players);
        if (($meta['mode'] ?? '') === 'speed') { $p['score'] = 0; $p['ans'] = new stdClass(); }
        race_save_player($code, $pid, $p);
        json_out(['pid' => $pid, 'token' => $p['token']]);

    case 'start':
    case 'restart':
        if ($method !== 'POST') break;
        host_or_fail($meta, $in);
        if ($action === 'restart') {
            // Same lesson and players, everyone back to 0.
            $meta['round']++;
            redis()->del(race_key($code, 'winner'));
            foreach (race_players($code) as $pid => $p) {
                $p = array_merge($p, ['streak' => 0, 'best' => 0, 'right' => 0, 'wrong' => 0, 'round' => $meta['round'],
                    'q' => race_new_question($meta, null)]);
                race_save_player($code, $pid, $p);
            }
        }
        if (($meta['mode'] ?? '') === 'speed') {
            if ($action === 'start' && $meta['status'] !== 'lobby') json_out(['ok' => true]); // double click
            foreach (race_players($code) as $pid => $p) {
                $p['score'] = 0;
                $p['ans'] = new stdClass();
                race_save_player($code, $pid, $p);
            }
            $meta['qs'] = speed_questions($meta);
            $meta['qi'] = 0;
            $meta['phase'] = 'question';
            $meta['qAt'] = microtime(true);
        }
        $meta['status'] = 'running';
        $meta['startedAt'] = time();
        unset($meta['finishedAt'], $meta['winner']);
        race_save_meta($meta);
        json_out(['ok' => true]);

    case 'next':
        if ($method !== 'POST') break;
        host_or_fail($meta, $in);
        if (($meta['mode'] ?? '') !== 'speed' || $meta['status'] !== 'running') json_out(['ok' => true]);
        if ($meta['phase'] === 'question') {
            $meta['phase'] = 'reveal'; // "show the answer" before the time is up
        } elseif ($meta['qi'] + 1 >= count($meta['qs'])) {
            $meta['status'] = 'finished';
            $meta['finishedAt'] = time();
            $players = race_players($code);
            $top = null;
            foreach ($players as $pid => $p) if ($top === null || ($p['score'] ?? 0) > ($players[$top]['score'] ?? 0)) $top = $pid;
            if (!empty($meta['teams'])) {
                $ts = race_team_standings($meta, $players);
                $top = 'team:' . ($ts[1]['score'] > $ts[0]['score'] ? 1 : 0);
            }
            $meta['winner'] = $top;
            if ($top !== null) {
                try { race_record_result($meta, $players, $top); } catch (Throwable $e) { error_log('race result: ' . $e->getMessage()); }
            }
        } else {
            $meta['qi']++;
            $meta['phase'] = 'question';
            $meta['qAt'] = microtime(true);
        }
        race_save_meta($meta);
        json_out(['ok' => true]);

    case 'state':
        $players = race_players($code);
        $meta = speed_maybe_reveal($meta, $players);
        $out = [
            'code' => $code,
            'mode' => $meta['mode'] ?? 'streak',
            'title' => $meta['title'],
            'dir' => $meta['dir'],
            'lesson' => $meta['lesson'],
            'target' => $meta['target'],
            'mix' => $meta['mix'],
            'words' => count($meta['words']),
            'status' => $meta['status'],
            'round' => $meta['round'],
            'winner' => $meta['winner'] ?? null,
            'players' => race_public_players($players),
            'sentences' => count($meta['sents'] ?? []),
        ];
        if (!empty($meta['teams'])) $out['teams'] = race_team_standings($meta, $players);
        $pid = (string)($in['pid'] ?? '');
        $isYou = $pid !== '' && isset($players[$pid]) && hash_equals($players[$pid]['token'], (string)($in['token'] ?? ''));
        if (($meta['mode'] ?? '') === 'speed') {
            $out['count'] = $meta['count'];
            $out['seconds'] = $meta['seconds'];
            if ($meta['status'] === 'running') {
                $qi = (string)$meta['qi'];
                $q = $meta['qs'][$meta['qi']];
                $out['qi'] = $meta['qi'];
                $out['phase'] = $meta['phase'];
                $out['remaining'] = max(0, (int)round(($meta['qAt'] + $meta['seconds'] - microtime(true)) * 1000));
                $out['question'] = race_public_question($meta, $q);
                $out['answered'] = count(array_filter($players, fn($p) => isset($p['ans'][$qi])));
                if ($meta['phase'] === 'reveal') {
                    $counts = array_fill(0, max(2, count($out['question']['options'])), 0);
                    foreach ($players as $p) {
                        if (!isset($p['ans'][$qi])) continue;
                        // order: [right, wrong]
                        $c = $q['type'] === 'order' ? ($p['ans'][$qi]['ok'] ? 0 : 1) : ($p['ans'][$qi]['c'] ?? -1);
                        if (isset($counts[$c])) $counts[$c]++;
                    }
                    $out['reveal'] = ['right' => $q['type'] === 'order' ? -1 : race_right_index($q), 'word' => race_answer_word($meta, $q), 'counts' => $counts];
                    $last = [];
                    foreach ($players as $id => $p) $last[$id] = $p['ans'][$qi]['p'] ?? 0;
                    foreach ($out['players'] as &$row) $row['last'] = $last[$row['id']] ?? 0;
                    unset($row);
                }
                if ($isYou) $out['yourAnswer'] = $players[$pid]['ans'][$qi] ?? null;
            }
            if ($isYou) $out['you'] = $pid;
        } elseif ($isYou) {
            $out['you'] = $pid;
            if ($meta['status'] === 'running') $out['question'] = race_public_question($meta, $players[$pid]['q']);
        }
        if (isset($in['host']) && hash_equals($meta['host'], (string)$in['host'])) $out['isHost'] = true;
        json_out($out);

    case 'answer':
        if ($method !== 'POST') break;
        [$pid, $p] = player_or_fail($code, $in);
        if ($meta['status'] !== 'running') json_out(['error' => 'The race is not running.', 'status' => $meta['status']], 409);
        if (($meta['mode'] ?? '') === 'speed') {
            $qi = (int)($in['n'] ?? -1);
            if ($qi !== $meta['qi'] || $meta['phase'] !== 'question') json_out(['late' => true]);
            $ans = (array)($p['ans'] ?? []);
            if (isset($ans[(string)$qi])) json_out(['accepted' => true]); // already answered
            $elapsed = microtime(true) - $meta['qAt'];
            if ($elapsed > $meta['seconds'] + 1) json_out(['late' => true]); // 1 s grace for slow phones
            $choice = (int)($in['choice'] ?? -1);
            $q = $meta['qs'][$qi];
            $ok = race_is_right($q, $choice, $meta, (array)($in['order'] ?? []));
            $pts = $ok ? speed_points($elapsed, $meta['seconds']) : 0;
            $ans[(string)$qi] = ['c' => $choice, 'ok' => $ok, 'ms' => (int)round($elapsed * 1000), 'p' => $pts];
            $p['ans'] = $ans;
            $p['score'] = ($p['score'] ?? 0) + $pts;
            $p[$ok ? 'right' : 'wrong']++;
            race_save_player($code, $pid, $p);
            speed_maybe_reveal($meta, race_players($code));
            json_out(['accepted' => true]);
        }
        $q = $p['q'];
        if ((int)($in['n'] ?? 0) !== $q['n']) {
            // A double tap or an old screen: just hand out the current question again.
            json_out(['stale' => true, 'question' => race_public_question($meta, $q), 'streak' => $p['streak']]);
        }
        $choice = (int)($in['choice'] ?? -1);
        $right = race_is_right($q, $choice, $meta, (array)($in['order'] ?? []));
        if ($right) {
            $p['streak']++;
            $p['right']++;
            $p['best'] = max($p['best'], $p['streak']);
        } else {
            $p['streak'] = 0;
            $p['wrong']++;
        }
        $p['q'] = race_new_question($meta, $q);
        race_save_player($code, $pid, $p);

        $won = false;
        $winnerId = $pid;
        $reached = $p['streak'] >= $meta['target'];
        $team = null;
        if (!empty($meta['teams'])) { // teams: the team's points count, not your streak
            $winnerId = 'team:' . (int)($p['team'] ?? 0);
            $team = race_team_standings($meta, race_players($code))[(int)($p['team'] ?? 0)];
            $reached = $team['points'] >= $team['goal'];
        }
        if ($reached && redis()->setnx(race_key($code, 'winner'), $winnerId)) {
            redis()->expire(race_key($code, 'winner'), RACE_TTL);
            $meta['status'] = 'finished';
            $meta['winner'] = $winnerId;
            $meta['finishedAt'] = time();
            race_save_meta($meta);
            $won = true;
            try { race_record_result($meta, race_players($code), $winnerId); } catch (Throwable $e) { error_log('race result: ' . $e->getMessage()); }
        }
        $word = race_answer_word($meta, $q);
        $chosen = isset($q['t']) || isset($q['s']) ? null : ($meta['words'][$q['o'][$choice] ?? $q['w']] ?? $word);
        json_out([
            'right' => $right,
            'word' => $word,
            'chosen' => $right ? null : $chosen,
            'chosenText' => !$right && isset($q['t']) ? ($q['t'][$choice] ?? null) : null,
            'team' => $team,
            'streak' => $p['streak'],
            'won' => $won,
            'status' => $meta['status'],
            'question' => $meta['status'] === 'running' ? race_public_question($meta, $p['q']) : null,
        ]);
}

json_out(['error' => 'unknown action'], 400);
