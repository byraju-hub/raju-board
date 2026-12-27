<?php
declare(strict_types=1);

namespace RajuBoard;
use finfo, GdImage;

// 사진과 첨부파일. 모두 코드 폴더 밖의 attach/ 에 둔다 (새 버전을 덮어써도 지워지지 않게).
//   attach/pub/YYYY/MM/…  공개 게시판의 사진: 웹에서 바로 열린다 (PHP 실행 금지)
//   attach/prv/YYYY/MM/…  그 밖의 모든 파일: 웹에서 열리지 않고, file/{번호} 가 권한을 확인한 뒤 내려준다
// 파일 이름은 임의 문자열로 바꾸고 원래 이름은 DB 에 둔다. 사진은 원본을 남기지 않고 WebP 두 가지(보기용, 목록용)만 저장한다.

const RB_IMAGE_TYPES = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP];

function attach_dir(string $area = ''): string
{
    $d = rtrim((string)rb_config()['attach_dir'], '/\\');
    return $area === '' ? $d : "$d/$area";
}

/** attach/ 와 보호 파일을 만든다 (설치 화면, 그리고 올리기 직전에 확인) */
function attach_prepare(): ?string
{
    $root = attach_dir();
    foreach (['', '/pub', '/prv'] as $sub) {
        if (!is_dir($root . $sub) && !@mkdir($root . $sub, 0755, true)) return "파일을 저장할 폴더를 만들지 못했습니다: $root$sub";
    }
    // 호스팅에 따라 허용되지 않는 지시어가 있으면 500 오류가 나므로, 모듈이 있을 때만 쓰는 것은 IfModule 로 감싼다.
    $noExec = "# raju-board: 올린 파일은 실행하지 않는다\nOptions -Indexes\n<IfModule mod_php.c>\n  php_flag engine off\n</IfModule>\n<IfModule mod_php7.c>\n  php_flag engine off\n</IfModule>\n<IfModule mod_php8.c>\n  php_flag engine off\n</IfModule>\nRemoveHandler .php .phtml .php3 .php4 .php5 .php7 .php8 .phar .cgi .pl .py\nRemoveType .php .phtml .phar\n<FilesMatch \"\\.(?i:php\\d?|phtml|phar|pht|phps|cgi|pl|py|sh|html?|svg|js)$\">\n  Require all denied\n</FilesMatch>\n<IfModule mod_headers.c>\n  Header set X-Content-Type-Options nosniff\n</IfModule>\n";
    $files = [
        "$root/.htaccess" => $noExec,
        "$root/prv/.htaccess" => "# raju-board: 비공개 파일은 PHP 가 권한을 확인한 뒤 내려준다\nRequire all denied\n",
        "$root/index.html" => '',
        "$root/pub/index.html" => '',
    ];
    foreach ($files as $f => $content) {
        if (!is_file($f) && @file_put_contents($f, $content) === false) return "보호 파일을 만들지 못했습니다: $f";
    }
    return null;
}

function file_decode(array $f): array
{
    foreach (['id', 'post_id', 'board_id', 'size', 'width', 'height', 'sort_order', 'downloads', 'created_by'] as $k) {
        if (array_key_exists($k, $f) && $f[$k] !== null) $f[$k] = (int)$f[$k];
    }
    return $f;
}

function file_get(int $id): ?array
{
    $f = $id > 0 ? row('SELECT * FROM ' . t('files') . ' WHERE id = ?', [$id]) : null;
    return $f ? file_decode($f) : null;
}

/** 번호로 여러 파일 (목록의 대표 사진) @return array<int, array> */
function files_by_ids(array $ids): array
{
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if (!$ids) return [];
    $out = [];
    foreach (rows('SELECT * FROM ' . t('files') . ' WHERE id IN (' . in_marks($ids) . ') AND deleted_at IS NULL', $ids) as $f) $out[(int)$f['id']] = file_decode($f);
    return $out;
}

