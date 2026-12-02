<?php
declare(strict_types=1);

namespace RajuBoard;

// 사이트 설정 (rb_settings 의 k → JSON 값). 없는 값은 기본값.

const RB_DEFAULT_SETTINGS = [
    'site_name' => '',               // 기본 틀의 제목 (사이트 틀을 쓰면 사이트가 정함)
    'accent_color' => '',            // 포인트 색 (#rrggbb). 비우면 기본 색, 또는 사이트 CSS 의 --rb-accent
    'quota_mb' => 10240,             // 호스팅 용량 (저장공간 관리의 막대 기준)
    'upload_max_mb' => 50,           // 파일 한 개 최대 크기 (PHP 설정보다 크게 잡아도 PHP 값이 우선)
    'image_large' => 1920,           // 보기용 사진의 긴 변
    'image_thumb' => 480,            // 목록용 사진의 긴 변
    'image_quality' => 82,           // WebP 품질
    'trash_days' => 30,              // 휴지통 보관 일수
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
    foreach (['quota_mb' => [100, 1048576], 'upload_max_mb' => [1, 2048], 'image_large' => [800, 4096], 'image_thumb' => [160, 1200],
        'image_quality' => [50, 95], 'trash_days' => [1, 365]] as $k => [$min, $max]) {
        if (!array_key_exists($k, $in)) continue;
        $v = in_int($in, $k, -1);
        if ($v < $min || $v > $max) return "$k 값은 $min ~ $max 사이여야 합니다.";
        $set[$k] = $v;
    }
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
