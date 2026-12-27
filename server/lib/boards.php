<?php
declare(strict_types=1);

namespace RajuBoard;
use InvalidArgumentException;

// 게시판과 권한.
//
// 읽기 권한(read_level): public 누구나 / login 로그인한 회원 / member 교인 확인 회원 / private 지정한 사람만(비공개)
// 게시판 역할(rb_board_members.role): reader 열람자(비공개 게시판 읽기) / writer 작성자(쓰기, 자기 글 고치기) / editor 편집자(그 게시판의 모든 글)
// 관리자(raju-auth 의 게시판 책임자, 최고관리자 포함)는 모든 게시판에서 편집자보다 넓은 권한을 갖는다.

const RB_BOARD_KINDS = ['normal' => '일반', 'gallery' => '갤러리', 'video' => '영상', 'files' => '자료실'];
const RB_READ_LEVELS = ['public' => '누구나', 'login' => '로그인한 회원', 'member' => '교인 확인 회원', 'private' => '지정한 사람만'];
const RB_COMMENT_LEVELS = ['off' => '끔', 'member' => '교인 확인 회원만', 'login' => '로그인 회원 누구나'];
const RB_BOARD_ROLES = ['reader', 'writer', 'editor'];

function board_by_id(int $id): ?array
{
    return $id > 0 ? board_decode(row('SELECT * FROM ' . t('boards') . ' WHERE id = ?', [$id])) : null;
}

function board_by_slug(string $slug): ?array
{
    return board_decode(row('SELECT * FROM ' . t('boards') . ' WHERE slug = ?', [$slug]));
}

/** @return array<int, array> 순서대로 */
function boards_all(bool $enabledOnly = false): array
{
    $rs = rows('SELECT * FROM ' . t('boards') . ($enabledOnly ? ' WHERE enabled = 1' : '') . ' ORDER BY sort_order, id');
    return array_map(board_decode(...), $rs);
}

function board_decode(?array $b): ?array
{
    if (!$b) return null;
    $b['id'] = (int)$b['id'];
    $b['per_page'] = (int)$b['per_page'];
    $b['sort_order'] = (int)$b['sort_order'];
    $b['enabled'] = (int)$b['enabled'] === 1;
    $b['options'] = json_decode((string)($b['options'] ?? ''), true) ?: [];
    return $b;
}

/** 게시판 아이콘 이름: 정해 둔 것, 없으면 종류에 따른 기본 */
function board_icon_name(array $board): string
{
    $k = (string)($board['options']['icon'] ?? '');
    if ($k !== '' && isset(RB_ICONS[$k])) return $k;
    return ['gallery' => 'images', 'video' => 'square-play', 'files' => 'folder-open'][$board['kind'] ?? 'normal'] ?? 'file-text';
}

/** 이 사람의 게시판 역할. 관리자는 'admin'. 없으면 null. */
function board_role(array $board, ?array $user): ?string
{
    if (!$user) return null;
    if ($user['is_admin']) return 'admin';
    static $cache = [];
    $k = $board['id'] . ':' . $user['id'];
    if (!array_key_exists($k, $cache)) {
        $cache[$k] = val('SELECT role FROM ' . t('board_members') . ' WHERE board_id = ? AND account_id = ?', [$board['id'], $user['id']]);
    }
    return $cache[$k];
}

function can_read(array $board, ?array $user): bool
{
    if (!$board['enabled'] && !($user['is_admin'] ?? false)) return false;
    $role = board_role($board, $user);
    if ($role !== null) return true;
    if ($user && $user['is_demo'] && $board['read_level'] !== 'private') return true; // 체험 계정은 비공개가 아닌 게시판을 본다
    return match ($board['read_level']) {
        'public' => true,
        'login' => $user !== null,
        'member' => $user !== null && $user['member_verified'],
        default => false,
    };
}

function can_write(array $board, ?array $user): bool
{
    if (!$user || $user['is_demo']) return false;
    $role = board_role($board, $user);
    if (!$board['enabled'] && $role !== 'admin') return false; // 사용 안 함 게시판에는 관리자만 쓴다
    return in_array($role, ['admin', 'editor', 'writer'], true);
}

