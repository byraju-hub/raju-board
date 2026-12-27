<?php
declare(strict_types=1);

namespace RajuBoard;
use Throwable, RajuAuthClient;

// 방문자 화면의 입구. 주소:
//   /board/                 게시판 목록
//   /board/{게시판}          글 목록 (?page=, ?q=)
//   /board/{게시판}/{번호}    글 보기
//   /board/{게시판}/{번호}/preview  저장하지 않은 내용 미리 보기 (편집기가 POST 로 보냄)
//   /board/file/{번호}       비공개 사진·첨부 내려받기 (?s=thumb)
//   /board/{게시판}/write[/{번호}]  글쓰기·고치기 (사이트 틀 안의 편집기)
//   /board/{게시판}/feed      RSS, /board/sitemap.xml 사이트맵 (공개 게시판만)
//   /board/login, /board/logout
// 화면 틀은 사이트가 준 layout 파일(설정의 layout)을 쓰고, 없으면 views/layout.php.

require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/view.php';
require __DIR__ . '/lib/feed.php';

if (!rb_installed()) {
    header('Location: install/', true, 302);
    exit;
}
rb_force_https();
rb_security_headers();
// 휴지통 기한 지난 글 정리: 하루 한 번, 화면을 다 보낸 뒤에 (관리자가 들어오지 않아도 돌도록)
register_shutdown_function(function () {
    try {
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        trash_purge();
    } catch (Throwable) {
    }
});

$path = rawurldecode((string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH));
$base = rb_base();
$route = str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;
$parts = array_values(array_filter(explode('/', $route), fn($s) => $s !== ''));

