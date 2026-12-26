<?php
/**
 * One-time setup: turns a short-lived user token (from Graph API Explorer) into a
 * never-expiring Page token, finds the Page and Instagram ids, and writes config.php.
 * Usage:  php setup.php   (reads app_id, app_secret from setup.json and the user token from token.txt)
 * Both input files are deleted when it finishes.
 */
$DIR = __DIR__;
$in = is_file("$DIR/setup.json") ? json_decode(file_get_contents("$DIR/setup.json"), true) : [];
$userTok = trim(file_get_contents("$DIR/token.txt"));
$GV = 'v23.0'; $G = "https://graph.facebook.com/$GV";
function get($url, $p) { $r = json_decode(file_get_contents($url . '?' . http_build_query($p)), true); if (!$r || isset($r['error'])) { fwrite(STDERR, "ERR " . json_encode($r['error'] ?? $r) . "\n"); exit(1);} return $r; }
if (!empty($in['app_secret'])) { $ll = get("$G/oauth/access_token", ['grant_type' => 'fb_exchange_token', 'client_id' => $in['app_id'], 'client_secret' => $in['app_secret'], 'fb_exchange_token' => $userTok]); } else { $ll = ['access_token' => $userTok]; }
$pages = get("$G/me/accounts", ['access_token' => $ll['access_token'], 'fields' => 'id,name,access_token,instagram_business_account{id,username}']);
$page = null;
foreach ($pages['data'] as $p) { if (!empty($p['instagram_business_account'])) { $page = $p; break; } }
if (!$page) { $page = $pages['data'][0] ?? null; }
if (!$page) { fwrite(STDERR, "No Page found for this token\n"); exit(1); }
$cfg = [
    'graph_version' => $GV,
    'page_id' => $page['id'],
    'page_name' => $page['name'],
    'page_token' => $page['access_token'],
    'ig_user_id' => $page['instagram_business_account']['id'] ?? '',
    'ig_username' => $page['instagram_business_account']['username'] ?? '',
    'schedule_url' => 'https://raw.githubusercontent.com/nexoracbsocial/nexora-social/main/schedule.json',
    'mirror_dir' => '/home/u931254193/domains/nexoracb.com/public_html/social/pub',
    'mirror_url' => 'https://nexoracb.com/social/pub',
    'catchup_hours' => 6,
    'max_tries' => 3,
];
file_put_contents("$DIR/config.php", "<?php\nreturn " . var_export($cfg, true) . ";\n");
chmod("$DIR/config.php", 0600);
@unlink("$DIR/token.txt"); @unlink("$DIR/setup.json");
echo "Configured: Page '{$cfg['page_name']}' ({$cfg['page_id']}), Instagram @{$cfg['ig_username']} ({$cfg['ig_user_id']})\n";
$dbg = get("$G/debug_token", ['input_token' => $cfg['page_token'], 'access_token' => $cfg['page_token']]);
echo "Page token expires: " . (($dbg['data']['expires_at'] ?? 0) ? date('c', $dbg['data']['expires_at']) : 'never') . "\n";
echo "Scopes: " . implode(',', $dbg['data']['scopes'] ?? []) . "\n";
