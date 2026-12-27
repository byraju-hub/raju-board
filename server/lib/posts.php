<?php
declare(strict_types=1);

namespace RajuBoard;
use DateTimeImmutable;

// 글. 상태(status)는 draft 임시 저장 / published 게시. 게시 시각(published_at)이 미래면 예약 게시이고,
// 그 시각이 지나면 조회 조건만으로 보이기 시작한다(예약 작업이 필요 없다). 지운 글은 deleted_at 이 있는 휴지통 글이다.

/** 방문자에게 보이는 글의 조건 (별칭 p) */
const RB_POST_VISIBLE = "p.status = 'published' AND p.deleted_at IS NULL AND p.published_at <= NOW()";
/** 아무것도 쓰지 않은 새 글의 조건 (별칭 p). 글쓰기를 열기만 해도 생기므로 목록과 글 수에서 뺀다. 하루 뒤 trash_purge 가 지운다 */
const RB_POST_UNTOUCHED = "(p.status = 'draft' AND p.deleted_at IS NULL AND p.published_at IS NULL AND p.title = '' AND p.body IN ('', '<p></p>') AND p.video_id IS NULL
    AND NOT EXISTS (SELECT 1 FROM " . RB_PREFIX . "files uf WHERE uf.post_id = p.id))";
/** 상단 고정이 살아 있는 조건 */
const RB_POST_PINNED = '(p.pinned = 1 AND (p.pinned_until IS NULL OR p.pinned_until > NOW()))';

/** 표 변경 002(본문 글자 칸 plain)가 적용됐는가. 새 파일을 올린 뒤 갱신 화면을 열기 전에도 글 저장·목록이 멈추지 않게 한다. */
function rb_has_plain(): bool
{
    static $has = null;
    return $has ??= (bool)val("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE table_schema = DATABASE() AND table_name = 'rb_posts' AND column_name = 'plain'");
}

function post_get(int $id): ?array
{
    return $id > 0 ? post_decode(row('SELECT * FROM ' . t('posts') . ' WHERE id = ?', [$id])) : null;
}

function post_decode(?array $p): ?array
{
    if (!$p) return null;
    foreach (['id', 'board_id', 'account_id', 'views', 'pinned', 'cover_file_id', 'comment_count'] as $k) {
        if (array_key_exists($k, $p) && $p[$k] !== null) $p[$k] = (int)$p[$k];
    }
    return $p;
}

/** 방문자에게 보이는 글인가 */
function post_visible(array $p): bool
{
    return $p['status'] === 'published' && $p['deleted_at'] === null && $p['published_at'] !== null && strtotime($p['published_at']) <= time();
}

/** 상단 고정이 살아 있는가 */
function post_pinned(array $p): bool
{
    return (int)$p['pinned'] === 1 && ($p['pinned_until'] === null || strtotime($p['pinned_until']) > time());
}

/**
 * 방문자 화면의 목록. 첫 쪽에는 상단 고정 글을 따로 돌려준다.
 * @return array{pinned: array, items: array, total: int, page: int, pages: int}
 */
function posts_public_list(array $board, int $page = 1, string $search = ''): array
{
    $per = $board['per_page'];
    $where = 'p.board_id = ? AND ' . RB_POST_VISIBLE;
    $args = [$board['id']];
    if ($search !== '') {
        $where .= ' AND (p.title LIKE ? OR p.' . (rb_has_plain() ? 'plain' : 'excerpt') . ' LIKE ?)'; // 본문 전체 글자(plain)까지 찾는다 (표 변경 전에는 요약)
        $like = '%' . addcslashes($search, '\\%_') . '%';
        array_push($args, $like, $like);
    }
    // 첨부파일 수 (목록의 클립 표시)
    $sel = "SELECT p.*, (SELECT COUNT(*) FROM " . t('files') . " f WHERE f.post_id = p.id AND f.kind = 'file' AND f.deleted_at IS NULL) AS file_count FROM ";
    $pinned = [];
    if ($search === '' && $page === 1) {
        $pinned = rows($sel . t('posts') . " p WHERE $where AND " . RB_POST_PINNED . ' ORDER BY p.published_at DESC LIMIT 20', $args);
    }
    $listWhere = $search === '' ? "$where AND NOT " . RB_POST_PINNED : $where; // 고정 글은 목록에서 한 번만
    $total = (int)val('SELECT COUNT(*) FROM ' . t('posts') . " p WHERE $listWhere", $args);
    $pages = max(1, (int)ceil($total / $per));
    $page = max(1, min($page, $pages));
    $items = rows($sel . t('posts') . " p WHERE $listWhere ORDER BY p.published_at DESC, p.id DESC LIMIT $per OFFSET " . (($page - 1) * $per), $args);
    // 목록 위의 "글 N개": 어느 쪽이든 같은 수 (고정 글 포함)
    $count = $search === '' ? $total + (int)val('SELECT COUNT(*) FROM ' . t('posts') . " p WHERE $where AND " . RB_POST_PINNED, $args) : $total;
    return ['pinned' => array_map(post_decode(...), $pinned), 'items' => array_map(post_decode(...), $items), 'total' => $total, 'count' => $count, 'page' => $page, 'pages' => $pages];
}