/** 이 글을 고치거나 지울 수 있는가 */
function can_edit_post(array $board, array $post, ?array $user): bool
{
    if (!$user || $user['is_demo']) return false;
    $role = board_role($board, $user);
    if ($role === 'admin' || $role === 'editor') return true;
    return $role === 'writer' && (int)$post['account_id'] === (int)$user['id'];
}

/** 휴지통에서 되살릴 수 있는가: 편집자 이상, 또는 스스로 지운 자기 글. 편집자가 지운 글은 글쓴이가 되살리지 못한다 */
function can_restore_post(array $board, array $post, ?array $user): bool
{
    return $post['deleted_at'] !== null && can_edit_post($board, $post, $user)
        && (can_pin($board, $user) || (int)$post['deleted_by'] === (int)$user['id']);
}

/** 상단 고정은 편집자 이상 */
function can_pin(array $board, ?array $user): bool
{
    return in_array(board_role($board, $user), ['admin', 'editor'], true);
}

/** 방문자 화면에서 파일을 바로 열 수 있는 게시판인가 (그렇지 않으면 사진도 PHP 가 권한을 확인하고 내려준다) */
function board_is_public(array $board): bool
{
    return $board['read_level'] === 'public' && $board['enabled'];
}

/**
 * 게시판 만들기·고치기. 성공하면 게시판, 실패하면 안내 글.
 * @return array|string
 */
function board_save(array $in, ?array $old = null): array|string
{
    $slug = strtolower(in_str($in, 'slug', 40));
    if (!preg_match('/^[a-z][a-z0-9-]{0,39}$/', $slug)) return '주소는 영문 소문자로 시작하고 영문 소문자·숫자·- 만 쓸 수 있습니다 (40자 이하).';
    if (in_array($slug, ['admin', 'api', 'install', 'assets', 'file', 'login', 'logout', 'lib', 'views', 'data', 'migrations', 'embed'], true)) return "'$slug' 는 예약된 주소라 쓸 수 없습니다.";
    $dup = val('SELECT id FROM ' . t('boards') . ' WHERE slug = ?' . ($old ? ' AND id <> ?' : ''), $old ? [$slug, $old['id']] : [$slug]);
    if ($dup) return '같은 주소의 게시판이 이미 있습니다.';
    $name = in_str($in, 'name', 50);
    if ($name === '') return '게시판 이름을 적어 주세요.';
    $kind = in_str($in, 'kind', 10) ?: ($old['kind'] ?? 'normal');
    if (!isset(RB_BOARD_KINDS[$kind])) return '게시판 종류가 올바르지 않습니다.';
    if ($old && $kind !== $old['kind']) board_drop_untouched($old);
    if ($old && $kind !== $old['kind'] && val('SELECT COUNT(*) FROM ' . t('posts') . ' WHERE board_id = ?', [$old['id']])) return '글이 있는 게시판은 종류를 바꿀 수 없습니다.';
    $read = in_str($in, 'read_level', 10) ?: ($old['read_level'] ?? 'public');
    if (!isset(RB_READ_LEVELS[$read])) return '읽기 권한이 올바르지 않습니다.';
    $comment = in_str($in, 'comment_level', 10) ?: ($old['comment_level'] ?? 'off');
    if (!isset(RB_COMMENT_LEVELS[$comment])) return '댓글 설정이 올바르지 않습니다.';
    $perPage = in_int($in, 'per_page', $old['per_page'] ?? ($kind === 'gallery' ? 12 : 15));
    if ($perPage < 4 || $perPage > 100) return '한 쪽의 글 수는 4 ~ 100 사이여야 합니다.';
    $opts = $old['options'] ?? [];
    if (is_array($in['options'] ?? null)) {
        $opts = [];
        foreach (['show_author', 'show_views'] as $k) if (array_key_exists($k, $in['options'])) $opts[$k] = !empty($in['options'][$k]);
        $ic = (string)($in['options']['icon'] ?? '');
        if ($ic !== '' && isset(RB_ICONS[$ic])) $opts['icon'] = $ic; // 게시판 아이콘(admin/src/lib/board-icons.json 의 이름). 없으면 종류 기본 아이콘
    }
    $data = [
        'slug' => $slug, 'name' => $name, 'kind' => $kind, 'description' => in_str($in, 'description', 300), 'read_level' => $read, 'comment_level' => $comment,
        'per_page' => $perPage, 'sort_order' => in_int($in, 'sort_order', $old['sort_order'] ?? 100), 'enabled' => array_key_exists('enabled', $in) ? (!empty($in['enabled']) ? 1 : 0) : (int)($old['enabled'] ?? 1),
        'options' => json_encode($opts, JSON_UNESCAPED_UNICODE),
    ];
    if ($old) {
        q('UPDATE ' . t('boards') . ' SET ' . implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($data))) . ', updated_at = NOW() WHERE id = ?', [...array_values($data), $old['id']]);
        $b = board_by_id($old['id']);
        if (board_is_public($b) !== board_is_public($old)) files_rearea_board($b); // 공개 ↔ 비공개가 바뀌면 사진 위치를 옮긴다
        return $b;
    }
    q('INSERT INTO ' . t('boards') . ' (' . implode(', ', array_map(fn($k) => "`$k`", array_keys($data))) . ') VALUES (' . in_marks($data) . ')', array_values($data));
    return board_by_id((int)db()->lastInsertId());
}

