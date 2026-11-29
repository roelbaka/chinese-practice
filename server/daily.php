<?php
/*
 * 每日挑战 · Daily challenge (/daily/): every day the same 10 questions for everyone in a class,
 * on the words of the lessons that class has covered (= lessons with class notes). Signed-in
 * players get one try a day, checked and timed by the server, a place on the day and week
 * leaderboards and a streak for every day in a row they play. Others can play without a score.
 */
declare(strict_types=1);
require_once __DIR__ . '/race.php';

const DAILY_COUNT = 10;
const DAILY_TYPES = ['zh_en', 'en_zh', 'zh_py', 'zh_tone'];
const DAILY_CLASSES = [
    'beginners' => 'Beginners', 'improvers' => 'Improvers', 'hsk1' => 'HSK 1', 'hsk2' => 'HSK 2', 'hsk3' => 'HSK 3',
];

function daily_today(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('Europe/Amsterdam')))->format('Y-m-d');
}

function daily_table(): PDO
{
    $pdo = db();
    $pdo->exec('CREATE TABLE IF NOT EXISTS daily_attempts (
        user_id     TEXT NOT NULL,
        day         TEXT NOT NULL,              -- YYYY-MM-DD (Amsterdam)
        cls         TEXT NOT NULL,
        started_at  REAL NOT NULL,              -- unix time with fractions
        finished_at REAL,
        answers     TEXT NOT NULL DEFAULT \'{}\', -- JSON {index: {c, ok, ms}}
        correct     INTEGER NOT NULL DEFAULT 0,
        ms          INTEGER,                    -- thinking time, set when finished: the sum of the ms per answer
        shown       TEXT NOT NULL DEFAULT \'{}\', -- JSON {index: unix time the question was first shown}
        PRIMARY KEY (user_id, day, cls)
    )');
    static $migrated = false;
    if (!$migrated) { // tables from before the "shown" column
        $migrated = true;
        $cols = array_column($pdo->query('PRAGMA table_info(daily_attempts)')->fetchAll(), 'name');
        if (!in_array('shown', $cols, true)) $pdo->exec("ALTER TABLE daily_attempts ADD COLUMN shown TEXT NOT NULL DEFAULT '{}'");
    }
    return $pdo;
}

/** The covered lessons of a class (with class notes), or all of them if none have notes yet. */
function daily_lessons(string $cls, ?bool &$covered_only = null): array
{
    $all = [];
    $covered = [];
    foreach (glob("/srv/site/$cls/data/*.json") ?: [] as $file) {
        $id = basename($file, '.json');
        if (!preg_match('/^[a-z0-9-]{1,80}$/', $id)) continue;
        $json = json_decode((string)file_get_contents($file), true);
        if (!is_array($json)) continue;
        $all[] = $id;
        foreach (($json['data'] ?? []) as $sec) {
            if (str_starts_with((string)($sec['topic'] ?? ''), '课上要点')) { $covered[] = $id; break; }
        }
    }
    sort($all);
    sort($covered);
    $covered_only = (bool)$covered;
    return $covered ?: $all;
}

/**
 * Today's questions for a class: the same for every signed-in player (seeded by day and class).
 * Guests get their own set of the day, so playing signed out can't be used to look up answers.
 */
