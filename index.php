<?php
declare(strict_types=1);
define('APP_NAME', 'AccessRequestarr');
define('APP_REPO', 'MoreBloodWine/AccessRequestarr');
define('APP_BRANCH', 'main');
define('APP_VERSION', '1.0.0');
$sysTz = trim(@file_get_contents('/etc/timezone') ?: 'America/New_York');
@date_default_timezone_set($sysTz);
@session_start();
define('DATA_FILE', __DIR__ . '/data.json');


function loadAppState(): array {
    $def = ['setup_done' => false, 'admin_pass_hash' => '', 'jellyfin_url' => '', 'jellyfin_api_key' => '', 'smtp_user' => '', 'smtp_pass' => '', 'smtp_from_name' => 'AccessRequestarr', 'email_subject' => 'Jellyfin Access Approved', 'email_body' => "Hi {username},\n\nYour Jellyfin account is ready!\nURL: {url}\nUsername: {username}\nPassword: (chosen at signup)", 'req_subject' => 'New Jellyfin Access Request: {username}', 'req_body' => "New access request submitted:\n\nUsername: {username}\nEmail: {email}\nMemo: {memo}\n\nOpen AccessRequestarr on your local network to approve or deny.", 'deny_subject' => 'Jellyfin Access Request Update', 'deny_body' => "Hi {username},\n\nYour request for Jellyfin access was not approved at this time.", 'requests' => []];
    if (!file_exists(DATA_FILE)) { @file_put_contents(DATA_FILE, json_encode($def, JSON_PRETTY_PRINT)); @chmod(DATA_FILE, 0666); return $def; }
    $d = json_decode((string)@file_get_contents(DATA_FILE), true);
    return is_array($d) ? array_merge($def, $d) : $def;
}
function saveAppState(array $st): bool { $ok = @file_put_contents(DATA_FILE, json_encode($st, JSON_PRETTY_PRINT), LOCK_EX) !== false; @chmod(DATA_FILE, 0666); return $ok; }
function isLocalAdminIp(): bool { $host = preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')); if ($host !== '' && $host !== 'localhost' && $host !== '127.0.0.1' && $host !== '::1') { if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || (strpos($host, '192.168.') !== 0 && strpos($host, '10.') !== 0 && !preg_match('/^172\.(1[6-9]|2[0-9]|3[0-1])\./', $host))) return false; } $ip = $_SERVER['REMOTE_ADDR'] ?? ''; if ($ip === '127.0.0.1' || $ip === '::1') return true; $srv = $_SERVER['SERVER_ADDR'] ?? ''; if ($srv !== '' && $ip === $srv) return true; return (bool)(filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && (strpos($ip, '192.168.') === 0 || strpos($ip, '10.') === 0 || preg_match('/^172\.(1[6-9]|2[0-9]|3[0-1])\./', $ip))); }
function getLivePublicJellyfinUrl(string $internalUrl): string {
    $ctx = stream_context_create(['http' => ['timeout' => 5, 'user_agent' => 'AccessRequestarr']]);
    $wanIp = '';
    foreach (['https://api.' . 'ipify.org', 'https://ifconfig.' . 'me/ip'] as $ep) {
        $res = trim((string)@file_get_contents($ep, false, $ctx));
        if (filter_var($res, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) { $wanIp = $res; break; }
    }
    if ($wanIp === '') return rtrim($internalUrl, '/');
    $parts = parse_url($internalUrl);
    $scheme = $parts['scheme'] ?? 'http';
    $port = isset($parts['port']) ? (':' . $parts['port']) : '';
    return $scheme . '://' . $wanIp . $port;
}
function isAdmin(): bool { return !empty($_SESSION['ar_admin']); }
function probeTrailerFile(string $fp, array &$cache, bool &$dirty): array {
    $key = $fp . '|' . (int)@filemtime($fp) . '|' . (int)@filesize($fp);
    if (isset($cache[$key]) && is_array($cache[$key])) return $cache[$key];
    $ext = strtolower(pathinfo($fp, PATHINFO_EXTENSION));
    $res = ['ok' => false, 'mime' => 'video/mp4'];
    $fh = @fopen($fp, 'rb');
    $head = '';
    if ($fh) {
        $head = (string)@fread($fh, 262144);
        if (@fseek($fh, -262144, SEEK_END) === 0) $head .= (string)@fread($fh, 262144);
        @fclose($fh);
    }
    if ($head !== '') {
        if ($ext === 'mkv' || $ext === 'webm' || strncmp($head, "\x1A\x45\xDF\xA3", 4) === 0) {
            $badV = (strpos($head, 'V_MPEGH/ISO/HEVC') !== false);
            $badA = (strpos($head, 'A_EAC3') !== false || strpos($head, 'A_AC3') !== false || strpos($head, 'A_DTS') !== false || strpos($head, 'A_TRUEHD') !== false);
            $goodV = (strpos($head, 'V_VP9') !== false || strpos($head, 'V_VP8') !== false || strpos($head, 'V_AV1') !== false || strpos($head, 'V_MPEG4/ISO/AVC') !== false);
            if ($goodV && !$badV && !$badA) {
                $isWebm = (strpos($head, 'V_VP9') !== false || strpos($head, 'V_VP8') !== false || strpos($head, 'V_AV1') !== false || $ext === 'webm');
                $res = ['ok' => true, 'mime' => $isWebm ? 'video/webm' : 'video/mp4'];
            }
        } elseif (in_array($ext, ['mp4', 'm4v', 'mov'], true)) {
            $badV = (strpos($head, 'hev1') !== false || strpos($head, 'hvc1') !== false);
            $badA = (strpos($head, 'ec-3') !== false || strpos($head, 'ac-3') !== false || strpos($head, 'dtsc') !== false);
            if (!$badV && !$badA) $res = ['ok' => true, 'mime' => 'video/mp4'];
        }
    }
    $cache[$key] = $res; $dirty = true; return $res;
}
function buildMediaDirIndex(): array {
    static $idx = null;
    if ($idx !== null) return $idx;
    $idx = ['Movie' => [], 'TV Show' => []];
    $roots = ['Movie' => '/media/Movies', 'TV Show' => '/media/TV Shows'];
    foreach ($roots as $kind => $root) {
        if (!is_dir($root)) continue;
        foreach ((@scandir($root) ?: []) as $dn) {
            if ($dn === '.' || $dn === '..') continue;
            $full = $root . '/' . $dn;
            if (!is_dir($full)) continue;
            $norm = strtolower(trim(preg_replace('/[^a-z0-9]+/i', ' ', $dn)));
            if ($norm !== '') $idx[$kind][$norm] = $full;
            $noYr = strtolower(trim(preg_replace('/[^a-z0-9]+/i', ' ', preg_replace('/\s*\(\d{4}\)\s*$/', '', $dn))));
            if ($noYr !== '' && !isset($idx[$kind][$noYr])) $idx[$kind][$noYr] = $full;
        }
    }
    return $idx;
}
function findLocalTrailer(string $itemPath, array &$cache, bool &$dirty, string $name = '', string $type = 'Movie', string $year = ''): array {
    $dir = '';
    if ($itemPath !== '') {
        $dir = is_dir($itemPath) ? rtrim($itemPath, '/') : dirname($itemPath);
        if ($dir === '' || $dir === '.' || !is_dir($dir)) $dir = '';
    }
    if ($dir === '' && $name !== '') {
        $idx = buildMediaDirIndex();
        $k1 = strtolower(trim(preg_replace('/[^a-z0-9]+/i', ' ', $name . ($year !== '' ? (' ' . $year) : ''))));
        $k2 = strtolower(trim(preg_replace('/[^a-z0-9]+/i', ' ', $name)));
        if ($k1 !== '' && isset($idx[$type][$k1])) $dir = $idx[$type][$k1];
        elseif ($k2 !== '' && isset($idx[$type][$k2])) $dir = $idx[$type][$k2];
    }
    if ($dir === '' || !is_dir($dir)) return ['ok' => false];
    $dirs = [$dir];
    foreach (['trailers','Trailers','trailer','Trailer'] as $sub) { if (is_dir("$dir/$sub")) $dirs[] = "$dir/$sub"; }
    foreach ($dirs as $i => $sd) {
        foreach ((@scandir($sd) ?: []) as $fn) {
            $full = "$sd/$fn";
            if ($fn === '.' || $fn === '..' || !is_file($full)) continue;
            if (!in_array(strtolower(pathinfo($fn, PATHINFO_EXTENSION)), ['mp4','mkv','webm','mov','m4v'], true)) continue;
            if ($i > 0 || stripos($fn, 'trailer') !== false) { $pr = probeTrailerFile($full, $cache, $dirty); if (!empty($pr['ok'])) return ['ok' => true, 'path' => $full, 'mime' => $pr['mime']]; }
        }
    }
    return ['ok' => false];
}
function jfRequest(string $url, string $apiKey, string $method = 'GET', ?array $payload = null): array {
    $hdrs = ['Accept: application/json', 'X-Emby-Token: ' . $apiKey, 'Authorization: MediaBrowser Token="' . $apiKey . '"'];
    $opts = ['http' => ['method' => $method, 'timeout' => 15, 'ignore_errors' => true]];
    if ($payload !== null) { $hdrs[] = 'Content-Type: application/json'; $opts['http']['content'] = json_encode($payload); }
    $opts['http']['header'] = implode("\r\n", $hdrs) . "\r\n";
    $body = @file_get_contents($url, false, stream_context_create($opts));
    $code = (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) ? (int)$m[1] : 0;
    return ['code' => $code, 'body' => $body, 'json' => is_string($body) ? json_decode($body, true) : null];
}


function sendGmailSmtp(string $user, string $appPass, string $fromName, string $to, string $subject, string $bodyText): array {
    if ($user === '' || $appPass === '') return ['ok' => false, 'error' => 'Gmail or App Password missing.'];
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'error' => 'Invalid recipient email.'];
    $cp = preg_replace('/\s+/', '', $appPass);
    $sock = @stream_socket_client('tcp://smtp.' . 'gmail.com:587', $en, $es, 15);
    if (!$sock) return ['ok' => false, 'error' => "SMTP connect failed: $es ($en)"];
    stream_set_timeout($sock, 15);
    $rd = function() use ($sock): string { $r = ''; while ($l = fgets($sock, 515)) { $r .= $l; if (isset($l[3]) && $l[3] === ' ') break; } return $r; };
    $cm = function(string $c, string $ex) use ($sock, $rd): array { fwrite($sock, $c . "\r\n"); $r = $rd(); return strpos($r, $ex) === 0 ? ['ok' => true] : ['ok' => false, 'error' => trim($r) ?: "SMTP err $c"]; };
    if (strpos($rd(), '220') !== 0) { fclose($sock); return ['ok' => false, 'error' => 'SMTP greeting failed']; }
    foreach ([['EHLO localhost','250'],['STARTTLS','220']] as [$c,$e]) { $r = $cm($c,$e); if (!$r['ok']) { fclose($sock); return $r; } }
    if (!@stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) { fclose($sock); return ['ok' => false, 'error' => 'TLS failed']; }
    foreach ([['EHLO localhost','250'],['AUTH LOGIN','334'],[base64_encode($user),'334'],[base64_encode($cp),'235'],["MAIL FROM:<{$user}>",'250'],["RCPT TO:<{$to}>",'250'],['DATA','354']] as [$c,$e]) { $r = $cm($c,$e); if (!$r['ok']) { fclose($sock); return $r; } }
    $sf = preg_replace('/[\r\n"]+/', '', $fromName ?: 'AccessRequestarr'); $ss = preg_replace('/[\r\n]+/', ' ', $subject);
    $msg = "From: \"{$sf}\" <{$user}>\r\nTo: <{$to}>\r\nSubject: {$ss}\r\nDate: " . date('r') . "\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n" . str_replace("\n.", "\n..", str_replace(["\r\n","\r"], "\n", $bodyText)) . "\r\n.";
    $r = $cm($msg, '250'); @fwrite($sock, "QUIT\r\n"); @fclose($sock);
    return $r['ok'] ? ['ok' => true] : $r;
}

if (isset($_GET['action'])) {
    @ini_set('display_errors', '0');
    header('Content-Type: application/json');
    $act = $_GET['action'];
    if ($act === 'save_settings') { if (!isAdmin()) { echo json_encode(['ok' => false, 'error' => 'Admin required.']); exit; } $in = json_decode((string)file_get_contents('php://input'), true) ?: []; $st = loadAppState(); $st['jellyfin_url'] = rtrim(trim((string)($in['jellyfin_url'] ?? '')), '/'); $st['jellyfin_api_key'] = trim((string)($in['jellyfin_api_key'] ?? '')); $st['smtp_user'] = trim((string)($in['smtp_user'] ?? '')); $st['smtp_pass'] = trim((string)($in['smtp_pass'] ?? '')); $st['smtp_from_name'] = trim((string)($in['smtp_from_name'] ?? 'AccessRequestarr')) ?: 'AccessRequestarr'; $st['email_subject'] = trim((string)($in['email_subject'] ?? '')) ?: 'Jellyfin Access Approved'; $st['email_body'] = trim((string)($in['email_body'] ?? '')) ?: "Hi {username},\n\nYour Jellyfin account is ready!\nURL: {url}\nUsername: {username}\nPassword: (chosen at signup)"; $st['req_subject'] = trim((string)($in['req_subject'] ?? '')) ?: 'New Jellyfin Access Request: {username}'; $st['req_body'] = trim((string)($in['req_body'] ?? '')) ?: "New access request submitted:\n\nUsername: {username}\nEmail: {email}\nMemo: {memo}\n\nOpen AccessRequestarr on your local network to approve or deny."; $st['deny_subject'] = trim((string)($in['deny_subject'] ?? '')) ?: 'Jellyfin Access Request Update'; $st['deny_body'] = trim((string)($in['deny_body'] ?? '')) ?: "Hi {username},\n\nYour request for Jellyfin access was not approved at this time."; $np = (string)($in['new_admin_pass'] ?? ''); if ($np !== '') { if (strlen($np) < 6) { echo json_encode(['ok' => false, 'error' => 'Password min 6 chars.']); exit; } $st['admin_pass_hash'] = password_hash($np, PASSWORD_DEFAULT); } saveAppState($st); echo json_encode(['ok' => true]); exit; }
    if ($act === 'test_email') { $st = loadAppState(); if (!empty($st['setup_done']) && !isAdmin()) { echo json_encode(['ok' => false, 'error' => 'Admin required.']); exit; } $in = json_decode((string)file_get_contents('php://input'), true) ?: []; $st = loadAppState(); $u = trim((string)($in['smtp_user'] ?? $st['smtp_user'])); $pw = trim((string)($in['smtp_pass'] ?? $st['smtp_pass'])); $fn = trim((string)($in['smtp_from_name'] ?? $st['smtp_from_name'])) ?: 'AccessRequestarr'; $to = trim((string)($in['test_to'] ?? $u)); $tKind = (string)($in['test_kind'] ?? ''); if ($tKind !== '') { $ju = rtrim((string)($in['jellyfin_url'] ?? $st['jellyfin_url']), '/'); $pubUrl = $ju !== '' ? getLivePublicJellyfinUrl($ju) : 'http://example.com:8096'; $sub = str_replace(['{username}', '{email}', '{memo}', '{url}'], ['SampleUser', $to, 'Sample access memo', $pubUrl], (string)($in['subject'] ?? 'AccessRequestarr Test')); $bod = str_replace(['{username}', '{email}', '{memo}', '{url}'], ['SampleUser', $to, 'Sample access memo', $pubUrl], (string)($in['body'] ?? 'Test body')); echo json_encode(sendGmailSmtp($u, $pw, $fn, $to, '[TEST] ' . $sub, $bod)); exit; } echo json_encode(sendGmailSmtp($u, $pw, $fn, $to, 'AccessRequestarr Test Email', 'SMTP test OK at ' . date('Y-m-d H:i:s T'))); exit; }
    if ($act === 'approve_request') { if (!isAdmin()) { echo json_encode(['ok' => false, 'error' => 'Admin required.']); exit; } $in = json_decode((string)file_get_contents('php://input'), true) ?: []; $id = (string)($in['id'] ?? ''); $st = loadAppState(); $ju = rtrim((string)$st['jellyfin_url'], '/'); $jk = (string)$st['jellyfin_api_key']; if ($ju === '' || $jk === '') { echo json_encode(['ok' => false, 'error' => 'Configure Jellyfin first.']); exit; } foreach ($st['requests'] as $k => $r) { if (($r['id'] ?? '') === $id && ($r['status'] ?? '') === 'pending') { $cr = jfRequest($ju . '/Users/New', $jk, 'POST', ['Name' => $r['username'], 'Password' => $r['password']]); if ($cr['code'] < 200 || $cr['code'] >= 300 || empty($cr['json']['Id'])) { echo json_encode(['ok' => false, 'error' => 'Jellyfin HTTP ' . $cr['code']]); exit; } $nt = ''; if ($st['smtp_user'] !== '' && $st['smtp_pass'] !== '') { $pubUrl = getLivePublicJellyfinUrl($ju); $subTpl = str_replace(['{username}', '{url}'], [$r['username'], $pubUrl], (string)($st['email_subject'] ?: 'Jellyfin Access Approved')); $bodyTpl = str_replace(['{username}', '{url}'], [$r['username'], $pubUrl], (string)($st['email_body'] ?: "Hi {$r['username']},\n\nYour Jellyfin account is ready!\nURL: {$ju}\nUsername: {$r['username']}\nPassword: (chosen at signup)")); $mr = sendGmailSmtp($st['smtp_user'], $st['smtp_pass'], $st['smtp_from_name'], $r['email'], $subTpl, $bodyTpl); $nt = $mr['ok'] ? ' Email sent.' : ' (Email err: ' . ($mr['error'] ?? '') . ')'; } $st['requests'][$k]['status'] = 'approved'; $st['requests'][$k]['password'] = ''; $st['requests'][$k]['resolved_at'] = date('Y-m-d H:i:s'); saveAppState($st); echo json_encode(['ok' => true, 'message' => 'User "' . $r['username'] . '" created.' . $nt]); exit; } } echo json_encode(['ok' => false, 'error' => 'Request not found.']); exit; }
    if ($act === 'deny_request') { if (!isAdmin()) { echo json_encode(['ok' => false, 'error' => 'Admin required.']); exit; } $in = json_decode((string)file_get_contents('php://input'), true) ?: []; $id = (string)($in['id'] ?? ''); $st = loadAppState(); foreach ($st['requests'] as $k => $r) { if (($r['id'] ?? '') === $id) { $nt = ''; if ($st['smtp_user'] !== '' && $st['smtp_pass'] !== '' && !empty($r['email'])) { $dSub = str_replace(['{username}', '{email}'], [$r['username'], $r['email']], (string)($st['deny_subject'] ?? 'Jellyfin Access Request Update')); $dBody = str_replace(['{username}', '{email}'], [$r['username'], $r['email']], (string)($st['deny_body'] ?? "Hi {$r['username']},\n\nYour request for Jellyfin access was not approved at this time.")); $mr = sendGmailSmtp($st['smtp_user'], $st['smtp_pass'], $st['smtp_from_name'], $r['email'], $dSub, $dBody); $nt = $mr['ok'] ? ' Denial email sent.' : ' (Email err: ' . ($mr['error'] ?? '') . ')'; } $st['requests'][$k]['status'] = 'denied'; $st['requests'][$k]['password'] = ''; $st['requests'][$k]['resolved_at'] = date('Y-m-d H:i:s'); saveAppState($st); echo json_encode(['ok' => true, 'message' => 'Request denied.' . $nt]); exit; } } echo json_encode(['ok' => false, 'error' => 'Request not found.']); exit; }

    if ($act === 'first_time_setup') {
        $st = loadAppState();
        if (!empty($st['setup_done'])) { echo json_encode(['ok' => false, 'error' => 'Setup already completed.']); exit; }
        $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
        $ap = (string)($in['admin_pass'] ?? '');
        $ju = rtrim(trim((string)($in['jellyfin_url'] ?? '')), '/');
        $jk = trim((string)($in['jellyfin_api_key'] ?? ''));
        if (strlen($ap) < 6) { echo json_encode(['ok' => false, 'error' => 'Admin password must be at least 6 characters.']); exit; }
        $su = trim((string)($in['smtp_user'] ?? '')); $sp = trim((string)($in['smtp_pass'] ?? '')); if ($ju === '' || $jk === '' || $su === '' || $sp === '') { echo json_encode(['ok' => false, 'error' => 'Jellyfin URL, Jellyfin API Key, Gmail Address, and Google App Password are all required.']); exit; }
        $chk = jfRequest($ju . '/System/Info', $jk);
        if ($chk['code'] !== 200) { echo json_encode(['ok' => false, 'error' => 'Could not connect to Jellyfin (HTTP ' . $chk['code'] . '). Check URL and API Key.']); exit; }
        $st['admin_pass_hash'] = password_hash($ap, PASSWORD_DEFAULT);
        $st['jellyfin_url'] = $ju;
        $st['jellyfin_api_key'] = $jk;
        $st['smtp_user'] = trim((string)($in['smtp_user'] ?? ''));
        $st['smtp_pass'] = trim((string)($in['smtp_pass'] ?? ''));
        $st['smtp_from_name'] = trim((string)($in['smtp_from_name'] ?? 'AccessRequestarr')) ?: 'AccessRequestarr';
        $st['setup_done'] = true;
        saveAppState($st);
        $_SESSION['ar_admin'] = true;
        echo json_encode(['ok' => true]); exit;
    }
    if ($act === 'test_jellyfin') {
        $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
        $st = loadAppState();
        if (!empty($st['setup_done']) && !isAdmin()) { echo json_encode(['ok' => false, 'error' => 'Admin required.']); exit; }
        $ju = rtrim(trim((string)($in['jellyfin_url'] ?? $st['jellyfin_url'])), '/');
        $jk = trim((string)($in['jellyfin_api_key'] ?? $st['jellyfin_api_key']));
        if ($ju === '' || $jk === '') { echo json_encode(['ok' => false, 'error' => 'Enter Jellyfin URL and API Key first.']); exit; }
        $res = jfRequest($ju . '/System/Info', $jk);
        if ($res['code'] !== 200) { echo json_encode(['ok' => false, 'error' => 'Jellyfin connection failed (HTTP ' . $res['code'] . ')']); exit; }
        echo json_encode(['ok' => true, 'server' => ($res['json']['ServerName'] ?? 'Jellyfin'), 'version' => ($res['json']['Version'] ?? '')]); exit;
    }
    if ($act === 'changelog') { $f = __DIR__ . '/CHANGELOG.md'; echo json_encode(['ok' => true, 'content' => (file_exists($f) ? (string)file_get_contents($f) : 'No CHANGELOG.md found.')]); exit; }
    if ($act === 'state') { $st = loadAppState(); $canAdm = isLocalAdminIp(); $pend = count(array_filter($st['requests'], function($r) { return ($r['status'] ?? '') === 'pending'; })); $out = ['ok' => true, 'setup_done' => !empty($st['setup_done']), 'can_admin' => $canAdm, 'is_admin' => ($canAdm && isAdmin()), 'pending_count' => $pend, 'configured' => ($st['jellyfin_url'] !== '' && $st['jellyfin_api_key'] !== '')]; if (isAdmin()) { $out['settings'] = ['jellyfin_url' => $st['jellyfin_url'], 'jellyfin_api_key' => $st['jellyfin_api_key'], 'smtp_user' => $st['smtp_user'], 'smtp_pass' => $st['smtp_pass'], 'smtp_from_name' => $st['smtp_from_name'], 'email_subject' => $st['email_subject'], 'email_body' => $st['email_body'], 'req_subject' => ($st['req_subject'] ?? 'New Jellyfin Access Request: {username}'), 'req_body' => ($st['req_body'] ?? "New access request submitted:\n\nUsername: {username}\nEmail: {email}\nMemo: {memo}\n\nOpen AccessRequestarr on your local network to approve or deny."), 'deny_subject' => ($st['deny_subject'] ?? 'Jellyfin Access Request Update'), 'deny_body' => ($st['deny_body'] ?? "Hi {username},\n\nYour request for Jellyfin access was not approved at this time.")]; $out['requests'] = array_values(array_map(function($r) { unset($r['password']); return $r; }, $st['requests'])); } echo json_encode($out); exit; }
    if ($act === 'trailer') {
        $id = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($_GET['id'] ?? ''));
        $st = loadAppState();
        $e = ($id !== '' && isset($st['trailer_map'][$id])) ? $st['trailer_map'][$id] : null;
        $fp = is_array($e) ? (string)($e['path'] ?? '') : (string)$e;
        $mime = is_array($e) ? (string)($e['mime'] ?? 'video/mp4') : 'video/mp4';
        if ($fp === '' || strpos($fp, '/media/') !== 0 || !is_file($fp)) { http_response_code(404); exit; }
        $sz = (int)filesize($fp); $stB = 0; $enB = max(0, $sz - 1);
        @ini_set('zlib.output_compression', 'Off');
        header('Content-Type: ' . $mime); header('Accept-Ranges: bytes'); header('Cache-Control: private, max-age=3600');
        if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/i', $_SERVER['HTTP_RANGE'], $rm)) {
            if ($rm[1] !== '') $stB = (int)$rm[1];
            if ($rm[2] !== '') $enB = min($enB, (int)$rm[2]);
            if ($stB > $enB || $stB >= $sz) { http_response_code(416); header("Content-Range: bytes */$sz"); exit; }
            http_response_code(206); header("Content-Range: bytes $stB-$enB/$sz");
        }
        $len = ($enB - $stB) + 1; header('Content-Length: ' . $len);
        if ($fh = @fopen($fp, 'rb')) { fseek($fh, $stB); $rem = $len; while ($rem > 0 && !feof($fh)) { $c = fread($fh, min(65536, $rem)); if ($c === false || $c === '') break; echo $c; flush(); $rem -= strlen($c); } fclose($fh); }
        exit;
    }
    if ($act === 'library') { $st = loadAppState(); $ju = rtrim((string)$st['jellyfin_url'], '/'); $jk = (string)$st['jellyfin_api_key']; if ($ju === '' || $jk === '') { echo json_encode(['ok' => true, 'configured' => false, 'items' => []]); exit; } $uRes = jfRequest($ju . '/Users', $jk); $uid = ''; if ($uRes['code'] === 200 && is_array($uRes['json'])) { foreach ($uRes['json'] as $u) { if (!empty($u['Policy']['IsAdministrator']) && !empty($u['Id'])) { $uid = $u['Id']; break; } } if ($uid === '' && !empty($uRes['json'][0]['Id'])) $uid = $uRes['json'][0]['Id']; } $basePath = $uid !== '' ? ('/Users/' . rawurlencode($uid) . '/Items') : '/Items'; $res = jfRequest($ju . $basePath . '?Recursive=true&IncludeItemTypes=Movie,Series&CollapseBoxSetItems=false&Fields=ProductionYear,CommunityRating,OfficialRating,Genres,Overview,RunTimeTicks,Taglines,Studios,Path&SortBy=SortName&SortOrder=Ascending', $jk); if ($res['code'] !== 200 || !isset($res['json']['Items'])) { echo json_encode(['ok' => false, 'error' => 'Jellyfin HTTP ' . $res['code']]); exit; } $items = []; $tMap = []; $pCache = is_array($st['trailer_probe_cache'] ?? null) ? $st['trailer_probe_cache'] : []; $pDirty = false; foreach ($res['json']['Items'] as $it) { $iid = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($it['Id'] ?? '')); $tf = findLocalTrailer((string)($it['Path'] ?? ''), $pCache, $pDirty, (string)($it['Name'] ?? ''), ($it['Type'] ?? '') === 'Series' ? 'TV Show' : 'Movie', (string)($it['ProductionYear'] ?? '')); if ($iid !== '' && !empty($tf['ok'])) $tMap[$iid] = ['path' => $tf['path'], 'mime' => $tf['mime']]; $rtMin = !empty($it['RunTimeTicks']) ? (int)round(((float)$it['RunTimeTicks']) / 600000000) : 0; $studios = array_values(array_filter(array_map(function($st){ return is_array($st) ? ($st['Name'] ?? '') : (string)$st; }, $it['Studios'] ?? []))); $items[] = ['id' => $iid, 'has_trailer' => !empty($tf['ok']), 'name' => $it['Name'] ?? 'Untitled', 'type' => ($it['Type'] ?? '') === 'Series' ? 'TV Show' : 'Movie', 'year' => $it['ProductionYear'] ?? '', 'rating' => $it['OfficialRating'] ?? '', 'score' => isset($it['CommunityRating']) ? round((float)$it['CommunityRating'], 1) : null, 'genres' => array_values($it['Genres'] ?? []), 'overview' => trim((string)($it['Overview'] ?? '')), 'runtime' => $rtMin, 'tagline' => trim((string)(($it['Taglines'][0] ?? ''))), 'studios' => array_slice($studios, 0, 3)]; } if ($pDirty || ($st['trailer_map'] ?? []) !== $tMap) { $st['trailer_probe_cache'] = $pCache; $st['trailer_map'] = $tMap; saveAppState($st); } echo json_encode(['ok' => true, 'configured' => true, 'items' => $items]); exit; }
    if ($act === 'submit_request') { $in = json_decode((string)file_get_contents('php://input'), true) ?: []; $u = trim((string)($in['username'] ?? '')); $pw = (string)($in['password'] ?? ''); $em = trim((string)($in['email'] ?? '')); $mm = trim((string)($in['memo'] ?? '')); if ($u !== preg_replace('/[^A-Za-z0-9._-]/', '', $u) || strlen($u) < 3) { echo json_encode(['ok' => false, 'error' => 'Username min 3 chars (letters, numbers, ., _, -).']); exit; } if (strlen($pw) < 6) { echo json_encode(['ok' => false, 'error' => 'Password min 6 chars.']); exit; } if (!filter_var($em, FILTER_VALIDATE_EMAIL)) { echo json_encode(['ok' => false, 'error' => 'Invalid email.']); exit; } $st = loadAppState(); foreach ($st['requests'] as $ex) { if (strcasecmp($ex['username'] ?? '', $u) === 0 && ($ex['status'] ?? '') === 'pending') { echo json_encode(['ok' => false, 'error' => 'Pending request already exists.']); exit; } } $st['requests'][] = ['id' => bin2hex(random_bytes(8)), 'username' => $u, 'password' => $pw, 'email' => $em, 'memo' => $mm, 'status' => 'pending', 'created_at' => date('Y-m-d H:i:s'), 'resolved_at' => '']; saveAppState($st); if ($st['smtp_user'] !== '' && $st['smtp_pass'] !== '') { $memoTxt = $mm !== '' ? $mm : '(none)'; $rSub = str_replace(['{username}', '{email}', '{memo}'], [$u, $em, $memoTxt], (string)($st['req_subject'] ?? 'New Jellyfin Access Request: {username}')); $rBody = str_replace(['{username}', '{email}', '{memo}'], [$u, $em, $memoTxt], (string)($st['req_body'] ?? "New access request submitted:\n\nUsername: {username}\nEmail: {email}\nMemo: {memo}\n\nOpen AccessRequestarr on your local network to approve or deny.")); $mr = sendGmailSmtp($st['smtp_user'], $st['smtp_pass'], $st['smtp_from_name'], $st['smtp_user'], $rSub, $rBody); if (!$mr['ok']) { echo json_encode(['ok' => true, 'warn' => 'Request saved, but admin email failed: ' . ($mr['error'] ?? '')]); exit; } } echo json_encode(['ok' => true]); exit; }
    if ($act === 'login') { if (!isLocalAdminIp()) { echo json_encode(['ok' => false, 'error' => 'Admin restricted to local network.']); exit; } $in = json_decode((string)file_get_contents('php://input'), true) ?: []; $st = loadAppState(); if (!password_verify((string)($in['password'] ?? ''), (string)$st['admin_pass_hash'])) { echo json_encode(['ok' => false, 'error' => 'Invalid password.']); exit; } $_SESSION['ar_admin'] = true; echo json_encode(['ok' => true]); exit; }
    if ($act === 'logout') { $_SESSION['ar_admin'] = false; echo json_encode(['ok' => true]); exit; }


    $tok = trim((string)getenv('GITHUB_PAT'));
    $ghApi = 'https://api.' . 'github.' . 'com';