/** 이전 글·다음 글 (같은 게시판, 보이는 글만) */
function post_neighbors(array $p): array
{
    $base = 'SELECT p.id, p.title FROM ' . t('posts') . ' p WHERE p.board_id = ? AND ' . RB_POST_VISIBLE;
    $prev = row("$base AND (p.published_at < ? OR (p.published_at = ? AND p.id < ?)) ORDER BY p.published_at DESC, p.id DESC LIMIT 1", [$p['board_id'], $p['published_at'], $p['published_at'], $p['id']]);
    $next = row("$base AND (p.published_at > ? OR (p.published_at = ? AND p.id > ?)) ORDER BY p.published_at ASC, p.id ASC LIMIT 1", [$p['board_id'], $p['published_at'], $p['published_at'], $p['id']]);
    return ['prev' => $prev, 'next' => $next];
}

/**
 * 조회수. 검색 로봇·미리보기 가져가기는 세지 않는다. 로그인한 사람은 세션에서, 로그인하지 않은 방문자는 하루짜리 쿠키(rb_v)로
 * 같은 글을 한 번만 센다 (쿠키를 못 쓰는 브라우저는 매번 센다).
 */
function post_count_view(array $p): void
{
    if (req_method() !== 'GET') return;
    $ua = strtolower((string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
    if ($ua !== '' && preg_match('/bot|crawl|spider|slurp|preview|scrap|facebookexternalhit|headless|monitor/', $ua)) return;
    if (session_status() === PHP_SESSION_ACTIVE) {
        $seen = $_SESSION['rb_viewed'] ?? [];
        if (in_array($p['id'], $seen, true)) return;
        $seen[] = $p['id'];
        $_SESSION['rb_viewed'] = array_slice($seen, -200);
    } else {
        $seen = array_values(array_filter(array_map('intval', explode(',', substr((string)($_COOKIE['rb_v'] ?? ''), 0, 400)))));
        if (in_array($p['id'], $seen, true)) return;
        $seen[] = $p['id'];
        if (!headers_sent()) setcookie('rb_v', implode(',', array_slice($seen, -50)), ['expires' => time() + 86400, 'path' => rb_base() . '/', 'secure' => rb_is_https(), 'httponly' => true, 'samesite' => 'Lax']);
    }
    q('UPDATE ' . t('posts') . ' SET views = views + 1 WHERE id = ?', [$p['id']]);
}

/**
 * 관리 화면의 글 목록. 작성자는 자기 임시 저장 글만, 편집자 이상은 모든 글을 본다.
 * $status: all 게시·예약·임시 / published 게시 중 / scheduled 예약 / draft 임시 저장 / trash 휴지통
 */
function posts_admin_list(array $user, ?array $board, string $status = 'all', int $page = 1, string $search = '', int $per = 30): array
{
    $where = ['1 = 1'];
    $args = [];
    if ($board) {
        $where[] = 'p.board_id = ?';
        $args[] = $board['id'];
    }
    if (!$user['is_admin']) {
        // 역할이 있는 게시판만. 작성자는 남의 임시 저장·휴지통 글을 보지 않는다.
        $where[] = 'EXISTS (SELECT 1 FROM ' . t('board_members') . " m WHERE m.board_id = p.board_id AND m.account_id = ? AND m.role IN ('writer','editor')
            AND (m.role = 'editor' OR p.account_id = m.account_id OR (p.status = 'published' AND p.deleted_at IS NULL)))";
        $args[] = $user['id'];
    }
    $where[] = match ($status) {
        'published' => RB_POST_VISIBLE,
        'scheduled' => "p.status = 'published' AND p.deleted_at IS NULL AND p.published_at > NOW()",
        'draft' => "p.status = 'draft' AND p.deleted_at IS NULL",
        'trash' => 'p.deleted_at IS NOT NULL',
        default => 'p.deleted_at IS NULL',
    };
    if ($status === 'all' || $status === 'draft') $where[] = 'NOT ' . RB_POST_UNTOUCHED;
    if ($search !== '') {
        $where[] = '(p.title LIKE ? OR p.author_name LIKE ?)';
        $like = '%' . addcslashes($search, '\\%_') . '%';
        array_push($args, $like, $like);
    }
    $w = implode(' AND ', $where);
    $total = (int)val('SELECT COUNT(*) FROM ' . t('posts') . " p WHERE $w", $args);
    $pages = max(1, (int)ceil($total / $per));
    $page = max(1, min($page, $pages));
    $order = $status === 'trash' ? 'p.deleted_at DESC' : "IF(p.status = 'draft', p.updated_at, p.published_at) DESC, p.id DESC";
    $items = rows('SELECT p.id, p.board_id, p.account_id, p.author_name, p.title, p.status, p.published_at, p.pinned, p.pinned_until, p.views, p.created_at, p.updated_at, p.deleted_at, p.deleted_by,
        b.name AS board_name, b.slug AS board_slug FROM ' . t('posts') . ' p JOIN ' . t('boards') . " b ON b.id = p.board_id WHERE $w ORDER BY $order LIMIT $per OFFSET " . (($page - 1) * $per), $args);
    $boards = array_column(boards_all(), null, 'id');
    return ['items' => array_map(fn($r) => post_decode($r) + ['state' => post_state($r), 'can_restore' => can_restore_post($boards[(int)$r['board_id']], $r, $user)], $items), 'total' => $total, 'page' => $page, 'pages' => $pages];
}

/** 글의 상태 이름: trash / draft / scheduled / published */
function post_state(array $p): string
{
    if ($p['deleted_at'] !== null) return 'trash';
    if ($p['status'] === 'draft') return 'draft';
    return strtotime((string)$p['published_at']) > time() ? 'scheduled' : 'published';
}

/** 새 글 (편집기를 열 때 임시 저장 글로 먼저 만든다. 사진·첨부는 이 글에 붙는다) */
function post_create(array $board, array $user): array
{
    q('INSERT INTO ' . t('posts') . " (board_id, account_id, author_name, title, body, excerpt, status, updated_by) VALUES (?, ?, ?, '', '', '', 'draft', ?)",
        [$board['id'], $user['id'], $user['name'], $user['id']]);
    return post_get((int)db()->lastInsertId());
}

/** post_save 가 돌려주는 안내: 불러온 뒤 다른 곳에서 먼저 저장됨 */
const RB_CONFLICT = '다른 곳(다른 창이나 다른 사람)에서 이 글이 먼저 바뀌었습니다. 내 내용을 지키려면 "내 내용으로 덮어쓰기"를, 최신 글을 보려면 "최신 글 불러오기"를 눌러 주세요.';

/**
 * 글 저장. $in: title, body, status(draft|published), published_at(빈 값 = 지금), pinned, pinned_until, video_url, cover_file_id, author_name,
 *   base_updated_at(불러온 글의 수정 시각. 그 뒤에 다른 곳에서 저장됐으면 저장하지 않고 RB_CONFLICT)
 * @return array|string 저장한 글, 또는 안내 글
 */
function post_save(array $board, array $post, array $user, array $in): array|string
{
    $set = [];
    if (array_key_exists('title', $in)) $set['title'] = in_str($in, 'title', 200);
    if (array_key_exists('body', $in)) {
        $html = is_string($in['body']) ? $in['body'] : '';
        if (strlen($html) > 2_000_000) return '본문이 너무 깁니다.';
        $set['body'] = rb_sanitize_html(rb_body_file_links($html));
        $plain = rb_plain_text($set['body']);
        if (rb_has_plain()) $set['plain'] = $plain; // 표 변경 002 를 아직 적용하지 않은 서버에서도 저장되게
        $set['excerpt'] = rb_excerpt_of($plain);
    }
    if (array_key_exists('author_name', $in) && in_str($in, 'author_name', 50) !== '' && in_str($in, 'author_name', 50) !== $post['author_name']) {
        if (!can_pin($board, $user)) return '글쓴이 이름은 게시판 편집자만 바꿀 수 있습니다.'; // 예: "교육부" 이름으로 올리기
        $set['author_name'] = in_str($in, 'author_name', 50);
    }
    if ($board['kind'] === 'video' && array_key_exists('video_url', $in)) {
        $url = in_str($in, 'video_url', 300);
        if ($url === '') {
            $set['video_id'] = null;
        } else {
            $vid = youtube_id($url);
            if ($vid === null) return '유튜브 영상 주소를 알아볼 수 없습니다.';
            $set['video_id'] = $vid;
            if ($vid !== $post['video_id'] || array_key_exists('video_title', $in)) $set['video_title'] = in_str($in, 'video_title', 200) ?: (youtube_title($vid) ?? '');
        }
    }
    if (array_key_exists('cover_file_id', $in)) {
        $fid = in_int($in, 'cover_file_id');
        if ($fid && !val('SELECT 1 FROM ' . t('files') . " WHERE id = ? AND post_id = ? AND kind = 'image' AND deleted_at IS NULL", [$fid, $post['id']])) return '대표 사진은 이 글의 사진 중에서 골라 주세요.';
        $set['cover_file_id'] = $fid ?: null;
    }
    if (array_key_exists('pinned', $in) || array_key_exists('pinned_until', $in)) {
        if (!can_pin($board, $user)) return '상단 고정은 게시판 편집자만 할 수 있습니다.';
        $set['pinned'] = !empty($in['pinned']) ? 1 : 0;
        $until = in_str($in, 'pinned_until', 25);
        $set['pinned_until'] = $set['pinned'] && $until !== '' ? rb_datetime($until) : null;
        if ($until !== '' && $set['pinned'] && $set['pinned_until'] === null) return '고정 기한 형식이 올바르지 않습니다.';
    }
    if (array_key_exists('status', $in)) {
        $status = in_str($in, 'status', 10);
        if (!in_array($status, ['draft', 'published'], true)) return '상태가 올바르지 않습니다.';
        $set['status'] = $status;
    }
    if (array_key_exists('published_at', $in)) {
        $at = in_str($in, 'published_at', 25);
        if ($at === '') $set['published_at'] = null;
        elseif (($set['published_at'] = rb_datetime($at)) === null) return '게시 시각 형식이 올바르지 않습니다.';
    }
    $status = $set['status'] ?? $post['status'];
    if ($status === 'published') {
        $title = $set['title'] ?? $post['title'];
        if ($title === '') return '제목을 적어 주세요.';
        // 게시 시각이 없으면 지금. 처음 게시할 때만 정하고, 이미 게시된 글은 그대로 둔다.
        if (!array_key_exists('published_at', $set) || $set['published_at'] === null) {
            if ($post['published_at'] === null || array_key_exists('published_at', $set)) $set['published_at'] = date('Y-m-d H:i:s');
        }
    }
    if (!$set) return $post;
    // 갤러리가 아니면 대표 사진(미리보기·최근 사진)은 본문의 첫 사진이다. 본문에서 뺀 사진이 대표로 남지 않게 저장할 때마다 다시 정한다
    if ($board['kind'] !== 'gallery' && isset($set['body']) && !isset($set['cover_file_id'])) $set['cover_file_id'] = body_first_image($post['id'], $set['body']);
    $set['updated_by'] = $user['id'];
    // 수정 시각은 저장할 때마다 반드시 커진다(같은 1초 안에 저장해도 1초 뒤로). 그래야 이 값만 비교해도 그 사이 저장된 것을 놓치지 않는다.
    // 비교와 저장을 한 문장으로 해서, 두 사람이 동시에 저장해도 한 사람만 통과한다.
    $base = is_string($in['base_updated_at'] ?? null) ? $in['base_updated_at'] : null;
    $st = q('UPDATE ' . t('posts') . ' SET ' . implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($set)))
        . ', updated_at = GREATEST(NOW(), updated_at + INTERVAL 1 SECOND) WHERE id = ?' . ($base !== null ? ' AND updated_at = ?' : ''),
        [...array_values($set), $post['id'], ...($base !== null ? [$base] : [])]);
    if ($base !== null && $st->rowCount() === 0) return RB_CONFLICT;
    $fresh = post_get($post['id']);
    if ($board['kind'] === 'gallery' && !$fresh['cover_file_id']) post_fix_cover($fresh);
    if (($set['status'] ?? $post['status']) !== $post['status']) files_rearea_board($board, $post['id']); // 게시 ↔ 임시 저장: 사진 위치를 맞춘다
    return post_get($post['id']);
}

