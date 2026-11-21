<?php
// 링크 보드 API (PHP 7.4, 여러 사용자)
//   GET  api.php?a=state                 로그인 여부 {auth, user, admin}
//   POST api.php?a=signup {user, password, invite}
//   POST api.php?a=login  {user, password}
//   POST api.php?a=logout
//   POST api.php?a=password {old, new}
//   GET  api.php?a=load                  {rev, data}
//   POST api.php?a=save {rev, data}      -> {rev} | 409 {rev, data}
//   GET  api.php?a=title&url=...         페이지 제목
//   POST api.php?a=add {url, title}      임시 보관함에 바로 넣기 (크롬 확장·북마클릿) -> {ok, rev} | {dup: 카테고리}
//   POST api.php?a=hit {id, url, title, cat}  링크 클릭 기록
//   POST api.php?a=time {items: [{host, sec}]} 사이트별 머문 시간 (크롬 확장)
//   GET  api.php?a=stats                 통계
//   POST api.php?a=token {label}         크롬 확장 연결 코드 발급 -> {token}
//   GET  api.php?a=icon&u=<origin>       사이트 아이콘 (NAS가 받아 30일 저장)
//   관리자: GET a=admin, POST a=invite {invite}, a=deluser {user}, a=resetpw {user}
//
// 파일 (모두 직접 열면 빈 404)
//   config.php        쿠키 서명 키, 가입 코드  (make_config.py 로 만들거나, 없으면 자동 생성)
//   users.php         사용자 목록 (bcrypt 해시)
//   data/<아이디>.php  사용자별 보드 + data/backup/ 날짜별 백업
//   data/stats/<아이디>.php  클릭·머문 시간 통계
//   fails.php         로그인 실패 기록

declare(strict_types=1);

date_default_timezone_set('Asia/Seoul');

// 배포할 때마다 index.html 의 APP_VERSION 과 같이 올린다 (화면 메뉴에 둘 다 표시, 다르면 경고)
const APP_VERSION = '2.20.0';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');

const GUARD = "<?php http_response_code(404); exit; ?>\n";
const COOKIE = 'lb_auth';
const COOKIE_DAYS = 30;
const MAX_FAILS_IP = 8;
const MAX_FAILS_USER = 5;
const MAX_FAILS_ALL = 40;
const LOCK_MINUTES = 15;
const MAX_USERS = 50;
const MAX_DATA_BYTES = 2000000;

$DIR = __DIR__;
$CONFIG = $DIR . '/config.php';
$USERS = $DIR . '/users.php';
$FAILS = $DIR . '/fails.php';
$DATA_DIR = $DIR . '/data';

