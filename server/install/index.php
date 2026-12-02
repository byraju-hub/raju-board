<?php
declare(strict_types=1);

// 설치·갱신 화면 (/board/install/).
// 처음: 환경 점검 → DB 연결과 raju-auth 찾기 → 표 만들기, raju-auth 에 등록, attach/ 만들기, 설정 파일 쓰기.
// 설치한 뒤: 새 버전을 덮어쓰고 이 화면을 열면 표 변경을 적용하고 raju-auth 에 새 버전을 알린다.

namespace RajuBoard;

use PDO, Throwable, RajuAuthClient;

require dirname(__DIR__) . '/lib/bootstrap.php';
require dirname(__DIR__) . '/lib/migrate.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

session_name('rb_install');
session_set_cookie_params(['path' => dirname((string)$_SERVER['SCRIPT_NAME']) . '/', 'httponly' => true, 'samesite' => 'Strict', 'secure' => rb_is_https()]);
session_start();
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));

/** 이 프로그램이 놓인 주소 (예: /board) */
$base = rtrim(str_replace('\\', '/', dirname((string)$_SERVER['SCRIPT_NAME'], 2)), '/');

function install_page(string $title, string $body): never
{
    echo '<!DOCTYPE html><html lang="ko"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">'
        . '<title>' . e($title) . ' - raju-board 설치</title><style>
        body{font-family:system-ui,-apple-system,"Apple SD Gothic Neo","Malgun Gothic",sans-serif;margin:0;background:#f6f7f8;color:#1f2328;line-height:1.6}
        main{max-width:640px;margin:40px auto;background:#fff;border:1px solid #e3e5e8;border-radius:10px;padding:28px 32px}
        h1{font-size:1.4rem;margin:0 0 4px}.sub{color:#6b7076;margin:0 0 20px}
        label{display:block;margin:14px 0 4px;font-weight:600;font-size:.95rem}.hint{color:#6b7076;font-size:.85rem;font-weight:400}
        input[type=text],input[type=password]{width:100%;box-sizing:border-box;min-height:40px;padding:0 10px;border:1px solid #ccd0d4;border-radius:6px;font:inherit}
        button{margin-top:20px;min-height:44px;padding:0 20px;border:0;border-radius:6px;background:#2f5d50;color:#fff;font:inherit;font-weight:600;cursor:pointer}
        .err{background:#fdecea;border:1px solid #f2b8b5;border-radius:6px;padding:10px 14px}.ok{background:#e8f3ee;border:1px solid #b6d8c7;border-radius:6px;padding:10px 14px}
        table{border-collapse:collapse;width:100%;font-size:.92rem}td{padding:6px 4px;border-bottom:1px solid #eee}td:last-child{text-align:right}
        fieldset{border:1px solid #e3e5e8;border-radius:8px;margin:18px 0 0;padding:4px 16px 16px}legend{font-weight:700;padding:0 6px}
        code{background:#f0f1f2;padding:1px 5px;border-radius:4px}
        </style></head><body><main>' . $body . '<p class="sub" style="margin-top:28px;font-size:.85rem">raju-board ' . e(RB_VERSION) . ' · <a href="https://github.com/byraju-hub/raju-board">소스와 새 버전</a></p></main></body></html>';
    exit;
}

function env_checks(): array
{
    $dataOk = is_dir(RB_DATA) && is_writable(RB_DATA);
    return [
        ['PHP 8.1 이상', PHP_VERSION_ID >= 80100, PHP_VERSION],
        ['PDO MySQL', extension_loaded('pdo_mysql'), ''],
        ['GD 와 WebP (사진 줄이기)', function_exists('imagewebp'), ''],
        ['DOM (본문 정리)', class_exists('DOMDocument'), ''],
        ['mbstring', extension_loaded('mbstring'), ''],
        ['fileinfo (파일 종류 확인)', class_exists('finfo'), ''],
        ['data 폴더 쓰기', $dataOk, $dataOk ? '' : 'FTP 에서 board/data 폴더 권한을 707 로 바꿔 주세요'],
    ];
}

// ---------- 이미 설치됨: 표 변경 적용, raju-auth 에 새 버전 알리기 ----------
if (rb_installed()) {
    try {
        $pdo = db();
        $done = rb_migrate($pdo);
        $c = rb_config();
        $found = RajuAuthClient::detect($pdo, $c['auth_prefix']);
        if (!$found['installed']) throw new \RuntimeException('같은 데이터베이스에서 raju-auth 를 찾지 못했습니다.');
        if ($found['contract'] < RB_AUTH_CONTRACT) throw new \RuntimeException('raju-auth 를 새 버전으로 올려 주세요 (연결 규칙 ' . RB_AUTH_CONTRACT . ' 이상 필요, 지금 ' . $found['contract'] . ').');
        RajuAuthClient::register($pdo, $c['auth_prefix'], app_registration($c['base']));
        $prep = attach_prepare();
        install_page('설치되어 있습니다', '<h1>설치되어 있습니다</h1><p class="sub">raju-board ' . e(RB_VERSION) . '</p>'
            . ($done ? '<p class="ok">데이터베이스 구조를 ' . e(implode(', ', $done)) . '번까지 새로 적용했습니다.</p>' : '<p class="ok">데이터베이스 구조가 최신입니다.</p>')
            . ($prep ? '<p class="err">' . e($prep) . '</p>' : '')
            . '<p><a href="' . e($c['base'] . '/') . '">게시판 보기</a> · <a href="' . e($c['base'] . '/admin/') . '">관리 화면</a></p>');
    } catch (Throwable $e) {
        install_page('문제가 있습니다', '<h1>문제가 있습니다</h1><p class="err">' . e($e->getMessage()) . '</p>');
    }
}

function app_registration(string $base): array
{
    return ['code' => RB_APP_CODE, 'name' => '게시판', 'base_path' => $base . '/', 'callback_path' => $base . '/api/auth/callback',
        'required_level' => 1, 'signup_mode' => 'open', 'sort_order' => 10, 'version' => RB_VERSION];
}

// ---------- 처음 설치 ----------
$checks = env_checks();
$envOk = !in_array(false, array_column($checks, 1), true);
$siteRoot = dirname(RB_ROOT);
$f = [
    'host' => 'localhost', 'name' => '', 'user' => '', 'auth_prefix' => 'au_', 'auth_url' => '/auth',
    'attach_dir' => str_replace('\\', '/', $siteRoot) . '/attach', 'attach_url' => '/attach', 'site_name' => '', 'samples' => '1',
];
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($f as $k => $_) if (isset($_POST[$k])) $f[$k] = trim((string)$_POST[$k]);
    if (!isset($_POST['samples'])) $f['samples'] = '';
    $pass = (string)($_POST['pass'] ?? '');
    try {
        if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) throw new \RuntimeException('화면이 오래되었습니다. 다시 시도해 주세요.');
        if (!$envOk) throw new \RuntimeException('환경 점검을 먼저 통과해야 합니다.');
        if (!preg_match('/^[a-z][a-z0-9]{0,14}_$/', $f['auth_prefix'])) throw new \RuntimeException('raju-auth 표 앞글자가 올바르지 않습니다.');
        if (!RajuAuthClient::isSafePath($f['auth_url'])) throw new \RuntimeException('raju-auth 주소는 /auth 처럼 / 로 시작하는 경로로 적어 주세요.');
        if (!RajuAuthClient::isSafePath($f['attach_url'])) throw new \RuntimeException('파일 주소는 /attach 처럼 / 로 시작하는 경로로 적어 주세요.');
        if ($f['attach_dir'] === '' || str_starts_with(str_replace('\\', '/', $f['attach_dir']) . '/', str_replace('\\', '/', RB_ROOT) . '/')) {
            throw new \RuntimeException('파일 저장 폴더는 board 폴더 밖이어야 합니다 (새 버전을 덮어쓸 때 지워지지 않게).');
        }
        $pdo = rb_connect(['host' => $f['host'], 'name' => $f['name'], 'user' => $f['user'], 'pass' => $pass]);
        $found = RajuAuthClient::detect($pdo, $f['auth_prefix']);
        if (!$found['installed']) throw new \RuntimeException('이 데이터베이스에서 raju-auth 를 찾지 못했습니다. raju-auth 를 먼저 같은 데이터베이스에 설치해 주세요.');
        if ($found['contract'] < RB_AUTH_CONTRACT) throw new \RuntimeException('raju-auth 를 새 버전으로 올려 주세요 (연결 규칙 ' . RB_AUTH_CONTRACT . ' 이상 필요, 지금 ' . $found['contract'] . ').');

        rb_migrate($pdo);
        RajuAuthClient::register($pdo, $f['auth_prefix'], app_registration($base));
        $config = [
            'db' => ['host' => $f['host'], 'name' => $f['name'], 'user' => $f['user'], 'pass' => $pass],
            'base' => $base, 'auth_prefix' => $f['auth_prefix'], 'auth_url' => rtrim($f['auth_url'], '/'),
            'attach_dir' => rtrim(str_replace('\\', '/', $f['attach_dir']), '/'), 'attach_url' => rtrim($f['attach_url'], '/'),
            'layout' => '', 'force_https' => rb_is_https(),
        ];
        $php = "<?php\n// raju-board 설정 (설치 화면이 만듦). 이 파일은 웹에서 열리지 않습니다.\n// layout: 사이트 화면 틀 파일 (사이트 폴더 기준 경로, 예: 'theme/board-layout.php'). 빈 값이면 기본 틀.\nreturn " . var_export($config, true) . ";\n";
        if (@file_put_contents(RB_DATA . '/config.php', $php, LOCK_EX) === false) throw new \RuntimeException('설정 파일을 쓰지 못했습니다. data 폴더 권한을 확인해 주세요.');
        @chmod(RB_DATA . '/config.php', 0600);
        rb_config(true);
        if ($err = attach_prepare()) throw new \RuntimeException($err);
        if ($f['site_name'] !== '') setting_set('site_name', mb_substr($f['site_name'], 0, 60));
        if ($f['samples'] && !val('SELECT COUNT(*) FROM ' . t('boards'))) {
            $i = 10;
            foreach ([['notice', '공지', 'normal'], ['gallery', '사진', 'gallery'], ['video', '영상', 'video'], ['files', '자료실', 'files']] as [$slug, $name, $kind]) {
                board_save(['slug' => $slug, 'name' => $name, 'kind' => $kind, 'sort_order' => $i]);
                $i += 10;
            }
        }
        unset($_SESSION['csrf']);
        install_page('설치를 마쳤습니다', '<h1>설치를 마쳤습니다</h1><p class="ok">raju-board ' . e(RB_VERSION) . ' 를 설치하고 raju-auth 에 "게시판"으로 등록했습니다.</p>'
            . '<p>게시판 관리자는 raju-auth 의 최고관리자, 그리고 raju-auth 관리 화면에서 "게시판" 책임자로 지정한 사람입니다.</p>'
            . '<p><a href="' . e($base . '/') . '">게시판 보기</a> · <a href="' . e($base . '/admin/') . '">관리 화면</a></p>');
    } catch (Throwable $e) {
        $error = $e instanceof \PDOException ? '데이터베이스에 연결하지 못했습니다. 주소·이름·아이디·비밀번호를 확인해 주세요.' : $e->getMessage();
    }
}

$rows = '';
foreach ($checks as [$label, $ok, $note]) $rows .= '<tr><td>' . e($label) . ($note !== '' ? ' <span class="hint">' . e($note) . '</span>' : '') . '</td><td>' . ($ok ? '✓' : '✗') . '</td></tr>';
$in = fn(string $k, string $label, string $hint = '', string $type = 'text') => '<label for="' . $k . '">' . e($label) . ($hint !== '' ? ' <span class="hint">' . e($hint) . '</span>' : '') . '</label>'
    . '<input type="' . $type . '" id="' . $k . '" name="' . $k . '" value="' . ($type === 'password' ? '' : e($f[$k] ?? '')) . '" autocomplete="off">';
install_page('설치', '<h1>raju-board 설치</h1><p class="sub">게시판·갤러리 모듈. raju-auth(통합 로그인)와 같은 데이터베이스에 설치합니다.</p>'
    . ($error !== '' ? '<p class="err">' . e($error) . '</p>' : '')
    . '<fieldset><legend>환경 점검</legend><table>' . $rows . '</table></fieldset>'
    . '<form method="post"><input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">'
    . '<fieldset><legend>데이터베이스</legend>' . $in('host', '주소', '카페24는 보통 localhost') . $in('name', '데이터베이스 이름') . $in('user', '아이디') . $in('pass', '비밀번호', '', 'password') . '</fieldset>'
    . '<fieldset><legend>raju-auth</legend>' . $in('auth_prefix', '표 앞글자', '기본 au_') . $in('auth_url', '주소', '기본 /auth') . '</fieldset>'
    . '<fieldset><legend>올린 파일</legend>' . $in('attach_dir', '저장 폴더', 'board 폴더 밖') . $in('attach_url', '웹 주소', '저장 폴더가 웹에서 열리는 주소') . '</fieldset>'
    . '<fieldset><legend>사이트</legend>' . $in('site_name', '이름', '기본 화면 틀의 제목 (사이트 틀을 쓰면 비워도 됨)')
    . '<label><input type="checkbox" name="samples" value="1"' . ($f['samples'] ? ' checked' : '') . '> 기본 게시판 만들기 <span class="hint">공지, 사진, 영상, 자료실</span></label></fieldset>'
    . '<button type="submit"' . ($envOk ? '' : ' disabled') . '>설치하기</button></form>');
