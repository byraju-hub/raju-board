<?php
declare(strict_types=1);

namespace RajuBoard;
use FilesystemIterator, RecursiveDirectoryIterator, RecursiveIteratorIterator, Throwable;

// 저장공간 관리 (관리자). 사용량, 큰 파일, 정리(쓰지 않는 사진·고아 파일·빈 기록), 휴지통 비우기.
// 정리 후보는 방금 올린 파일을 건드리지 않도록 하루(고아 파일은 1시간)가 지난 것만 고른다.

const RB_UNUSED_AGE = 86400;   // 쓰지 않는 사진: 올린 지 하루가 지난 것만 (글을 쓰는 중일 수 있으므로)
const RB_ORPHAN_AGE = 3600;    // 고아 파일: 만든 지 1시간이 지난 것만 (올리는 중이면 기록보다 파일이 먼저 생긴다)
const RB_SCAN_LIMIT = 500;     // 한 번에 보여 줄 후보 수

/** 사용량 요약 */
function storage_summary(): array
{
    $quota = (int)setting('quota_mb') << 20;
    $used = storage_used();
    $kinds = ['image' => ['count' => 0, 'bytes' => 0], 'file' => ['count' => 0, 'bytes' => 0]];
    foreach (rows('SELECT kind, COUNT(*) c, COALESCE(SUM(size), 0) bytes FROM ' . t('files') . ' GROUP BY kind') as $r) {
        $kinds[$r['kind']] = ['count' => (int)$r['c'], 'bytes' => (int)$r['bytes']];
    }
    $boards = array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'slug' => $r['slug'], 'kind' => $r['kind'], 'count' => (int)$r['c'], 'bytes' => (int)$r['bytes']],
        rows('SELECT b.id, b.name, b.slug, b.kind, COUNT(f.id) c, COALESCE(SUM(f.size), 0) bytes FROM ' . t('boards') . ' b LEFT JOIN ' . t('files') . ' f ON f.board_id = b.id
              GROUP BY b.id, b.name, b.slug, b.kind, b.sort_order ORDER BY bytes DESC, b.sort_order, b.id'));
    $trash = row('SELECT COUNT(DISTINCT p.id) posts, COALESCE(SUM(f.size), 0) bytes FROM ' . t('posts') . ' p LEFT JOIN ' . t('files') . ' f ON f.post_id = p.id WHERE p.deleted_at IS NOT NULL');
    return [
        'quota' => $quota, 'used' => $used, 'percent' => $quota > 0 ? round($used / $quota * 100, 1) : 0, 'level' => storage_level($used, $quota),
        'kinds' => $kinds, 'boards' => $boards,
        'trash' => ['posts' => (int)$trash['posts'], 'bytes' => (int)$trash['bytes'], 'days' => (int)setting('trash_days')],
        'db' => storage_db_size(),
    ];
}

/** 경고 단계: ok / warn(80%) / full(95%) */
function storage_level(int $used, int $quota): string
{
    if ($quota <= 0) return 'ok';
    $p = $used / $quota;
    return $p >= 0.95 ? 'full' : ($p >= 0.8 ? 'warn' : 'ok');
}

/** DB 크기: 게시판 표(rb_)와 데이터베이스 전체. 호스팅이 information_schema 를 막으면 null */
function storage_db_size(): array
{
    try {
        $all = (int)val('SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.TABLES WHERE table_schema = DATABASE()');
        $mine = (int)val('SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.TABLES WHERE table_schema = DATABASE() AND table_name LIKE ?', [addcslashes(RB_PREFIX, '_%') . '%']);
        return ['board' => $mine, 'all' => $all];
    } catch (Throwable) {
        return ['board' => null, 'all' => null];
    }
}

/** 파일 한 줄 (목록용): 어느 게시판 어느 글의 파일인지 함께 */
function storage_file_row(array $r): array
{
    $f = file_decode($r);
    return [
        'id' => $f['id'], 'kind' => $f['kind'], 'name' => $f['orig_name'], 'size' => $f['size'], 'created_at' => $f['created_at'],
        'thumb' => $f['kind'] === 'image' ? file_url($f, 'thumb') : null, 'url' => file_url($f),
        'post_id' => $f['post_id'], 'post_title' => $r['post_title'] ?? null, 'post_state' => isset($r['p_status']) ? post_state(['deleted_at' => $r['p_deleted_at'], 'status' => $r['p_status'], 'published_at' => $r['p_published_at']]) : null,
        'board_id' => $f['board_id'], 'board_name' => $r['board_name'] ?? null,
    ];
}

const RB_FILE_JOIN = 'SELECT f.*, p.title AS post_title, p.status AS p_status, p.deleted_at AS p_deleted_at, p.published_at AS p_published_at, b.name AS board_name FROM ';

