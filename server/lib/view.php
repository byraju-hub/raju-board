<?php
declare(strict_types=1);

namespace RajuBoard;

require_once __DIR__ . '/icons.php';

// 방문자 화면 그리기. views/ 의 틀 파일에 값을 넘겨 HTML 을 만들고, 사이트 틀(layout) 안에 넣어 보낸다.
//
// 사이트 틀 파일(설정의 layout)이 받는 값:
//   $rb_title    문서 제목
//   $rb_head     <head> 에 넣을 것 (설명, 미리보기 og 태그, 게시판 CSS)
//   $rb_content  본문 HTML
//   $rb_user     로그인한 사람 (['name' => …] 또는 null)
//   $rb_auth     로그인/로그아웃 HTML 조각 (머리글에 그대로 넣으면 됨)
//   $rb_boards   읽을 수 있는 게시판 목록 (메뉴를 만들 때)
//   $rb_board    지금 게시판 (없으면 null)
//   $rb_mode     '' 또는 'write'(글쓰기·고치기 화면: 넓게 쓰고 왼쪽 하위 메뉴는 빼도 된다)

/** views/{name}.php 를 그려 문자열로 */
function rb_view(string $name, array $vars = []): string
{
    $file = RB_ROOT . '/views/' . basename($name) . '.php';
    extract($vars, EXTR_SKIP);
    ob_start();
    require $file;
    return (string)ob_get_clean();
}

/** 화면 하나를 틀에 넣어 보내고 끝낸다. $meta: description, image, type, board, noindex, status, mode, feed(RSS 주소) */
function rb_page(string $title, string $content, array $meta = []): never
{
    $user = current_user();
    $board = $meta['board'] ?? null;
    $self = rb_abs_url((string)($_SERVER['REQUEST_URI'] ?? '/'));
    $head = '<link rel="stylesheet" href="' . e(rb_url('assets/board.css')) . '?v=' . e(RB_VERSION . '.' . (int)@filemtime(RB_ROOT . '/assets/board.css')) . '">' . "\n";
    // 관리 화면에서 정한 포인트 색. 사이트 CSS 가 이 뒤에 --rb-accent 를 정하면 사이트 쪽이 이긴다.
    $ac = rb_accent();
    if ($ac['custom']) $head .= '<style>:root{--rb-accent:' . $ac['accent'] . ';--rb-accent-ink:' . $ac['ink'] . ';--rb-accent-text:' . $ac['text'] . '}</style>' . "\n";
    // 관리 화면에서 정한 글꼴 (사이트 CSS 의 --rb-font 가 뒤에 오면 사이트 쪽이 이긴다)
    $head .= rb_font_head();
    if (!empty($meta['description'])) $head .= '<meta name="description" content="' . e(mb_substr((string)$meta['description'], 0, 160)) . '">' . "\n";
    if (!empty($meta['feed'])) $head .= '<link rel="alternate" type="application/rss+xml" title="' . e($title) . '" href="' . e((string)$meta['feed']) . '">' . "\n";
    if (!empty($meta['noindex'])) $head .= '<meta name="robots" content="noindex">' . "\n";
    $og = ['og:type' => $meta['type'] ?? 'website', 'og:title' => $title, 'og:url' => $self];
    if (!empty($meta['description'])) $og['og:description'] = mb_substr((string)$meta['description'], 0, 200);
    if (!empty($meta['image'])) $og['og:image'] = rb_abs_url((string)$meta['image']);
    if ((string)setting('site_name') !== '') $og['og:site_name'] = (string)setting('site_name');
    foreach ($og as $k => $v) $head .= '<meta property="' . e($k) . '" content="' . e($v) . '">' . "\n";

    $vars = [
        'rb_title' => $title, 'rb_head' => $head, 'rb_content' => $content, 'rb_user' => $user,
        'rb_auth' => rb_auth_links($user), 'rb_board' => $board, 'rb_mode' => (string)($meta['mode'] ?? ''),
        'rb_boards' => array_values(array_filter(boards_all(true), fn($b) => can_read($b, $user))),
    ];
    // 화면을 보내는 동안 세션 파일 잠금을 풀어 같은 사람의 다른 요청(사진 여러 장 등)이 줄 서지 않게 한다
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    http_response_code((int)($meta['status'] ?? 200));
    header('Content-Type: text/html; charset=utf-8');
    header($user ? 'Cache-Control: private, no-store' : 'Cache-Control: no-cache');
    $layout = (string)(rb_config()['layout'] ?? '');
    if ($layout !== '' && !preg_match('#^(/|[A-Za-z]:[\\\\/])#', $layout)) $layout = dirname(RB_ROOT) . '/' . $layout; // 사이트 폴더 기준 상대 경로
    $file = $layout !== '' && is_file($layout) ? $layout : RB_ROOT . '/views/layout.php';
    (function () use ($file, $vars) {
        extract($vars);
        require $file;
    })();
    exit;
}

