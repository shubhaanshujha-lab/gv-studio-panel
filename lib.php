<?php
// Global Vision Studio — core
date_default_timezone_set('Asia/Kolkata');
define('ROOT', __DIR__);
$__g = glob(ROOT . '/data/gv_*.sqlite');
define('DBF', $__g ? $__g[0] : ROOT . '/data/gv_' . bin2hex(random_bytes(8)) . '.sqlite');
define('COOKIE', 'gvs_auth');
define('TEN_YEARS', 315360000);

function db(): PDO {
    static $p;
    if ($p) return $p;
    $new = !file_exists(DBF);
    $p = new PDO('sqlite:' . DBF);
    $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $p->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $p->exec('PRAGMA journal_mode=WAL; PRAGMA busy_timeout=8000;');
    $p->exec("CREATE TABLE IF NOT EXISTS users(id INTEGER PRIMARY KEY, name TEXT, email TEXT UNIQUE, pass TEXT, role TEXT DEFAULT 'admin', lang TEXT DEFAULT 'hi', active INTEGER DEFAULT 1, created TEXT);
    CREATE TABLE IF NOT EXISTS sessions(token TEXT PRIMARY KEY, user_id INTEGER, csrf TEXT, created TEXT, seen TEXT, ua TEXT);
    CREATE TABLE IF NOT EXISTS settings(k TEXT PRIMARY KEY, v TEXT);
    CREATE TABLE IF NOT EXISTS jobs(id INTEGER PRIMARY KEY, product TEXT, fields TEXT, lang TEXT, voice INTEGER DEFAULT 1, voice_kind TEXT DEFAULT 'f', caption TEXT, status TEXT DEFAULT 'queued', err TEXT, user_id INTEGER, created TEXT, started TEXT, finished TEXT);
    CREATE TABLE IF NOT EXISTS videos(id INTEGER PRIMARY KEY, job_id INTEGER, product TEXT, title TEXT, lang TEXT, file TEXT, thumb TEXT, caption TEXT, duration REAL, voice INTEGER, status TEXT DEFAULT 'draft', targets TEXT DEFAULT 'fb,ig,yt', sched TEXT, result TEXT, created TEXT, posted TEXT, user_id INTEGER);
    CREATE TABLE IF NOT EXISTS log(id INTEGER PRIMARY KEY, ts TEXT, user_id INTEGER, user_name TEXT, action TEXT, detail TEXT, ip TEXT);
    CREATE INDEX IF NOT EXISTS vs ON videos(status, sched);");
    return $p;
}
function now(): string { return date('Y-m-d H:i:s'); }
function setting(string $k, $d = '') { $r = db()->prepare('SELECT v FROM settings WHERE k=?'); $r->execute([$k]); $v = $r->fetchColumn(); return $v === false ? $d : $v; }
function set_setting(string $k, string $v): void { db()->prepare('INSERT INTO settings(k,v) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v')->execute([$k, $v]); }
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function base_url(): string { $s = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' ? 'https' : 'http'; return $s . '://' . $_SERVER['HTTP_HOST'] . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\'); }
function ip(): string { return $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? ''; }

// ---------- लॉग ----------
function logit(string $action, string $detail = '', ?array $u = null): void {
    $u = $u ?? user();
    db()->prepare('INSERT INTO log(ts,user_id,user_name,action,detail,ip) VALUES(?,?,?,?,?,?)')->execute([now(), $u['id'] ?? 0, $u['name'] ?? 'system', $action, mb_substr($detail, 0, 500), ip()]);
}

// ---------- भाषा (डिफ़ॉल्ट हिंदी) ----------
function lang(): string {
    static $l;
    if ($l) return $l;
    $u = user();
    $l = $_COOKIE['gvs_lang'] ?? ($u['lang'] ?? 'hi');
    return $l = ($l === 'en' ? 'en' : 'hi');
}
function t(string $hi, array $v = []): string {
    static $en = null;
    if ($en === null) $en = require ROOT . '/i18n_en.php';
    $s = lang() === 'en' ? ($en[$hi] ?? $hi) : $hi;
    foreach ($v as $k => $x) $s = str_replace('{' . $k . '}', (string)$x, $s);
    return $s;
}
function dt(?string $s): string {
    if (!$s) return '—';
    $ts = strtotime($s); $m = lang() === 'en' ? ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'] : ['जन','फ़र','मार्च','अप्रै','मई','जून','जुल','अग','सित','अक्त','नव','दिस'];
    return date('j', $ts) . ' ' . $m[(int)date('n', $ts) - 1] . ' ' . date('Y, g:i A', $ts);
}

// ---------- लॉगिन: कुकी 10 साल, हर उपयोग पर नवीनीकृत — केवल लॉगआउट पर ही हटेगी ----------
function cookie_set(string $name, string $val, int $ttl = TEN_YEARS): void {
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    setcookie($name, $val, ['expires' => time() + $ttl, 'path' => '/', 'secure' => $secure, 'httponly' => $name === COOKIE, 'samesite' => 'Lax']);
}
function user(): ?array {
    static $u = false;
    if ($u !== false) return $u;
    $u = null; $tok = $_COOKIE[COOKIE] ?? '';
    if (!preg_match('/^[a-f0-9]{64}$/', $tok)) return null;
    $s = db()->prepare('SELECT s.*, u.name,u.email,u.role,u.lang,u.active FROM sessions s JOIN users u ON u.id=s.user_id WHERE s.token=?');
    $s->execute([hash('sha256', $tok)]); $r = $s->fetch();
    if (!$r || !$r['active']) return null;
    $u = ['id' => (int)$r['user_id'], 'name' => $r['name'], 'email' => $r['email'], 'role' => $r['role'], 'lang' => $r['lang'], 'csrf' => $r['csrf']];
    if (substr($r['seen'], 0, 10) !== date('Y-m-d')) { db()->prepare('UPDATE sessions SET seen=? WHERE token=?')->execute([now(), hash('sha256', $tok)]); cookie_set(COOKIE, $tok); }
    return $u;
}
function login_user(int $uid): void {
    $tok = bin2hex(random_bytes(32));
    db()->prepare('INSERT INTO sessions(token,user_id,csrf,created,seen,ua) VALUES(?,?,?,?,?,?)')->execute([hash('sha256', $tok), $uid, bin2hex(random_bytes(16)), now(), now(), mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 200)]);
    cookie_set(COOKIE, $tok);
}
function logout_user(): void {
    $tok = $_COOKIE[COOKIE] ?? '';
    if ($tok) db()->prepare('DELETE FROM sessions WHERE token=?')->execute([hash('sha256', $tok)]);
    cookie_set(COOKIE, '', -3600);
}
function is_super(): bool { return (user()['role'] ?? '') === 'super'; }
function require_login(): array { $u = user(); if (!$u) { header('Location: ?p=login'); exit; } return $u; }
function require_super(): array { $u = require_login(); if ($u['role'] !== 'super') { http_response_code(403); exit(t('यह पेज सिर्फ़ सुपर एडमिन के लिए है')); } return $u; }
function csrf(): string { return user()['csrf'] ?? ''; }
function csrf_check(): void { if (!hash_equals(csrf(), $_POST['_c'] ?? '')) { http_response_code(400); exit('CSRF'); } }
function users_count(): int { return (int)db()->query('SELECT COUNT(*) FROM users')->fetchColumn(); }

// ---------- वर्कर/क्रॉन कुंजी ----------
function worker_key(): string { $k = setting('worker_key'); if (!$k) { $k = bin2hex(random_bytes(20)); set_setting('worker_key', $k); } return $k; }
function worker_ok(): bool { $k = $_SERVER['HTTP_X_WORKER_KEY'] ?? ($_GET['key'] ?? ''); return $k && hash_equals(worker_key(), $k); }
function json_out($a, int $code = 200): void { http_response_code($code); header('Content-Type: application/json; charset=utf-8'); echo json_encode($a, JSON_UNESCAPED_UNICODE); exit; }

// ---------- उत्पाद सूची (पैनल के ड्रॉपडाउन के लिए) ----------
function product_list(): array {
    return [
        'school_fee' => ['स्कूल फ़ीस सॉफ़्टवेयर', 'School Fee Software'], 'colony' => ['कॉलोनी मैनेजमेंट ऐप', 'Colony Management App'],
        'billing' => ['बिलिंग और इनवॉइस', 'Billing and Invoice'], 'clinic' => ['क्लिनिक सॉफ़्टवेयर', 'Clinic Software'],
        'medical_store' => ['मेडिकल स्टोर सॉफ़्टवेयर', 'Medical Store Software'], 'car_wash' => ['कार-बाइक वॉश सॉफ़्टवेयर', 'Car and Bike Wash'],
        'gp_reporting' => ['ग्राम पंचायत रिपोर्टिंग', 'Gram Panchayat Reporting'], 'quiz' => ['क्विज़ ऐप', 'Quiz App'],
        'bulk_sms' => ['बल्क एसएमएस/व्हाट्सऐप', 'Bulk SMS and WhatsApp'], 'social_tool' => ['सोशल मीडिया स्टूडियो', 'Social Media Studio'],
    ];
}
// फ़्लैट 2D एक्सप्लेनर (किसी भी विषय पर; वर्कर flat2d.py बनाता है) — अपने-आप बनने वाली रोज़ की सूची में शामिल नहीं
function explainer_list(): array {
    return ['explainer' => ['🎨 फ़्लैट 2D एक्सप्लेनर (कोई भी विषय)', '🎨 Flat 2D explainer (any topic)'],
            'explainer_sketch' => ['✏️ स्टिक-फ़िगर कहानी (सफ़ेद बोर्ड)', '✏️ Stick-figure story (whiteboard)'],
            'explainer_chalk' => ['🖍️ चॉक-बोर्ड कहानी (ब्लैकबोर्ड)', '🖍️ Chalkboard story'],
            'explainer_3d' => ['🧸 3D-लुक एक्सप्लेनर (कोई भी विषय)', '🧸 3D-look explainer (any topic)'],
            'explainer_real' => ['🎬 असली जैसा एक्सप्लेनर (कोई भी विषय)', '🎬 Realistic explainer (any topic)']];
}
