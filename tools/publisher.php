<?php
/**
 * Nexora social publisher
 * Publishes due posts from schedule.json (in the nexora-social GitHub repo)
 * to the Nexora Facebook Page and Instagram business account via the Meta Graph API.
 *
 * Run by cron every 5 minutes:  php publisher.php
 * Options:  --dry        show what is due, publish nothing
 *           --only=ID    publish only this entry (ignores the due-time window)
 *           --net=ig|fb  limit --only to one network
 *           --prep       with --only: build the Instagram post and wait until it is ready, but don't publish
 *           --check      verify the token / account ids and exit
 */

date_default_timezone_set('Asia/Karachi');
$DIR = __DIR__;
$cfg = require $DIR . '/config.php';
$GV  = $cfg['graph_version'] ?? 'v23.0';
$G   = "https://graph.facebook.com/$GV";

$opts = getopt('', ['dry', 'only:', 'net:', 'check', 'prep', 'perms']);
$PREP = isset($opts['prep']);
$DRY  = isset($opts['dry']);
$ONLY = $opts['only'] ?? null;
$NET  = $opts['net'] ?? null;

$lock = fopen("$DIR/.lock", 'c');
if (!flock($lock, LOCK_EX | LOCK_NB)) { exit(0); }

function logmsg($m) { global $DIR; $l = date('Y-m-d H:i:s') . "  $m\n"; file_put_contents("$DIR/publisher.log", $l, FILE_APPEND); echo $l; }

function http($method, $url, $params = [], $headers = [], $timeout = 120) {
    $ch = curl_init();
    if ($method === 'GET' && $params) { $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($params); }
    curl_setopt_array($ch, [CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout,
        CURLOPT_HTTPHEADER => $headers, CURLOPT_FOLLOWLOCATION => true]);
    if ($method === 'POST') { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params)); }
    $body = curl_exec($ch); $err = curl_error($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $j = json_decode($body, true);
    if ($j === null) { $j = ['_raw' => substr((string)$body, 0, 500), '_curl' => $err]; }
    $j['_http'] = $code;
    return $j;
}
function g($method, $path, $params = []) {
    global $G, $cfg;
    $params['access_token'] = $cfg['page_token'];
    $r = http($method, "$G/$path", $params);
    if (isset($r['error'])) { throw new Exception("$path: " . ($r['error']['message'] ?? json_encode($r['error']))); }
    return $r;
}

// ---- media mirror: GitHub raw serves mp4 as octet-stream, so re-host on nexoracb.com ----
function mirror($url) {
    global $cfg;
    $ext = strtolower(pathinfo(parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION)) ?: 'bin';
    $name = substr(sha1($url), 0, 16) . ".$ext";
    $dst = rtrim($cfg['mirror_dir'], '/') . "/$name";
    if (!is_file($dst) || filesize($dst) < 1000) {
        $fp = fopen("$dst.part", 'w');
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_FILE => $fp, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 300]);
        curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch); fclose($fp);
        if ($code != 200) { @unlink("$dst.part"); throw new Exception("download $url failed ($code)"); }
        rename("$dst.part", $dst);
    }
    return rtrim($cfg['mirror_url'], '/') . "/$name";
}
function isVideo($u) { return (bool)preg_match('/\.(mp4|mov)$/i', parse_url($u, PHP_URL_PATH)); }

// ---- Instagram ----
function ig_wait($cid, $maxSec = 420) {
    $t = time();
    while (time() - $t < $maxSec) {
        $s = g('GET', $cid, ['fields' => 'status_code,status']);
        if (($s['status_code'] ?? '') === 'FINISHED') return;
        if (in_array($s['status_code'] ?? '', ['ERROR', 'EXPIRED'])) throw new Exception("IG container $cid: " . ($s['status'] ?? $s['status_code']));
        sleep(10);
    }
    throw new Exception("IG container $cid not ready after {$maxSec}s");
}
function ig_publish($e) {
    global $cfg; $ig = $cfg['ig_user_id'];
    $media = array_map('mirror', $e['media']); $cap = $e['text'] ?? '';
    $type = $e['type'];
    if ($type === 'STORY') {
        $p = ['media_type' => 'STORIES'];
        if (isVideo($media[0])) $p['video_url'] = $media[0]; else $p['image_url'] = $media[0];
        $c = g('POST', "$ig/media", $p)['id']; ig_wait($c);
    } elseif ($type === 'REEL') {
        $c = g('POST', "$ig/media", ['media_type' => 'REELS', 'video_url' => $media[0], 'caption' => $cap, 'share_to_feed' => 'true'])['id'];
        ig_wait($c);
    } elseif (count($media) > 1) {
        $kids = [];
        foreach ($media as $m) {
            $p = ['is_carousel_item' => 'true'];
            if (isVideo($m)) { $p['media_type'] = 'VIDEO'; $p['video_url'] = $m; } else { $p['image_url'] = $m; }
            $k = g('POST', "$ig/media", $p)['id']; ig_wait($k); $kids[] = $k;
        }
        $c = g('POST', "$ig/media", ['media_type' => 'CAROUSEL', 'children' => implode(',', $kids), 'caption' => $cap])['id'];
        ig_wait($c);
    } else {
        $c = g('POST', "$ig/media", ['image_url' => $media[0], 'caption' => $cap])['id']; ig_wait($c);
    }
    if (!empty($GLOBALS['PREP'])) return "container $c FINISHED (not published)";
    $r = g('POST', "$ig/media_publish", ['creation_id' => $c]);
    return $r['id'];
}

