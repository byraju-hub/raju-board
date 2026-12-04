<?php
declare(strict_types=1);

namespace RajuBoard;

// 요청과 응답 도우미.

function rb_security_headers(): void
{
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    if (rb_is_https()) header('Strict-Transport-Security: max-age=15552000');
}

function req_method(): string
{
    return strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
}

function json_out(mixed $data = null, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

/** 실패 응답. $extra 는 error 안에 함께 담는다 (예: 로그인할 주소 url) */
function json_fail(string $code, string $message, int $status = 400, array $extra = []): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok' => false, 'error' => ['code' => $code, 'message' => $message] + $extra], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** 요청 본문(JSON)을 배열로. */
function body(): array
{
    static $b = null;
    if ($b === null) {
        $raw = file_get_contents('php://input');
        $d = $raw === '' || $raw === false ? [] : json_decode($raw, true);
        if (!is_array($d)) json_fail('bad_json', '요청 내용을 읽지 못했습니다.', 400);
        $b = $d;
    }
    return $b;
}

function in_str(array $src, string $k, int $max = 200): string
{
    $v = $src[$k] ?? '';
    if (!is_scalar($v)) return '';
    $v = trim((string)$v);
    return mb_substr(preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u', '', $v) ?? '', 0, $max);
}

function in_int(array $src, string $k, int $default = 0): int
{
    $v = $src[$k] ?? null;
    return is_numeric($v) ? (int)$v : $default;
}

/** 다른 사이트에서 보낸 요청이면 막는다 (Origin 의 주소·포트가 이 사이트와 다를 때). */
function check_origin(): void
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin === '' || $origin === 'null') return;
    $o = parse_url($origin);
    // 브라우저는 기본 포트(80, 443)를 Origin 에 적지 않고, Host 도 기본 포트면 포트를 붙이지 않는다
    $oh = strtolower((string)($o['host'] ?? '')) . (isset($o['port']) ? ':' . $o['port'] : '');
    $hh = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $hh = preg_replace('/:(80|443)$/', '', $hh);
    if ($oh === '' || $oh !== $hh) json_fail('forbidden_origin', '허용되지 않는 요청입니다.', 403);
}

function client_ip(): string
{
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}
