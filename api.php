<?php
declare(strict_types=1);
require __DIR__ . '/config.php';
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
session_name('cflportal');   // own cookie name, so old portal cookies cannot clash
session_set_cookie_params(['path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS']) || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')]);
session_start();
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(24));

function out(array $d = [], int $c = 200): void { http_response_code($c); $d['ok'] = $d['ok'] ?? true; $d['csrf_token'] = $_SESSION['csrf']; echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); exit; }
function fail(string $m, int $c = 400): void { out(['ok' => false, 'error' => $m], $c); }
function q_all(string $s, array $p = []): array { $x = db()->prepare($s); $x->execute($p); return $x->fetchAll(); }
function q_one(string $s, array $p = []): ?array { $x = db()->prepare($s); $x->execute($p); return $x->fetch() ?: null; }
function q_run(string $s, array $p = []): int { $x = db()->prepare($s); $x->execute($p); return $x->rowCount(); }
function mob($s): string { $d = preg_replace('/\D+/', '', (string)$s); if (strlen($d) === 12 && str_starts_with($d, '91')) $d = substr($d, 2); elseif (strlen($d) === 11 && $d[0] === '0') $d = substr($d, 1); return $d; }
function up($s): string { return strtoupper(trim((string)$s)); }
function audit(string $act, string $type, string $tid, array $d = []): void { $u = $_SESSION['user'] ?? []; q_run('INSERT INTO audit_logs(actor_role,actor_id,action,target_type,target_id,details_json) VALUES(?,?,?,?,?,?)', [$u['role'] ?? '', $u['id'] ?? '', $act, $type, $tid, json_encode($d)]); }
function need(): array {
    $u = $_SESSION['user'] ?? null; if (!$u) fail('Please sign in.', 401);
    [$t, $c] = $u['role'] === 'coordinator' ? (!empty($u['scope_cfl']) ? ['cfl_coordinators', 'cc_id'] : ['admins', 'admin_id']) : ($u['role'] === 'trainer' ? ['trainers', 'trainer_id'] : ['block_coordinators', 'bc_id']);
    $r = q_one("SELECT is_active FROM $t WHERE $c=?", [$u['id']]);
    if (!$r || !(int)$r['is_active']) { unset($_SESSION['user']); fail('Account is deactivated.', 401); }
    return $u;
}
function admin(): array { $u = need(); if ($u['role'] !== 'coordinator') fail('Only Admins can do this.', 403); return $u; }
function acct(string $id): array { $p = up($id); if (str_starts_with($p, 'ADMIN')) return ['admins', 'admin_id']; return str_starts_with($p, 'BC-') ? ['block_coordinators', 'bc_id'] : (str_starts_with($p, 'CC-') ? ['cfl_coordinators', 'cc_id'] : ['trainers', 'trainer_id']); }
function mobile_taken(string $m, string $except = ''): bool {
    foreach ([['trainers', 'trainer_id'], ['block_coordinators', 'bc_id'], ['cfl_coordinators', 'cc_id'], ['admins', 'admin_id']] as [$t, $c])
        if (q_one("SELECT 1 FROM $t WHERE mobile_number=? AND $c<>?", [$m, $except])) return true;
    return false;
}
function user_taken(string $n): bool { foreach (['trainers', 'block_coordinators', 'cfl_coordinators', 'admins'] as $t) if (q_one("SELECT 1 FROM $t WHERE UPPER(username)=?", [$n])) return true; return false; }
function next_id(string $t, string $c, string $pre, int $pad): string { $n = (int)(q_one("SELECT MAX(CAST(SUBSTR($c,LENGTH(?)+2) AS INTEGER)) m FROM $t", [$pre])['m'] ?? 0); return $pre . '-' . str_pad((string)($n + 1), $pad, '0', STR_PAD_LEFT); }
function eff(array $r, string $today): array {
    if ($r['status'] === 'Planned' && !(int)($r['reopened'] ?? 0) && $r['camp_date'] < date('Y-m-d', strtotime("$today -" . REPORT_WINDOW_DAYS . ' days'))) $r['status'] = 'Locked';
    return $r;
}
function known_cfls(): array {
    $r = q_all('SELECT cfl_name FROM trainers UNION SELECT cfl_name FROM block_coordinators UNION SELECT cfl_name FROM cfl_coordinators UNION SELECT cfl_name FROM locations');
    return array_values(array_unique(array_filter(array_map(fn($x) => up($x['cfl_name'] ?? ''), $r))));
}
function cfl_known(string $c): bool { return $c !== '' && in_array(up($c), known_cfls(), true); }
function first_trainer_of(string $cfl): ?array { return q_one('SELECT trainer_id,name,cfl_name,district FROM trainers WHERE UPPER(cfl_name)=? AND is_active=1 ORDER BY trainer_id', [up($cfl)]); }
function cfl_district(string $cfl): string {
    foreach (['locations', 'trainers', 'block_coordinators', 'cfl_coordinators'] as $t) {
        $r = q_one("SELECT district FROM $t WHERE UPPER(cfl_name)=? AND COALESCE(district,'')<>'' LIMIT 1", [up($cfl)]);
        if ($r) return up($r['district']);
    }
    return '';
}
// one duplicate rule for plans and copies: same CFL + same date + same village, ignoring cancelled/postponed camps and who it is assigned to
function camp_dup(string $cfl, string $date, string $village, bool $import = false): bool {
    return (bool)q_one("SELECT 1 FROM camps WHERE UPPER(cfl_name)=? AND camp_date=? AND LOWER(TRIM(village_name))=? AND status NOT IN ('Cancelled','Postponed') AND " . ($import ? "source='import'" : "source<>'import'"), [up($cfl), $date, strtolower(trim($village))]);
}
function my_cfl(array $u): string { return up($u['scope_cfl'] ?? $u['cfl_name'] ?? ''); }
// head-office admins see every CFL; everyone else only camps of their own CFL
function in_my_cfl(array $u, array $camp): bool {
    if ($u['role'] === 'coordinator' && empty($u['scope_cfl'])) return true;
    $c = my_cfl($u); return $c !== '' && up($camp['cfl_name'] ?? '') === $c;
}
function save_photo(string $uri): string {
    if (!preg_match('#^data:image/(jpeg|png|webp);base64,(.+)$#s', $uri, $m)) fail('Photo must be a JPG, PNG or WebP image.');
    $bin = base64_decode($m[2], true);
    if ($bin === false || strlen($bin) > 6 * 1024 * 1024) fail('Photo is invalid or larger than 6 MB.');
    if (!@getimagesizefromstring($bin)) fail('Photo is not a valid image.');
    if (!is_dir(UPLOAD_DIR)) mkdir(UPLOAD_DIR, 0755, true);
    $n = date('Ymd') . '_' . bin2hex(random_bytes(8)) . '.' . ['jpeg' => 'jpg', 'png' => 'png', 'webp' => 'webp'][$m[1]];
    file_put_contents(UPLOAD_DIR . '/' . $n, $bin);
    return 'uploads/' . $n;
}
function trainer_by(?string $id, string $cfl = ''): ?array {
    if ($id) foreach ([['trainers', 'trainer_id'], ['cfl_coordinators', 'cc_id'], ['block_coordinators', 'bc_id']] as [$t, $c]) {
        $r = q_one("SELECT $c AS trainer_id,name,cfl_name,district FROM $t WHERE UPPER($c)=? OR UPPER(name)=?", [up($id), up($id)]);
        if ($r) return $r;
    }
    return $cfl !== '' ? q_one('SELECT trainer_id,name,cfl_name,district FROM trainers WHERE cfl_name=? AND is_active=1 ORDER BY trainer_id', [up($cfl)]) : null;
}
function new_camp(array $f): void {
    q_run('INSERT INTO camps(camp_id,trainer_id,trainer_name,cfl_name,district,block_name,village_name,gp_name,camp_date,venue,topics,total_attendees,male,female,others,status,source,created_at) VALUES(:camp_id,:trainer_id,:trainer_name,:cfl_name,:district,:block_name,:village_name,:gp_name,:camp_date,:venue,:topics,:total,:male,:female,:others,:status,:source,:now)', $f + [':now' => gmdate('c')]);
}