/** 글의 파일 (보이는 순서) */
function files_of_post(int $postId): array
{
    return array_map(fn($f) => file_payload(file_decode($f)), rows('SELECT * FROM ' . t('files') . ' WHERE post_id = ? AND deleted_at IS NULL ORDER BY kind, sort_order, id', [$postId]));
}

function file_payload(array $f): array
{
    return [
        'id' => $f['id'], 'kind' => $f['kind'], 'name' => $f['orig_name'], 'size' => $f['size'], 'width' => $f['width'], 'height' => $f['height'],
        'caption' => $f['caption'], 'sort_order' => $f['sort_order'], 'downloads' => $f['downloads'],
        'url' => file_url($f), 'thumb' => $f['kind'] === 'image' ? file_url($f, 'thumb') : null,
        // 본문에 넣는 주소: 게시판의 공개 여부가 바뀌어 사진 위치가 옮겨져도 그대로 쓸 수 있다
        'inline' => rb_url('file/' . $f['id']),
    ];
}

/** 파일 주소. 공개 사진은 attach 주소로 바로, 그 밖에는 file/{번호} 로. $size: large | thumb */
function file_url(array $f, string $size = 'large'): string
{
    if ($f['kind'] === 'image' && $f['area'] === 'pub') {
        return rb_config()['attach_url'] . '/pub/' . ($size === 'thumb' && $f['thumb_path'] ? $f['thumb_path'] : $f['path']);
    }
    return rb_url('file/' . $f['id'], $f['kind'] === 'image' && $size === 'thumb' ? ['s' => 'thumb'] : []);
}

function file_abs(array $f, bool $thumb = false): string
{
    $p = $thumb && $f['thumb_path'] ? $f['thumb_path'] : $f['path'];
    return attach_dir($f['area']) . '/' . $p;
}

/** PHP 의 올리기 한도와 설정 중 작은 값 (바이트) */
function upload_limit(): int
{
    $toBytes = function (string $v): int {
        $v = trim($v);
        $n = (int)$v;
        return match (strtolower(substr($v, -1))) { 'g' => $n << 30, 'm' => $n << 20, 'k' => $n << 10, default => $n };
    };
    $php = min(array_filter([$toBytes((string)ini_get('upload_max_filesize')), $toBytes((string)ini_get('post_max_size'))]) ?: [PHP_INT_MAX]);
    return min($php, (int)setting('upload_max_mb') << 20);
}

/** 저장된 파일 전체 크기 (바이트) */
function storage_used(): int
{
    return (int)val('SELECT COALESCE(SUM(size), 0) FROM ' . t('files'));
}

/**
 * 올린 파일 하나를 글에 붙인다. $kind: image | file
 * @param array $up $_FILES 의 한 항목
 * @return array|string 파일, 또는 안내 글
 */
