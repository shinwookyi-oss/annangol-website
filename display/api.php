<?php
// AnnanGol in-store display: state, admin login and media uploads.
// Data (state.json, uploaded media) lives OUTSIDE public_html when possible so a
// Git deploy never touches it. The admin password hash is DISPLAY_PASSWORD_HASH below
// unless <display data dir>/config.json holds its own {"password_hash":"..."}.
declare(strict_types=1);
define('AG_ANALYTICS', 1);
require __DIR__ . '/../api/lib.php';

const DISPLAY_PASSWORD_HASH = '$2y$12$OF0WDJgnFaZxD4H1ZCrZQukwA5j6auIYFXmlAaO3EmfSWFIw1EDry';
const DISPLAY_MAX_STATE_BYTES = 600000;
const DISPLAY_EXT = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
                     'gif' => 'image/gif', 'mp4' => 'video/mp4', 'webm' => 'video/webm', 'mov' => 'video/quicktime'];

function display_dir(): string {
    static $dir = null;
    if ($dir !== null) return $dir;
    foreach ([dirname(__DIR__, 2) . '/display-data', __DIR__ . '/.data'] as $c) {
        if ((is_dir($c) || @mkdir($c, 0700, true)) && is_writable($c)) {
            if (!is_dir("$c/media")) @mkdir("$c/media", 0700, true);
            return $dir = $c;
        }
    }
    throw new RuntimeException('No writable display data directory');
}
function display_hash(): string {
    $f = display_dir() . '/config.json';
    $cfg = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
    return (string)($cfg['password_hash'] ?? DISPLAY_PASSWORD_HASH);
}
function out($data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function start_session(): void {
    session_name('ag_display');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/display/', 'secure' => !empty($_SERVER['HTTPS']),
                               'httponly' => true, 'samesite' => 'Strict']);
    session_start();
}
function device_secret(): string {
    $f = display_dir() . '/device.key';
    if (!is_file($f)) @file_put_contents($f, bin2hex(random_bytes(32)), LOCK_EX);
    return trim((string)@file_get_contents($f));
}
function device_token_ok(string $t): bool {
    if (!preg_match('~^([0-9a-f]{16})\.([0-9a-f]{64})$~', $t, $m)) return false;
    $s = device_secret();
    return $s !== '' && hash_equals(hash_hmac('sha256', $m[1], $s), $m[2]);
}
function need_auth(): void {
    start_session();
    if (empty($_SESSION['ok'])) out(['error' => 'auth'], 401);
    session_write_close();
}
// The Neighbor TV: turn a share link (theneighbortv.com/s/..., /news/...) into the address of its video file,
// so the admin can paste the link they copied. Only that one site is ever requested, redirects included.
const TNT_HOST = 'theneighbortv.com';
function tnt_get(string $url): array {                     // [status, body, redirect target]
    $ua = 'Mozilla/5.0 (compatible; AnnanGolDisplay/1.0)';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5,
                                CURLOPT_USERAGENT => $ua, CURLOPT_HTTPHEADER => ['Accept: text/html']]);
        $body = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $loc = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL); curl_close($ch);
        return [$code, is_string($body) ? $body : '', $loc];
    }
    $ctx = stream_context_create(['http' => ['method' => 'GET', 'header' => "User-Agent: $ua\r\nAccept: text/html", 'timeout' => 10, 'follow_location' => 0, 'ignore_errors' => true]]);
    $body = @file_get_contents($url, false, $ctx); $code = 0; $loc = '';
    foreach (($http_response_header ?? []) as $h) {
        if (preg_match('~^HTTP/\S+\s+(\d{3})~', $h, $m)) $code = (int)$m[1];
        if (stripos($h, 'Location:') === 0) $loc = trim(substr($h, 9));
    }
    return [$code, is_string($body) ? $body : '', $loc];
}
function tnt_resolve(string $url, ?callable $get = null): array {
    $get = $get ?: 'tnt_get';
    $uuid = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';
    $title = '';
    for ($i = 0; $i < 5; $i++) {
        $url = (string)preg_replace('~^http://~i', 'https://', $url);
        $p = parse_url($url);
        if (!is_array($p) || strtolower((string)($p['scheme'] ?? '')) !== 'https' || !in_array(strtolower((string)($p['host'] ?? '')), [TNT_HOST, 'www.' . TNT_HOST], true)) return ['error' => 'host'];
        if (preg_match("~/media/($uuid)/main~i", $url, $m)) return ['src' => 'https://' . TNT_HOST . '/media/' . strtolower($m[1]) . '/main', 'title' => $title];
        [$code, $body, $loc] = $get($url);
        if ($code >= 300 && $code < 400 && $loc !== '') {
            $url = preg_match('~^https?://~i', $loc) ? $loc : 'https://' . TNT_HOST . '/' . ltrim($loc, '/');
            continue;
        }
        if ($code !== 200) return ['error' => $code ? "http $code" : 'no connection'];
        $body = str_replace(['\\/', '\\u002F', '\\u002f'], '/', $body);
        if ($title === '' && preg_match('~<title[^>]*>(.*?)</title>~is', $body, $t)) {
            $title = trim(html_entity_decode(strip_tags($t[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $title = clip(trim((string)preg_replace('~\s*[|·–-]\s*THE NEIGHBOR (TV|TIMES).*$~iu', '', $title)), 60);
        }
        if (preg_match("~/media/($uuid)/main~i", $body, $m)) return ['src' => 'https://' . TNT_HOST . '/media/' . strtolower($m[1]) . '/main', 'title' => $title];
        if (preg_match("~/news/($uuid)~i", $body, $m) && stripos($url, '/news/' . $m[1]) === false) { $url = 'https://' . TNT_HOST . '/news/' . strtolower($m[1]); continue; }
        return ['error' => 'novideo'];
    }
    return ['error' => 'loop'];
}
function need_post(): void {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') out(['error' => 'method'], 405);
}
// One-time import shipped with the site (display/import.json): schedule days and playlist
// changes are written into the saved state once per import id, so later admin edits are kept.
function apply_import(): void {
    $src = __DIR__ . '/import.json';
    if (!is_file($src)) return;
    $imp = json_decode((string)file_get_contents($src), true);
    if (!is_array($imp) || empty($imp['id'])) return;
    $mark = display_dir() . '/import-applied.txt';
    if (is_file($mark) && trim((string)file_get_contents($mark)) === (string)$imp['id']) return;
    $f = display_dir() . '/state.json';
    $state = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
    if (is_array($imp['schedule'] ?? null)) {
        if (!is_array($state['schedule'] ?? null)) $state['schedule'] = [];
        foreach ($imp['schedule'] as $day => $entry) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$day) && is_array($entry)) $state['schedule'][$day] = $entry;
        }
    }
    // menu_default: menu settings that are filled in only when the admin has not set them
    if (is_array($imp['menu_default'] ?? null)) {
        if (!is_array($state['menu'] ?? null)) $state['menu'] = [];
        foreach ($imp['menu_default'] as $k => $v) { if (!array_key_exists($k, $state['menu'])) $state['menu'][$k] = $v; }
    }
    if (is_array($state['items'] ?? null)) {
        // items_set: change fields of existing items by id (null removes a field)
        if (is_array($imp['items_set'] ?? null)) {
            foreach ($state['items'] as &$it) {
                $set = $imp['items_set'][$it['id'] ?? ''] ?? null;
                if (!is_array($set)) continue;
                foreach ($set as $k => $v) { if ($v === null) unset($it[$k]); else $it[$k] = $v; }
            }
            unset($it);
        }
        // items_add: append items whose id is not there yet
        if (is_array($imp['items_add'] ?? null)) {
            $have = array_column($state['items'], 'id');
            foreach ($imp['items_add'] as $n) {
                if (is_array($n) && !empty($n['id']) && !in_array($n['id'], $have, true)) $state['items'][] = $n;
            }
        }
    }
    $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (file_put_contents("$f.tmp", $json, LOCK_EX) !== false && rename("$f.tmp", $f)) file_put_contents($mark, (string)$imp['id'], LOCK_EX);
    clearstatcache();
}
// A per-day visitor id (no IP is stored), used only to stop repeat likes and floods of suggestions.
function visitor_id(): string {
    return substr(hash('sha256', ag_daily_salt(gmdate('Y-m-d')) . '|' . ag_client_ip() . '|' . ($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 16);
}
// Read-modify-write a small JSON file under an exclusive lock.
function json_update(string $file, callable $fn) {
    $fh = fopen($file, 'c+');
    if (!$fh) throw new RuntimeException('open');
    flock($fh, LOCK_EX);
    $raw = stream_get_contents($fh);
    $data = $raw !== '' && $raw !== false ? (json_decode($raw, true) ?: []) : [];
    $res = $fn($data);
    ftruncate($fh, 0); rewind($fh);
    fwrite($fh, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    fflush($fh); flock($fh, LOCK_UN); fclose($fh);
    return $res;
}
function json_read(string $file): array {
    return is_file($file) ? (json_decode((string)file_get_contents($file), true) ?: []) : [];
}
function clip($v, int $max): string {
    $s = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', (string)$v) ?? '');
    return function_exists('mb_substr') ? mb_substr($s, 0, $max) : substr($s, 0, $max);
}

// ---- Google reviews for the website (Places API) --------------------------------------
// The API key lives in <display data dir>/reviews.json and is never sent to a browser or
// put in state.json. Google is asked at most once per REVIEWS_TTL; a failed request is not
// retried for REVIEWS_RETRY seconds, and the last good answer is shown meanwhile.
const REVIEWS_TTL = 3600;
const REVIEWS_RETRY = 600;
const REVIEWS_QUERY = 'AnnanGol 4215 Tom Davis Dr Annandale VA 22003';
function reviews_http(string $method, string $url, string $key, string $mask, ?array $body = null): array {
    $hdr = ['X-Goog-Api-Key: ' . $key, 'X-Goog-FieldMask: ' . $mask, 'Content-Type: application/json'];
    $raw = false; $code = 0;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $hdr, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 5]);
        if ($method === 'POST') { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
        $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    } else {
        $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $hdr), 'timeout' => 8,
                                                 'ignore_errors' => true, 'content' => $body === null ? '' : json_encode($body)]]);
        $raw = @file_get_contents($url, false, $ctx);
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) $code = (int)$m[1];
    }
    $j = is_string($raw) ? json_decode($raw, true) : null;
    if ($code === 200 && is_array($j)) return ['ok' => true, 'data' => $j];
    $msg = is_array($j) ? (string)($j['error']['message'] ?? '') : '';
    return ['ok' => false, 'error' => clip($msg !== '' ? $msg : ($code ? "HTTP $code" : 'no connection'), 300)];
}
// Ask Google now and keep the answer; returns '' or the reason it did not work.
function reviews_refresh(): string {
    $file = display_dir() . '/reviews.json';
    $cfg = json_read($file);
    $key = (string)($cfg['key'] ?? '');
    if ($key === '') return 'no key';
    $pid = (string)($cfg['placeId'] ?? ''); $err = '';
    if ($pid === '') {                                     // the place ID is looked up once and kept
        $r = reviews_http('POST', 'https://places.googleapis.com/v1/places:searchText', $key, 'places.id', ['textQuery' => REVIEWS_QUERY]);
        if (!$r['ok']) $err = $r['error'];
        else { $pid = (string)($r['data']['places'][0]['id'] ?? ''); if ($pid === '') $err = 'place not found'; }
    }
    $data = null;
    if ($err === '') {
        $r = reviews_http('GET', 'https://places.googleapis.com/v1/places/' . rawurlencode($pid), $key, 'id,rating,userRatingCount,googleMapsUri,reviews');
        if (!$r['ok']) $err = $r['error'];
        else {
            $p = $r['data']; $list = [];
            foreach ((array)($p['reviews'] ?? []) as $v) {
                $text = clip($v['originalText']['text'] ?? ($v['text']['text'] ?? ''), 1200);
                $name = clip($v['authorAttribution']['displayName'] ?? '', 80);
                if ($text === '' || $name === '') continue;
                $list[] = ['name' => $name, 'uri' => clip($v['authorAttribution']['uri'] ?? '', 300), 'stars' => (int)round((float)($v['rating'] ?? 0)),
                           'text' => $text, 'time' => clip($v['publishTime'] ?? '', 40), 'url' => clip($v['googleMapsUri'] ?? '', 300)];
            }
            $data = ['rating' => round((float)($p['rating'] ?? 0), 1), 'count' => (int)($p['userRatingCount'] ?? 0),
                     'url' => clip($p['googleMapsUri'] ?? '', 300), 'reviews' => $list];
        }
    }
    json_update($file, function (&$d) use ($pid, $data, $err) {
        if ($pid !== '') $d['placeId'] = $pid;
        $d['tried'] = time(); $d['error'] = $err;
        if ($data !== null) $d['cache'] = ['at' => time(), 'data' => $data];
    });
    return $err;
}
function reviews_status(): array {                         // for the admin screen; the key itself is never returned
    $c = json_read(display_dir() . '/reviews.json'); $d = $c['cache']['data'] ?? null;
    return ['hasKey' => !empty($c['key']), 'minStars' => (int)($c['minStars'] ?? 4), 'error' => (string)($c['error'] ?? ''),
            'rating' => $d['rating'] ?? null, 'count' => $d['count'] ?? null, 'shown' => is_array($d) ? count(reviews_pick($d, (int)($c['minStars'] ?? 4))) : 0,
            'at' => (int)($c['cache']['at'] ?? 0)];
}
function reviews_pick(array $d, int $min): array {
    return array_values(array_filter((array)($d['reviews'] ?? []), function ($r) use ($min) { return (int)($r['stars'] ?? 0) >= $min; }));
}
function media_name(string $f): ?string {
    return preg_match('/^[a-f0-9]{16}\.(' . implode('|', array_keys(DISPLAY_EXT)) . ')$/', $f) ? $f : null;
}