$in = json_decode((string)file_get_contents('php://input'), true) ?: [];
$action = (string)($_GET['action'] ?? $in['action'] ?? '');
$today = date('Y-m-d');
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !hash_equals($_SESSION['csrf'], (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $in['csrf_token'] ?? ''))) fail('Session expired. Refresh the page and try again.', 403);

    if ($action === 'session') out(['user' => $_SESSION['user'] ?? null, 'today' => $today]);
    if ($action === 'logout') { unset($_SESSION['user']); out(); }

    if ($action === 'login') {
        $role = strtolower((string)($in['role'] ?? 'trainer')); $id = up($in['identifier'] ?? ''); $pin = trim((string)($in['pin'] ?? '')); $m = mob($in['mobile'] ?? '');
        if ($m === '' && preg_match('/^[\d\s+\-]{10,14}$/', (string)($in['identifier'] ?? ''))) $m = mob($in['identifier']);
        if (preg_match('/^(TRN|BC|CC)-?(\d+)$/', $id, $mm)) $id = $mm[1] . '-' . $mm[2];   // TRN101 = TRN-101
        if ($id === '' && $m === '') fail('Enter your mobile number.');
        $key = ($id ?: $m) . '|' . ($_SERVER['REMOTE_ADDR'] ?? '');
        $bad = (int)q_one("SELECT COUNT(*) n FROM login_attempts WHERE login_key=? AND success=0 AND created_at>datetime('now','-15 minutes')", [$key])['n'];
        if ($bad >= 5) fail('Too many wrong attempts. Try again in 15 minutes.', 429);
        $found = null; $kind = '';
        $isAdmin = in_array($role, ['coordinator', 'admin'], true);
        $all = [['admins', 'admin_id', 'coordinator'], ['trainers', 'trainer_id', 'trainer'], ['block_coordinators', 'bc_id', 'block_coordinator'], ['cfl_coordinators', 'cc_id', 'cfl_coordinator']];
        $tables = $isAdmin ? [$all[0]] : ($role === 'trainer' ? [$all[1], $all[2], $all[3]] : $all);   // 'auto' searches every account type
        foreach ($tables as [$t, $c, $k]) {
            $r = q_one("SELECT * FROM $t WHERE UPPER($c)=:i OR UPPER(username)=:i OR (:m<>'' AND mobile_number=:m) LIMIT 1", [':i' => $id, ':m' => $m]);
            if ($r) { $found = $r; $kind = $k; $idc = $c; break; }
        }
        if (!$found || !password_verify($pin, $found['pin_hash'])) { q_run('INSERT INTO login_attempts(login_key,ip,success) VALUES(?,?,0)', [$key, $_SERVER['REMOTE_ADDR'] ?? '']); fail('Wrong mobile number or PIN. ' . max(0, 4 - $bad) . ' tries left.', 401); }
        if (!(int)$found['is_active']) fail('This account is deactivated. Contact your Admin.', 403);
        q_run('DELETE FROM login_attempts WHERE login_key=?', [$key]);
        session_regenerate_id(true);
        $lid = $found[$idc];
        $_SESSION['user'] = ['role' => $kind === 'cfl_coordinator' ? 'coordinator' : $kind, 'id' => $lid, 'login_id' => $lid, 'name' => $found['name'], 'cfl_name' => $found['cfl_name'] ?? '', 'district' => $found['district'] ?? '', 'mobile_number' => $found['mobile_number'] ?? ''];
        if ($kind === 'trainer') $_SESSION['user']['trainer_id'] = $lid;
        if ($kind === 'cfl_coordinator') $_SESSION['user'] += ['scope_cfl' => $found['cfl_name'], 'staff_role' => 'cfl_coordinator'];
        if ($kind === 'block_coordinator') $_SESSION['user'] += ['block_coordinator_id' => $lid, 'block_name' => $found['block_name']];
        out(['user' => $_SESSION['user']]);
    }

    $u = need();

    if ($action === 'update_profile') {   // every role: change own name, mobile or PIN (current PIN required)
        [$t, $c] = $u['role'] === 'coordinator' ? (!empty($u['scope_cfl']) ? ['cfl_coordinators', 'cc_id'] : ['admins', 'admin_id']) : ($u['role'] === 'trainer' ? ['trainers', 'trainer_id'] : ['block_coordinators', 'bc_id']);
        $row = q_one("SELECT * FROM $t WHERE $c=?", [$u['id']]);
        $key = 'PROFILE|' . $u['id'];
        $bad = (int)q_one("SELECT COUNT(*) n FROM login_attempts WHERE login_key=? AND success=0 AND created_at>datetime('now','-15 minutes')", [$key])['n'];
        if ($bad >= 5) fail('Too many wrong PIN attempts. Try again in 15 minutes.', 429);
        if (!password_verify(trim((string)($in['current_pin'] ?? '')), $row['pin_hash'])) {
            q_run('INSERT INTO login_attempts(login_key,ip,success) VALUES(?,?,0)', [$key, $_SERVER['REMOTE_ADDR'] ?? '']);
            fail('Your current PIN is wrong. ' . max(0, 4 - $bad) . ' tries left.', 401);
        }
        q_run('DELETE FROM login_attempts WHERE login_key=?', [$key]);
        $name = trim((string)($in['name'] ?? $row['name'])); $m = mob($in['mobile_number'] ?? $row['mobile_number']); $np = trim((string)($in['new_pin'] ?? ''));
        $nl = (int)preg_match_all('/./us', $name);
        if ($nl < 2 || $nl > 60) fail('Enter your full name.');
        if (!preg_match('/^\d{10}$/', $m)) fail('Enter a valid 10-digit mobile number.');
        if ($m !== $row['mobile_number'] && mobile_taken($m, $u['id'])) fail('This mobile number is already used by another account.', 409);
        if ($np !== '' && !preg_match('/^\d{4}$/', $np)) fail('New PIN must be exactly 4 digits.');
        if ($np !== '' && password_verify($np, $row['pin_hash'])) fail('New PIN must be different from your current PIN.');
        $set = ['name=?', 'mobile_number=?']; $p = [$name, $m];
        if ($np !== '') { $set[] = 'pin_hash=?'; $p[] = password_hash($np, PASSWORD_DEFAULT); }
        $p[] = $u['id'];
        q_run("UPDATE $t SET " . implode(',', $set) . " WHERE $c=?", $p);
        q_run('UPDATE camps SET trainer_name=? WHERE trainer_id=?', [$name, $u['id']]);
        q_run('UPDATE camps SET reported_by_name=? WHERE reported_by_id=?', [$name, $u['id']]);
        $_SESSION['user']['name'] = $name; $_SESSION['user']['mobile_number'] = $m;
        audit('UPDATE_PROFILE', 'account', $u['id'], ['name_changed' => $name !== $row['name'], 'mobile_changed' => $m !== $row['mobile_number'], 'pin_changed' => $np !== '']);
        out(['user' => $_SESSION['user']]);
    }

    if ($action === 'bootstrap') {
        $w = ['1=1', []];
        if ($u['role'] === 'trainer' || $u['role'] === 'block_coordinator') $w = ['cfl_name=?', [up($u['cfl_name'])]];   // whole own CFL
        if (!empty($u['scope_cfl'])) $w = ['cfl_name=?', [$u['scope_cfl']]];
        $wp = $u['role'] === 'trainer' ? ['trainer_id=?', [$u['trainer_id']]] : $w;   // "My Work" history stays personal for trainers
        $camps = array_map(fn($r) => eff($r, $today), q_all("SELECT * FROM camps WHERE source<>'import' AND {$w[0]} ORDER BY camp_date DESC,id DESC", $w[1]));
        $pw = q_all("SELECT camp_id,trainer_id,trainer_name,cfl_name,district,block_name,village_name,gp_name,camp_date,venue,topics,total_attendees,male,female,SUBSTR(camp_date,1,4) work_year FROM camps WHERE source='import' AND {$wp[0]} ORDER BY camp_date DESC", $wp[1]);
        $res = ['user' => $u, 'today' => $today, 'camps' => $camps, 'past_work' => $pw, 'block_coordinators' => [], 'trainers' => [], 'coordinators' => [], 'locations' => [], 'lock_days' => REPORT_WINDOW_DAYS];
        $res['team'] = [];
        if ($u['role'] !== 'coordinator') {
            $cf = up($u['cfl_name']);
            $res['team'] = array_merge(
                array_map(fn($r) => ['id' => $r['trainer_id'], 'name' => $r['name'], 'role' => 'trainer', 'mobile_number' => $r['mobile_number'], 'cfl_name' => $r['cfl_name']], q_all('SELECT trainer_id,name,mobile_number,cfl_name FROM trainers WHERE cfl_name=? AND is_active=1 ORDER BY name', [$cf])),
                array_map(fn($r) => ['id' => $r['bc_id'], 'name' => $r['name'], 'role' => 'block_coordinator', 'mobile_number' => $r['mobile_number'], 'cfl_name' => $r['cfl_name'], 'block_name' => $r['block_name']], q_all('SELECT bc_id,name,mobile_number,cfl_name,block_name FROM block_coordinators WHERE cfl_name=? AND is_active=1 ORDER BY name', [$cf]))
            );
            $res['team_admins'] = array_map(fn($r) => ['id' => $r['cc_id'], 'name' => $r['name'], 'role' => 'cfl_coordinator', 'mobile_number' => $r['mobile_number'], 'cfl_name' => $r['cfl_name']], q_all('SELECT cc_id,name,mobile_number,cfl_name FROM cfl_coordinators WHERE cfl_name=? AND is_active=1 ORDER BY name', [$cf]));
        }
        if ($u['role'] === 'coordinator') {
            $sc = $u['scope_cfl'] ?? ''; $cw = $sc ? ' WHERE cfl_name=?' : ''; $cp = $sc ? [$sc] : [];
            $res['trainers'] = array_map(fn($r) => ['id' => $r['trainer_id']] + array_diff_key($r, ['pin_hash' => 1]), q_all('SELECT * FROM trainers' . $cw . ' ORDER BY is_active DESC,trainer_id', $cp));
            $res['block_coordinators'] = array_map(fn($r) => ['id' => $r['bc_id'], 'block_coordinator_id' => $r['bc_id']] + array_diff_key($r, ['pin_hash' => 1]), q_all('SELECT * FROM block_coordinators' . $cw . ' ORDER BY is_active DESC,bc_id', $cp));
            $res['coordinators'] = array_map(fn($r) => ['id' => $r['cc_id'] ?? $r['admin_id'], 'login_id' => $r['cc_id'] ?? $r['admin_id']] + array_diff_key($r, ['pin_hash' => 1]), array_merge($sc ? [] : q_all('SELECT * FROM admins'), q_all('SELECT * FROM cfl_coordinators' . $cw, $cp)));
            $res['locations'] = q_all('SELECT * FROM locations' . ($sc ? ' WHERE cfl_name=?' : '') . ' ORDER BY district,cfl_name,block_name,village_name', $cp);
        }
        out($res);
    }

    if ($action === 'submit_camp') {
        $c = q_one('SELECT * FROM camps WHERE camp_id=?', [(string)($in['camp_id'] ?? '')]);
        if (!$c) fail('Camp not found.', 404);
        $c = eff($c, $today);
        // any trainer / block coordinator / admin of the camp's own CFL may report it; nobody else
        if (!in_my_cfl($u, $c)) fail('This camp belongs to another CFL. You can only report camps of your own CFL.', 403);
        $isAdm = $u['role'] === 'coordinator';
        if ($c['status'] === 'Locked' && !$isAdm) fail('This camp is locked. Ask your CFL Admin to reopen it.', 403);
        // first report wins: a camp already reported by a colleague is read-only for everyone except Admins
        if (!$isAdm && $c['status'] === 'Done' && !empty($c['reported_by_id']) && $c['reported_by_id'] !== $u['id'])
            fail('Already reported by ' . ($c['reported_by_name'] ?: 'a colleague') . '. Ask your CFL Admin to reopen it if a correction is needed.', 409);
        $st = (string)($in['status'] ?? 'Done');
        $status = in_array($st, ['Planned', 'Done', 'Cancelled', 'Postponed'], true) ? $st : 'Done';
        $m = max(0, (int)($in['male'] ?? 0)); $f = max(0, (int)($in['female'] ?? 0)); $o = max(0, (int)($in['others'] ?? 0));
        $date = $isAdm && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($in['camp_date'] ?? '')) ? $in['camp_date'] : $c['camp_date'];
        $photo = $c['photo_path'];
        if (!empty($in['photo']) && str_starts_with((string)$in['photo'], 'data:')) $photo = save_photo($in['photo']);
        if ($status === 'Done') {
            if ($date > $today) fail('A future camp cannot be marked Done.');
            if ($m + $f + $o <= 0) fail('Enter the number of attendees.');
            if (!$photo) fail('Add a camp photo before submitting.');
        }
        $tid = $c['trainer_id']; $tn = $c['trainer_name'];
        if ($isAdm && !empty($in['trainer_id'])) {
            $t = trainer_by($in['trainer_id']);
            if ($t && up($t['cfl_name']) !== up($c['cfl_name'])) fail('The trainer must belong to the same CFL as the camp.', 403);
            if ($t) { $tid = $t['trainer_id']; $tn = $t['name']; }
        } elseif ($isAdm && array_key_exists('trainer_id', $in) && trim((string)$in['trainer_id']) === '') { $tid = ''; $tn = ''; }   // trainer is optional
        // who reported it: stays with the first reporter unless the camp was not Done before (new or reopened)
        $rid = $c['reported_by_id'] ?? null; $rn = $c['reported_by_name'] ?? null; $rr = $c['reported_by_role'] ?? null;
        if ($status === 'Done' && ($c['status'] !== 'Done' || empty($rid))) {
            $rid = $u['id']; $rn = $u['name']; $rr = $isAdm ? (!empty($u['scope_cfl']) ? 'cfl_admin' : 'admin') : $u['role'];
        }
        // co-trainers: other people of the same CFL who ran the camp together (optional, max 6)
        $co = $c['co_trainers'] ?? null;
        if (array_key_exists('co_trainers', $in) && is_array($in['co_trainers'])) {
            $list = [];
            foreach (array_slice($in['co_trainers'], 0, 6) as $x) {
                $x = up($x);
                if ($x === '' || $x === up($tid)) continue;
                $t = trainer_by($x);
                if ($t && $t['trainer_id'] === $x && up($t['cfl_name']) === up($c['cfl_name'])) $list[$x] = ['id' => $x, 'name' => $t['name']];
            }
            $co = json_encode(array_values($list), JSON_UNESCAPED_UNICODE);
        }
        q_run('UPDATE camps SET status=?,camp_date=?,trainer_id=?,trainer_name=?,male=?,female=?,others=?,total_attendees=?,venue=?,touchpoint=?,topics=?,methods=?,other_topics=?,photo_path=?,reopened=0,submitted_at=?,reported_by_id=?,reported_by_name=?,reported_by_role=?,co_trainers=? WHERE camp_id=?',
            [$status, $date, $tid, $tn, $m, $f, $o, $m + $f + $o, trim((string)($in['venue'] ?? '')), (string)($in['touchpoint'] ?? ''), (string)($in['topics'] ?? ''), (string)($in['methods'] ?? ''), trim((string)($in['other_topics'] ?? '')), $photo, $status === 'Done' ? gmdate('c') : null, $rid, $rn, $rr, $co, $c['camp_id']]);
        audit('SUBMIT_CAMP', 'camp', $c['camp_id'], ['status' => $status, 'total' => $m + $f + $o, 'reported_by' => $rid]);
        out(['camp_id' => $c['camp_id']]);
    }

    if ($u['role'] !== 'coordinator') fail('Only Admins can do this.', 403);
    $scope = (string)($u['scope_cfl'] ?? '');
    // CFL Admins control the plan and people of their own CFL; head-office Admins control everything
    $cflOk = ['reopen_camp', 'add_camp', 'publish_plan', 'update_camp_plan', 'cancel_camp', 'copy_plan', 'add_trainer', 'add_block_coordinator', 'set_trainer_active', 'update_trainer_mobile', 'reset_trainer_pin', 'add_location', 'update_location', 'delete_location'];
    if ($scope !== '' && !in_array($action, $cflOk, true)) fail('Only head-office Admins can do this.', 403);

    if ($action === 'update_name') {   // head-office Admins only (CFL Admins are blocked by the check above): correct the name of any account
        $id = up($in['account_id'] ?? ''); $name = trim(preg_replace('/\s+/u', ' ', (string)($in['name'] ?? '')));
        [$t, $c] = str_starts_with($id, 'ADMIN') ? ['admins', 'admin_id'] : acct($id);
        $acc = q_one("SELECT name FROM $t WHERE $c=?", [$id]);
        if (!$acc) fail('Account not found.', 404);
        $nl = (int)preg_match_all('/./us', $name);
        if ($nl < 2 || $nl > 60) fail('Enter the full name (2 to 60 characters).');
        q_run("UPDATE $t SET name=? WHERE $c=?", [$name, $id]);
        q_run('UPDATE camps SET trainer_name=? WHERE trainer_id=?', [$name, $id]);          // old camps show the corrected name too
        q_run('UPDATE camps SET reported_by_name=? WHERE reported_by_id=?', [$name, $id]);
        audit('UPDATE_NAME', 'account', $id, ['from' => $acc['name'], 'to' => $name]); out(['name' => $name]);
    }
    if ($action === 'add_admin') {   // only the main head-office Admins (ADMIN01 / ADMIN02) can add another head-office Admin
        if (!in_array(up($u['id']), ['ADMIN01', 'ADMIN02'], true)) fail('Only the main Admins can add an Admin.', 403);
        $name = trim(preg_replace('/\s+/u', ' ', (string)($in['name'] ?? ''))); $m = mob($in['mobile_number'] ?? ''); $pin = trim((string)($in['pin'] ?? ''));
        $nl = (int)preg_match_all('/./us', $name);
        if ($nl < 2 || $nl > 60) fail('Enter the full name (2 to 60 characters).');
        if (!preg_match('/^\d{10}$/', $m)) fail('A valid 10-digit mobile number is required.');
        if (!preg_match('/^\d{4}$/', $pin)) fail('PIN must be exactly 4 digits.');
        if (mobile_taken($m)) fail('This mobile number is already used by another account.', 409);
        $n = (int)(q_one("SELECT MAX(CAST(SUBSTR(admin_id,6) AS INTEGER)) m FROM admins")['m'] ?? 0) + 1;
        $id = 'ADMIN' . str_pad((string)$n, 2, '0', STR_PAD_LEFT);
        if (user_taken($id)) fail('This Admin ID already exists.', 409);
        q_run('INSERT INTO admins(admin_id,username,name,mobile_number,pin_hash,created_at) VALUES(?,?,?,?,?,?)', [$id, $id, $name, $m, password_hash($pin, PASSWORD_DEFAULT), gmdate('c')]);
        audit('ADD_ADMIN', 'account', $id, ['name' => $name]); out(['admin_id' => $id]);
    }
    if ($action === 'data_check') {
        $known = known_cfls();
        $by = q_all("SELECT cfl_name, COUNT(*) n FROM camps WHERE source<>'import' GROUP BY cfl_name");
        $unknown = array_values(array_filter($by, fn($x) => !in_array(up($x['cfl_name']), $known, true)));
        $mm = q_all("SELECT c.camp_id,c.camp_date,c.village_name,c.cfl_name,c.status,c.trainer_name,t.cfl_name AS trainer_cfl FROM camps c JOIN trainers t ON t.trainer_id=c.trainer_id WHERE c.source<>'import' AND UPPER(t.cfl_name)<>UPPER(c.cfl_name) ORDER BY c.camp_date DESC");
        out(['known_cfls' => $known, 'unknown_cfls' => $unknown, 'mismatch_count' => count($mm), 'mismatch_open' => count(array_filter($mm, fn($x) => $x['status'] !== 'Done')), 'mismatch_sample' => array_slice($mm, 0, 12)]);
    }
    if ($action === 'rename_cfl') {   // fix camps saved under a misspelt CFL name (only unknown names can be renamed)
        $from = up($in['from'] ?? ''); $to = up($in['to'] ?? '');
        if ($from === '' || $to === '' || $from === $to) fail('Choose the wrong name and the correct CFL.');
        if (cfl_known($from)) fail('That is a valid CFL name. Only unknown names can be renamed.');
        if (!cfl_known($to)) fail('The correct CFL does not exist.');
        $n = q_run('UPDATE camps SET cfl_name=? WHERE UPPER(cfl_name)=?', [$to, $from]);
        audit('RENAME_CFL', 'camp', '', ['from' => $from, 'to' => $to, 'camps' => $n]); out(['renamed' => $n]);
    }
    if ($action === 'fix_trainer_mismatch') {   // give camps to a trainer of the camp's own CFL
        $rows = q_all("SELECT c.camp_id,c.cfl_name,c.trainer_id,c.reported_by_id FROM camps c JOIN trainers t ON t.trainer_id=c.trainer_id WHERE c.source<>'import' AND UPPER(t.cfl_name)<>UPPER(c.cfl_name)");
        $fixed = 0; $none = 0; $cleared = 0;
        db()->beginTransaction();
        foreach ($rows as $r) {
            $new = first_trainer_of((string)$r['cfl_name']);
            if (!$new) { $none++; $new = ['trainer_id' => '', 'name' => '']; }   // the CFL has no trainer: it runs on its BCs and CFL Admin
            $clear = (string)$r['reported_by_id'] === (string)$r['trainer_id'];   // reporter was only filled in from the wrong planned trainer
            q_run('UPDATE camps SET trainer_id=?,trainer_name=?' . ($clear ? ',reported_by_id=NULL,reported_by_name=NULL,reported_by_role=NULL' : '') . ' WHERE camp_id=?', [$new['trainer_id'], $new['name'], $r['camp_id']]);
            $fixed++; if ($clear) $cleared++;
        }
        db()->commit();
        audit('FIX_TRAINER_MISMATCH', 'camp', '', ['fixed' => $fixed, 'no_trainer' => $none, 'reporter_cleared' => $cleared]);
        out(['fixed' => $fixed, 'no_trainer_in_cfl' => $none, 'reporter_cleared' => $cleared]);
    }
    if ($action === 'update_camp_plan') {
        $c = q_one('SELECT * FROM camps WHERE camp_id=?', [(string)($in['camp_id'] ?? '')]);
        if (!$c || ($scope !== '' && up($c['cfl_name']) !== up($scope))) fail('Camp not found.', 404);
        if ($c['status'] === 'Done') fail('A reported camp cannot be rescheduled. Reopen it first.');
        $pick = fn(string $k, string $d): string => array_key_exists($k, $in) ? trim((string)$in[$k]) : $d;
        $d = $pick('camp_date', $c['camp_date']); $v = $pick('village_name', $c['village_name']);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || $v === '') fail('Date and village are required.');
        $tid = $c['trainer_id']; $tn = $c['trainer_name'];
        if (array_key_exists('trainer_id', $in)) {
            if (trim((string)$in['trainer_id']) === '') { $tid = ''; $tn = ''; }   // trainer is optional
            else {
                $t = trainer_by($in['trainer_id']);
                if (!$t) fail('Trainer not found.', 404);
                if (up($t['cfl_name']) !== up($c['cfl_name'])) fail('Trainer must belong to the same CFL as the camp.', 403);
                $tid = $t['trainer_id']; $tn = $t['name'];
            }
        }
        q_run('UPDATE camps SET camp_date=?,village_name=?,gp_name=?,block_name=?,venue=?,trainer_id=?,trainer_name=? WHERE camp_id=?',
            [$d, $v, $pick('gp_name', (string)$c['gp_name']), $pick('block_name', (string)$c['block_name']), $pick('venue', (string)$c['venue']), $tid, $tn, $c['camp_id']]);
        audit('UPDATE_CAMP_PLAN', 'camp', $c['camp_id'], ['from' => $c['camp_date'], 'to' => $d, 'trainer' => $tid]);
        out(['camp_id' => $c['camp_id']]);
    }
    if ($action === 'copy_plan') {   // copy one month's plan of a CFL into another month (same day numbers; Admin can adjust dates afterwards)
        $fm = (string)($in['from_month'] ?? ''); $tm = (string)($in['to_month'] ?? '');
        if (!preg_match('/^\\d{4}-\\d{2}$/', $fm) || !preg_match('/^\\d{4}-\\d{2}$/', $tm) || $fm === $tm) fail('Choose two different months.');
        $cfl = $scope !== '' ? $scope : up($in['cfl'] ?? '');
        if ($cfl === '') fail('Choose a CFL.');
        $src = q_all("SELECT * FROM camps WHERE source<>'import' AND cfl_name=? AND SUBSTR(camp_date,1,7)=? AND status NOT IN ('Cancelled','Postponed') ORDER BY camp_date", [$cfl, $fm]);
        if (!$src) fail('No camps found in that month for this CFL.', 404);
        $dim = (int)date('t', strtotime($tm . '-01')); $n = (int)q_one('SELECT COALESCE(MAX(id),0) n FROM camps')['n']; $ins = 0; $dup = 0;
        db()->beginTransaction();
        foreach ($src as $r) {
            $d = sprintf('%s-%02d', $tm, min((int)substr($r['camp_date'], 8, 2), $dim));
            if (camp_dup((string)$r['cfl_name'], $d, (string)$r['village_name'])) { $dup++; continue; }
            $n++;
            new_camp([':camp_id' => 'CMP-' . str_pad((string)$n, 6, '0', STR_PAD_LEFT), ':trainer_id' => $r['trainer_id'], ':trainer_name' => $r['trainer_name'], ':cfl_name' => $r['cfl_name'], ':district' => $r['district'], ':block_name' => $r['block_name'], ':village_name' => $r['village_name'], ':gp_name' => $r['gp_name'], ':camp_date' => $d, ':venue' => $r['venue'], ':topics' => '', ':total' => 0, ':male' => 0, ':female' => 0, ':others' => 0, ':status' => 'Planned', ':source' => 'plan']);
            $ins++;
        }
        db()->commit();
        audit('COPY_PLAN', 'camp', '', ['cfl' => $cfl, 'from' => $fm, 'to' => $tm, 'inserted' => $ins, 'duplicates' => $dup]);
        out(['inserted' => $ins, 'duplicates_skipped' => $dup]);
    }
    if ($action === 'cancel_camp') {
        $c = q_one('SELECT * FROM camps WHERE camp_id=?', [(string)($in['camp_id'] ?? '')]);
        if (!$c || ($scope !== '' && up($c['cfl_name']) !== up($scope))) fail('Camp not found.', 404);
        if ($c['status'] === 'Done') fail('A reported camp cannot be cancelled. Reopen it first.');
        $st = ($in['status'] ?? 'Cancelled') === 'Postponed' ? 'Postponed' : 'Cancelled';
        q_run('UPDATE camps SET status=?,reopened=0 WHERE camp_id=?', [$st, $c['camp_id']]);
        audit('CANCEL_CAMP', 'camp', $c['camp_id'], ['status' => $st, 'reason' => trim((string)($in['reason'] ?? ''))]);
        out(['camp_id' => $c['camp_id']]);
    }

    if ($action === 'reopen_camp') {
        $id = (string)($in['camp_id'] ?? '');
        if (!q_run("UPDATE camps SET reopened=1,status='Planned',reopened_by=?,reopened_at=? WHERE camp_id=?" . ($scope !== '' ? ' AND cfl_name=?' : ''), $scope !== '' ? [$u['name'], gmdate('c'), $id, $scope] : [$u['name'], gmdate('c'), $id])) fail('Camp not found.', 404);
        audit('REOPEN_CAMP', 'camp', $id); out();
    }
    if ($action === 'add_camp') {
        $d = (string)($in['camp_date'] ?? ''); $v = trim((string)($in['village_name'] ?? ''));
        if ($scope !== '') $in['cfl_name'] = $scope;
        $cflIn = up($in['cfl_name'] ?? ''); $t = null; $tid = trim((string)($in['trainer_id'] ?? ''));
        if ($tid !== '') {   // the trainer is optional: a CFL without trainers runs on its Block Coordinators and CFL Admin
            $t = trainer_by($tid);
            if (!$t) fail('Trainer not found.', 404);
            if ($cflIn === '') $cflIn = up($t['cfl_name']);
            if (up($t['cfl_name']) !== $cflIn) fail('That trainer belongs to a different CFL.');
        }
        if (!cfl_known($cflIn)) fail('Choose a valid CFL.');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || $v === '') fail('Date and village are required.');
        $id = 'CMP-' . str_pad((string)((int)q_one('SELECT COALESCE(MAX(id),0)+1 n FROM camps')['n']), 6, '0', STR_PAD_LEFT);
        new_camp([':camp_id' => $id, ':trainer_id' => $t['trainer_id'] ?? '', ':trainer_name' => $t['name'] ?? '', ':cfl_name' => $cflIn, ':district' => up($in['district'] ?? '') ?: ($t['district'] ?? '') ?: cfl_district($cflIn), ':block_name' => trim((string)($in['block_name'] ?? '')), ':village_name' => $v, ':gp_name' => trim((string)($in['gp_name'] ?? '')), ':camp_date' => $d, ':venue' => trim((string)($in['venue'] ?? '')), ':topics' => '', ':total' => 0, ':male' => 0, ':female' => 0, ':others' => 0, ':status' => 'Planned', ':source' => 'manual']);
        audit('ADD_CAMP', 'camp', $id); out(['camp_id' => $id]);
    }
    if ($action === 'publish_plan' || $action === 'import_past_work') {
        $rows = is_array($in['rows'] ?? null) ? $in['rows'] : [];
        $isPlan = $action === 'publish_plan';
        if ($scope !== '' && !$isPlan) fail('Only head-office Admins can import past work.', 403);
        $from = (string)($in['from'] ?? ''); $to = (string)($in['to'] ?? ''); $mode = (string)($in['mode'] ?? 'add_new');
        $ranged = preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to);
        $n = (int)q_one('SELECT COALESCE(MAX(id),0) n FROM camps')['n']; $ins = 0; $dup = 0; $outr = 0; $other = 0; $unk = 0;
        db()->beginTransaction();
        if ($isPlan && $ranged && $mode === 'replace_unreported') {
            $cf = array_values(array_unique(array_map(fn($r) => up($r['cfl'] ?? ''), $rows)));
            if ($scope !== '') $cf = [$scope];
            if ($cf) q_run("DELETE FROM camps WHERE status='Planned' AND source<>'import' AND camp_date BETWEEN ? AND ? AND cfl_name IN (" . implode(',', array_fill(0, count($cf), '?')) . ')', array_merge([$from, $to], $cf));
        }
        foreach ($rows as $r) {
            if (!empty($r['skip'])) continue;
            $rc = up($r['cfl'] ?? '');
            if ($scope !== '' && $rc !== up($scope)) { $other++; continue; }
            $d = (string)($r['date'] ?? $r['camp_date'] ?? ''); $v = trim((string)($r['village'] ?? ''));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || $v === '') continue;
            if ($isPlan && $ranged && ($d < $from || $d > $to)) { $outr++; continue; }
            // the trainer is optional; if one is named it must belong to the same CFL as the row
            $t = null; $given = trim((string)($r['trainerId'] ?? ''));
            if ($given !== '') $t = trainer_by($given);
            elseif (!$isPlan && trim((string)($r['trainerName'] ?? '')) !== '') $t = trainer_by((string)$r['trainerName']);
            if ($isPlan) {   // a plan row must belong to a real CFL
                if (!cfl_known($rc)) { $unk++; continue; }
                if ($t && up($t['cfl_name']) !== $rc) $t = null;
            } else {
                if ($rc === '') $rc = up($t['cfl_name'] ?? '');
                if ($rc === '') continue;
            }
            $times = $isPlan ? max(1, min(10, (int)($r['numCamps'] ?? 1))) : 1;
            if ($times === 1 && camp_dup($rc, $d, $v, !$isPlan)) { $dup++; continue; }
            for ($k = 0; $k < $times; $k++) {
                $n++; $m = (int)($r['m'] ?? 0); $f = (int)($r['f'] ?? 0); $o = (int)($r['others'] ?? 0);
                new_camp([':camp_id' => ($isPlan ? 'CMP-' : 'IMP-') . str_pad((string)$n, 6, '0', STR_PAD_LEFT), ':trainer_id' => $t['trainer_id'] ?? '', ':trainer_name' => $t['name'] ?? trim((string)($r['trainerName'] ?? '')), ':cfl_name' => $rc, ':district' => up($r['district'] ?? '') ?: ($t['district'] ?? '') ?: cfl_district($rc), ':block_name' => trim((string)($r['block'] ?? '')), ':village_name' => $v, ':gp_name' => trim((string)($r['gp'] ?? '')), ':camp_date' => $d, ':venue' => trim((string)($r['venue'] ?? '')), ':topics' => (string)($r['topic'] ?? ''), ':total' => $isPlan ? 0 : (int)($r['total'] ?? $m + $f + $o), ':male' => $m, ':female' => $f, ':others' => $o, ':status' => $isPlan ? 'Planned' : 'Done', ':source' => $isPlan ? 'plan' : 'import']);
                $ins++;
            }
        }
        db()->commit();
        audit(strtoupper($action), 'camp', '', ['inserted' => $ins, 'duplicates' => $dup, 'out_of_range' => $outr, 'mode' => $mode]);
        out($isPlan ? ['inserted' => $ins, 'duplicates_skipped' => $dup, 'out_of_range_skipped' => $outr, 'other_cfl_skipped' => $other, 'unknown_cfl_skipped' => $unk] : ['imported' => $ins, 'duplicates_skipped' => $dup]);
    }

    if ($action === 'add_trainer' || $action === 'add_block_coordinator') {
        $bc = $action === 'add_block_coordinator';
        $name = trim((string)($in['name'] ?? '')); $pin = trim((string)($in['pin'] ?? '')); $m = mob($in['mobile_number'] ?? '');
        $cfl = up($in['cfl'] ?? $in['cfl_name'] ?? ''); $dist = up($in['district'] ?? '') ?: 'INDORE'; $blk = trim((string)($in['block_name'] ?? ''));
        if ($scope !== '') { $cfl = $scope; $dist = up($u['district'] ?? '') ?: $dist; }
        $id = $bc ? next_id('block_coordinators', 'bc_id', 'BC', 3) : next_id('trainers', 'trainer_id', 'TRN', 3);
        $user = up($in['username'] ?? '') ?: ($bc ? str_replace('-', '', $id) : up(preg_replace('/[^A-Za-z0-9]/', '', $name)));
        if ($name === '' || $cfl === '' || ($bc && $blk === '')) fail($bc ? 'Name, CFL and Block are required.' : 'Name and CFL are required.');
        if (!preg_match('/^\d{4}$/', $pin)) fail('PIN must be exactly 4 digits.');
        if (!preg_match('/^\d{10}$/', $m)) fail('A valid 10-digit mobile number is required.');
        if (mobile_taken($m)) fail('This mobile number is already used by another account.', 409);
        if (user_taken($user)) fail('This username is already taken.', 409);
        $h = password_hash($pin, PASSWORD_DEFAULT); $now = gmdate('c');
        if ($bc) q_run('INSERT INTO block_coordinators(bc_id,username,name,mobile_number,cfl_name,district,block_name,pin_hash,created_at) VALUES(?,?,?,?,?,?,?,?,?)', [$id, $user, $name, $m, $cfl, $dist, $blk, $h, $now]);
        else q_run('INSERT INTO trainers(trainer_id,username,name,mobile_number,cfl_name,district,pin_hash,created_at) VALUES(?,?,?,?,?,?,?,?)', [$id, $user, $name, $m, $cfl, $dist, $h, $now]);
        audit(strtoupper($action), 'account', $id, ['name' => $name]);
        out([$bc ? 'bc_id' : 'trainer_id' => $id, 'username' => $user]);
    }
    if (in_array($action, ['set_trainer_active', 'update_trainer_mobile', 'reset_trainer_pin', 'remove_account'], true)) {
        $id = up($in['trainer_id'] ?? $in['account_id'] ?? ''); [$t, $c] = acct($id);
        $mainAdm = in_array(up($u['id']), ['ADMIN01', 'ADMIN02'], true);
        $acc = $t === 'admins' ? q_one("SELECT '' AS cfl_name FROM admins WHERE $c=?", [$id]) : q_one("SELECT cfl_name FROM $t WHERE $c=?", [$id]);
        if (!$acc) fail('Account not found.', 404);
        if ($t === 'admins' && !$mainAdm) fail('Only the main Admins can manage Admin accounts.', 403);
        if ($scope !== '' && ($t === 'admins' || $t === 'cfl_coordinators' || up($acc['cfl_name']) !== up($scope))) fail('You can only manage accounts of your own CFL.', 403);
        $protected = in_array($id, ['ADMIN01', 'ADMIN02'], true) || $id === up($u['id']);   // the main Admins and yourself can never be deactivated or removed here
        if ($action === 'remove_account') {
            if ($scope !== '') fail('Only head-office Admins can remove accounts.', 403);
            if ($protected) fail('This account cannot be removed.', 403);
            q_run("DELETE FROM $t WHERE $c=?", [$id]);   // camps and reports they made stay as they are
        } elseif ($action === 'set_trainer_active') {
            $a = (int)($in['is_active'] ?? 0) === 1 ? 1 : 0;
            if (!$a && $protected) fail('This account cannot be deactivated.', 403);
            if ($t === 'admins') q_run("UPDATE admins SET is_active=? WHERE $c=?", [$a, $id]);
            else q_run("UPDATE $t SET is_active=?,left_at=? WHERE $c=?", [$a, $a ? null : gmdate('c'), $id]);
        } elseif ($action === 'update_trainer_mobile') {
            $m = mob($in['mobile_number'] ?? ''); if (!preg_match('/^\d{10}$/', $m)) fail('Enter a valid 10-digit mobile number.');
            if (mobile_taken($m, $id)) fail('This mobile number is already used by another account.', 409);
            q_run("UPDATE $t SET mobile_number=? WHERE $c=?", [$m, $id]);
        } else {
            $pin = trim((string)($in['pin'] ?? '')); if (!preg_match('/^\d{4}$/', $pin)) fail('PIN must be exactly 4 digits.');
            q_run("UPDATE $t SET pin_hash=? WHERE $c=?", [password_hash($pin, PASSWORD_DEFAULT), $id]);
        }
        audit(strtoupper($action), 'account', $id); out();
    }

    if (in_array($action, ['add_location', 'update_location', 'delete_location'], true)) {
        $id = (int)($in['id'] ?? 0);
        if ($scope !== '' && $action !== 'add_location') {
            $lr = q_one('SELECT cfl_name FROM locations WHERE id=?', [$id]);
            if (!$lr || up($lr['cfl_name']) !== up($scope)) fail('Location not found.', 404);
        }
        if ($action === 'delete_location') { q_run('DELETE FROM locations WHERE id=?', [$id]); audit('DELETE_LOCATION', 'location', (string)$id); out(); }
        $v = [up($in['district'] ?? ''), up($in['cfl'] ?? ''), trim((string)($in['block'] ?? '')), trim((string)($in['village'] ?? '')), trim((string)($in['gp'] ?? ''))];
        if ($scope !== '') $v[1] = $scope;   // CFL Admins can only work inside their own CFL
        if (!$v[0] || !$v[1] || !$v[2] || !$v[3]) fail('District, CFL, Block and Village are required.');
        if ($action === 'add_location') q_run('INSERT OR IGNORE INTO locations(district,cfl_name,block_name,village_name,gp_name) VALUES(?,?,?,?,?)', $v);
        else q_run('UPDATE locations SET district=?,cfl_name=?,block_name=?,village_name=?,gp_name=? WHERE id=?', array_merge($v, [$id]));
        audit(strtoupper($action), 'location', (string)$id); out();
    }
    fail('Unknown action.', 404);
} catch (Throwable $e) {
    if (db()->inTransaction()) db()->rollBack();
    error_log('CFL api error: ' . $e->getMessage());
    fail('Server error. Please try again.', 500);
}