if ($act === 'check_update') {
        $hdrs = ["User-Agent: ' . strtolower(preg_replace('/[^A-Za-z0-9_-]/', '-', APP_NAME)) . '", "Accept: application/vnd.github.raw"];
        if ($tok !== '') $hdrs[] = "Authorization: token {$tok}";
        $ctx = stream_context_create(['http' => ['header' => implode("\r\n", $hdrs) . "\r\n", 'timeout' => 15]]);
        $rawIdx = @file_get_contents($ghApi . '/repos/' . APP_REPO . '/contents/index.php?ref=' . APP_BRANCH . '', false, $ctx);
        $latest = '';
        if ($rawIdx !== false && preg_match("/define\(\s*'APP_VERSION'\s*,\s*'([^']+)'\s*\)/", $rawIdx, $m)) {
            $latest = ltrim($m[1], 'vV');
        }
        if ($latest === '') { echo json_encode(['ok' => true, 'current' => APP_VERSION, 'latest' => APP_VERSION, 'has_update' => false]); exit; }
        $hasUpd = version_compare($latest, APP_VERSION, '>');
        $notes = '';
        if ($hasUpd) {
            $cl = @file_get_contents($ghApi . '/repos/' . APP_REPO . '/contents/CHANGELOG.md?ref=' . APP_BRANCH . '', false, $ctx);
            if ($cl !== false) $notes = $cl;
        }
        echo json_encode(['ok' => true, 'current' => APP_VERSION, 'latest' => $latest, 'has_update' => $hasUpd, 'notes' => $notes, 'url' => 'https://github.' . 'com/' . APP_REPO . '']); exit;
    }

    if ($act === 'apply_update') { if (!isLocalAdminIp()) { echo json_encode(['ok' => false, 'error' => 'Admin required.']); exit; }
        $apiBase = $ghApi . '/repos/' . APP_REPO . '/contents/';
        $hdrs = ["User-Agent: ' . strtolower(preg_replace('/[^A-Za-z0-9_-]/', '-', APP_NAME)) . '", "Accept: application/vnd.github.raw"];
        if ($tok !== '') $hdrs[] = "Authorization: token {$tok}";
        $ctx = stream_context_create(['http' => ['header' => implode("\r\n", $hdrs) . "\r\n", 'timeout' => 15]]);
        $newIdx = @file_get_contents($apiBase . 'index.php?ref=' . APP_BRANCH . '', false, $ctx);
        if ($newIdx === false || strpos($newIdx, 'APP_VERSION') === false) {
            echo json_encode(['ok' => false, 'error' => 'Failed to download valid index.php from GitHub']); exit;
        }
        $tmp = sys_get_temp_dir() . '/git_pusher_upd_' . uniqid() . '.php';
        file_put_contents($tmp, $newIdx);
        exec('php -l ' . escapeshellarg($tmp) . ' 2>&1', $out, $rc);
        @unlink($tmp);
        if ($rc !== 0) {
            echo json_encode(['ok' => false, 'error' => 'Update aborted — downloaded index.php failed syntax check: ' . implode(' ', $out)]); exit;
        }
        file_put_contents(__DIR__ . '/index.php', $newIdx);
        if (function_exists('opcache_invalidate')) @opcache_invalidate(__DIR__ . '/index.php', true);
        foreach (['README.md', 'CHANGELOG.md', 'projects.example.json', 'LICENSE'] as $extra) {
            $ef = @file_get_contents($apiBase . $extra . '?ref=' . APP_BRANCH . '', false, $ctx);
            if ($ef !== false && $ef !== '') @file_put_contents(__DIR__ . '/' . $extra, $ef);
        }
        echo json_encode(['ok' => true]); exit;
    }

    }