/** 본문에 처음 나오는 이 글의 사진 번호 (없으면 null) */
function body_first_image(int $postId, string $body): ?int
{
    if (!preg_match_all('#<img[^>]*\ssrc="' . preg_quote(rb_url('file/'), '#') . '(\d+)"#', $body, $m)) return null;
    $files = files_by_ids($m[1]);
    foreach ($m[1] as $id) {
        $f = $files[(int)$id] ?? null;
        if ($f && $f['kind'] === 'image' && $f['post_id'] === $postId) return $f['id'];
    }
    return null;
}

/** 대표 사진 다시 정하기: 갤러리는 첫 사진, 그 밖에는 본문의 첫 사진 */
function post_fix_cover(array $p): void
{
    $gallery = (board_by_id($p['board_id'])['kind'] ?? '') === 'gallery';
    $fid = !$gallery ? body_first_image($p['id'], (string)$p['body']) : val('SELECT id FROM ' . t('files') . " WHERE post_id = ? AND kind = 'image' AND deleted_at IS NULL ORDER BY sort_order, id LIMIT 1", [$p['id']]);
    q('UPDATE ' . t('posts') . ' SET cover_file_id = ? WHERE id = ?', [$fid ?: null, $p['id']]);
}

function post_trash(array $p, array $user): void
{
    q('UPDATE ' . t('posts') . ' SET deleted_at = NOW(), deleted_by = ? WHERE id = ? AND deleted_at IS NULL', [$user['id'], $p['id']]);
    if ($b = board_by_id($p['board_id'])) files_rearea_board($b, $p['id']); // 휴지통 글의 사진은 바로 열리지 않게
}

