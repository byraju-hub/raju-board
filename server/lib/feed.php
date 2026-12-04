<?php
declare(strict_types=1);

namespace RajuBoard;

// 검색 엔진과 구독용 주소. 공개 게시판(누구나 읽기, 사용 중)의 게시한 글만 내보낸다.
//   /board/sitemap.xml       사이트맵 (게시판 목록과 글 주소)
//   /board/{게시판}/feed      RSS (최근 글 20개)

function rb_xml(string $s): string
{
    return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** 공개 게시판들 */
function feed_boards(): array
{
    return array_values(array_filter(boards_all(true), board_is_public(...)));
}

function rb_sitemap(): never
{
    $boards = feed_boards();
    $out = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
    $out .= '<url><loc>' . rb_xml(rb_abs_url(rb_url(''))) . "</loc></url>\n";
    $slug = [];
    foreach ($boards as $b) {
        $slug[$b['id']] = $b['slug'];
        $out .= '<url><loc>' . rb_xml(rb_abs_url(rb_url($b['slug']))) . "</loc></url>\n";
    }
    if ($slug) {
        $ids = array_keys($slug);
        foreach (rows('SELECT p.id, p.board_id, p.updated_at FROM ' . t('posts') . ' p WHERE p.board_id IN (' . in_marks($ids) . ') AND ' . RB_POST_VISIBLE
            . ' ORDER BY p.published_at DESC LIMIT 5000', $ids) as $p) {
            $out .= '<url><loc>' . rb_xml(rb_abs_url(rb_url($slug[(int)$p['board_id']] . '/' . $p['id']))) . '</loc><lastmod>'
                . date('Y-m-d', strtotime((string)$p['updated_at'])) . "</lastmod></url>\n";
        }
    }
    header('Content-Type: application/xml; charset=utf-8');
    header('Cache-Control: public, max-age=3600');
    echo $out . '</urlset>';
    exit;
}

function rb_feed(array $board): never
{
    if (!board_is_public($board)) rb_message('구독할 수 없는 게시판입니다', '누구나 읽을 수 있는 게시판만 구독할 수 있습니다.', 404);
    $posts = array_map(post_decode(...), rows('SELECT p.* FROM ' . t('posts') . ' p WHERE p.board_id = ? AND ' . RB_POST_VISIBLE . ' ORDER BY p.published_at DESC, p.id DESC LIMIT 20', [$board['id']]));
    $site = (string)setting('site_name');
    $link = rb_abs_url(rb_url($board['slug']));
    $out = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<rss version="2.0" xmlns:dc="http://purl.org/dc/elements/1.1/"><channel>' . "\n"
        . '<title>' . rb_xml($board['name'] . ($site !== '' ? " - $site" : '')) . '</title>' . "\n"
        . '<link>' . rb_xml($link) . '</link>' . "\n"
        . '<description>' . rb_xml($board['description'] !== '' ? $board['description'] : $board['name']) . '</description>' . "\n"
        . '<language>ko</language>' . "\n";
    if ($posts) $out .= '<lastBuildDate>' . date(DATE_RSS, strtotime((string)$posts[0]['published_at'])) . "</lastBuildDate>\n";
    foreach ($posts as $p) {
        $url = rb_abs_url(rb_url($board['slug'] . '/' . $p['id']));
        $out .= '<item><title>' . rb_xml($p['title']) . '</title><link>' . rb_xml($url) . '</link><guid isPermaLink="true">' . rb_xml($url) . '</guid>'
            . '<pubDate>' . date(DATE_RSS, strtotime((string)$p['published_at'])) . '</pubDate>'
            . (($board['options']['show_author'] ?? true) !== false ? '<dc:creator>' . rb_xml($p['author_name']) . '</dc:creator>' : '')
            . '<description>' . rb_xml((string)$p['excerpt']) . "</description></item>\n";
    }
    header('Content-Type: application/rss+xml; charset=utf-8');
    header('Cache-Control: public, max-age=600');
    echo $out . '</channel></rss>';
    exit;
}
