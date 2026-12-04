<?php
declare(strict_types=1);

namespace RajuBoard;

// raju-board 공통 시작. 방문자 화면(index.php), 관리 API(api/index.php), embed.php, 설치 화면이 모두 이 파일로 시작한다.

const RB_VERSION = '0.1.0';
/** 필요한 raju-auth 연결 규칙 최소 버전 */
const RB_AUTH_CONTRACT = 5;
const RB_APP_CODE = 'board';
const RB_PREFIX = 'rb_';

define(__NAMESPACE__ . '\RB_ROOT', dirname(__DIR__));
define(__NAMESPACE__ . '\RB_DATA', RB_ROOT . '/data');

if (!\class_exists('RajuAuthClient', false)) require __DIR__ . '/raju-auth-client.php'; // 사이트가 같은 파일을 이미 불렀을 수 있다
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/http.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/icons.php';
require_once __DIR__ . '/boards.php';
require_once __DIR__ . '/posts.php';
require_once __DIR__ . '/files.php';
require_once __DIR__ . '/sanitize.php';
require_once __DIR__ . '/youtube.php';
require_once __DIR__ . '/audit.php';

// 사이트 화면이 embed.php 로 부를 때는 사이트 전체의 시간대·글자 설정을 바꾸지 않는다 (embed.php 가 함수 안에서만 잠시 바꾼다)
if (!defined(__NAMESPACE__ . '\RB_EMBED')) {
    date_default_timezone_set('Asia/Seoul');
    mb_internal_encoding('UTF-8');
}

/** data/config.php 의 설정. 설치 전이면 null. */
function rb_config(bool $reload = false): ?array
{
    static $c = false;
    if ($c === false || $reload) {
        $f = RB_DATA . '/config.php';
        $c = is_file($f) ? (require $f) : null;
        if (is_array($c)) {
            $c += ['base' => '/board', 'auth_prefix' => 'au_', 'auth_url' => '/auth', 'attach_dir' => dirname(RB_ROOT) . '/attach', 'attach_url' => '/attach', 'layout' => '', 'force_https' => false];
            $c['base'] = rtrim((string)$c['base'], '/');
            $c['attach_url'] = rtrim((string)$c['attach_url'], '/');
        }
    }
    return $c ?: null;
}

function rb_installed(): bool
{
    return rb_config() !== null;
}

/** 이 프로그램의 주소 앞부분 (예: /board). 끝에 / 없음. */
function rb_base(): string
{
    return rb_config()['base'] ?? '/board';
}

/** 방문자 화면 주소 */
function rb_url(string $path = '', array $query = []): string
{
    $u = rb_base() . '/' . ltrim($path, '/');
    $query = array_filter($query, fn($v) => $v !== null && $v !== '');
    return $query ? $u . '?' . http_build_query($query) : $u;
}

function rb_is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

/** 설정에서 https 를 강제하면 http 요청을 https 로 보낸다 (카페24는 자동으로 넘기지 않는다). */
function rb_force_https(): void
{
    if (!(rb_config()['force_https'] ?? false) || rb_is_https() || PHP_SAPI === 'cli') return;
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if ($host === '' || !preg_match('/^[A-Za-z0-9.\-:\[\]]+$/', $host)) return;
    header('Location: https://' . $host . ($_SERVER['REQUEST_URI'] ?? '/'), true, 301);
    exit;
}

/** HTML 글자 바꾸기 */
function e(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
