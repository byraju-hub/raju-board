<?php
declare(strict_types=1);

// 사이트 화면에서 게시판 내용을 가져다 쓸 때 부른다. 예 (사이트의 메인 화면 PHP):
//
//   require $_SERVER['DOCUMENT_ROOT'] . '/board/embed.php';
//   foreach (rb_latest('notice', 5) as $p) echo '<a href="' . htmlspecialchars($p['url']) . '">' . htmlspecialchars($p['title']) . '</a>';
//   foreach (rb_latest_photos('gallery', 8) as $p) echo '<img src="' . htmlspecialchars($p['thumb']) . '" alt="">';
//
// 누구나 읽을 수 있는(공개) 게시판의 게시된 글만 돌려준다. 로그인 상태는 보지 않는다.
// 설치 전이거나 게시판이 없으면 빈 배열을 돌려준다(사이트 화면이 깨지지 않게).
// raju-board 의 내부 함수는 모두 RajuBoard 이름공간에 있어서 사이트의 함수 이름과 겹치지 않는다. 여기의 세 함수만 전역이다.

namespace {
    if (!defined('RajuBoard\RB_EMBED')) define('RajuBoard\RB_EMBED', true); // 사이트의 시간대·글자 설정을 건드리지 않게
    require_once __DIR__ . '/lib/bootstrap.php';

    /**
     * 최근 글. 상단 고정 글을 먼저 보이려면 $pinnedFirst.
     * @return list<array{id: int, title: string, url: string, date: string, excerpt: string, author: string, thumb: ?string, pinned: bool}>
     */
    function rb_latest(string $slug, int $limit = 5, bool $pinnedFirst = false): array
    {
        return \RajuBoard\embed_latest($slug, $limit, $pinnedFirst);
    }

    /** 최근 사진 (대표 사진이나 영상 썸네일이 있는 글만, $limit 개까지 채운다) */
    function rb_latest_photos(string $slug, int $limit = 8): array
    {
        return \RajuBoard\embed_latest($slug, $limit, false, true);
    }

    /** 공개 게시판의 이름과 주소 (사이트 메뉴를 만들 때) */
    function rb_boards(): array
    {
        return \RajuBoard\embed_boards();
    }
}

namespace RajuBoard {
    use Throwable;

    /** 사이트의 시간대를 잠시 서울로 두고 부른다 (게시 시각·고정 기한 비교가 DB 와 맞도록), 끝나면 되돌린다 */
    function embed_seoul(callable $fn): mixed
    {
        $tz = date_default_timezone_get();
        date_default_timezone_set('Asia/Seoul');
        try {
            return $fn();
        } finally {
            date_default_timezone_set($tz);
        }
    }

    function embed_latest(string $slug, int $limit, bool $pinnedFirst, bool $photosOnly = false): array
    {
        try {
            return embed_seoul(fn() => embed_latest_rows($slug, $limit, $pinnedFirst, $photosOnly));
        } catch (Throwable $e) {
            error_log('[raju-board] embed: ' . $e->getMessage());
            return [];
        }
    }

    function embed_latest_rows(string $slug, int $limit, bool $pinnedFirst, bool $photosOnly): array
    {
        if (!rb_installed()) return [];
        $b = board_by_slug($slug);
        if (!$b || !board_is_public($b)) return [];
        $limit = max(1, min(50, $limit));
        $order = ($pinnedFirst ? RB_POST_PINNED . ' DESC, ' : '') . 'p.published_at DESC, p.id DESC';
        // 사진만: 대표 사진(지워지지 않은 것)이나 영상이 있는 글만 골라 $limit 개를 채운다
        $photo = $photosOnly ? ' AND (p.video_id IS NOT NULL OR EXISTS (SELECT 1 FROM ' . t('files') . ' f WHERE f.id = p.cover_file_id AND f.deleted_at IS NULL))' : '';
        $ps = array_map(post_decode(...), rows('SELECT p.* FROM ' . t('posts') . ' p WHERE p.board_id = ? AND ' . RB_POST_VISIBLE . $photo . " ORDER BY $order LIMIT $limit", [$b['id']]));
        $covers = files_by_ids(array_filter(array_column($ps, 'cover_file_id')));
        return array_map(fn($p) => [
            'id' => $p['id'], 'title' => $p['title'], 'url' => rb_url($b['slug'] . '/' . $p['id']), 'date' => (string)$p['published_at'],
            'excerpt' => $p['excerpt'], 'author' => $p['author_name'], 'pinned' => post_pinned($p),
            'thumb' => $p['video_id'] ? youtube_thumb($p['video_id']) : (isset($covers[$p['cover_file_id']]) ? file_url($covers[$p['cover_file_id']], 'thumb') : null),
        ], $ps);
    }

    function embed_boards(): array
    {
        try {
        if (!rb_installed()) return [];
            return array_map(fn($b) => ['slug' => $b['slug'], 'name' => $b['name'], 'kind' => $b['kind'], 'url' => rb_url($b['slug'])],
                array_values(array_filter(boards_all(true), board_is_public(...))));
        } catch (Throwable) {
            return [];
        }
    }
}