try {
    // 로그인: raju-auth 로 보냈다가 돌아온다
    if ($parts === ['login']) {
        $r = (string)($_GET['r'] ?? '');
        header('Location: ' . ra()->loginUrl(RajuAuthClient::isSafePath($r) ? $r : rb_url('')), true, 303);
        exit;
    }
    // 로그아웃: 이 프로그램의 세션을 지우고 raju-auth 로그아웃(모든 프로그램)으로
    if ($parts === ['logout'] && req_method() === 'POST') {
        $next = (string)($_POST['r'] ?? '');
        if (session_resume()) {
            if (!csrf_valid($_POST['csrf'] ?? null)) rb_message('화면이 오래되었습니다', '새로고침한 뒤 다시 로그아웃해 주세요.', 403);
            $_SESSION = [];
            session_destroy();
        }
        header('Location: ' . ra()->logoutUrl() . (RajuAuthClient::isSafePath($next) ? '&next=' . rawurlencode($next) : ''), true, 303);
        exit;
    }
    // 파일
    if (count($parts) === 2 && $parts[0] === 'file' && ctype_digit($parts[1])) {
        $f = file_get((int)$parts[1]);
        $p = $f && $f['post_id'] ? post_get($f['post_id']) : null;
        $b = $p ? board_by_id($p['board_id']) : null;
        if (!$f || !$p || !$b || $f['deleted_at'] !== null) rb_message('파일이 없습니다', '지워졌거나 잘못된 주소입니다.', 404);
        $user = current_user();
        $ok = (can_read($b, $user) && (post_visible($p) || can_edit_post($b, $p, $user) || in_array(board_role($b, $user), ['admin', 'editor'], true)))
            || file_lent_visible($f, $p, $user);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close(); // 파일을 보내는 동안 같은 사람의 다른 요청을 막지 않는다
        if (!$ok) {
            if (!$user) {
                header('Location: ' . rb_url('login', ['r' => $_SERVER['REQUEST_URI'] ?? '']), true, 303);
                exit;
            }
            rb_message('볼 수 없는 파일입니다', '이 파일을 볼 권한이 없습니다.', 403);
        }
        $thumb = ($_GET['s'] ?? '') === 'thumb';
        // 공개 사진은 attach 주소로 넘긴다 (본문의 /board/file/{번호} 주소가 바로 열리도록)
        if ($f['kind'] === 'image' && $f['area'] === 'pub' && post_visible($p)) {
            header('Cache-Control: public, max-age=300');
            header('Location: ' . file_url($f, $thumb ? 'thumb' : 'large'), true, 302);
            exit;
        }
        file_send($f, $thumb);
    }

    // 검색 엔진·구독용: 공개 게시판만 (로그인과 상관없다)
    if ($parts === ['sitemap.xml']) rb_sitemap();
    if (count($parts) === 2 && $parts[1] === 'feed') {
        $fb = board_by_slug($parts[0]);
        if (!$fb) rb_message('게시판이 없습니다', '주소를 확인해 주세요.', 404);
        rb_feed($fb);
    }

    auto_enter(); // raju-auth 에 로그인한 브라우저면 [로그인]을 누르지 않아도 들어오게
    $user = current_user();

    // 게시판 목록
    if (!$parts) {
        $boards = array_values(array_filter(boards_all(true), fn($b) => can_read($b, $user)));
        rb_page((string)setting('site_name') ?: '게시판', rb_view('home', ['boards' => $boards]));
    }

    $board = board_by_slug($parts[0]);
    if (!$board || (!$board['enabled'] && !($user['is_admin'] ?? false))) rb_message('게시판이 없습니다', '주소를 확인해 주세요.', 404);
    if (!can_read($board, $user)) {
        if (!$user) rb_message($board['name'], '로그인한 뒤 볼 수 있는 게시판입니다.', 401, ['login' => true]);
        $why = $board['read_level'] === 'member' ? '교인 확인을 마친 계정만 볼 수 있는 게시판입니다.' : '이 게시판을 볼 권한이 없습니다.';
        rb_message($board['name'], $why, 403);
    }

    // 글 목록
    if (count($parts) === 1) {
        $search = in_str($_GET, 'q', 50);
        $list = posts_public_list($board, max(1, in_int($_GET, 'page', 1)), $search);
        $covers = files_by_ids(array_filter(array_column([...$list['pinned'], ...$list['items']], 'cover_file_id')));
        $desc = $board['description'] !== '' ? $board['description'] : $board['name'];
        rb_page($board['name'], rb_view('list', ['board' => $board, 'list' => $list, 'search' => $search, 'covers' => $covers, 'user' => $user]),
            ['description' => $desc, 'board' => $board, 'feed' => board_is_public($board) ? rb_url($board['slug'] . '/feed') : null]);
    }

    // 글쓰기·고치기: 사이트 머리글·바닥글 안에서 관리 화면의 편집기를 연다
    if (($parts[1] ?? '') === 'write' && (count($parts) === 2 || (count($parts) === 3 && ctype_digit($parts[2])))) {
        if (!$user) {
            header('Location: ' . rb_url('login', ['r' => $_SERVER['REQUEST_URI'] ?? '']), true, 303);
            exit;
        }
        $wp = null;
        if (count($parts) === 3) {
            $wp = post_get((int)$parts[2]);
            if (!$wp || $wp['board_id'] !== $board['id']) rb_message('글이 없습니다', '지워졌거나 잘못된 주소입니다.', 404);
            if (!can_edit_post($board, $wp, $user)) rb_message('고칠 수 없는 글입니다', '이 글을 고칠 권한이 없습니다.', 403);
        } elseif (!can_write($board, $user)) {
            rb_message('글을 쓸 수 없습니다', '이 게시판에 글을 쓸 권한이 없습니다.', 403);
        }
        // 편집기(관리 API)는 보안 수준 2(최근 비밀번호 확인)가 필요하다. 모자라면 여기서 먼저 확인 화면으로 보내고, 확인한 뒤 이 주소로 돌아온다.
        // (편집기 안에서 알게 되면 바깥 화면을 다시 여는데, 이 확인이 없으면 같은 화면이 끝없이 다시 열린다)
        $lv = auth_check(RB_ADMIN_LEVEL, (string)($_SERVER['REQUEST_URI'] ?? ''));
        if (!$lv['ok']) {
            if ($lv['reason'] === 'forbidden') rb_message('글을 쓸 수 없습니다', (string)$lv['message'], 403);
            header('Cache-Control: no-store');
            header('Location: ' . $lv['url'], true, 303);
            exit;
        }
        rb_page(($wp ? '글 고치기' : '글쓰기') . ' - ' . $board['name'], rb_view('write', ['board' => $board, 'post' => $wp]),
            ['board' => $board, 'noindex' => true, 'mode' => 'write']);
    }

    // 저장하지 않은 내용 미리 보기: 편집기의 내용을 받아 글 보기 화면으로 그리기만 하고 저장하지 않는다
    if (count($parts) === 3 && ctype_digit($parts[1]) && $parts[2] === 'preview') {
        $p = post_get((int)$parts[1]);
        if (!$p || $p['board_id'] !== $board['id'] || !can_edit_post($board, $p, $user)) rb_message('글이 없습니다', '지워졌거나 볼 수 없는 글입니다.', 404);
        if (req_method() !== 'POST') { // 주소만 다시 연 경우
            header('Location: ' . rb_url($board['slug'] . '/' . $p['id']), true, 303);
            exit;
        }
        if (!csrf_valid($_POST['csrf'] ?? null)) rb_message('화면이 오래되었습니다', '편집기를 새로고침한 뒤 다시 미리 보기를 눌러 주세요.', 403);
        $p['title'] = in_str($_POST, 'title', 200);
        $p['author_name'] = in_str($_POST, 'author_name', 50) ?: $p['author_name'];
        $p['body'] = rb_body_direct_images(rb_body_drop_missing(rb_sanitize_html(rb_body_file_links(substr((string)($_POST['body'] ?? ''), 0, 2_000_000)))));
        if ($board['kind'] === 'video') {
            $p['video_id'] = youtube_id(in_str($_POST, 'video_url', 300));
            $p['video_title'] = in_str($_POST, 'video_title', 200);
        }
        $files = files_of_post($p['id']);
        header('Cache-Control: no-store');
        rb_page('미리 보기 - ' . $board['name'], rb_view('post', [
            'board' => $board, 'post' => $p, 'preview' => true, 'unsaved' => true, 'user' => $user,
            'images' => array_values(array_filter($files, fn($f) => $f['kind'] === 'image')),
            'attach' => array_values(array_filter($files, fn($f) => $f['kind'] === 'file')),
            'nav' => ['prev' => null, 'next' => null], 'can_edit' => false,
        ]), ['board' => $board, 'noindex' => true]);
    }

    // 글 보기
    if (count($parts) === 2 && ctype_digit($parts[1])) {
        $p = post_get((int)$parts[1]);
        if (!$p || $p['board_id'] !== $board['id']) rb_message('글이 없습니다', '지워졌거나 잘못된 주소입니다.', 404);
        $preview = !post_visible($p);
        if ($preview && !(can_edit_post($board, $p, $user) || in_array(board_role($board, $user), ['admin', 'editor'], true))) {
            rb_message('글이 없습니다', '지워졌거나 아직 게시되지 않은 글입니다.', 404);
        }
        $p['body'] = rb_body_drop_missing(rb_body_file_links((string)$p['body']));
        if (!$preview) {
            post_count_view($p);
            $p['body'] = rb_body_direct_images((string)$p['body']); // 공개 사진은 바로 열리는 주소로 (사진마다 PHP 를 거치지 않게)
        }
        $files = files_of_post($p['id']);
        $images = array_values(array_filter($files, fn($f) => $f['kind'] === 'image'));
        $attach = array_values(array_filter($files, fn($f) => $f['kind'] === 'file'));
        $cover = $p['cover_file_id'] ? file_get($p['cover_file_id']) : null;
        $ogImage = $cover && $cover['area'] === 'pub' ? file_url($cover) : ($p['video_id'] ? youtube_thumb($p['video_id']) : null);
        rb_page($p['title'] . ' - ' . $board['name'], rb_view('post', [
            'board' => $board, 'post' => $p, 'images' => $images, 'attach' => $attach, 'preview' => $preview, 'user' => $user,
            'nav' => $preview ? ['prev' => null, 'next' => null] : post_neighbors($p), 'can_edit' => can_edit_post($board, $p, $user),
        ]), ['description' => $p['excerpt'] ?: $board['name'], 'image' => $ogImage, 'type' => 'article', 'board' => $board, 'noindex' => $preview || !board_is_public($board)]);
    }

    rb_message('없는 주소입니다', '주소를 확인해 주세요.', 404);
} catch (Throwable $e) {
    error_log('[raju-board] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    try {
        rb_message('잠시 문제가 생겼습니다', '잠시 뒤 다시 열어 주세요.', 500);
    } catch (Throwable) {
        rb_fatal_page('잠시 문제가 생겼습니다', '잠시 뒤 다시 열어 주세요.'); // 안내 화면을 그리다 또 실패(데이터베이스가 막힌 경우)
    }
}
