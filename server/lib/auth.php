<?php
declare(strict_types=1);

namespace RajuBoard;
use RajuAuthClient;

// 통합 로그인(raju-auth) 연결. 이 프로그램에는 로그인·가입·비밀번호 화면이 없다.
// - raju-auth 에는 이름표 'board', 가입 방식 open(로그인한 사람은 누구나 들어옴), 기본 보안 수준 1 로 등록한다.
// - 방문자 화면은 로그인 없이 보이고, 로그인하면 교인 전용·비공개 게시판을 읽을 수 있다 (수준 1).
// - 관리 API(글쓰기 포함)는 보안 수준 2를 요구한다.
// - 관리자 = raju-auth 의 게시판 책임자(최고관리자 포함). 게시판별 역할은 rb_board_members.

const RB_ADMIN_LEVEL = 2;

function ra(): RajuAuthClient
{
    static $ra = null;
    $c = rb_config();
    return $ra ??= new RajuAuthClient(db(), ['app' => RB_APP_CODE, 'prefix' => $c['auth_prefix'], 'auth_url' => $c['auth_url']]);
}

function session_boot(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $dir = RB_DATA . '/sessions';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    if (is_dir($dir) && is_writable($dir)) session_save_path($dir);
    ini_set('session.gc_maxlifetime', (string)(12 * 3600));
    ini_set('session.use_strict_mode', '1');
    session_name('rb_sid');
    // 같은 도메인의 다른 프로그램(/auth, /cm …)과 쿠키가 섞이지 않도록 이 폴더에만 보낸다.
    session_set_cookie_params(['lifetime' => 0, 'path' => rb_base() . '/', 'secure' => rb_is_https(), 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
}

/** 세션 쿠키가 있을 때만 세션을 연다 (로그인하지 않은 방문자에게 쿠키를 만들지 않으려고). */
function session_resume(): bool
{
    if (session_status() === PHP_SESSION_ACTIVE) return true;
    if (empty($_COOKIE['rb_sid'])) return false;
    session_boot();
    return true;
}

function csrf_token(): string
{
    session_boot();
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}

function csrf_valid(?string $sent): bool
{
    $have = $_SESSION['csrf'] ?? '';
    return $have !== '' && is_string($sent) && hash_equals($have, $sent);
}

function verify_csrf(): void
{
    if (!csrf_valid($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) json_fail('csrf', '페이지가 오래되었습니다. 새로고침한 뒤 다시 시도해 주세요.', 403);
}

/**
 * raju-auth 에 "지금도 로그인되어 있고 들어와도 되는가"를 묻는다.
 * @return array{ok: bool, user?: array, reason?: string, url?: string, message?: string}
 */
function auth_check(int $level = 0, string $return = ''): array
{
    static $cache = [];
    $key = $level . '|' . $return;
    if (isset($cache[$key])) return $cache[$key];
    if (!session_resume()) return $cache[$key] = ['ok' => false, 'reason' => 'login', 'url' => ra()->loginUrl($return, $level), 'message' => '로그인이 필요합니다.'];
    $r = ra()->check($_SESSION['raju_auth'] ?? null, $level, $return);
    if (!$r['ok']) {
        if (in_array($r['reason'], ['login', 'forbidden'], true)) unset($_SESSION['raju_auth']);
        return $cache[$key] = $r;
    }
    $a = $r['account'];
    $u = [
        'id' => $a['id'], 'login_id' => $a['login_id'], 'name' => $a['name'], 'person_id' => $a['person_id'],
        'member_verified' => $a['member_verified'], 'is_admin' => $a['is_manager'], 'is_super' => $a['is_super'], 'is_demo' => $a['is_demo'],
    ];
    touch_user($u);
    return $cache[$key] = ['ok' => true, 'user' => $u];
}

/**
 * 조용한 입장. raju-auth 에 로그인한 브라우저(au_who 표시)가 게시판에 아직 들어오지 않았으면, 화면을 보여 주기 전에
 * raju-auth 에 한 번 다녀와 입장권을 받는다. 로그인이 끝났으면 raju-auth 가 화면 없이 그냥 돌려보낸다.
 * 시도한 표시(rb_try = au_who 의 해시)를 남겨 같은 로그인에서는 한 번만 시도한다 (다시 로그인하면 au_who 가 바뀐다).
 * 로그인하지 않은 방문자·검색 로봇은 au_who 가 없어 아무 일도 없다. raju-auth 연결 규칙 6 이상에서만.
 */
function auto_enter(): void
{
    if (req_method() !== 'GET') return;
    $who = RajuAuthClient::signedInHint();
    if ($who === '') return;
    $mark = hash('sha256', $who);
    if (($_COOKIE['rb_try'] ?? '') === $mark) return;
    if (session_resume() && isset($_SESSION['raju_auth'])) return; // 이미 들어와 있음
    try {
        if (RajuAuthClient::detect(db(), (string)rb_config()['auth_prefix'])['contract'] < 6) return;
    } catch (\Throwable) {
        return;
    }
    setcookie('rb_try', $mark, ['expires' => 0, 'path' => rb_base() . '/', 'secure' => rb_is_https(), 'httponly' => true, 'samesite' => 'Lax']);
    header('Cache-Control: no-store');
    header('Location: ' . ra()->silentUrl((string)($_SERVER['REQUEST_URI'] ?? rb_url(''))), true, 302);
    exit;
}

/** 방문자 화면의 로그인한 사람 (없으면 null) */
function current_user(): ?array
{
    $r = auth_check(0, (string)($_SERVER['REQUEST_URI'] ?? ''));
    return $r['ok'] ? $r['user'] : null;
}

/**
 * 관리 API 의 로그인한 사람. 없거나 보안 수준이 모자라면 401 과 함께 보낼 주소를 돌려준다.
 * 바꾸는 요청이면 CSRF 도 확인하고, 체험 계정은 막는다.
 */
function api_user(): array
{
    check_origin();
    $r = auth_check(RB_ADMIN_LEVEL, rb_base() . '/admin/');
    if (!$r['ok']) json_fail($r['reason'], $r['message'], 401, ['url' => $r['url']]);
    if (req_method() !== 'GET') {
        verify_csrf();
        if ($r['user']['is_demo']) json_fail('demo', '체험 계정은 보기만 할 수 있습니다.', 403);
    }
    return $r['user'];
}

function api_admin(): array
{
    $u = api_user();
    if (!$u['is_admin']) json_fail('forbidden', '게시판 관리자만 할 수 있습니다.', 403);
    return $u;
}

/** 이 프로그램에 들어온 사람 목록(rb_users)을 맞춘다. 게시판 역할을 줄 사람을 고를 때 쓴다. 10분에 한 번만 쓴다. */
function touch_user(array $u): void
{
    if ($u['is_demo']) return;
    $k = 'rb_seen_' . $u['id'];
    if (isset($_SESSION[$k]) && $_SESSION[$k] > time() - 600) return;
    q('INSERT INTO ' . t('users') . ' (account_id, login_id, name, member_verified, first_seen_at, last_seen_at) VALUES (?, ?, ?, ?, NOW(), NOW())
        ON DUPLICATE KEY UPDATE login_id = VALUES(login_id), name = VALUES(name), member_verified = VALUES(member_verified), last_seen_at = NOW()',
        [$u['id'], $u['login_id'], $u['name'], $u['member_verified'] ? 1 : 0]);
    $_SESSION[$k] = time();
}

/** 입장권을 받은 직후: 세션을 새로 만들고, 수락한 초대(게시판 역할)를 적용한다. */
function auth_callback(): never
{
    session_boot();
    $r = ra()->redeem((string)($_GET['t'] ?? ''));
    if (!$r['ok']) {
        header('Location: ' . $r['url'], true, 303);
        exit;
    }
    session_regenerate_id(true); // 세션 고정 공격 방지
    $_SESSION = ['raju_auth' => $r['state'], 'csrf' => bin2hex(random_bytes(32))];
    $a = $r['account'];
    if (!$a['is_demo']) {
        foreach (ra()->pendingInvites($a['id']) as $p) {
            $bid = (int)($p['payload']['board'] ?? 0);
            $role = (string)($p['payload']['role'] ?? '');
            if ($bid > 0 && in_array($role, RB_BOARD_ROLES, true) && board_by_id($bid)) {
                board_member_set($bid, $a['id'], $role, $p['created_by']);
                audit('초대 수락', "board:$bid", $role, $a['id']);
            }
            ra()->markInviteApplied($p['use_id']);
        }
    }
    header('Cache-Control: no-store');
    header('Location: ' . ra()->safeReturn((string)($_GET['r'] ?? '')), true, 303);
    exit;
}
