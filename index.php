<?php
require_once __DIR__ . '/post.php';
$p = $_GET['p'] ?? 'home';
$db = db();

// ---------- भाषा बदलना ----------
if ($p === 'lang') {
    $l = ($_GET['l'] ?? 'hi') === 'en' ? 'en' : 'hi';
    cookie_set('gvs_lang', $l); if ($u = user()) $db->prepare('UPDATE users SET lang=? WHERE id=?')->execute([$l, $u['id']]);
    header('Location: ' . ($_SERVER['HTTP_REFERER'] ?? './')); exit;
}
function flash(string $m, string $type = 'ok'): void { cookie_set('gvs_flash', $type . '|' . $m, 60); }
function go(string $to): void { header('Location: ' . $to); exit; }
function sched_default(): string { $n = time(); foreach ([[10, 0], [18, 0]] as $s) { $t = mktime($s[0], $s[1], 0, (int)date('n'), (int)date('j')); if ($t > $n + 600) return date('Y-m-d\TH:i', $t); } return date('Y-m-d\T10:00', strtotime('+1 day')); }

// ---------- पहला सेटअप ----------
if (users_count() === 0) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $n = trim($_POST['name'] ?? ''); $e = strtolower(trim($_POST['email'] ?? '')); $pw = $_POST['pass'] ?? '';
        if ($n && filter_var($e, FILTER_VALIDATE_EMAIL) && strlen($pw) >= 8) {
            $db->prepare("INSERT INTO users(name,email,pass,role,lang,created) VALUES(?,?,?,'super','hi',?)")->execute([$n, $e, password_hash($pw, PASSWORD_DEFAULT), now()]);
            $uid = (int)$db->lastInsertId(); login_user($uid); worker_key(); logit('setup', 'सुपर एडमिन बना', ['id' => $uid, 'name' => $n]); go('./?p=settings');
        }
        $err = t('नाम, सही ईमेल और कम से कम 8 अक्षर का पासवर्ड भरें');
    }
    layout_head(t('पहला सेटअप'), false);
    echo '<main class="card narrow"><h1>' . t('स्वागत है!') . '</h1><p>' . t('पहला खाता सुपर एडमिन होगा।') . '</p>' . (isset($err) ? '<p class="err">' . h($err) . '</p>' : '') .
        '<form method="post"><label>' . t('आपका नाम') . '<input name="name" required></label><label>' . t('ईमेल') . '<input name="email" type="email" required></label><label>' . t('पासवर्ड (8+ अक्षर)') . '<input name="pass" type="password" minlength="8" required></label><button class="btn">' . t('सुपर एडमिन बनाएँ') . '</button></form></main>';
    layout_foot(); exit;
}

// ---------- लॉगिन / लॉगआउट ----------
if ($p === 'login') {
    if (user()) go('./');
    $err = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $e = strtolower(trim($_POST['email'] ?? ''));
        $r = $db->prepare('SELECT * FROM users WHERE email=? AND active=1'); $r->execute([$e]); $row = $r->fetch();
        usleep(300000);
        if ($row && password_verify($_POST['pass'] ?? '', $row['pass'])) { login_user((int)$row['id']); logit('login', '', ['id' => $row['id'], 'name' => $row['name']]); go('./'); }
        $err = t('ईमेल या पासवर्ड ग़लत है'); logit('login_fail', $e, ['id' => 0, 'name' => '?']);
    }
    layout_head(t('लॉगिन'), false);
    echo '<main class="card narrow"><div class="logo"><img src="assets/icon-192.png" width="72" height="72" alt=""></div><h1>' . t('Global Vision स्टूडियो') . '</h1>' . ($err ? '<p class="err">' . h($err) . '</p>' : '') .
        '<form method="post"><label>' . t('ईमेल') . '<input name="email" type="email" required autofocus></label><label>' . t('पासवर्ड') . '<input name="pass" type="password" required></label><button class="btn">' . t('लॉगिन') . '</button></form><p class="muted small">' . t('एक बार लॉगिन करने के बाद आप तब तक लॉगिन रहेंगे जब तक ख़ुद लॉगआउट न करें।') . '</p></main>';
    layout_foot(); exit;
}
if ($p === 'logout') { logit('logout'); logout_user(); go('?p=login'); }

$U = require_login();

