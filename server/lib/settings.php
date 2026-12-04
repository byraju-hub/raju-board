<?php
declare(strict_types=1);

namespace RajuBoard;

// 사이트 설정 (rb_settings 의 k → JSON 값). 없는 값은 기본값.

const RB_DEFAULT_SETTINGS = [
    'site_name' => '',               // 기본 틀의 제목 (사이트 틀을 쓰면 사이트가 정함)
    'accent_color' => '',            // 포인트 색 (#rrggbb). 비우면 기본 색, 또는 사이트 CSS 의 --rb-accent
    'font' => '',                    // 글꼴 (RB_FONTS 의 키). 비우면 기기 글꼴, 'site' 면 사이트 틀의 글꼴
    'quota_mb' => 10240,             // 호스팅 용량 (저장공간 관리의 막대 기준)
    'upload_max_mb' => 50,           // 파일 한 개 최대 크기 (PHP 설정보다 크게 잡아도 PHP 값이 우선)
    'image_large' => 1920,           // 보기용 사진의 긴 변
    'image_thumb' => 480,            // 목록용 사진의 긴 변
    'image_quality' => 82,           // WebP 품질
    'trash_days' => 30,              // 휴지통 보관 일수
    'external_images' => true,       // 본문에 다른 사이트의 사진 주소(https)를 넣어도 되는가. 끄면 이 사이트에 올린 사진만 남는다
    'file_exts' => ['pdf', 'hwp', 'hwpx', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'zip', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'mp3', 'm4a', 'mp4'],
];

/** 어떤 설정으로도 올릴 수 없는 확장자 (서버에서 실행되거나 브라우저가 화면으로 여는 것) */
const RB_BLOCKED_EXTS = ['php', 'phtml', 'php3', 'php4', 'php5', 'php7', 'php8', 'phar', 'phps', 'pht', 'cgi', 'pl', 'py', 'sh', 'asp', 'aspx', 'jsp',
    'htm', 'html', 'xhtml', 'shtml', 'svg', 'svgz', 'js', 'mjs', 'xml', 'htaccess', 'htpasswd', 'exe', 'bat', 'cmd', 'com', 'msi', 'dll', 'vbs', 'ps1', 'jar'];

function setting(string $k): mixed
{
    $all = settings_all();
    return $all[$k] ?? (RB_DEFAULT_SETTINGS[$k] ?? null);
}

function settings_all(bool $fresh = false): array
{
    static $s = null;
    if ($s === null || $fresh) {
        $s = RB_DEFAULT_SETTINGS;
        foreach (rows('SELECT k, v FROM ' . t('settings')) as $r) $s[$r['k']] = json_decode((string)$r['v'], true);
    }
    return $s;
}