function file_upload(array $board, array $post, array $user, array $up, string $kind): array|string
{
    if (!in_array($kind, ['image', 'file'], true)) return '파일 종류가 올바르지 않습니다.';
    if ($post['deleted_at'] !== null) return '휴지통에 있는 글에는 파일을 올릴 수 없습니다. 글을 되살린 뒤 올려 주세요.';
    $err = (int)($up['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) return '파일이 너무 큽니다. (최대 ' . round(upload_limit() / 1048576) . 'MB)';
    if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string)$up['tmp_name'])) return '파일을 받지 못했습니다. 다시 올려 주세요.';
    $size = (int)$up['size'];
    if ($size <= 0) return '빈 파일입니다.';
    if ($size > upload_limit()) return '파일이 너무 큽니다. (최대 ' . round(upload_limit() / 1048576) . 'MB)';
    $quota = (int)setting('quota_mb') << 20;
    if (storage_used() + $size > $quota * 0.98) return '저장 공간이 거의 찼습니다. 저장공간 관리에서 정리한 뒤 올려 주세요.';
    if ($e = attach_prepare()) return $e;

    $orig = rb_clean_filename((string)$up['name']);
    $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
    $sub = date('Y/m');
    $rand = bin2hex(random_bytes(12));
    $count = (int)val('SELECT COUNT(*) FROM ' . t('files') . ' WHERE post_id = ? AND kind = ? AND deleted_at IS NULL', [$post['id'], $kind]);
    if ($count >= 200) return '한 글에 붙일 수 있는 파일은 200개까지입니다.';

    if ($kind === 'image') {
        $area = file_area_for($board, $post);
        $dir = attach_dir($area) . '/' . $sub;
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return '저장 폴더를 만들지 못했습니다.';
        $img = image_to_webp((string)$up['tmp_name'], "$dir/$rand.webp", "$dir/{$rand}_t.webp");
        if (is_string($img)) return $img;
        $stored = filesize("$dir/$rand.webp") + filesize("$dir/{$rand}_t.webp");
        $name = preg_replace('/\.[^.]*$/', '', $orig) . '.webp';
        q('INSERT INTO ' . t('files') . " (post_id, board_id, kind, area, path, thumb_path, orig_name, mime, size, width, height, sort_order, created_by)
            VALUES (?, ?, 'image', ?, ?, ?, ?, 'image/webp', ?, ?, ?, ?, ?)",
            [$post['id'], $board['id'], $area, "$sub/$rand.webp", "$sub/{$rand}_t.webp", $name, $stored, $img['width'], $img['height'], $count, $user['id']]);
    } else {
        if ($ext === '' || in_array($ext, RB_BLOCKED_EXTS, true) || !in_array($ext, (array)setting('file_exts'), true)) {
            return "'.$ext' 파일은 올릴 수 없습니다. 올릴 수 있는 파일: " . implode(', ', (array)setting('file_exts'));
        }
        $dir = attach_dir('prv') . '/' . $sub;
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return '저장 폴더를 만들지 못했습니다.';
        if (!move_uploaded_file((string)$up['tmp_name'], "$dir/$rand.$ext")) return '파일을 저장하지 못했습니다.';
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file("$dir/$rand.$ext") ?: 'application/octet-stream';
        q('INSERT INTO ' . t('files') . " (post_id, board_id, kind, area, path, orig_name, mime, size, sort_order, created_by) VALUES (?, ?, 'file', 'prv', ?, ?, ?, ?, ?, ?)",
            [$post['id'], $board['id'], "$sub/$rand.$ext", $orig, $mime, $size, $count, $user['id']]);
    }
    $f = file_get((int)db()->lastInsertId());
    if ($kind === 'image' && $board['kind'] === 'gallery' && !$post['cover_file_id']) q('UPDATE ' . t('posts') . ' SET cover_file_id = ? WHERE id = ? AND cover_file_id IS NULL', [$f['id'], $post['id']]);
    return $f;
}

/**
 * 사진을 WebP 보기용·목록용으로 만든다. 원본은 남기지 않는다. 회전 정보(EXIF)를 반영하고 위치 정보 같은 메타데이터는 버린다.
 * @return array{width: int, height: int}|string
 */
