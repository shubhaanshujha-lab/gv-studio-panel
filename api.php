<?php
// वर्कर (GitHub Actions) के लिए API
require_once __DIR__ . '/lib.php';
if (!worker_ok()) json_out(['error' => 'key'], 403);
$a = $_GET['a'] ?? '';
$p = db();
function auto_plan(): void {
    if (setting('auto_daily') !== '1') return;
    if (setting('auto_last') === date('Y-m-d')) return;
    $keys = array_keys(product_list()); $i = (int)setting('auto_idx', '0'); $prod = $keys[$i % count($keys)];
    foreach (array_filter(explode(',', setting('auto_langs', 'hi,en'))) as $l)
        db()->prepare("INSERT INTO jobs(product,fields,lang,voice,voice_kind,caption,status,user_id,created) VALUES(?,NULL,?,1,'f','','queued',0,?)")->execute([$prod, $l, now()]);
    set_setting('auto_idx', (string)($i + 1)); set_setting('auto_last', date('Y-m-d')); logit('auto_plan', $prod, ['id' => 0, 'name' => 'auto']);
}
if ($a === 'peek') {
    auto_plan();
    // अटके हुए काम (30 मिनट से ज़्यादा 'running') दोबारा कतार में
    $p->exec("UPDATE jobs SET status='queued' WHERE status='running' AND started < datetime('now','localtime','-30 minutes')");
    $pend = (int)$p->query("SELECT COUNT(*) FROM jobs WHERE status='queued'")->fetchColumn();
    $due = (int)$p->query("SELECT COUNT(*) FROM videos WHERE (status='scheduled' AND sched<='" . now() . "')")->fetchColumn();
    json_out(['pending' => $pend, 'due' => $due]);
}
if ($a === 'claim') {
    $p->beginTransaction();
    $j = $p->query("SELECT * FROM jobs WHERE status='queued' ORDER BY id LIMIT 1")->fetch();
    if ($j) $p->prepare("UPDATE jobs SET status='running', started=? WHERE id=?")->execute([now(), $j['id']]);
    $p->commit();
    json_out(['job' => $j ?: null]);
}
if ($a === 'upload') {
    $id = (int)($_POST['id'] ?? 0);
    $q = $p->prepare('SELECT * FROM jobs WHERE id=?'); $q->execute([$id]); $j = $q->fetch();
    if (!$j || empty($_FILES['video']['tmp_name'])) json_out(['error' => 'bad'], 400);
    $name = bin2hex(random_bytes(10));
    move_uploaded_file($_FILES['video']['tmp_name'], ROOT . "/media/$name.mp4");
    $th = '';
    if (!empty($_FILES['thumb']['tmp_name'])) { $th = "$name.jpg"; move_uploaded_file($_FILES['thumb']['tmp_name'], ROOT . "/media/$th"); }
    $p->prepare("INSERT INTO videos(job_id,product,title,lang,file,thumb,caption,duration,voice,status,created,user_id,targets) VALUES(?,?,?,?,?,?,?,?,?,'draft',?,?,?)")
      ->execute([$id, $j['product'], $_POST['title'] ?? '', $j['lang'], "$name.mp4", $th, $_POST['caption'] ?? '', (float)($_POST['duration'] ?? 0), (int)($_POST['voice'] ?? 0), now(), $j['user_id'], setting('default_targets', 'fb,ig,yt')]);
    $p->prepare("UPDATE jobs SET status='done', finished=? WHERE id=?")->execute([now(), $id]);
    logit('video_ready', "job $id ({$j['product']}/{$j['lang']})", ['id' => 0, 'name' => 'worker']);
    json_out(['ok' => 1]);
}
if ($a === 'fail') {
    $p->prepare("UPDATE jobs SET status='failed', err=?, finished=? WHERE id=?")->execute([$_POST['err'] ?? '', now(), (int)($_POST['id'] ?? 0)]);
    logit('job_fail', 'job ' . (int)($_POST['id'] ?? 0) . ': ' . ($_POST['err'] ?? ''), ['id' => 0, 'name' => 'worker']);
    json_out(['ok' => 1]);
}
if ($a === 'import') {
    // बाहर बना तैयार वीडियो ड्राफ़्ट में रखता है। स्रोत: src (https लिंक) या local (media/ में पहले से रखी .mp4)। पोस्ट सिर्फ़ पैनल से मंज़ूरी पर।
    $prod = preg_replace('/[^a-z0-9_]/', '', strtolower((string)($_POST['product'] ?? ''))) ?: 'custom';
    $lang = ($_POST['lang'] ?? 'hi') === 'en' ? 'en' : 'hi';
    $name = bin2hex(random_bytes(10)) . '.mp4';
    $local = (string)($_POST['local'] ?? ''); $src = (string)($_POST['src'] ?? '');
    if ($local !== '') {
        if (!preg_match('/^[A-Za-z0-9_-]{1,80}\.mp4$/', $local) || !is_file(ROOT . "/media/$local")) json_out(['error' => 'local'], 400);
        $name = $local;
    } elseif (preg_match('#^https://[^\s]+$#', $src)) {
        $fh = fopen(ROOT . "/media/$name", 'w'); $ch = curl_init($src);
        curl_setopt_array($ch, [CURLOPT_FILE => $fh, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_TIMEOUT => 240, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
        $ok = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $ctype = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE); curl_close($ch); fclose($fh);
        $head = (string)file_get_contents(ROOT . "/media/$name", false, null, 4, 4);
        if (!$ok || $code !== 200 || $head !== 'ftyp' || filesize(ROOT . "/media/$name") > 200 * 1024 * 1024) { @unlink(ROOT . "/media/$name"); json_out(['error' => 'download', 'code' => $code], 400); }
    } elseif (!empty($_FILES['video']['tmp_name'])) {
        move_uploaded_file($_FILES['video']['tmp_name'], ROOT . "/media/$name");
    } else json_out(['error' => 'no video'], 400);
    $th = '';
    $tl = (string)($_POST['thumb_local'] ?? '');
    if ($tl !== '' && preg_match('/^[A-Za-z0-9_-]{1,80}\.jpg$/', $tl) && is_file(ROOT . "/media/$tl")) $th = $tl;
    elseif (!empty($_FILES['thumb']['tmp_name'])) { $th = substr($name, 0, -4) . '.jpg'; move_uploaded_file($_FILES['thumb']['tmp_name'], ROOT . "/media/$th"); }
    $p->prepare("INSERT INTO jobs(product,fields,lang,voice,voice_kind,caption,status,user_id,created,finished) VALUES(?,NULL,?,1,'f',?,'done',0,?,?)")->execute([$prod, $lang, $_POST['caption'] ?? '', now(), now()]);
    $jid = (int)$p->lastInsertId();
    $p->prepare("INSERT INTO videos(job_id,product,title,lang,file,thumb,caption,duration,voice,status,created,user_id,targets) VALUES(?,?,?,?,?,?,?,?,?,'draft',?,0,?)")
      ->execute([$jid, $prod, mb_substr((string)($_POST['title'] ?? ''), 0, 120), $lang, $name, $th, (string)($_POST['caption'] ?? ''), (float)($_POST['duration'] ?? 0), (int)($_POST['voice'] ?? 1), now(), setting('default_targets', 'fb,ig,yt')]);
    $vid = (int)$p->lastInsertId();
    logit('video_import', "video $vid ($prod)", ['id' => 0, 'name' => 'import']);
    json_out(['ok' => 1, 'video' => $vid]);
}
json_out(['error' => 'unknown'], 404);