function storage_join(): string
{
    return RB_FILE_JOIN . t('files') . ' f LEFT JOIN ' . t('posts') . ' p ON p.id = f.post_id LEFT JOIN ' . t('boards') . ' b ON b.id = f.board_id';
}

/** 큰 파일 목록 (크기순). $kind: '' | image | file */
function storage_big_files(string $kind = '', int $boardId = 0, int $page = 1, int $per = 30): array
{
    $where = ['1 = 1'];
    $args = [];
    if (in_array($kind, ['image', 'file'], true)) {
        $where[] = 'f.kind = ?';
        $args[] = $kind;
    }
    if ($boardId > 0) {
        $where[] = 'f.board_id = ?';
        $args[] = $boardId;
    }
    $w = implode(' AND ', $where);
    $total = (int)val('SELECT COUNT(*) FROM ' . t('files') . " f WHERE $w", $args);
    $pages = max(1, (int)ceil($total / $per));
    $page = max(1, min($page, $pages));
    $items = rows(storage_join() . " WHERE $w ORDER BY f.size DESC, f.id DESC LIMIT $per OFFSET " . (($page - 1) * $per), $args);
    return ['items' => array_map(storage_file_row(...), $items), 'total' => $total, 'page' => $page, 'pages' => $pages];
}

/**
 * 본문에서 쓰지 않는 사진. 갤러리가 아닌 게시판의 사진은 본문에 넣으려고 올린 것이라, 본문에서 지우면 파일만 남는다.
 * 본문에 file/{번호} 나 파일 경로가 없으면 쓰지 않는 것으로 본다. 휴지통 글은 되살릴 수 있으니 건드리지 않는다.
 */
function storage_unused_images(?array $onlyIds = null): array
{
    $sql = storage_join() . " WHERE f.kind = 'image' AND b.kind <> 'gallery' AND p.deleted_at IS NULL AND f.created_at < NOW() - INTERVAL " . RB_UNUSED_AGE . ' SECOND';
    $args = [];
    if ($onlyIds !== null) {
        if (!$onlyIds) return [];
        $sql .= ' AND f.id IN (' . in_marks($onlyIds) . ')';
        $args = array_values($onlyIds);
    }
    $out = [];
    $bodies = [];
    foreach (rows($sql . ' ORDER BY f.size DESC', $args) as $r) {
        $pid = (int)$r['post_id'];
        $bodies[$pid] ??= (string)val('SELECT body FROM ' . t('posts') . ' WHERE id = ?', [$pid]);
        if (storage_body_uses($bodies[$pid], file_decode($r)) || storage_used_by_other_post($pid, file_decode($r))) continue;
        $out[] = storage_file_row($r);
        if (count($out) >= RB_SCAN_LIMIT) break;
    }
    return $out;
}

/** 본문이 이 사진을 쓰는지: file/{번호} (뒤에 숫자가 이어지지 않게) 또는 저장 경로 */
function storage_body_uses(string $body, array $f): bool
{
    if ($body === '') return false;
    if (preg_match('#/file/' . $f['id'] . '(?![0-9])#', $body)) return true;
    foreach (array_filter([$f['path'], $f['thumb_path']]) as $p) {
        if (str_contains($body, (string)$p)) return true;
    }
    return false;
}

/** 다른 글(휴지통의 글 포함)의 본문이 이 사진을 가져다 쓰는지: 글을 복사해 붙인 경우 */
function storage_used_by_other_post(int $ownPostId, array $f): bool
{
    $like = fn(string $s) => '%' . addcslashes($s, '\\%_') . '%';
    $sql = 'SELECT 1 FROM ' . t('posts') . ' WHERE id <> ? AND (body REGEXP ? OR body LIKE ?';
    $args = [$ownPostId, '/file/' . $f['id'] . '([^0-9]|$)', $like((string)$f['path'])];
    if ($f['thumb_path']) {
        $sql .= ' OR body LIKE ?';
        $args[] = $like((string)$f['thumb_path']);
    }
    return (bool)val($sql . ') LIMIT 1', $args);
}

/** 기록은 있는데 실제 파일이 없는 것 */
function storage_missing(?array $onlyIds = null): array
{
    $sql = storage_join();
    $args = [];
    if ($onlyIds !== null) {
        if (!$onlyIds) return [];
        $sql .= ' WHERE f.id IN (' . in_marks($onlyIds) . ')';
        $args = array_values($onlyIds);
    }
    $out = [];
    foreach (rows($sql . ' ORDER BY f.id', $args) as $r) {
        if (is_file(file_abs(file_decode($r)))) continue;
        $out[] = storage_file_row($r);
        if (count($out) >= RB_SCAN_LIMIT) break;
    }
    return $out;
}