function image_to_webp(string $src, string $large, string $thumb): array|string
{
    if (!function_exists('imagewebp')) return '이 서버는 WebP 사진을 만들 수 없습니다 (GD 의 WebP 지원 필요).';
    $info = @getimagesize($src);
    if (!$info || !in_array($info[2], RB_IMAGE_TYPES, true)) {
        $head = (string)@file_get_contents($src, false, null, 4, 8);
        if (preg_match('/^ftyp(heic|heix|hevc|mif1|msf1|heif)/', $head)) {
            return '아이폰 HEIC 사진은 서버에서 읽을 수 없습니다. 아이폰 설정 → 카메라 → 포맷에서 "높은 호환성"을 고르거나, 사진을 JPG 로 내보내 올려 주세요.';
        }
        return '사진 파일(JPG, PNG, GIF, WebP)만 올릴 수 있습니다.';
    }
    [$w, $h] = $info;
    if ($w < 1 || $h < 1 || $w * $h > 50_000_000) return '사진이 너무 큽니다. 5천만 화소 이하로 줄여서 올려 주세요.';
    // GD 는 사진을 화소당 4바이트로 풀고 줄인 복사본도 만든다. 서버 메모리가 모자라면 500 오류가 나므로 미리 확인한다.
    $need = (int)($w * $h * 4 * 2.2) + (24 << 20);
    $limit = rb_memory_limit();
    if ($limit > 0 && $need > $limit - memory_get_usage()) {
        @ini_set('memory_limit', (string)min($need + memory_get_usage(), 768 << 20));
        $limit = rb_memory_limit();
        if ($limit > 0 && $need > $limit - memory_get_usage()) {
            return "사진이 너무 커서 이 서버에서 줄일 수 없습니다 ({$w}×{$h}). 긴 변을 3000px 정도로 줄여서 올려 주세요.";
        }
    }
    $im = match ($info[2]) {
        IMAGETYPE_JPEG => @imagecreatefromjpeg($src),
        IMAGETYPE_PNG => @imagecreatefrompng($src),
        IMAGETYPE_GIF => @imagecreatefromgif($src),
        IMAGETYPE_WEBP => @imagecreatefromwebp($src),
    };
    if (!$im) return '사진을 읽지 못했습니다. 다른 사진으로 올려 주세요.';
    if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        // 방향 1~8: 2·4 는 좌우·상하 뒤집기, 5·7 은 회전과 뒤집기를 함께
        $o = (int)(@exif_read_data($src)['Orientation'] ?? 1);
        $flip = match ($o) { 2, 5, 7 => IMG_FLIP_HORIZONTAL, 4 => IMG_FLIP_VERTICAL, default => 0 };
        $rot = match ($o) { 3, 4 => 180, 5, 8 => 90, 6, 7 => -90, default => 0 };
        if ($flip) imageflip($im, $flip);
        if ($rot) {
            $r = imagerotate($im, $rot, 0);
            if ($r) {
                imagedestroy($im);
                $im = $r;
            }
        }
    }
    if (!imageistruecolor($im)) imagepalettetotruecolor($im);
    imagealphablending($im, true);
    imagesavealpha($im, true);
    $q = (int)setting('image_quality');
    $out = null;
    foreach ([[$large, (int)setting('image_large')], [$thumb, (int)setting('image_thumb')]] as [$path, $max]) {
        $r = image_fit($im, $max);
        $ok = imagewebp($r, $path, $q);
        if ($path === $large) $out = ['width' => imagesx($r), 'height' => imagesy($r)];
        if ($r !== $im) imagedestroy($r);
        if (!$ok) {
            imagedestroy($im);
            @unlink($large);
            @unlink($thumb);
            return '사진을 저장하지 못했습니다.';
        }
    }
    imagedestroy($im);
    return $out;
}

/** PHP memory_limit 를 바이트로 (제한 없음은 0) */
function rb_memory_limit(): int
{
    $v = trim((string)ini_get('memory_limit'));
    if ($v === '' || $v === '-1') return 0;
    $n = (int)$v;
    return match (strtolower(substr($v, -1))) { 'g' => $n << 30, 'm' => $n << 20, 'k' => $n << 10, default => $n };
}

