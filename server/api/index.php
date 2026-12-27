<?php
declare(strict_types=1);

namespace RajuBoard;
use Throwable;

// 관리 API (관리 화면이 쓴다). 응답은 {ok, data} 또는 {ok: false, error: {code, message, url?}}.
// 로그인·입장권·로그아웃을 빼고는 보안 수준 2(최근 비밀번호 확인)가 필요하다.

require dirname(__DIR__) . '/lib/bootstrap.php';
require dirname(__DIR__) . '/lib/storage.php';
rb_security_headers();
if (!rb_installed()) json_fail('not_installed', '아직 설치하지 않았습니다.', 503);
rb_force_https();

$path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
$prefix = rb_base() . '/api';
$route = str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : '';
$route = '/' . trim($route, '/');
$method = req_method();

/** 경로 맞추기: '/posts/{id}' → ['id' => '12'] */
function match_route(string $pattern, string $route): ?array
{
    $re = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>\d+)', $pattern) . '$#';
    if (!preg_match($re, $route, $m)) return null;
    return array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
}

function need_board(int $id): array
{
    $b = board_by_id($id);
    if (!$b) json_fail('not_found', '게시판이 없습니다.', 404);
    return $b;
}

/** 글과 게시판. 고칠 권한까지 요구하면 $edit */
function need_post(int $id, array $user, bool $edit = false): array
{
    $p = post_get($id);
    if (!$p) json_fail('not_found', '글이 없습니다.', 404);
    $b = board_by_id($p['board_id']);
    $role = board_role($b, $user);
    if ($role === null) json_fail('forbidden', '이 게시판의 글을 다룰 권한이 없습니다.', 403);
    if ($edit && !can_edit_post($b, $p, $user)) json_fail('forbidden', '이 글을 고칠 권한이 없습니다.', 403);
    if (!$edit && $role === 'reader') json_fail('forbidden', '이 게시판의 글을 다룰 권한이 없습니다.', 403);
    if (!$edit && $role === 'writer' && $p['account_id'] !== $user['id'] && !post_visible($p)) json_fail('forbidden', '다른 사람의 임시 저장 글은 볼 수 없습니다.', 403);
    return [$p, $b];
}