function daily_questions(string $cls, string $day, bool $guest = false): array
{
    static $cache = [];
    $key = "$cls|$day|" . ($guest ? 'guest' : 'player');
    if (isset($cache[$key])) return $cache[$key];

    $words = [];
    foreach (daily_lessons($cls) as $id) {
        foreach ((race_lesson_words($cls, $id)['words'] ?? []) as $w) $words[$w['zh']] = $w;
    }
    $words = array_values($words);
    $n = count($words);
    if ($n < 4) return $cache[$key] = [];

    mt_srand(crc32("daily|$day|$cls" . ($guest ? '|guest' : '')));
    $rand = fn(int $a, int $b) => mt_rand($a, $b);
    $shuffle = function (array $a) use ($rand): array {
        for ($i = count($a) - 1; $i > 0; $i--) { $j = $rand(0, $i); [$a[$i], $a[$j]] = [$a[$j], $a[$i]]; }
        return $a;
    };
    $picked = array_slice($shuffle(range(0, $n - 1)), 0, min(DAILY_COUNT, $n));
    $qs = [];
    foreach ($picked as $k => $w) {
        $type = DAILY_TYPES[$k % count(DAILY_TYPES)];
        [$from, $to] = RACE_FIELDS[$type];
        $word = $words[$w];
        if ($type === 'zh_tone') {
            $variants = race_tone_variants($word['py'], 3, $rand);
            if (count($variants) === 3) {
                $opts = $shuffle(array_merge([$word['py']], $variants));
                $qs[] = ['type' => $type, 'from' => $from, 'to' => $to, 'word' => $word, 'options' => $opts,
                    'right' => array_search($word['py'], $opts, true)];
                continue;
            }
            $type = 'zh_py';
            [$from, $to] = RACE_FIELDS[$type];
        }
        $opts = [$word[$to]];
        foreach ($shuffle(range(0, $n - 1)) as $i) {
            if (count($opts) >= 4) break;
            if (!in_array(mb_strtolower($words[$i][$to]), array_map('mb_strtolower', $opts), true)) $opts[] = $words[$i][$to];
        }
        $opts = $shuffle($opts);
        $qs[] = ['type' => $type, 'from' => $from, 'to' => $to, 'word' => $word, 'options' => $opts,
            'right' => array_search($word[$to], $opts, true)];
    }
    mt_srand(); // back to a random seed for anything else in this request
    return $cache[$key] = $qs;
}

/** A question as the page may see it before answering. */
function daily_public(array $q, int $i): array
{
    return ['i' => $i, 'type' => $q['type'], 'from' => $q['from'], 'to' => $q['to'],
        'prompt' => $q['word'][$q['from']], 'options' => $q['options']];
}

function daily_first_name(?string $name, string $email): string
{
    $first = trim(explode(' ', trim((string)$name))[0] ?? '');
    return $first !== '' ? mb_substr($first, 0, 20) : mb_substr(explode('@', $email)[0], 0, 12);
}

/** Days in a row (up to today, or up to yesterday if today isn't played yet) with a finished try. */
function daily_streak(string $userId): int
{
    $st = daily_table()->prepare('SELECT DISTINCT day FROM daily_attempts WHERE user_id = ? AND finished_at IS NOT NULL ORDER BY day DESC LIMIT 400');
    $st->execute([$userId]);
    $days = array_flip($st->fetchAll(PDO::FETCH_COLUMN));
    $d = new DateTimeImmutable(daily_today(), new DateTimeZone('Europe/Amsterdam'));
    if (!isset($days[$d->format('Y-m-d')])) $d = $d->modify('-1 day');
    $streak = 0;
    while (isset($days[$d->format('Y-m-d')])) { $streak++; $d = $d->modify('-1 day'); }
    return $streak;
}

/** Leaderboard rows for one day, or summed over the week of that day (Monday to Sunday). */
function daily_board(string $cls, string $day, bool $week): array
{
    if ($week) {
        $d = new DateTimeImmutable($day);
        $from = $d->modify('monday this week')->format('Y-m-d');
        $to = $d->modify('sunday this week')->format('Y-m-d');
        $st = daily_table()->prepare('SELECT a.user_id, u.name, u.email, SUM(a.correct) AS correct, SUM(a.ms) AS ms, COUNT(*) AS days
            FROM daily_attempts a JOIN users u ON u.id = a.user_id
            WHERE a.cls = ? AND a.day BETWEEN ? AND ? AND a.finished_at IS NOT NULL
            GROUP BY a.user_id ORDER BY correct DESC, ms ASC LIMIT 50');
        $st->execute([$cls, $from, $to]);
    } else {
        $st = daily_table()->prepare('SELECT a.user_id, u.name, u.email, a.correct, a.ms, 1 AS days
            FROM daily_attempts a JOIN users u ON u.id = a.user_id
            WHERE a.cls = ? AND a.day = ? AND a.finished_at IS NOT NULL
            ORDER BY a.correct DESC, a.ms ASC LIMIT 50');
        $st->execute([$cls, $day]);
    }
    $rows = [];
    foreach ($st as $r) {
        $rows[] = ['id' => substr(hash('sha256', $r['user_id']), 0, 10), 'name' => daily_first_name($r['name'], $r['email']),
            'right' => (int)$r['correct'], 'ms' => (int)$r['ms'], 'days' => (int)$r['days'], 'uid' => $r['user_id']];
    }
    return $rows;
}