/** 안내 화면 (없는 글, 권한 없음 …) */
function rb_message(string $title, string $message, int $status = 200, array $opt = []): never
{
    rb_page($title, rb_view('message', ['title' => $title, 'message' => $message, 'login' => !empty($opt['login']), 'status' => $status]), ['status' => $status, 'noindex' => true]);
}

/** 데이터베이스까지 막혔을 때의 비상 안내 화면 (설정·사이트 틀·DB 를 쓰지 않는다) */
function rb_fatal_page(string $title, string $message, int $status = 500): never
{
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo '<!DOCTYPE html><html lang="ko"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>'
        . e($title) . '</title><style>body{margin:0;min-height:100vh;display:grid;place-items:center;font:16px/1.6 "Pretendard Variable",Pretendard,"Apple SD Gothic Neo","Malgun Gothic",system-ui,sans-serif;color:#172033;background:#fff}'
        . 'main{max-width:420px;padding:24px;text-align:center}h1{font-size:22px;margin:0 0 8px}p{color:#465067;margin:0 0 20px}a{color:#2f4a8a}</style></head><body><main><h1>'
        . e($title) . '</h1><p>' . e($message) . '</p><a href="' . e(rb_url('')) . '">처음으로</a></main></body></html>';
    exit;
}

/** 머리글의 로그인 / ○○○님 · 로그아웃 */
function rb_auth_links(?array $user): string
{
    $here = (string)($_SERVER['REQUEST_URI'] ?? rb_url(''));
    if (!$user) return '<a class="rb-login" href="' . e(rb_url('login', ['r' => $here])) . '">' . icon('log-in') . '로그인</a>';
    // 관리 화면에서 할 일이 있는 사람(관리자, 어느 게시판의 작성자·편집자)에게는 이름이 관리 화면 링크가 된다
    $me = icon('circle-user-round') . e($user['name']) . '님';
    $me = can_manage_any($user)
        ? '<a class="rb-me" href="' . e(rb_url('admin/')) . '" title="게시판 관리">' . $me . icon('settings', 'rb-admin') . '</a>'
        : '<span class="rb-me">' . $me . '</span>';
    return $me
        . '<form class="rb-logout" method="post" action="' . e(rb_url('logout')) . '"><input type="hidden" name="csrf" value="' . e(csrf_token()) . '">'
        . '<input type="hidden" name="r" value="' . e($here) . '"><button type="submit">' . icon('log-out') . '로그아웃</button></form>';
}

/** 사이트 주소를 붙인 절대 주소 (미리보기 og 태그용) */
function rb_abs_url(string $path): string
{
    if (preg_match('#^https?://#i', $path)) return $path;
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    if (!preg_match('/^[A-Za-z0-9.\-:\[\]]+$/', $host)) $host = 'localhost';
    return (rb_is_https() || (rb_config()['force_https'] ?? false) ? 'https://' : 'http://') . $host . $path;
}

/** 날짜 표시: 오늘이면 시각, 올해면 월.일, 아니면 연.월.일 */
function rb_date(?string $dt, bool $long = false): string
{
    if (!$dt) return '';
    $t = strtotime($dt);
    if ($long) return date('Y.m.d H:i', $t);
    if (date('Y-m-d', $t) === date('Y-m-d')) return date('H:i', $t);
    return date('Y.m.d', $t);
}

function rb_size(int $bytes): string
{
    if ($bytes >= 1 << 30) return round($bytes / (1 << 30), 1) . 'GB';
    if ($bytes >= 1 << 20) return round($bytes / (1 << 20), 1) . 'MB';
    if ($bytes >= 1 << 10) return round($bytes / (1 << 10)) . 'KB';
    return $bytes . 'B';
}

/** 쪽 번호 */
function rb_pager(int $page, int $pages, array $query): string
{
    if ($pages <= 1) return '';
    $from = max(1, $page - 4);
    $to = min($pages, $from + 9);
    $from = max(1, $to - 9);
    $link = fn(int $p, string $label, string $cls = '') => '<a class="' . $cls . '" href="?' . e(http_build_query(array_filter($query + ['page' => $p > 1 ? $p : null]))) . '">' . $label . '</a>';
    $h = '<nav class="rb-pager" aria-label="쪽 이동">';
    if ($page > 1) $h .= $link($page - 1, icon('chevron-left') . '<span class="rb-sr">이전 쪽</span>', 'prev');
    for ($p = $from; $p <= $to; $p++) $h .= $p === $page ? '<strong aria-current="page">' . $p . '</strong>' : $link($p, (string)$p);
    if ($page < $pages) $h .= $link($page + 1, '<span class="rb-sr">다음 쪽</span>' . icon('chevron-right'), 'next');
    return $h . '</nav>';
}
