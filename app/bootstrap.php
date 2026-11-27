<?php
declare(strict_types=1);

/* DOCheck! - shared runtime (PHP port of models/db.py, controllers/guard.py and the auth helpers). */

const ROOT = __DIR__ . '/..';
const BARANGAYS = ['Bugsukan','Buntalid','Cabangahan','Cabas-an','Calagdaan','Consuelo','General Island','Lobo',
    'Magasang','Pag-antayan','Palasao','Parang','San Pedro','Tapi','Tigabong','Linintian','Magosilom'];
const STATUSES = ['On Duty','Off Duty','On Leave','Fully Booked'];
const NEW_UNITS = ['RHU Cantilan','RHU Madrid','Mata Health'];
const LANGS = ['en' => 'English', 'tl' => 'Tagalog', 'ceb' => 'Bisaya (Cebuano)'];
const LOCATION = 'Corner Urbiztondo & Copper Street, Purok 5, Barangay Magosilom, Cantilan, Surigao del Sur 8317, Philippines';
const SCHEMA_VERSION = 3;

/* ---------- environment (.env like the Flask edition) ---------- */
function load_env(): void {
    $f = ROOT . '/.env';
    if (!is_file($f)) return;
    foreach (file($f, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) continue;
        [$k, $v] = explode('=', $line, 2);
        $k = trim($k); $v = trim(trim($v), "\"'");
        if (getenv($k) === false) { putenv("$k=$v"); $_ENV[$k] = $v; }
    }
}
function env(string $k, string $d = ''): string { $v = getenv($k); return ($v === false || $v === '') ? $d : (string)$v; }
load_env();

/* mbstring is optional on desktop PHP builds: small fallbacks keep the app working without it. */
if (!function_exists('mb_strlen')) { function mb_strlen(string $s, ?string $e = null): int { return preg_match_all('/./us', $s); } }
if (!function_exists('mb_substr')) { function mb_substr(string $s, int $start, ?int $len = null, ?string $e = null): string { preg_match_all('/./us', $s, $m); return implode('', array_slice($m[0], $start, $len)); } }
// The Flask edition used the server's local date; PHP defaults to UTC, which shifts "today" by a day in the Philippines.
date_default_timezone_set(env('DOCK_TIMEZONE', 'Asia/Manila'));

function lc(string $s): string { return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s); }
function is_https(): bool {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

/* ---------- output ---------- */
function out($data, int $code = 200): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
function body(): array {
    $x = json_decode((string)file_get_contents('php://input'), true);
    return is_array($x) ? $x : [];
}
function sstr($v): string { return is_string($v) ? $v : (is_scalar($v) ? (string)$v : ''); }

/* ---------- database ---------- */
function db(): PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;
    $file = env('DOCK_DB', ROOT . '/database/docheck.sqlite');
    $dir = dirname($file);
    if (!is_dir($dir)) mkdir($dir, 0775, true);
    $pdo = new PDO('sqlite:' . $file, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys=ON');
    $pdo->exec('PRAGMA busy_timeout=5000');
    try { $pdo->exec('PRAGMA journal_mode=WAL'); } catch (Throwable $e) {}
    if ((int)$pdo->query('PRAGMA user_version')->fetchColumn() < SCHEMA_VERSION) {
        init_db($pdo);
        $pdo->exec('PRAGMA user_version=' . SCHEMA_VERSION);
    }
    return $pdo;
}
/** Run a statement. Returns rows for SELECTs (or the first row / null with $one), and the statement otherwise. */
function q(string $sql, array $args = [], bool $one = false) {
    $s = db()->prepare($sql);
    $s->execute(array_values($args));
    if ($s->columnCount() === 0) return $s;
    return $one ? ($s->fetch() ?: null) : $s->fetchAll();
}
function last_id(): int { return (int)db()->lastInsertId(); }
function marks(int $n): string { return implode(',', array_fill(0, $n, '?')); }

function work_days(int $n = 6, ?DateTimeImmutable $start = null): array {
    $d = $start ?? new DateTimeImmutable('today'); $out = [];
    while (count($out) < $n) {
        if ((int)$d->format('N') !== 7) $out[] = $d->format('Y-m-d');   // Mon-Sat only
        $d = $d->modify('+1 day');
    }
    return $out;
}
function next_no(): int {
    return (int)db()->query("select coalesce(max(cast(substr(patient_no,4) as integer)),0)+1 from users where patient_no like 'PT-%'")->fetchColumn();
}
function pno(int $n): string { return sprintf('PT-%04d', $n); }

function normalize_philhealth($v): ?string {
    if ($v === null) return null;
    if (!is_string($v)) throw new InvalidArgumentException('PhilHealth number must be entered as text');
    $v = trim($v);
    if ($v === '') return null;
    $n = preg_replace('/[\s-]/', '', $v);
    if (!preg_match('/^\d{12}$/', $n)) throw new InvalidArgumentException('PhilHealth number must contain exactly 12 digits');
    return $n;
}
function valid_email(string $e): bool { return (bool)preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $e); }
function strong(string $p): bool {
    return strlen($p) >= 10 && preg_match('/[a-z]/', $p) && preg_match('/[A-Z]/', $p) && preg_match('/\d/', $p) && preg_match('/[^\w\s]/', $p);
}