function post_restore(array $p): void
{
    q('UPDATE ' . t('posts') . ' SET deleted_at = NULL, deleted_by = NULL WHERE id = ?', [$p['id']]);
    if ($b = board_by_id($p['board_id'])) files_rearea_board($b, $p['id']);
}

/**
 * 아무것도 쓰지 않은 새 글인가: 한 번도 게시한 적 없는 임시 저장 글이고, 제목·본문 글자·본문 사진·영상·파일이 모두 없다.
 * 편집기는 빈 글도 <p></p> 로 보내므로 태그를 빼고 본다.
 */
function post_is_blank(array $p): bool
{
    $body = (string)$p['body'];
    return $p['deleted_at'] === null && $p['status'] === 'draft' && $p['published_at'] === null && trim((string)$p['title']) === ''
        && trim(rb_plain_text($body)) === '' && !preg_match('/<(img|iframe|video)\b/i', $body)
        && (string)($p['video_id'] ?? '') === '' && !val('SELECT 1 FROM ' . t('files') . ' WHERE post_id = ? LIMIT 1', [$p['id']]);
}

/**
 * 완전히 지운다 (파일 포함). 표의 기록은 한 번에(중간에 실패하면 모두 되돌림), 파일은 그 뒤에 지운다.
 * 다른 글이 본문에 가져다 쓰는 사진은 지우지 않고 그 글로 넘긴다.
 */