/**
 * 폴더에는 있는데 기록이 없는 파일 (attach/pub, attach/prv). 'pub/2026/12/abc.webp' 모양의 경로로 돌려준다.
 * @return array{items: list<array{path: string, size: int, modified: string}>, disk: int}
 */
function storage_orphans(): array
{
    $known = [];
    foreach (rows('SELECT area, path, thumb_path FROM ' . t('files')) as $r) {
        $known[$r['area'] . '/' . $r['path']] = true;
        if ($r['thumb_path']) $known[$r['area'] . '/' . $r['thumb_path']] = true;
    }
    $items = [];
    $disk = 0;
    foreach (['pub', 'prv'] as $area) {
        $root = attach_dir($area);
        if (!is_dir($root)) continue;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (!$file->isFile()) continue;
            $rel = $area . '/' . str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            $size = (int)$file->getSize();
            $disk += $size;
            if (isset($known[$rel]) || in_array($file->getFilename(), ['.htaccess', 'index.html'], true)) continue;
            if ($file->getMTime() > time() - RB_ORPHAN_AGE) continue;
            if (count($items) < RB_SCAN_LIMIT) $items[] = ['path' => $rel, 'size' => $size, 'modified' => date('Y-m-d H:i:s', $file->getMTime())];
        }
    }
    usort($items, fn($a, $b) => $b['size'] <=> $a['size']);
    return ['items' => $items, 'disk' => $disk];
}

/** 정리 후보 모두 찾기 */
function storage_scan(): array
{
    $orphans = storage_orphans();
    $sum = fn(array $list) => array_sum(array_column($list, 'size'));
    $unused = storage_unused_images();
    $missing = storage_missing();
    return [
        'unused' => ['items' => $unused, 'bytes' => $sum($unused)],
        'orphans' => ['items' => $orphans['items'], 'bytes' => $sum($orphans['items'])],
        'missing' => ['items' => $missing],
        'disk' => $orphans['disk'], 'recorded' => storage_used(), 'limit' => RB_SCAN_LIMIT,
    ];
}

/**
 * 고른 후보를 정리한다. 보낸 목록을 그대로 믿지 않고, 지우기 직전에 다시 후보인지 확인한다.
 * @return array{unused: int, orphans: int, missing: int, bytes: int}
 */
function storage_clean(array $unusedIds, array $orphanPaths, array $missingIds): array
{
    $done = ['unused' => 0, 'orphans' => 0, 'missing' => 0, 'bytes' => 0];
    $ids = fn(array $a) => array_values(array_unique(array_filter(array_map('intval', $a), fn($v) => $v > 0)));

    foreach (storage_unused_images($ids($unusedIds)) as $f) {
        $row = file_get($f['id']);
        if (!$row) continue;
        file_destroy($row);
        $done['unused']++;
        $done['bytes'] += $f['size'];
    }
    foreach (storage_missing($ids($missingIds)) as $f) {
        $row = file_get($f['id']);
        if (!$row) continue;
        file_destroy($row); // 파일은 이미 없고 기록만 지운다 (대표 사진이었으면 다시 고른다)
        $done['missing']++;
    }
    if ($orphanPaths) {
        $known = [];
        foreach (rows('SELECT area, path, thumb_path FROM ' . t('files')) as $r) {
            $known[$r['area'] . '/' . $r['path']] = true;
            if ($r['thumb_path']) $known[$r['area'] . '/' . $r['thumb_path']] = true;
        }
        foreach (array_unique(array_map('strval', $orphanPaths)) as $rel) {
            // 경로 검사: pub|prv 아래, 상위 폴더 이동 없음, 보호 파일 아님, 기록에 없음, 실제 위치가 attach 안
            if (!preg_match('#^(pub|prv)/[A-Za-z0-9_\-./]+$#', $rel) || str_contains($rel, '..') || isset($known[$rel])) continue;
            if (in_array(basename($rel), ['.htaccess', 'index.html'], true)) continue;
            [$area, $sub] = explode('/', $rel, 2);
            $root = realpath(attach_dir($area));
            $abs = realpath(attach_dir($area) . '/' . $sub);
            if (!$root || !$abs || !is_file($abs) || !str_starts_with($abs, $root . DIRECTORY_SEPARATOR)) continue;
            if (filemtime($abs) > time() - RB_ORPHAN_AGE) continue;
            $size = (int)filesize($abs);
            if (@unlink($abs)) {
                $done['orphans']++;
                $done['bytes'] += $size;
            }
        }
    }
    return $done;
}