/* ---------- passwords (also accepts werkzeug pbkdf2 hashes from the Flask edition) ---------- */
function verify_pw(string $hash, string $pw): bool {
    if (str_starts_with($hash, 'pbkdf2:')) {                 // pbkdf2:sha256:600000$salt$hex
        [$meta, $salt, $hex] = array_pad(explode('$', $hash, 3), 3, '');
        $p = explode(':', $meta);
        if (count($p) !== 3 || !in_array($p[1], hash_algos(), true) || $hex === '') return false;
        return hash_equals($hex, hash_pbkdf2($p[1], $pw, $salt, (int)$p[2], strlen($hex)));
    }
    return $hash !== '' && password_verify($pw, $hash);
}
function hash_pw(string $pw): string { return password_hash($pw, PASSWORD_DEFAULT); }

/* ---------- secret key + signed tokens (password reset) ---------- */
function secret_key(): string {
    static $k = null;
    if ($k !== null) return $k;
    $k = env('SECRET_KEY');
    if ($k === '') {
        $f = env('DOCK_SECRET_FILE', ROOT . '/database/.secret');
        if (!is_file($f)) { if (!is_dir(dirname($f))) mkdir(dirname($f), 0775, true); file_put_contents($f, bin2hex(random_bytes(32))); @chmod($f, 0600); }
        $k = trim((string)file_get_contents($f));
    }
    return $k;
}
function b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function sign_token(array $payload): string {
    $p = b64u(json_encode($payload));
    return $p . '.' . hash_hmac('sha256', $p, secret_key());
}
function read_token(string $t, int $maxAge): ?array {
    $parts = explode('.', $t);
    if (count($parts) !== 2) return null;
    if (!hash_equals(hash_hmac('sha256', $parts[0], secret_key()), $parts[1])) return null;
    $d = json_decode((string)base64_decode(strtr($parts[0], '-_', '+/')), true);
    if (!is_array($d) || !isset($d['iat']) || time() - (int)$d['iat'] > $maxAge) return null;
    return $d;
}