// ---------- POST कार्य ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check(); $do = $_POST['do'] ?? '';
    switch ($do) {
        case 'new_job':
            $prod = $_POST['product'] ?? ''; $langs = array_intersect((array)($_POST['langs'] ?? []), ['hi', 'en']); $n = 0;
            if (!$langs) { flash(t('कम से कम एक भाषा चुनें'), 'err'); go('?p=new'); }
            $fields = null;
            if ($prod === 'custom') { $fields = json_encode(array_map('trim', array_intersect_key($_POST, array_flip(['name', 'pain', 'solution', 'f1', 'f2', 'f3', 'cta', 'tag', 'footer', 'line1', 'line2', 'caption']))), JSON_UNESCAPED_UNICODE); }
            elseif (isset(explainer_list()[$prod])) {
                $tp = trim($_POST['topic'] ?? '');
                if ($tp === '' && trim($_POST['x1'] ?? '') === '') { flash(t('एक्सप्लेनर के लिए विषय लिखें'), 'err'); go('?p=new'); }
                $fields = json_encode(['topic' => mb_substr($tp, 0, 600), 'name' => trim($_POST['xname'] ?? ''), 'f1' => trim($_POST['x1'] ?? ''), 'f2' => trim($_POST['x2'] ?? ''), 'f3' => trim($_POST['x3'] ?? ''), 'cta' => trim($_POST['xcta'] ?? '')], JSON_UNESCAPED_UNICODE);
            }
            elseif (!isset(product_list()[$prod])) { flash(t('प्रोडक्ट चुनें'), 'err'); go('?p=new'); }
            foreach ($langs as $l) {
                $db->prepare('INSERT INTO jobs(product,fields,lang,voice,voice_kind,caption,status,user_id,created) VALUES(?,?,?,?,?,?,?,?,?)')
                   ->execute([$prod, $fields, $l, empty($_POST['voice']) ? 0 : 1, ($_POST['voice_kind'] ?? 'f') === 'm' ? 'm' : 'f', $prod === 'custom' ? ($_POST['caption'] ?? '') : (isset(explainer_list()[$prod]) ? trim($_POST['xcap'] ?? '') : ''), 'queued', $U['id'], now()]); $n++;
            }
            logit('job_new', "$prod × $n"); $ok = trigger_worker();
            flash($ok ? t('वीडियो बनना शुरू — 5-10 मिनट में ड्राफ़्ट में दिखेगा') : t('कतार में लग गया — अगले 15 मिनट में बनना शुरू होगा')); go('./');
        case 'upload_video':
            $f = $_FILES['video'] ?? null; $ttl = trim($_POST['title'] ?? '');
            if (!$f || $f['error'] !== UPLOAD_ERR_OK) { flash($f && in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE]) ? t('फ़ाइल बहुत बड़ी है (अधिकतम 128 MB)') : t('वीडियो फ़ाइल चुनें'), 'err'); go('?p=upload'); }
            $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, ['mp4', 'mov', 'm4v'])) { flash(t('सिर्फ़ MP4 / MOV वीडियो चलेगा'), 'err'); go('?p=upload'); }
            $name = 'up_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)); $file = "$name.$ext"; $thumb = '';
            if (!is_dir(ROOT . '/media')) @mkdir(ROOT . '/media', 0755, true);
            if (!move_uploaded_file($f['tmp_name'], ROOT . "/media/$file")) { flash(t('फ़ाइल सहेज नहीं पाए, फिर कोशिश करें'), 'err'); go('?p=upload'); }
            $t = $_FILES['thumb'] ?? null;
            if ($t && $t['error'] === UPLOAD_ERR_OK && in_array(strtolower(pathinfo($t['name'], PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png']) && $t['size'] < 2000000) { $thumb = "$name." . (strtolower(pathinfo($t['name'], PATHINFO_EXTENSION)) === 'png' ? 'png' : 'jpg'); move_uploaded_file($t['tmp_name'], ROOT . "/media/$thumb"); }
            $lg = ($_POST['lang'] ?? 'hi') === 'en' ? 'en' : 'hi'; $tg = implode(',', array_intersect((array)($_POST['targets'] ?? ['fb', 'ig', 'yt']), ['fb', 'ig', 'yt']));
            if ($ttl === '') $ttl = pathinfo($f['name'], PATHINFO_FILENAME);
            $db->prepare("INSERT INTO videos(job_id,product,title,lang,file,thumb,caption,duration,voice,status,created,user_id,targets) VALUES(NULL,'upload',?,?,?,?,?,0,1,'draft',?,?,?)")
               ->execute([$ttl, $lg, $file, $thumb, trim($_POST['caption'] ?? ''), now(), $U['id'], $tg ?: 'fb,ig,yt']);
            $nid = (int)$db->lastInsertId(); logit('video_upload', "video $nid ($ttl)"); flash(t('वीडियो अपलोड हो गया — नीचे देखकर मंज़ूर करें')); go('?p=video&id=' . $nid);
        case 'save_video': case 'approve': case 'post_now': case 'unschedule': case 'delete_video':
            $id = (int)($_POST['id'] ?? 0); $q = $db->prepare('SELECT * FROM videos WHERE id=?'); $q->execute([$id]); $v = $q->fetch(); if (!$v) go('./');
            if ($do === 'delete_video') {
                @unlink(ROOT . '/media/' . $v['file']); if ($v['thumb']) @unlink(ROOT . '/media/' . $v['thumb']);
                $db->prepare('DELETE FROM videos WHERE id=?')->execute([$id]); logit('video_delete', "video $id ({$v['title']})"); flash(t('वीडियो हटा दिया')); go('./');
            }
            $cap = trim($_POST['caption'] ?? $v['caption']); $tg = implode(',', array_intersect((array)($_POST['targets'] ?? []), ['fb', 'ig', 'yt']));
            $db->prepare('UPDATE videos SET caption=?, targets=? WHERE id=?')->execute([$cap, $tg, $id]);
            if ($do === 'save_video') { logit('video_edit', "video $id"); flash(t('सहेज लिया')); }
            if ($do === 'unschedule') { $db->prepare("UPDATE videos SET status='draft', sched=NULL WHERE id=?")->execute([$id]); logit('unschedule', "video $id"); flash(t('शेड्यूल हटाया, वापस ड्राफ़्ट में')); }
            if ($do === 'approve') {
                $s = str_replace('T', ' ', $_POST['sched'] ?? '') . ':00';
                if (!$tg) { flash(t('कम से कम एक प्लेटफ़ॉर्म चुनें'), 'err'); go("?p=video&id=$id"); }
                if (!strtotime($s)) { flash(t('समय चुनें'), 'err'); go("?p=video&id=$id"); }
                $db->prepare("UPDATE videos SET status='scheduled', sched=?, result=NULL WHERE id=?")->execute([$s, $id]); logit('approve', "video $id → $s [$tg]"); flash(t('मंज़ूर — {t} पर पोस्ट होगा', ['t' => dt($s)]));
            }
            if ($do === 'post_now') {
                if (!$tg) { flash(t('कम से कम एक प्लेटफ़ॉर्म चुनें'), 'err'); go("?p=video&id=$id"); }
                $db->prepare("UPDATE videos SET status='scheduled', sched=? WHERE id=?")->execute([now(), $id]); logit('post_now', "video $id [$tg]");
                @set_time_limit(280); publish_video($id); flash(t('पोस्टिंग की कोशिश हो गई — नतीजा नीचे देखें'));
            }
            go("?p=video&id=$id");
        case 'retry':
            $id = (int)($_POST['id'] ?? 0); $db->prepare("UPDATE videos SET status='scheduled', sched=? WHERE id=? AND status='failed'")->execute([now(), $id]); logit('retry', "video $id"); go("?p=video&id=$id");
        case 'settings':
            require_super();
            foreach (['fb_app_id', 'fb_app_secret', 'fb_page_id', 'fb_page_token', 'ig_user_id', 'yt_client_id', 'yt_client_secret', 'yt_refresh_token', 'gh_repo', 'gh_token', 'public_base', 'default_targets'] as $k) {
                if (isset($_POST[$k])) { $val = trim($_POST[$k]); if (in_array($k, ['fb_app_secret', 'fb_page_token', 'yt_client_secret', 'yt_refresh_token', 'gh_token']) && $val === '') continue; set_setting($k, $val); }
            }
            set_setting('auto_daily', empty($_POST['auto_daily']) ? '0' : '1'); set_setting('auto_langs', implode(',', array_intersect((array)($_POST['auto_langs'] ?? ['hi', 'en']), ['hi', 'en'])));
            logit('settings', 'सेटिंग्स बदलीं'); flash(t('सेटिंग्स सहेज ली गईं')); go('?p=settings');
        case 'fb_fetch':
            require_super(); $tok = trim($_POST['short_token'] ?? ''); $aid = setting('fb_app_id'); $sec = setting('fb_app_secret');
            if (!$tok || !$aid || !$sec) { flash(t('पहले सेटिंग्स में Facebook ऐप ID और ऐप सीक्रेट सहेजें, फिर टोकन चिपकाएँ'), 'err'); go('?p=fbconnect'); }
            $r = http('https://graph.facebook.com/v21.0/oauth/access_token?' . http_build_query(['grant_type' => 'fb_exchange_token', 'client_id' => $aid, 'client_secret' => $sec, 'fb_exchange_token' => $tok]));
            if (empty($r['json']['access_token'])) { flash(t('टोकन नहीं बदल पाया: {e}', ['e' => gerr($r)]), 'err'); go('?p=fbconnect'); }
            $long = $r['json']['access_token'];
            $a = http('https://graph.facebook.com/v21.0/me/accounts?' . http_build_query(['fields' => 'id,name,access_token,instagram_business_account{id,username}', 'limit' => 50, 'access_token' => $long]));
            if (empty($a['json']['data'])) { flash(t('कोई पेज नहीं मिला: {e}', ['e' => gerr($a)]), 'err'); go('?p=fbconnect'); }
            set_setting('fb_pages_tmp', json_encode($a['json']['data'], JSON_UNESCAPED_UNICODE)); logit('fb_fetch', 'पेजों की सूची मिली'); go('?p=fbconnect');
        case 'fb_choose':
            require_super(); $pages = json_decode(setting('fb_pages_tmp', '[]'), true) ?: []; $pick = $_POST['page'] ?? '';
            foreach ($pages as $pg) if ($pg['id'] === $pick) {
                set_setting('fb_page_id', $pg['id']); set_setting('fb_page_token', $pg['access_token']);
                set_setting('ig_user_id', $pg['instagram_business_account']['id'] ?? '');
                set_setting('fb_pages_tmp', ''); logit('fb_connected', $pg['name']);
                flash(t('Facebook पेज जुड़ गया: {n}', ['n' => $pg['name']]) . (empty($pg['instagram_business_account']['id']) ? ' — ' . t('इस पेज से Instagram जुड़ा नहीं मिला') : ' + Instagram')); go('?p=settings');
            }
            flash(t('पेज नहीं मिला'), 'err'); go('?p=fbconnect');
        case 'user_add':
            require_super(); $n = trim($_POST['name'] ?? ''); $e = strtolower(trim($_POST['email'] ?? '')); $pw = $_POST['pass'] ?? ''; $role = ($_POST['role'] ?? '') === 'super' ? 'super' : 'admin';
            if ($n && filter_var($e, FILTER_VALIDATE_EMAIL) && strlen($pw) >= 8) {
                try { $db->prepare('INSERT INTO users(name,email,pass,role,lang,created) VALUES(?,?,?,?,\'hi\',?)')->execute([$n, $e, password_hash($pw, PASSWORD_DEFAULT), $role, now()]); logit('user_add', "$e ($role)"); flash(t('यूज़र जोड़ दिया')); }
                catch (Throwable $x) { flash(t('यह ईमेल पहले से है'), 'err'); }
            } else flash(t('नाम, सही ईमेल और 8+ अक्षर का पासवर्ड भरें'), 'err');
            go('?p=users');
        case 'user_edit':
            require_super(); $id = (int)$_POST['id']; $act = $_POST['act'] ?? '';
            $cnt = (int)$db->query("SELECT COUNT(*) FROM users WHERE role='super' AND active=1")->fetchColumn();
            $tq = $db->prepare('SELECT * FROM users WHERE id=?'); $tq->execute([$id]); $tu = $tq->fetch(); if (!$tu) go('?p=users');
            $lastsuper = $tu['role'] === 'super' && $tu['active'] && $cnt <= 1;
            if (in_array($act, ['disable', 'demote', 'delete']) && $lastsuper) { flash(t('आख़िरी सुपर एडमिन को हटा/घटा नहीं सकते'), 'err'); go('?p=users'); }
            if ($act === 'disable') { $db->prepare('UPDATE users SET active=0 WHERE id=?')->execute([$id]); $db->prepare('DELETE FROM sessions WHERE user_id=?')->execute([$id]); }
            if ($act === 'enable') $db->prepare('UPDATE users SET active=1 WHERE id=?')->execute([$id]);
            if ($act === 'promote') $db->prepare("UPDATE users SET role='super' WHERE id=?")->execute([$id]);
            if ($act === 'demote') $db->prepare("UPDATE users SET role='admin' WHERE id=?")->execute([$id]);
            if ($act === 'reset' && strlen($_POST['newpass'] ?? '') >= 8) { $db->prepare('UPDATE users SET pass=? WHERE id=?')->execute([password_hash($_POST['newpass'], PASSWORD_DEFAULT), $id]); $db->prepare('DELETE FROM sessions WHERE user_id=?')->execute([$id]); }
            if ($act === 'delete') { $db->prepare('DELETE FROM users WHERE id=?')->execute([$id]); $db->prepare('DELETE FROM sessions WHERE user_id=?')->execute([$id]); }
            logit('user_' . $act, $tu['email']); flash(t('हो गया')); go('?p=users');
        case 'password':
            $r = $db->prepare('SELECT pass FROM users WHERE id=?'); $r->execute([$U['id']]);
            if (password_verify($_POST['old'] ?? '', $r->fetchColumn()) && strlen($_POST['new'] ?? '') >= 8) { $db->prepare('UPDATE users SET pass=? WHERE id=?')->execute([password_hash($_POST['new'], PASSWORD_DEFAULT), $U['id']]); logit('password_change'); flash(t('पासवर्ड बदल गया')); }
            else flash(t('पुराना पासवर्ड ग़लत है या नया 8 अक्षर से छोटा है'), 'err');
            go('?p=account');
        case 'logout_all':
            $db->prepare('DELETE FROM sessions WHERE user_id=?')->execute([$U['id']]); logit('logout_all'); go('?p=login');
    }
    go('./');
}


if ($p === 'yt_go') {
    require_super(); $cid = setting('yt_client_id'); if (!$cid || !setting('yt_client_secret')) { flash(t('पहले क्लाइंट ID और सीक्रेट सहेजें'), 'err'); go('?p=settings'); }
    $st = bin2hex(random_bytes(8)); cookie_set('gvs_yt_state', $st, 600);
    go('https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query(['client_id' => $cid, 'redirect_uri' => base_url() . '/index.php?p=yt_cb', 'response_type' => 'code', 'scope' => 'https://www.googleapis.com/auth/youtube.upload', 'access_type' => 'offline', 'prompt' => 'consent', 'state' => $st]));
}
if ($p === 'yt_cb') {
    require_super();
    if (!empty($_GET['code']) && hash_equals($_COOKIE['gvs_yt_state'] ?? 'x', $_GET['state'] ?? 'y')) {
        $r = http('https://oauth2.googleapis.com/token', ['post' => ['code' => $_GET['code'], 'client_id' => setting('yt_client_id'), 'client_secret' => setting('yt_client_secret'), 'redirect_uri' => base_url() . '/index.php?p=yt_cb', 'grant_type' => 'authorization_code']]);
        if (!empty($r['json']['refresh_token'])) { set_setting('yt_refresh_token', $r['json']['refresh_token']); logit('yt_connected'); flash(t('YouTube जुड़ गया')); go('?p=settings'); }
        flash(t('YouTube नहीं जुड़ा: {e}', ['e' => gerr($r)]), 'err'); go('?p=settings');
    }
    flash(t('YouTube जोड़ना रद्द/विफल रहा'), 'err'); go('?p=settings');
}

// ---------- GitHub वर्कर तुरंत चलाना ----------
function trigger_worker(): bool {
    $repo = setting('gh_repo'); $tok = setting('gh_token'); if (!$repo || !$tok) return false;
    $r = http("https://api.github.com/repos/$repo/actions/workflows/studio.yml/dispatches", ['post' => json_encode(['ref' => 'main']), 'headers' => ["Authorization: Bearer $tok", 'Accept: application/vnd.github+json', 'User-Agent: gv-studio', 'Content-Type: application/json']]);
    return $r['code'] === 204;
}

// ---------- दृश्य ----------
function layout_head(string $title, bool $nav = true): void {
    $u = user(); $fl = $_COOKIE['gvs_flash'] ?? ''; if ($fl) cookie_set('gvs_flash', '', -1);
    $other = lang() === 'hi' ? 'en' : 'hi'; $lbl = lang() === 'hi' ? 'English' : 'हिंदी';
    echo '<!doctype html><html lang="' . lang() . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="theme-color" content="#06122e"><title>' . h($title) . ' · Global Vision Studio</title><link rel="manifest" href="manifest.json"><link rel="icon" href="assets/icon-192.png"><link rel="apple-touch-icon" href="assets/icon-192.png"><link rel="stylesheet" href="assets/style.css?v=3"></head><body>';
    echo '<header class="top"><a class="brand" href="./"><img src="assets/icon-192.png" width="34" height="34" alt=""><span>Global Vision <b>Studio</b></span></a><a class="lang" href="?p=lang&l=' . $other . '">' . $lbl . '</a></header>';
    if ($fl) { [$ty, $m] = explode('|', $fl, 2) + [1 => '']; echo '<div class="flash ' . ($ty === 'err' ? 'err' : 'okf') . '">' . h($m) . '</div>'; }
    echo '<div class="wrap">';
}
function layout_foot(): void {
    $u = user(); $p = $_GET['p'] ?? 'home';
    echo '</div>';
    if ($u) {
        $items = [['home', '🏠', t('होम')], ['new', '➕', t('नया वीडियो')], ['list', '🎬', t('वीडियो')]];
        if ($u['role'] === 'super') { $items[] = ['settings', '⚙️', t('सेटिंग्स')]; $items[] = ['more', '☰', t('और')]; } else $items[] = ['more', '☰', t('और')];
        echo '<nav class="bar">'; foreach ($items as [$k, $i, $l]) echo '<a href="?p=' . $k . '"' . ($p === $k ? ' class="on"' : '') . '><span>' . $i . '</span>' . h($l) . '</a>'; echo '</nav>';
    }
    echo '<footer class="foot">© ' . date('Y') . ' Global Vision · ' . t('द्वारा संचालित') . ' <a href="https://glovis.in" target="_blank" rel="noopener">Powered by Global Vision</a></footer>';
    echo '<script>if("serviceWorker"in navigator)navigator.serviceWorker.register("sw.js").catch(function(){});</script></body></html>';
}
function status_badge(string $s): string {
    $m = ['draft' => ['ड्राफ़्ट', 'b-d'], 'scheduled' => ['शेड्यूल्ड', 'b-s'], 'posting' => ['पोस्ट हो रहा', 'b-s'], 'posted' => ['पोस्ट हो गया', 'b-p'], 'failed' => ['विफल', 'b-f'], 'queued' => ['कतार में', 'b-d'], 'running' => ['बन रहा', 'b-s'], 'done' => ['तैयार', 'b-p']];
    [$l, $c] = $m[$s] ?? [$s, 'b-d']; return '<span class="badge ' . $c . '">' . t($l) . '</span>';
}
function vcard(array $v): string {
    $th = $v['thumb'] ? 'media/' . h($v['thumb']) : 'assets/icon-192.png';
    return '<a class="vc" href="?p=video&id=' . $v['id'] . '"><img src="' . $th . '" alt="" loading="lazy"><div><b>' . h($v['title'] ?: $v['product']) . '</b><small>' . ($v['lang'] === 'hi' ? 'हिंदी' : 'English') . ' · ' . ($v['product'] === 'upload' ? '📤' : ($v['voice'] ? '🔊' : '🔇') . ' · ' . round($v['duration']) . 's') . '</small>' . status_badge($v['status']) . ($v['sched'] && $v['status'] === 'scheduled' ? '<small>⏰ ' . dt($v['sched']) . '</small>' : '') . '</div></a>';
}

$titles = ['home' => 'होम', 'new' => 'नया वीडियो', 'upload' => 'अपना वीडियो अपलोड', 'list' => 'वीडियो', 'video' => 'वीडियो', 'settings' => 'सेटिंग्स', 'users' => 'यूज़र्स', 'log' => 'एक्टिविटी लॉग', 'account' => 'मेरा खाता', 'more' => 'और', 'help' => 'मदद'];
layout_head(t($titles[$p] ?? 'होम'));

if ($p === 'home') {
    $c = fn($w) => (int)$db->query("SELECT COUNT(*) FROM videos WHERE $w")->fetchColumn();
    $jobs = $db->query("SELECT * FROM jobs WHERE status IN ('queued','running','failed') ORDER BY id DESC LIMIT 6")->fetchAll();
    echo '<h1>' . t('नमस्ते, {n}', ['n' => h($U['name'])]) . '</h1>';
    echo '<div class="stats"><div><b>' . $c("status='draft'") . '</b>' . t('ड्राफ़्ट (मंज़ूरी बाकी)') . '</div><div><b>' . $c("status='scheduled'") . '</b>' . t('शेड्यूल्ड') . '</div><div><b>' . $c("status='posted'") . '</b>' . t('पोस्ट हुए') . '</div><div><b>' . $c("status='failed'") . '</b>' . t('विफल') . '</div></div>';
    echo '<a class="btn big" href="?p=new">➕ ' . t('नया वीडियो बनाएँ') . '</a><a class="btn ghost big" href="?p=upload">📤 ' . t('अपना बना वीडियो अपलोड करें') . '</a>';
    if ($jobs) { echo '<h2>' . t('बन रहे / अटके काम') . '</h2><div class="list">'; foreach ($jobs as $j) { $nm = (product_list() + explainer_list())[$j['product']][lang() === 'hi' ? 0 : 1] ?? ($j['product'] === 'custom' ? t('अपना विषय') : $j['product']); echo '<div class="row"><span>' . h($nm) . ' · ' . ($j['lang'] === 'hi' ? 'हिंदी' : 'English') . '</span>' . status_badge($j['status']) . ($j['err'] ? '<small class="err">' . h($j['err']) . '</small>' : '') . '</div>'; } echo '</div>'; }
    $dr = $db->query("SELECT * FROM videos WHERE status IN ('draft','failed') ORDER BY id DESC LIMIT 6")->fetchAll();
    echo '<h2>' . t('आपकी मंज़ूरी का इंतज़ार') . '</h2>';
    if (!$dr) echo '<p class="muted">' . t('अभी कोई ड्राफ़्ट नहीं। "नया वीडियो बनाएँ" दबाइए।') . '</p>'; foreach ($dr as $v) echo vcard($v);
    $sc = $db->query("SELECT * FROM videos WHERE status='scheduled' ORDER BY sched LIMIT 5")->fetchAll();
    if ($sc) { echo '<h2>' . t('आने वाली पोस्ट') . '</h2>'; foreach ($sc as $v) echo vcard($v); }
    if (is_super() && !setting('fb_page_token') && !setting('yt_refresh_token')) echo '<div class="note">⚠️ ' . t('पोस्टिंग के लिए अभी सेटिंग्स में Facebook/Instagram/YouTube जोड़ना बाकी है।') . ' <a href="?p=settings">' . t('सेटिंग्स खोलें') . '</a></div>';
}

if ($p === 'new') {
    $pl = product_list(); $L = lang() === 'hi' ? 0 : 1;
    echo '<h1>' . t('नया वीडियो') . '</h1><form method="post" class="card"><input type="hidden" name="_c" value="' . csrf() . '"><input type="hidden" name="do" value="new_job">';
    echo '<label>' . t('किस प्रोडक्ट का वीडियो?') . '<select name="product" id="prod" onchange="document.getElementById(\'cust\').style.display=this.value==\'custom\'?\'block\':\'none\';document.getElementById(\'expl\').style.display=this.value.indexOf(\'explainer\')===0?\'block\':\'none\'">'; foreach ($pl as $k => $n) echo '<option value="' . $k . '">' . h($n[$L]) . '</option>'; echo '<option value="custom">✏️ ' . t('अपना विषय / ऑफ़र') . '</option>'; foreach (explainer_list() as $k => $n) echo '<option value="' . $k . '">' . h($n[$L]) . '</option>'; echo '</select></label>';
    echo '<div class="chk"><b>' . t('भाषा') . '</b><label><input type="checkbox" name="langs[]" value="hi" checked> हिंदी</label><label><input type="checkbox" name="langs[]" value="en" checked> English</label></div>';
    echo '<div class="chk"><label><input type="checkbox" name="voice" value="1" checked> 🔊 ' . t('आवाज़ (वॉइस-ओवर) जोड़ें') . '</label><label><input type="radio" name="voice_kind" value="f" checked> ' . t('महिला आवाज़') . '</label><label><input type="radio" name="voice_kind" value="m"> ' . t('पुरुष आवाज़') . '</label></div>';
    echo '<div id="cust" style="display:none"><p class="muted small">' . t('एक भाषा चुनकर उसी भाषा में लिखिए। हर कार्ड "शीर्षक|छोटी लाइन" रूप में।') . '</p>';
    foreach ([['name', 'प्रोडक्ट/ऑफ़र का नाम'], ['pain', 'समस्या (पहली लाइन)'], ['solution', 'समाधान (दूसरी लाइन)'], ['f1', 'ख़ूबी 1 (शीर्षक|विवरण)'], ['f2', 'ख़ूबी 2 (शीर्षक|विवरण)'], ['f3', 'ख़ूबी 3 (शीर्षक|विवरण)'], ['cta', 'बटन का शब्द (जैसे: अभी कॉल करें)'], ['line1', 'अंतिम स्क्रीन लाइन 1'], ['line2', 'अंतिम स्क्रीन लाइन 2']] as [$k, $lb]) echo '<label>' . t($lb) . '<input name="' . $k . '"></label>';
    echo '<label>' . t('कैप्शन (हैशटैग सहित)') . '<textarea name="caption" rows="4"></textarea></label></div>';
    echo '<div id="expl" style="display:none"><p class="muted small">' . t('विषय लिखिए — दृश्य, आवाज़ और हर पंक्ति से मेल खाते चित्र अपने-आप बनेंगे (30-60 सेकंड, 9:16)। चुनी गई हर भाषा में अलग वीडियो बनेगी।') . '</p>';
    echo '<label>' . t('विषय (जैसे: ई-श्रम कार्ड क्या है और कैसे बनता है)') . '<textarea name="topic" rows="3" maxlength="600"></textarea></label>';
    echo '<details><summary class="small">' . t('अपनी बातें खुद लिखनी हों (वैकल्पिक)') . '</summary>';
    foreach ([['xname', 'शीर्षक'], ['x1', 'बात 1 (शीर्षक|विवरण)'], ['x2', 'बात 2 (शीर्षक|विवरण)'], ['x3', 'बात 3 (शीर्षक|विवरण)'], ['xcta', 'आख़िरी लाइन (जैसे: और जानकारी के लिए फ़ॉलो करें)']] as [$k, $lb]) echo '<label>' . t($lb) . '<input name="' . $k . '"></label>';
    echo '</details><label>' . t('कैप्शन (हैशटैग सहित, वैकल्पिक)') . '<textarea name="xcap" rows="3"></textarea></label></div>';
    echo '<button class="btn big">🎬 ' . t('वीडियो बनाओ') . '</button><p class="muted small">' . t('बनने में लगभग 5-10 मिनट। तैयार होने पर यह "ड्राफ़्ट" में आएगा — आप देखकर मंज़ूर करेंगे।') . '</p></form>';
}

if ($p === 'upload') {
    echo '<h1>' . t('अपना वीडियो अपलोड') . '</h1><form method="post" enctype="multipart/form-data" class="card"><input type="hidden" name="_c" value="' . csrf() . '"><input type="hidden" name="do" value="upload_video">';
    echo '<label>' . t('वीडियो फ़ाइल (MP4 / MOV, अधिकतम 128 MB)') . '<input type="file" name="video" accept="video/mp4,video/quicktime,.mp4,.mov,.m4v" required></label>';
    echo '<label>' . t('शीर्षक') . '<input name="title" maxlength="90"></label>';
    echo '<label>' . t('कैप्शन (हैशटैग सहित)') . '<textarea name="caption" rows="5"></textarea></label>';
    echo '<label>' . t('थंबनेल (वैकल्पिक, JPG/PNG)') . '<input type="file" name="thumb" accept="image/jpeg,image/png"></label>';
    echo '<div class="chk"><b>' . t('भाषा') . '</b><label><input type="radio" name="lang" value="hi" checked> हिंदी</label><label><input type="radio" name="lang" value="en"> English</label></div>';
    echo '<div class="chk"><b>' . t('कहाँ पोस्ट करें') . '</b>'; foreach (['fb' => '📘 Facebook', 'ig' => '📷 Instagram', 'yt' => '▶️ YouTube Shorts'] as $k => $l) echo '<label><input type="checkbox" name="targets[]" value="' . $k . '" checked> ' . $l . '</label>'; echo '</div>';
    echo '<button class="btn big">📤 ' . t('अपलोड करो') . '</button><p class="muted small">' . t('सबसे अच्छा: खड़ा (9:16) वीडियो, 90 सेकंड से कम। अपलोड के बाद यह "ड्राफ़्ट" में आएगा — आप देखकर ही मंज़ूर/शेड्यूल करेंगे।') . '</p></form>';
}

if ($p === 'list') {
    $f = $_GET['s'] ?? 'all'; $w = in_array($f, ['draft', 'scheduled', 'posted', 'failed']) ? "WHERE status='$f'" : '';
    echo '<h1>' . t('सभी वीडियो') . '</h1><div class="tabs">'; foreach (['all' => 'सभी', 'draft' => 'ड्राफ़्ट', 'scheduled' => 'शेड्यूल्ड', 'posted' => 'पोस्ट हुए', 'failed' => 'विफल'] as $k => $l) echo '<a href="?p=list&s=' . $k . '"' . ($f === $k ? ' class="on"' : '') . '>' . t($l) . '</a>'; echo '</div>';
    $rows = $db->query("SELECT * FROM videos $w ORDER BY id DESC LIMIT 100")->fetchAll(); if (!$rows) echo '<p class="muted">' . t('कोई वीडियो नहीं') . '</p>'; foreach ($rows as $v) echo vcard($v);
}

if ($p === 'video') {
    $id = (int)($_GET['id'] ?? 0); $q = $db->prepare('SELECT * FROM videos WHERE id=?'); $q->execute([$id]); $v = $q->fetch();
    if (!$v) { echo '<p>' . t('वीडियो नहीं मिला') . '</p>'; } else {
        $tg = explode(',', $v['targets']); $res = json_decode($v['result'] ?: '{}', true) ?: []; $locked = in_array($v['status'], ['posted', 'posting']);
        echo '<h1>' . h($v['title']) . ' ' . status_badge($v['status']) . '</h1>';
        echo '<video class="player" src="media/' . h($v['file']) . '" poster="' . ($v['thumb'] ? 'media/' . h($v['thumb']) : '') . '" controls playsinline preload="metadata"></video>';
        if (!$v['voice']) echo '<div class="note">🔇 ' . t('इस वीडियो में आवाज़ नहीं है (सिर्फ़ संगीत)। वर्कर पर आवाज़ चालू हो तो अगली बार आवाज़ के साथ बनेगा।') . '</div>';
        echo '<form method="post" class="card"><input type="hidden" name="_c" value="' . csrf() . '"><input type="hidden" name="id" value="' . $id . '">';
        echo '<label>' . t('कैप्शन') . '<textarea name="caption" rows="7"' . ($locked ? ' readonly' : '') . '>' . h($v['caption']) . '</textarea></label>';
        echo '<div class="chk"><b>' . t('कहाँ पोस्ट करें') . '</b>'; foreach (['fb' => '📘 Facebook', 'ig' => '📷 Instagram', 'yt' => '▶️ YouTube Shorts'] as $k => $l) echo '<label><input type="checkbox" name="targets[]" value="' . $k . '"' . (in_array($k, $tg) ? ' checked' : '') . ($locked ? ' disabled' : '') . '> ' . $l . '</label>'; echo '</div>';
        if (!$locked) {
            echo '<label>' . t('पोस्ट का समय') . '<input type="datetime-local" name="sched" value="' . h($v['sched'] ? str_replace(' ', 'T', substr($v['sched'], 0, 16)) : sched_default()) . '"></label>';
            echo '<div class="btns"><button class="btn" name="do" value="approve">✅ ' . t('मंज़ूर करो और शेड्यूल करो') . '</button><button class="btn ghost" name="do" value="save_video">💾 ' . t('सहेजें') . '</button></div>';
            echo '<div class="btns"><button class="btn ghost" name="do" value="post_now" onclick="return confirm(\'' . h(t('अभी सभी चुने प्लेटफ़ॉर्म पर पब्लिक पोस्ट होगा। पक्का?')) . '\')">🚀 ' . t('अभी पोस्ट करो') . '</button>' . ($v['status'] === 'scheduled' ? '<button class="btn ghost" name="do" value="unschedule">↩️ ' . t('शेड्यूल हटाओ') . '</button>' : '') . '</div>';
        }
        echo '</form>';
        if ($res) { echo '<div class="card"><b>' . t('पोस्टिंग का नतीजा') . '</b>'; foreach ($res as $k => $r) { $nm = ['fb' => 'Facebook', 'ig' => 'Instagram', 'yt' => 'YouTube'][$k] ?? $k; echo '<div class="row"><span>' . $nm . '</span>' . (!empty($r['ok']) ? '<span class="badge b-p">✔ ' . (!empty($r['url']) ? '<a href="' . h($r['url']) . '" target="_blank" rel="noopener">' . t('देखें') . '</a>' : t('हो गया')) . '</span>' : '<small class="err">' . h($r['err'] ?? '') . '</small>') . '</div>'; } if ($v['status'] === 'failed') echo '<form method="post"><input type="hidden" name="_c" value="' . csrf() . '"><input type="hidden" name="id" value="' . $id . '"><button class="btn ghost" name="do" value="retry">🔁 ' . t('फिर से कोशिश (जो बाकी हैं)') . '</button></form>'; echo '</div>'; }
        echo '<p><a class="btn ghost" href="media/' . h($v['file']) . '" download="' . h($v['title']) . '.mp4">⬇️ ' . t('वीडियो डाउनलोड') . '</a></p>';
        echo '<form method="post" onsubmit="return confirm(\'' . h(t('यह वीडियो हमेशा के लिए हटेगा। पक्का?')) . '\')"><input type="hidden" name="_c" value="' . csrf() . '"><input type="hidden" name="id" value="' . $id . '"><button class="btn danger" name="do" value="delete_video">🗑️ ' . t('हटाएँ') . '</button></form>';
    }
}

if ($p === 'more') {
    echo '<h1>' . t('और') . '</h1><div class="menu"><a href="?p=account">👤 ' . t('मेरा खाता / पासवर्ड') . '</a><a href="?p=help">❓ ' . t('मदद') . '</a>';
    if (is_super()) echo '<a href="?p=users">👥 ' . t('यूज़र्स और सुपर एडमिन') . '</a><a href="?p=log">📜 ' . t('एक्टिविटी लॉग') . '</a>';
    echo '<a href="?p=logout">🚪 ' . t('लॉगआउट') . '</a></div>';
}

if ($p === 'help') {
    echo '<h1>' . t('मदद') . '</h1><div class="card"><ol><li>' . t('"नया वीडियो" में प्रोडक्ट और भाषा चुनिए।') . '</li><li>' . t('5-10 मिनट में वीडियो "ड्राफ़्ट" में आ जाएगा।') . '</li><li>' . t('वीडियो देखिए, कैप्शन ठीक कीजिए, समय चुनकर "मंज़ूर" दबाइए।') . '</li><li>' . t('तय समय पर यह Facebook, Instagram और YouTube पर अपने-आप पोस्ट होगा।') . '</li></ol><p class="muted">' . t('कुछ भी पब्लिक तभी होता है जब आप मंज़ूर करें।') . '</p></div>';
}

if ($p === 'account') {
    echo '<h1>' . t('मेरा खाता') . '</h1><div class="card"><p><b>' . h($U['name']) . '</b><br>' . h($U['email']) . '<br><span class="badge b-d">' . ($U['role'] === 'super' ? t('सुपर एडमिन') : t('एडमिन')) . '</span></p></div>';
    echo '<form method="post" class="card"><input type="hidden" name="_c" value="' . csrf() . '"><input type="hidden" name="do" value="password"><b>' . t('पासवर्ड बदलें') . '</b><label>' . t('पुराना पासवर्ड') . '<input type="password" name="old" required></label><label>' . t('नया पासवर्ड (8+ अक्षर)') . '<input type="password" name="new" minlength="8" required></label><button class="btn">' . t('बदलें') . '</button></form>';
    echo '<form method="post" class="card"><input type="hidden" name="_c" value="' . csrf() . '"><input type="hidden" name="do" value="logout_all"><button class="btn ghost">' . t('सभी उपकरणों से लॉगआउट') . '</button></form>';
}


if ($p === 'fbconnect') {
    require_super(); $pages = json_decode(setting('fb_pages_tmp', '[]'), true) ?: [];
    echo '<h1>📘 ' . t('Facebook + Instagram जोड़ें') . '</h1>';
    if ($pages) {
        echo '<form method="post" class="card"><input type="hidden" name="_c" value="' . csrf() . '"><input type="hidden" name="do" value="fb_choose"><b>' . t('कौन सा पेज जोड़ना है?') . '</b><div class="chk">';
        foreach ($pages as $pg) echo '<label><input type="radio" name="page" value="' . h($pg['id']) . '" required> ' . h($pg['name']) . (!empty($pg['instagram_business_account']['username']) ? ' · 📷 @' . h($pg['instagram_business_account']['username']) : ' · <small class="muted">' . t('Instagram जुड़ा नहीं') . '</small>') . '</label>';
        echo '</div><button class="btn">' . t('इसे जोड़ो') . '</button></form>';
    } else {
        echo '<ol class="card"><li>' . t('सेटिंग्स में Facebook ऐप ID और ऐप सीक्रेट सहेजें (ऐप: developers.facebook.com → ऐप → Settings → Basic)।') . '</li><li>' . t('Graph API Explorer में उसी ऐप से "Generate Access Token" दबाकर टोकन कॉपी करें।') . '</li><li>' . t('नीचे चिपकाइए। पैनल ख़ुद लंबी अवधि वाला पेज-टोकन बना लेगा।') . '</li></ol>';
        echo '<form method="post" class="card"><input type="hidden" name="_c" value="' . csrf() . '"><input type="hidden" name="do" value="fb_fetch"><label>' . t('Explorer से कॉपी किया टोकन') . '<textarea name="short_token" rows="3" autocomplete="off" required></textarea></label><button class="btn">' . t('पेजों की सूची लाओ') . '</button></form>';
    }
}

if ($p === 'settings') {
    require_super(); $mask = fn($k) => setting($k) ? '••••••••' . substr(setting($k), -4) : '';
    echo '<h1>' . t('सेटिंग्स') . '</h1><form method="post" class="card"><input type="hidden" name="_c" value="' . csrf() . '"><input type="hidden" name="do" value="settings">';
    echo '<h2>⚙️ ' . t('वर्कर (GitHub)') . '</h2><label>' . t('वर्कर कुंजी (GitHub Secret WORKER_KEY में यही डालें)') . '<input readonly value="' . h(worker_key()) . '" onclick="this.select()"></label><label>' . t('पैनल का पता (GitHub Secret PANEL_URL में)') . '<input readonly value="' . h(base_url()) . '" onclick="this.select()"></label>';
    echo '<label>' . t('GitHub रेपो (जैसे: उपयोगकर्ता/रेपो-नाम)') . '<input name="gh_repo" value="' . h(setting('gh_repo')) . '" placeholder="username/gv-studio-worker"></label><label>' . t('GitHub टोकन — वैकल्पिक, "तुरंत बनाओ" के लिए') . '<input name="gh_token" type="password" placeholder="' . h($mask('gh_token')) . '" autocomplete="off"></label>';
    echo '<label>' . t('सार्वजनिक पता (वीडियो लिंक के लिए; ख़ाली छोड़ें तो अपने-आप)') . '<input name="public_base" value="' . h(setting('public_base')) . '"></label>';
    echo '<h2>📘 Facebook + 📷 Instagram</h2><label>' . t('Facebook ऐप ID') . '<input name="fb_app_id" value="' . h(setting('fb_app_id')) . '"></label><label>' . t('Facebook ऐप सीक्रेट') . '<input name="fb_app_secret" type="password" placeholder="' . h($mask('fb_app_secret')) . '" autocomplete="off"></label><a class="btn ghost" href="?p=fbconnect">🔗 ' . t('Facebook जोड़ें (आसान तरीक़ा)') . '</a><label>' . t('Facebook पेज ID') . '<input name="fb_page_id" value="' . h(setting('fb_page_id')) . '"></label><label>' . t('पेज एक्सेस टोकन (लंबी अवधि वाला)') . '<input name="fb_page_token" type="password" placeholder="' . h($mask('fb_page_token')) . '" autocomplete="off"></label><label>' . t('Instagram बिज़नेस अकाउंट ID') . '<input name="ig_user_id" value="' . h(setting('ig_user_id')) . '"></label>';
    echo '<h2>▶️ YouTube</h2><p class="muted small">' . t('Redirect URI (Google में यही डालें):') . ' <code>' . h(base_url()) . '/index.php?p=yt_cb</code></p><label>' . t('क्लाइंट ID') . '<input name="yt_client_id" value="' . h(setting('yt_client_id')) . '"></label><label>' . t('क्लाइंट सीक्रेट') . '<input name="yt_client_secret" type="password" placeholder="' . h($mask('yt_client_secret')) . '" autocomplete="off"></label><label>' . t('रिफ़्रेश टोकन') . '<input name="yt_refresh_token" type="password" placeholder="' . h($mask('yt_refresh_token')) . '" autocomplete="off"></label>';
    echo '<a class="btn ghost" href="?p=yt_go">🔗 ' . t('YouTube जोड़ें (Google से अनुमति)') . '</a>'; echo '<h2>🤖 ' . t('रोज़ का ऑटो-ड्राफ़्ट') . '</h2><div class="chk"><label><input type="checkbox" name="auto_daily" value="1"' . (setting('auto_daily') === '1' ? ' checked' : '') . '> ' . t('हर दिन अगला प्रोडक्ट वीडियो अपने-आप ड्राफ़्ट में बनाओ (पोस्ट आपकी मंज़ूरी के बाद ही)') . '</label>';
    $al = explode(',', setting('auto_langs', 'hi,en')); foreach (['hi' => 'हिंदी', 'en' => 'English'] as $k => $l) echo '<label><input type="checkbox" name="auto_langs[]" value="' . $k . '"' . (in_array($k, $al) ? ' checked' : '') . '> ' . $l . '</label>'; echo '</div>';
    echo '<button class="btn big">💾 ' . t('सहेजें') . '</button><p class="muted small">' . t('टोकन और सीक्रेट सिर्फ़ इसी सर्वर के डेटाबेस में रहते हैं; यहाँ पूरे नहीं दिखाए जाते। ख़ाली छोड़ने पर पुराना मान बना रहता है।') . '</p></form>';
}

if ($p === 'users') {
    require_super(); echo '<h1>' . t('यूज़र्स और सुपर एडमिन') . '</h1><div class="list">';
    foreach ($db->query('SELECT * FROM users ORDER BY id')->fetchAll() as $r) {
        echo '<form method="post" class="card"><input type="hidden" name="_c" value="' . csrf() . '"><input type="hidden" name="do" value="user_edit"><input type="hidden" name="id" value="' . $r['id'] . '"><b>' . h($r['name']) . '</b> · ' . h($r['email']) . '<br><span class="badge ' . ($r['role'] === 'super' ? 'b-p' : 'b-d') . '">' . ($r['role'] === 'super' ? t('सुपर एडमिन') : t('एडमिन')) . '</span> ' . ($r['active'] ? '' : '<span class="badge b-f">' . t('बंद') . '</span>') . '<div class="btns">';
        echo $r['role'] === 'super' ? '<button class="btn ghost sm" name="act" value="demote">' . t('एडमिन बनाओ') . '</button>' : '<button class="btn ghost sm" name="act" value="promote">' . t('सुपर एडमिन बनाओ') . '</button>';
        echo $r['active'] ? '<button class="btn ghost sm" name="act" value="disable">' . t('बंद करो') . '</button>' : '<button class="btn ghost sm" name="act" value="enable">' . t('चालू करो') . '</button>';
        echo '</div><div class="btns"><input name="newpass" type="text" placeholder="' . t('नया पासवर्ड') . '"><button class="btn ghost sm" name="act" value="reset">' . t('पासवर्ड रीसेट') . '</button></div></form>';
    }
    echo '</div><form method="post" class="card"><input type="hidden" name="_c" value="' . csrf() . '"><input type="hidden" name="do" value="user_add"><b>➕ ' . t('नया यूज़र जोड़ें') . '</b><label>' . t('नाम') . '<input name="name" required></label><label>' . t('ईमेल') . '<input name="email" type="email" required></label><label>' . t('पासवर्ड (8+ अक्षर)') . '<input name="pass" type="text" minlength="8" required></label><label>' . t('भूमिका') . '<select name="role"><option value="admin">' . t('एडमिन (वीडियो बनाए/मंज़ूर करे)') . '</option><option value="super">' . t('सुपर एडमिन (सब कुछ)') . '</option></select></label><button class="btn">' . t('जोड़ें') . '</button></form>';
}

if ($p === 'log') {
    require_super(); echo '<h1>' . t('एक्टिविटी लॉग') . '</h1><div class="list">';
    foreach ($db->query('SELECT * FROM log ORDER BY id DESC LIMIT 200')->fetchAll() as $r) echo '<div class="row lg"><span><b>' . h($r['action']) . '</b> · ' . h($r['user_name']) . '<br><small>' . h($r['detail']) . '</small></span><small>' . dt($r['ts']) . '</small></div>';
    echo '</div>';
}
layout_foot();