function post_destroy(array $p): void
{
    $files = [];
    $heirs = []; // 사진 번호 => 넘겨받을 글
    foreach (rows('SELECT * FROM ' . t('files') . ' WHERE post_id = ?', [$p['id']]) as $f) {
        $f = file_decode($f);
        $to = file_borrowers($f, $p)[0] ?? null;
        if ($to) $heirs[$f['id']] = $to;
        else $files[] = $f;
    }
    rb_tx(function () use ($p, $heirs) {
        foreach ($heirs as $fid => $to) q('UPDATE ' . t('files') . ' SET post_id = ?, board_id = ? WHERE id = ?', [$to['id'], $to['board_id'], $fid]);
        q('DELETE FROM ' . t('files') . ' WHERE post_id = ?', [$p['id']]);
        q('DELETE FROM ' . t('comments') . ' WHERE post_id = ?', [$p['id']]);
        q('DELETE FROM ' . t('posts') . ' WHERE id = ?', [$p['id']]);
    });
    foreach ($files as $f) file_unlink($f);
    foreach (array_column($heirs, null, 'id') as $to) {
        if ($b = board_by_id($to['board_id'])) files_rearea_board($b, $to['id']); // 넘겨받은 글에 맞는 곳(pub/prv)으로
    }
}

/**
 * 휴지통 기한이 지난 글과, 하루 넘게 손대지 않은 빈 임시 글을 지운다. 하루에 한 번만 실제로 한다 (예약 작업이 없는 호스팅용).
 * @return int 지운 글 수
 */
