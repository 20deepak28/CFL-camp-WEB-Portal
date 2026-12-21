<?php
declare(strict_types=1);
const DB_PATH = __DIR__ . '/data/cfl_camp.sqlite';
const UPLOAD_DIR = __DIR__ . '/uploads';
const REPORT_WINDOW_DAYS = 7;
date_default_timezone_set('Asia/Kolkata');
function db(): PDO {
    static $p = null;
    if ($p) return $p;
    $p = new PDO('sqlite:' . DB_PATH, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $p->exec('PRAGMA busy_timeout=5000');
    $cols = $p->query('PRAGMA table_info(camps)')->fetchAll(PDO::FETCH_COLUMN, 1);
    $added = false;
    foreach (['others INTEGER DEFAULT 0', 'touchpoint TEXT', 'methods TEXT', 'other_topics TEXT', 'reopened INTEGER DEFAULT 0', 'reported_by_id TEXT', 'reported_by_name TEXT', 'reported_by_role TEXT', 'co_trainers TEXT', 'reopened_by TEXT', 'reopened_at TEXT'] as $c) {
        if (!in_array(explode(' ', $c)[0], $cols, true)) { $p->exec("ALTER TABLE camps ADD COLUMN $c"); if (str_starts_with($c, 'reported_by_id')) $added = true; }
    }
    // one-time backfill: camps already reported before this change were reported by their trainer
    if ($added) $p->exec("UPDATE camps SET reported_by_id=trainer_id, reported_by_name=trainer_name, reported_by_role='trainer' WHERE status='Done' AND COALESCE(source,'')<>'import'");
    merge_cfl_spellings($p);
    return $p;
}
// GHATTIYA / Ghatiya / "ghatiya cfl" are the same CFL: the key ignores case, the word CFL, spaces and doubled letters
function cfl_key(string $s): string {
    $s = preg_replace('/\bCFL\b|CENTER|CENTRE/', '', strtoupper($s));
    return preg_replace('/(.)\1+/', '$1', preg_replace('/[^A-Z]/', '', $s));
}
// Rewrites every spelling variant to ONE name in all tables. Preferred spelling = the official list, else the one the staff accounts use.
function merge_cfl_spellings(PDO $p): void {
    try {
        $official = ['INDORE', 'GHATIYA', 'KHACHROD', 'DEWAS', 'SONKATCH', 'BARWANI', 'NIWALI', 'CHHAIGAON MAKHAN', 'NALKHEDA', 'NISARPUR'];
        $tables = ['cfl_coordinators', 'block_coordinators', 'trainers', 'locations', 'camps'];
        $seen = [];   // key => [variant => [staffCount, totalCount]]
        foreach ($tables as $t) foreach ($p->query("SELECT cfl_name n, COUNT(*) c FROM $t WHERE COALESCE(cfl_name,'')<>'' GROUP BY cfl_name") as $r) {
            $k = cfl_key((string)$r['n']); if ($k === '') continue;
            $x = &$seen[$k][(string)$r['n']]; $x = $x ?? [0, 0];
            if ($t !== 'locations' && $t !== 'camps') $x[0] += (int)$r['c'];
            $x[1] += (int)$r['c']; unset($x);
        }
        $offKey = []; foreach ($official as $o) $offKey[cfl_key($o)] = $o;
        foreach ($seen as $k => $variants) {
            if (count($variants) < 2 && !(isset($offKey[$k]) && !isset($variants[$offKey[$k]]))) continue;
            if (isset($offKey[$k])) $canon = $offKey[$k];
            else { uasort($variants, fn($a, $b) => [$b[0], $b[1]] <=> [$a[0], $a[1]]); $canon = (string)array_key_first($variants); }
            foreach (array_keys($variants) as $v) {
                if ($v === $canon) continue;
                foreach ($tables as $t) {
                    $st = $p->prepare("UPDATE OR IGNORE $t SET cfl_name=? WHERE cfl_name=?"); $st->execute([$canon, $v]);
                }
                $p->prepare('DELETE FROM locations WHERE cfl_name=?')->execute([$v]);   // only rows that would have been exact duplicates of an existing village
            }
        }
    } catch (Throwable $ex) { error_log('cfl merge: ' . $ex->getMessage()); }
}
