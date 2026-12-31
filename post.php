<?php
// Facebook पेज / Instagram रील / YouTube Shorts पर पोस्टिंग (आधिकारिक APIs)
require_once __DIR__ . '/lib.php';

function http(string $url, array $o = []): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $o['timeout'] ?? 120, CURLOPT_FOLLOWLOCATION => false, CURLOPT_HEADER => true]);
    if (!empty($o['post'])) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, $o['post']); }
    if (!empty($o['put'])) { curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PUT'); curl_setopt($ch, CURLOPT_POSTFIELDS, $o['put']); }
    if (!empty($o['headers'])) curl_setopt($ch, CURLOPT_HTTPHEADER, $o['headers']);
    $r = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $err = curl_error($ch); curl_close($ch);
    $hd = substr((string)$r, 0, $hs); $body = substr((string)$r, $hs);
    return ['code' => $code, 'head' => $hd, 'body' => $body, 'json' => json_decode($body, true), 'err' => $err];
}
function video_url(array $v): string { return rtrim(setting('public_base') ?: base_url(), '/') . '/media/' . $v['file']; }
function gerr(array $r): string { $j = $r['json'] ?? []; return $j['error']['message'] ?? $j['error_description'] ?? ($r['err'] ?: mb_substr($r['body'], 0, 200)); }

function post_fb(array $v): array {
    $pid = setting('fb_page_id'); $tok = setting('fb_page_token');
    if (!$pid || !$tok) throw new Exception('Facebook पेज ID/टोकन सेटिंग में नहीं है');
    $api = 'https://graph.facebook.com/v21.0';
    $s = http("$api/$pid/video_reels", ['post' => ['upload_phase' => 'start', 'access_token' => $tok]]);
    if (empty($s['json']['video_id'])) throw new Exception('FB start: ' . gerr($s));
    $vid = $s['json']['video_id']; $up = $s['json']['upload_url'] ?? "https://rupload.facebook.com/video-upload/v21.0/$vid";
    $path = ROOT . '/media/' . $v['file']; $size = filesize($path);
    $u = http($up, ['post' => file_get_contents($path), 'headers' => ['Authorization: OAuth ' . $tok, 'offset: 0', 'file_size: ' . $size, 'Content-Type: application/octet-stream'], 'timeout' => 600]);
    if (empty($u['json']['success'])) throw new Exception('FB upload: ' . gerr($u) . ' [' . $u['code'] . '] ' . mb_substr($u['body'], 0, 160));
    $f = http("$api/$pid/video_reels", ['post' => ['upload_phase' => 'finish', 'video_id' => $vid, 'video_state' => 'PUBLISHED', 'description' => $v['caption'], 'access_token' => $tok]]);
    if (empty($f['json']['success'])) throw new Exception('FB finish: ' . gerr($f));
    return ['id' => $vid, 'url' => "https://www.facebook.com/reel/$vid"];
}
/** Instagram कंटेनर के प्रोसेस होने तक रुकता है। लौटाता है ['ok' => true] या ['ok' => false, 'err' => '...']। */
function ig_wait(string $api, string $cid, string $tok, int $max = 120): array {
    @set_time_limit($max + 120);
    sleep(8);
    for ($t = 8; $t <= $max; $t += 5) {
        $s = http("$api/$cid?fields=status_code,status&access_token=$tok");
        $sc = $s['json']['status_code'] ?? '';
        if ($sc === 'FINISHED') return ['ok' => true];
        if ($sc === 'ERROR' || $sc === 'EXPIRED') return ['ok' => false, 'err' => (string)($s['json']['status'] ?? $sc)];
        sleep(5);
    }
    return ['ok' => false, 'err' => 'प्रोसेस होने में बहुत देर'];
}
/** तैयार कंटेनर पब्लिश करता है; "अभी तैयार नहीं" आए तो थोड़ा रुककर दोबारा। */
function ig_publish(string $api, string $id, string $cid, string $tok): string {
    for ($i = 0; $i < 3; $i++) {
        $p = http("$api/$id/media_publish", ['post' => ['creation_id' => $cid, 'access_token' => $tok]]);
        if (!empty($p['json']['id'])) return (string)$p['json']['id'];
        $sub = (int)($p['json']['error']['error_subcode'] ?? 0);
        if ($sub !== 2207027 && $i > 0) break;
        sleep(10);
    }
    throw new Exception('IG publish: ' . gerr($p));
}
function post_ig(array $v): array {
    $id = setting('ig_user_id'); $tok = setting('fb_page_token');
    if (!$id || !$tok) throw new Exception('Instagram ID/टोकन सेटिंग में नहीं है');
    $api = 'https://graph.facebook.com/v21.0';
    $path = ROOT . '/media/' . $v['file']; $size = filesize($path); $errs = [];

    // तरीका 1: फ़ाइल सीधे Instagram पर भेजना (resumable upload)
    $c = http("$api/$id/media", ['post' => ['media_type' => 'REELS', 'upload_type' => 'resumable', 'caption' => $v['caption'], 'share_to_feed' => 'true', 'access_token' => $tok]]);
    if (!empty($c['json']['id'])) {
        $cid = $c['json']['id'];
        $up = $c['json']['uri'] ?? "https://rupload.facebook.com/ig-api-upload/v21.0/$cid";
        $u = http($up, ['post' => file_get_contents($path), 'headers' => ['Authorization: OAuth ' . $tok, 'offset: 0', 'file_size: ' . $size, 'Content-Type: application/octet-stream'], 'timeout' => 600]);
        if (!empty($u['json']['success'])) {
            $w = ig_wait($api, $cid, $tok);
            if ($w['ok']) return ['id' => ig_publish($api, $id, $cid, $tok)];
            $errs[] = 'सीधा अपलोड: ' . $w['err'];
        } else $errs[] = 'सीधा अपलोड: ' . gerr($u) . ' [' . $u['code'] . ']';
    } else $errs[] = 'IG create: ' . gerr($c);

    // तरीका 2: नया कंटेनर, Instagram ख़ुद वीडियो का सार्वजनिक लिंक लेगा (2207076 जैसी प्रोसेसिंग गड़बड़ी पर अक्सर यही चल जाता है)
    $c2 = http("$api/$id/media", ['post' => ['media_type' => 'REELS', 'video_url' => video_url($v), 'caption' => $v['caption'], 'share_to_feed' => 'true', 'access_token' => $tok]]);
    if (!empty($c2['json']['id'])) {
        $w = ig_wait($api, $c2['json']['id'], $tok);
        if ($w['ok']) return ['id' => ig_publish($api, $id, $c2['json']['id'], $tok)];
        $errs[] = 'लिंक से: ' . $w['err'];
    } else $errs[] = 'लिंक से: ' . gerr($c2);

    throw new Exception('IG processing: ' . implode(' | ', $errs) . ' — यह अक्सर Instagram की तरफ़ की अस्थायी गड़बड़ी होती है, कुछ देर बाद "फिर से कोशिश" दबाएँ।');
}
function yt_token(): string {
    $cid = setting('yt_client_id'); $sec = setting('yt_client_secret'); $rt = setting('yt_refresh_token');
    if (!$cid || !$sec || !$rt) throw new Exception('YouTube क्रेडेंशियल्स सेटिंग में नहीं हैं');
    $r = http('https://oauth2.googleapis.com/token', ['post' => ['client_id' => $cid, 'client_secret' => $sec, 'refresh_token' => $rt, 'grant_type' => 'refresh_token']]);
    if (empty($r['json']['access_token'])) throw new Exception('YT token: ' . gerr($r));
    return $r['json']['access_token'];
}
function post_yt(array $v): array {
    $at = yt_token(); $path = ROOT . '/media/' . $v['file']; $size = filesize($path);
    $title = mb_substr(trim(strtok($v['caption'], "\n")) ?: $v['title'], 0, 90);
    if (stripos($title, '#shorts') === false) $title = mb_substr($title, 0, 80) . ' #Shorts';
    $meta = json_encode(['snippet' => ['title' => $title, 'description' => $v['caption'] . "\n\n#Shorts", 'categoryId' => '28', 'defaultLanguage' => $v['lang']], 'status' => ['privacyStatus' => 'public', 'selfDeclaredMadeForKids' => false]], JSON_UNESCAPED_UNICODE);
    $s = http('https://www.googleapis.com/upload/youtube/v3/videos?uploadType=resumable&part=snippet,status', ['post' => $meta, 'headers' => ["Authorization: Bearer $at", 'Content-Type: application/json; charset=UTF-8', "X-Upload-Content-Length: $size", 'X-Upload-Content-Type: video/mp4']]);
    if (!preg_match('/^location:\s*(\S+)/mi', $s['head'], $m)) throw new Exception('YT start: ' . gerr($s));
    $u = http(trim($m[1]), ['put' => file_get_contents($path), 'headers' => ["Authorization: Bearer $at", 'Content-Type: video/mp4'], 'timeout' => 600]);
    if (empty($u['json']['id'])) throw new Exception('YT upload: ' . gerr($u));
    // थंबनेल (चैनल सत्यापित न हो तो चुपचाप छोड़ दें)
    $tp = ROOT . '/media/' . $v['thumb'];
    if ($v['thumb'] && is_file($tp)) http('https://www.googleapis.com/upload/youtube/v3/thumbnails/set?videoId=' . $u['json']['id'], ['post' => file_get_contents($tp), 'headers' => ["Authorization: Bearer $at", 'Content-Type: image/' . (strtolower(pathinfo($tp, PATHINFO_EXTENSION)) === 'png' ? 'png' : 'jpeg')]]);
    return ['id' => $u['json']['id'], 'url' => 'https://youtube.com/shorts/' . $u['json']['id']];
}

