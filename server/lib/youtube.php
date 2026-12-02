<?php
declare(strict_types=1);

namespace RajuBoard;

// 유튜브 영상. 영상 게시판의 글은 유튜브 주소를 갖고, 화면은 youtube-nocookie 로 넣는다.

/** 여러 모양의 유튜브 주소에서 영상 번호(11자)를 꺼낸다. 아니면 null. */
function youtube_id(string $url): ?string
{
    $url = trim($url);
    if (preg_match('/^[A-Za-z0-9_-]{11}$/', $url)) return $url;
    $p = parse_url($url);
    if (!$p || empty($p['host'])) return null;
    $host = strtolower(preg_replace('/^(www\.|m\.|music\.)/', '', $p['host']) ?? '');
    $path = $p['path'] ?? '';
    $id = null;
    if ($host === 'youtu.be') $id = trim($path, '/');
    elseif (in_array($host, ['youtube.com', 'youtube-nocookie.com'], true)) {
        if ($path === '/watch') {
            parse_str($p['query'] ?? '', $q);
            $id = is_string($q['v'] ?? null) ? $q['v'] : null;
        } elseif (preg_match('#^/(embed|shorts|live|v)/([^/?]+)#', $path, $m)) $id = $m[2];
    }
    return $id !== null && preg_match('/^[A-Za-z0-9_-]{11}$/', $id) ? $id : null;
}

/** 본문 iframe 에 허용하는 유튜브 주소. 맞으면 youtube-nocookie 주소로 바꿔 돌려준다. */
function youtube_embed_src(string $src): ?string
{
    if (!preg_match('#^https://(www\.)?(youtube\.com|youtube-nocookie\.com)/embed/([A-Za-z0-9_-]{11})(\?[A-Za-z0-9_=&;-]*)?$#', $src, $m)) return null;
    return 'https://www.youtube-nocookie.com/embed/' . $m[3] . ($m[4] ?? '');
}

function youtube_thumb(string $id): string
{
    return "https://i.ytimg.com/vi/$id/hqdefault.jpg";
}

/** 영상 제목 (유튜브 oEmbed). 받아 오지 못하면 null. allow_url_fopen 이 꺼진 호스팅이 있어 curl 을 쓴다. */
function youtube_title(string $id): ?string
{
    if (!function_exists('curl_init') || getenv('RB_OFFLINE')) return null;
    $ch = curl_init('https://www.youtube.com/oembed?format=json&url=' . rawurlencode("https://www.youtube.com/watch?v=$id"));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
    $res = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if (!is_string($res) || $code !== 200) return null;
    $j = json_decode($res, true);
    return is_string($j['title'] ?? null) ? mb_substr($j['title'], 0, 200) : null;
}
