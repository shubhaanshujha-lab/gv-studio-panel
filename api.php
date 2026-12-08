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
json_out(['error' => 'unknown'], 404);