// ---- Daily photos (K-JjamBab trays and K-DosiRock boxes), shown by date on the website ----
// photos.json holds {items:[{id,date,kind:'tray'|'box',size:''|'S'|'M'|'L',src,th,cap,capEn}]}.
// src/th are either a site path (img/daily/…, shipped with the site) or 'up:<file>' for an upload.
const PHOTO_EXT = ['jpg', 'jpeg', 'png', 'webp'];
function photos_seed(): void {                             // photos shipped with the site are each added once, so one deleted in the admin stays deleted
    $src = __DIR__ . '/photos-seed.json';
    if (!is_file($src)) return;
    $seed = json_decode((string)file_get_contents($src), true);
    if (!is_array($seed) || !is_array($seed['items'] ?? null)) return;
    $items = array_values(array_filter($seed['items'], function ($it) { return is_array($it) && !empty($it['id']); }));
    $file = display_dir() . '/photos.json';
    // The first set (through Nov 17, 2026) was recorded as a whole in photos-seed-applied.txt, before ids were kept per photo.
    $first = is_file(display_dir() . '/photos-seed-applied.txt')
        ? array_column(array_filter($items, function ($it) { return (string)($it['date'] ?? '') <= '2026-11-17'; }), 'id') : [];
    $done = function (array $d) use ($first): array { return is_array($d['seeded'] ?? null) ? $d['seeded'] : $first; };
    if (!array_diff(array_column($items, 'id'), $done(json_read($file)))) return;   // nothing new: no write
    json_update($file, function (&$d) use ($items, $done) {
        if (!is_array($d['items'] ?? null)) $d['items'] = [];
        $seeded = $done($d); $have = array_column($d['items'], 'id');
        foreach ($items as $it) {
            if (in_array($it['id'], $seeded, true)) continue;
            if (!in_array($it['id'], $have, true)) $d['items'][] = $it;
            $seeded[] = $it['id'];
        }
        $d['seeded'] = array_values(array_unique($seeded));
    });
}
function photos_list(): array {                            // newest day first; within a day trays, then boxes S, M, L
    try { photos_seed(); } catch (Throwable $e) {}
    $items = array_values(array_filter((array)(json_read(display_dir() . '/photos.json')['items'] ?? []), 'is_array'));
    $rank = function (array $p) { return ($p['kind'] ?? '') === 'tray' ? 0 : 1 + (int)array_search($p['size'] ?? '', ['', 'S', 'M', 'L'], true); };
    usort($items, function ($a, $b) use ($rank) {
        return [(string)($b['date'] ?? ''), $rank($a), (string)($a['id'] ?? '')] <=> [(string)($a['date'] ?? ''), $rank($b), (string)($b['id'] ?? '')];
    });
    foreach ($items as &$p) {                              // site photos carry their file time, so a replaced picture is not served from an old cached copy
        foreach (['src', 'th'] as $k) {
            $v = (string)($p[$k] ?? '');
            if ($v !== '' && strpos($v, 'up:') !== 0 && preg_match('~^img/[\w./-]+$~', $v) && strpos($v, '..') === false && is_file($f = dirname(__DIR__) . '/' . $v)) $p[$k] = $v . '?v=' . filemtime($f);
        }
    }
    unset($p);
    return $items;
}
function photo_fields(array $in): ?array {                 // the editable fields of a photo, or null when they are not valid
    $date = (string)($in['date'] ?? ''); $kind = (string)($in['kind'] ?? ''); $size = strtoupper((string)($in['size'] ?? ''));
    $t = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$t || $t->format('Y-m-d') !== $date) return null;
    if (!in_array($kind, ['tray', 'box'], true)) return null;
    if ($kind === 'tray' || !in_array($size, ['S', 'M', 'L'], true)) $size = '';
    return ['date' => $date, 'kind' => $kind, 'size' => $size, 'cap' => clip($in['cap'] ?? '', 80), 'capEn' => clip($in['capEn'] ?? '', 80)];
}
function photo_store(?array $up): ?string {                // keep an uploaded picture; returns its stored name
    if (!$up || ($up['error'] ?? 1) !== UPLOAD_ERR_OK) return null;
    $ext = strtolower(pathinfo((string)$up['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, PHOTO_EXT, true)) return null;
    $mime = (string)(new finfo(FILEINFO_MIME_TYPE))->file($up['tmp_name']);
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) return null;
    $name = bin2hex(random_bytes(8)) . '.' . $ext;
    return move_uploaded_file($up['tmp_name'], display_dir() . '/media/' . $name) ? $name : null;
}
function photo_unlink(array $p): void {                    // remove a photo's uploaded files (site files are left alone)
    foreach (['src', 'th'] as $k) {
        $v = (string)($p[$k] ?? '');
        if (strpos($v, 'up:') === 0 && ($n = media_name(substr($v, 3)))) @unlink(display_dir() . '/media/' . $n);
    }
}

// ---- Survey mail and scheduled reports (daily, weekly, monthly) ----
function survey_mail(array $to, string $subject, string $body): bool {      // plain-text mail from the site's own domain
    $h = "From: AnnanGol Survey <noreply@annangol.com>\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit";
    $ok = (bool)$to;
    foreach ($to as $t) { $ok = @mail($t, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $h, '-fnoreply@annangol.com') && $ok; }
    return $ok;
}
// The period a report covers: the last finished one (scheduled) or the current one so far ($current).
function survey_period(string $kind, bool $current): array {
    $t = new DateTimeImmutable('today');
    if ($kind === 'weekly') { $mon = $t->modify('-' . ((int)$t->format('N') - 1) . ' days'); return $current ? [$mon->format('Y-m-d'), $t->format('Y-m-d')] : [$mon->modify('-7 days')->format('Y-m-d'), $mon->modify('-1 day')->format('Y-m-d')]; }
    if ($kind === 'monthly') { $first = $t->modify('first day of this month'); return $current ? [$first->format('Y-m-d'), $t->format('Y-m-d')] : [$first->modify('-1 month')->format('Y-m-d'), $first->modify('-1 day')->format('Y-m-d')]; }
    return $current ? [$t->format('Y-m-d'), $t->format('Y-m-d')] : [$t->modify('-1 day')->format('Y-m-d'), $t->modify('-1 day')->format('Y-m-d')];
}
// One report for every survey that was switched on during the period; null when there was none.
function survey_report(string $kind, string $from, string $to): ?array {
    $defs = json_decode((string)@file_get_contents(__DIR__ . '/../survey/surveys.json'), true) ?: [];
    $store = json_read(display_dir() . '/survey.json');
    $name = ['daily' => '일간', 'weekly' => '주간', 'monthly' => '월간'][$kind];
    $days = (int)((strtotime($to) - strtotime($from)) / 86400) + 1;
    $pfrom = date('Y-m-d', strtotime("$from -$days days")); $pto = date('Y-m-d', strtotime("$from -1 day"));
    $out = []; $total = 0;
    foreach ($defs as $id => $d) {
        foreach (['on', 'start', 'end'] as $k) { if (array_key_exists($k, $store['cfg'][$id] ?? [])) $d[$k] = $store['cfg'][$id][$k]; }
        if (empty($d['on']) || (!empty($d['start']) && $d['start'] > $to) || (!empty($d['end']) && $d['end'] < $from)) continue;
        $rows = []; $prev = 0; $issued = 0; $used = 0; $langs = [];
        foreach (($store['rows'] ?? []) as $r) {
            if ($r['s'] !== $id) continue;
            if (!empty($r['used']) && substr($r['used'], 0, 10) >= $from && substr($r['used'], 0, 10) <= $to) $used++;
            if ($r['day'] >= $pfrom && $r['day'] <= $pto) $prev++;
            if ($r['day'] < $from || $r['day'] > $to) continue;
            $rows[] = $r; if (!empty($r['coupon'])) $issued++;
            $l = $r['lang'] ?: '-'; $langs[$l] = ($langs[$l] ?? 0) + 1;
        }
        $n = count($rows); $total += $n;
        $L = ['■ ' . ($d['title']['ko'] ?? $id), '응답 ' . $n . '건 (직전 같은 기간 ' . $prev . '건)  ·  쿠폰 발급 ' . $issued . '장  ·  쿠폰 사용 ' . $used . '장'];
        if ($n) {
            arsort($langs); $L[] = '언어: ' . implode(', ', array_map(function ($k, $v) { return "$k $v"; }, array_keys($langs), $langs));
            foreach (($d['questions'] ?? []) as $q) {
                $L[] = ''; $L[] = '· ' . ($q['label']['ko'] ?? $q['id']);
                if ($q['type'] === 'text') {
                    $c = 0;
                    foreach ($rows as $r) { if (!empty($r['a'][$q['id']]) && $c < 40) { $L[] = '   - ' . str_replace(["\r", "\n"], ' ', $r['a'][$q['id']]); $c++; } }
                    if (!$c) $L[] = '   (없음)';
                    continue;
                }
                $cnt = []; $sum = 0; $num = 0; $numeric = true;
                foreach ($q['options'] as $o) { $cnt[$o['v']] = 0; if (!is_numeric($o['v'])) $numeric = false; }
                foreach ($rows as $r) { foreach ((array)($r['a'][$q['id']] ?? []) as $v) { if (isset($cnt[$v])) { $cnt[$v]++; if ($numeric) { $sum += (float)$v; $num++; } } } }
                if ($numeric && $num) $L[] = '   평균 ' . number_format($sum / $num, 2) . ' (' . $num . '명)';
                foreach ($q['options'] as $o) { $c = $cnt[$o['v']]; $L[] = '   ' . ($o['label']['ko'] ?? $o['v']) . ': ' . $c . '명 (' . round($c / $n * 100) . '%)'; }
            }
        }
        $out[] = implode("\n", $L);
    }
    if (!$out) return null;
    $range = $from === $to ? $from : "$from ~ $to";
    return ['subject' => "[아난골] 설문 $name 보고서 — $range · 응답 {$total}건",
            'body' => "아난골 설문 $name 보고서\n기간: $range\n\n" . implode("\n\n────────────────────\n\n", $out) . "\n\n전체 응답: https://annangol.com/display/survey.html"];
}
// Today's code of every open survey and coupon campaign that asks for one; null when there is none.
function survey_codes_mail(): ?array {
    $defs = json_decode((string)@file_get_contents(__DIR__ . '/../survey/surveys.json'), true) ?: [];
    $store = json_read(display_dir() . '/survey.json'); $today = date('Y-m-d'); $L = [];
    $open = function (array $d) use ($today) { return !empty($d['on']) && !empty($d['code']) && (empty($d['start']) || $d['start'] <= $today) && (empty($d['end']) || $d['end'] >= $today); };
    $code = function (string $key) use ($store, $today) { return str_pad((string)(hexdec(substr(hash_hmac('sha256', "$key|$today", (string)($store['secret'] ?? '')), 0, 7)) % 10000), 4, '0', STR_PAD_LEFT); };
    foreach ($defs as $id => $d) {
        foreach (['on', 'start', 'end'] as $k) { if (array_key_exists($k, $store['cfg'][$id] ?? [])) $d[$k] = $store['cfg'][$id][$k]; }
        if ($open($d)) $L[] = $code($id) . '   ' . ($d['title']['ko'] ?? $id);
    }
    foreach ((array)($store['campaigns'] ?? []) as $id => $c) { if (!empty($c['public']) && $open($c)) $L[] = $code("k:$id") . '   ' . ($c['title']['ko'] ?: ($c['title']['en'] ?? $id)); }
    if (!$L || empty($store['secret'])) return null;
    return ['subject' => "[아난골] 오늘의 코드 $today — " . substr($L[0], 0, 4) . (count($L) > 1 ? ' 외 ' . (count($L) - 1) . '개' : ''),
            'body' => "오늘의 코드 ($today)\n\n" . implode("\n", $L) . "\n\n식사하신 손님께만 알려 주세요. 코드는 매일 자정(동부 시간)에 바뀝니다.\n관리 화면: https://annangol.com/display/survey.html"];
}
// Called on ordinary site traffic: sends what is switched on once per day / week / month.
// Today's code goes out from midnight; the reports go out after 6 AM Eastern.
function survey_reports_due(): void {
    $f = display_dir() . '/survey-report.json';
    $m = json_read($f);
    if (empty($m['on']) || !array_filter($m['on'])) return;
    $keys = ['code' => date('Y-m-d')];
    if ((int)date('G') >= 6) $keys += ['daily' => date('Y-m-d'), 'weekly' => date('Y-m-d', strtotime('-' . ((int)date('N') - 1) . ' days')), 'monthly' => date('Y-m-01')];
    $due = [];
    foreach ($keys as $k => $key) { if (!empty($m['on'][$k]) && ($m['sent'][$k] ?? '') !== $key) $due[] = $k; }
    if (!$due) return;
    $due = json_update($f, function (&$d) use ($keys) {               // claim under the lock, so each mail goes out once
        $mine = [];
        foreach ($keys as $k => $key) { if (!empty($d['on'][$k]) && ($d['sent'][$k] ?? '') !== $key) { $d['sent'][$k] = $key; $mine[] = $k; } }
        return $mine;
    });
    $to = array_values(array_filter((array)(json_read(display_dir() . '/survey.json')['notify'] ?? []), 'is_string'));
    if (!$to) return;
    foreach ($due as $k) {
        if ($k === 'code') $r = survey_codes_mail();
        else { [$a, $b] = survey_period($k, false); $r = survey_report($k, $a, $b); }
        if ($r) survey_mail($to, $r['subject'], $r['body']);
    }
}

try {
    $a = (string)($_GET['a'] ?? 'state');

    if ($a === 'file') {                                   // serve an uploaded file (with Range for video)
        $name = media_name((string)($_GET['f'] ?? ''));
        $path = $name ? display_dir() . '/media/' . $name : '';
        if (!$name || !is_file($path)) { http_response_code(404); exit; }
        $size = filesize($path);
        $start = 0; $end = $size - 1;
        header('Content-Type: ' . DISPLAY_EXT[pathinfo($name, PATHINFO_EXTENSION)]);
        header('Accept-Ranges: bytes');
        header('Cache-Control: public, max-age=31536000, immutable');
        header('X-Content-Type-Options: nosniff');
        if (preg_match('/^bytes=(\d*)-(\d*)$/', (string)($_SERVER['HTTP_RANGE'] ?? ''), $m) && ($m[1] !== '' || $m[2] !== '')) {
            if ($m[1] === '') { $start = max(0, $size - (int)$m[2]); }
            else { $start = (int)$m[1]; if ($m[2] !== '') $end = min($end, (int)$m[2]); }
            if ($start > $end || $start >= $size) { http_response_code(416); header("Content-Range: bytes */$size"); exit; }
            http_response_code(206);
            header("Content-Range: bytes $start-$end/$size");
        }
        header('Content-Length: ' . ($end - $start + 1));
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD') exit;
        while (ob_get_level()) ob_end_clean();
        $fh = fopen($path, 'rb'); fseek($fh, $start);
        $left = $end - $start + 1;
        while ($left > 0 && !feof($fh) && !connection_aborted()) {
            $buf = fread($fh, (int)min(262144, $left)); if ($buf === false) break;
            echo $buf; flush(); $left -= strlen($buf);
        }
        fclose($fh); exit;
    }

    if ($a === 'state') {                                  // public: what the board plays
        apply_import();
        try { survey_reports_due(); } catch (Throwable $e) {}
        $f = display_dir() . '/state.json';
        $raw = is_file($f) ? (string)file_get_contents($f) : '';
        $state = $raw !== '' ? json_decode($raw, true) : null;
        out(['state' => $state, 'likes' => (object)(json_read(display_dir() . '/likes.json')['counts'] ?? []),
             'photos' => array_slice(photos_list(), 0, 80),   // daily tray and lunch-box photos for the website
             'version' => $raw !== '' ? (string)filemtime($f) . '-' . strlen($raw) : '0',
             'app' => (string)@filemtime(__DIR__ . '/index.html')]);   // lets open screens notice a new page version
    }

    if ($a === 'like') {                                   // public: "I want this" on a dish of the weekly menu
        need_post();
        $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
        $dish = clip($in['dish'] ?? '', 60);
        $state = json_read(display_dir() . '/state.json');
        $known = [];
        foreach (($state['schedule'] ?? []) as $e) { if (is_array($e) && trim((string)($e['main'] ?? '')) !== '') $known[trim((string)$e['main'])] = 1; }
        if ($dish === '' || !isset($known[$dish])) out(['error' => 'dish'], 400);
        if (ag_is_bot((string)($_SERVER['HTTP_USER_AGENT'] ?? ''))) out(['ok' => true, 'count' => 0]);
        $day = gmdate('Y-m-d'); $key = visitor_id() . '|' . $dish;
        $count = json_update(display_dir() . '/likes.json', function (&$d) use ($day, $key, $dish) {
            if (!is_array($d['counts'] ?? null)) $d['counts'] = [];
            if (($d['day'] ?? '') !== $day) { $d['day'] = $day; $d['seen'] = []; }   // one like per visitor, dish and day
            if (empty($d['seen'][$key])) { $d['seen'][$key] = 1; $d['counts'][$dish] = (int)($d['counts'][$dish] ?? 0) + 1; }
            return (int)$d['counts'][$dish];
        });
        out(['ok' => true, 'count' => $count]);
    }

    if ($a === 'suggest') {                                // public: private suggestion box
        need_post();
        $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
        if (trim((string)($in['website'] ?? '')) !== '' || ag_is_bot((string)($_SERVER['HTTP_USER_AGENT'] ?? ''))) out(['ok' => true]);   // bots: accept and drop
        $text = clip($in['text'] ?? '', 600);
        if ((function_exists('mb_strlen') ? mb_strlen($text) : strlen($text)) < 2) out(['error' => 'text'], 400);
        $day = gmdate('Y-m-d'); $vid = visitor_id();
        $allowed = json_update(display_dir() . '/feedback-rate.json', function (&$d) use ($day, $vid) {
            if (($d['day'] ?? '') !== $day) $d = ['day' => $day, 'n' => []];
            $d['n'][$vid] = (int)($d['n'][$vid] ?? 0) + 1;
            return $d['n'][$vid] <= 5 && count($d['n']) <= 300;   // 5 per visitor and 300 senders per day
        });
        if (!$allowed) out(['error' => 'rate'], 429);
        $row = ['id' => bin2hex(random_bytes(6)), 't' => gmdate('c'), 'kind' => ($in['kind'] ?? '') === 'comment' ? 'comment' : 'menu',
                'text' => $text, 'name' => clip($in['name'] ?? '', 60), 'contact' => clip($in['contact'] ?? '', 100), 'lang' => clip($in['lang'] ?? '', 5)];
        json_update(display_dir() . '/feedback.json', function (&$d) use ($row) {
            if (!is_array($d['items'] ?? null)) $d['items'] = [];
            $d['items'][] = $row;
            if (count($d['items']) > 500) $d['items'] = array_slice($d['items'], -500);
        });
        out(['ok' => true]);
    }

    if ($a === 'feedback') {                               // admin: read suggestions and likes
        need_auth();
        $items = array_reverse(json_read(display_dir() . '/feedback.json')['items'] ?? []);
        $likes = json_read(display_dir() . '/likes.json')['counts'] ?? [];
        arsort($likes);
        out(['items' => $items, 'likes' => (object)$likes]);
    }
    if ($a === 'feedback_del') {
        need_post(); need_auth();
        $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
        $id = (string)($in['id'] ?? '');
        json_update(display_dir() . '/feedback.json', function (&$d) use ($id) {
            $d['items'] = array_values(array_filter($d['items'] ?? [], function ($r) use ($id) { return ($r['id'] ?? '') !== $id; }));
        });
        out(['ok' => true]);
    }

    if ($a === 'reviews') {                                // public: Google rating and reviews for the website
        $file = display_dir() . '/reviews.json';
        $c = json_read($file);
        if (empty($c['key'])) out(['on' => false]);
        $at = (int)($c['cache']['at'] ?? 0);
        if (time() - $at >= REVIEWS_TTL && time() - (int)($c['tried'] ?? 0) >= ($at ? min(REVIEWS_RETRY, REVIEWS_TTL) : REVIEWS_RETRY)) {
            try { reviews_refresh(); } catch (Throwable $e) {}
            $c = json_read($file);
        }
        $d = $c['cache']['data'] ?? null;
        if (!is_array($d) || time() - (int)($c['cache']['at'] ?? 0) > 86400) out(['on' => false]);
        out(['on' => true, 'rating' => $d['rating'], 'count' => $d['count'], 'url' => $d['url'],
             'reviews' => reviews_pick($d, (int)($c['minStars'] ?? 4))]);
    }
    if ($a === 'reviews_cfg') {                            // admin: API key and the lowest star rating to show
        need_auth();
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
            $key = preg_replace('/[^A-Za-z0-9_\-]/', '', (string)($in['key'] ?? ''));
            $min = max(1, min(5, (int)($in['minStars'] ?? 4)));
            $off = !empty($in['off']);
            json_update(display_dir() . '/reviews.json', function (&$d) use ($key, $min, $off) {
                if ($off) { $d = ['minStars' => $min]; return; }
                if ($key !== '') { $d['key'] = $key; unset($d['placeId']); }
                $d['minStars'] = $min;
            });
            if (!$off && $key !== '') { try { reviews_refresh(); } catch (Throwable $e) {} }
        }
        out(reviews_status());
    }
    if ($a === 'me') { start_session(); out(['authed' => !empty($_SESSION['ok'])]); }

    if ($a === 'login') {
        need_post(); start_session();
        $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
        if (password_verify((string)($in['password'] ?? ''), display_hash())) {
            session_regenerate_id(true); $_SESSION['ok'] = 1; out(['authed' => true]);
        }
        sleep(1); out(['error' => 'password'], 403);
    }
    if ($a === 'logout') { need_post(); start_session(); $_SESSION = []; session_destroy(); out(['authed' => false]); }

    // Store screens (board, TVs) may change which video categories play without the admin login: the screen is
    // registered once with the admin password and keeps a signed token; that token can change nothing else.
    if ($a === 'device_register') {
        need_post();
        $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
        if (password_verify((string)($in['password'] ?? ''), display_hash())) {
            $id = bin2hex(random_bytes(8));
            out(['token' => $id . '.' . hash_hmac('sha256', $id, device_secret())]);
        }
        sleep(1); out(['error' => 'password'], 403);
    }
    if ($a === 'cats_set') {
        need_post();
        $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
        if (!device_token_ok((string)($in['token'] ?? ''))) out(['error' => 'auth'], 401);
        $pc = [];
        foreach (array_slice((array)($in['playCats'] ?? []), 0, 20) as $v) if (is_string($v) && preg_match('~^[\w-]{1,32}$~', $v) && !in_array($v, $pc, true)) $pc[] = $v;
        $f = display_dir() . '/state.json';
        $state = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
        if (!is_array($state) || !is_array($state['items'] ?? null)) out(['error' => 'no_state'], 409);
        if (!is_array($state['settings'] ?? null)) $state['settings'] = [];
        $state['settings']['playCats'] = $pc;
        $pk = (string)($in['playKey'] ?? '');                 // which time slot the manual choice belongs to ('' = follow the schedule)
        $state['settings']['playKey'] = preg_match('~^[\w@:-]{0,40}$~', $pk) ? $pk : '';
        $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (file_put_contents("$f.tmp", $json, LOCK_EX) === false || !rename("$f.tmp", $f)) out(['error' => 'write'], 500);
        clearstatcache();
        out(['ok' => true, 'playCats' => $pc, 'version' => (string)filemtime($f) . '-' . strlen($json)]);
    }

    if ($a === 'save') {
        need_post(); need_auth();
        $raw = (string)file_get_contents('php://input');
        if (strlen($raw) > DISPLAY_MAX_STATE_BYTES) out(['error' => 'too_large'], 413);
        $state = json_decode($raw, true);
        if (!is_array($state) || !isset($state['items']) || !is_array($state['items'])) out(['error' => 'bad_state'], 400);
        $f = display_dir() . '/state.json';
        // Refuse a save made from an out-of-date copy, so it cannot overwrite newer changes.
        clearstatcache();
        $cur = is_file($f) ? (string)filemtime($f) . '-' . filesize($f) : '0';
        if (isset($_GET['v']) && (string)$_GET['v'] !== $cur) out(['error' => 'stale'], 409);
        $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (file_put_contents("$f.tmp", $json, LOCK_EX) === false || !rename("$f.tmp", $f)) out(['error' => 'write'], 500);
        clearstatcache();
        out(['ok' => true, 'version' => (string)filemtime($f) . '-' . strlen($json)]);
    }

    if ($a === 'upload') {
        need_post(); need_auth();
        $up = $_FILES['file'] ?? null;
        if (!$up || ($up['error'] ?? 1) !== UPLOAD_ERR_OK) {
            $too = in_array($up['error'] ?? 0, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || !$up;
            out(['error' => $too ? 'too_large' : 'upload', 'limit' => ini_get('upload_max_filesize')], 400);
        }
        $ext = strtolower(pathinfo((string)$up['name'], PATHINFO_EXTENSION));
        if (!isset(DISPLAY_EXT[$ext])) out(['error' => 'type'], 400);
        $mime = (string)(new finfo(FILEINFO_MIME_TYPE))->file($up['tmp_name']);
        if (strpos($mime, 'image/') !== 0 && strpos($mime, 'video/') !== 0) out(['error' => 'type'], 400);
        $name = bin2hex(random_bytes(8)) . '.' . $ext;
        if (!move_uploaded_file($up['tmp_name'], display_dir() . '/media/' . $name)) out(['error' => 'write'], 500);
        out(['ok' => true, 'file' => $name, 'name' => (string)$up['name'], 'size' => (int)$up['size']]);
    }

    if ($a === 'delete') {
        need_post(); need_auth();
        $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
        $name = media_name((string)($in['file'] ?? ''));
        if ($name) @unlink(display_dir() . '/media/' . $name);
        out(['ok' => true]);
    }

    // ---------------- Daily photos ----------------
    if ($a === 'yt_titles') {                              // admin: titles of YouTube videos, so they can be sorted into categories
        need_post(); need_auth();
        $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
        $ids = array_values(array_unique(array_filter((array)($in['ids'] ?? []), function ($v) { return is_string($v) && preg_match('~^[\w-]{11}$~', $v); })));
        $file = display_dir() . '/yt-titles.json';
        $cache = json_read($file); $res = []; $asked = 0; $changed = false;
        foreach (array_slice($ids, 0, 40) as $id) {
            if (isset($cache[$id])) { $res[$id] = $cache[$id]; continue; }
            if ($asked >= 10) continue;                    // the rest comes with the next request
            $asked++;
            $url = 'https://www.youtube.com/oembed?format=json&url=' . rawurlencode('https://www.youtube.com/watch?v=' . $id);
            $raw = false;
            if (function_exists('curl_init')) {
                $ch = curl_init($url);
                curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3]);
                $raw = curl_exec($ch); curl_close($ch);
            } else {
                $raw = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => true]]));
            }
            $j = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($j) && !empty($j['title'])) {
                $cache[$id] = ['t' => clip($j['title'], 120), 'a' => clip($j['author_name'] ?? '', 60)];
                $res[$id] = $cache[$id]; $changed = true;
            } else { $res[$id] = ['t' => '', 'a' => '']; }   // private, removed or unreachable: not kept, asked again another day
        }
        if ($changed) @file_put_contents($file, json_encode($cache, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
        out(['titles' => $res]);
    }

    if ($a === 'tnt') {                                    // admin: The Neighbor TV share link -> its video file address
        need_post(); need_auth();
        $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
        $r = tnt_resolve(trim(clip($in['url'] ?? '', 300)));
        out($r, isset($r['src']) ? 200 : 422);
    }

    if ($a === 'photos') { out(['photos' => photos_list()]); }   // public: every photo (the admin list uses this)

    if ($a === 'photo_add') {                              // admin: one picture (already resized in the browser) + its small version
        need_post(); need_auth();
        $f = photo_fields($_POST);
        if (!$f) out(['error' => 'fields'], 400);
        $up = $_FILES['file'] ?? null;
        if (!$up || in_array($up['error'] ?? 0, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) out(['error' => 'too_large', 'limit' => ini_get('upload_max_filesize')], 400);
        $src = photo_store($up);
        if (!$src) out(['error' => 'type'], 400);
        $th = photo_store($_FILES['thumb'] ?? null) ?: $src;
        $row = ['id' => bin2hex(random_bytes(6))] + $f + ['src' => "up:$src", 'th' => "up:$th", 't' => time()];
        json_update(display_dir() . '/photos.json', function (&$d) use ($row) {
            if (!is_array($d['items'] ?? null)) $d['items'] = [];
            $d['items'][] = $row;
        });
        out(['ok' => true, 'photo' => $row]);
    }

    if ($a === 'photo_set') {                              // admin: change a photo's date, kind, size or caption
        need_post(); need_auth();
        $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
        $id = (string)($in['id'] ?? ''); $f = photo_fields($in);
        if ($id === '' || !$f) out(['error' => 'fields'], 400);
        $found = json_update(display_dir() . '/photos.json', function (&$d) use ($id, $f) {
            foreach (($d['items'] ?? []) as $i => $p) { if (($p['id'] ?? '') === $id) { $d['items'][$i] = $f + $p; return true; } }
            return false;
        });
        out($found ? ['ok' => true] : ['error' => 'missing'], $found ? 200 : 404);
    }

    if ($a === 'photo_del') {
        need_post(); need_auth();
        $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
        $id = (string)($in['id'] ?? '');
        $gone = json_update(display_dir() . '/photos.json', function (&$d) use ($id) {
            $gone = null;
            foreach (($d['items'] ?? []) as $i => $p) { if (($p['id'] ?? '') === $id) { $gone = $p; array_splice($d['items'], $i, 1); break; } }
            return $gone;
        });
        if ($gone) photo_unlink($gone);
        out(['ok' => true]);
    }

    // ---------------- Surveys and coupon campaigns ----------------
    // survey/surveys.json defines the surveys; coupon campaigns are created in the admin. Answers, campaigns and coupons live in the data dir.
    // A row's 's' is a survey id, or 'k:<id>' for a coupon issued by a campaign. Every coupon keeps the offer it was issued with ('c').
    if (strpos($a, 'survey_') === 0 || strpos($a, 'campaign_') === 0) {
        $defs = json_decode((string)@file_get_contents(__DIR__ . '/../survey/surveys.json'), true) ?: [];
        $file = display_dir() . '/survey.json';
        $today = date('Y-m-d');
        $store = json_read($file);
        if (empty($store['secret'])) {
            json_update($file, function (&$d) { if (empty($d['secret'])) $d['secret'] = bin2hex(random_bytes(16)); if (!is_array($d['rows'] ?? null)) $d['rows'] = []; });
            $store = json_read($file);
        }
        $camps = is_array($store['campaigns'] ?? null) ? $store['campaigns'] : [];
        $is_date = function ($v) { return is_string($v) && preg_match('/^(\d{4}-\d{2}-\d{2})?$/', $v); };
        $label = function (array $c) {
            $v = rtrim(rtrim(number_format((float)($c['value'] ?? 0), 2, '.', ''), '0'), '.');
            $x = ($c['kind'] ?? 'amount') === 'percent' ? "$v%" : "\$$v";
            return ['ko' => "$x 할인권", 'en' => "$x OFF coupon", 'es' => "Cupón de $x de descuento", 'zh' => "$x 优惠券"];
        };
        $offer_in = function (array $in) use ($is_date) {        // an offer as typed in the admin; null when it is not valid
            $kind = ($in['kind'] ?? '') === 'percent' ? 'percent' : 'amount'; $v = round((float)($in['value'] ?? 0), 2);
            if ($v <= 0 || $v > ($kind === 'percent' ? 100 : 1000) || !$is_date($in['expires'] ?? '')) return null;
            return ['kind' => $kind, 'value' => $v, 'expires' => (string)($in['expires'] ?? ''),
                    'terms' => ['ko' => clip($in['terms']['ko'] ?? '', 200), 'en' => clip($in['terms']['en'] ?? '', 200)]];
        };
        $survey_offer = function (string $id) use ($defs, $store) {   // what a survey issues now: the admin's setting, else the definition's
            $o = $store['cfg'][$id]['coupon'] ?? null;
            if (is_array($o)) return empty($o['on']) ? null : ['kind' => $o['kind'], 'value' => $o['value'], 'expires' => $o['expires'], 'terms' => $o['terms']];
            $b = $defs[$id]['coupon'] ?? null;
            return $b ? ['kind' => $b['kind'] ?? 'amount', 'value' => $b['value'] ?? 0, 'expires' => $b['expires'] ?? '', 'terms' => $b['terms'] ?? []] : null;
        };
        $merged = function (string $id) use ($defs, $store, $survey_offer, $label) {      // definition + admin overrides
            if (!isset($defs[$id])) return null;
            $d = $defs[$id]; $o = $store['cfg'][$id] ?? [];
            foreach (['on', 'start', 'end'] as $k) { if (array_key_exists($k, $o)) $d[$k] = $o[$k]; }
            $d['coupon'] = $survey_offer($id);
            if ($d['coupon']) $d['coupon']['label'] = $label($d['coupon']);
            return $d;
        };
        $issued = function (string $s) use ($store) { $n = 0; foreach (($store['rows'] ?? []) as $r) { if ($r['s'] === $s) $n++; } return $n; };
        $status = function (array $d, ?string $s = null) use ($today, $issued) {
            if (empty($d['on'])) return 'off';
            if (!empty($d['start']) && $today < $d['start']) return 'soon';
            if (!empty($d['end']) && $today > $d['end']) return 'ended';
            if ($s !== null && !empty($d['limit']) && $issued($s) >= (int)$d['limit']) return 'full';
            return 'open';
        };
        $daycode = function (string $id, string $day) use ($store) {
            return str_pad((string)(hexdec(substr(hash_hmac('sha256', "$id|$day", (string)$store['secret']), 0, 7)) % 10000), 4, '0', STR_PAD_LEFT);
        };
        $coupon_view = function (array $r) use ($defs, $today, $label) {
            $b = $defs[$r['s']]['coupon'] ?? [];                       // coupons issued before offers were recorded on the coupon
            $c = is_array($r['c'] ?? null) ? $r['c'] : ['kind' => $b['kind'] ?? 'amount', 'value' => $b['value'] ?? 0, 'expires' => $b['expires'] ?? '', 'terms' => $b['terms'] ?? []];
            $st = !empty($r['used']) ? 'used' : ((!empty($c['expires']) && $today > $c['expires']) ? 'expired' : 'valid');
            return ['code' => $r['coupon'], 'status' => $st, 'used' => $r['used'] ?? null, 'issued' => $r['day'], 'survey' => $r['s'],
                    'label' => $label($c), 'title' => $c['title'] ?? null, 'terms' => $c['terms'] ?: null, 'expires' => $c['expires'] ?: null];
        };
        $add_row = function (array &$row, ?array $offer, int $limit = 0, bool $once = true) use ($file) {   // store a row, issuing its coupon; 'ok', 'dup', 'full'
            return json_update($file, function (&$st) use (&$row, $offer, $limit, $once) {
                if (!is_array($st['rows'] ?? null)) $st['rows'] = [];
                $codes = []; $n = 0;
                foreach ($st['rows'] as $r) {
                    if ($r['s'] === $row['s']) { $n++; if ($once && $row['phone'] !== '' && ($r['phone'] ?? '') === $row['phone']) return 'dup'; }   // one per phone number
                    if (!empty($r['coupon'])) $codes[$r['coupon']] = 1;
                }
                if (($limit && $n >= $limit) || count($st['rows']) >= 20000) return 'full';
                if ($offer) {
                    $abc = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
                    do { $c = 'AG-'; for ($i = 0; $i < 6; $i++) $c .= $abc[random_int(0, strlen($abc) - 1)]; } while (isset($codes[$c]));
                    $row['coupon'] = $c; $row['c'] = $offer;
                }
                $st['rows'][] = $row; return 'ok';
            });
        };
        $notify = array_values(array_filter((array)($store['notify'] ?? []), 'is_string'));
        $send = 'survey_mail';
        $phone_of = function ($v) { $p = preg_replace('/\D/', '', (string)$v); return (strlen($p) === 11 && $p[0] === '1') ? substr($p, 1) : $p; };
        $in = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' ? (json_decode((string)file_get_contents('php://input'), true) ?: []) : [];

        if ($a === 'survey_info') {                        // public: one survey, one campaign, or the list of open surveys
            $kid = (string)($_GET['k'] ?? '');
            if ($kid !== '') {
                $k = $camps[$kid] ?? null;
                if (!$k || empty($k['public'])) out(['error' => 'unknown'], 404);
                out(['id' => $kid, 'status' => $status($k, "k:$kid"), 'campaign' => ['title' => $k['title'], 'code' => !empty($k['code']),
                     'label' => $label($k['offer']), 'terms' => $k['offer']['terms'], 'expires' => $k['offer']['expires']]]);
            }
            $id = (string)($_GET['s'] ?? '');
            if ($id === '') {
                $list = [];
                foreach ($defs as $k => $_) { $d = $merged($k); if ($status($d) === 'open') $list[] = ['id' => $k, 'title' => $d['title'] ?? null]; }
                out(['surveys' => $list]);
            }
            $d = $merged($id);
            if (!$d) out(['error' => 'unknown'], 404);
            out(['id' => $id, 'status' => $status($d), 'survey' => $d]);
        }

        if ($a === 'survey_submit') {                      // public: answer a survey, or claim a campaign coupon (k)
            need_post();
            $kid = (string)($in['k'] ?? ''); $id = (string)($in['s'] ?? '');
            $d = $kid !== '' ? ($camps[$kid] ?? null) : $merged($id);
            if (!$d || ($kid !== '' && empty($d['public']))) out(['error' => 'unknown'], 404);
            $key = $kid !== '' ? "k:$kid" : $id;
            if (trim((string)($in['website'] ?? '')) !== '' || ag_is_bot((string)($_SERVER['HTTP_USER_AGENT'] ?? ''))) out(['error' => 'closed'], 400);
            if ($status($d, $kid !== '' ? $key : null) !== 'open') out(['error' => 'closed', 'status' => $status($d, $kid !== '' ? $key : null)], 400);
            $vid = visitor_id();
            $ok = json_update(display_dir() . '/survey-rate.json', function (&$r) use ($today, $vid) {   // slows down code guessing
                if (($r['day'] ?? '') !== $today) $r = ['day' => $today, 'n' => []];
                $r['n'][$vid] = (int)($r['n'][$vid] ?? 0) + 1;
                return $r['n'][$vid] <= 12 && count($r['n']) <= 500;
            });
            if (!$ok) out(['error' => 'rate'], 429);
            if (!empty($d['code']) && !hash_equals($daycode($key, $today), preg_replace('/\D/', '', (string)($in['code'] ?? '')))) out(['error' => 'code'], 400);
            $ans = [];
            foreach (($d['questions'] ?? []) as $q) {
                $v = $in['a'][$q['id']] ?? null; $opts = array_column($q['options'] ?? [], 'v');
                if ($q['type'] === 'single') { $v = in_array($v, $opts, true) ? $v : null; }
                elseif ($q['type'] === 'multi') { $v = array_values(array_intersect($opts, is_array($v) ? $v : [])); if (!$v) $v = null; }
                else { $v = clip($v ?? '', 600); if ($v === '') $v = null; }
                if ($v === null && !empty($q['required'])) out(['error' => 'missing', 'q' => $q['id']], 400);
                if ($v !== null) $ans[$q['id']] = $v;
            }
            $name = clip($in['name'] ?? '', 60); $phone = $phone_of($in['phone'] ?? '');
            if (($kid !== '' || !empty($d['contact'])) && ($name === '' || strlen($phone) !== 10)) out(['error' => 'contact'], 400);
            $row = ['id' => bin2hex(random_bytes(6)), 's' => $key, 't' => date('c'), 'day' => $today, 'lang' => clip($in['lang'] ?? '', 5), 'a' => $ans,
                    'name' => $name, 'phone' => $phone, 'sms' => !empty($in['sms'])];
            $res = $add_row($row, $kid !== '' ? $d['offer'] + ['title' => $d['title']] : $survey_offer($id), $kid !== '' ? (int)($d['limit'] ?? 0) : 0);
            if ($res !== 'ok') out(['error' => $res === 'full' ? 'closed' : $res, 'status' => $res], $res === 'dup' ? 409 : 400);
            if ($kid === '' && $notify) {                  // tell the owner; the phone number stays in the admin only
                $lines = ['새 설문 응답: ' . ($d['title']['ko'] ?? $id), '시간: ' . date('Y-m-d H:i') . ' (' . ($row['lang'] ?: '-') . ')', ''];
                foreach (($d['questions'] ?? []) as $q) {
                    $v = $ans[$q['id']] ?? null; if ($v === null) continue;
                    $lab = []; foreach (($q['options'] ?? []) as $o) $lab[$o['v']] = $o['label']['ko'] ?? $o['v'];
                    $lines[] = ($q['label']['ko'] ?? $q['id']) . "\n  → " . (is_array($v) ? implode(', ', array_map(function ($x) use ($lab) { return $lab[$x] ?? $x; }, $v)) : ($lab[$v] ?? $v));
                }
                $lines[] = ''; if ($name !== '') $lines[] = '이름: ' . $name;
                if (isset($row['coupon'])) $lines[] = '발급 쿠폰: ' . $row['coupon'] . ' (' . $coupon_view($row)['label']['ko'] . ')';
                $lines[] = ''; $lines[] = '전체 응답과 전화번호: https://annangol.com/display/survey.html';
                $send($notify, '[아난골] 새 설문 응답' . (isset($ans['overall']) ? ' — 만족도 ' . $ans['overall'] . '/5' : ''), implode("\n", $lines));
            }
            out(['ok' => true, 'coupon' => isset($row['coupon']) ? $coupon_view($row) : null]);
        }

        if ($a === 'survey_coupon') {                      // public: show one coupon by its code
            $c = strtoupper(clip($_GET['c'] ?? '', 20));
            foreach (($store['rows'] ?? []) as $r) { if (($r['coupon'] ?? '') === $c && $c !== '') out(['coupon' => $coupon_view($r)]); }
            out(['error' => 'unknown'], 404);
        }

        need_auth();                                       // everything below is admin only
        if ($a === 'survey_admin') {
            $list = []; $klist = [];
            foreach ($defs as $k => $_) { $d = $merged($k); $list[] = ['id' => $k, 'status' => $status($d), 'today_code' => !empty($d['code']) ? $daycode($k, $today) : null, 'survey' => $d]; }
            foreach ($camps as $k => $c) { $klist[] = ['id' => $k, 'status' => $status($c, "k:$k"), 'today_code' => !empty($c['code']) ? $daycode("k:$k", $today) : null, 'label' => $label($c['offer']), 'campaign' => $c]; }
            $rows = array_reverse($store['rows'] ?? []);
            foreach ($rows as &$r) { if (!empty($r['coupon'])) $r['label'] = $coupon_view($r)['label']['ko']; }
            unset($r);
            out(['today' => $today, 'surveys' => $list, 'campaigns' => $klist, 'rows' => $rows, 'notify' => $notify,
                 'report' => (object)(json_read(display_dir() . '/survey-report.json')['on'] ?? [])]);
        }
        if ($a === 'survey_notify') {                      // who is emailed about new answers; test=true also sends a test mail
            need_post(); $list = [];
            foreach (preg_split('/[\s,;]+/', (string)($in['emails'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $e) {
                if (!filter_var($e, FILTER_VALIDATE_EMAIL) || strlen($e) > 120) out(['error' => 'email', 'bad' => clip($e, 120)], 400);
                $list[] = strtolower($e);
            }
            $list = array_values(array_unique($list));
            if (count($list) > 10) out(['error' => 'many'], 400);
            json_update($file, function (&$st) use ($list) { $st['notify'] = $list; });
            if (is_array($in['report'] ?? null)) {         // which scheduled reports are on; a newly switched-on one starts with the next period
                $on = $in['report'];
                json_update(display_dir() . '/survey-report.json', function (&$d) use ($on) {
                    $keys = ['daily' => date('Y-m-d'), 'weekly' => date('Y-m-d', strtotime('-' . ((int)date('N') - 1) . ' days')), 'monthly' => date('Y-m-01')];
                    foreach ($keys as $k => $key) { $new = !empty($on[$k]); if ($new && empty($d['on'][$k])) $d['sent'][$k] = $key; $d['on'][$k] = $new; }
                    $d['on']['code'] = !empty($on['code']);   // today's code: the first one goes out right away
                });
            }
            try { survey_reports_due(); } catch (Throwable $e) {}
            $sent = null;
            if (!empty($in['test'])) $sent = $send($list, '[아난골] 설문 알림 테스트', "설문 알림 이메일이 이 주소로 오도록 설정되었습니다.\n\n새 설문 응답이 들어올 때마다 이 주소로 알림이 옵니다.\n관리 화면: https://annangol.com/display/survey.html");
            out(['ok' => true, 'emails' => $list, 'sent' => $sent]);
        }
        if ($a === 'survey_report') {                      // preview a report for the current period so far, or send it now
            need_post(); $k = in_array($in['kind'] ?? '', ['daily', 'weekly', 'monthly'], true) ? $in['kind'] : 'daily';
            [$f1, $t1] = survey_period($k, true); $r = survey_report($k, $f1, $t1);
            if (!$r) out(['error' => 'none'], 400);
            out(['ok' => true, 'subject' => $r['subject'], 'body' => $r['body'], 'sent' => !empty($in['send']) ? survey_mail($notify, $r['subject'], $r['body']) : null]);
        }
        if ($a === 'survey_set') {                         // a survey's switch, period and coupon offer
            need_post(); $id = (string)($in['s'] ?? '');
            if (!isset($defs[$id])) out(['error' => 'unknown'], 404);
            $offer = null;
            if (is_array($in['coupon'] ?? null)) {
                if (empty($in['coupon']['on'])) $offer = ['on' => false];
                else { $offer = $offer_in($in['coupon']); if (!$offer) out(['error' => 'offer'], 400); $offer['on'] = true; }
            }
            json_update($file, function (&$st) use ($id, $in, $offer, $is_date) {
                if (array_key_exists('on', $in)) $st['cfg'][$id]['on'] = !empty($in['on']);
                foreach (['start', 'end'] as $k) { if (isset($in[$k]) && $is_date($in[$k])) $st['cfg'][$id][$k] = (string)$in[$k]; }
                if ($offer) $st['cfg'][$id]['coupon'] = $offer;
            });
            out(['ok' => true]);
        }
        if ($a === 'campaign_save') {                      // create (no id) or change a coupon campaign
            need_post(); $kid = (string)($in['id'] ?? '');
            if ($kid !== '' && !isset($camps[$kid])) out(['error' => 'unknown'], 404);
            $offer = $offer_in(is_array($in['offer'] ?? null) ? $in['offer'] : []);
            $title = ['ko' => clip($in['title']['ko'] ?? '', 80), 'en' => clip($in['title']['en'] ?? '', 80)];
            if (!$offer) out(['error' => 'offer'], 400);
            if ($title['ko'] === '' && $title['en'] === '') out(['error' => 'title'], 400);
            if (!$is_date($in['start'] ?? '') || !$is_date($in['end'] ?? '')) out(['error' => 'date'], 400);
            if ($kid === '') { if (count($camps) >= 200) out(['error' => 'full'], 400); $kid = 'c' . bin2hex(random_bytes(3)); }
            $c = ['title' => $title, 'on' => !empty($in['on']), 'start' => (string)($in['start'] ?? ''), 'end' => (string)($in['end'] ?? ''),
                  'public' => !empty($in['public']), 'code' => !empty($in['code']), 'limit' => max(0, min(100000, (int)($in['limit'] ?? 0))), 'offer' => $offer];
            json_update($file, function (&$st) use ($kid, $c) { $st['campaigns'][$kid] = $c; });
            out(['ok' => true, 'id' => $kid]);
        }
        if ($a === 'campaign_issue') {                     // staff hands a campaign coupon to one guest
            need_post(); $kid = (string)($in['id'] ?? ''); $k = $camps[$kid] ?? null;
            if (!$k) out(['error' => 'unknown'], 404);
            $name = clip($in['name'] ?? '', 60); $phone = $phone_of($in['phone'] ?? '');
            if ($phone !== '' && strlen($phone) !== 10) out(['error' => 'contact'], 400);
            $row = ['id' => bin2hex(random_bytes(6)), 's' => "k:$kid", 't' => date('c'), 'day' => $today, 'lang' => 'staff', 'a' => [], 'name' => $name, 'phone' => $phone, 'sms' => false];
            $res = $add_row($row, $k['offer'] + ['title' => $k['title']], 0, false);
            if ($res !== 'ok') out(['error' => $res], $res === 'dup' ? 409 : 400);
            out(['ok' => true, 'coupon' => $coupon_view($row)]);
        }
        if ($a === 'survey_redeem') {
            need_post(); $c = strtoupper(trim((string)($in['code'] ?? ''))); $undo = !empty($in['undo']);
            $res = json_update($file, function (&$st) use ($c, $undo) {
                foreach (array_keys($st['rows'] ?? []) as $i) {
                    if (($st['rows'][$i]['coupon'] ?? '') !== $c) continue;
                    if ($undo) { unset($st['rows'][$i]['used']); return $st['rows'][$i]; }
                    if (!empty($st['rows'][$i]['used'])) return ['already' => $st['rows'][$i]];
                    $st['rows'][$i]['used'] = date('c'); return $st['rows'][$i];
                }
                return null;
            });
            if (!$res) out(['error' => 'unknown'], 404);
            if (isset($res['already'])) out(['error' => 'used', 'coupon' => $coupon_view($res['already']), 'row' => $res['already']], 409);
            out(['ok' => true, 'coupon' => $coupon_view($res), 'row' => $res]);
        }
        if ($a === 'survey_del') {
            need_post(); $rid = (string)($in['id'] ?? '');
            json_update($file, function (&$st) use ($rid) { $st['rows'] = array_values(array_filter($st['rows'] ?? [], function ($r) use ($rid) { return ($r['id'] ?? '') !== $rid; })); });
            out(['ok' => true]);
        }
        if ($a === 'survey_csv') {
            $id = (string)($_GET['s'] ?? ''); $d = strpos($id, 'k:') === 0 ? ($camps[substr($id, 2)] ?? null) : $merged($id);
            if (!$d) out(['error' => 'unknown'], 404);
            header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="coupons-' . preg_replace('/[^a-z0-9]+/i', '-', $id) . '-' . $today . '.csv"'); header('Cache-Control: no-store');
            $fh = fopen('php://output', 'w'); fwrite($fh, "\xEF\xBB\xBF");
            $qs = $d['questions'] ?? [];
            $cell = function ($v) { $v = (string)$v; return preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v; };   // no spreadsheet formulas from guests
            fputcsv($fh, array_merge(['time', 'language'], array_column($qs, 'id'), ['name', 'phone', 'sms', 'coupon', 'offer', 'used']));
            foreach (($store['rows'] ?? []) as $r) {
                if ($r['s'] !== $id) continue;
                $line = [$r['t'], $r['lang'] ?? ''];
                foreach ($qs as $q) { $v = $r['a'][$q['id']] ?? ''; $line[] = $cell(is_array($v) ? implode(' | ', $v) : $v); }
                fputcsv($fh, array_merge($line, [$cell($r['name'] ?? ''), $r['phone'] ?? '', !empty($r['sms']) ? 'yes' : '', $r['coupon'] ?? '',
                        !empty($r['coupon']) ? $coupon_view($r)['label']['en'] : '', $r['used'] ?? '']));
            }
            exit;
        }
        out(['error' => 'unknown'], 404);
    }

    out(['error' => 'unknown'], 404);
} catch (Throwable $e) {
    out(['error' => 'server'], 500);
}