/** एक वीडियो को उसके चुने हुए प्लेटफ़ॉर्म्स पर पोस्ट करता है; पहले से सफल प्लेटफ़ॉर्म दोबारा नहीं भेजता। */
function publish_video(int $id): array {
    $q = db()->prepare('SELECT * FROM videos WHERE id=?'); $q->execute([$id]); $v = $q->fetch();
    if (!$v) throw new Exception('वीडियो नहीं मिला');
    db()->prepare("UPDATE videos SET status='posting' WHERE id=?")->execute([$id]);
    $res = json_decode($v['result'] ?: '{}', true) ?: []; $fn = ['fb' => 'post_fb', 'ig' => 'post_ig', 'yt' => 'post_yt']; $allok = true;
    foreach (array_filter(explode(',', $v['targets'])) as $t) {
        if (!isset($fn[$t]) || !empty($res[$t]['ok'])) continue;
        try { $r = $fn[$t]($v); $res[$t] = ['ok' => 1] + $r; logit('post_ok', "video $id → $t", ['id' => 0, 'name' => 'scheduler']); }
        catch (Throwable $e) { $res[$t] = ['ok' => 0, 'err' => mb_substr($e->getMessage(), 0, 300)]; $allok = false; logit('post_fail', "video $id → $t: " . $e->getMessage(), ['id' => 0, 'name' => 'scheduler']); }
    }
    db()->prepare('UPDATE videos SET status=?, result=?, posted=? WHERE id=?')->execute([$allok ? 'posted' : 'failed', json_encode($res, JSON_UNESCAPED_UNICODE), $allok ? now() : null, $id]);
    return $res;
}