$_bootSt = loadAppState();
$_bootDone = !empty($_bootSt['setup_done']);
$_bootCanAdm = isLocalAdminIp();
$_bootIsAdm = ($_bootDone && $_bootCanAdm && isAdmin());
$_bootPend = count(array_filter($_bootSt['requests'], function($r) { return ($r['status'] ?? '') === 'pending'; }));
$_bootRing = $_bootPend > 0 ? 'border-color:#f59e0b;color:#fbbf24;background:rgba(245,158,11,.14);box-shadow:0 0 0 1px rgba(245,158,11,.35);' : '';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= htmlspecialchars(APP_NAME) ?></title>
<style>
  :root { --bg:#0b0f17; --card:#111827; --border:#1f2937; --text:#e2e8f0; --muted:#94a3b8; --accent:#38bdf8; --green:#22c55e; --amber:#f59e0b; --red:#ef4444; }
  * { box-sizing:border-box; }
  body { margin:0; background:var(--bg); color:var(--text); font-family:system-ui,-apple-system,sans-serif; padding:24px; }
  .wrap { max-width:1180px; margin:0 auto; }
  .header { display:flex; flex-wrap:wrap; justify-content:space-between; align-items:center; gap:14px; background:var(--card); border:1px solid var(--border); border-radius:10px; padding:16px 20px; margin-bottom:20px; }
  .title h1 { margin:0; font-size:1.25rem; color:#f8fafc; }
  .title small { color:var(--muted); font-size:0.82rem; }
  .token-box { display:flex; flex-wrap:wrap; align-items:center; gap:8px; }
  input[type=password], input[type=text], select { background:#0b0f17; border:1px solid #334155; color:var(--text); border-radius:6px; padding:7px 11px; font-size:0.85rem; }
  button, a.btn { white-space:nowrap; background:#1e293b; color:#f8fafc; border:1px solid #334155; border-radius:6px; padding:0 13px; height:34px; line-height:1; font-family:inherit; font-size:0.84rem; font-weight:600; cursor:pointer; text-decoration:none; display:inline-flex; align-items:center; justify-content:center; vertical-align:middle; }
  button:hover:not(:disabled), a.btn:hover { border-color:var(--accent); }
  button:disabled { opacity:0.55; cursor:not-allowed; }
  button.primary { background:#0284c7; border-color:#0284c7; color:#fff; }
  button.push-btn, a.btn.push-btn { background:#16a34a; border-color:#16a34a; color:#fff; text-decoration:none; display:inline-flex; align-items:center; }
  a.btn.push-btn:hover { background:#15803d; border-color:#15803d; color:#fff; }
  button.push-btn:disabled { background:#1e293b; border-color:#334155; color:#64748b; opacity:1; }
  .badge { white-space:nowrap; display:inline-block; padding:3px 9px; border-radius:999px; font-size:0.75rem; font-weight:600; }
  .b-blue { background:rgba(59,130,246,.14); color:#60a5fa; border:1px solid rgba(59,130,246,.35); }
  .b-green { background:rgba(34,197,94,.15); color:#4ade80; border:1px solid rgba(34,197,94,.35); }
  .b-amber { background:rgba(245,158,11,.15); color:#fbbf24; border:1px solid rgba(245,158,11,.35); }
  .b-blue { background:rgba(59,130,246,.15); color:#60a5fa; border:1px solid rgba(59,130,246,.35); }
  .b-red { background:rgba(239,68,68,.15); color:#f87171; border:1px solid rgba(239,68,68,.35); }
  .card { background:var(--card); border:1px solid var(--border); border-radius:10px; overflow:hidden; margin-bottom:14px; }
  table { width:100%; border-collapse:collapse; }
  th, td { padding:13px 16px; text-align:left; border-bottom:1px solid var(--border); font-size:0.88rem; }
  th { background:#0f172a; color:var(--muted); font-size:0.78rem; text-transform:uppercase; letter-spacing:.04em; }
  tr:last-child td { border-bottom:none; }
  .actions { display:flex; gap:8px; justify-content:flex-end; }
  .banner { padding:11px 16px; border-radius:8px; margin-bottom:14px; font-size:0.86rem; display:none; }
  .modal-bg { display:none; position:fixed; inset:0; background:rgba(0,0,0,.72); align-items:center; justify-content:center; padding:20px; z-index:50; }
  .modal { background:var(--card); border:1px solid #334155; border-radius:10px; max-width:640px; width:100%; padding:20px; }
  .file-list { max-height:260px; overflow-y:auto; background:#0b0f17; border:1px solid var(--border); border-radius:6px; padding:10px; margin-bottom:14px; font-family:monospace; font-size:0.8rem; }
  .file-row { display:flex; justify-content:space-between; padding:4px 0; border-bottom:1px solid #1e293b; }
  .file-row:last-child { border-bottom:none; }
  .alpha-bar { display:flex; flex-wrap:wrap; justify-content:center; gap:4px; padding:10px 16px; background:#0f172a; border-bottom:1px solid var(--border); }
  .alpha-bar button { padding:4px 8px; font-size:0.76rem; min-width:28px; justify-content:center; }
  .alpha-bar button.active { background:#0284c7; border-color:#0284c7; color:#fff; }
  .pager { display:flex; flex-wrap:wrap; justify-content:space-between; align-items:center; gap:10px; padding:11px 16px; background:#0f172a; border-top:1px solid var(--border); font-size:0.83rem; color:var(--muted); }
  .pager-btns { display:flex; gap:6px; align-items:center; }
  tr.dim-row td:nth-child(-n+4) { opacity: 0.52; }
  .donate-footer { display:flex; align-items:center; justify-content:center; gap:14px; margin-top:22px; padding:14px 18px; background:var(--card); border:1px solid var(--border); border-radius:10px; font-size:0.82rem; color:var(--muted); }
  .donate-addr { font-family:monospace; font-size:0.82rem; color:#e2e8f0; word-break:break-all; }
  body { padding: 14px 18px; }
  .header { display: flex !important; align-items: center !important; justify-content: space-between !important; flex-wrap: nowrap !important; gap: 10px !important; margin-bottom: 12px !important; padding: 10px 16px; }
  .token-box { display: flex !important; align-items: center !important; flex-wrap: nowrap !important; gap: 6px !important; }
  .token-box input, .token-box button, .token-box a.btn { height: 28px !important; line-height: 28px !important; padding: 0 9px !important; font-size: 0.78rem !important; box-sizing: border-box !important; }
  #patInput { width: 215px !important; }
  #selfBar { margin-bottom: 14px; padding: 9px 16px; }
  #alphaBar { padding: 8px 12px; gap: 6px; }
  th { padding: 8px 12px; }
  td { padding: 6px 12px; }
  td:first-child, td:nth-child(2) { white-space: nowrap; }
  td:first-child a { color: inherit; text-decoration: none; }
  td:first-child a:hover { color: #60a5fa; text-decoration: underline; }
  td .actions button, td .actions a.btn, #selfActions button { height: 28px; padding: 0 10px; font-size: 0.78rem; }
  .pager { padding: 8px 14px; }
  .donate-footer { margin-top: 12px !important; padding: 9px 14px !important; }
  .donate-footer svg { width: 52px; height: 52px; }
#selfBar[style*="display:none"] { display: none !important; }
  .header { flex-direction: column !important; align-items: stretch !important; gap: 0 !important; padding: 10px 16px !important; margin-bottom: 14px !important; }
  .header-top { display: flex; align-items: center; justify-content: space-between; flex-wrap: nowrap; gap: 10px; width: 100%; }
  #selfBar { display: flex; align-items: center; justify-content: space-between; gap: 10px; width: 100%; margin: 9px 0 0 0 !important; padding: 9px 0 0 0 !important; border-top: 1px solid var(--border); }
  .card { margin-bottom: 14px !important; }
  .donate-footer { width: 100% !important; margin: 0 !important; padding: 9px 14px !important; }
  @media (max-width: 680px) {
    body { padding: 10px !important; }
    .header { padding: 10px 12px !important; }
    .header-top { flex-wrap: wrap !important; gap: 8px !important; }
    .token-box { flex-wrap: wrap !important; width: 100%; gap: 5px !important; }
    .token-box button { padding: 0 8px !important; font-size: 0.74rem !important; }
    #admSec > div:first-child { flex-wrap: wrap !important; gap: 6px !important; }
    #admPaneReq { overflow-x: auto; }
    #admPaneReq td:first-child, #admPaneReq td:last-child { max-width: none !important; }
    #libGenre, #libQ { width: 100% !important; }
    #libCard > div:first-child > div:last-child { width: 100%; }
    #libCard > div:last-child { grid-template-columns: 1fr !important; }
    #libCard table { table-layout: fixed !important; width: 100% !important; }
    #libCard th, #libCard td { padding: 7px 5px !important; font-size: 0.77rem !important; }
    #libCard th:nth-child(4), #libCard td:nth-child(4) { display: none !important; }
    #libCard th:first-child, #libCard td:first-child { width: auto !important; max-width: none !important; }
    #subTitle { font-size: 0.76rem !important; line-height: 1.35 !important; }
    #libCard th:nth-child(2), #libCard td:nth-child(2) { width: 44px !important; text-align: center !important; }
    #libCard th:nth-child(3), #libCard td:nth-child(3) { width: 54px !important; text-align: center !important; }
    #libCard th:last-child, #libCard td:last-child { width: 68px !important; max-width: 68px !important; padding-right: 12px !important; text-align: center !important; }
    .pager { flex-direction: column; align-items: stretch; text-align: center; }
    .pager-btns { justify-content: center; flex-wrap: wrap; }
    .donate-footer { flex-direction: column; text-align: center; gap: 8px; }
  }
</style>
</head>
<body>
<div class="wrap">
  <div class="header">
    <div class="header-top">
      <div class="title"><div style="display:flex;align-items:center;gap:8px;white-space:nowrap;"><h1><?= htmlspecialchars(APP_NAME) ?></h1><span id="verBadge" class="badge b-blue" style="font-size:0.78rem;padding:3px 9px;">v<?= htmlspecialchars(APP_VERSION) ?></span><span id="updMeta" style="display:<?= $_bootCanAdm ? 'inline' : 'none' ?>;font-size:0.76rem;color:#94a3b8;"></span></div><small id="subTitle"><?= $_bootDone ? 'Jellyfin Media Catalog &bull; Click Any Title for Info &bull; Filter by Genre &amp; A&ndash;Z &bull; Self-Service Access Requests' : 'Initial administrator setup required' ?></small></div>
      <div class="token-box"><button class="push-btn" id="reqBtn" style="display:<?= $_bootDone ? 'inline-flex' : 'none' ?>;" onclick="openM('reqM')">Request Access</button><button id="refBtn" onclick="manualRefresh()">Refresh</button><button type="button" onclick="openChangelog()">Changelog</button><button id="admBtn" style="display:<?= ($_bootDone && $_bootCanAdm) ? 'inline-flex' : 'none' ?>;<?= $_bootRing ?>" onclick="onAdminBtn()"><?= $_bootPend > 0 ? ('Admin (' . $_bootPend . ')') : 'Admin' ?></button><button id="logoutBtn" style="display:<?= $_bootIsAdm ? 'inline-flex' : 'none' ?>;border-color:rgba(239,68,68,.45);color:#f87171;" onclick="admLogout()">Logout</button></div>
    </div>
    <div id="selfBar" style="display:none;">
      <div style="font-size:.86rem;"><strong style="color:#38bdf8;">Self-Sync:</strong> <span id="selfMeta"></span></div>
      <div class="actions" id="selfActions"></div>
    </div>
  </div>
  <div id="banner" class="banner"></div>
  <div id="setupSec" class="card" style="display:<?= $_bootDone ? 'none' : 'block' ?>;">
    <div style="display:flex;justify-content:space-between;align-items:center;padding:11px 16px;background:#0f172a;border-bottom:1px solid var(--border);"><div><strong style="color:#38bdf8;">First-Time Admin Setup Required</strong> <span class="badge b-amber" style="margin-left:6px;">Initial Configuration</span></div><span style="font-size:0.78rem;color:#94a3b8;">Public catalog &amp; access requests stay locked until setup completes</span></div>
    <div style="padding:16px;display:grid;grid-template-columns:1fr 1fr;gap:12px;">
      <div><div style="font-size:0.78rem;color:#94a3b8;margin-bottom:4px;font-weight:600;">Create Admin Password (min 6 chars) *</div><input type="password" id="suPass" placeholder="Choose strong admin password" style="width:100%;"></div>
      <div><div style="font-size:0.78rem;color:#94a3b8;margin-bottom:4px;font-weight:600;">Confirm Admin Password *</div><input type="password" id="suPass2" placeholder="Re-enter admin password" style="width:100%;"></div>
      <div><div style="font-size:0.78rem;color:#94a3b8;margin-bottom:4px;font-weight:600;">Jellyfin Server URL *</div><input type="text" id="suJfUrl" placeholder="http://192.168.1.35:8096" style="width:100%;"></div>
      <div><div style="font-size:0.78rem;color:#94a3b8;margin-bottom:4px;font-weight:600;">Jellyfin Admin API Key *</div><input type="password" id="suJfKey" placeholder="Jellyfin Dashboard -&gt; API Keys" style="width:100%;"></div>
      <div><div style="font-size:0.78rem;color:#94a3b8;margin-bottom:4px;font-weight:600;">Gmail Address (STARTTLS 587) *</div><input type="text" id="suSmUser" placeholder="yourname@gmail.com" style="width:100%;"></div>
      <div><div style="font-size:0.78rem;color:#94a3b8;margin-bottom:4px;font-weight:600;">Google App Password (16-char) *</div><input type="password" id="suSmPass" placeholder="xxxx xxxx xxxx xxxx" style="width:100%;"></div>
      <div style="grid-column:1/-1;display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:8px;padding-top:10px;border-top:1px solid var(--border);">
        <div style="display:flex;gap:8px;"><button type="button" id="suTestJf" onclick="testJf('suJfUrl','suJfKey','suTestJf')">Test Jellyfin Connection</button><button type="button" id="suTestEm" onclick="sendTestSetup()">Send Test Email</button></div>
        <button type="button" id="suSaveBtn" class="push-btn" onclick="completeSetup()">Complete Setup &amp; Launch</button>
      </div>
    </div>
  </div>
  <div id="admSec" class="card" style="display:none;"><div style="display:flex;justify-content:space-between;align-items:center;padding:9px 14px;background:#0f172a;border-bottom:1px solid var(--border);"><div style="display:flex;align-items:center;gap:8px;"><strong>Admin</strong><button type="button" id="admTabReq" class="primary" style="height:26px;padding:0 10px;font-size:0.76rem;" onclick="setAdmTab('req')">Requests</button><button type="button" id="admTabSet" style="height:26px;padding:0 10px;font-size:0.76rem;" onclick="setAdmTab('set')">Settings</button><span id="pendBadge" class="badge b-amber">0 Pending</span></div><button type="button" style="height:26px;padding:0 9px;font-size:0.76rem;" onclick="toggleAdmPanel(false)">Back to Library</button></div><div id="admPaneReq"><table><thead><tr><th>Username</th><th>Email</th><th>Memo</th><th>Submitted</th><th>Status</th><th style="text-align:right">Actions</th></tr></thead><tbody id="reqBody"></tbody></table><div class="pager"><span id="reqInfo">Showing 0 of 0</span><div class="pager-btns"><button onclick="reqGo(1)">First</button><button onclick="reqGo(reqP-1)">Prev</button><span id="reqPNum">Page 1 / 1</span><button onclick="reqGo(reqP+1)">Next</button><button onclick="reqGo(reqTP)">Last</button></div></div></div><div id="admPaneSet" style="display:none;padding:14px;"><div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:10px;margin-bottom:12px;"><div><div style="font-size:0.75rem;color:#94a3b8;margin-bottom:3px;font-weight:600;">Jellyfin URL</div><input type="text" id="sJfUrl" style="width:100%;"></div><div><div style="font-size:0.75rem;color:#94a3b8;margin-bottom:3px;font-weight:600;">Jellyfin API Key</div><input type="password" id="sJfKey" style="width:100%;"></div><div><div style="font-size:0.75rem;color:#94a3b8;margin-bottom:3px;font-weight:600;">Gmail Address (STARTTLS 587)</div><input type="text" id="sSmUser" style="width:100%;"></div><div><div style="font-size:0.75rem;color:#94a3b8;margin-bottom:3px;font-weight:600;">Google App Password</div><input type="password" id="sSmPass" style="width:100%;"></div><div><div style="font-size:0.75rem;color:#94a3b8;margin-bottom:3px;font-weight:600;">Sender Name</div><input type="text" id="sSmFrom" style="width:100%;"></div><div><div style="font-size:0.75rem;color:#94a3b8;margin-bottom:3px;font-weight:600;">New Admin Password</div><input type="password" id="sNewPw" placeholder="Leave blank to keep" style="width:100%;"></div><div style="grid-column:1/-1;display:flex;flex-wrap:wrap;align-items:center;gap:8px;padding:8px 12px;background:#0f172a;border:1px solid var(--border);border-radius:8px;font-size:0.75rem;color:#94a3b8;"><span style="font-weight:600;color:#cbd5e1;">Template Tags (click to insert into active box):</span><button type="button" style="height:22px;padding:0 8px;font-size:0.72rem;font-family:monospace;color:#93c5fd;" onclick="insTag('{username}')">{username}</button><button type="button" style="height:22px;padding:0 8px;font-size:0.72rem;font-family:monospace;color:#93c5fd;" onclick="insTag('{email}')">{email}</button><button type="button" style="height:22px;padding:0 8px;font-size:0.72rem;font-family:monospace;color:#93c5fd;" onclick="insTag('{memo}')">{memo}</button><button type="button" style="height:22px;padding:0 8px;font-size:0.72rem;font-family:monospace;color:#93c5fd;" onclick="insTag('{url}')">{url}</button><span>({url} auto-resolves live router WAN IP)</span></div><div style="grid-column:1/-1;background:#0f172a;border:1px solid var(--border);border-radius:8px;padding:12px;display:grid;gap:8px;"><div style="display:flex;justify-content:space-between;align-items:center;"><strong style="font-size:0.84rem;color:#e2e8f0;">1. Admin New Request Alert (sent to you)</strong><button type="button" id="tstReqBtn" style="height:26px;padding:0 10px;font-size:0.75rem;" onclick="sendTplTest('req','sReqSub','sReqBody','tstReqBtn')">Test Request Email</button></div><input type="text" id="sReqSub" onfocus="activeTplId='sReqSub'" placeholder="New Jellyfin Access Request: {username}" style="width:100%;"><textarea id="sReqBody" rows="7" onfocus="activeTplId='sReqBody'" style="width:100%;background:#0b0f17;border:1px solid #334155;color:#e2e8f0;border-radius:6px;padding:8px;font-family:inherit;font-size:0.84rem;line-height:1.45;"></textarea></div><div style="grid-column:1/-1;background:#0f172a;border:1px solid var(--border);border-radius:8px;padding:12px;display:grid;gap:8px;"><div style="display:flex;justify-content:space-between;align-items:center;"><strong style="font-size:0.84rem;color:#e2e8f0;">2. User Approval Email (sent on Approve)</strong><button type="button" id="tstAppBtn" style="height:26px;padding:0 10px;font-size:0.75rem;" onclick="sendTplTest('approve','sEmSub','sEmBody','tstAppBtn')">Test Approve Email</button></div><input type="text" id="sEmSub" onfocus="activeTplId='sEmSub'" placeholder="Jellyfin Access Approved" style="width:100%;"><textarea id="sEmBody" rows="7" onfocus="activeTplId='sEmBody'" style="width:100%;background:#0b0f17;border:1px solid #334155;color:#e2e8f0;border-radius:6px;padding:8px;font-family:inherit;font-size:0.84rem;line-height:1.45;"></textarea></div><div style="grid-column:1/-1;background:#0f172a;border:1px solid var(--border);border-radius:8px;padding:12px;display:grid;gap:8px;"><div style="display:flex;justify-content:space-between;align-items:center;"><strong style="font-size:0.84rem;color:#e2e8f0;">3. User Denial Email (sent on Deny)</strong><button type="button" id="tstDenyBtn" style="height:26px;padding:0 10px;font-size:0.75rem;" onclick="sendTplTest('deny','sDenySub','sDenyBody','tstDenyBtn')">Test Deny Email</button></div><input type="text" id="sDenySub" onfocus="activeTplId='sDenySub'" placeholder="Jellyfin Access Request Update" style="width:100%;"><textarea id="sDenyBody" rows="7" onfocus="activeTplId='sDenyBody'" style="width:100%;background:#0b0f17;border:1px solid #334155;color:#e2e8f0;border-radius:6px;padding:8px;font-family:inherit;font-size:0.84rem;line-height:1.45;"></textarea></div></div>
      <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;padding-top:10px;border-top:1px solid var(--border);"><div style="display:flex;gap:8px;"><button type="button" id="sTestJf" onclick="testJf('sJfUrl','sJfKey','sTestJf')">Test Jellyfin</button><button type="button" id="tstBtn" onclick="sendTest()">Send Test Email</button></div><button type="button" class="push-btn" onclick="saveSet()">Save Settings</button></div></div></div>
<div id="libCard" class="card" style="display:<?= $_bootDone ? 'block' : 'none' ?>;">
    <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:8px;padding:10px 14px;background:#0f172a;border-bottom:1px solid var(--border);">
      <div style="display:flex;align-items:center;gap:8px;"><strong>Jellyfin Media Library <span id="libTotalBadge">(0)</span></strong></div>
      <div style="display:flex;flex-wrap:wrap;gap:6px;"><select id="libGenre" onchange="renderLib(true)" style="height:28px;padding:0 9px;font-size:0.78rem;"><option value="">All Genres</option></select><input type="text" id="libQ" placeholder="Search Movies &amp; TV Shows..." oninput="renderLib(true)" style="height:28px;width:240px;padding:0 9px;font-size:0.78rem;"></div>
    </div>
    <div class="alpha-bar" id="alphaBar"></div>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(460px,1fr));gap:1px;background:var(--border);">
      <div style="background:var(--card);display:flex;flex-direction:column;">
      <div style="display:flex;align-items:center;gap:6px;padding:9px 14px;background:#0f172a;border-bottom:1px solid var(--border);"><strong style="font-size:0.9rem;">Movies <span id="movBadge">(0)</span></strong></div>
      <table><thead><tr><th>Title</th><th>Year</th><th>Rating</th><th>Genres</th><th style="text-align:center;width:64px;">Trailer</th></tr></thead><tbody id="movBody"><tr><td colspan="5" style="text-align:center;color:#94a3b8;padding:20px;">Loading movies...</td></tr></tbody></table>
      <div class="pager" style="margin-top:auto;"><span id="movInfo">0 of 0</span><div class="pager-btns"><button onclick="movGo(1)">First</button><button onclick="movGo(-1)">Prev</button><span id="movPNum">1/1</span><button onclick="movGo(1,true)">Next</button><button onclick="movGo(999999)">Last</button></div></div>
    </div>
      <div style="background:var(--card);display:flex;flex-direction:column;">
      <div style="display:flex;align-items:center;gap:6px;padding:9px 14px;background:#0f172a;border-bottom:1px solid var(--border);"><strong style="font-size:0.9rem;">TV Shows <span id="tvBadge">(0)</span></strong></div>
      <table><thead><tr><th>Title</th><th>Year</th><th>Rating</th><th>Genres</th><th style="text-align:center;width:64px;">Trailer</th></tr></thead><tbody id="tvBody"><tr><td colspan="5" style="text-align:center;color:#94a3b8;padding:20px;">Loading tv shows...</td></tr></tbody></table>
      <div class="pager" style="margin-top:auto;"><span id="tvInfo">0 of 0</span><div class="pager-btns"><button onclick="tvGo(1)">First</button><button onclick="tvGo(-1)">Prev</button><span id="tvPNum">1/1</span><button onclick="tvGo(1,true)">Next</button><button onclick="tvGo(999999)">Last</button></div></div>
    </div>
    </div>
  </div>
<div id="clM" class="modal-bg"><div class="modal" style="max-width:620px;"><div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;"><h3 style="margin:0;">Changelog</h3><button type="button" onclick="closeM('clM')">Close</button></div><div id="clBody" style="max-height:420px;overflow-y:auto;background:#0b0f17;border:1px solid var(--border);border-radius:6px;padding:14px 16px;font-size:0.84rem;line-height:1.55;color:#cbd5e1;">Loading...</div></div></div>
  <div id="itemInfoM" class="modal-bg" onclick="if(event.target===this)closeM('itemInfoM')"><div class="modal" style="max-width:620px;"><div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;margin-bottom:10px;"><div><h3 id="iiTitle" style="margin:0;color:#f8fafc;font-size:1.1rem;">Title</h3><div id="iiTagline" style="font-size:0.78rem;color:#38bdf8;font-style:italic;margin-top:3px;display:none;"></div></div><button type="button" onclick="closeM('itemInfoM')">Close</button></div><div id="iiMeta" style="display:flex;flex-wrap:wrap;gap:6px;margin-bottom:12px;"></div><div id="iiBody" style="max-height:360px;overflow-y:auto;background:#0b0f17;border:1px solid var(--border);border-radius:6px;padding:14px 16px;font-size:0.85rem;line-height:1.6;color:#cbd5e1;white-space:pre-wrap;"></div></div></div>
  <div id="trlM" class="modal-bg" onclick="if(event.target===this)closeTrailer()"><div class="modal" style="max-width:780px;"><div style="display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:10px;"><h3 id="trlTitle" style="margin:0;color:#f8fafc;font-size:1.05rem;">Trailer</h3><button type="button" onclick="closeTrailer()">Close</button></div><div style="background:#000;border:1px solid var(--border);border-radius:8px;overflow:hidden;"><video id="trlVid" controls playsinline onerror="document.getElementById('trlErr').style.display='block'" style="width:100%;max-height:70vh;display:block;background:#000;"></video><div id="trlErr" style="display:none;padding:18px;text-align:center;color:#f87171;font-size:0.84rem;">Trailer codec not supported by this browser.</div></div></div></div>
  <div id="reqM" class="modal-bg"><div class="modal" style="max-width:460px;"><div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;"><h3 style="margin:0;">Request Jellyfin Access</h3><button onclick="closeM('reqM')">Close</button></div><div style="display:grid;gap:8px;margin-bottom:12px;"><input type="text" id="rUser" placeholder="Desired Username" oninput="checkReqBtn()"><input type="password" id="rPass" placeholder="Desired Password (min 6 chars)" oninput="checkReqBtn()"><input type="text" id="rMail" placeholder="Email Address" oninput="checkReqBtn()"><textarea id="rMemo" rows="3" oninput="checkReqBtn()" style="background:#0b0f17;border:1px solid #334155;color:#e2e8f0;border-radius:6px;padding:8px;font-family:inherit;" placeholder="Why should you be granted access..."></textarea></div><div style="display:flex;justify-content:flex-end;gap:8px;"><button onclick="closeM('reqM')">Cancel</button><button type="button" id="subReqBtn" class="push-btn" disabled onclick="subReq()">Submit Request</button></div></div></div><div id="logM" class="modal-bg"><div class="modal" style="max-width:380px;"><div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;"><h3 style="margin:0;">Admin Login</h3><button onclick="closeM('logM')">Close</button></div><input type="password" id="admPw" placeholder="Password (default: changeme)" style="width:100%;margin-bottom:12px;" onkeydown="if(event.key==='Enter')admLogin()"><div style="display:flex;justify-content:flex-end;gap:8px;"><button onclick="closeM('logM')">Cancel</button><button class="primary" onclick="admLogin()">Login</button></div></div></div><div id="setM" class="modal-bg"><div class="modal" style="max-width:520px;"><div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;"><h3 style="margin:0;">Admin &amp; Gmail SMTP Settings</h3><button onclick="closeM('setM')">Close</button></div><div style="display:grid;gap:8px;margin-bottom:12px;"><input type="text" id="sJfUrl" placeholder="Jellyfin URL (http://192.168.1.35:8096)"><input type="password" id="sJfKey" placeholder="Jellyfin API Key"><input type="text" id="sSmUser" placeholder="Gmail Address (STARTTLS 587)"><input type="password" id="sSmPass" placeholder="Google App Password"><input type="text" id="sSmFrom" placeholder="Sender Name (AccessRequestarr)"><input type="password" id="sNewPw" placeholder="New Admin Password (leave blank to keep)"><div style="display:flex;gap:8px;"><input type="text" id="sTestTo" placeholder="Test Email Recipient" style="flex:1;"><button id="tstBtn" onclick="sendTest()">Send Test Email</button></div></div><div style="display:flex;justify-content:flex-end;gap:8px;"><button onclick="closeM('setM')">Cancel</button><button class="primary" onclick="saveSet()">Save Settings</button></div></div></div>
<div class="donate-footer" style="max-width:1180px;">
    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 33 33" width="64" height="64" shape-rendering="crispEdges" style="background:#fff;border-radius:6px;padding:2px;flex-shrink:0;"><g fill="#0f172a"><rect x="2" y="2" width="1" height="1"/><rect x="3" y="2" width="1" height="1"/><rect x="4" y="2" width="1" height="1"/><rect x="5" y="2" width="1" height="1"/><rect x="6" y="2" width="1" height="1"/><rect x="7" y="2" width="1" height="1"/><rect x="8" y="2" width="1" height="1"/><rect x="11" y="2" width="1" height="1"/><rect x="14" y="2" width="1" height="1"/><rect x="16" y="2" width="1" height="1"/><rect x="21" y="2" width="1" height="1"/><rect x="22" y="2" width="1" height="1"/><rect x="24" y="2" width="1" height="1"/><rect x="25" y="2" width="1" height="1"/><rect x="26" y="2" width="1" height="1"/><rect x="27" y="2" width="1" height="1"/><rect x="28" y="2" width="1" height="1"/><rect x="29" y="2" width="1" height="1"/><rect x="30" y="2" width="1" height="1"/><rect x="2" y="3" width="1" height="1"/><rect x="8" y="3" width="1" height="1"/><rect x="12" y="3" width="1" height="1"/><rect x="13" y="3" width="1" height="1"/><rect x="14" y="3" width="1" height="1"/><rect x="16" y="3" width="1" height="1"/><rect x="17" y="3" width="1" height="1"/><rect x="18" y="3" width="1" height="1"/><rect x="20" y="3" width="1" height="1"/><rect x="21" y="3" width="1" height="1"/><rect x="22" y="3" width="1" height="1"/><rect x="24" y="3" width="1" height="1"/><rect x="30" y="3" width="1" height="1"/><rect x="2" y="4" width="1" height="1"/><rect x="4" y="4" width="1" height="1"/><rect x="5" y="4" width="1" height="1"/><rect x="6" y="4" width="1" height="1"/><rect x="8" y="4" width="1" height="1"/><rect x="10" y="4" width="1" height="1"/><rect x="11" y="4" width="1" height="1"/><rect x="12" y="4" width="1" height="1"/><rect x="14" y="4" width="1" height="1"/><rect x="16" y="4" width="1" height="1"/><rect x="21" y="4" width="1" height="1"/><rect x="22" y="4" width="1" height="1"/><rect x="24" y="4" width="1" height="1"/><rect x="26" y="4" width="1" height="1"/><rect x="27" y="4" width="1" height="1"/><rect x="28" y="4" width="1" height="1"/><rect x="30" y="4" width="1" height="1"/><rect x="2" y="5" width="1" height="1"/><rect x="4" y="5" width="1" height="1"/><rect x="5" y="5" width="1" height="1"/><rect x="6" y="5" width="1" height="1"/><rect x="8" y="5" width="1" height="1"/><rect x="11" y="5" width="1" height="1"/><rect x="12" y="5" width="1" height="1"/><rect x="13" y="5" width="1" height="1"/><rect x="16" y="5" width="1" height="1"/><rect x="17" y="5" width="1" height="1"/><rect x="19" y="5" width="1" height="1"/><rect x="20" y="5" width="1" height="1"/><rect x="21" y="5" width="1" height="1"/><rect x="24" y="5" width="1" height="1"/><rect x="26" y="5" width="1" height="1"/><rect x="27" y="5" width="1" height="1"/><rect x="28" y="5" width="1" height="1"/><rect x="30" y="5" width="1" height="1"/><rect x="2" y="6" width="1" height="1"/><rect x="4" y="6" width="1" height="1"/><rect x="5" y="6" width="1" height="1"/><rect x="6" y="6" width="1" height="1"/><rect x="8" y="6" width="1" height="1"/><rect x="12" y="6" width="1" height="1"/><rect x="16" y="6" width="1" height="1"/><rect x="17" y="6" width="1" height="1"/><rect x="20" y="6" width="1" height="1"/><rect x="21" y="6" width="1" height="1"/><rect x="24" y="6" width="1" height="1"/><rect x="26" y="6" width="1" height="1"/><rect x="27" y="6" width="1" height="1"/><rect x="28" y="6" width="1" height="1"/><rect x="30" y="6" width="1" height="1"/><rect x="2" y="7" width="1" height="1"/><rect x="8" y="7" width="1" height="1"/><rect x="11" y="7" width="1" height="1"/><rect x="16" y="7" width="1" height="1"/><rect x="17" y="7" width="1" height="1"/><rect x="18" y="7" width="1" height="1"/><rect x="19" y="7" width="1" height="1"/><rect x="20" y="7" width="1" height="1"/><rect x="21" y="7" width="1" height="1"/><rect x="24" y="7" width="1" height="1"/><rect x="30" y="7" width="1" height="1"/><rect x="2" y="8" width="1" height="1"/><rect x="3" y="8" width="1" height="1"/><rect x="4" y="8" width="1" height="1"/><rect x="5" y="8" width="1" height="1"/><rect x="6" y="8" width="1" height="1"/><rect x="7" y="8" width="1" height="1"/><rect x="8" y="8" width="1" height="1"/><rect x="10" y="8" width="1" height="1"/><rect x="12" y="8" width="1" height="1"/><rect x="14" y="8" width="1" height="1"/><rect x="16" y="8" width="1" height="1"/><rect x="18" y="8" width="1" height="1"/><rect x="20" y="8" width="1" height="1"/><rect x="22" y="8" width="1" height="1"/><rect x="24" y="8" width="1" height="1"/><rect x="25" y="8" width="1" height="1"/><rect x="26" y="8" width="1" height="1"/><rect x="27" y="8" width="1" height="1"/><rect x="28" y="8" width="1" height="1"/><rect x="29" y="8" width="1" height="1"/><rect x="30" y="8" width="1" height="1"/><rect x="10" y="9" width="1" height="1"/><rect x="11" y="9" width="1" height="1"/><rect x="12" y="9" width="1" height="1"/><rect x="14" y="9" width="1" height="1"/><rect x="15" y="9" width="1" height="1"/><rect x="17" y="9" width="1" height="1"/><rect x="19" y="9" width="1" height="1"/><rect x="2" y="10" width="1" height="1"/><rect x="3" y="10" width="1" height="1"/><rect x="4" y="10" width="1" height="1"/><rect x="6" y="10" width="1" height="1"/><rect x="7" y="10" width="1" height="1"/><rect x="8" y="10" width="1" height="1"/><rect x="9" y="10" width="1" height="1"/><rect x="10" y="10" width="1" height="1"/><rect x="12" y="10" width="1" height="1"/><rect x="13" y="10" width="1" height="1"/><rect x="15" y="10" width="1" height="1"/><rect x="16" y="10" width="1" height="1"/><rect x="19" y="10" width="1" height="1"/><rect x="20" y="10" width="1" height="1"/><rect x="22" y="10" width="1" height="1"/><rect x="23" y="10" width="1" height="1"/><rect x="24" y="10" width="1" height="1"/><rect x="28" y="10" width="1" height="1"/><rect x="3" y="11" width="1" height="1"/><rect x="4" y="11" width="1" height="1"/><rect x="6" y="11" width="1" height="1"/><rect x="9" y="11" width="1" height="1"/><rect x="12" y="11" width="1" height="1"/><rect x="13" y="11" width="1" height="1"/><rect x="15" y="11" width="1" height="1"/><rect x="16" y="11" width="1" height="1"/><rect x="19" y="11" width="1" height="1"/><rect x="20" y="11" width="1" height="1"/><rect x="21" y="11" width="1" height="1"/><rect x="22" y="11" width="1" height="1"/><rect x="24" y="11" width="1" height="1"/><rect x="25" y="11" width="1" height="1"/><rect x="27" y="11" width="1" height="1"/><rect x="30" y="11" width="1" height="1"/><rect x="2" y="12" width="1" height="1"/><rect x="3" y="12" width="1" height="1"/><rect x="5" y="12" width="1" height="1"/><rect x="7" y="12" width="1" height="1"/><rect x="8" y="12" width="1" height="1"/><rect x="11" y="12" width="1" height="1"/><rect x="15" y="12" width="1" height="1"/><rect x="16" y="12" width="1" height="1"/><rect x="25" y="12" width="1" height="1"/><rect x="26" y="12" width="1" height="1"/><rect x="28" y="12" width="1" height="1"/><rect x="30" y="12" width="1" height="1"/><rect x="3" y="13" width="1" height="1"/><rect x="13" y="13" width="1" height="1"/><rect x="15" y="13" width="1" height="1"/><rect x="16" y="13" width="1" height="1"/><rect x="19" y="13" width="1" height="1"/><rect x="23" y="13" width="1" height="1"/><rect x="25" y="13" width="1" height="1"/><rect x="27" y="13" width="1" height="1"/><rect x="29" y="13" width="1" height="1"/><rect x="30" y="13" width="1" height="1"/><rect x="2" y="14" width="1" height="1"/><rect x="3" y="14" width="1" height="1"/><rect x="5" y="14" width="1" height="1"/><rect x="8" y="14" width="1" height="1"/><rect x="9" y="14" width="1" height="1"/><rect x="10" y="14" width="1" height="1"/><rect x="14" y="14" width="1" height="1"/><rect x="15" y="14" width="1" height="1"/><rect x="16" y="14" width="1" height="1"/><rect x="18" y="14" width="1" height="1"/><rect x="24" y="14" width="1" height="1"/><rect x="26" y="14" width="1" height="1"/><rect x="27" y="14" width="1" height="1"/><rect x="29" y="14" width="1" height="1"/><rect x="30" y="14" width="1" height="1"/><rect x="5" y="15" width="1" height="1"/><rect x="6" y="15" width="1" height="1"/><rect x="11" y="15" width="1" height="1"/><rect x="13" y="15" width="1" height="1"/><rect x="14" y="15" width="1" height="1"/><rect x="15" y="15" width="1" height="1"/><rect x="16" y="15" width="1" height="1"/><rect x="18" y="15" width="1" height="1"/><rect x="19" y="15" width="1" height="1"/><rect x="24" y="15" width="1" height="1"/><rect x="27" y="15" width="1" height="1"/><rect x="30" y="15" width="1" height="1"/><rect x="2" y="16" width="1" height="1"/><rect x="4" y="16" width="1" height="1"/><rect x="5" y="16" width="1" height="1"/><rect x="7" y="16" width="1" height="1"/><rect x="8" y="16" width="1" height="1"/><rect x="9" y="16" width="1" height="1"/><rect x="11" y="16" width="1" height="1"/><rect x="12" y="16" width="1" height="1"/><rect x="13" y="16" width="1" height="1"/><rect x="14" y="16" width="1" height="1"/><rect x="15" y="16" width="1" height="1"/><rect x="16" y="16" width="1" height="1"/><rect x="19" y="16" width="1" height="1"/><rect x="20" y="16" width="1" height="1"/><rect x="24" y="16" width="1" height="1"/><rect x="28" y="16" width="1" height="1"/><rect x="30" y="16" width="1" height="1"/><rect x="6" y="17" width="1" height="1"/><rect x="9" y="17" width="1" height="1"/><rect x="10" y="17" width="1" height="1"/><rect x="11" y="17" width="1" height="1"/><rect x="14" y="17" width="1" height="1"/><rect x="15" y="17" width="1" height="1"/><rect x="16" y="17" width="1" height="1"/><rect x="18" y="17" width="1" height="1"/><rect x="19" y="17" width="1" height="1"/><rect x="20" y="17" width="1" height="1"/><rect x="21" y="17" width="1" height="1"/><rect x="24" y="17" width="1" height="1"/><rect x="27" y="17" width="1" height="1"/><rect x="29" y="17" width="1" height="1"/><rect x="2" y="18" width="1" height="1"/><rect x="3" y="18" width="1" height="1"/><rect x="4" y="18" width="1" height="1"/><rect x="6" y="18" width="1" height="1"/><rect x="7" y="18" width="1" height="1"/><rect x="8" y="18" width="1" height="1"/><rect x="11" y="18" width="1" height="1"/><rect x="13" y="18" width="1" height="1"/><rect x="15" y="18" width="1" height="1"/><rect x="16" y="18" width="1" height="1"/><rect x="19" y="18" width="1" height="1"/><rect x="20" y="18" width="1" height="1"/><rect x="23" y="18" width="1" height="1"/><rect x="24" y="18" width="1" height="1"/><rect x="26" y="18" width="1" height="1"/><rect x="27" y="18" width="1" height="1"/><rect x="3" y="19" width="1" height="1"/><rect x="5" y="19" width="1" height="1"/><rect x="6" y="19" width="1" height="1"/><rect x="9" y="19" width="1" height="1"/><rect x="13" y="19" width="1" height="1"/><rect x="15" y="19" width="1" height="1"/><rect x="16" y="19" width="1" height="1"/><rect x="19" y="19" width="1" height="1"/><rect x="20" y="19" width="1" height="1"/><rect x="23" y="19" width="1" height="1"/><rect x="24" y="19" width="1" height="1"/><rect x="30" y="19" width="1" height="1"/><rect x="2" y="20" width="1" height="1"/><rect x="4" y="20" width="1" height="1"/><rect x="5" y="20" width="1" height="1"/><rect x="7" y="20" width="1" height="1"/><rect x="8" y="20" width="1" height="1"/><rect x="10" y="20" width="1" height="1"/><rect x="11" y="20" width="1" height="1"/><rect x="12" y="20" width="1" height="1"/><rect x="15" y="20" width="1" height="1"/><rect x="20" y="20" width="1" height="1"/><rect x="24" y="20" width="1" height="1"/><rect x="25" y="20" width="1" height="1"/><rect x="26" y="20" width="1" height="1"/><rect x="27" y="20" width="1" height="1"/><rect x="28" y="20" width="1" height="1"/><rect x="29" y="20" width="1" height="1"/><rect x="30" y="20" width="1" height="1"/><rect x="3" y="21" width="1" height="1"/><rect x="10" y="21" width="1" height="1"/><rect x="11" y="21" width="1" height="1"/><rect x="12" y="21" width="1" height="1"/><rect x="13" y="21" width="1" height="1"/><rect x="15" y="21" width="1" height="1"/><rect x="17" y="21" width="1" height="1"/><rect x="19" y="21" width="1" height="1"/><rect x="20" y="21" width="1" height="1"/><rect x="21" y="21" width="1" height="1"/><rect x="29" y="21" width="1" height="1"/><rect x="2" y="22" width="1" height="1"/><rect x="4" y="22" width="1" height="1"/><rect x="5" y="22" width="1" height="1"/><rect x="8" y="22" width="1" height="1"/><rect x="12" y="22" width="1" height="1"/><rect x="14" y="22" width="1" height="1"/><rect x="15" y="22" width="1" height="1"/><rect x="16" y="22" width="1" height="1"/><rect x="21" y="22" width="1" height="1"/><rect x="22" y="22" width="1" height="1"/><rect x="23" y="22" width="1" height="1"/><rect x="24" y="22" width="1" height="1"/><rect x="25" y="22" width="1" height="1"/><rect x="26" y="22" width="1" height="1"/><rect x="30" y="22" width="1" height="1"/><rect x="13" y="23" width="1" height="1"/><rect x="14" y="23" width="1" height="1"/><rect x="15" y="23" width="1" height="1"/><rect x="16" y="23" width="1" height="1"/><rect x="19" y="23" width="1" height="1"/><rect x="22" y="23" width="1" height="1"/><rect x="26" y="23" width="1" height="1"/><rect x="27" y="23" width="1" height="1"/><rect x="30" y="23" width="1" height="1"/><rect x="2" y="24" width="1" height="1"/><rect x="3" y="24" width="1" height="1"/><rect x="4" y="24" width="1" height="1"/><rect x="5" y="24" width="1" height="1"/><rect x="6" y="24" width="1" height="1"/><rect x="7" y="24" width="1" height="1"/><rect x="8" y="24" width="1" height="1"/><rect x="10" y="24" width="1" height="1"/><rect x="13" y="24" width="1" height="1"/><rect x="14" y="24" width="1" height="1"/><rect x="16" y="24" width="1" height="1"/><rect x="18" y="24" width="1" height="1"/><rect x="19" y="24" width="1" height="1"/><rect x="20" y="24" width="1" height="1"/><rect x="21" y="24" width="1" height="1"/><rect x="22" y="24" width="1" height="1"/><rect x="24" y="24" width="1" height="1"/><rect x="26" y="24" width="1" height="1"/><rect x="30" y="24" width="1" height="1"/><rect x="2" y="25" width="1" height="1"/><rect x="8" y="25" width="1" height="1"/><rect x="10" y="25" width="1" height="1"/><rect x="14" y="25" width="1" height="1"/><rect x="15" y="25" width="1" height="1"/><rect x="18" y="25" width="1" height="1"/><rect x="19" y="25" width="1" height="1"/><rect x="20" y="25" width="1" height="1"/><rect x="21" y="25" width="1" height="1"/><rect x="22" y="25" width="1" height="1"/><rect x="26" y="25" width="1" height="1"/><rect x="27" y="25" width="1" height="1"/><rect x="29" y="25" width="1" height="1"/><rect x="30" y="25" width="1" height="1"/><rect x="2" y="26" width="1" height="1"/><rect x="4" y="26" width="1" height="1"/><rect x="5" y="26" width="1" height="1"/><rect x="6" y="26" width="1" height="1"/><rect x="8" y="26" width="1" height="1"/><rect x="10" y="26" width="1" height="1"/><rect x="11" y="26" width="1" height="1"/><rect x="13" y="26" width="1" height="1"/><rect x="16" y="26" width="1" height="1"/><rect x="19" y="26" width="1" height="1"/><rect x="22" y="26" width="1" height="1"/><rect x="23" y="26" width="1" height="1"/><rect x="24" y="26" width="1" height="1"/><rect x="25" y="26" width="1" height="1"/><rect x="26" y="26" width="1" height="1"/><rect x="27" y="26" width="1" height="1"/><rect x="2" y="27" width="1" height="1"/><rect x="4" y="27" width="1" height="1"/><rect x="5" y="27" width="1" height="1"/><rect x="6" y="27" width="1" height="1"/><rect x="8" y="27" width="1" height="1"/><rect x="13" y="27" width="1" height="1"/><rect x="19" y="27" width="1" height="1"/><rect x="21" y="27" width="1" height="1"/><rect x="22" y="27" width="1" height="1"/><rect x="23" y="27" width="1" height="1"/><rect x="25" y="27" width="1" height="1"/><rect x="26" y="27" width="1" height="1"/><rect x="29" y="27" width="1" height="1"/><rect x="30" y="27" width="1" height="1"/><rect x="2" y="28" width="1" height="1"/><rect x="4" y="28" width="1" height="1"/><rect x="5" y="28" width="1" height="1"/><rect x="6" y="28" width="1" height="1"/><rect x="8" y="28" width="1" height="1"/><rect x="10" y="28" width="1" height="1"/><rect x="12" y="28" width="1" height="1"/><rect x="15" y="28" width="1" height="1"/><rect x="18" y="28" width="1" height="1"/><rect x="19" y="28" width="1" height="1"/><rect x="20" y="28" width="1" height="1"/><rect x="21" y="28" width="1" height="1"/><rect x="22" y="28" width="1" height="1"/><rect x="23" y="28" width="1" height="1"/><rect x="25" y="28" width="1" height="1"/><rect x="26" y="28" width="1" height="1"/><rect x="30" y="28" width="1" height="1"/><rect x="2" y="29" width="1" height="1"/><rect x="8" y="29" width="1" height="1"/><rect x="10" y="29" width="1" height="1"/><rect x="11" y="29" width="1" height="1"/><rect x="12" y="29" width="1" height="1"/><rect x="13" y="29" width="1" height="1"/><rect x="18" y="29" width="1" height="1"/><rect x="19" y="29" width="1" height="1"/><rect x="20" y="29" width="1" height="1"/><rect x="22" y="29" width="1" height="1"/><rect x="25" y="29" width="1" height="1"/><rect x="26" y="29" width="1" height="1"/><rect x="27" y="29" width="1" height="1"/><rect x="29" y="29" width="1" height="1"/><rect x="2" y="30" width="1" height="1"/><rect x="3" y="30" width="1" height="1"/><rect x="4" y="30" width="1" height="1"/><rect x="5" y="30" width="1" height="1"/><rect x="6" y="30" width="1" height="1"/><rect x="7" y="30" width="1" height="1"/><rect x="8" y="30" width="1" height="1"/><rect x="10" y="30" width="1" height="1"/><rect x="14" y="30" width="1" height="1"/><rect x="19" y="30" width="1" height="1"/><rect x="20" y="30" width="1" height="1"/><rect x="22" y="30" width="1" height="1"/><rect x="24" y="30" width="1" height="1"/><rect x="26" y="30" width="1" height="1"/><rect x="27" y="30" width="1" height="1"/><rect x="29" y="30" width="1" height="1"/><rect x="30" y="30" width="1" height="1"/></g></svg>
    <div style="display:flex;flex-direction:column;gap:5px;">
      <div style="font-size:0.78rem;color:#94a3b8;">If you find this tool useful, please consider a donation (ETH):</div>
      <div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">
        <span class="donate-addr" id="ethAddr">0x6005b62eFA83a46913Bc7D4C1Cc6617c1eFf3360</span> <span id="copyEthBtn" style="cursor:pointer;font-size:0.75rem;color:#94a3b8;" onclick="copyEthAddr(this)">(Click to Copy)</span>
      </div>
      <div style="font-size:0.75rem;color:#64748b;">Built by <a href="https://github.com/MoreBloodWine?tab=repositories" target="_blank" rel="noopener noreferrer" style="color:#60a5fa;text-decoration:none;font-weight:600;">MoreBloodWine</a></div>
    </div>
  </div>
</div>
  <div id="updModal" style="display:none;position:fixed;inset:0;background:rgba(2,6,23,.82);z-index:60;align-items:center;justify-content:center;padding:16px;">
    <div style="background:var(--card);border:1px solid var(--border);border-radius:12px;max-width:620px;width:100%;padding:20px;box-shadow:0 20px 45px rgba(0,0,0,.55);">
      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">
        <h3 id="updModalTitle" style="margin:0;font-size:1.05rem;">Update Available</h3>
        <button onclick="document.getElementById('updModal').style.display='none'">Close</button>
      </div>
      <div style="font-size:0.82rem;color:#94a3b8;margin-bottom:10px;">Your <code>data.json</code> configuration and pending requests are preserved automatically.</div>
      <pre id="updNotes" style="background:#0b1120;border:1px solid var(--border);border-radius:8px;padding:12px;max-height:260px;overflow:auto;font-size:0.78rem;color:#e2e8f0;white-space:pre-wrap;margin:0 0 14px;"></pre>
      <div style="display:flex;justify-content:flex-end;gap:8px;">
        <button onclick="document.getElementById('updModal').style.display='none'">Cancel</button>
        <button id="applyUpdBtn" class="primary" onclick="applyAppUpdate()">Install Update &amp; Reload</button>
      </div>
    </div>
  </div>

<script>
function copyEthAddr(btn) {
  const addr = '0x6005b62eFA83a46913Bc7D4C1Cc6617c1eFf3360';
  if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(addr); }
  else { const t = document.createElement('textarea'); t.value = addr; document.body.appendChild(t); t.select(); document.execCommand('copy'); t.remove(); }
  btn.textContent = '(Copied!)'; btn.style.color = '#4ade80'; setTimeout(() => { btn.textContent = '(Click to Copy)'; btn.style.color = '#94a3b8'; }, 2000);
}
function fmtNum(n) { return Number(n).toLocaleString('en-US'); }
function openUpdModal() {
  const u = window._updData || {};
  document.getElementById('updModalTitle').textContent = `Update ${u.app || 'App'} (v${u.current} -> v${u.latest})`;
  document.getElementById('updNotes').textContent = u.notes || 'Release notes available on GitHub.';
  document.getElementById('updModal').style.display = 'flex';
}
async function applyAppUpdate() {
  const btn = document.getElementById('applyUpdBtn'); btn.disabled = true; btn.textContent = 'Installing Update...';
  try {
    const r = await fetch('?action=apply_update', { method: 'POST' });
    const d = await r.json();
    if (!d.ok) { alert('Update Failed: ' + d.error); return; }
    document.getElementById('updModal').style.display = 'none';
    setTimeout(() => { window.location.reload(); }, 1400);
  } finally { btn.disabled = false; btn.textContent = 'Install Update & Reload'; }
}
function loadData() {
  fetch('?action=check_update').then(r => r.json()).then(u => {
    const el = document.getElementById('updMeta');
    if (!el || !u || !u.ok) return;
    if (u.has_update) {
      window._updData = u;
      el.innerHTML = `<button style="height:22px;padding:0 8px;font-size:0.72rem;line-height:1;border-color:#f59e0b;color:#fbbf24;background:rgba(245,158,11,.14);" onclick="openUpdModal()">Update Available: v${u.latest}</button>`;
    } else { el.textContent = '(Up to date)'; }
  }).catch(() => {});
}

const PS=5, LIB_PS=15;
let items=[],alpha='ALL',movP=1,movTP=1,tvP=1,tvTP=1,reqs=[],reqP=1,reqTP=1,cfg={};
function esc(v){return String(v??'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');}
function renderMdHtml(md){const lines=String(md||'').split(/\r?\n/);let out='',inUl=false;const fmt=t=>esc(t).replace(/\*\*(.+?)\*\*/g,'<strong style="color:#f8fafc;">$1</strong>').replace(/`([^`]+)`/g,'<code style="background:#1e293b;padding:1px 5px;border-radius:4px;font-size:0.78rem;color:#93c5fd;">$1</code>');for(const raw of lines){const l=raw.trim();if(!l)continue;if(l.startsWith('# ')){if(inUl){out+='</ul>';inUl=false;}out+='<div style="font-size:1rem;font-weight:700;color:#38bdf8;margin-bottom:8px;">'+fmt(l.slice(2))+'</div>';}else if(l.startsWith('## ')){if(inUl){out+='</ul>';inUl=false;}const h=l.slice(3),m=h.match(/^(.+?)\s*(\([^)]+\))$/);out+='<div style="margin:12px 0 6px;font-size:0.9rem;">'+(m?('<strong style="color:#f8fafc;">'+esc(m[1])+'</strong> <span style="color:#94a3b8;font-size:0.8rem;">'+esc(m[2])+'</span>'):('<strong style="color:#f8fafc;">'+fmt(h)+'</strong>'))+'</div>';}else if(l.startsWith('- ')){if(!inUl){out+='<ul style="margin:4px 0 8px;padding-left:18px;display:grid;gap:6px;">';inUl=true;}out+='<li>'+fmt(l.slice(2))+'</li>';}}if(inUl)out+='</ul>';return out;}async function openChangelog(){openM('clM');const el=document.getElementById('clBody');el.textContent='Loading...';try{const d=await fetch('?action=changelog').then(r=>r.json());if(d&&d.ok)el.innerHTML=renderMdHtml(d.content);else el.textContent='Failed to load changelog.';}catch(e){el.textContent='Error: '+e.message;}}
function checkReqBtn(){const b=document.getElementById('subReqBtn');if(!b)return;const u=document.getElementById('rUser').value.trim();const pw=document.getElementById('rPass').value;const em=document.getElementById('rMail').value.trim();const mm=document.getElementById('rMemo').value.trim();const ok=/^[A-Za-z0-9._-]{3,}$/.test(u)&&pw.length>=6&&/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(em)&&mm.length>0;b.disabled=!ok;}
function openM(id){document.getElementById(id).style.display='flex';if(id==='reqM')checkReqBtn();}
function closeM(id){document.getElementById(id).style.display='none';}
function msg(t,err=false){const b=document.getElementById('banner');b.textContent=t;b.style.display='block';b.style.background=err?'rgba(239,68,68,.16)':'rgba(34,197,94,.16)';b.style.border=err?'1px solid rgba(239,68,68,.4)':'1px solid rgba(34,197,94,.4)';b.style.color=err?'#f87171':'#4ade80';}
function openTrailer(it){document.getElementById('trlTitle').textContent=(it.name||'Trailer')+' — Trailer';document.getElementById('trlErr').style.display='none';const v=document.getElementById('trlVid');v.src='?action=trailer&id='+encodeURIComponent(it.id);openM('trlM');v.play().catch(function(){});}
function closeTrailer(){const v=document.getElementById('trlVid');if(v){v.pause();v.removeAttribute('src');v.load();}closeM('trlM');}
function openItemInfo(it){document.getElementById('iiTitle').textContent=it.name||'Untitled';const tl=document.getElementById('iiTagline');if(it.tagline){tl.textContent='"'+it.tagline+'"';tl.style.display='block';}else{tl.textContent='';tl.style.display='none';}const meta=document.getElementById('iiMeta');meta.innerHTML='';const addPill=function(txt,cls){const sp=document.createElement('span');sp.className='badge '+(cls||'b-blue');sp.textContent=txt;meta.appendChild(sp);};addPill(it.type||'Title',it.type==='TV Show'?'b-amber':'b-blue');if(it.year)addPill(String(it.year),'b-blue');if(it.rating)addPill(String(it.rating),'b-blue');if(it.score!==null&&it.score!==undefined&&it.score!=='')addPill('★ '+it.score,'b-green');if(it.runtime&&Number(it.runtime)>0){const mins=Number(it.runtime),h=Math.floor(mins/60),m=mins%60;addPill((h>0?(h+'h '):'')+m+'m','b-blue');}(it.genres||[]).forEach(function(g){if(g)addPill(String(g),'b-blue');});if((it.studios||[]).length)addPill(it.studios.join(', '),'b-blue');document.getElementById('iiBody').textContent=it.overview||'No synopsis available in Jellyfin metadata.';openM('itemInfoM');}
function populateGenres(){const sel=document.getElementById('libGenre');if(!sel)return;const prev=sel.value;const set=new Set();items.forEach(function(it){(it.genres||[]).forEach(function(g){const t=String(g||'').trim();if(t)set.add(t);});});const sorted=Array.from(set).sort(function(a,b){return a.localeCompare(b);});sel.innerHTML='<option value="">All Genres</option>'+sorted.map(function(g){return '<option value="'+esc(g)+'">'+esc(g)+'</option>';}).join('');if(prev&&sorted.includes(prev))sel.value=prev;}
function buildAlpha(){const q=(document.getElementById('libQ')?document.getElementById('libQ').value.trim().toLowerCase():'');const gSel=(document.getElementById('libGenre')?document.getElementById('libGenre').value.trim().toLowerCase():'');const matchQ=items.filter(function(it){if(gSel&&!(it.genres||[]).some(function(g){return String(g||'').trim().toLowerCase()===gSel;}))return false;if(q&&!((it.name||'')+' '+(it.genres||[]).join(' ')+' '+(it.year||'')).toLowerCase().includes(q))return false;return true;});const used=new Set();matchQ.forEach(function(it){const c=(it.name||'').trim().charAt(0).toUpperCase();used.add((c>='A'&&c<='Z')?c:'#');});const ls=['ALL','#'].concat('ABCDEFGHIJKLMNOPQRSTUVWXYZ'.split(''));const bar=document.getElementById('alphaBar');bar.innerHTML='';ls.forEach(function(l){const b=document.createElement('button');b.textContent=l;const has=(l==='ALL')||(matchQ.length>0&&used.has(l));b.disabled=!has;if(alpha===l)b.className='active';b.onclick=function(){alpha=l;buildAlpha();renderLib(true);};bar.appendChild(b);});}
function filterKind(kind){const q=document.getElementById('libQ').value.trim().toLowerCase();const gSel=(document.getElementById('libGenre')?document.getElementById('libGenre').value.trim().toLowerCase():'');return items.filter(function(it){if(it.type!==kind)return false;if(gSel&&!(it.genres||[]).some(function(g){return String(g||'').trim().toLowerCase()===gSel;}))return false;if(alpha!=='ALL'){const c=(it.name||'').trim().charAt(0).toUpperCase();if(alpha==='#'){if(c>='A'&&c<='Z')return false;}else if(c!==alpha)return false;}if(q&&!((it.name||'')+' '+(it.genres||[]).join(' ')+' '+(it.year||'')).toLowerCase().includes(q))return false;return true;});}
function paintPane(list,bId,bodyId,infoId,pnumId,pageVal){document.getElementById(bId).textContent='('+fmtNum(list.length)+')';const tp=Math.max(1,Math.ceil(list.length/LIB_PS));const pg=Math.max(1,Math.min(tp,pageVal));const st=(pg-1)*LIB_PS,sl=list.slice(st,st+LIB_PS);document.getElementById(infoId).textContent=list.length?(fmtNum(st+1)+'-'+fmtNum(Math.min(st+LIB_PS,list.length))+' of '+fmtNum(list.length)):'0 of 0';document.getElementById(pnumId).textContent=fmtNum(pg)+'/'+fmtNum(tp);const pBtns=document.getElementById(pnumId).parentElement.querySelectorAll('button');if(pBtns.length===4){pBtns[0].disabled=(pg<=1);pBtns[1].disabled=(pg<=1);pBtns[2].disabled=(pg>=tp);pBtns[3].disabled=(pg>=tp);}const tb=document.getElementById(bodyId);tb.innerHTML='';if(!sl.length){const tr=tb.insertRow();const td=tr.insertCell();td.colSpan=5;td.style.cssText='text-align:center;color:#94a3b8;padding:20px;';td.textContent='No matches.';return {pg:pg,tp:tp};}sl.forEach(function(it){const tr=tb.insertRow();const td1=tr.insertCell();td1.style.cssText='max-width:210px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;';td1.title=(it.name||'')+' (Click for info)';const stEl=document.createElement('strong');stEl.textContent=it.name||'';stEl.style.cssText='cursor:pointer;color:#f8fafc;';stEl.onmouseover=function(){this.style.color='#38bdf8';this.style.textDecoration='underline';};stEl.onmouseout=function(){this.style.color='#f8fafc';this.style.textDecoration='none';};stEl.onclick=function(){openItemInfo(it);};td1.appendChild(stEl);const td2=tr.insertCell();td2.textContent=it.year||'-';const td3=tr.insertCell();td3.textContent=it.score?('\u2605 '+it.score):(it.rating||'-');const td4=tr.insertCell();const gs=(it.genres||[]).join(', ');td4.style.cssText='color:#94a3b8;max-width:150px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;';td4.title=gs;td4.textContent=gs||'-';const td5=tr.insertCell();td5.style.cssText='text-align:center;';if(it.has_trailer&&it.id){const pb=document.createElement('button');pb.type='button';pb.title='Watch Trailer';pb.textContent='▶';pb.style.cssText='height:24px;min-width:30px;padding:0 8px;font-size:0.74rem;background:rgba(34,197,94,.16);border-color:rgba(34,197,94,.45);color:#4ade80;';pb.onclick=function(){openTrailer(it);};td5.appendChild(pb);}else{const sp=document.createElement('span');sp.style.color='#475569';sp.textContent='—';td5.appendChild(sp);}});return {pg:pg,tp:tp};}
function renderLib(resetP){buildAlpha();if(resetP){movP=1;tvP=1;}const ml=filterKind('Movie'),tl=filterKind('TV Show');document.getElementById('libTotalBadge').textContent='('+fmtNum(ml.length+tl.length)+')';const mr=paintPane(ml,'movBadge','movBody','movInfo','movPNum',movP);movP=mr.pg;movTP=mr.tp;const tr=paintPane(tl,'tvBadge','tvBody','tvInfo','tvPNum',tvP);tvP=tr.pg;tvTP=tr.tp;}
function movGo(p,rel){movP=rel?(movP+p):(p===-1?movP-1:p);renderLib(false);}
function tvGo(p,rel){tvP=rel?(tvP+p):(p===-1?tvP-1:p);renderLib(false);}
function renderReq(){document.getElementById('pendBadge').textContent=fmtNum(reqs.filter(function(r){return r.status==='pending';}).length)+' Pending';reqTP=Math.max(1,Math.ceil(reqs.length/PS));if(reqP>reqTP)reqP=reqTP;if(reqP<1)reqP=1;const st=(reqP-1)*PS,sl=reqs.slice(st,st+PS);document.getElementById('reqInfo').textContent=reqs.length?('Showing '+fmtNum(st+1)+'-'+fmtNum(Math.min(st+PS,reqs.length))+' of '+fmtNum(reqs.length)):'Showing 0 of 0';document.getElementById('reqPNum').textContent='Page '+fmtNum(reqP)+' / '+fmtNum(reqTP);const rBtns=document.getElementById('reqPNum').parentElement.querySelectorAll('button');if(rBtns.length===4){rBtns[0].disabled=(reqP<=1);rBtns[1].disabled=(reqP<=1);rBtns[2].disabled=(reqP>=reqTP);rBtns[3].disabled=(reqP>=reqTP);}document.getElementById('reqBody').innerHTML=sl.length?sl.map(function(r){const b=r.status==='approved'?'<span class="badge b-green">Approved</span>':(r.status==='denied'?'<span class="badge b-red">Denied</span>':'<span class="badge b-amber">Pending</span>');const a=r.status==='pending'?('<button class="push-btn" onclick="actReq(\''+esc(r.id)+'\',\'approve_request\')">Approve</button><button onclick="actReq(\''+esc(r.id)+'\',\'deny_request\')">Deny</button>'):('<span style="font-size:0.75rem;color:#64748b;">'+esc(r.resolved_at)+'</span>');return '<tr><td><strong>'+esc(r.username)+'</strong></td><td>'+esc(r.email)+'</td><td style="max-width:260px;white-space:normal;">'+esc(r.memo||'—')+'</td><td style="font-size:0.8rem;color:#94a3b8;">'+esc(r.created_at)+'</td><td>'+b+'</td><td><div class="actions">'+a+'</div></td></tr>';}).join(''):'<tr><td colspan="6" style="text-align:center;color:#94a3b8;padding:20px;">No requests yet.</td></tr>';}
function reqGo(p){reqP=Math.max(1,Math.min(reqTP,p));renderReq();}
async function subReq(){const d=await fetch('?action=submit_request',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({username:document.getElementById('rUser').value,password:document.getElementById('rPass').value,email:document.getElementById('rMail').value,memo:document.getElementById('rMemo').value})}).then(r=>r.json());if(!d.ok){msg(d.error||'Failed',true);return;}closeM('reqM');msg('Access request submitted!');loadData();}
async function admLogin(){const d=await fetch('?action=login',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({password:document.getElementById('admPw').value})}).then(r=>r.json());if(!d.ok){msg(d.error||'Login failed',true);return;}closeM('logM');msg('Logged in as Admin.');loadData();}
async function admLogout(){await fetch('?action=logout',{method:'POST'});msg('Logged out.');loadData();}
let isAdmAuth=false, admOpen=false;
let activeTplId='sEmBody';function insTag(t){const el=document.getElementById(activeTplId)||document.getElementById('sEmBody');if(!el)return;const st=el.selectionStart??el.value.length,en=el.selectionEnd??el.value.length;el.value=el.value.slice(0,st)+t+el.value.slice(en);el.focus();el.selectionStart=el.selectionEnd=st+t.length;}async function sendTplTest(kind,subId,bodyId,btnId){const b=document.getElementById(btnId),orig=b.textContent;b.disabled=true;b.textContent='Sending...';try{const u=document.getElementById('sSmUser').value;const d=await fetch('?action=test_email',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({smtp_user:u,smtp_pass:document.getElementById('sSmPass').value,smtp_from_name:document.getElementById('sSmFrom').value,test_to:u,test_kind:kind,jellyfin_url:document.getElementById('sJfUrl').value,subject:document.getElementById(subId).value,body:document.getElementById(bodyId).value})}).then(r=>r.json());if(!d.ok){msg('Test Email Failed: '+(d.error||'Error'),true);return;}msg(orig+' sent to '+u+'!');}catch(e){msg('Error: '+e.message,true);}finally{b.disabled=false;b.textContent=orig;}}
function populateSet(){document.getElementById('sJfUrl').value=cfg.jellyfin_url||'';document.getElementById('sJfKey').value=cfg.jellyfin_api_key||'';document.getElementById('sSmUser').value=cfg.smtp_user||'';document.getElementById('sSmPass').value=cfg.smtp_pass||'';document.getElementById('sSmFrom').value=cfg.smtp_from_name||'AccessRequestarr';document.getElementById('sNewPw').value='';document.getElementById('sEmSub').value=cfg.email_subject||'Jellyfin Access Approved';document.getElementById('sReqSub').value=cfg.req_subject||'New Jellyfin Access Request: {username}';document.getElementById('sReqBody').value=cfg.req_body||'New access request submitted:\n\nUsername: {username}\nEmail: {email}\nMemo: {memo}\n\nOpen AccessRequestarr on your local network to approve or deny.';document.getElementById('sEmBody').value=cfg.email_body||'Hi {username},\n\nYour Jellyfin account is ready!\nURL: {url}\nUsername: {username}\nPassword: (chosen at signup)';document.getElementById('sDenySub').value=cfg.deny_subject||'Jellyfin Access Request Update';document.getElementById('sDenyBody').value=cfg.deny_body||'Hi {username},\n\nYour request for Jellyfin access was not approved at this time.';}
function setAdmTab(t){document.getElementById('admPaneReq').style.display=t==='req'?'block':'none';document.getElementById('admPaneSet').style.display=t==='set'?'block':'none';document.getElementById('admTabReq').className=t==='req'?'primary':'';document.getElementById('admTabSet').className=t==='set'?'primary':'';if(t==='set')populateSet();}
function toggleAdmPanel(v){admOpen=v;const showAdm=(isAdmAuth&&admOpen);document.getElementById('admSec').style.display=showAdm?'block':'none';document.getElementById('libCard').style.display=showAdm?'none':'block';const ab=document.getElementById('admBtn');if(ab&&!ab.dataset.pend)ab.className=showAdm?'primary':'';}
function onAdminBtn(){if(!isAdmAuth){openM('logM');return;}toggleAdmPanel(!admOpen);}
async function saveSet(){const d=await fetch('?action=save_settings',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({jellyfin_url:document.getElementById('sJfUrl').value,jellyfin_api_key:document.getElementById('sJfKey').value,smtp_user:document.getElementById('sSmUser').value,smtp_pass:document.getElementById('sSmPass').value,smtp_from_name:document.getElementById('sSmFrom').value,new_admin_pass:document.getElementById('sNewPw').value,email_subject:document.getElementById('sEmSub').value,req_subject:document.getElementById('sReqSub').value,req_body:document.getElementById('sReqBody').value,email_body:document.getElementById('sEmBody').value,deny_subject:document.getElementById('sDenySub').value,deny_body:document.getElementById('sDenyBody').value})}).then(r=>r.json());if(!d.ok){msg(d.error||'Save failed',true);return;}msg('Settings saved.');loadData();}
async function sendTest(){const b=document.getElementById('tstBtn');b.disabled=true;b.textContent='Sending...';try{const u=document.getElementById('sSmUser').value;const d=await fetch('?action=test_email',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({smtp_user:u,smtp_pass:document.getElementById('sSmPass').value,smtp_from_name:document.getElementById('sSmFrom').value,test_to:u})}).then(r=>r.json());if(!d.ok){msg('Test Email Failed: '+(d.error||'Error'),true);return;}msg('Test email sent to '+u+'!');}catch(e){msg('Error: '+e.message,true);}finally{b.disabled=false;b.textContent='Send Test Email';}}
async function actReq(id,act){const d=await fetch('?action='+act,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id})}).then(r=>r.json());if(!d.ok){msg(d.error||'Failed',true);return;}msg(d.message||'Updated.');loadData();}
async function testJf(uId,kId,bId){const b=document.getElementById(bId),orig=b.textContent;b.disabled=true;b.textContent='Testing...';try{const d=await fetch('?action=test_jellyfin',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({jellyfin_url:document.getElementById(uId).value,jellyfin_api_key:document.getElementById(kId).value})}).then(r=>r.json());if(!d.ok){msg('Jellyfin Test Failed: '+(d.error||'Error'),true);return;}msg('Connected to '+d.server+' (v'+d.version+')!');}catch(e){msg('Error: '+e.message,true);}finally{b.disabled=false;b.textContent=orig;}}
async function sendTestSetup(){const b=document.getElementById('suTestEm');b.disabled=true;b.textContent='Sending...';try{const u=document.getElementById('suSmUser').value,to=u;const d=await fetch('?action=test_email',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({smtp_user:u,smtp_pass:document.getElementById('suSmPass').value,smtp_from_name:'AccessRequestarr',test_to:to})}).then(r=>r.json());if(!d.ok){msg('Test Email Failed: '+(d.error||'Error'),true);return;}msg('Test email sent to '+to+'!');}catch(e){msg('Error: '+e.message,true);}finally{b.disabled=false;b.textContent='Send Test Email';}}
async function completeSetup(){const p1=document.getElementById('suPass').value,p2=document.getElementById('suPass2').value;if(p1!==p2){msg('Admin passwords do not match.',true);return;}const b=document.getElementById('suSaveBtn');b.disabled=true;b.textContent='Saving...';try{const d=await fetch('?action=first_time_setup',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({admin_pass:p1,jellyfin_url:document.getElementById('suJfUrl').value,jellyfin_api_key:document.getElementById('suJfKey').value,smtp_user:document.getElementById('suSmUser').value,smtp_pass:document.getElementById('suSmPass').value,smtp_from_name:'AccessRequestarr'})}).then(r=>r.json());if(!d.ok){msg(d.error||'Setup failed',true);return;}msg('Setup complete! Welcome to AccessRequestarr.');admOpen=false;loadData();}catch(e){msg('Error: '+e.message,true);}finally{b.disabled=false;b.textContent='Complete Setup & Launch';}}
async function manualRefresh(){const b=document.getElementById('refBtn');if(b){b.disabled=true;b.textContent='Refreshing...';}try{await loadData();msg('Refreshed.');}finally{if(b){b.disabled=false;b.textContent='Refresh';}}}
const _orig=loadData;
loadData=async function(){_orig();try{const st=await fetch('?action=state').then(r=>r.json());if(st&&st.ok){const done=!!st.setup_done,canAdm=!!st.can_admin,pend=Number(st.pending_count||0);isAdmAuth=!!st.is_admin;document.getElementById('subTitle').textContent=done?'Jellyfin Media Catalog \u2022 Click Any Title for Info \u2022 Filter by Genre & A\u2013Z \u2022 Self-Service Access Requests':'Initial administrator setup required';document.getElementById('setupSec').style.display=done?'none':'block';document.getElementById('libCard').style.display=(done&&!(isAdmAuth&&admOpen))?'block':'none';document.getElementById('reqBtn').style.display=done?'inline-flex':'none';const ab=document.getElementById('admBtn'),lbBtn=document.getElementById('logoutBtn');ab.style.display=(done&&canAdm)?'inline-flex':'none';const um=document.getElementById('updMeta');if(um)um.style.display=canAdm?'inline':'none';lbBtn.style.display=(done&&isAdmAuth)?'inline-flex':'none';ab.textContent=pend>0?('Admin ('+pend+')'):'Admin';ab.dataset.pend=pend>0?'1':'';if(pend>0){ab.className='';ab.style.borderColor='#f59e0b';ab.style.color='#fbbf24';ab.style.background='rgba(245,158,11,.14)';ab.style.boxShadow='0 0 0 1px rgba(245,158,11,.35)';}else{ab.style.borderColor='';ab.style.color='';ab.style.background='';ab.style.boxShadow='';ab.className=(isAdmAuth&&admOpen)?'primary':'';}document.getElementById('admSec').style.display=(done&&isAdmAuth&&admOpen)?'block':'none';if(!done)return;if(isAdmAuth){cfg=st.settings||{};reqs=(st.requests||[]).slice().reverse();renderReq();populateSet();}}const lb=await fetch('?action=library').then(r=>r.json());if(lb&&lb.ok){items=lb.items||[];populateGenres();renderLib(false);}else if(lb&&lb.error)document.getElementById('movBody').innerHTML=document.getElementById('tvBody').innerHTML='<tr><td colspan="5" style="text-align:center;color:#f87171;padding:22px;">'+esc(lb.error)+'</td></tr>';}catch(e){}};
buildAlpha();loadData();
</script>
</body>
</html>