/** 글쓰기를 열기만 하고 아무것도 쓰지 않은 글을 치운다 (목록에 보이지 않는 글이 게시판 지우기·종류 바꾸기를 막지 않게) */
function board_drop_untouched(array $b): void
{
    foreach (rows('SELECT p.* FROM ' . t('posts') . ' p WHERE p.board_id = ? AND ' . RB_POST_UNTOUCHED, [$b['id']]) as $p) post_destroy(post_decode($p));
}

/** 글이 없는 게시판만 지운다 (휴지통의 글 포함). */
function board_delete(array $b): ?string
{
    board_drop_untouched($b);
    if (val('SELECT COUNT(*) FROM ' . t('posts') . ' WHERE board_id = ?', [$b['id']])) return '글이 있는 게시판은 지울 수 없습니다. 글을 모두 지우고 휴지통을 비우거나, 게시판을 "사용 안 함"으로 바꿔 주세요.';
    q('DELETE FROM ' . t('board_members') . ' WHERE board_id = ?', [$b['id']]);
    q('DELETE FROM ' . t('boards') . ' WHERE id = ?', [$b['id']]);
    return null;
}

function board_members(int $boardId): array
{
    return array_map(fn($r) => ['account_id' => (int)$r['account_id'], 'role' => $r['role'], 'name' => $r['name'], 'login_id' => $r['login_id']],
        rows('SELECT m.account_id, m.role, u.name, u.login_id FROM ' . t('board_members') . ' m LEFT JOIN ' . t('users') . ' u ON u.account_id = m.account_id
              WHERE m.board_id = ? ORDER BY FIELD(m.role, \'editor\', \'writer\', \'reader\'), u.name', [$boardId]));
}

function board_member_set(int $boardId, int $accountId, string $role, ?int $by = null): void
{
    if (!in_array($role, RB_BOARD_ROLES, true)) throw new InvalidArgumentException('bad role');
    q('INSERT INTO ' . t('board_members') . ' (board_id, account_id, role, created_by) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE role = VALUES(role)', [$boardId, $accountId, $role, $by]);
}

function board_member_remove(int $boardId, int $accountId): void
{
    q('DELETE FROM ' . t('board_members') . ' WHERE board_id = ? AND account_id = ?', [$boardId, $accountId]);
}

/** 관리 화면에 보여 줄 게시판 요약 */
function board_public(array $b, ?array $user = null): array
{
    $out = array_intersect_key($b, array_flip(['id', 'slug', 'name', 'kind', 'description', 'read_level', 'comment_level', 'per_page', 'sort_order', 'enabled', 'options']));
    $out['url'] = rb_url($b['slug']);
    if ($user) {
        $out['my_role'] = board_role($b, $user);
        $out['can_write'] = can_write($b, $user);
    }
    return $out;
}

/** 관리 화면에서 할 일이 있는지: 관리자, 또는 어느 게시판의 작성자·편집자 */
function can_manage_any(?array $user): bool
{
    if (!$user) return false;
    if ($user['is_admin']) return true;
    return (bool)val('SELECT 1 FROM ' . t('board_members') . " WHERE account_id = ? AND role IN ('writer', 'editor') LIMIT 1", [$user['id']]);
}