/** 긴 변이 $max 를 넘으면 줄인 새 그림, 아니면 그대로 */
function image_fit(GdImage $im, int $max): GdImage
{
    $w = imagesx($im);
    $h = imagesy($im);
    if (max($w, $h) <= $max) return $im;
    $s = $max / max($w, $h);
    $nw = max(1, (int)round($w * $s));
    $nh = max(1, (int)round($h * $s));
    $r = imagecreatetruecolor($nw, $nh);
    imagealphablending($r, false);
    imagesavealpha($r, true);
    imagefill($r, 0, 0, imagecolorallocatealpha($r, 0, 0, 0, 127));
    imagecopyresampled($r, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
    return $r;
}

/** 디스크의 파일만 지운다 (기록은 그대로) */
function file_unlink(array $f): void
{
    @unlink(file_abs($f));
    if ($f['thumb_path']) @unlink(file_abs($f, true));
}

/** 파일과 기록을 지운다 */
function file_destroy(array $f): void
{
    $f = file_decode($f);
    file_unlink($f);
    q('DELETE FROM ' . t('files') . ' WHERE id = ?', [$f['id']]);
    if ($f['post_id'] && $f['kind'] === 'image') {
        $p = post_get($f['post_id']);
        if ($p && $p['cover_file_id'] === $f['id']) post_fix_cover($p);
    }
}

/** 본문에서 이 사진을 쓰는 글을 찾는 조건 (file/{번호} 또는 저장 경로). @return array{0: string, 1: array} */
function file_use_where(array $f): array
{
    $like = fn(string $s) => '%' . addcslashes($s, '\\%_') . '%';
    $sql = 'body REGEXP ? OR body LIKE ?';
    $args = ['/file/' . $f['id'] . '([^0-9]|$)', $like((string)$f['path'])];
    if ($f['thumb_path']) {
        $sql .= ' OR body LIKE ?';
        $args[] = $like((string)$f['thumb_path']);
    }
    return ["($sql)", $args];
}

/**
 * 이 사진을 본문에 가져다 쓰는 다른 글들 (글을 복사해 만든 경우. 보이는 글이 앞).
 * 주소만 알아내 남의 비공개 사진을 자기 글로 끌어오지 못하도록, 이미 볼 수 있었던 사진만 인정한다:
 *   한 번 게시했던 글의 사진은 같은 게시판의 글(공개 게시판이었으면 모든 게시판의 글), 게시한 적 없는 글의 사진은 같은 게시판에 같은 사람이 쓴 글.
 */
function file_borrowers(array $f, array $owner): array
{
    if ($f['kind'] !== 'image') return [];
    $b = board_by_id((int)$owner['board_id']);
    if (!$b) return [];
    $once = $owner['published_at'] !== null && strtotime((string)$owner['published_at']) <= time();
    [$use, $args] = file_use_where($f);
    $where = "id <> ? AND $use";
    $args = [$owner['id'], ...$args];
    if (!$once || !board_is_public($b)) {
        $where .= ' AND board_id = ?';
        $args[] = $owner['board_id'];
    }
    if (!$once) {
        $where .= ' AND account_id = ?';
        $args[] = $owner['account_id'];
    }
    return array_map(post_decode(...), rows('SELECT id, board_id, account_id, status, published_at, deleted_at FROM ' . t('posts')
        . " WHERE $where ORDER BY deleted_at IS NOT NULL, status = 'draft', id LIMIT 50", $args));
}

/** 원래 글은 볼 수 없어도(휴지통, 게시 내림), 이 사진을 쓰는 다른 글을 볼 수 있으면 사진도 볼 수 있다 */
function file_lent_visible(array $f, array $owner, ?array $user): bool
{
    foreach (file_borrowers($f, $owner) as $p) {
        $b = post_visible($p) ? board_by_id($p['board_id']) : null;
        if ($b && can_read($b, $user)) return true;
    }
    return false;
}

/**
 * 사진을 둘 곳. 공개 게시판의 게시한 글(예약 포함)만 pub(웹에서 바로 열림), 임시 저장·휴지통 글과 공개가 아닌 게시판은 prv(권한 확인).
 * 그래서 아직 게시하지 않았거나 지운 글의 사진은 주소를 알아도 열리지 않는다.
 */
function file_area_for(array $board, array $post): string
{
    return board_is_public($board) && $post['status'] === 'published' && $post['deleted_at'] === null ? 'pub' : 'prv';
}

/** 사진을 있어야 할 곳(pub ↔ prv)으로 옮긴다: 게시판의 공개 여부가 바뀌었을 때(게시판 전체), 글을 게시·내림·휴지통·되살릴 때($postId) */
function files_rearea_board(array $board, ?int $postId = null): void
{
    $sql = 'SELECT f.*, p.status AS p_status, p.deleted_at AS p_deleted_at FROM ' . t('files') . ' f JOIN ' . t('posts') . " p ON p.id = f.post_id WHERE f.board_id = ? AND f.kind = 'image'";
    $args = [$board['id']];
    if ($postId !== null) {
        $sql .= ' AND f.post_id = ?';
        $args[] = $postId;
    }
    foreach (rows($sql, $args) as $f) {
        $to = file_area_for($board, ['status' => $f['p_status'], 'deleted_at' => $f['p_deleted_at']]);
        if ($f['area'] === $to) continue;
        $f = file_decode($f);
        $moved = true;
        foreach (array_filter([$f['path'], $f['thumb_path']]) as $p) {
            $from = attach_dir($f['area']) . '/' . $p;
            $dest = attach_dir($to) . '/' . $p;
            if (!is_dir(dirname($dest))) @mkdir(dirname($dest), 0755, true);
            if (is_file($from) && !@rename($from, $dest)) $moved = false;
        }
        if ($moved) q('UPDATE ' . t('files') . ' SET area = ? WHERE id = ?', [$to, $f['id']]);
    }
}

/** 사진 순서 바꾸기: $ids 순서대로 */
function files_reorder(array $post, array $ids): void
{
    $i = 0;
    foreach ($ids as $id) q('UPDATE ' . t('files') . ' SET sort_order = ? WHERE id = ? AND post_id = ?', [$i++, (int)$id, $post['id']]);
}

/** 파일을 내려준다 (file/{번호}). 권한 확인은 부른 쪽에서 한다. 같은 파일은 304 로, 큰 파일은 이어받기(Range)로 보낸다. */
function file_send(array $f, bool $thumb = false): never
{
    $path = file_abs($f, $thumb);
    if (!is_file($path)) {
        http_response_code(404);
        exit('파일이 없습니다.');
    }
    $isImage = $f['kind'] === 'image';
    $size = (int)filesize($path);
    $etag = '"' . substr(md5($f['id'] . '|' . filemtime($path) . '|' . $size . '|' . (int)$thumb), 0, 20) . '"';
    header('ETag: ' . $etag);
    header('Cache-Control: private, max-age=3600');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
        http_response_code(304);
        exit;
    }
    $start = 0;
    $end = $size - 1;
    $partial = false;
    if (!$isImage && preg_match('/^bytes=(\d*)-(\d*)$/', (string)($_SERVER['HTTP_RANGE'] ?? ''), $m) && ($m[1] !== '' || $m[2] !== '')) {
        if ($m[1] === '') { // 마지막 N 바이트
            $start = max(0, $size - (int)$m[2]);
        } else {
            $start = (int)$m[1];
            if ($m[2] !== '') $end = min($end, (int)$m[2]);
        }
        if ($start > $end || $start >= $size) {
            http_response_code(416);
            header('Content-Range: bytes */' . $size);
            exit;
        }
        $partial = true;
    }
    if (!$isImage && !$thumb && $start === 0) q('UPDATE ' . t('files') . ' SET downloads = downloads + 1 WHERE id = ?', [$f['id']]); // 이어받기는 처음 요청만 센다
    header('Content-Type: ' . ($isImage ? 'image/webp' : ($f['mime'] ?: 'application/octet-stream')));
    header('Accept-Ranges: ' . ($isImage ? 'none' : 'bytes'));
    if ($partial) {
        http_response_code(206);
        header("Content-Range: bytes $start-$end/$size");
    }
    header('Content-Length: ' . ($end - $start + 1));
    if (!$isImage) {
        $name = (string)$f['orig_name'];
        $ascii = preg_replace('/[^A-Za-z0-9._-]/', '_', $name) ?: 'download';
        header('Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name));
    }
    $fh = fopen($path, 'rb');
    if ($fh === false) exit;
    if ($start > 0) fseek($fh, $start);
    for ($left = $end - $start + 1; $left > 0 && !feof($fh); $left -= 65536) {
        echo fread($fh, (int)min(65536, $left));
        flush();
    }
    fclose($fh);
    exit;
}

/**
 * 본문의 사진 주소(file/{번호})를 바로 열리는 주소(attach/pub/…)로 바꾼다. 공개된 사진만 바꾸고 나머지는 그대로 둔다.
 * 본문에는 게시판 공개 여부가 바뀌어도 쓸 수 있는 file/{번호} 를 저장하고, 화면에 보낼 때만 바꿔서 사진마다 PHP 를 거치지 않게 한다.
 */
function rb_body_direct_images(string $body): string
{
    $body = rb_body_file_links($body); // 예전에 attach 주소로 저장된 글도 (사진이 옮겨졌을 수 있다)
    $prefix = preg_quote(rb_url('file/'), '#');
    if (!preg_match_all('#src="' . $prefix . '(\d+)"#', $body, $m)) return $body;
    $files = files_by_ids($m[1]);
    return (string)preg_replace_callback('#src="' . $prefix . '(\d+)"#', function ($x) use ($files) {
        $f = $files[(int)$x[1]] ?? null;
        return $f && $f['kind'] === 'image' && $f['area'] === 'pub' ? 'src="' . e(file_url($f)) . '"' : $x[0];
    }, $body);
}

/**
 * 본문의 사진 주소를 저장용 주소(file/{번호})로 맞춘다. 방문자 화면에서 복사해 붙인 사진은 attach/pub/… 주소라서,
 * 그대로 저장하면 원래 글을 지우거나 내릴 때 사진이 옮겨져 깨진다. 이 사이트의 전체 주소(https://…)도 짧게 맞춘다.
 */
function rb_body_file_links(string $html): string
{
    $host = preg_quote((string)($_SERVER['HTTP_HOST'] ?? ''), '#');
    $site = $host !== '' ? "(?:https?://$host)?" : '';
    $pub = preg_quote(rb_config()['attach_url'] . '/pub/', '#');
    $html = preg_replace("#(<img\b[^>]*\ssrc=\")$site(" . preg_quote(rb_url('file/'), '#') . '\d+)(?:\?s=thumb)?"#i', '$1$2"', $html) ?? $html;
    return preg_replace_callback("#(<img\b[^>]*\ssrc=\")$site{$pub}([A-Za-z0-9_\-./]+)\"#i", function ($m) {
        $id = val('SELECT id FROM ' . t('files') . " WHERE kind = 'image' AND deleted_at IS NULL AND (path = ? OR thumb_path = ?) LIMIT 1", [$m[2], $m[2]]);
        return $id ? $m[1] . rb_url('file/' . $id) . '"' : $m[0];
    }, $html) ?? $html;
}

/** 지워진 사진은 본문에서 뺀다 (깨진 그림이 남지 않게). 저장된 본문은 그대로 두고 보여 줄 때만 */
function rb_body_drop_missing(string $body): string
{
    $re = '#<img\b[^>]*\ssrc="' . preg_quote(rb_url('file/'), '#') . '(\d+)"[^>]*>#';
    if (!preg_match_all($re, $body, $m)) return $body;
    $files = files_by_ids($m[1]);
    return preg_replace_callback($re, fn($x) => isset($files[(int)$x[1]]) ? $x[0] : '', $body) ?? $body;
}

/** 원래 파일 이름 정리 (경로·제어 문자 제거, 100자) */
function rb_clean_filename(string $n): string
{
    $n = basename(str_replace('\\', '/', $n));
    if (class_exists('Normalizer')) $n = \Normalizer::normalize($n) ?: $n; // 맥은 한글을 자모로 풀어 보낸다 (편집기도 합쳐서 보낸다)
    $n = preg_replace('/[\x00-\x1f\x7f"<>|:*?]/u', '', $n) ?? '';
    $n = trim($n, " .");
    if ($n === '') $n = 'file';
    if (mb_strlen($n) > 100) {
        $ext = pathinfo($n, PATHINFO_EXTENSION);
        $n = mb_substr(pathinfo($n, PATHINFO_FILENAME), 0, 90) . ($ext !== '' ? ".$ext" : '');
    }
    return $n;
}