function out(int $code, array $obj): void
{
    http_response_code($code);
    echo json_encode($obj, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function read_private(string $file, $default)
{
    if (!is_file($file)) return $default;
    $raw = (string)file_get_contents($file);
    if (strpos($raw, GUARD) === 0) $raw = substr($raw, strlen(GUARD));
    $v = json_decode($raw, true);
    return $v === null ? $default : $v;
}

function write_private(string $file, $value): void
{
    $dir = dirname($file);
    if (!is_dir($dir) && !@mkdir($dir, 0770, true)) out(500, ['error' => '폴더를 만들 수 없어요. 웹 폴더의 쓰기 권한(http 사용자)을 확인하세요.']);
    $tmp = substr($file, 0, -4) . '.tmp.php'; // 쓰는 도중에도 .php라서 직접 열면 빈 404
    $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (file_put_contents($tmp, GUARD . $json, LOCK_EX) === false || !rename($tmp, $file)) {
        out(500, ['error' => '파일을 쓸 수 없어요. 웹 폴더의 쓰기 권한(http 사용자)을 확인하세요.']);
    }
}

// 파일 하나를 잠그고 읽고-고치고-쓰기
function with_lock(string $file, callable $fn)
{
    if (!is_dir(dirname($file))) @mkdir(dirname($file), 0770, true);
    $lock = @fopen($file . '.lock', 'c');
    if (!$lock) out(500, ['error' => '파일을 잠글 수 없어요. 쓰기 권한을 확인하세요.']);
    flock($lock, LOCK_EX);
    try {
        return $fn();
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function client_ip(): string
{
    return (string)($_SERVER['REMOTE_ADDR'] ?? '');
}

function is_private_ip(string $ip): bool
{
    if ($ip === '::1') return true;
    if (strpos($ip, '::ffff:') === 0) $ip = substr($ip, 7);
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $n = ip2long($ip);
        foreach ([['10.0.0.0', 8], ['172.16.0.0', 12], ['192.168.0.0', 16], ['127.0.0.0', 8], ['100.64.0.0', 10]] as [$net, $bits]) {
            $mask = -1 << (32 - $bits);
            if (($n & $mask) === (ip2long($net) & $mask)) return true;
        }
        return false;
    }
    $l = strtolower($ip);
    return strpos($l, 'fc') === 0 || strpos($l, 'fd') === 0 || strpos($l, 'fe80') === 0;
}

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

function cookie_path(): string
{
    $d = rtrim(str_replace('\\', '/', dirname((string)$_SERVER['SCRIPT_NAME'])), '/');
    return $d === '' ? '/' : $d . '/';
}

function sign(string $user, string $exp, string $hash, array $cfg): string
{
    return hash_hmac('sha256', $user . '.' . $exp, $cfg['secret'] . $hash);
}

function set_cookie(string $value, int $exp): void
{
    setcookie(COOKIE, $value, [
        'expires' => $exp,
        'path' => cookie_path(),
        'secure' => is_https(),
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
}

function issue_cookie(string $user, string $hash, array $cfg): void
{
    $exp = time() + COOKIE_DAYS * 86400;
    set_cookie($user . '.' . $exp . '.' . sign($user, (string)$exp, $hash, $cfg), $exp);
}

// 쿠키가 맞으면 아이디, 아니면 ''
function current_user(array $cfg, array $users): string
{
    $p = explode('.', (string)($_COOKIE[COOKIE] ?? ''));
    if (count($p) !== 3 || !preg_match('/^\d{1,12}$/', $p[1]) || (int)$p[1] < time()) return '';
    $u = $users[$p[0]] ?? null;
    if (!$u) return '';
    return hash_equals(sign($p[0], $p[1], $u['hash'], $cfg), $p[2]) ? $p[0] : '';
}

function body(): array
{
    $v = json_decode((string)file_get_contents('php://input'), true);
    return is_array($v) ? $v : [];
}

function valid_id(string $id): bool
{
    return (bool)preg_match('/^[a-z0-9][a-z0-9_-]{2,19}$/', $id);
}

function data_file(string $user): string
{
    return $GLOBALS['DATA_DIR'] . '/' . $user . '.php';
}

function stats_file(string $user): string
{
    return $GLOBALS['DATA_DIR'] . '/stats/' . $user . '.php'; // 아이디에 '-'가 들어갈 수 있어 보드 파일과 폴더를 나눈다
}

function empty_stats(): array
{
    return ['since' => date('Y-m-d'), 'total' => 0, 'links' => [], 'days' => [], 'hours' => array_fill(0, 24, 0), 'wdays' => array_fill(0, 7, 0), 'time' => [], 'timeDays' => []];
}

// 같은 주소 판단: 앞의 http(s)://www. 와 끝의 / # 을 떼고 소문자로
function url_key(string $u): string
{
    $u = strtolower(trim($u));
    $u = (string)preg_replace('~^https?://(www\.)?~', '', $u);
    return rtrim($u, '/#');
}

function str_cut(string $s, int $n): string
{
    return preg_match('/^.{0,' . $n . '}/su', $s, $m) ? $m[0] : substr($s, 0, $n);
}

// 오래된 날짜별 기록 정리 (최근 400일만)
function trim_days(array $days): array
{
    $cut = date('Y-m-d', time() - 400 * 86400);
    foreach ($days as $d => $v) if ($d < $cut) unset($days[$d]);
    return $days;
}

// ---------- 사이트 아이콘 ----------
function http_get(string $url, int $max): array
{
    $ctx = stream_context_create([
        'http' => ['timeout' => 4, 'follow_location' => 1, 'max_redirects' => 4, 'ignore_errors' => true,
            'header' => "User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/130 Safari/537.36\r\nAccept: */*\r\n"],
    ]);
    $body = @file_get_contents($url, false, $ctx, 0, $max);
    $status = 0;
    $type = '';
    // 리다이렉트를 거치면 헤더가 여러 묶음이다 → 마지막 상태줄·Content-Type을 쓴다
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('~^HTTP/\S+\s+(\d{3})~', $h, $m)) { $status = (int)$m[1]; $type = ''; }
        elseif (stripos($h, 'content-type:') === 0) $type = strtolower(trim(substr($h, 13)));
    }
    return ['status' => $status, 'type' => $type, 'body' => $body === false ? '' : $body];
}

// 내용 앞부분으로 이미지 종류 판별 (서버가 엉뚱한 Content-Type을 줄 때가 많다)
function image_type(string $b): string
{
    if (strncmp($b, "\x89PNG", 4) === 0) return 'image/png';
    if (strncmp($b, "\0\0\1\0", 4) === 0) return 'image/x-icon';
    if (strncmp($b, "GIF8", 4) === 0) return 'image/gif';
    if (strncmp($b, "\xFF\xD8\xFF", 3) === 0) return 'image/jpeg';
    if (strncmp($b, 'RIFF', 4) === 0 && substr($b, 8, 4) === 'WEBP') return 'image/webp';
    if (preg_match('~^\s*(<\?xml[^>]*>\s*)?(<!--.*?-->\s*)*<svg[\s>]~is', substr($b, 0, 2000))) return 'image/svg+xml';
    return '';
}

function fetch_image(string $url): ?array
{
    $r = http_get($url, 300000);
    if ($r['status'] !== 200 || strlen($r['body']) < 50) return null;
    $t = image_type($r['body']);
    return $t ? ['type' => $t, 'body' => $r['body']] : null;
}

function abs_url(string $href, string $base): string
{
    $href = html_entity_decode(trim($href), ENT_QUOTES, 'UTF-8');
    if (preg_match('~^https?://~i', $href)) return $href;
    if (strpos($href, '//') === 0) return parse_url($base, PHP_URL_SCHEME) . ':' . $href;
    $p = parse_url($base);
    $origin = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    if (strpos($href, '/') === 0) return $origin . $href;
    $path = preg_replace('~/[^/]*$~', '/', (string)($p['path'] ?? '/'));
    return $origin . $path . $href;
}

// HTML의 <link rel="...icon..." href="..."> 들을 [점수, href] 로. 큰 것(sizes·apple-touch-icon) 먼저.
// href 안에 SVG가 통째로 들어간 경우(data:image/svg+xml,<svg ...>)도 있어 따옴표를 존중해 읽는다
function icon_hrefs(string $html): array
{
    $out = [];
    if (!preg_match_all('~<link\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>~i', $html, $mm)) return $out;
    foreach ($mm[0] as $tag) {
        $attr = function (string $name) use ($tag): ?string {
            if (!preg_match('~\b' . $name . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>"\']+))~i', $tag, $m)) return null;
            return $m[1] !== '' ? $m[1] : (($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? ''));
        };
        $rel = strtolower((string)$attr('rel'));
        $href = $attr('href');
        if ($href === null || $href === '' || strpos($rel, 'icon') === false || strpos($rel, 'mask-icon') !== false) continue;
        $sizes = (string)$attr('sizes');
        $size = preg_match('~(\d+)~', $sizes, $sz) ? (int)$sz[1] : (strpos($rel, 'apple-touch') !== false ? 180 : 16);
        if (stripos($href, 'data:image/svg') === 0 || stripos($sizes, 'any') !== false) $size = 64; // SVG는 크기 무관
        // 너무 큰 것보다 32~96 근처를 좋아한다
        $score = $size >= 32 && $size <= 96 ? 300 - $size : ($size > 96 ? 200 - $size / 10 : $size);
        $out[] = [$score, $href];
    }
    usort($out, function ($x, $y) { return $y[0] <=> $x[0]; });
    return $out;
}

// data: 주소에 담긴 아이콘 (base64 또는 퍼센트 인코딩/날 것)
function data_icon(string $href): ?array
{
    if (!preg_match('~^data:([^,;]+)((?:;[^,]*)?),(.*)$~is', $href, $m)) return null;
    $body = stripos($m[2], 'base64') !== false ? (string)base64_decode($m[3]) : rawurldecode(html_entity_decode($m[3], ENT_QUOTES, 'UTF-8'));
    if (strlen($body) < 20 || strlen($body) > 300000) return null;
    $t = image_type($body);
    return $t ? ['type' => $t, 'body' => $body] : null;
}

function find_icon(string $origin): ?array
{
    // 1) 첫 페이지의 <link rel="icon" ...>
    $page = http_get($origin . '/', 200000);
    foreach (array_slice(icon_hrefs($page['body']), 0, 4) as $c) {
        $img = stripos($c[1], 'data:') === 0 ? data_icon($c[1]) : fetch_image(abs_url($c[1], $origin . '/'));
        if ($img) return $img;
    }
    // 2) /favicon.ico
    $img = fetch_image($origin . '/favicon.ico');
    if ($img) return $img;
    // 3) 구글 favicon 서비스 (없는 사이트는 404 + 기본 지구본 → 버린다)
    return fetch_image('https://www.google.com/s2/favicons?sz=64&domain=' . rawurlencode((string)parse_url($origin, PHP_URL_HOST)));
}

// 같은 웹 폴더(web/)에 있는 앱의 아이콘을 파일에서 읽는다. $seg = 'bookfinder' 같은 첫 폴더 ('' = web 최상위)
function local_icon(string $seg): ?array
{
    $root = realpath(dirname(__DIR__));
    if ($root === false) return null;
    $dir = realpath($root . ($seg !== '' ? '/' . $seg : ''));
    if ($dir === false || strpos($dir, $root) !== 0 || !is_dir($dir)) return null;
    $read = function (string $rel) use ($dir, $root): ?array {
        $rel = (string)preg_replace('~[?#].*$~', '', $rel);
        // '/bookfinder/icon.png' 처럼 /로 시작하면 웹 최상위 기준, 아니면 앱 폴더 기준
        $f = realpath(strpos($rel, '/') === 0 ? $root . $rel : $dir . '/' . $rel);
        if ($f === false || strpos($f, $root) !== 0 || !is_file($f) || filesize($f) > 300000) return null;
        $b = (string)file_get_contents($f);
        $t = image_type($b);
        return $t ? ['type' => $t, 'body' => $b] : null;
    };
    // 1) index 파일의 <link rel="icon" href="상대경로 또는 data:">
    foreach (['index.html', 'index.htm', 'index.php'] as $ix) {
        if (!is_file($dir . '/' . $ix)) continue;
        $html = (string)file_get_contents($dir . '/' . $ix, false, null, 0, 300000);
        foreach (icon_hrefs($html) as $c) {
            if (stripos($c[1], 'data:') === 0) $img = data_icon($c[1]);
            elseif (preg_match('~^(https?:)?//~i', $c[1])) $img = fetch_image(strpos($c[1], '//') === 0 ? 'https:' . $c[1] : $c[1]);
            else $img = $read($c[1]);
            if ($img) return $img;
        }
        break;
    }
    // 2) 흔한 이름
    foreach (['favicon.ico', 'favicon.png', 'favicon.svg', 'icon.png', 'icon.svg', 'apple-touch-icon.png'] as $n) {
        $img = $read($n);
        if ($img) return $img;
    }
    return null;
}

function icon_out(?array $icon): void
{
    header_remove('Content-Type');
    header('Content-Security-Policy: default-src \'none\'; style-src \'unsafe-inline\'; sandbox');
    if (!$icon) {
        http_response_code(404);
        header('Cache-Control: private, max-age=86400');
        exit;
    }
    header('Content-Type: ' . $icon['type']);
    header('Cache-Control: private, max-age=2592000'); // 30일. 바뀌면 화면이 주소에 &v= 를 붙여 새로 받는다
    echo $icon['body'];
    exit;
}

function load_users(): array
{
    $u = read_private($GLOBALS['USERS'], ['users' => []]);
    return is_array($u['users'] ?? null) ? $u['users'] : [];
}

// ---------- 무차별 대입 방지 ----------
function fails_check(string $user): void
{
    $f = read_private($GLOBALS['FAILS'], []);
    $win = time() - LOCK_MINUTES * 60;
    $cnt = function (string $k) use ($f, $win) {
        return count(array_filter($f[$k] ?? [], function ($t) use ($win) { return $t > $win; }));
    };
    if ($cnt('ip:' . client_ip()) >= MAX_FAILS_IP || ($user !== '' && $cnt('user:' . $user) >= MAX_FAILS_USER) || $cnt('all') >= MAX_FAILS_ALL) {
        out(429, ['error' => '실패가 많아 ' . LOCK_MINUTES . '분 동안 잠겼어요. 잠시 뒤에 다시 해주세요.']);
    }
}

function fails_add(string $user): void
{
    with_lock($GLOBALS['FAILS'], function () use ($user) {
        $f = read_private($GLOBALS['FAILS'], []);
        $win = time() - LOCK_MINUTES * 60;
        foreach ($f as $k => $ts) {
            $f[$k] = array_values(array_filter($ts, function ($t) use ($win) { return $t > $win; }));
            if (!$f[$k]) unset($f[$k]);
        }
        $now = time();
        $f['ip:' . client_ip()][] = $now;
        $f['all'][] = $now;
        if ($user !== '') $f['user:' . $user][] = $now;
        write_private($GLOBALS['FAILS'], $f);
    });
    usleep(400000);
}

function fails_clear(string $user): void
{
    with_lock($GLOBALS['FAILS'], function () use ($user) {
        $f = read_private($GLOBALS['FAILS'], []);
        unset($f['ip:' . client_ip()], $f['user:' . $user]);
        write_private($GLOBALS['FAILS'], $f);
    });
}

function new_board(string $title): array
{
    return ['title' => $title, 'columns' => 5, 'categories' => [
        ['id' => 'inbox', 'name' => 'Inbox', 'col' => 0, 'collapsed' => false, 'links' => []],
    ]];
}

// ---------- 설정 ----------
$cfg = is_file($CONFIG) ? (include $CONFIG) : null;
if (!is_array($cfg) || empty($cfg['secret'])) {
    // 처음 실행: 서명 키와 임시 가입 코드를 만든다. 가입 코드는 첫 가입(관리자) 뒤 메뉴에서 바꾼다.
    $cfg = ['secret' => bin2hex(random_bytes(32)), 'invite' => ''];
    $php = "<?php\n// 링크 보드 설정 (자동 생성)\nreturn " . var_export($cfg, true) . ";\n";
    if (@file_put_contents($CONFIG, $php, LOCK_EX) === false) {
        out(500, ['error' => 'config.php를 만들 수 없어요. 웹 폴더의 쓰기 권한(http 사용자)을 확인하세요.']);
    }
}

function save_config(array $cfg): void
{
    $php = "<?php\n// 링크 보드 설정\nreturn " . var_export($cfg, true) . ";\n";
    if (file_put_contents($GLOBALS['CONFIG'], $php, LOCK_EX) === false) out(500, ['error' => 'config.php를 쓸 수 없어요.']);
}

$a = (string)($_GET['a'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// 다른 사이트에서 보낸 요청을 막는다 (같은 사이트의 fetch만 이 헤더를 붙인다)
if ($method === 'POST' && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'links') out(400, ['error' => 'bad request']);

$users = load_users();
$me = current_user($cfg, $users);
// 공통 패스키 로그인(/auth/): 주인 → 관리자 계정, 다른 사람 → 패스키 사용자 이름과 같은 아이디
@include_once dirname(__DIR__) . '/auth/lib.php';
$pkUser = function_exists('wl_user') ? wl_user() : null;
if ($me === '' && $pkUser) {
    if ($pkUser['owner']) { foreach ($users as $uid => $u) if (!empty($u['admin'])) { $me = (string)$uid; break; } }
    elseif (isset($users[strtolower($pkUser['name'])])) $me = strtolower($pkUser['name']);
}

// 크롬 확장: 쿠키 대신 연결 코드(X-LB-Token: <아이디>.<무작위>)로. 상태 확인·카테고리 목록·저장·시간 기록만 허용
$viaToken = false;
$tok = (string)($_SERVER['HTTP_X_LB_TOKEN'] ?? '');
if ($me === '' && $tok !== '') {
    $tp = explode('.', $tok, 2);
    $tu = count($tp) === 2 ? $tp[0] : '';
    if ($tu !== '' && isset($users[$tu])) {
        fails_check($tu);
        $h = hash('sha256', $tok);
        foreach ($users[$tu]['tokens'] ?? [] as $t) {
            if (hash_equals((string)($t['hash'] ?? ''), $h)) { $me = $tu; $viaToken = true; break; }
        }
    }
    if (!$viaToken) { fails_add($tu); out(401, ['error' => '연결 코드가 맞지 않아요. 보드 메뉴에서 새로 발급하세요.']); }
    if (!in_array($a, ['state', 'cats', 'add', 'time'], true)) out(403, ['error' => '연결 코드로는 할 수 없는 작업이에요.']);
}
$isAdmin = $me !== '' && !$viaToken && !empty($users[$me]['admin']);
$httpsOk = is_https() || is_private_ip(client_ip());

if ($a === 'state') {
    out(200, [
        'auth' => $me !== '', 'user' => $me, 'admin' => $isAdmin,
        'firstUser' => !$users, 'httpsOk' => $httpsOk, 'version' => APP_VERSION,
        'passkey' => function_exists('wl_user'),
    ]);
}

if ($a === 'signup' && $method === 'POST') {
    if (!$httpsOk) out(403, ['error' => 'HTTPS 주소(https://)로 접속해 주세요.']);
    $b = body();
    $id = strtolower(trim((string)($b['user'] ?? '')));
    $pw = (string)($b['password'] ?? '');
    $first = !$users;
    fails_check('');
    if (!valid_id($id)) out(400, ['error' => '아이디는 영문 소문자·숫자·-·_ 3~20자로 해주세요.']);
    if (strlen($pw) < 8) out(400, ['error' => '비밀번호는 8자 이상으로 해주세요.']);
    if ($first) {
        // 첫 계정(관리자)은 집 와이파이에서, 또는 config.php에 정해 둔 가입 코드로
        $okFirst = is_private_ip(client_ip()) || ((string)($cfg['invite'] ?? '') !== '' && hash_equals((string)$cfg['invite'], (string)($b['invite'] ?? '')));
        if (!$okFirst) { fails_add(''); out(403, ['error' => '첫 계정은 집 와이파이에서 만들거나, config.php의 가입 코드를 입력해야 해요.']); }
    } else {
        if ((string)($cfg['invite'] ?? '') === '' || !hash_equals((string)$cfg['invite'], (string)($b['invite'] ?? ''))) {
            fails_add('');
            out(403, ['error' => '가입 코드가 맞지 않아요.']);
        }
    }
    $hash = with_lock($USERS, function () use ($id, $pw, $first) {
        $users = load_users();
        if (isset($users[$id])) out(409, ['error' => '이미 있는 아이디예요.']);
        if (count($users) >= MAX_USERS) out(403, ['error' => '더 이상 가입할 수 없어요.']);
        $hash = password_hash($pw, PASSWORD_BCRYPT, ['cost' => 11]);
        $users[$id] = ['hash' => $hash, 'admin' => !$users, 'created' => date('Y-m-d H:i')];
        write_private($GLOBALS['USERS'], ['users' => $users]);
        return $hash;
    });
    if (!is_file(data_file($id))) write_private(data_file($id), ['rev' => 1, 'data' => new_board($first ? 'JR Board' : $id . '의 보드')]);
    if ($first && (string)($cfg['invite'] ?? '') === '') {
        $cfg['invite'] = substr(bin2hex(random_bytes(4)), 0, 8);
        save_config($cfg);
    }
    issue_cookie($id, $hash, $cfg);
    out(200, ['ok' => true]);
}

if ($a === 'login' && $method === 'POST') {
    if (!$httpsOk) out(403, ['error' => 'HTTPS 주소(https://)로 접속해 주세요.']);
    $b = body();
    $id = strtolower(trim((string)($b['user'] ?? '')));
    fails_check($id);
    $u = $users[$id] ?? null;
    // 없는 아이디도 같은 시간이 걸리게 한다
    $ok = password_verify((string)($b['password'] ?? ''), $u ? $u['hash'] : password_hash(random_bytes(8), PASSWORD_BCRYPT, ['cost' => 11]));
    if (!$u || !$ok) { fails_add($id); out(401, ['error' => '아이디나 비밀번호가 틀렸어요.']); }
    // 관리자(주인) 계정은 공통 로그인에서 비밀번호를 꺼 두면 패스키로만
    if (!empty($u['admin']) && function_exists('wl_password_allowed') && !wl_password_allowed()) out(403, ['error' => '이 계정은 패스키로 들어와 주세요.']);
    fails_clear($id);
    issue_cookie($id, $u['hash'], $cfg);
    out(200, ['ok' => true]);
}

if ($a === 'logout' && $method === 'POST') {
    set_cookie('', 1);
    if (function_exists('wl_logout')) wl_logout();   // 패스키 로그인도 이 기기에서 함께 끝냄
    out(200, ['ok' => true]);
}

if ($me === '') out(401, ['error' => 'login']);

// 크롬 확장 연결 코드 발급 (사용자당 최근 5개 유지, 코드는 이때 한 번만 보여 준다)
if ($a === 'token' && $method === 'POST') {
    $label = str_cut(trim((string)(body()['label'] ?? '')), 30);
    $token = $me . '.' . bin2hex(random_bytes(20));
    with_lock($USERS, function () use ($me, $token, $label) {
        $users = load_users();
        $list = $users[$me]['tokens'] ?? [];
        $list[] = ['hash' => hash('sha256', $token), 'label' => $label !== '' ? $label : '크롬 확장', 'created' => date('Y-m-d H:i')];
        $users[$me]['tokens'] = array_slice($list, -5);
        write_private($GLOBALS['USERS'], ['users' => $users]);
    });
    out(200, ['token' => $token]);
}

if ($a === 'password' && $method === 'POST') {
    $b = body();
    fails_check($me);
    if (!password_verify((string)($b['old'] ?? ''), $users[$me]['hash'])) { fails_add($me); out(403, ['error' => '지금 비밀번호가 틀렸어요.']); }
    $new = (string)($b['new'] ?? '');
    if (strlen($new) < 8) out(400, ['error' => '새 비밀번호는 8자 이상으로 해주세요.']);
    $hash = with_lock($USERS, function () use ($me, $new) {
        $users = load_users();
        $users[$me]['hash'] = password_hash($new, PASSWORD_BCRYPT, ['cost' => 11]);
        unset($users[$me]['temp']);
        write_private($GLOBALS['USERS'], ['users' => $users]);
        return $users[$me]['hash'];
    });
    issue_cookie($me, $hash, $cfg); // 다른 기기의 로그인은 풀린다
    out(200, ['ok' => true]);
}

if ($a === 'load') {
    $d = read_private(data_file($me), null);
    if (!$d) $d = ['rev' => 0, 'data' => new_board($me . '의 보드')];
    // updated: 보드가 마지막으로 바뀐 시각 (2.5.0 전에 저장된 파일은 파일 수정 시각으로)
    if (empty($d['updated']) && is_file(data_file($me))) $d['updated'] = date('c', (int)filemtime(data_file($me)));
    $d['mustChange'] = !empty($users[$me]['temp']);
    out(200, $d);
}

if ($a === 'save' && $method === 'POST') {
    $raw = (string)file_get_contents('php://input');
    if (strlen($raw) > MAX_DATA_BYTES) out(413, ['error' => '보드가 너무 커요.']);
    $b = json_decode($raw, true);
    if (!isset($b['data']['categories']) || !is_array($b['data']['categories'])) out(400, ['error' => '형식이 잘못됐어요.']);
    $file = data_file($me);
    $rev = with_lock($file, function () use ($file, $b, $me) {
        $cur = read_private($file, ['rev' => 0, 'data' => null]);
        if ((int)($b['rev'] ?? -1) !== (int)$cur['rev']) out(409, $cur);
        // 날짜별로 하루 한 번 저장 직전 상태를 남긴다 (14일 보관)
        $bdir = $GLOBALS['DATA_DIR'] . '/backup';
        $bak = $bdir . '/' . $me . '-' . date('Ymd') . '.php';
        if (is_file($file) && !is_file($bak)) {
            if (!is_dir($bdir)) @mkdir($bdir, 0770, true);
            @copy($file, $bak);
            foreach (glob($bdir . '/' . $me . '-*.php') ?: [] as $old) {
                if (filemtime($old) < time() - 14 * 86400) @unlink($old);
            }
        }
        $new = ['rev' => (int)$cur['rev'] + 1, 'data' => $b['data'], 'updated' => date('c')];
        write_private($file, $new);
        return $new;
    });
    out(200, ['rev' => $rev['rev'], 'updated' => $rev['updated']]);
}

// 확장 팝업의 카테고리 목록 (화면처럼 열 → 위에서 아래 순서)
if ($a === 'cats') {
    $d = read_private(data_file($me), null);
    $cats = [];
    foreach (($d['data']['categories'] ?? []) as $i => $c) {
        $cats[] = ['id' => (string)($c['id'] ?? ''), 'name' => (string)($c['name'] ?? ''), 'col' => (int)($c['col'] ?? 0), 'i' => $i];
    }
    usort($cats, function ($x, $y) { return [$x['col'], $x['i']] <=> [$y['col'], $y['i']]; });
    out(200, ['cats' => array_map(function ($c) { return ['id' => $c['id'], 'name' => $c['name']]; }, $cats)]);
}

if ($a === 'add' && $method === 'POST') {
    $b = body();
    $url = trim((string)($b['url'] ?? ''));
    if (!preg_match('~^https?://\S+$~i', $url) || strlen($url) > 2000) out(400, ['error' => 'http(s) 주소만 저장할 수 있어요.']);
    $title = trim(str_cut((string)($b['title'] ?? ''), 200));
    if ($title === '') $title = (string)parse_url($url, PHP_URL_HOST);
    $cat = (string)($b['cat'] ?? ''); // 비어 있으면 임시 보관함, 아니면 그 카테고리 맨 위 (확장 팝업, 2.13.0)
    $file = data_file($me);
    $res = with_lock($file, function () use ($file, $url, $title, $me, $cat) {
        $cur = read_private($file, ['rev' => 0, 'data' => new_board($me . '의 보드')]);
        $d = $cur['data'];
        $k = url_key($url);
        if (!isset($d['tray']) || !is_array($d['tray'])) $d['tray'] = [];
        // 이미 있으면 넣지 않는다. '인박스'(임시 보관함, 이름이 Inbox/인박스인 카테고리)에 있으면 맨 위로 올린다
        $moveTop = function (array &$links, int $i) use (&$d, &$cur, $file): bool {
            if ($i === 0) return false;
            $l = $links[$i];
            array_splice($links, $i, 1);
            array_unshift($links, $l);
            $cur = ['rev' => (int)$cur['rev'] + 1, 'data' => $d, 'updated' => date('c')];
            write_private($file, $cur);
            return true;
        };
        foreach ($d['tray'] as $i => $l) {
            if (url_key((string)$l['url']) === $k) return ['dup' => '임시 보관함', 'moved' => $moveTop($d['tray'], (int)$i)];
        }
        foreach ($d['categories'] ?? [] as $ci => $c) {
            foreach ($c['links'] ?? [] as $i => $l) {
                if (url_key((string)$l['url']) !== $k) continue;
                $inbox = (bool)preg_match('/^(inbox|인박스)$/iu', trim((string)$c['name']));
                return ['dup' => (string)$c['name'], 'moved' => $inbox && $moveTop($d['categories'][$ci]['links'], (int)$i)];
            }
        }
        $where = null;
        if ($cat !== '') {
            foreach ($d['categories'] ?? [] as $ci => $c) {
                if ((string)($c['id'] ?? '') !== $cat) continue;
                if (!isset($d['categories'][$ci]['links']) || !is_array($d['categories'][$ci]['links'])) $d['categories'][$ci]['links'] = [];
                array_unshift($d['categories'][$ci]['links'], ['id' => 'l' . bin2hex(random_bytes(5)), 'title' => $title, 'url' => $url]);
                $where = (string)($c['name'] ?? '');
                break;
            }
            if ($where === null) out(404, ['error' => '카테고리를 찾을 수 없어요. 보드에서 지웠을 수 있어요.']);
        } else {
            array_unshift($d['tray'], ['id' => 't' . bin2hex(random_bytes(5)), 'title' => $title, 'url' => $url, 'added' => date('Y-m-d\TH:i')]);
        }
        $new = ['rev' => (int)$cur['rev'] + 1, 'data' => $d, 'updated' => date('c')];
        write_private($file, $new);
        return ['ok' => true, 'rev' => $new['rev'], 'title' => $title, 'cat' => (string)$where];
    });
    out(200, $res);
}

if ($a === 'hit' && $method === 'POST') {
    $b = body();
    $id = str_cut((string)($b['id'] ?? ''), 40);
    if ($id === '') out(400, ['error' => 'id']);
    $file = stats_file($me);
    with_lock($file, function () use ($file, $id, $b) {
        $s = read_private($file, empty_stats());
        $now = time();
        $l = $s['links'][$id] ?? ['n' => 0];
        $l['n'] = (int)$l['n'] + 1;
        $l['last'] = date('Y-m-d\TH:i', $now);
        $l['title'] = str_cut((string)($b['title'] ?? ''), 120);
        $l['url'] = str_cut((string)($b['url'] ?? ''), 500);
        $l['cat'] = str_cut((string)($b['cat'] ?? ''), 60);
        $s['links'][$id] = $l;
        $day = date('Y-m-d', $now);
        $s['days'][$day] = (int)($s['days'][$day] ?? 0) + 1;
        $s['days'] = trim_days($s['days']);
        $s['hours'][(int)date('G', $now)]++;
        $s['wdays'][(int)date('w', $now)]++;
        $s['total'] = (int)$s['total'] + 1;
        write_private($file, $s);
    });
    out(200, ['ok' => true]);
}

if ($a === 'time' && $method === 'POST') {
    $items = body()['items'] ?? [];
    if (!is_array($items) || count($items) > 200) out(400, ['error' => 'items']);
    $file = stats_file($me);
    with_lock($file, function () use ($file, $items) {
        $s = read_private($file, empty_stats());
        $day = date('Y-m-d');
        foreach ($items as $it) {
            $host = strtolower(str_cut((string)($it['host'] ?? ''), 100));
            $sec = (int)($it['sec'] ?? 0);
            if ($host === '' || !preg_match('/^[a-z0-9.-]+$/', $host) || $sec <= 0 || $sec > 86400) continue;
            $s['time'][$host] = (int)($s['time'][$host] ?? 0) + $sec;
            $s['timeDays'][$day] = (int)($s['timeDays'][$day] ?? 0) + $sec;
        }
        $s['timeDays'] = trim_days($s['timeDays'] ?? []);
        if (count($s['time']) > 2000) { arsort($s['time']); $s['time'] = array_slice($s['time'], 0, 1500, true); }
        write_private($file, $s);
    });
    out(200, ['ok' => true]);
}

if ($a === 'stats') {
    out(200, read_private(stats_file($me), empty_stats()));
}

// 사이트 아이콘: NAS가 사이트에서 직접 받아 data/icons/ 에 영구 저장 (못 찾은 사이트만 7일 뒤 다시 시도)
//   a=icon&u=<origin>            이미지 또는 404. 브라우저는 30일 캐시 → 평소 화면을 열 때는 요청이 거의 없다
//   a=icon&u=<origin>&refresh=1  링크를 클릭할 때 화면이 뒤에서 부름. 7일 넘게 묵었으면 다시 받아 {changed} 로 알려 줌
if ($a === 'icon') {
    $u = (string)($_GET['u'] ?? '');
    $refresh = isset($_GET['refresh']);
    $p = parse_url($u);
    $host = strtolower((string)($p['host'] ?? ''));
    $scheme = strtolower((string)($p['scheme'] ?? 'https'));
    $bad = !in_array($scheme, ['http', 'https'], true) || !preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $host);
    if ($bad) { if ($refresh) out(200, ['changed' => false]); icon_out(null); }
    // 같은 NAS에 올린 다른 앱(예: /bookfinder/)은 주소의 첫 폴더까지를 한 사이트로 보고 디스크에서 직접 읽는다
    $selfHost = strtolower(explode(':', (string)($_SERVER['HTTP_HOST'] ?? ''))[0]);
    $seg = '';
    if ($host === $selfHost && preg_match('~^/([A-Za-z0-9._-]+)~', (string)($p['path'] ?? ''), $sm) && $sm[1] !== '..') $seg = $sm[1];
    $dir = $DATA_DIR . '/icons';
    $base = $dir . '/' . md5($host . ($seg !== '' ? '/' . $seg : ''));
    $has = is_file($base . '.json');
    $age = $has ? time() - (int)filemtime($base . '.json') : PHP_INT_MAX;
    $meta = $has ? json_decode((string)file_get_contents($base . '.json'), true) : null;
    $found = $has && !empty($meta['type']) && is_file($base . '.bin');
    if ($refresh) {
        if ($age < 7 * 86400) out(200, ['changed' => false]);
    } elseif ($found || ($has && $age < 7 * 86400)) {
        icon_out($found ? ['type' => $meta['type'], 'body' => (string)file_get_contents($base . '.bin')] : null);
    }
    $old = $found ? md5_file($base . '.bin') : '';
    if ($host === $selfHost) {
        $icon = local_icon($seg);
    } else {
        // 내부망 주소로 돌려 보내는 요청은 막는다
        $ip = gethostbyname($host);
        if ($ip === $host || is_private_ip($ip)) { if ($refresh) out(200, ['changed' => false]); icon_out(null); }
        $origin = $scheme . '://' . $host . (isset($p['port']) ? ':' . (int)$p['port'] : '');
        $icon = find_icon($origin);
    }
    if (!is_dir($dir)) @mkdir($dir, 0770, true);
    if ($icon) {
        @file_put_contents($base . '.bin', $icon['body']);
    } elseif ($found) {
        // 사이트가 잠깐 안 될 때 멀쩡한 아이콘을 지우지 않는다
        $icon = ['type' => $meta['type'], 'body' => (string)file_get_contents($base . '.bin')];
    }
    @file_put_contents($base . '.json', json_encode(['host' => $host, 'type' => $icon['type'] ?? '', 'at' => date('c')]));
    if ($refresh) out(200, ['changed' => ($icon ? md5($icon['body']) : '') !== $old]);
    icon_out($icon);
}

if ($a === 'title') {
    $url = (string)($_GET['url'] ?? '');
    $title = '';
    if (preg_match('~^https?://~i', $url)) {
        $ctx = stream_context_create([
            'http' => ['timeout' => 4, 'follow_location' => 1, 'max_redirects' => 4, 'header' => "User-Agent: Mozilla/5.0\r\nAccept-Language: ko,en\r\n"],
        ]);
        $html = @file_get_contents($url, false, $ctx, 0, 131072);
        if ($html && preg_match('~<title[^>]*>(.*?)</title>~is', $html, $m)) {
            $raw = $m[1];
            // EUC-KR 페이지 대비 (mbstring 없이 iconv로)
            if (!preg_match('//u', $raw) && function_exists('iconv')) $raw = (string)@iconv('CP949', 'UTF-8//IGNORE', $raw);
            $title = trim((string)preg_replace('~\s+~u', ' ', html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            if (preg_match('/^.{0,200}/su', $title, $m2)) $title = $m2[0];
        }
    }
    out(200, ['title' => $title]);
}

// ---------- 관리자 ----------
if (in_array($a, ['admin', 'invite', 'deluser', 'resetpw'], true) && !$isAdmin) out(403, ['error' => '관리자만 할 수 있어요.']);

if ($a === 'admin') {
    $list = [];
    foreach ($users as $id => $u) {
        $d = read_private(data_file((string)$id), null);
        $n = 0;
        foreach (($d['data']['categories'] ?? []) as $c) $n += count($c['links'] ?? []);
        $list[] = ['user' => (string)$id, 'admin' => !empty($u['admin']), 'created' => $u['created'] ?? '', 'links' => $n];
    }
    out(200, ['invite' => (string)($cfg['invite'] ?? ''), 'users' => $list]);
}

if ($a === 'invite' && $method === 'POST') {
    $inv = trim((string)(body()['invite'] ?? ''));
    if (strlen($inv) < 4 || strlen($inv) > 40) out(400, ['error' => '가입 코드는 4~40자로 해주세요.']);
    $cfg['invite'] = $inv;
    save_config($cfg);
    out(200, ['ok' => true]);
}

if (($a === 'deluser' || $a === 'resetpw') && $method === 'POST') {
    $id = (string)(body()['user'] ?? '');
    if (!isset($users[$id])) out(404, ['error' => '없는 사용자예요.']);
    if ($id === $me) out(400, ['error' => '내 계정은 여기서 바꿀 수 없어요.']);
    if ($a === 'deluser') {
        with_lock($USERS, function () use ($id) {
            $users = load_users();
            unset($users[$id]);
            write_private($GLOBALS['USERS'], ['users' => $users]);
        });
        $f = data_file($id);
        if (!is_dir($GLOBALS['DATA_DIR'] . '/backup')) @mkdir($GLOBALS['DATA_DIR'] . '/backup', 0770, true);
        if (is_file($f)) @rename($f, $GLOBALS['DATA_DIR'] . '/backup/' . $id . '-deleted-' . date('YmdHis') . '.php');
        if (is_file(stats_file($id))) @rename(stats_file($id), $GLOBALS['DATA_DIR'] . '/backup/' . $id . '-stats-deleted-' . date('YmdHis') . '.php');
        out(200, ['ok' => true]);
    }
    $temp = substr(strtr(base64_encode(random_bytes(9)), '+/', 'xz'), 0, 10);
    with_lock($USERS, function () use ($id, $temp) {
        $users = load_users();
        $users[$id]['hash'] = password_hash($temp, PASSWORD_BCRYPT, ['cost' => 11]);
        $users[$id]['temp'] = true;
        write_private($GLOBALS['USERS'], ['users' => $users]);
    });
    out(200, ['temp' => $temp]);
}

out(404, ['error' => 'unknown']);
