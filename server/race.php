<?php
/*
 * Word races (/race/): someone starts a race on a lesson's words, others join by QR code or code,
 * and the first to get TARGET answers right in a row wins; one wrong answer sets you back to 0.
 *
 * Everything lives in Redis (expires after RACE_TTL):
 *   race:{code}          meta JSON: lesson, words, target, question mix, status, host token, timestamps
 *   race:{code}:players  hash pid → player JSON (name, token, streak, best, right, wrong, question)
 *   race:{code}:winner   pid of the winner (SETNX, so there is exactly one)
 * The server picks the questions and checks the answers, so the options sent to a phone never
 * say which one is right. Finished races are written to SQLite (race_results) for the admin.
 */
declare(strict_types=1);
require_once __DIR__ . '/lib.php';

const RACE_TTL = 6 * 3600;
const RACE_TYPES = ['zh_py', 'zh_en', 'en_zh', 'en_py', 'zh_tone']; // prompt _ answer
const RACE_FIELDS = ['zh_py' => ['zh', 'py'], 'zh_en' => ['zh', 'en'], 'en_zh' => ['en', 'zh'], 'en_py' => ['en', 'py'],
    'zh_tone' => ['zh', 'py']]; // zh_tone: the options are the right pinyin with other tones
const RACE_CLASSES = ['beginners', 'improvers', 'hsk1', 'hsk2', 'hsk3'];
const RACE_MAX_PLAYERS = 60;
const RACE_WORD_SECTIONS = '/^(生词|词汇|新词|教室词汇|专名|专有名词)/u'; // same as nav.js "words"

function redis(): Redis
{
    static $r = null;
    if ($r) return $r;
    $r = new Redis();
    $r->connect('redis', 6379, 2.0);
    $r->auth(env('REDIS_PASSWORD'));
    return $r;
}

function race_key(string $code, string $suffix = ''): string
{
    return 'race:' . $code . ($suffix !== '' ? ':' . $suffix : '');
}

/** Codes without look-alikes (no 0/O, 1/I/L). */
function race_new_code(): string
{
    $alphabet = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
    for ($try = 0; $try < 20; $try++) {
        $code = '';
        for ($i = 0; $i < 4; $i++) $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        if (!redis()->exists(race_key($code))) return $code;
    }
    json_out(['error' => 'busy, try again'], 503);
}

function race_clean_code(mixed $c): string
{
    $c = strtoupper(trim((string)$c));
    return preg_match('/^[2-9A-Z]{4}$/', $c) ? $c : '';
}

/** The words of a lesson: every word section, unique by character, with pinyin and meaning. */
function race_lesson_words(string $dir, string $id): array
{
    if (!in_array($dir, RACE_CLASSES, true) || !preg_match('/^[a-z0-9-]{1,80}$/', $id)) return [];
    $file = "/srv/site/$dir/data/$id.json";
    $json = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
    if (!is_array($json)) return [];
    $words = [];
    foreach (($json['data'] ?? []) as $section) {
        if (!preg_match(RACE_WORD_SECTIONS, (string)($section['topic'] ?? ''))) continue;
        foreach (($section['items'] ?? []) as $it) {
            $zh = trim((string)($it['zh'] ?? ''));
            $py = trim((string)($it['py'] ?? ''));
            $en = trim((string)($it['en'] ?? ''));
            if ($zh === '' || $py === '' || $en === '' || isset($words[$zh])) continue;
            $words[$zh] = ['zh' => $zh, 'py' => $py, 'en' => $en];
        }
    }
    return ['title' => (string)($json['title'] ?? $id), 'words' => array_values($words)];
}

function race_meta(string $code): ?array
{
    $raw = redis()->get(race_key($code));
    return $raw ? json_decode($raw, true) : null;
}

function race_save_meta(array $meta): void
{
    redis()->setex(race_key($meta['code']), RACE_TTL, json_encode($meta, JSON_UNESCAPED_UNICODE));
}

function race_players(string $code): array
{
    $out = [];
    foreach ((redis()->hGetAll(race_key($code, 'players')) ?: []) as $pid => $json) {
        $p = json_decode($json, true);
        if (is_array($p)) $out[$pid] = $p;
    }
    return $out;
}

function race_save_player(string $code, string $pid, array $p): void
{
    $key = race_key($code, 'players');
    redis()->hSet($key, $pid, json_encode($p, JSON_UNESCAPED_UNICODE));
    redis()->expire($key, RACE_TTL);
}

/** Pick a question type by the creator's percentages. */
function race_pick_type(array $mix): string
{
    $roll = random_int(1, 100);
    $sum = 0;
    foreach (RACE_TYPES as $t) {
        $sum += (int)($mix[$t] ?? 0);
        if ($roll <= $sum) return $t;
    }
    return 'zh_en';
}

