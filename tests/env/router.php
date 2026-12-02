<?php
// 시험용 라우터 (PHP 내장 서버). 운영의 .htaccess 역할을 흉내 낸다. 배포하지 않는다.
//   /auth   raju-auth (그 저장소의 시험 라우터와 같은 규칙)
//   /board  raju-board
//   /attach 올린 파일 (prv 는 막음, PHP 실행 막음)
$u = rawurldecode((string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$root = __DIR__ . '/www';
$deny = function () {
    http_response_code(403);
    echo 'forbidden';
    return true;
};
$run = function (string $script) use ($root) {
    $_SERVER['SCRIPT_NAME'] = $script;
    $_SERVER['SCRIPT_FILENAME'] = $root . $script;
    chdir(dirname($root . $script));
    require $root . $script;
    return true;
};

if (preg_match('#^/auth/(lib|pages|data|migrations|client)(/|$)#', $u)) return $deny();
if (str_starts_with($u, '/auth/') || $u === '/auth') {
    $file = $root . $u;
    if ($u !== '/auth/' && is_file($file)) return false;
    if (is_dir($file) && is_file($file . '/index.php') && $u !== '/auth/') return false;
    return $run('/auth/index.php');
}

if (preg_match('#^/board/(lib|views|data|migrations)(/|$)#', $u) || $u === '/board/embed.php') return $deny();
if (str_starts_with($u, '/board/') || $u === '/board') {
    $file = $root . $u;
    if (str_starts_with($u, '/board/install')) return $run('/board/install/index.php');
    if (is_file($file)) return str_ends_with($file, '.php') ? $run($u) : false;
    if (str_starts_with($u, '/board/admin/')) {
        if (is_file($root . '/board/admin/index.html')) return $run('/board/admin/index.html');
        http_response_code(404);
        echo 'admin not built';
        return true;
    }
    if (str_starts_with($u, '/board/api/')) return $run('/board/api/index.php');
    return $run('/board/index.php');
}

if (str_starts_with($u, '/attach/')) {
    if (str_starts_with($u, '/attach/prv/') || preg_match('/\.(php\d?|phtml|phar|html?|svg|js)$/i', $u)) return $deny();
    return is_file($root . $u) ? false : $deny();
}
return false;