function trash_purge(bool $force = false): int
{
    $today = date('Y-m-d');
    if (!$force && rb_meta('last_purge') === $today) return 0;
    rb_meta_set('last_purge', $today);
    $days = (int)setting('trash_days');
    $old = rows('SELECT * FROM ' . t('posts') . ' WHERE ' . ($force ? 'deleted_at IS NOT NULL' : "deleted_at < NOW() - INTERVAL $days DAY"));
    // 하루 넘게 손대지 않은 빈 새 글 (나올 때 지우지 못한 것: 창이 갑자기 닫힌 경우 등)
    $empty = array_values(array_filter(array_map(post_decode(...), rows('SELECT p.* FROM ' . t('posts') . " p WHERE p.status = 'draft' AND p.deleted_at IS NULL
        AND p.published_at IS NULL AND p.title = '' AND p.updated_at < NOW() - INTERVAL 1 DAY LIMIT 500")), post_is_blank(...)));
    foreach ([...$old, ...$empty] as $p) post_destroy(post_decode($p));
    return count($old) + count($empty);
}

/** 관리 화면에 보낼 글 전체 */
function post_payload(array $p, array $board, array $user): array
{
    $files = files_of_post($p['id']);
    return [
        'id' => $p['id'], 'board_id' => $p['board_id'], 'account_id' => $p['account_id'], 'author_name' => $p['author_name'], 'title' => $p['title'], 'body' => rb_body_drop_missing((string)$p['body']),
        'status' => $p['status'], 'state' => post_state($p), 'published_at' => $p['published_at'], 'pinned' => (bool)$p['pinned'], 'pinned_until' => $p['pinned_until'],
        'video_id' => $p['video_id'], 'video_title' => $p['video_title'], 'cover_file_id' => $p['cover_file_id'], 'views' => $p['views'],
        'created_at' => $p['created_at'], 'updated_at' => $p['updated_at'], 'deleted_at' => $p['deleted_at'],
        'url' => rb_url($board['slug'] . '/' . $p['id']),
        'can_edit' => can_edit_post($board, $p, $user), 'can_restore' => can_restore_post($board, $p, $user), 'can_pin' => can_pin($board, $user),
        'images' => array_values(array_filter($files, fn($f) => $f['kind'] === 'image')),
        'files' => array_values(array_filter($files, fn($f) => $f['kind'] === 'file')),
    ];
}

/** 본문 HTML 에서 태그를 뺀 전체 글자 (찾기용, 최대 20만 자) */
function rb_plain_text(string $html): string
{
    $t = html_entity_decode(strip_tags(preg_replace('#<(br|/p|/h[1-6]|/li|/blockquote|/tr|/t[dh])\b[^>]*>#i', ' ', $html) ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return mb_substr(trim(preg_replace('/\s+/u', ' ', $t) ?? ''), 0, 200000);
}

/** 글자에서 목록·미리보기용 요약 (200자) */
function rb_excerpt_of(string $plain): string
{
    return mb_strlen($plain) > 200 ? mb_substr($plain, 0, 199) . '…' : $plain;
}

/** 본문 HTML 에서 목록·미리보기용 요약 (200자) */
function rb_excerpt(string $html): string
{
    return rb_excerpt_of(rb_plain_text($html));
}

/** '2026-12-24 19:30', '2026-12-24T19:30' 같은 값을 DB 형식으로. 잘못되면 null. */
function rb_datetime(string $s): ?string
{
    $s = str_replace('T', ' ', trim($s));
    foreach (['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d'] as $fmt) {
        $d = DateTimeImmutable::createFromFormat('!' . $fmt, $s);
        if ($d && $d->format($fmt) === $s) return $d->format('Y-m-d H:i:s');
    }
    return null;
}
