<?php
// तय समय वाले वीडियो पोस्ट करता है। GitHub वर्कर हर 15 मिनट पर बुलाता है (Hostinger cron भी लगा सकते हैं)।
require_once __DIR__ . '/post.php';
if (!worker_ok()) { http_response_code(403); exit('key'); }
@set_time_limit(280); ignore_user_abort(true);
$lock = fopen(ROOT . '/data/cron.lock', 'c'); if (!flock($lock, LOCK_EX | LOCK_NB)) exit("busy\n");
$rows = db()->query("SELECT id FROM videos WHERE status='scheduled' AND sched<='" . now() . "' ORDER BY sched LIMIT 3")->fetchAll(PDO::FETCH_COLUMN);
foreach ($rows as $id) { try { publish_video((int)$id); echo "posted $id\n"; } catch (Throwable $e) { echo "err $id " . $e->getMessage() . "\n"; } }
echo "done " . count($rows) . "\n";
