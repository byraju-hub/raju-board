<?php
// raju-board 자동 시험. 내 컴퓨터와 GitHub Actions(.github/workflows/test.yml)에서 돌린다.
//   php tests/run.php            서버 시험
//   php tests/run.php --editor   글쓰기 화면을 크롬으로 여는 시험까지 (관리 화면을 먼저 빌드하고, 크롬이 있어야 한다)
// 하는 일: 시험용 DB(rbtest)를 새로 만들고, raju-auth(옆 폴더의 저장소, 또는 RAJU_AUTH_DIR)와 raju-board 를
// tests/env/www 의 /auth, /board 에 복사해 각 설치 화면으로 설치한 뒤, 입장권부터 권한·글·사진·첨부·휴지통까지 확인한다.
// DB 접속: 환경 변수 RB_TEST_DB_CNF 가 가리키는 파일(없으면 tests/env/db.cnf)의 [client] 값. 이 파일은 저장소에 올리지 않는다.
declare(strict_types=1);

$ROOT = dirname(__DIR__);
$ENV = __DIR__ . '/env';
$WWW = $ENV . '/www';
$PORT = 8096;
$BASE = "http://127.0.0.1:$PORT";
$DBNAME = 'rbtest';
$AUTH = getenv('RAJU_AUTH_DIR') ?: dirname($ROOT) . '/raju-auth';
require_once $ROOT . '/server/lib/icons.php'; // 아이콘 그림 비교용
putenv('RB_OFFLINE=1'); // 유튜브 제목을 받으러 나가지 않는다