// ---- tones: the pinyin of a word with different tone marks ----
const RACE_TONE_VOWELS = [
    'a' => ['a', 'ā', 'á', 'ǎ', 'à'], 'e' => ['e', 'ē', 'é', 'ě', 'è'], 'i' => ['i', 'ī', 'í', 'ǐ', 'ì'],
    'o' => ['o', 'ō', 'ó', 'ǒ', 'ò'], 'u' => ['u', 'ū', 'ú', 'ǔ', 'ù'], 'ü' => ['ü', 'ǖ', 'ǘ', 'ǚ', 'ǜ'],
    'A' => ['A', 'Ā', 'Á', 'Ǎ', 'À'], 'E' => ['E', 'Ē', 'É', 'Ě', 'È'], 'O' => ['O', 'Ō', 'Ó', 'Ǒ', 'Ò'],
];

/** [base vowel, tone 1–4] for a tone-marked vowel, or null. */
function race_tone_of(string $ch): ?array
{
    foreach (RACE_TONE_VOWELS as $base => $forms) {
        $t = array_search($ch, $forms, true);
        if ($t !== false && $t > 0) return [$base, $t];
    }
    return null;
}

/**
 * Up to $count variants of a pinyin with other tones: every marked vowel (one per syllable) gets a
 * random tone, at least one differs. A word without marks gets one on its main vowel (a/e/ou rule).
 */
function race_tone_variants(string $py, int $count = 3, ?callable $rand = null): array
{
    $chars = mb_str_split($py);
    $marks = [];
    $sandhi = [];
    foreach ($chars as $i => $ch) {
        $tone = race_tone_of($ch);
        if (!$tone) continue;
        // 不 (bù/bú) and 一 (yī/yí/yì) change tone with what follows, so another tone there isn't
        // clearly wrong: leave those syllables alone in longer words.
        $prev = mb_strtolower($chars[$i - 1] ?? '');
        $next = mb_strtolower($chars[$i + 1] ?? '');
        $isBu = $tone[0] === 'u' && $prev === 'b' && !preg_match('/[a-zü]/u', mb_strtolower($chars[$i - 2] ?? '')) && $next !== 'n';
        $isYi = $tone[0] === 'i' && $prev === 'y' && !preg_match('/[a-zü]/u', mb_strtolower($chars[$i - 2] ?? '')) && $next !== 'n';
        if ($isBu || $isYi) $sandhi[] = $i; else $marks[] = $i;
    }
    if (!$marks && $sandhi) {
        // Just 不 or 一 on its own: vary it. In a longer word (一个 yí ge) every option is arguable,
        // so no tone question for it (the caller asks the plain pinyin instead).
        if (mb_strlen(trim($py)) > 2) return [];
        $marks = $sandhi;
    }
    if (!$marks && !$sandhi) { // neutral tone only: put a mark on the vowel that would carry it
        $lower = mb_strtolower($py);
        $pos = mb_strpos($lower, 'a');
        if ($pos === false) $pos = mb_strpos($lower, 'e');
        if ($pos === false && ($p = mb_strpos($lower, 'ou')) !== false) $pos = $p;
        if ($pos === false) for ($i = count($chars) - 1; $i >= 0; $i--) if (isset(RACE_TONE_VOWELS[$chars[$i]])) { $pos = $i; break; }
        if ($pos === false || !isset(RACE_TONE_VOWELS[$chars[$pos]])) return [];
        $marks = [$pos];
    }
    $out = [];
    for ($try = 0; $try < 60 && count($out) < $count; $try++) {
        $v = $chars;
        foreach ($marks as $i) {
            $base = race_tone_of($chars[$i])[0] ?? $chars[$i];
            $v[$i] = RACE_TONE_VOWELS[$base][($rand ?? 'random_int')(1, 4)];
        }
        $s = implode('', $v);
        if ($s !== $py && !in_array($s, $out, true)) $out[] = $s;
    }
    return $out;
}

