<?php
/*
 * Word race API (see server/race.php). All calls: POST JSON {a: action, …}, or GET ?a=state&c=CODE.
 *   create  {dir, lesson, target, mix:{zh_py,zh_en,en_zh,en_py}}  → {code, host}
 *   join    {c, name}                                            → {pid, token}
 *   start   {c, host}          restart {c, host}
 *   state   {c, pid?, token?}  → race, standings, and your question when you're playing
 *   answer  {c, pid, token, n, choice}                           → right?, the word, your next question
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
    $mix = [];
    foreach (RACE_TYPES as $t) $mix[$t] = max(0, min(100, (int)($in['mix'][$t] ?? 0)));
    if (array_sum($mix) !== 100) json_out(['error' => 'The question mix must add up to 100%.'], 400);
    $meta = [
        'code' => race_new_code(),
        'host' => bin2hex(random_bytes(16)),
        'dir' => $dir,
        'lesson' => $lesson,
        'title' => $found['title'],
        'words' => $found['words'],
        'target' => $target,
        'mix' => $mix,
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
        $meta['status'] = 'running';
        $meta['startedAt'] = time();
        unset($meta['finishedAt'], $meta['winner']);
        race_save_meta($meta);
        json_out(['ok' => true]);

    case 'state':
        $players = race_players($code);
        $out = [
            'code' => $code,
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
        ];
        $pid = (string)($in['pid'] ?? '');
        if ($pid !== '' && isset($players[$pid]) && hash_equals($players[$pid]['token'], (string)($in['token'] ?? ''))) {
            $out['you'] = $pid;
            if ($meta['status'] === 'running') $out['question'] = race_public_question($meta, $players[$pid]['q']);
        }
        if (isset($in['host']) && hash_equals($meta['host'], (string)$in['host'])) $out['isHost'] = true;
        json_out($out);

    case 'answer':
        if ($method !== 'POST') break;
        [$pid, $p] = player_or_fail($code, $in);
        if ($meta['status'] !== 'running') json_out(['error' => 'The race is not running.', 'status' => $meta['status']], 409);
        $q = $p['q'];
        if ((int)($in['n'] ?? 0) !== $q['n']) {
            // A double tap or an old screen: just hand out the current question again.
            json_out(['stale' => true, 'question' => race_public_question($meta, $q), 'streak' => $p['streak']]);
        }
        $choice = (int)($in['choice'] ?? -1);
        $right = ($q['o'][$choice] ?? -1) === $q['w'];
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
        if ($p['streak'] >= $meta['target'] && redis()->setnx(race_key($code, 'winner'), $pid)) {
            redis()->expire(race_key($code, 'winner'), RACE_TTL);
            $meta['status'] = 'finished';
            $meta['winner'] = $pid;
            $meta['finishedAt'] = time();
            race_save_meta($meta);
            $won = true;
            try { race_record_result($meta, race_players($code), $pid); } catch (Throwable $e) { error_log('race result: ' . $e->getMessage()); }
        }
        $word = $meta['words'][$q['w']];
        $chosen = $meta['words'][$q['o'][$choice] ?? $q['w']] ?? $word;
        json_out([
            'right' => $right,
            'word' => $word,
            'chosen' => $right ? null : $chosen,
            'streak' => $p['streak'],
            'won' => $won,
            'status' => $meta['status'],
            'question' => $meta['status'] === 'running' ? race_public_question($meta, $p['q']) : null,
        ]);
}

json_out(['error' => 'unknown action'], 400);