try {
    // ----- 로그인 -----
    if ($route === '/auth/callback' && $method === 'GET') auth_callback();

    if ($route === '/me' && $method === 'GET') {
        check_origin();
        $r = auth_check(RB_ADMIN_LEVEL, rb_base() . '/admin/');
        $u = $r['ok'] ? $r['user'] : null;
        json_out([
            'version' => RB_VERSION, 'site_name' => (string)setting('site_name'), 'accent' => rb_accent(),
            'font' => array_intersect_key(rb_font(), ['key' => 1, 'family' => 1, 'css' => 1]),
            'me' => $u, 'csrf' => $u ? csrf_token() : null,
            'login' => $r['ok'] ? null : ['reason' => $r['reason'], 'url' => $r['url'], 'message' => $r['message']],
            'auth_home' => ra()->homeUrl(),
            // 사이트 첫 화면 (게시판 폴더의 한 단계 위: /board → /, /church/board → /church/) 과 게시판 첫 화면
            'site_url' => preg_replace('#/[^/]*$#', '', rb_base()) . '/', 'board_url' => rb_url(''),
            'kinds' => RB_BOARD_KINDS, 'read_levels' => RB_READ_LEVELS, 'comment_levels' => RB_COMMENT_LEVELS,
            'upload_limit' => upload_limit(), 'file_exts' => setting('file_exts'),
            // 관리자에게만: 저장 공간이 80% 넘으면 화면 위에 알린다
            'storage' => $u && $u['is_admin'] ? ['used' => $used = storage_used(), 'quota' => (int)setting('quota_mb') << 20, 'level' => storage_level($used, (int)setting('quota_mb') << 20)] : null,
            // 관리자에게만: GitHub 에 새 버전이 나왔으면 알린다 (하루 한 번 확인)
            'update' => $u && $u['is_admin'] ? rb_update_available() : null,
        ]);
    }

    if ($route === '/auth/logout' && $method === 'POST') {
        check_origin();
        if (session_resume()) {
            if (isset($_SESSION['raju_auth'])) verify_csrf();
            $_SESSION = [];
            session_destroy();
        }
        json_out(['url' => ra()->logoutUrl()]);
    }

    // ----- 여기부터 로그인(보안 수준 2) 필요 -----
    $me = api_user();
    // 세션을 다 썼으니 놓아준다. 잡고 있으면 같은 사람의 다음 요청이 앞 요청(사진 줄이기 등)이 끝날 때까지 줄을 선다
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    if ($me['is_admin']) trash_purge(); // 하루 한 번 휴지통 기한 지난 글 정리

    // 게시판
    if ($route === '/boards' && $method === 'GET') {
        $list = [];
        foreach (boards_all() as $b) {
            $role = board_role($b, $me);
            if ($role === null || $role === 'reader') continue;
            $list[] = board_public($b, $me) + ['post_count' => (int)val('SELECT COUNT(*) FROM ' . t('posts') . ' p WHERE p.board_id = ? AND p.deleted_at IS NULL AND NOT ' . RB_POST_UNTOUCHED, [$b['id']])];
        }
        json_out($list);
    }
    if ($route === '/boards' && $method === 'POST') {
        api_admin();
        $b = board_save(body());
        if (is_string($b)) json_fail('invalid', $b, 422);
        audit('게시판 만들기', "board:{$b['id']}", $b['name'], $me['id']);
        json_out(board_public($b, $me));
    }
    if ($m = match_route('/boards/{id}', $route)) {
        $b = need_board((int)$m['id']);
        if ($method === 'GET') {
            if (board_role($b, $me) === null) json_fail('forbidden', '권한이 없습니다.', 403);
            json_out(board_public($b, $me) + [
                'post_count' => (int)val('SELECT COUNT(*) FROM ' . t('posts') . ' p WHERE p.board_id = ? AND p.deleted_at IS NULL AND NOT ' . RB_POST_UNTOUCHED, [$b['id']]),
                'post_total' => (int)val('SELECT COUNT(*) FROM ' . t('posts') . ' p WHERE p.board_id = ? AND NOT ' . RB_POST_UNTOUCHED, [$b['id']]), // 휴지통 포함: 종류 바꾸기·지우기 판단용
            ]);
        }
        api_admin();
        if ($method === 'PUT') {
            $nb = board_save(body() + $b, $b);
            if (is_string($nb)) json_fail('invalid', $nb, 422);
            audit('게시판 고치기', "board:{$b['id']}", $nb['name'], $me['id']);
            json_out(board_public($nb, $me));
        }
        if ($method === 'DELETE') {
            if ($err = board_delete($b)) json_fail('invalid', $err, 422);
            audit('게시판 지우기', "board:{$b['id']}", $b['name'], $me['id']);
            json_out(null);
        }
    }
    if ($m = match_route('/boards/{id}/members', $route)) {
        api_admin();
        $b = need_board((int)$m['id']);
        if ($method === 'GET') json_out(board_members($b['id']));
        if ($method === 'POST') { // {account_id, role} — role 이 빈 값이면 뺌
            $aid = in_int(body(), 'account_id');
            $role = in_str(body(), 'role', 10);
            if (!val('SELECT 1 FROM ' . t('users') . ' WHERE account_id = ?', [$aid])) json_fail('invalid', '게시판에 한 번 이상 들어온 사람만 고를 수 있습니다. 처음인 사람은 초대 링크를 보내 주세요.', 422);
            if ($role === '') board_member_remove($b['id'], $aid);
            elseif (in_array($role, RB_BOARD_ROLES, true)) board_member_set($b['id'], $aid, $role, $me['id']);
            else json_fail('invalid', '역할이 올바르지 않습니다.', 422);
            audit('게시판 권한', "board:{$b['id']}", "account:$aid → " . ($role ?: '없음'), $me['id']);
            json_out(board_members($b['id']));
        }
    }
    if ($m = match_route('/boards/{id}/invite', $route) and $method === 'POST') {
        api_admin();
        $b = need_board((int)$m['id']);
        $role = in_str(body(), 'role', 10);
        if (!in_array($role, RB_BOARD_ROLES, true)) json_fail('invalid', '역할이 올바르지 않습니다.', 422);
        $label = ['reader' => '열람자', 'writer' => '작성자', 'editor' => '편집자'][$role];
        $inv = ra()->createInvite($me['id'], ['board' => $b['id'], 'role' => $role], max(1, min(30, in_int(body(), 'days', 7))), max(1, min(100, in_int(body(), 'max_uses', 1))), "{$b['name']} $label");
        audit('초대 만들기', "board:{$b['id']}", $role, $me['id']);
        json_out(['url' => $inv['url'], 'id' => $inv['id']]);
    }

    // 역할을 줄 사람 찾기 (이 프로그램에 들어온 적 있는 사람)
    if ($route === '/users' && $method === 'GET') {
        api_admin();
        $s = in_str($_GET, 'q', 50);
        $like = '%' . addcslashes($s, '\\%_') . '%';
        json_out(array_map(fn($r) => ['account_id' => (int)$r['account_id'], 'name' => $r['name'], 'login_id' => $r['login_id'], 'member_verified' => (bool)$r['member_verified']],
            rows('SELECT * FROM ' . t('users') . ' WHERE name LIKE ? OR login_id LIKE ? ORDER BY name LIMIT 30', [$like, $like])));
    }

    // 글
    if ($route === '/posts' && $method === 'GET') {
        $b = isset($_GET['board']) ? need_board(in_int($_GET, 'board')) : null;
        $status = in_str($_GET, 'status', 10) ?: 'all';
        json_out(posts_admin_list($me, $b, $status, max(1, in_int($_GET, 'page', 1)), in_str($_GET, 'q', 50)));
    }
    if ($route === '/posts' && $method === 'POST') { // 새 글 = 빈 임시 저장 글
        $b = need_board(in_int(body(), 'board_id'));
        if (!can_write($b, $me)) json_fail('forbidden', '이 게시판에 글을 쓸 권한이 없습니다.', 403);
        $p = post_create($b, $me);
        if (count(body()) > 1) {
            $saved = post_save($b, $p, $me, body());
            if (is_string($saved)) {
                post_destroy($p);
                json_fail('invalid', $saved, 422);
            }
            $p = $saved;
        }
        json_out(post_payload($p, $b, $me));
    }
    if ($m = match_route('/posts/{id}', $route)) {
        if ($method === 'GET') {
            [$p, $b] = need_post((int)$m['id'], $me);
            json_out(post_payload($p, $b, $me));
        }
        [$p, $b] = need_post((int)$m['id'], $me, true);
        if ($method === 'PUT') {
            if ($p['deleted_at'] !== null) json_fail('invalid', '휴지통의 글은 되살린 뒤 고칠 수 있습니다.', 422);
            $in = body();
            // 같이 고치는 사람이 있을 때: 내가 불러온 뒤 다른 곳에서 저장됐으면 덮어쓰지 않고 알린다
            if (is_string($in['base_updated_at'] ?? null) && $in['base_updated_at'] !== (string)$p['updated_at']) json_fail('conflict', RB_CONFLICT, 409);
            $saved = post_save($b, $p, $me, $in);
            if ($saved === RB_CONFLICT) json_fail('conflict', $saved, 409);
            if (is_string($saved)) json_fail('invalid', $saved, 422);
            $out = post_payload($saved, $b, $me);
            // 한글·워드에서 붙여 넣은 사진(file:, data: 주소)은 정리하면서 빠진다. 말없이 사라지지 않게 알린다.
            if (is_string($in['body'] ?? null)) {
                $lost = substr_count(strtolower($in['body']), '<img') - substr_count(strtolower($saved['body']), '<img');
                if ($lost > 0) $out['warnings'] = ["본문의 사진 {$lost}장은 저장되지 않았습니다. 사진은 편집기의 [사진 넣기]로 올린 것만 쓸 수 있습니다."];
            }
            json_out($out);
        }
        if ($method === 'DELETE') { // 휴지통으로
            post_trash($p, $me);
            audit('글 지우기', "post:{$p['id']}", $p['title'], $me['id']);
            json_out(null);
        }
    }
    if ($m = match_route('/posts/{id}/restore', $route) and $method === 'POST') {
        [$p, $b] = need_post((int)$m['id'], $me, true);
        if ($p['deleted_at'] !== null && !can_restore_post($b, $p, $me)) json_fail('forbidden', '편집자가 지운 글은 게시판 편집자만 되살릴 수 있습니다.', 403);
        post_restore($p);
        audit('글 되살리기', "post:{$p['id']}", $p['title'], $me['id']);
        json_out(post_payload(post_get($p['id']), $b, $me));
    }
    if ($m = match_route('/posts/{id}/destroy', $route) and $method === 'POST') { // 완전히 지우기: 편집자 이상, 휴지통 글만
        [$p, $b] = need_post((int)$m['id'], $me, true);
        if (!can_pin($b, $me)) json_fail('forbidden', '완전히 지우기는 게시판 편집자만 할 수 있습니다.', 403);
        if ($p['deleted_at'] === null) json_fail('invalid', '휴지통에 있는 글만 완전히 지울 수 있습니다.', 422);
        post_destroy($p);
        audit('글 완전히 지우기', "post:{$p['id']}", $p['title'], $me['id']);
        json_out(null);
    }

    // 아무것도 쓰지 않고 나온 새 글(빈 임시 저장 글)은 지운다: 제목·본문·영상·사진·첨부가 모두 비어 있고 한 번도 게시한 적이 없을 때만
    if ($m = match_route('/posts/{id}/discard-empty', $route) and $method === 'POST') {
        [$p, $b] = need_post((int)$m['id'], $me, true);
        $blank = post_is_blank($p);
        if ($blank) post_destroy($p);
        json_out(['discarded' => $blank]);
    }

    // 파일 (multipart: file, kind=image|file)
    if ($m = match_route('/posts/{id}/files', $route) and $method === 'POST') {
        [$p, $b] = need_post((int)$m['id'], $me, true);
        if (empty($_FILES['file'])) json_fail('invalid', '올린 파일이 없습니다. (파일이 너무 크면 이렇게 보일 수 있습니다)', 422);
        $f = file_upload($b, $p, $me, $_FILES['file'], (string)($_POST['kind'] ?? 'file'));
        if (is_string($f)) json_fail('invalid', $f, 422);
        json_out(file_payload($f));
    }
    if ($m = match_route('/posts/{id}/files/order', $route) and $method === 'PUT') {
        [$p] = need_post((int)$m['id'], $me, true);
        $ids = body()['ids'] ?? [];
        if (!is_array($ids)) json_fail('invalid', '순서가 올바르지 않습니다.', 422);
        files_reorder($p, $ids);
        json_out(files_of_post($p['id']));
    }
    if ($m = match_route('/files/{id}', $route)) {
        $f = file_get((int)$m['id']);
        if (!$f || !$f['post_id']) json_fail('not_found', '파일이 없습니다.', 404);
        need_post($f['post_id'], $me, true);
        if ($method === 'PUT') { // 사진 설명
            q('UPDATE ' . t('files') . ' SET caption = ? WHERE id = ?', [in_str(body(), 'caption', 300), $f['id']]);
            json_out(file_payload(file_get($f['id'])));
        }
        if ($method === 'DELETE') {
            // 다른 글도 쓰는 사진이면 먼저 알리고, 알고도 지우겠다고 할 때만(force) 지운다
            if ($f['kind'] === 'image' && empty($_GET['force']) && storage_used_by_other_post($f['post_id'], $f)) json_fail('in_use', '다른 글의 본문에서도 쓰는 사진입니다. 지우면 그 글에서도 사라집니다.', 409);
            file_destroy($f);
            json_out(null);
        }
    }

    // 유튜브 영상 정보 (영상 게시판의 글쓰기에서 주소를 붙여 넣으면)
    if ($route === '/youtube' && $method === 'GET') {
        $id = youtube_id(in_str($_GET, 'url', 300));
        if ($id === null) json_fail('invalid', '유튜브 영상 주소를 알아볼 수 없습니다.', 422);
        json_out(['id' => $id, 'title' => youtube_title($id), 'thumb' => youtube_thumb($id)]);
    }

    // 저장공간 관리 (관리자)
    if (str_starts_with($route, '/storage')) {
        api_admin();
        if ($route === '/storage' && $method === 'GET') json_out(storage_summary());
        if ($route === '/storage/files' && $method === 'GET') {
            json_out(storage_big_files(in_str($_GET, 'kind', 10), in_int($_GET, 'board'), max(1, in_int($_GET, 'page', 1))));
        }
        if ($route === '/storage/scan' && $method === 'GET') json_out(storage_scan());
        if ($route === '/storage/clean' && $method === 'POST') {
            $b = body();
            $list = fn(string $k) => is_array($b[$k] ?? null) ? array_slice($b[$k], 0, 2000) : [];
            $r = storage_clean($list('unused'), $list('orphans'), $list('missing'));
            audit('저장공간 정리', '', "쓰지 않는 사진 {$r['unused']}, 고아 파일 {$r['orphans']}, 빈 기록 {$r['missing']}, " . round($r['bytes'] / 1048576, 1) . 'MB', $me['id']);
            json_out($r + ['summary' => storage_summary()]);
        }
        if ($route === '/storage/empty-trash' && $method === 'POST') {
            $before = storage_used();
            $n = trash_purge(true);
            audit('휴지통 비우기', '', "글 $n", $me['id']);
            json_out(['posts' => $n, 'bytes' => $before - storage_used(), 'summary' => storage_summary()]);
        }
    }

    // 관리 기록 (관리자): 게시판·권한·글 지우기 같은 관리 작업
    if ($route === '/log' && $method === 'GET') {
        api_admin();
        $per = 50;
        $page = max(1, in_int($_GET, 'page', 1));
        $total = (int)val('SELECT COUNT(*) FROM ' . t('log'));
        $pages = max(1, (int)ceil($total / $per));
        $page = min($page, $pages);
        $items = rows('SELECT l.id, l.account_id, u.name, l.action, l.target, l.detail, l.ip, l.created_at FROM ' . t('log') . ' l LEFT JOIN ' . t('users')
            . " u ON u.account_id = l.account_id ORDER BY l.id DESC LIMIT $per OFFSET " . (($page - 1) * $per));
        json_out(['items' => $items, 'total' => $total, 'page' => $page, 'pages' => $pages]);
    }

    // 설정 (관리자)
    if ($route === '/settings') {
        api_admin();
        if ($method === 'PUT') {
            if ($err = settings_update(body())) json_fail('invalid', $err, 422);
            audit('설정 바꾸기', '', implode(',', array_keys(body())), $me['id']);
        }
        if (in_array($method, ['GET', 'PUT'], true)) json_out(array_intersect_key(settings_all(), RB_DEFAULT_SETTINGS) + ['upload_limit' => upload_limit(), 'fonts' => rb_font_list()]);
    }

    json_fail('not_found', '없는 주소입니다.', 404);
} catch (Throwable $e) {
    error_log('[raju-board] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    json_fail('server', '서버에서 문제가 생겼습니다. 잠시 뒤 다시 시도해 주세요.', 500);
}