/** A new question for a player: a word (not the previous one) and four options with distinct answers. */
function race_new_question(array $meta, ?array $prev): array
{
    $words = $meta['words'];
    $n = count($words);
    $type = race_pick_type($meta['mix']);
    [, $ans] = RACE_FIELDS[$type];
    do {
        $w = random_int(0, $n - 1);
    } while ($n > 1 && $prev && $w === ($prev['w'] ?? -1));

    if ($type === 'zh_tone') {
        $variants = race_tone_variants($words[$w]['py']);
        if ($variants) {
            $texts = array_merge([$words[$w]['py']], $variants);
            shuffle($texts);
            return ['n' => (($prev['n'] ?? 0) + 1), 'type' => $type, 'w' => $w,
                't' => $texts, 'r' => array_search($words[$w]['py'], $texts, true)];
        }
        $type = 'zh_py'; // no tones to play with: ask the plain pinyin instead
    }
    $options = [$w];
    $seen = [mb_strtolower($words[$w][$ans]) => true];
    $order = range(0, $n - 1);
    shuffle($order);
    foreach ($order as $i) {
        if (count($options) >= 4) break;
        $key = mb_strtolower($words[$i][$ans]);
        if (isset($seen[$key])) continue;
        $seen[$key] = true;
        $options[] = $i;
    }
    shuffle($options);
    return ['n' => (($prev['n'] ?? 0) + 1), 'type' => $type, 'w' => $w, 'o' => $options];
}

/** Which option of a question is the right one. */
function race_right_index(array $q): int
{
    return isset($q['t']) ? (int)$q['r'] : (int)array_search($q['w'], $q['o'], true);
}

function race_is_right(array $q, int $choice): bool
{
    return $choice === race_right_index($q);
}

// ---- speed round: everyone gets the same question at the same time; faster right = more points ----
const SPEED_MAX_POINTS = 1000;
const SPEED_MIN_POINTS = 500; // a right answer at the very last second

function speed_points(float $elapsed, int $seconds): int
{
    $share = max(0.0, min(1.0, $elapsed / max(1, $seconds)));
    return (int)round(SPEED_MAX_POINTS - (SPEED_MAX_POINTS - SPEED_MIN_POINTS) * $share);
}

/** The question set for a speed round: generated once at the start, the same for everybody. */
function speed_questions(array $meta): array
{
    $qs = [];
    $prev = null;
    for ($i = 0; $i < $meta['count']; $i++) {
        $prev = race_new_question($meta, $prev);
        $qs[] = $prev;
    }
    return $qs;
}

/** Move from "question" to "reveal" when time is up or everybody answered. Returns the (saved) meta. */
function speed_maybe_reveal(array $meta, array $players): array
{
    if (($meta['mode'] ?? '') !== 'speed' || $meta['status'] !== 'running' || $meta['phase'] !== 'question') return $meta;
    $qi = (string)$meta['qi'];
    $answered = count(array_filter($players, fn($p) => isset($p['ans'][$qi])));
    $timeUp = microtime(true) > $meta['qAt'] + $meta['seconds'];
    if ($timeUp || ($players && $answered >= count($players))) {
        $meta['phase'] = 'reveal';
        race_save_meta($meta);
    }
    return $meta;
}

/** What a phone may see of a question: the prompt and the option texts, not the answer. */
function race_public_question(array $meta, array $q): array
{
    [$from, $to] = RACE_FIELDS[$q['type']];
    $words = $meta['words'];
    return [
        'n' => $q['n'],
        'type' => $q['type'],
        'from' => $from,
        'to' => $to,
        'prompt' => $words[$q['w']][$from],
        'options' => isset($q['t']) ? $q['t'] : array_map(fn($i) => $words[$i][$to], $q['o']),
    ];
}

/** The standings everyone sees: no tokens, no questions. */
function race_public_players(array $players): array
{
    $list = [];
    foreach ($players as $pid => $p) {
        $list[] = [
            'id' => $pid,
            'name' => $p['name'],
            'streak' => $p['streak'],
            'best' => $p['best'],
            'right' => $p['right'],
            'wrong' => $p['wrong'],
            'joined' => $p['joined'],
            'score' => $p['score'] ?? 0,
        ];
    }
    usort($list, fn($a, $b) => [$b['streak'], $b['best'], $a['joined']] <=> [$a['streak'], $a['best'], $b['joined']]);
    return $list;
}

function race_record_result(array $meta, array $players, string $winner): void
{
    db()->exec('CREATE TABLE IF NOT EXISTS race_results (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        code        TEXT NOT NULL,
        lesson      TEXT NOT NULL,              -- dir/id
        title       TEXT NOT NULL,
        target      INTEGER NOT NULL,
        players     TEXT NOT NULL,              -- JSON standings at the finish
        winner      TEXT NOT NULL,
        started_at  INTEGER,
        finished_at INTEGER NOT NULL
    )');
    db()->prepare('INSERT INTO race_results (code, lesson, title, target, players, winner, started_at, finished_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([
            $meta['code'], $meta['dir'] . '/' . $meta['lesson'], $meta['title'], $meta['target'],
            json_encode(race_public_players($players), JSON_UNESCAPED_UNICODE),
            $players[$winner]['name'] ?? '', $meta['startedAt'] ?? null, time(),
        ]);
}