// ---- Facebook Page ----
function fb_upload_video($endpoint, $videoUrl, $finishParams) {
    global $cfg, $G; $page = $cfg['page_id'];
    $s = g('POST', "$page/$endpoint", ['upload_phase' => 'start']);
    $vid = $s['video_id'];
    $up = http('POST', $s['upload_url'] ?? "https://rupload.facebook.com/video-upload/{$GLOBALS['GV']}/$vid", [],
        ['Authorization: OAuth ' . $cfg['page_token'], 'file_url: ' . $videoUrl], 300);
    if (empty($up['success'])) throw new Exception("FB $endpoint upload failed: " . json_encode($up));
    g('POST', "$page/$endpoint", array_merge(['upload_phase' => 'finish', 'video_id' => $vid], $finishParams));
    return $vid;
}
function fb_publish($e) {
    global $cfg; $page = $cfg['page_id'];
    $media = array_map('mirror', $e['media']); $cap = $e['text'] ?? '';
    $type = $e['type'];
    if ($type === 'STORY') {
        if (isVideo($media[0])) return fb_upload_video('video_stories', $media[0], []);
        $ph = g('POST', "$page/photos", ['url' => $media[0], 'published' => 'false'])['id'];
        $r = g('POST', "$page/photo_stories", ['photo_id' => $ph]);
        return $r['post_id'] ?? $ph;
    }
    if ($type === 'REEL') {
        return fb_upload_video('video_reels', $media[0], ['video_state' => 'PUBLISHED', 'description' => $cap]);
    }
    if (count($media) > 1) {
        $ids = [];
        foreach ($media as $m) $ids[] = g('POST', "$page/photos", ['url' => $m, 'published' => 'false'])['id'];
        $p = ['message' => $cap];
        foreach ($ids as $i => $id) $p["attached_media[$i]"] = json_encode(['media_fbid' => $id]);
        return g('POST', "$page/feed", $p)['id'];
    }
    $r = g('POST', "$page/photos", ['url' => $media[0], 'caption' => $cap]);
    return $r['post_id'] ?? $r['id'];
}

// ---- main ----
if (isset($opts['perms'])) {
    $d = g('GET', 'debug_token', ['input_token' => $cfg['page_token']]);
    echo implode(',', $d['data']['scopes'] ?? []) . "\n"; exit(0);
}
if (isset($opts['check'])) {
    $me = g('GET', $cfg['page_id'], ['fields' => 'name,instagram_business_account{username}']);
    echo json_encode($me, JSON_PRETTY_PRINT) . "\n"; exit(0);
}

$sched = http('GET', $cfg['schedule_url'] . '?t=' . time());
if (empty($sched['posts'])) { logmsg('schedule fetch failed: ' . json_encode($sched)); exit(1); }
$stateFile = "$DIR/state.json";
$state = is_file($stateFile) ? json_decode(file_get_contents($stateFile), true) : [];
$now = time();
$window = ($cfg['catchup_hours'] ?? 6) * 3600;

foreach ($sched['posts'] as $e) {
    $id = $e['id']; $at = strtotime($e['at']);
    if ($ONLY !== null) { if ($id !== $ONLY) continue; }
    elseif ($at > $now || $at < $now - $window) continue;
    foreach (($e['networks'] ?? ['instagram', 'facebook']) as $net) {
        $k = $net === 'instagram' ? 'ig' : 'fb';
        if ($NET && $NET !== $k) continue;
        $st = $state[$id][$k] ?? ['status' => 'pending', 'tries' => 0];
        if ($st['status'] === 'published') continue;
        if ($st['tries'] >= ($cfg['max_tries'] ?? 3) && $ONLY === null) continue;
        if ($PREP) { if ($k !== 'ig' || $ONLY === null) continue; try { logmsg("PREP $id ig {$e['type']}: " . ig_publish($e)); } catch (Exception $ex) { logmsg("PREP FAIL $id ig: " . $ex->getMessage()); } continue; }
        if ($DRY) { logmsg("DRY due: $id $k {$e['type']} " . count($e['media']) . ' media'); continue; }
        try {
            $pid = $k === 'ig' ? ig_publish($e) : fb_publish($e);
            $st = ['status' => 'published', 'tries' => $st['tries'] + 1, 'post_id' => $pid, 'at' => date('c')];
            logmsg("OK   $id $k {$e['type']} -> $pid");
            if (!empty($e['first_comment']) && $e['type'] !== 'STORY') {
                try {
                    $target = $pid;
                    $cm = g('POST', "$target/comments", ['message' => $e['first_comment']]);
                    $st['comment_id'] = $cm['id'] ?? ''; logmsg("CMT  $id $k -> " . ($cm['id'] ?? '?'));
                } catch (Exception $ce) { logmsg("CMT  $id $k skipped: " . $ce->getMessage()); }
            }
        } catch (Exception $ex) {
            $st = ['status' => 'error', 'tries' => $st['tries'] + 1, 'error' => $ex->getMessage(), 'at' => date('c')];
            logmsg("FAIL $id $k {$e['type']}: " . $ex->getMessage());
        }
        $state[$id][$k] = $st;
        file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT));
    }
}

// tidy mirrored media older than 10 days
foreach (glob(rtrim($cfg['mirror_dir'], '/') . '/*') as $f) { if (is_file($f) && filemtime($f) < $now - 10 * 86400) @unlink($f); }
