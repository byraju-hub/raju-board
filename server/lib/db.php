<?php
declare(strict_types=1);

namespace RajuBoard;
use PDO, PDOStatement, Throwable, RuntimeException;

// 데이터베이스. raju-auth 와 같은 DB 를 쓰고, 이 프로그램의 표는 모두 rb_ 로 시작한다.

function rb_connect(array $d): PDO
{
    $host = (string)$d['host'];
    $port = null;
    if (preg_match('/^(.+):(\d+)$/', $host, $m)) [$host, $port] = [$m[1], (int)$m[2]];
    $dsn = "mysql:host=$host;" . ($port ? "port=$port;" : '') . "dbname={$d['name']};charset=utf8mb4";
    $pdo = new PDO($dsn, (string)$d['user'], (string)$d['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("SET time_zone = '+09:00', NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
    return $pdo;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $c = rb_config();
        if (!$c) throw new RuntimeException('raju-board is not installed');
        $pdo = rb_connect($c['db']);
    }
    return $pdo;
}

/** 표 이름 (앞글자 rb_ 고정) */
function t(string $name): string
{
    return '`' . RB_PREFIX . $name . '`';
}

function q(string $sql, array $args = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute(array_values($args));
    return $st;
}

function row(string $sql, array $args = []): ?array
{
    $r = q($sql, $args)->fetch();
    return $r ?: null;
}

function rows(string $sql, array $args = []): array
{
    return q($sql, $args)->fetchAll();
}

function val(string $sql, array $args = []): mixed
{
    $v = q($sql, $args)->fetchColumn();
    return $v === false ? null : $v;
}

function rb_tx(callable $fn): mixed
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $r = $fn();
        $pdo->commit();
        return $r;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** IN (?, ?, …) 자리 */
function in_marks(array $a): string
{
    return implode(',', array_fill(0, max(1, count($a)), '?'));
}