function setting_set(string $k, mixed $v): void
{
    q('INSERT INTO ' . t('settings') . ' (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [$k, json_encode($v, JSON_UNESCAPED_UNICODE)]);
    settings_all(true);
}

/** 바꿀 수 있는 설정을 검사해 저장한다. 잘못된 값이면 예외 메시지 문자열을 돌려준다. */
function settings_update(array $in): ?string
{
    $set = [];
    if (array_key_exists('site_name', $in)) $set['site_name'] = in_str($in, 'site_name', 60);
    if (array_key_exists('accent_color', $in)) {
        $c = strtolower(in_str($in, 'accent_color', 7));
        if ($c !== '' && !preg_match('/^#[0-9a-f]{6}$/', $c)) return '포인트 색은 #1d5b8f 처럼 # 과 여섯 자리로 적어 주세요.';
        $set['accent_color'] = $c;
    }
    if (array_key_exists('font', $in)) {
        $f = in_str($in, 'font', 40);
        if (!isset(RB_FONTS[$f])) return '고를 수 없는 글꼴입니다.';
        $set['font'] = $f;
    }
    foreach (['quota_mb' => [100, 1048576], 'upload_max_mb' => [1, 2048], 'image_large' => [800, 4096], 'image_thumb' => [160, 1200],
        'image_quality' => [50, 95], 'trash_days' => [1, 365]] as $k => [$min, $max]) {
        if (!array_key_exists($k, $in)) continue;
        $v = in_int($in, $k, -1);
        if ($v < $min || $v > $max) return "$k 값은 $min ~ $max 사이여야 합니다.";
        $set[$k] = $v;
    }
    if (array_key_exists('external_images', $in)) $set['external_images'] = !empty($in['external_images']);
    if (array_key_exists('file_exts', $in)) {
        $list = is_array($in['file_exts']) ? $in['file_exts'] : preg_split('/[\s,]+/', (string)$in['file_exts']);
        $exts = [];
        foreach ($list as $x) {
            $x = strtolower(ltrim(trim((string)$x), '.'));
            if ($x === '') continue;
            if (!preg_match('/^[a-z0-9]{1,10}$/', $x)) return "확장자 '$x' 는 쓸 수 없습니다.";
            if (in_array($x, RB_BLOCKED_EXTS, true)) return "'$x' 파일은 보안 때문에 올릴 수 없습니다.";
            $exts[] = $x;
        }
        $set['file_exts'] = array_values(array_unique($exts));
    }
    foreach ($set as $k => $v) setting_set($k, $v);
    return null;
}

function rb_meta(string $k): mixed
{
    $v = val('SELECT v FROM ' . t('meta') . ' WHERE k = ?', [$k]);
    return $v === null ? null : json_decode((string)$v, true);
}

function rb_meta_set(string $k, mixed $v): void
{
    q('INSERT INTO ' . t('meta') . ' (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [$k, json_encode($v, JSON_UNESCAPED_UNICODE)]);
}

/**
 * 새 버전 알림 (관리자 화면): GitHub 의 최신 Release 를 하루에 한 번만 물어보고 rb_meta 에 기억한다.
 * 이 사이트의 정보는 아무것도 보내지 않는다. 받지 못하면 조용히 넘어간다.
 * @return array{version: string, url: string}|null 지금보다 새 버전이 있으면
 */
function rb_update_available(): ?array
{
    $c = rb_meta('update_check');
    $c = is_array($c) ? $c : [];
    $today = date('Y-m-d');
    if (($c['day'] ?? '') !== $today) {
        $c['day'] = $today;
        rb_meta_set('update_check', $c); // 받지 못해도 오늘은 다시 묻지 않는다
        if (function_exists('curl_init') && !getenv('RB_OFFLINE')) {
            $ch = curl_init('https://api.github.com/repos/byraju-hub/raju-board/releases/latest');
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 4, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_HTTPHEADER => ['Accept: application/vnd.github+json', 'User-Agent: raju-board']]);
            $res = curl_exec($ch);
            $j = is_string($res) && (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200 ? json_decode($res, true) : null;
            $tag = is_array($j) && is_string($j['tag_name'] ?? null) ? ltrim($j['tag_name'], 'vV') : '';
            if (preg_match('/^\d+\.\d+\.\d+$/', $tag) && is_string($j['html_url'] ?? null) && str_starts_with($j['html_url'], 'https://github.com/')) {
                $c['latest'] = $tag;
                $c['url'] = $j['html_url'];
                rb_meta_set('update_check', $c);
            }
        }
    }
    $v = (string)($c['latest'] ?? '');
    return $v !== '' && version_compare($v, RB_VERSION, '>') ? ['version' => $v, 'url' => (string)$c['url']] : null;
}

const RB_DEFAULT_ACCENT = '#2f4a8a'; // raju-auth 와 같은 기본 색

/**
 * 포인트 색과 거기서 나온 색. accent 바탕 위 글자색(ink)과, 흰 바탕에 글자로 쓸 때의 색(text: 4.5:1 이 될 때까지 어둡게).
 * @return array{accent: string, ink: string, text: string, custom: bool}
 */
function rb_accent(): array
{
    $c = (string)setting('accent_color');
    $custom = (bool)preg_match('/^#[0-9a-f]{6}$/i', $c);
    if (!$custom) $c = RB_DEFAULT_ACCENT;
    $rgb = array_map('hexdec', str_split(substr($c, 1), 2));
    $lum = function (array $rgb): float {
        $l = array_map(function ($v) { $v /= 255; return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4; }, $rgb);
        return 0.2126 * $l[0] + 0.7152 * $l[1] + 0.0722 * $l[2];
    };
    $ink = (1.05 / ($lum($rgb) + 0.05)) >= 4.5 ? '#ffffff' : '#172033';
    $t = $rgb;
    for ($i = 0; $i < 30 && 1.05 / ($lum($t) + 0.05) < 4.5; $i++) $t = array_map(fn($v) => (int)round($v * 0.9), $t);
    return ['accent' => strtolower($c), 'ink' => $ink, 'text' => sprintf('#%02x%02x%02x', ...$t), 'custom' => $custom];
}

/**
 * 고를 수 있는 글꼴. 모두 상업적으로도 무료로 쓸 수 있는 글꼴(SIL 오픈 폰트 라이선스)이고, 웹폰트는 Google Fonts 와 jsDelivr 에서 받는다.
 * css 가 null 이면 내려받지 않는다. kind: sans(고딕) / serif(명조)
 */
const RB_FONT_FALLBACK_SANS = '"Apple SD Gothic Neo", "Malgun Gothic", system-ui, sans-serif';
const RB_FONT_FALLBACK_SERIF = '"Nanum Myeongjo", AppleMyungjo, Batang, serif';
const RB_FONTS = [
    '' => ['name' => '기기 기본 글꼴', 'kind' => 'sans', 'css' => null,
        'family' => '"Pretendard Variable", Pretendard, "Apple SD Gothic Neo", "Noto Sans KR", "Malgun Gothic", system-ui, sans-serif',
        'note' => '내려받지 않아 가장 빠릅니다. 윈도는 맑은 고딕, 아이폰·맥은 애플 고딕으로 보입니다.'],
    'site' => ['name' => '사이트 글꼴 따르기', 'kind' => 'sans', 'css' => null, 'family' => 'inherit',
        'note' => '사이트 틀(머리글·메뉴)이 쓰는 글꼴을 그대로 씁니다. 사이트 틀을 연결했을 때만 쓰세요.'],
    'pretendard' => ['name' => 'Pretendard', 'kind' => 'sans',
        'css' => 'https://cdn.jsdelivr.net/gh/orioncactus/pretendard@v1.3.9/dist/web/variable/pretendardvariable-dynamic-subset.min.css',
        'family' => '"Pretendard Variable", Pretendard, ' . RB_FONT_FALLBACK_SANS, 'note' => '화면용으로 많이 쓰는 깔끔한 고딕'],
    'noto-sans-kr' => ['name' => 'Noto Sans KR (본고딕)', 'kind' => 'sans',
        'css' => 'https://fonts.googleapis.com/css2?family=Noto+Sans+KR:wght@400;500;600;700&display=swap',
        'family' => '"Noto Sans KR", ' . RB_FONT_FALLBACK_SANS, 'note' => '구글과 어도비가 만든 표준 고딕'],
    'nanum-gothic' => ['name' => '나눔고딕', 'kind' => 'sans',
        'css' => 'https://fonts.googleapis.com/css2?family=Nanum+Gothic:wght@400;700&display=swap',
        'family' => '"Nanum Gothic", ' . RB_FONT_FALLBACK_SANS, 'note' => '네이버가 만든 익숙한 고딕'],
    'ibm-plex-sans-kr' => ['name' => 'IBM Plex Sans KR', 'kind' => 'sans',
        'css' => 'https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+KR:wght@400;500;600;700&display=swap',
        'family' => '"IBM Plex Sans KR", ' . RB_FONT_FALLBACK_SANS, 'note' => '단정하고 또렷한 고딕'],
    'gowun-dodum' => ['name' => '고운돋움', 'kind' => 'sans',
        'css' => 'https://fonts.googleapis.com/css2?family=Gowun+Dodum&display=swap',
        'family' => '"Gowun Dodum", ' . RB_FONT_FALLBACK_SANS, 'note' => '부드럽고 따뜻한 돋움 (굵기 한 가지)'],
    'noto-serif-kr' => ['name' => 'Noto Serif KR (본명조)', 'kind' => 'serif',
        'css' => 'https://fonts.googleapis.com/css2?family=Noto+Serif+KR:wght@400;500;600;700&display=swap',
        'family' => '"Noto Serif KR", ' . RB_FONT_FALLBACK_SERIF, 'note' => '구글과 어도비가 만든 표준 명조'],
    'nanum-myeongjo' => ['name' => '나눔명조', 'kind' => 'serif',
        'css' => 'https://fonts.googleapis.com/css2?family=Nanum+Myeongjo:wght@400;700&display=swap',
        'family' => '"Nanum Myeongjo", AppleMyungjo, Batang, serif', 'note' => '네이버가 만든 익숙한 명조'],
    'gowun-batang' => ['name' => '고운바탕', 'kind' => 'serif',
        'css' => 'https://fonts.googleapis.com/css2?family=Gowun+Batang:wght@400;700&display=swap',
        'family' => '"Gowun Batang", ' . RB_FONT_FALLBACK_SERIF, 'note' => '글이 긴 게시판에 어울리는 부드러운 바탕'],
];

/** 지금 고른 글꼴 (키를 붙여서) */
function rb_font(): array
{
    $k = (string)setting('font');
    if (!isset(RB_FONTS[$k])) $k = '';
    return ['key' => $k] + RB_FONTS[$k];
}

/** 관리 화면에 줄 글꼴 목록 */
function rb_font_list(): array
{
    $out = [];
    foreach (RB_FONTS as $k => $f) $out[] = ['key' => (string)$k] + $f;
    return $out;
}

/** 방문자 화면 <head> 에 넣을 글꼴 (기본 글꼴이면 빈 문자열) */
function rb_font_head(): string
{
    $f = rb_font();
    if ($f['key'] === '') return '';
    if ($f['key'] === 'site') return '<style>.rb{font-family:inherit}</style>' . "\n";
    $h = '';
    $host = (string)parse_url((string)$f['css'], PHP_URL_HOST);
    if ($host === 'fonts.googleapis.com') $h .= '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>' . "\n";
    $h .= '<link rel="stylesheet" href="' . e((string)$f['css']) . '">' . "\n";
    return $h . '<style>:root{--rb-font:' . $f['family'] . '}</style>' . "\n";
}