/* ---------- sessions ---------- */
function session_cookie_opts(int $lifetime): array {
    return ['lifetime' => $lifetime, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => is_https()];
}
function start_session(int $lifetime = 0): void {
    $dir = env('DOCK_SESSION_PATH', ROOT . '/database/sessions');
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    if (is_dir($dir) && is_writable($dir)) session_save_path($dir);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.gc_maxlifetime', (string)(30 * 86400));
    session_name('docheck_session');
    session_set_cookie_params(session_cookie_opts($lifetime));
    session_start();
}
function login_session(array $u, bool $remember): void {
    session_write_close();
    start_session($remember ? 30 * 86400 : 0);   // remember me => 30-day cookie, otherwise browser-session cookie
    session_regenerate_id(true);
    $_SESSION = ['uid' => (int)$u['id'], 'role' => $u['role'], 'remember' => $remember, 't' => time()];
}
function logout_session(): void {
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
    setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => is_https()]);
}
function boot_session(): void {
    start_session();
    if (isset($_SESSION['uid'])) {   // 20 minute idle timeout unless "remember me" was ticked
        if (empty($_SESSION['remember']) && time() - (int)($_SESSION['t'] ?? 0) > 1200) { $_SESSION = []; return; }
        $_SESSION['t'] = time();
    }
}
function me_row(): ?array {
    if (empty($_SESSION['uid'])) return null;
    $u = q('select id,name,email,role,barangay,patient_no,active from users where id=?', [$_SESSION['uid']], true);
    if (!$u || (int)$u['active'] === 0) { $_SESSION = []; return null; }   // deactivated/deleted accounts lose access immediately
    return $u;
}
function need(string ...$roles): array {
    $u = me_row();
    if (!$u) out(['error' => 'Unauthorized'], 401);
    if ($roles && !in_array($u['role'], $roles, true)) out(['error' => 'Forbidden'], 403);
    return $u;
}
function audit(string $action, string $detail): void {
    q('insert into audit(who,action,detail) values(?,?,?)', [$_SESSION['uid'] ?? null, $action, $detail]);
}

/* ---------- outbound http + SMTP ---------- */
function http_post_json(string $url, array $headers, array $body): array {
    $json = json_encode($body);
    $hdr = array_merge(['Content-Type: application/json'], $headers);
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $json, CURLOPT_HTTPHEADER => $hdr, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
        $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    } else {
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $hdr), 'content' => $json, 'timeout' => 30, 'ignore_errors' => true]]);
        $raw = @file_get_contents($url, false, $ctx); $code = 200;
        if (!empty($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) $code = (int)$m[1];
    }
    if ($raw === false || $raw === null || $code >= 400) { error_log('[AI ERROR] HTTP ' . $code); throw new RuntimeException('ai'); }
    $j = json_decode((string)$raw, true);
    if (!is_array($j)) throw new RuntimeException('ai');
    return $j;
}

function smtp_send(string $to, string $subject, string $text): bool {
    $host = env('SMTP_HOST'); $user = env('SMTP_USER'); $pass = env('SMTP_PASSWORD');
    $from = env('SMTP_FROM', $user); $port = (int)env('SMTP_PORT', '587');
    if ($host === '' || $from === '' || ($user !== '' && $pass === '')) return false;
    $fp = @stream_socket_client(($port === 465 ? 'ssl://' : 'tcp://') . $host . ':' . $port, $en, $es, 15);
    if (!$fp) return false;
    stream_set_timeout($fp, 15);
    $read = function () use ($fp) { $r = ''; while (($l = fgets($fp, 515)) !== false) { $r .= $l; if (strlen($l) < 4 || $l[3] === ' ') break; } return $r; };
    $cmd = function (string $c, string $ok) use ($fp, $read) { fwrite($fp, $c . "\r\n"); return str_starts_with($read(), $ok); };
    try {
        if (!str_starts_with($read(), '220')) return false;
        if (!$cmd('EHLO docheck.local', '250')) return false;
        if ($port !== 465) {
            if (!$cmd('STARTTLS', '220')) return false;
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) return false;
            if (!$cmd('EHLO docheck.local', '250')) return false;
        }
        if ($user !== '') {
            if (!$cmd('AUTH LOGIN', '334') || !$cmd(base64_encode($user), '334') || !$cmd(base64_encode($pass), '235')) return false;
        }
        if (!$cmd("MAIL FROM:<$from>", '250') || !$cmd("RCPT TO:<$to>", '250') || !$cmd('DATA', '354')) return false;
        $msg = "From: $from\r\nTo: $to\r\nSubject: $subject\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n"
             . preg_replace('/^\./m', '..', str_replace("\n", "\r\n", $text)) . "\r\n.";
        $ok = $cmd($msg, '250');
        $cmd('QUIT', '221');
        return $ok;
    } finally { fclose($fp); }
}