// ---------- 준비 ----------
$cnfFile = getenv('RB_TEST_DB_CNF') ?: $ENV . '/db.cnf';
if (!is_file($cnfFile)) exit("DB 접속 파일이 없습니다: $cnfFile\n[client] 아래 host, port, user, password 를 적어 주세요. (시험용 DB rbtest 를 지우고 새로 만들 수 있는 계정)\n");
if (!is_file("$AUTH/server/client/raju-auth-client.php")) exit("raju-auth 저장소를 찾지 못했습니다: $AUTH (RAJU_AUTH_DIR 로 지정)\n");
$cnf = parse_ini_file($cnfFile, true, INI_SCANNER_RAW)['client'];
$db = ['host' => $cnf['host'] ?? '127.0.0.1', 'port' => (int)($cnf['port'] ?? 3306), 'user' => $cnf['user'], 'pass' => $cnf['password'] ?? '', 'name' => $DBNAME];
try {
    $admin = new PDO("mysql:host={$db['host']};port={$db['port']};charset=utf8mb4", $db['user'], $db['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) {
    exit("MariaDB({$db['host']}:{$db['port']})에 연결하지 못했습니다. DB 를 먼저 켜 주세요. (예: tools\\mariadb106\\start-db.cmd)\n" . $e->getMessage() . "\n");
}
$admin->exec("DROP DATABASE IF EXISTS `$DBNAME`");
$admin->exec("CREATE DATABASE `$DBNAME` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

function rrmdir(string $d): void
{
    if (!is_dir($d)) return;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($d);
}
function rcopy(string $from, string $to): void
{
    @mkdir($to, 0777, true);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $f) {
        $dest = $to . substr($f->getPathname(), strlen($from));
        $f->isDir() ? @mkdir($dest, 0777, true) : copy($f->getPathname(), $dest);
    }
}
rrmdir($WWW);
rcopy("$AUTH/server", "$WWW/auth");
rcopy("$ROOT/server", "$WWW/board");
@unlink("$WWW/board/data/config.php");

$log = $ENV . '/server.log';
// JIT 는 끈다: GitHub Actions 의 PHP 8.3 은 JIT 를 켜 두는데, 요청이 쌓이면 PHP 가 스스로 꺼진다(PHP 결함). 운영 서버도 보통 꺼져 있다
$srv = proc_open([PHP_BINARY, '-d', 'opcache.jit=disable', '-d', 'opcache.jit_buffer_size=0', '-d', 'opcache.revalidate_freq=0', '-d', 'upload_max_filesize=20M', '-d', 'post_max_size=24M', '-S', "127.0.0.1:$PORT", '-t', $WWW, $ENV . '/router.php'],
    [0 => ['pipe', 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $pipes, null, ['RB_OFFLINE' => '1'] + getenv());
register_shutdown_function(function () use ($srv) {
    proc_terminate($srv);
});
for ($i = 0; $i < 50; $i++) {
    if (@fsockopen('127.0.0.1', $PORT)) break;
    usleep(100000);
}

// ---------- 도우미 ----------
$pass = 0;
$fail = 0;
function ok(bool $cond, string $what, string $extra = ''): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  ✓ $what\n";
    } else {
        $fail++;
        echo "  ✗ $what" . ($extra !== '' ? "\n      " . mb_substr(preg_replace('/\s+/', ' ', strip_tags($extra)), 0, 400) : '') . "\n";
    }
}
function section(string $t): void
{
    echo "\n$t\n";
}

/** 브라우저 하나 (쿠키 보관). 넘겨주기(redirect)는 따라가지 않는다. */
final class Browser
{
    private string $jar;
    public string $csrf = '';
    public function __construct(public string $name)
    {
        $this->jar = tempnam(sys_get_temp_dir(), 'rbjar');
    }
    /** @return array{status: int, location: string, body: string, type: string} */
    public function req(string $method, string $url, array|string|null $post = null, array $headers = []): array
    {
        global $BASE;
        $ch = curl_init(str_starts_with($url, 'http') ? $url : $BASE . $url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        if ($post !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($post) && !array_filter($post, fn($v) => $v instanceof CURLFile) ? http_build_query($post) : $post);
        $res = (string)curl_exec($ch);
        $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $head = substr($res, 0, $hs);
        preg_match('/^Location:\s*(.+)$/mi', $head, $m);
        return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'location' => trim($m[1] ?? ''), 'head' => $head, 'body' => substr($res, $hs), 'type' => (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE)];
    }
    public function get(string $url): array
    {
        return $this->req('GET', $url);
    }
    /** 화면을 열어 양식의 csrf 를 붙여 보낸다 */
    public function submit(string $page, string $action, array $fields): array
    {
        $html = $this->get($page)['body'];
        preg_match('/name="csrf" value="([^"]+)"/', $html, $m);
        return $this->req('POST', $action, $fields + ['csrf' => $m[1] ?? '']);
    }
    public function follow(array $r): array
    {
        for ($i = 0; $i < 10 && $r['location'] !== '' && in_array($r['status'], [301, 302, 303], true); $i++) $r = $this->get($r['location']);
        return $r;
    }
    /** raju-auth 에 로그인 */
    public function login(string $id, string $pw): array
    {
        return $this->follow($this->submit('/auth/login', '/auth/login', ['act' => 'login', 'login_id' => $id, 'password' => $pw]));
    }
    /** 관리 API 에 들어간다: 401 이면 안내 주소를 따라 입장권을 거친 뒤 csrf 를 받아 둔다 */
    public function enterBoard(): array
    {
        $r = $this->get('/board/api/boards');
        if ($r['status'] === 401) {
            $this->follow($this->get(json_decode($r['body'], true)['error']['url']));
        }
        $me = json_decode($this->get('/board/api/me')['body'], true)['data'] ?? [];
        $this->csrf = (string)($me['csrf'] ?? '');
        return $me;
    }
    /** 관리 API 부르기. 돌려주는 값: [상태, 본문 JSON] */
    public function api(string $method, string $path, ?array $json = null): array
    {
        $h = ['X-CSRF-Token: ' . $this->csrf, 'Accept: application/json'];
        if ($json !== null) $h[] = 'Content-Type: application/json';
        $r = $this->req($method, '/board/api' . $path, $json === null ? null : json_encode($json, JSON_UNESCAPED_UNICODE), $h);
        return [$r['status'], json_decode($r['body'], true) ?: ['raw' => $r['body']]];
    }
    public function upload(int $postId, string $file, string $kind, string $name): array
    {
        $r = $this->req('POST', "/board/api/posts/$postId/files", ['file' => new CURLFile($file, '', $name), 'kind' => $kind], ['X-CSRF-Token: ' . $this->csrf]);
        return [$r['status'], json_decode($r['body'], true) ?: ['raw' => $r['body']]];
    }
}

function pdo(): PDO
{
    global $db;
    static $p = null;
    if ($p) return $p;
    $p = new PDO("mysql:host={$db['host']};port={$db['port']};dbname={$db['name']};charset=utf8mb4", $db['user'], $db['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $p->exec("SET time_zone = '+09:00'"); // 앱(server/lib/db.php)과 같게. 안 맞추면 UTC 서버(CI)에서 NOW() 로 되돌린 시각이 9시간 어긋남
    return $p;
}
function one(string $sql, array $a = []): mixed
{
    $st = pdo()->prepare($sql);
    $st->execute($a);
    return $st->fetchColumn();
}
function err(array $r): string
{
    return json_encode($r[1], JSON_UNESCAPED_UNICODE);
}

// ---------- 1. 설치 ----------
section('1. 설치');
$inst = new Browser('installer');
$r = $inst->get('/board/');
ok($r['status'] === 302 && str_contains($r['location'], 'install'), '설치 전에는 설치 화면으로 보냄', $r['location']);
$r = $inst->get('/board/install/');
ok(str_contains($r['body'], 'raju-board 설치') && str_contains($r['body'], 'GD 와 WebP') && str_contains($r['body'], '설치 열쇠'), '설치 화면과 환경 점검, 설치 열쇠 칸', $r['body']);
$KEY = trim((string)@file_get_contents("$WWW/board/data/install-key.txt"));
ok(strlen($KEY) >= 12 && !str_contains($r['body'], $KEY), '설치 열쇠는 data/install-key.txt 에만 있고 화면에는 나오지 않음');
$r = $inst->submit('/board/install/', '/board/install/', ['key' => 'wrong-key', 'host' => "{$db['host']}:{$db['port']}", 'name' => $DBNAME, 'user' => $db['user'], 'pass' => $db['pass'],
    'auth_prefix' => 'au_', 'auth_url' => '/auth', 'attach_dir' => "$WWW/attach", 'attach_url' => '/attach', 'site_name' => '시험교회', 'samples' => '1']);
ok(str_contains($r['body'], '설치 열쇠가 맞지 않습니다') && !is_file("$WWW/board/data/config.php"), '열쇠가 틀리면 설치하지 않음', $r['body']);
$r = $inst->submit('/board/install/', '/board/install/', ['key' => $KEY, 'host' => "{$db['host']}:{$db['port']}", 'name' => $DBNAME, 'user' => $db['user'], 'pass' => $db['pass'],
    'auth_prefix' => 'au_', 'auth_url' => '/auth', 'attach_dir' => "$WWW/attach", 'attach_url' => '/attach', 'site_name' => '시험교회', 'samples' => '1']);
ok(str_contains($r['body'], 'raju-auth 를 찾지 못했습니다'), 'raju-auth 가 없으면 설치하지 않음', $r['body']);

// raju-auth 설치 (그 저장소의 설치 화면으로)
$ai = new Browser('auth-installer');
$ai->get('/auth/install/');
// raju-auth 새 버전은 설치 확인 코드(data/install-code.txt)를 묻는다. 예전 버전은 이 값을 무시한다.
$ai->submit('/auth/install/', '/auth/install/', ['act' => 'check', 'code' => trim((string)@file_get_contents("$WWW/auth/data/install-code.txt"))]);
$ai->submit('/auth/install/', '/auth/install/', ['act' => 'db', 'host' => "{$db['host']}:{$db['port']}", 'name' => $DBNAME, 'user' => $db['user'], 'pass' => $db['pass'], 'prefix' => 'au_']);
$r = $ai->submit('/auth/install/', '/auth/install/', ['act' => 'install', 'site' => '시험교회', 'aname' => '관리자', 'login' => 'admin', 'pw' => 'admin-pass-1', 'pw2' => 'admin-pass-1']);
ok(str_contains($r['body'], '설치가 끝났습니다'), 'raju-auth 설치', $r['body']);

$r = $inst->submit('/board/install/', '/board/install/', ['key' => $KEY, 'host' => "{$db['host']}:{$db['port']}", 'name' => $DBNAME, 'user' => $db['user'], 'pass' => $db['pass'],
    'auth_prefix' => 'au_', 'auth_url' => '/auth', 'attach_dir' => "$WWW/board/files", 'attach_url' => '/attach', 'site_name' => '시험교회', 'samples' => '1']);
ok(str_contains($r['body'], 'board 폴더 밖'), '파일 저장 폴더가 board 안이면 거절', $r['body']);
$r = $inst->submit('/board/install/', '/board/install/', ['key' => $KEY, 'host' => "{$db['host']}:{$db['port']}", 'name' => $DBNAME, 'user' => $db['user'], 'pass' => $db['pass'],
    'auth_prefix' => 'au_', 'auth_url' => '/auth', 'attach_dir' => "$WWW/attach", 'attach_url' => '/attach', 'site_name' => '시험교회', 'samples' => '1']);
ok(str_contains($r['body'], '설치를 마쳤습니다'), 'raju-board 설치', $r['body']);
ok(is_file("$WWW/board/data/config.php") && !is_file("$WWW/board/data/install-key.txt"), 'data/config.php 생기고 설치 열쇠 파일은 지워짐');
$app = pdo()->query("SELECT * FROM au_apps WHERE code = 'board'")->fetch();
ok($app && $app['signup_mode'] === 'open' && (int)$app['required_level'] === 1 && $app['callback_path'] === '/board/api/auth/callback', 'raju-auth 에 게시판으로 등록 (가입 즉시 사용, 수준 1)', json_encode($app));
ok((int)one('SELECT COUNT(*) FROM rb_boards') === 4, '기본 게시판 네 개');
ok(is_file("$WWW/attach/.htaccess") && is_file("$WWW/attach/prv/.htaccess") && str_contains((string)file_get_contents("$WWW/attach/prv/.htaccess"), 'Require all denied'), 'attach/ 와 보호 파일');
$r = $inst->get('/board/install/');
ok(str_contains($r['body'], '관리자 확인이 필요합니다') && !str_contains($r['body'], '설치되어 있습니다'), '설치 뒤 갱신 화면은 로그인한 관리자에게만 (손님에게는 로그인 안내)', $r['body']);
ok($inst->get('/board/data/config.php')['status'] === 403 && $inst->get('/board/lib/db.php')['status'] === 403, '서버용 폴더는 열리지 않음 (시험 라우터 기준)');

// ---------- 2. 로그인과 관리자 ----------
section('2. 로그인');
$A = new Browser('admin');
$r = $A->get('/board/api/boards');
$j = json_decode($r['body'], true);
ok($r['status'] === 401 && $j['error']['code'] === 'login' && str_starts_with($j['error']['url'], '/auth/login?app=board'), '세션이 없으면 401 과 raju-auth 로그인 주소', $r['body']);
$A->login('admin', 'admin-pass-1');
$me = $A->enterBoard();
$r = $A->get('/board/install/');
ok(str_contains($r['body'], '설치되어 있습니다') && str_contains($r['body'], '최신') && str_contains($r['body'], 'raju-board'), '관리자가 열면 "설치되어 있습니다", 구조 최신', $r['body']);
ok(($me['me']['is_admin'] ?? false) === true && $A->csrf !== '', '최고관리자는 게시판 관리자로 들어옴', json_encode($me, JSON_UNESCAPED_UNICODE));
ok(($me['site_url'] ?? '') === '/' && ($me['board_url'] ?? '') === '/board/', '관리 화면의 [사이트 보기]는 사이트 첫 화면(/), 게시판 주소는 따로', json_encode([$me['site_url'] ?? null, $me['board_url'] ?? null]));
ok((int)one('SELECT COUNT(*) FROM rb_users') === 1, '들어온 사람 목록(rb_users)에 기록');
$r = $A->req('POST', '/board/api/boards', json_encode(['slug' => 'x', 'name' => 'x']), ['Content-Type: application/json']);
ok($r['status'] === 403 && str_contains($r['body'], 'csrf'), 'CSRF 없는 변경 요청은 거절', $r['body']);
[$s, $j] = $A->api('POST', '/boards', ['slug' => 'Bad Slug', 'name' => '잘못']);
ok($s === 422, '게시판 주소 검사', err([$s, $j]));
[$s, $j] = $A->api('POST', '/boards', ['slug' => 'admin', 'name' => '예약']);
ok($s === 422, '예약된 주소는 거절');
[$s, $j] = $A->api('POST', '/boards', ['slug' => 'members', 'name' => '교인 소식', 'kind' => 'normal', 'read_level' => 'member']);
ok($s === 200 && $j['data']['read_level'] === 'member', '교인 전용 게시판 만들기', err([$s, $j]));
$memberBoard = $j['data']['id'];
[$s, $j] = $A->api('POST', '/boards', ['slug' => 'staff', 'name' => '교역자실', 'kind' => 'gallery', 'read_level' => 'private']);
ok($s === 200, '비공개 갤러리 만들기', err([$s, $j]));
$privBoard = $j['data']['id'];
$notice = (int)one("SELECT id FROM rb_boards WHERE slug = 'notice'");
$gallery = (int)one("SELECT id FROM rb_boards WHERE slug = 'gallery'");
$video = (int)one("SELECT id FROM rb_boards WHERE slug = 'video'");
$filesBoard = (int)one("SELECT id FROM rb_boards WHERE slug = 'files'");

// 다른 사람들: 가입 (게시판은 가입 즉시 사용)
$W = new Browser('writer');
$W->submit('/auth/signup', '/auth/signup', ['agree' => '1', 'login_id' => 'writer1', 'name' => '김작성', 'password' => 'writer-pass-1', 'password2' => 'writer-pass-1', 'email' => '']);
$V = new Browser('visitor');
$V->submit('/auth/signup', '/auth/signup', ['agree' => '1', 'login_id' => 'visitor1', 'name' => '이방문', 'password' => 'visitor-pass-1', 'password2' => 'visitor-pass-1', 'email' => '']);
pdo()->exec("UPDATE au_accounts SET member_status = 'verified', member_verified_at = NOW() WHERE login_id = 'writer1'");
$wme = $W->enterBoard();
ok($W->get('/board/install/')['status'] === 403, '관리자가 아닌 사람은 갱신 화면을 못 엶');
ok(($wme['me']['name'] ?? '') === '김작성' && $wme['me']['is_admin'] === false, '가입한 사람은 사용 허가 없이 게시판에 들어옴 (관리자 아님)', json_encode($wme, JSON_UNESCAPED_UNICODE));
$writerId = (int)$wme['me']['id'];
[$s, $j] = $W->api('POST', '/posts', ['board_id' => $notice]);
ok($s === 403, '역할이 없으면 글을 쓸 수 없음', err([$s, $j]));
[$s, $j] = $W->api('POST', '/boards', ['slug' => 'mine', 'name' => '내 게시판']);
ok($s === 403, '관리자가 아니면 게시판을 만들 수 없음');

[$s, $j] = $A->api('GET', '/users?q=' . rawurlencode('김'));
ok($s === 200 && count($j['data']) === 1 && $j['data'][0]['account_id'] === $writerId, '역할 줄 사람 찾기 (들어온 적 있는 사람)', err([$s, $j]));
[$s, $j] = $A->api('POST', "/boards/$notice/members", ['account_id' => $writerId, 'role' => 'writer']);
ok($s === 200 && $j['data'][0]['role'] === 'writer', '공지 게시판 작성자로 지정', err([$s, $j]));
[$s, $j] = $A->api('POST', "/boards/$gallery/members", ['account_id' => $writerId, 'role' => 'editor']);
[$s, $j] = $A->api('POST', "/boards/$filesBoard/members", ['account_id' => $writerId, 'role' => 'writer']);
[$s, $j] = $A->api('POST', "/boards/$notice/members", ['account_id' => 99999, 'role' => 'writer']);
ok($s === 422, '들어온 적 없는 계정은 지정할 수 없음 (초대 링크 안내)', err([$s, $j]));
[$s, $j] = $A->api('POST', "/boards/$privBoard/invite", ['role' => 'reader']);
ok($s === 200 && str_starts_with($j['data']['url'], '/auth/invite?t='), '비공개 게시판 열람자 초대 링크', err([$s, $j]));
$invite = $j['data']['url'];

// ---------- 3. 글쓰기 ----------
// 조용한 입장: raju-auth 에 로그인한 브라우저는 [로그인]을 누르지 않아도 게시판에 들어온다
$S = new Browser('silent');
$r = $S->get('/board/');
ok($r['status'] === 200 && str_contains($r['body'], '/board/login'), '로그인하지 않은 방문자는 그대로 보이고 [로그인]', (string)$r['status']);
$S->submit('/auth/signup', '/auth/signup', ['agree' => '1', 'login_id' => 'silent1', 'name' => '조용한', 'password' => 'silent-pass-1', 'password2' => 'silent-pass-1', 'email' => '']);
$r = $S->get('/board/');
ok($r['status'] === 302 && str_contains($r['location'], 'silent=1'), 'raju-auth 에 로그인한 브라우저는 화면 전에 조용한 입장으로', $r['status'] . ' ' . $r['location']);
$r = $S->follow($r);
ok($r['status'] === 200 && str_contains($r['body'], '조용한님'), '[로그인]을 누르지 않아도 들어옴', substr($r['body'], 0, 300));
ok($S->get('/board/')['status'] === 200, '들어온 뒤로는 다시 보내지 않음');
ok(!str_contains($r['body'], 'class="rb-me" href='), '역할이 없는 회원의 이름은 링크가 아님');
ok(str_contains($W->get('/board/notice')['body'], 'class="rb-me" href="/board/admin/"'), '작성자의 이름은 관리 화면 링크');
pdo()->exec("UPDATE au_sessions SET revoked_at = NOW() WHERE account_id = (SELECT id FROM au_accounts WHERE login_id = 'silent1')");
$r1 = $S->get('/board/');
$r2 = $S->get('/board/');
ok($r1['status'] === 200 && $r2['status'] === 200 && str_contains($r2['body'], '/board/login'), 'raju-auth 로그인이 끝나면 되풀이해 보내지 않고 [로그인]', $r1['status'] . ' ' . $r2['status']);

section('3. 글쓰기');
[$s, $j] = $W->api('GET', '/boards');
ok($s === 200 && count($j['data']) === 3, '작성자에게는 역할이 있는 게시판만 보임', err([$s, $j]));
[$s, $j] = $W->api('POST', '/posts', ['board_id' => $notice]);
ok($s === 200 && $j['data']['status'] === 'draft', '새 글은 임시 저장 글로 시작', err([$s, $j]));
$p1 = $j['data']['id'];
[$s, $j] = $W->api('PUT', "/posts/$p1", ['title' => '성탄 예배 안내', 'body' => '<p style="color:red;text-align:center" onclick="alert(1)">12월 24일 <strong>저녁 7시</strong></p><script>alert(1)</script><a href="javascript:alert(1)">링크</a><img src="x" onerror="alert(1)"><iframe src="https://evil.example/x"></iframe><iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe>']);
$body = $j['data']['body'] ?? '';
ok($s === 200 && $j['data']['state'] === 'draft', '임시 저장', err([$s, $j]));
ok(!str_contains($body, 'script') && !str_contains($body, 'onclick') && !str_contains($body, 'javascript:') && !str_contains($body, 'onerror') && !str_contains($body, 'evil.example'),
    '본문 정리: 스크립트·이벤트·javascript:·외부 iframe 제거', $body);
ok(str_contains($body, 'text-align: center') && !str_contains($body, 'color') && str_contains($body, '<strong>저녁 7시</strong>') && str_contains($body, 'youtube-nocookie.com/embed/dQw4w9WgXcQ'),
    '본문 정리: 허용한 것은 남김 (가운데 정렬, 굵게, 유튜브는 nocookie 로)', $body);
$anon = new Browser('anon');
ok($anon->get("/board/notice/$p1")['status'] === 404, '임시 저장 글은 방문자에게 보이지 않음');
ok(str_contains($W->get("/board/notice/$p1")['body'], '임시 저장된 글입니다'), '작성자는 미리보기로 봄');
[$s, $j] = $W->api('PUT', "/posts/$p1", ['pinned' => true]);
ok($s === 422, '작성자는 상단 고정을 할 수 없음', err([$s, $j]));
[$s, $j] = $W->api('PUT', "/posts/$p1", ['status' => 'published']);
ok($s === 200 && $j['data']['state'] === 'published' && $j['data']['published_at'] !== null, '게시하면 게시 시각이 정해짐', err([$s, $j]));
$r = $anon->get("/board/notice/$p1");
ok($r['status'] === 200 && str_contains($r['body'], '성탄 예배 안내') && str_contains($r['body'], 'og:title'), '방문자가 글을 봄 (미리보기 og 태그)', $r['body']);
ok(!str_contains($anon->get("/board/notice")['body'], 'name="csrf"'), '로그인하지 않은 방문자에게는 로그아웃 양식이 없음');
$anon->get("/board/notice/$p1");
ok((int)one('SELECT views FROM rb_posts WHERE id = ?', [$p1]) >= 1, '조회수');

// 예약 게시
[$s, $j] = $W->api('POST', '/posts', ['board_id' => $notice, 'title' => '새해 예배', 'body' => '<p>1월 1일</p>', 'status' => 'published', 'published_at' => date('Y-m-d H:i', strtotime('+2 days'))]);
ok($s === 200 && $j['data']['state'] === 'scheduled', '예약 게시', err([$s, $j]));
$p2 = $j['data']['id'];
ok(!str_contains($anon->get('/board/notice')['body'], '새해 예배') && $anon->get("/board/notice/$p2")['status'] === 404, '예약 글은 시각 전에는 보이지 않음');
pdo()->exec("UPDATE rb_posts SET published_at = NOW() - INTERVAL 1 MINUTE WHERE id = $p2");
ok(str_contains($anon->get('/board/notice')['body'], '새해 예배'), '시각이 지나면 예약 작업 없이 보임');

// 다른 작성자의 글은 고칠 수 없음, 관리자는 고정 가능
[$s, $j] = $A->api('POST', '/posts', ['board_id' => $notice, 'title' => '관리자 공지', 'body' => '<p>필독</p>', 'status' => 'published', 'pinned' => true]);
ok($s === 200 && $j['data']['pinned'] === true, '관리자는 상단 고정 글을 씀', err([$s, $j]));
$p3 = $j['data']['id'];
[$s, $j] = $W->api('PUT', "/posts/$p3", ['title' => '바꿈']);
ok($s === 403, '작성자는 남의 글을 고칠 수 없음', err([$s, $j]));
$html = $anon->get('/board/notice')['body'];
ok(preg_match('/class="pinned".*관리자 공지/s', $html) === 1 && strpos($html, '관리자 공지') < strpos($html, '성탄 예배 안내'), '상단 고정 글이 목록 맨 위', $html);
[$s, $j] = $A->api('GET', '/posts?status=scheduled');
ok($s === 200 && $j['data']['total'] === 0, '관리 목록: 예약 글 상태 거르기');

// ---------- 4. 사진 ----------
section('4. 사진');
$img = sys_get_temp_dir() . '/rb-test.jpg';
$im = imagecreatetruecolor(3000, 2000);
imagefill($im, 0, 0, imagecolorallocate($im, 40, 120, 90));
imagejpeg($im, $img, 90);
imagedestroy($im);
[$s, $j] = $W->api('POST', '/posts', ['board_id' => $gallery, 'title' => '성탄 사진', 'status' => 'published']);
$g1 = $j['data']['id'];
[$s, $j] = $W->upload($g1, $img, 'image', '성탄 1.jpg');
ok($s === 200 && $j['data']['width'] === 1920 && $j['data']['height'] === 1280 && str_ends_with($j['data']['name'], '.webp'), '사진을 WebP 보기용 1920px 로 줄임', err([$s, $j]));
$f1 = $j['data'];
ok(str_starts_with($f1['url'], '/attach/pub/') && str_starts_with($f1['thumb'], '/attach/pub/'), '공개 게시판 사진은 attach/pub 에서 바로 열림');
$r = $anon->get($f1['thumb']);
[$tw] = getimagesizefromstring($r['body']) ?: [0];
ok($r['status'] === 200 && $tw === 480, '목록용 사진 480px', (string)$r['status']);
$files = glob("$WWW/attach/pub/*/*/*") ?: [];
ok(count($files) === 2 && !array_filter($files, fn($f) => str_ends_with($f, '.jpg')), '원본은 남기지 않음 (WebP 두 장만)', implode(', ', $files));
[$s, $j] = $W->upload($g1, $img, 'image', '성탄 2.jpg');
$f2 = $j['data'];
[$s, $j] = $W->api('PUT', "/posts/$g1/files/order", ['ids' => [$f2['id'], $f1['id']]]);
ok($s === 200 && $j['data'][0]['id'] === $f2['id'], '사진 순서 바꾸기', err([$s, $j]));
[$s, $j] = $W->api('PUT', "/posts/$g1", ['cover_file_id' => $f2['id'], 'status' => 'published']);
ok($s === 200 && $j['data']['cover_file_id'] === $f2['id'], '대표 사진 고르고 게시', err([$s, $j]));
$fake = sys_get_temp_dir() . '/rb-fake.jpg';
file_put_contents($fake, '<?php echo "hi";');
[$s, $j] = $W->upload($g1, $fake, 'image', 'evil.jpg');
ok($s === 422, '사진이 아닌 파일은 사진으로 올릴 수 없음', err([$s, $j]));
ok(str_contains($anon->get('/board/gallery')['body'], $f2['thumb']), '갤러리 목록에 대표 사진');
$r = $anon->get($f2['inline']);
ok($f2['inline'] === '/board/file/' . $f2['id'] && $r['status'] === 302 && $r['location'] === $f2['url'], '본문용 주소(file/{번호})는 공개 사진이면 attach 주소로 넘김', $r['status'] . ' ' . $r['location']);
[$s, $j] = $W->api('PUT', "/posts/$g1", ['body' => '<p>사진</p><img src="' . $f2['inline'] . '" alt="">']);
ok($s === 200 && str_contains($j['data']['body'], 'src="' . $f2['inline'] . '"'), '본문에 넣은 사진 주소는 정리 뒤에도 남음', err([$s, $j]));
ok(str_contains($anon->get("/board/gallery/$g1")['body'], 'src="' . $f2['url'] . '"'), '글 보기에서는 본문의 공개 사진을 바로 열리는 주소로 바꿔 보냄 (사진마다 PHP 를 거치지 않음)');
// 임시 저장 글의 사진은 prv (주소를 알아도 열리지 않음), 게시하면 pub, 휴지통으로 옮기면 다시 prv
[$s, $j] = $W->api('POST', '/posts', ['board_id' => $gallery, 'title' => '게시 전 사진']);
$dg = $j['data']['id'];
[$s, $j] = $W->upload($dg, $img, 'image', '게시 전.jpg');
$df = $j['data'];
ok(str_starts_with($df['url'], '/board/file/') && $anon->get($df['url'])['status'] !== 200, '공개 게시판이라도 임시 저장 글의 사진은 바로 열리지 않음 (prv)', $df['url']);
$W->api('PUT', "/posts/$dg", ['status' => 'published']);
ok(one('SELECT area FROM rb_files WHERE id = ?', [$df['id']]) === 'pub' && $anon->get($df['inline'])['status'] === 302, '게시하면 pub 으로 옮겨 바로 열림');
$pubPath = "$WWW/attach/pub/" . one('SELECT path FROM rb_files WHERE id = ?', [$df['id']]);
$W->api('DELETE', "/posts/$dg");
ok(one('SELECT area FROM rb_files WHERE id = ?', [$df['id']]) === 'prv' && !is_file($pubPath), '휴지통으로 옮기면 다시 prv (예전 주소로 열리지 않음)');
$W->api('POST', "/posts/$dg/restore");
ok(one('SELECT area FROM rb_files WHERE id = ?', [$df['id']]) === 'pub', '되살리면 지우기 전 상태(게시)로 돌아가 다시 pub');
$W->api('DELETE', "/posts/$dg");

// 비공개 갤러리: prv 에 저장, file/{번호} 로 권한 확인
[$s, $j] = $A->api('POST', '/posts', ['board_id' => $privBoard, 'title' => '교역자 수련회']);
$g2 = $j['data']['id'];
[$s, $j] = $A->upload($g2, $img, 'image', '수련회.jpg');
$pf = $j['data'];
[$s, $j] = $A->api('PUT', "/posts/$g2", ['status' => 'published']);
ok(str_starts_with($pf['url'], '/board/file/'), '비공개 게시판 사진은 file/{번호} 주소', $pf['url']);
$r = $anon->get($pf['url']);
ok($r['status'] === 303 && str_contains($r['location'], '/board/login'), '로그인 안 한 방문자는 비공개 사진을 못 봄', $r['status'] . ' ' . $r['location']);
ok($A->get($pf['url'])['status'] === 200 && str_contains($A->get($pf['url'])['type'], 'image/webp'), '관리자는 비공개 사진을 봄');
$V->login('visitor1', 'visitor-pass-1');
$V->follow($V->get('/board/login?r=/board/staff'));
ok($V->get('/board/staff')['status'] === 403 && $V->get($pf['url'])['status'] === 403, '역할이 없는 회원도 비공개 게시판·사진을 못 봄');
$r = $V->follow($V->submit($invite, $invite, ['act' => 'accept']));
$V->follow($V->get('/board/login?r=/board/staff'));
ok(one('SELECT role FROM rb_board_members WHERE board_id = ? AND account_id = (SELECT id FROM au_accounts WHERE login_id = ?)', [$privBoard, 'visitor1']) === 'reader',
    '초대 링크를 수락하면 다음 입장 때 열람자 역할이 적용됨', $r['body']);
ok(one("SELECT member_status FROM au_accounts WHERE login_id = 'visitor1'") === 'verified', '초대 수락은 교인 확인도 함께 함 (raju-auth 규칙)');
ok($V->get('/board/staff')['status'] === 200 && $V->get($pf['url'])['status'] === 200, '열람자는 비공개 게시판과 사진을 봄');

// 공개 → 비공개로 바꾸면 사진을 prv 로 옮김
[$s, $j] = $A->api('PUT', "/boards/$gallery", ['read_level' => 'login']);
$moved = pdo()->query("SELECT DISTINCT area FROM rb_files WHERE board_id = $gallery")->fetchAll(PDO::FETCH_COLUMN);
ok($s === 200 && $moved === ['prv'] && !glob("$WWW/attach/pub/*/*/*"), '공개 게시판을 로그인 전용으로 바꾸면 사진이 prv 로 옮겨짐', err([$s, $j]) . json_encode($moved));
ok($anon->get('/board/gallery')['status'] === 401, '로그인 전용 게시판은 방문자에게 로그인 안내');
[$s, $j] = $A->api('PUT', "/boards/$gallery", ['read_level' => 'public']);
ok((int)one("SELECT COUNT(*) FROM rb_files WHERE board_id = $gallery AND area = 'pub'") === 2, '다시 공개로 바꾸면 pub 으로');

// 게시판 아이콘: 정한 아이콘이 설명 앞에 보이고, 목록에 없는 이름은 버리고, 비우면 종류 기본
[$s, $j] = $A->api('PUT', "/boards/$notice", ['description' => '교회 소식을 알려 드립니다', 'options' => ['icon' => 'megaphone']]);
ok($s === 200 && ($j['data']['options']['icon'] ?? '') === 'megaphone', '게시판 아이콘 저장', err([$s, $j]));
$page = $anon->get('/board/notice')['body'];
ok(str_contains($page, 'rb-desc-ico') && str_contains($page, RajuBoard\RB_ICONS['megaphone']), '설명 앞에 정한 아이콘이 보임');
[$s, $j] = $A->api('PUT', "/boards/$notice", ['options' => ['icon' => 'no-such-icon']]);
ok($s === 200 && !isset($j['data']['options']['icon']), '없는 아이콘 이름은 버림', err([$s, $j]));
$page = $anon->get('/board/notice')['body'];
ok(str_contains($page, 'rb-desc-ico') && str_contains($page, RajuBoard\RB_ICONS['file-text']), '아이콘을 비우면 종류 기본(글) 아이콘');

// ---------- 5. 교인 전용, 영상, 자료실 ----------
section('5. 게시판 종류와 읽기 권한');
[$s, $j] = $A->api('POST', '/posts', ['board_id' => $memberBoard, 'title' => '구역 모임', 'body' => '<p>교인만</p>', 'status' => 'published']);
$m1 = $j['data']['id'];
ok($anon->get('/board/members')['status'] === 401, '교인 전용: 방문자는 로그인 안내');
$G = new Browser('guest');
$G->submit('/auth/signup', '/auth/signup', ['agree' => '1', 'login_id' => 'guest1', 'name' => '박손님', 'password' => 'guest-pass-1', 'password2' => 'guest-pass-1', 'email' => '']);
$G->follow($G->get('/board/login?r=/board/members'));
ok($G->get('/board/members')['status'] === 403 && str_contains($G->get('/board/members')['body'], '교인 확인'), '교인 전용: 교인 확인 전 회원은 못 봄 (안내 글)');
$W->follow($W->get('/board/login?r=/board/members'));
$W->enterBoard(); // 다시 들어오면 세션과 csrf 가 새로 생긴다
ok($W->get("/board/members/$m1")['status'] === 200, '교인 전용: 교인 확인 회원은 봄');

[$s, $j] = $A->api('POST', '/posts', ['board_id' => $video, 'title' => '주일 설교', 'status' => 'published']);
ok($s === 200 && $j['data']['video_id'] === null, '영상 게시판 글도 유튜브 주소 없이 올릴 수 있음', err([$s, $j]));
[$s, $j] = $A->api('POST', '/posts', ['board_id' => $video, 'title' => '주일 설교', 'video_url' => 'https://youtu.be/dQw4w9WgXcQ?si=abc', 'status' => 'published']);
ok($s === 200 && $j['data']['video_id'] === 'dQw4w9WgXcQ', '여러 모양의 유튜브 주소에서 영상 번호를 꺼냄', err([$s, $j]));
$r = $anon->get('/board/video/' . $j['data']['id']);
ok(str_contains($r['body'], 'youtube-nocookie.com/embed/dQw4w9WgXcQ') && str_contains($r['body'], 'i.ytimg.com/vi/dQw4w9WgXcQ'), '영상 글: nocookie 로 넣고 미리보기 썸네일');

[$s, $j] = $W->api('POST', '/posts', ['board_id' => $filesBoard, 'title' => '주보 양식']);
$d1 = $j['data']['id'];
$doc = sys_get_temp_dir() . '/rb-doc.pdf';
file_put_contents($doc, "%PDF-1.4\n%test\n");
[$s, $j] = $W->upload($d1, $doc, 'file', '12월 주보 양식.pdf');
ok($s === 200 && str_starts_with($j['data']['url'], '/board/file/'), '자료실 첨부는 file/{번호} 로 내려받음', err([$s, $j]));
$att = $j['data'];
[$s, $j] = $W->upload($d1, $fake, 'file', 'shell.php');
ok($s === 422, '.php 는 올릴 수 없음', err([$s, $j]));
[$s, $j] = $W->upload($d1, $fake, 'file', 'page.html');
ok($s === 422, '.html 은 올릴 수 없음');
$W->api('PUT', "/posts/$d1", ['status' => 'published']);
$r = $anon->get($att['url']);
ok($r['status'] === 200 && str_contains($r['body'], '%PDF') && (int)one('SELECT downloads FROM rb_files WHERE id = ?', [$att['id']]) === 1, '방문자가 공개 자료실 파일을 내려받음 (횟수 기록)');
ok($anon->get('/attach/prv/' . one('SELECT path FROM rb_files WHERE id = ?', [$att['id']]))['status'] === 403, 'attach/prv 는 바로 열리지 않음');

// ---------- 6. 휴지통 ----------
section('6. 휴지통');
[$s, $j] = $W->api('DELETE', "/posts/$p1");
ok($s === 200 && $anon->get("/board/notice/$p1")['status'] === 404, '지운 글은 방문자에게 안 보임');
[$s, $j] = $W->api('GET', '/posts?status=trash');
ok($s === 200 && in_array($p1, array_column($j['data']['items'], 'id'), true), '휴지통 목록', err([$s, $j]));
[$s, $j] = $W->api('POST', "/posts/$p1/destroy");
ok($s === 403, '작성자는 완전히 지울 수 없음 (편집자 이상)');
[$s, $j] = $W->api('POST', "/posts/$p1/restore");
ok($s === 200 && $anon->get("/board/notice/$p1")['status'] === 200, '되살리기');
$W->api('DELETE', "/posts/$d1");
pdo()->exec("UPDATE rb_posts SET deleted_at = NOW() - INTERVAL 40 DAY WHERE id = $d1");
pdo()->exec("DELETE FROM rb_meta WHERE k = 'last_purge'");
$path = "$WWW/attach/prv/" . one('SELECT path FROM rb_files WHERE id = ?', [$att['id']]);
$A->api('GET', '/boards');
ok(!one('SELECT 1 FROM rb_posts WHERE id = ?', [$d1]) && !is_file($path), '휴지통 기한(30일)이 지난 글은 파일까지 지움 (관리 화면을 열 때)');

// ---------- 7. 사이트에서 쓰기 ----------
section('7. 사이트 화면에서 쓰기 (embed.php, 사이트 틀)');
// 사진 없는 새 글이 더 최근이어도 최근 사진은 개수를 채운다
$A->api('POST', '/posts', ['board_id' => $gallery, 'title' => '사진 없는 글 1', 'status' => 'published']);
$A->api('POST', '/posts', ['board_id' => $gallery, 'title' => '사진 없는 글 2', 'status' => 'published']);
file_put_contents("$WWW/site-latest.php", '<?php date_default_timezone_set("UTC"); require __DIR__ . "/board/embed.php"; function e($s) { return "site-e"; } header("Content-Type: application/json");
echo json_encode(["notice" => rb_latest("notice", 5), "photos" => rb_latest_photos("gallery", 4), "photos1" => rb_latest_photos("gallery", 1), "staff" => rb_latest("staff"), "boards" => rb_boards(), "tz" => date_default_timezone_get()], JSON_UNESCAPED_UNICODE);');
$r = $anon->get('/site-latest.php');
$j = json_decode($r['body'], true);
ok(is_array($j) && count($j['notice']) === 3 && count($j['photos']) === 1 && $j['staff'] === [], 'rb_latest: 공개 게시판의 게시 글만, 비공개는 빈 배열 (사이트의 e() 함수와 겹치지 않음)', $r['body']);
ok(is_array($j) && count($j['photos1']) === 1 && $j['photos1'][0]['thumb'] !== null, 'rb_latest_photos: 사진 없는 글이 더 최근이어도 사진 있는 글로 개수를 채움', $r['body']);
ok(is_array($j) && $j['tz'] === 'UTC', 'embed.php 는 사이트의 시간대 설정을 바꾸지 않음', $r['body']);
ok(is_array($j) && !in_array('staff', array_column($j['boards'], 'slug'), true), 'rb_boards: 공개 게시판만');
file_put_contents("$WWW/theme.php", '<html><head><title><?= htmlspecialchars($rb_title) ?></title><?= $rb_head ?></head><body data-mode="<?= $rb_mode ?>"><header>SITE-HEADER <?= $rb_auth ?></header><?= $rb_content ?></body></html>');
$cfgFile = "$WWW/board/data/config.php";
$cfg = require $cfgFile;
$cfg['layout'] = 'theme.php';
file_put_contents($cfgFile, '<?php return ' . var_export($cfg, true) . ';');
$r = $anon->get('/board/notice');
ok(str_contains($r['body'], 'SITE-HEADER') && str_contains($r['body'], '성탄 예배 안내') && str_contains($r['body'], '/board/login'), '사이트 틀 안에 게시판이 들어감', $r['body']);

// 포인트 색: 설정하면 화면 머리에 들어가고, 밝은 색은 글자용으로 어둡게 맞춘다
[$s, $j] = $A->api('PUT', '/settings', ['accent_color' => 'red']);
ok($s === 422, '포인트 색은 #rrggbb 만', err([$s, $j]));
[$s, $j] = $A->api('PUT', '/settings', ['accent_color' => '#f2c94c']);
$r = $anon->get('/board/notice');
ok($s === 200 && str_contains($r['body'], '--rb-accent:#f2c94c;--rb-accent-ink:#172033;--rb-accent-text:#'), '밝은 포인트 색: 버튼 글자는 어둡게, 글자용 색은 따로', substr($r['body'], 0, 600));
[$s, $j] = $A->api('GET', '/me');
ok(($j['data']['accent']['accent'] ?? '') === '#f2c94c' && $j['data']['accent']['text'] !== '#f2c94c', '관리 화면도 같은 색을 받음', err([$s, $j]));
$A->api('PUT', '/settings', ['accent_color' => '']);
ok(!str_contains($anon->get('/board/notice')['body'], '--rb-accent:'), '비우면 기본 색 (사이트 CSS 가 정할 수 있음)');

// 글꼴: 목록에 있는 것만, 고르면 웹폰트 CSS 와 --rb-font 가 머리에 들어간다
[$s, $j] = $A->api('GET', '/settings');
ok($s === 200 && in_array('noto-serif-kr', array_column($j['data']['fonts'] ?? [], 'key'), true) && ($j['data']['font'] ?? null) === '', '설정에 글꼴 목록 (기본은 기기 글꼴)', err([$s, $j]));
[$s, $j] = $A->api('PUT', '/settings', ['font' => 'https://evil.example/x.css']);
ok($s === 422, '목록에 없는 글꼴은 거절', err([$s, $j]));
[$s, $j] = $A->api('PUT', '/settings', ['font' => 'noto-serif-kr']);
$r = $anon->get('/board/notice');
ok($s === 200 && str_contains($r['body'], 'fonts.googleapis.com/css2?family=Noto+Serif+KR') && str_contains($r['body'], '--rb-font:"Noto Serif KR"'), '고른 글꼴이 방문자 화면 머리에', substr($r['body'], 0, 900));
[$s, $j] = $A->api('GET', '/me');
ok(($j['data']['font']['key'] ?? '') === 'noto-serif-kr' && str_contains((string)$j['data']['font']['css'], 'Noto+Serif+KR'), '관리 화면도 같은 글꼴을 받음 (편집기 본문)', err([$s, $j]));
$A->api('PUT', '/settings', ['font' => 'site']);
$r = $anon->get('/board/notice');
ok(str_contains($r['body'], '.rb{font-family:inherit}') && !str_contains($r['body'], 'fonts.googleapis.com'), '사이트 글꼴 따르기: 내려받지 않고 사이트 틀의 글꼴', substr($r['body'], 0, 900));
$A->api('PUT', '/settings', ['font' => '']);
$r = $anon->get('/board/notice');
ok(!str_contains($r['body'], '--rb-font:') && !str_contains($r['body'], 'font-family:inherit'), '기본 글꼴은 아무것도 넣지 않음');

// ---------- 8. 저장공간 관리 ----------
section('8. 저장공간 관리');
[$s, $j] = $W->api('GET', '/storage');
ok($s === 403, '저장공간 관리는 관리자만', err([$s, $j]));
[$s, $j] = $A->api('GET', '/storage');
$sum0 = $j['data'] ?? [];
ok($s === 200 && $sum0['used'] > 0 && $sum0['kinds']['image']['count'] >= 2 && $sum0['level'] === 'ok' && is_array($sum0['boards']), '사용량: 전체·종류별·게시판별', err([$s, $j]));
ok(($sum0['db']['board'] ?? 0) > 0, 'DB 크기 (게시판 표)', json_encode($sum0['db'] ?? null));

// 본문에서 쓰지 않는 사진: 갤러리가 아닌 게시판에 사진 두 장, 본문에는 한 장만
[$s, $j] = $A->api('POST', '/posts', ['board_id' => $notice, 'title' => '정리 시험']);
$sp = $j['data']['id'];
[, $j] = $A->upload($sp, $img, 'image', '안 씀.jpg');
$unusedId = $j['data']['id'];
[, $j] = $A->upload($sp, $img, 'image', '씀.jpg');
$usedImg = $j['data'];
[, $j] = $A->upload($sp, $img, 'image', '파일 없음.jpg');
$missingId = $j['data']['id'];
$A->api('PUT', "/posts/$sp", ['body' => '<p>본문</p><img src="' . $usedImg['inline'] . '" alt="">', 'status' => 'published']);
pdo()->exec("UPDATE rb_files SET created_at = NOW() - INTERVAL 2 DAY WHERE post_id = $sp");
// 파일 없는 기록, 고아 파일
$mf = pdo()->query("SELECT area, path FROM rb_files WHERE id = $missingId")->fetch(PDO::FETCH_ASSOC);
@unlink("$WWW/attach/{$mf['area']}/{$mf['path']}");
@mkdir("$WWW/attach/prv/2025/01", 0777, true);
file_put_contents("$WWW/attach/prv/2025/01/orphan.bin", str_repeat('x', 5000));
touch("$WWW/attach/prv/2025/01/orphan.bin", time() - 7200);
file_put_contents("$WWW/attach/prv/2025/01/fresh.bin", 'x');
[$s, $j] = $A->api('GET', '/storage/scan');
$sc = $j['data'] ?? [];
$unusedIds = array_column($sc['unused']['items'] ?? [], 'id');
ok(in_array($unusedId, $unusedIds, true) && !in_array($usedImg['id'], $unusedIds, true),
    '본문에서 쓰지 않는 사진만 후보 (본문에 넣은 사진, 갤러리 사진은 제외)', json_encode($unusedIds));
ok(in_array('prv/2025/01/orphan.bin', array_column($sc['orphans']['items'] ?? [], 'path'), true) && !in_array('prv/2025/01/fresh.bin', array_column($sc['orphans']['items'], 'path'), true),
    '기록 없는 파일(고아)은 후보, 방금 생긴 파일은 제외', json_encode($sc['orphans'] ?? null));
ok(in_array($missingId, array_column($sc['missing']['items'] ?? [], 'id'), true), '파일이 없는 기록', json_encode($sc['missing'] ?? null));

[$s, $j] = $A->api('POST', '/storage/clean', [
    'unused' => [$unusedId, $usedImg['id']], 'missing' => [$missingId, $usedImg['id']],
    'orphans' => ['prv/2025/01/orphan.bin', 'prv/2025/01/fresh.bin', '../board/index.php', 'prv/../../board/index.php', 'pub/index.html', 'prv/' . $usedImg['id']],
]);
ok($s === 200 && $j['data']['unused'] === 1 && $j['data']['missing'] === 1 && $j['data']['orphans'] === 1, '고른 것만 정리 (보낸 목록을 다시 확인)', err([$s, $j]));
ok(!one("SELECT 1 FROM rb_files WHERE id IN ($unusedId, $missingId)") && one("SELECT 1 FROM rb_files WHERE id = {$usedImg['id']}") && $anon->get($usedImg['inline'])['status'] === 302,
    '쓰지 않는 사진과 빈 기록만 지우고 본문의 사진은 남김');
ok(!is_file("$WWW/attach/prv/2025/01/orphan.bin") && is_file("$WWW/attach/prv/2025/01/fresh.bin") && is_file("$WWW/board/index.php") && is_file("$WWW/attach/pub/index.html"),
    '고아 파일만 지우고, 방금 생긴 파일·코드·보호 파일은 그대로');

// 휴지통 지금 비우기
$A->api('DELETE', "/posts/$sp");
[$s, $j] = $A->api('GET', '/storage');
$trashBefore = $j['data']['trash']['posts'];
[$s, $j] = $A->api('POST', '/storage/empty-trash');
ok($s === 200 && $trashBefore >= 1 && $j['data']['posts'] >= $trashBefore && $j['data']['summary']['trash']['posts'] === 0 && $j['data']['bytes'] > 0, '휴지통 지금 비우기 (사진도 함께)', err([$s, $j]));
[$s, $j] = $A->api('GET', '/storage/files?kind=image');
$sizes = array_column($j['data']['items'] ?? [], 'size');
$sorted = $sizes;
rsort($sorted);
ok($s === 200 && $sizes && $sizes === $sorted && isset($j['data']['items'][0]['board_name']), '큰 파일 목록 (크기순, 게시판·글 함께)', err([$s, $j]));
[$s, $j] = $A->api('GET', '/me');
ok(($j['data']['storage']['level'] ?? '') === 'ok', '관리자의 /me 에 저장공간 단계', err([$s, $j]));
$A->api('PUT', '/settings', ['quota_mb' => 100]);
pdo()->exec("UPDATE rb_files SET size = 90 * 1048576 ORDER BY id LIMIT 1");
[$s, $j] = $A->api('GET', '/me');
ok(($j['data']['storage']['level'] ?? '') === 'warn' || ($j['data']['storage']['level'] ?? '') === 'full', '80% 넘으면 경고 단계', err([$s, $j]));
$A->api('PUT', '/settings', ['quota_mb' => 10240]);

// ---------- 9. 로그아웃·정지 즉시 반영 ----------
// ---------- 8-1. 점검 보완 ----------
section('8-1. 점검 보완 (동시 편집, 권한, 찾기, 파일 전송 …)');
// 동시 편집: 내가 불러온 뒤 다른 곳에서 저장됐으면 덮어쓰지 않는다
[$s, $j] = $W->api('POST', '/posts', ['board_id' => $notice, 'title' => '동시 편집', 'body' => '<p>처음</p>']);
$c1 = $j['data']['id'];
pdo()->exec("UPDATE rb_posts SET updated_at = '2026-01-01 10:00:00' WHERE id = $c1");
$base0 = '2026-01-01 10:00:00';
[$s, $j] = $W->api('PUT', "/posts/$c1", ['title' => '동시 편집 A', 'base_updated_at' => $base0]);
ok($s === 200 && $j['data']['title'] === '동시 편집 A', '불러온 뒤 바뀐 것이 없으면 저장됨', err([$s, $j]));
[$s, $j] = $W->api('PUT', "/posts/$c1", ['title' => '동시 편집 B', 'base_updated_at' => $base0]);
ok($s === 409 && $j['error']['code'] === 'conflict' && (string)one('SELECT title FROM rb_posts WHERE id = ?', [$c1]) === '동시 편집 A', '그 사이 다른 곳에서 바뀌었으면 409 로 알리고 덮어쓰지 않음', err([$s, $j]));
[$s, $j] = $W->api('PUT', "/posts/$c1", ['title' => '동시 편집 C']);
ok($s === 200 && $j['data']['title'] === '동시 편집 C', '덮어쓰기는 base 없이 보내면 됨', err([$s, $j]));
// 정리하면서 빠진 사진은 알린다
[$s, $j] = $W->api('PUT', "/posts/$c1", ['body' => '<p>글</p><img src="data:image/png;base64,AAAA"><img src="file:///C:/a.png">']);
ok($s === 200 && count($j['data']['warnings'] ?? []) === 1 && str_contains($j['data']['warnings'][0], '2장'), '본문에서 빠진 사진(data:, file:)은 경고로 알림', err([$s, $j]));
// 글쓴이 이름: 편집자 이상만
[$s, $j] = $W->api('PUT', "/posts/$c1", ['author_name' => '교육부']);
ok($s === 422, '작성자는 글쓴이 이름을 바꿀 수 없음', err([$s, $j]));
[$s, $j] = $A->api('PUT', "/posts/$c1", ['author_name' => '교육부']);
ok($s === 200 && $j['data']['author_name'] === '교육부', '관리자는 글쓴이 이름을 바꿈', err([$s, $j]));
// 사용 안 함 게시판에는 관리자만 씀
$A->api('PUT', "/boards/$filesBoard", ['enabled' => false]);
[$s, $j] = $W->api('POST', '/posts', ['board_id' => $filesBoard, 'title' => '꺼진 게시판']);
ok($s === 403, '사용 안 함 게시판에는 작성자가 쓸 수 없음', err([$s, $j]));
$A->api('PUT', "/boards/$filesBoard", ['enabled' => true]);
// 글쓰기·고치기는 사이트 틀 안에서 (편집기를 iframe 으로, 틀에는 mode=write)
$r = $W->get('/board/notice');
ok(str_contains($r['body'], 'data-mode=""') && str_contains($r['body'], 'href="/board/notice/write"'), '목록의 [글쓰기]는 사이트 틀 안의 글쓰기 주소로 연결됨');
$r = $W->get('/board/notice/write');
ok($r['status'] === 200 && str_contains($r['body'], 'id="rb-write-frame"') && str_contains($r['body'], '/board/admin/?embed=1#/b/' . $notice . '/new') && str_contains($r['body'], 'SITE-HEADER') && str_contains($r['body'], 'data-mode="write"'), '글쓰기 화면: 사이트 머리글 안에 편집기(iframe), 틀은 write 모드를 받음', (string)$r['status']);
$r = $W->get("/board/notice/write/$c1");
ok($r['status'] === 200 && str_contains($r['body'], "?embed=1#/p/$c1"), '고치기 화면: 그 글의 편집기', (string)$r['status']);
$r = (new Browser('anon-write'))->get('/board/notice/write');
ok($r['status'] === 303 && str_contains($r['location'], '/board/login'), '로그인하지 않으면 글쓰기는 로그인으로', (string)$r['status']);
$r = $G->get('/board/notice/write');
ok(in_array($r['status'], [303, 403], true) && !str_contains($r['body'], 'rb-write-frame'), '역할이 없는 사람에게는 편집기를 열어 주지 않음', (string)$r['status']);
// 비밀번호 확인(보안 수준 2)이 풀렸으면 글쓰기 화면이 먼저 확인 화면으로 보낸다 (편집기 안에서 알게 되면 화면이 끝없이 다시 열림)
pdo()->exec("UPDATE au_sessions SET reauth_at = NOW() - INTERVAL 9 HOUR WHERE account_id = $writerId");
$r = $W->get('/board/notice/write');
ok($r['status'] === 303 && str_contains($r['location'], '/auth/') && str_contains($r['location'], 'level=2') && str_contains(rawurldecode($r['location']), '/board/notice/write') && !str_contains($r['body'], 'rb-write-frame'),
    '비밀번호 확인이 풀렸으면 글쓰기는 확인 화면으로 보내고, 확인한 뒤 글쓰기로 돌아오게 함', $r['status'] . ' ' . $r['location']);
pdo()->exec("UPDATE au_sessions SET reauth_at = NOW(), l2_active_at = NOW() WHERE account_id = $writerId");
ok($W->get('/board/notice/write')['status'] === 200, '확인한 뒤에는 글쓰기 화면이 열림');
// 아무것도 쓰지 않고 나온 새 글은 지움 (내용이 있으면 그대로)
[$s, $j] = $W->api('POST', '/posts', ['board_id' => $notice]);
$e1 = $j['data']['id'];
[$s, $j] = $W->api('POST', "/posts/$e1/discard-empty");
ok($s === 200 && $j['data']['discarded'] === true && !one('SELECT 1 FROM rb_posts WHERE id = ?', [$e1]), '빈 새 글은 나올 때 지워짐', err([$s, $j]));
[$s, $j] = $W->api('POST', '/posts', ['board_id' => $notice]);
$e2 = $j['data']['id'];
$W->api('PUT', "/posts/$e2", ['title' => '쓰던 글']);
[$s, $j] = $W->api('POST', "/posts/$e2/discard-empty");
ok($s === 200 && $j['data']['discarded'] === false && one('SELECT 1 FROM rb_posts WHERE id = ?', [$e2]), '제목이 있으면 지우지 않음', err([$s, $j]));
[$s, $j] = $W->api('POST', "/posts/$c1/discard-empty");
ok($j['data']['discarded'] === false && one('SELECT 1 FROM rb_posts WHERE id = ?', [$c1]), '게시했거나 내용이 있는 글은 지우지 않음', err([$s, $j]));
$r = $W->get("/board/notice/write/999999");
ok($r['status'] === 404, '없는 글 고치기는 404', (string)$r['status']);
// 휴지통 글에는 올리지 않음, HEIC 안내
[$s, $j] = $W->api('POST', '/posts', ['board_id' => $gallery, 'title' => '올리기 시험']);
$u1 = $j['data']['id'];
$heic = sys_get_temp_dir() . '/rb-test.heic';
file_put_contents($heic, "\0\0\0\x18ftypheic\0\0\0\0mif1heic" . str_repeat("\0", 64));
[$s, $j] = $W->upload($u1, $heic, 'image', 'IMG_0001.HEIC');
ok($s === 422 && str_contains($j['error']['message'] ?? '', 'HEIC'), '아이폰 HEIC 사진은 안내와 함께 거절', err([$s, $j]));
$W->api('DELETE', "/posts/$u1");
[$s, $j] = $W->upload($u1, $img, 'image', 'late.jpg');
ok($s === 422 && str_contains($j['error']['message'] ?? '', '휴지통'), '휴지통의 글에는 파일을 올릴 수 없음', err([$s, $j]));
[$s, $j] = $A->api('GET', "/boards/$gallery");
ok($s === 200 && $j['data']['post_total'] > $j['data']['post_count'] && $j['data']['post_count'] === (int)one("SELECT COUNT(*) FROM rb_posts WHERE board_id = $gallery AND deleted_at IS NULL"),
    '게시판 글 수는 휴지통을 빼고 세고, 휴지통 포함 수는 따로 (종류 바꾸기·지우기 판단)', err([$s, $j]));
// 다른 사이트의 사진: 기본은 허용(그 사이트에 어디서 왔는지 알리지 않음), 설정에서 끄면 뺌
[$s, $j] = $A->api('PUT', "/posts/$c1", ['body' => '<p><img src="https://example.com/a.jpg"></p>']);
ok($s === 200 && str_contains($j['data']['body'], 'src="https://example.com/a.jpg"') && str_contains($j['data']['body'], 'referrerpolicy="no-referrer"'), '다른 사이트 사진은 기본으로 허용하되 referrer 를 보내지 않음', err([$s, $j]));
$A->api('PUT', '/settings', ['external_images' => false]);
[$s, $j] = $A->api('PUT', "/posts/$c1", ['body' => '<p><img src="https://example.com/a.jpg"><img src="/board/file/1"></p>']);
ok($s === 200 && !str_contains($j['data']['body'], 'example.com') && str_contains($j['data']['body'], '/board/file/1') && count($j['data']['warnings'] ?? []) === 1, '설정에서 끄면 다른 사이트 사진은 빼고 알림 (이 사이트 사진은 남음)', err([$s, $j]));
$A->api('PUT', '/settings', ['external_images' => true]);
// 다른 사이트에서 보낸 요청: 주소가 같아도 포트가 다르면 막음
$r = $A->req('GET', '/board/api/me', null, ['Origin: http://127.0.0.1:1']);
ok($r['status'] === 403, '포트가 다른 곳에서 보낸 요청은 막음', (string)$r['status']);
$r = $A->req('GET', '/board/api/me', null, ['Origin: ' . $BASE]);
ok($r['status'] === 200, '같은 주소·포트에서 보낸 요청은 받음', (string)$r['status']);
// 찾기: 본문 뒤쪽 글자까지
$long = str_repeat('가나다라마바사 ', 60) . '유일한낱말';
[$s, $j] = $A->api('POST', '/posts', ['board_id' => $notice, 'title' => '긴 본문', 'body' => "<p>$long</p>", 'status' => 'published']);
$long1 = $j['data']['id'];
ok(str_contains($anon->get('/board/notice?q=' . rawurlencode('유일한낱말'))['body'], '긴 본문'), '본문 앞 200자 밖의 글자도 찾음');
// 글 수: 고정 글 포함
$visible = (int)one("SELECT COUNT(*) FROM rb_posts WHERE board_id = ? AND status = 'published' AND deleted_at IS NULL AND published_at <= NOW()", [$notice]);
ok(str_contains($anon->get('/board/notice')['body'], "글 $visible" . '개'), '목록 위의 글 수는 고정 글을 포함한 전체 수', (string)$visible);
// 사이트맵과 RSS: 공개 게시판의 게시한 글만
$r = $anon->get('/board/sitemap.xml');
ok($r['status'] === 200 && str_contains($r['type'], 'xml') && str_contains($r['body'], "/board/notice/$long1</loc>") && !str_contains($r['body'], '/board/staff'), '사이트맵: 공개 게시판과 글 주소 (비공개 게시판은 뺌)', substr($r['body'], 0, 400));
$r = $anon->get('/board/notice/feed');
ok($r['status'] === 200 && str_contains($r['type'], 'rss') && str_contains($r['body'], '<rss') && str_contains($r['body'], '긴 본문') && simplexml_load_string($r['body']) !== false, 'RSS: 공개 게시판의 최근 글 (올바른 XML)', substr($r['body'], 0, 400));
ok($anon->get('/board/staff/feed')['status'] === 404 && str_contains($anon->get('/board/notice')['body'], 'application/rss+xml'), 'RSS: 비공개 게시판은 없음, 공개 게시판 목록 머리에 구독 주소');
// 조회수: 로봇은 세지 않고, 로그인하지 않은 방문자는 하루에 한 번
$v0 = (int)one('SELECT views FROM rb_posts WHERE id = ?', [$long1]);
$anon->req('GET', "/board/notice/$long1", null, ['User-Agent: Mozilla/5.0 (compatible; Googlebot/2.1)']);
ok((int)one('SELECT views FROM rb_posts WHERE id = ?', [$long1]) === $v0, '검색 로봇의 조회는 세지 않음');
$visitor = new Browser('visitor-views');
$visitor->get("/board/notice/$long1");
$visitor->get("/board/notice/$long1");
$visitor->get("/board/notice/$long1");
ok((int)one('SELECT views FROM rb_posts WHERE id = ?', [$long1]) === $v0 + 1, '같은 방문자의 새로고침은 한 번만 셈 (하루 쿠키)');
// 비공개 파일: 이어받기(Range), ETag
[$s, $j] = $W->api('POST', '/posts', ['board_id' => $filesBoard, 'title' => '이어받기 시험', 'status' => 'published']);
[$s, $j] = $W->upload($j['data']['id'], $doc, 'file', '시험.pdf');
$att = $j['data'];
$r = $W->req('GET', $att['url'], null, ['Range: bytes=0-3']);
ok($r['status'] === 206 && $r['body'] === '%PDF' && str_contains($r['head'], 'Content-Range: bytes 0-3/'), '큰 파일은 이어받기(Range)로 보냄', $r['head']);
$r = $W->get($att['url']);
preg_match('/^ETag:\s*(".*?")/mi', $r['head'], $em);
$r2 = $W->req('GET', $att['url'], null, ['If-None-Match: ' . ($em[1] ?? 'x')]);
ok($r['status'] === 200 && !empty($em[1]) && $r2['status'] === 304 && $r2['body'] === '', '같은 파일은 ETag 로 304 (다시 받지 않음)', $r['head']);
// 저장공간 정리: 다른 글의 본문이 가져다 쓰는 사진은 지우지 않는다
[$s, $j] = $A->api('POST', '/posts', ['board_id' => $notice, 'title' => '사진 주인']);
$own = $j['data']['id'];
[$s, $j] = $A->upload($own, $img, 'image', 'shared.jpg');
$shared = $j['data']['id'] ?? 0;
pdo()->exec("UPDATE rb_files SET created_at = NOW() - INTERVAL 3 DAY WHERE id = $shared");
$ids = fn() => array_column($A->api('GET', '/storage/scan')[1]['data']['unused']['items'] ?? [], 'id');
ok(in_array($shared, $ids(), true), '어느 글도 쓰지 않는 사진은 정리 후보', (string)$shared);
$A->api('POST', '/posts', ['board_id' => $notice, 'title' => '사진 빌려 쓰는 글', 'body' => '<p><img src="/board/file/' . $shared . '"></p>']);
ok(!in_array($shared, $ids(), true), '다른 글이 본문에 가져다 쓰는 사진은 정리 후보에서 뺌');
// 관리 기록, 휴지통은 관리자가 오지 않아도 방문자 요청 뒤에 정리
[$s, $j] = $A->api('GET', '/log');
ok($s === 200 && $j['data']['total'] > 0 && isset($j['data']['items'][0]['action']), '관리 기록 보기 (관리자)', err([$s, $j]));
[$s, $j] = $W->api('GET', '/log');
ok($s === 403, '관리 기록은 관리자만', err([$s, $j]));
[$s, $j] = $A->api('POST', '/posts', ['board_id' => $notice, 'title' => '오래된 휴지통 글']);
$oldTrash = $j['data']['id'];
$A->api('DELETE', "/posts/$oldTrash");
pdo()->exec("UPDATE rb_posts SET deleted_at = NOW() - INTERVAL 40 DAY WHERE id = $oldTrash");
pdo()->exec("DELETE FROM rb_meta WHERE k = 'last_purge'");
$anon->get('/board/notice');
ok(!one('SELECT 1 FROM rb_posts WHERE id = ?', [$oldTrash]), '휴지통 기한 정리는 방문자 화면을 연 뒤에도 돔 (관리자가 오지 않아도)');
// 편집기가 남긴 빈 줄(<p></p>)만 있는 새 글도 하루 뒤 정리
[$s, $j] = $W->api('POST', '/posts', ['board_id' => $notice]);
$e3 = $j['data']['id'];
$W->api('PUT', "/posts/$e3", ['body' => '<p></p><p>&nbsp;</p>']);
pdo()->exec("UPDATE rb_posts SET updated_at = NOW() - INTERVAL 2 DAY WHERE id IN ($e3, $e2)");
pdo()->exec("DELETE FROM rb_meta WHERE k = 'last_purge'");
$anon->get('/board/notice');
ok(!one('SELECT 1 FROM rb_posts WHERE id = ?', [$e3]) && one('SELECT 1 FROM rb_posts WHERE id = ?', [$e2]), '빈 줄만 있는 빈 새 글은 하루 뒤 지우고, 제목이 있는 글은 남김');
// 새 버전 알림: 관리자에게만 (GitHub 에서 받은 최신 버전이 지금보다 높을 때)
$today = (new DateTime('now', new DateTimeZone('Asia/Seoul')))->format('Y-m-d');
pdo()->prepare("REPLACE INTO rb_meta (k, v) VALUES ('update_check', ?)")->execute([json_encode(['day' => $today, 'latest' => '9.9.9', 'url' => 'https://github.com/byraju-hub/raju-board/releases/tag/v9.9.9'])]);
[$s, $j] = $A->api('GET', '/me');
ok(($j['data']['update']['version'] ?? '') === '9.9.9', '새 버전이 나왔으면 관리자 화면에 알림', err([$s, $j]));
[$s, $j] = $W->api('GET', '/me');
ok(array_key_exists('update', $j['data'] ?? []) && $j['data']['update'] === null, '관리자가 아니면 알리지 않음', err([$s, $j]));
pdo()->prepare("REPLACE INTO rb_meta (k, v) VALUES ('update_check', ?)")->execute([json_encode(['day' => $today, 'latest' => '0.0.1', 'url' => 'https://github.com/x'])]);
[$s, $j] = $A->api('GET', '/me');
ok(array_key_exists('update', $j['data'] ?? []) && $j['data']['update'] === null, '지금 버전보다 낮거나 같으면 알리지 않음', err([$s, $j]));

section('9. 미리 보기, 동시 저장, 함께 쓰는 사진, 아이콘');
[$s, $j] = $A->api('POST', '/posts', ['board_id' => $notice, 'title' => '미리 보기 원본', 'body' => '<p>원래 본문</p>', 'status' => 'published']);
$pv = $j['data']['id'];
ok($s === 200, '시험 글 만들기', err([$s, $j]));
$draft = ['title' => '저장 안 한 제목', 'body' => '<p>저장 안 한 본문</p><script>alert(1)</script>', 'csrf' => $A->csrf];
$r = $A->req('POST', "/board/notice/$pv/preview", $draft);
ok($r['status'] === 200 && str_contains($r['body'], '저장 안 한 제목') && str_contains($r['body'], '저장 안 한 본문') && !str_contains($r['body'], 'alert(1)'), '저장하지 않은 내용 미리 보기 (본문은 정리해서)', $r['status'] . $r['body']);
ok((string)one('SELECT title FROM rb_posts WHERE id = ?', [$pv]) === '미리 보기 원본', '미리 보기는 저장하지 않음');
ok($A->req('POST', "/board/notice/$pv/preview", ['csrf' => 'x'] + $draft)['status'] === 403, '미리 보기도 csrf 를 확인');
ok($anon->req('POST', "/board/notice/$pv/preview", $draft)['status'] === 404, '고칠 권한이 없으면 미리 보기를 쓸 수 없음');

$missed = 0;
for ($i = 0; $i < 5; $i++) {
    $at = $A->api('GET', "/posts/$pv")[1]['data']['updated_at'];
    $a = $A->api('PUT', "/posts/$pv", ['title' => "가$i", 'base_updated_at' => $at])[0];
    $b = $A->api('PUT', "/posts/$pv", ['title' => "나$i", 'base_updated_at' => $at])[0];
    if ($a !== 200 || $b !== 409) $missed++;
}
ok($missed === 0, '같은 1초 안에 두 번 저장해도 충돌을 알아챔', "놓친 횟수 $missed/5");

// 글을 복사해 만든 글이 원래 글의 사진을 쓰는 경우
[, $j] = $A->api('POST', '/posts', ['board_id' => $notice, 'title' => '사진 원본', 'status' => 'published']);
$src = $j['data']['id'];
$pic = $A->upload($src, $img, 'image', 'share.jpg')[1]['data'];
$tag = '<p><img src="' . $pic['inline'] . '"></p>';
[, $j] = $A->api('POST', '/posts', ['board_id' => $notice, 'title' => '사진을 쓰는 복사본', 'body' => $tag, 'status' => 'published']);
$copy = $j['data']['id'];
$A->api('DELETE', "/posts/$src");
$r = $anon->get($pic['inline']);
ok($r['status'] === 200 && $r['type'] === 'image/webp', '원래 글이 휴지통에 있어도 복사한 글의 사진은 보임', (string)$r['status']);
$A->api('POST', "/posts/$src/destroy");
$r = $anon->follow($anon->get($pic['inline']));
ok($r['status'] === 200 && $r['type'] === 'image/webp' && (int)one('SELECT post_id FROM rb_files WHERE id = ?', [$pic['id']]) === $copy, '원래 글을 완전히 지우면 사진은 쓰는 글로 넘어감', (string)$r['status']);
$path = "$WWW/attach/" . one("SELECT CONCAT(area, '/', path) FROM rb_files WHERE id = ?", [$pic['id']]);
ok(is_file($path), '넘어간 사진 파일이 제자리에 있음', $path);
$A->api('DELETE', "/posts/$copy");
$A->api('POST', "/posts/$copy/destroy");
clearstatcache(); // 다른 프로세스가 지운 파일이라 앞의 is_file 결과를 잊게 한다
ok(!is_file($path) && !one('SELECT 1 FROM rb_files WHERE id = ?', [$pic['id']]), '쓰는 글이 더 없으면 사진도 지움', $path);
// 번호만 알아내 남의 비공개 사진을 끌어오지 못함
[, $j] = $A->api('POST', '/posts', ['board_id' => $notice, 'title' => '관리자의 임시 글']);
$hid = $A->upload($j['data']['id'], $img, 'image', 'hidden.jpg')[1]['data'];
[$s, $j] = $W->api('POST', '/posts', ['board_id' => $notice, 'title' => '끌어오기', 'body' => '<p><img src="' . $hid['inline'] . '"></p>', 'status' => 'published']);
ok($s === 200 && $anon->get($hid['inline'])['status'] !== 200, '남의 임시 글 사진은 번호를 본문에 적어도 열리지 않음', err([$s, $j]));

$homeIcon = function () use ($anon) {
    preg_match('#href="/board/notice">\s*(<svg.*?</svg>)#s', $anon->get('/board/')['body'], $m);
    return $m[1] ?? '';
};
$before = $homeIcon();
$opts = $A->api('GET', "/boards/$notice")[1]['data']['options'] ?? [];
$A->api('PUT', "/boards/$notice", ['options' => ['icon' => 'megaphone'] + (array)$opts]);
$after = $homeIcon();
$A->api('PUT', "/boards/$notice", ['options' => $opts]);
ok($before !== '' && $after !== '' && $before !== $after, '고른 게시판 아이콘이 방문자의 게시판 목록에 나옴');

section('9-1. 대표 사진, 붙여 넣은 사진 주소, 링크, 표, 지운 글 되살리기');
// 일반 게시판의 대표 사진은 본문의 첫 사진
[, $j] = $A->api('POST', '/posts', ['board_id' => $notice, 'title' => '대표 사진 글']);
$cv = $j['data']['id'];
$i1 = $A->upload($cv, $img, 'image', 'one.jpg')[1]['data'];
$i2 = $A->upload($cv, $img, 'image', 'two.jpg')[1]['data'];
$tagOf = fn(array $f) => '<p><img src="' . $f['inline'] . '"></p>';
[, $j] = $A->api('PUT', "/posts/$cv", ['body' => $tagOf($i1), 'status' => 'published']);
ok($j['data']['cover_file_id'] === $i1['id'], '본문의 첫 사진이 대표 사진', err([200, $j]));
[, $j] = $A->api('PUT', "/posts/$cv", ['body' => $tagOf($i2)]);
ok($j['data']['cover_file_id'] === $i2['id'], '본문에서 뺀 사진은 대표로 남지 않고 다음 사진으로 바뀜', err([200, $j]));
[, $j] = $A->api('PUT', "/posts/$cv", ['body' => '<p>글만</p>']);
ok($j['data']['cover_file_id'] === null, '본문에 사진이 없으면 대표 사진도 없음', err([200, $j]));

// 방문자 화면에서 복사하면 사진이 attach/pub 주소로 온다
$A->api('PUT', "/posts/$cv", ['body' => $tagOf($i2)]);
preg_match('#<img[^>]*src="([^"]*/attach/pub/[^"]+)"#', $anon->get("/board/notice/$cv")['body'], $pm);
[, $j] = $A->api('POST', '/posts', ['board_id' => $notice, 'title' => '붙여 넣은 글', 'body' => '<p><img src="' . $BASE . ($pm[1] ?? '/x') . '"></p>', 'status' => 'published']);
$cp = $j['data']['id'];
ok(!empty($pm[1]) && str_contains($j['data']['body'], 'src="' . $i2['inline'] . '"'), '방문자 화면에서 복사한 사진 주소를 사진 번호 주소로 바꿔 저장', $j['data']['body']);
$A->api('DELETE', "/posts/$cv");
preg_match('#<div class="rb-body">.*?<img[^>]*src="([^"]+)"#s', $anon->get("/board/notice/$cp")['body'], $pm);
ok(!empty($pm[1]) && $anon->follow($anon->get($pm[1]))['status'] === 200, '원래 글이 휴지통에 가도 붙여 넣은 글의 사진은 보임', $pm[1] ?? '');

// 다른 글도 쓰는 사진 지우기: 먼저 알리고, 지운 뒤에는 깨진 그림이 남지 않음
$A->api('POST', "/posts/$cv/restore");
[$s, $j] = $A->api('DELETE', "/files/{$i2['id']}");
ok($s === 409 && $j['error']['code'] === 'in_use' && one('SELECT 1 FROM rb_files WHERE id = ?', [$i2['id']]), '다른 글도 쓰는 사진은 지우기 전에 알림', err([$s, $j]));
[$s, $j] = $A->api('DELETE', "/files/{$i2['id']}?force=1");
ok($s === 200, '알고도 지우겠다고 하면 지움', err([$s, $j]));
foreach ([$cv, $cp] as $x) {
    $html = $anon->get("/board/notice/$x")['body'];
    ok(!str_contains($html, "file/{$i2['id']}") && !str_contains($A->api('GET', "/posts/$x")[1]['data']['body'], '<img'), '지운 사진은 글에서도 사라짐 (깨진 그림 없음)', "글 $x");
}

// 링크: 앞을 빼고 적은 주소, 위험한 주소
[, $j] = $A->api('PUT', "/posts/$cp", ['body' => '<p><a href="www.naver.com">가</a><a href="church.kr/a?b=1">나</a><a href="a@b.kr">다</a><a href="javascript:alert(1)">라</a><a href="/board/">마</a></p>']);
$b = $j['data']['body'];
ok(str_contains($b, 'href="https://www.naver.com"') && str_contains($b, 'href="https://church.kr/a?b=1"') && str_contains($b, 'href="mailto:a@b.kr"') && str_contains($b, 'href="/board/"') && !str_contains($b, 'javascript'), '앞을 빼고 적은 링크는 온전한 주소로, 위험한 주소는 뺌', $b);

// 표
[, $j] = $A->api('PUT', "/posts/$cp", ['body' => '<table style="min-width: 75px"><colgroup><col></colgroup><tbody><tr><th colspan="2" onclick="x()"><p>시간</p></th></tr><tr><td><p>11시</p></td><td><p>본당</p></td></tr></tbody></table>']);
$html = $anon->get("/board/notice/$cp")['body'];
ok(str_contains($j['data']['body'], '<th colspan="2">') && !str_contains($j['data']['body'], 'onclick') && str_contains($html, '<div class="rb-table"><table>') && str_contains($html, '본당'), '표가 저장되고 방문자 화면에 나옴', $j['data']['body']);
ok(!str_contains($html, '11시본당'), '글 요약에서 표의 칸이 붙지 않음');

// 맥에서 온 풀어진 한글 이름
if (class_exists('Normalizer')) {
    $n = $A->upload($cp, $doc, 'file', \Normalizer::normalize('주보.pdf', \Normalizer::FORM_D))[1]['data']['name'] ?? '';
    ok($n === '주보.pdf', '자모로 풀어진 파일 이름을 합쳐서 저장', bin2hex($n));
}

// 되살리기: 편집자가 지운 글은 편집자만
[, $j] = $W->api('POST', '/posts', ['board_id' => $notice, 'title' => '작성자의 글', 'status' => 'published']);
$tr = $j['data']['id'];
$A->api('DELETE', "/posts/$tr");
[$s, $j] = $W->api('POST', "/posts/$tr/restore");
ok($s === 403 && one('SELECT deleted_at FROM rb_posts WHERE id = ?', [$tr]), '편집자가 지운 글은 글쓴이가 되살릴 수 없음', err([$s, $j]));
ok(($W->api('GET', "/posts/$tr")[1]['data']['can_restore'] ?? null) === false, '글쓴이 화면에는 되살리기가 나오지 않음');
ok($A->api('POST', "/posts/$tr/restore")[0] === 200, '편집자는 되살림');
$W->api('DELETE', "/posts/$tr");
ok($W->api('POST', "/posts/$tr/restore")[0] === 200, '스스로 지운 글은 글쓴이도 되살림');

// 열기만 한 새 글은 목록과 글 수에 나오지 않음
$cnt = $A->api('GET', "/boards/$notice")[1]['data']['post_count'];
[, $j] = $A->api('POST', '/posts', ['board_id' => $notice]);
$bl = $j['data']['id'];
$list = $A->api('GET', "/posts?board=$notice&status=draft")[1]['data']['items'] ?? [];
ok(!in_array($bl, array_column($list, 'id'), true) && $A->api('GET', "/boards/$notice")[1]['data']['post_count'] === $cnt, '아무것도 쓰지 않은 새 글은 목록과 글 수에 나오지 않음');

section('10. 로그아웃과 정지');
$r = $W->get('/board/notice');
preg_match('/name="csrf" value="([^"]+)"/', $r['body'], $m);
$r = $W->req('POST', '/board/logout', ['csrf' => $m[1] ?? '', 'r' => '/board/notice']);
ok($r['status'] === 303 && str_starts_with($r['location'], '/auth/logout?app=board') && str_contains($r['location'], 'next='), '로그아웃은 raju-auth 로그아웃으로 보냄', $r['location']);
pdo()->exec("UPDATE au_accounts SET status = 'suspended' WHERE login_id = 'visitor1'");
ok($V->get('/board/staff')['status'] === 401, 'raju-auth 에서 정지하면 다음 요청부터 막힘');
pdo()->exec("UPDATE au_sessions SET reauth_at = NOW() - INTERVAL 9 HOUR WHERE account_id = (SELECT id FROM au_accounts WHERE login_id = 'admin')");
[$s, $j] = $A->api('GET', '/boards');
ok($s === 401 && $j['error']['code'] === 'reauth', '관리 API 는 보안 수준 2 (8시간 지나면 비밀번호 재확인)', err([$s, $j]));

// ---------- 11. 관리 화면 ----------
section('11. 관리 화면 (Svelte 빌드)');
if (!is_file("$ROOT/server/admin/index.html")) {
    echo "  (건너뜀: 관리 화면을 빌드하지 않았습니다. cd admin && npm run build)\n";
} else {
    $r = $anon->get('/board/admin/');
    preg_match('#\./_app/immutable/entry/start\.[\w-]+\.js#', $r['body'], $m);
    ok($r['status'] === 200 && str_contains($r['type'], 'text/html') && $m, '관리 화면 index.html (상대 주소라 어느 폴더에 설치해도 동작)', substr($r['body'], 0, 400));
    $asset = $m ? '/board/admin/' . substr($m[0], 2) : '';
    ok($asset !== '' && $anon->get($asset)['status'] === 200, '관리 화면 파일', $asset);
}

// ---------- 12. 글쓰기 화면 (크롬) ----------
if (in_array('--editor', $argv, true)) {
    section('12. 글쓰기 화면 (크롬)');
    passthru('node ' . escapeshellarg("$ROOT/admin/tests/editor.mjs") . ' ' . escapeshellarg($BASE), $code);
    ok($code === 0, '글쓰기 화면 시험');
}

echo "\n" . ($fail ? "실패 $fail, " : '') . "통과 $pass\n";

// 시험이 끝난 뒤 시험 사이트를 띄워 둔다 (관리 화면을 브라우저로 볼 때): php tests/run.php --serve
if (in_array('--serve', $argv, true)) {
    pdo()->exec("UPDATE au_accounts SET status = 'active' WHERE login_id = 'visitor1'");
    echo "\n시험 사이트: $BASE/board/   관리 화면: $BASE/board/admin/\n시험 계정: admin / admin-pass-1 (관리자), writer1 / writer-pass-1 (작성자)\nCtrl+C 로 끝냅니다.\n";
    while (true) sleep(3600);
}
exit($fail ? 1 : 0);