/* ---------- schema + first-run provisioning (port of init_db) ---------- */
function init_db(PDO $pdo): void {
    $pdo->exec((string)file_get_contents(ROOT . '/database/schema.sql'));
    $cols = array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(), 'name');
    if (!in_array('nickname', $cols, true)) $pdo->exec('ALTER TABLE users ADD COLUMN nickname TEXT');
    $ins = $pdo->prepare('INSERT OR IGNORE INTO rhu_units(name) VALUES(?)');
    foreach (NEW_UNITS as $n) $ins->execute([$n]);
    run_provisioning($pdo);
}
function run_provisioning(PDO $pdo, bool $verbose = false): void {
    $say = function (string $m) use ($verbose) { error_log($m); if ($verbose) fwrite(STDOUT, $m . PHP_EOL); };
    $one = function (string $sql, array $a = []) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetch() ?: null; };
    $exec = function (string $sql, array $a = []) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($a); return $s; };

    $ae = lc(trim(env('BOOTSTRAP_ADMIN_EMAIL'))); $ap = env('BOOTSTRAP_ADMIN_PASSWORD');
    if ($ae && $ap) {
        if ($one("SELECT 1 FROM users WHERE role='admin'")) $say('[BOOTSTRAP] Administrator already exists; bootstrap does not reset accounts.');
        elseif ($one('SELECT 1 FROM users WHERE lower(email)=?', [$ae])) $say('[BOOTSTRAP] Admin email belongs to an existing account; role not changed.');
        elseif (strlen($ap) < 16 || !valid_email($ae)) $say('[BOOTSTRAP] Admin account not created: valid email and 16+ character password required.');
        else { $exec("INSERT INTO users(email,pw,role,name) VALUES(?,?,'admin','RHU Administrator')", [$ae, hash_pw($ap)]); $say('[BOOTSTRAP] Initial administrator account created.'); }
    }
    $se = lc(trim(env('BOOTSTRAP_STAFF_EMAIL'))); $sp = env('BOOTSTRAP_STAFF_PASSWORD');
    if ($se && $sp) {
        if (strlen($sp) < 16) $say('[BOOTSTRAP] Staff account not created: password must have at least 16 characters.');
        elseif (!valid_email($se)) $say('[BOOTSTRAP] Staff account not created: invalid email address.');
        elseif ($one('SELECT 1 FROM users WHERE email=?', [$se])) $say('[BOOTSTRAP] Staff email already belongs to an existing account; no changes made.');
        else { $exec("INSERT INTO users(email,pw,role,name,active) VALUES(?,?,'staff','RHU Staff',1)", [$se, hash_pw($sp)]); $say('[BOOTSTRAP] Initial staff account created successfully.'); }
    }
    foreach (['admin', 'staff'] as $role) {   // one-time recovery of an EXISTING account
        $pre = 'RECOVER_' . strtoupper($role);
        $em = lc(trim(env($pre . '_EMAIL'))); $pw = env($pre . '_PASSWORD'); $tok = trim(env($pre . '_TOKEN'));
        if (!$em && !$pw && !$tok) continue;
        if (!($em && $pw && $tok)) { $say("[RECOVERY] $role: missing recovery settings; no changes made."); continue; }
        if (strlen($pw) < 16 || !preg_match('/^[a-zA-Z0-9_-]{32,}$/', $tok)) { $say("[RECOVERY] $role: password must be 16+ characters and token 32+ alphanumeric characters; no changes made."); continue; }
        $t = $one('SELECT id,role FROM users WHERE lower(email)=?', [$em]);
        if (!$t || $t['role'] !== $role) { $say("[RECOVERY] $role: no existing account with the matching role and email; no changes made."); continue; }
        $dg = hash('sha256', $role . ':' . $tok);
        if ($one('SELECT 1 FROM account_recovery_events WHERE token_digest=?', [$dg])) { $say("[RECOVERY] $role: recovery token already used; no changes made."); continue; }
        $exec('UPDATE users SET pw=?,failed=0,locked_until=0,active=1 WHERE id=? AND role=?', [hash_pw($pw), $t['id'], $role]);
        $exec('INSERT INTO account_recovery_events(token_digest,account_id) VALUES(?,?)', [$dg, $t['id']]);
        $say("[RECOVERY] $role: existing account password reset successfully. Remove recovery environment variables now.");
    }
    $ce = lc(trim(env('CREATE_ADMIN_EMAIL'))); $cp = env('CREATE_ADMIN_PASSWORD'); $ct = trim(env('CREATE_ADMIN_TOKEN'));
    if ($ce || $cp || $ct) {
        $dg = hash('sha256', 'create-admin:' . $ct);
        if (!($ce && $cp && $ct)) $say('[ADMIN ACCESS] Missing CREATE_ADMIN_* settings; no changes made.');
        elseif (!valid_email($ce)) $say('[ADMIN ACCESS] Invalid email; no changes made.');
        elseif (strlen($cp) < 16 || !preg_match('/[a-z]/', $cp) || !preg_match('/[A-Z]/', $cp) || !preg_match('/\d/', $cp) || !preg_match('/[^\w\s]/', $cp)) $say('[ADMIN ACCESS] Password must have 16+ characters including upper/lowercase, number and symbol.');
        elseif (!preg_match('/^[A-Za-z0-9_-]{32,}$/', $ct)) $say('[ADMIN ACCESS] Token must be 32+ random URL-safe characters; no changes made.');
        elseif ($one('SELECT 1 FROM account_recovery_events WHERE token_digest=?', [$dg])) $say('[ADMIN ACCESS] One-time token already used; no changes made.');
        elseif ($one('SELECT id FROM users WHERE lower(email)=?', [$ce])) $say('[ADMIN ACCESS] Email already belongs to an account; no changes made.');
        else {
            $exec("INSERT INTO users(email,pw,role,name,active,failed,locked_until) VALUES(?,?,'admin','RHU Administrator',1,0,0)", [$ce, hash_pw($cp)]);
            $exec('INSERT INTO account_recovery_events(token_digest,account_id) VALUES(?,?)', [$dg, (int)$pdo->lastInsertId()]);
            $say('[ADMIN ACCESS] New administrator account created successfully. Remove CREATE_ADMIN_* environment variables now.');
        }
    }
    // Optional demonstration roster (DEMO ONLY, not real RHU availability).
    if (lc(env('SEED_DEMO_DOCTORS')) === 'true' && !$one('SELECT 1 FROM doctors LIMIT 1')) {
        $unit = $one('SELECT id FROM rhu_units WHERE name=?', ['RHU Cantilan']);
        if ($unit) {
            $ex = [['DEMO - Dr. Ana Reyes', 'Obstetrics and Gynecology'], ['DEMO - Dr. Carlo Navarro', 'Family Medicine'], ['DEMO - Dr. Eduardo Bautista', 'Geriatrics'],
                   ['DEMO - Dr. Jose Dela Cruz', 'Pediatrics'], ['DEMO - Dr. Liza Mercado', 'Dentistry'], ['DEMO - Dr. Maria Santos', 'General Medicine'],
                   ['DEMO - Dr. Patricia Lim', 'Dermatology'], ['DEMO - Dr. Ramon Villanueva', 'Internal Medicine']];
            foreach ($ex as $i => [$name, $spec]) {
                $exec('INSERT INTO doctors(name,specialty,rhu_id) VALUES(?,?,?)', [$name, $spec, $unit['id']]);
                $did = (int)$pdo->lastInsertId();
                foreach (work_days(14) as $di => $day) {
                    $rot = ($di + count($ex) - $i) % 7;
                    $st = $rot === 2 ? 'On Leave' : (in_array($rot, [3, 6], true) ? 'Off Duty' : 'On Duty');
                    $exec('INSERT OR IGNORE INTO schedules(doctor_id,date,shift,status,rhu_id) VALUES(?,?,?,?,?)', [$did, $day, $st === 'On Duty' ? '08:00-17:00' : '—', $st, $unit['id']]);
                }
            }
        }
    }
}
