<?php
declare(strict_types=1);

namespace RajuBoard;
use PDO, Throwable;

// 표 구조 적용. migrations/NNN_이름.php 를 번호 순서로, 아직 적용하지 않은 것만 적용하고 rb_meta.schema 에 번호를 남긴다.
// 설치 화면이 처음 설치할 때와 새 버전을 덮어쓴 뒤 열 때 부른다.

/** @return int[] 적용한 번호들 */
function rb_migrate(PDO $pdo): array
{
    $files = glob(RB_ROOT . '/migrations/[0-9][0-9][0-9]_*.php') ?: [];
    sort($files);
    $current = 0;
    try {
        $v = $pdo->query("SELECT v FROM rb_meta WHERE k = 'schema'")->fetchColumn();
        $current = $v === false ? 0 : (int)json_decode((string)$v);
    } catch (Throwable) {
        $current = 0; // 표가 아직 없다
    }
    $done = [];
    foreach ($files as $f) {
        $n = (int)substr(basename($f), 0, 3);
        if ($n <= $current) continue;
        $fn = require $f;
        $fn($pdo); // DDL 은 MariaDB 에서 트랜잭션으로 묶이지 않는다. 각 단계는 다시 실행해도 되게 쓴다(IF NOT EXISTS 등).
        $pdo->prepare("INSERT INTO rb_meta (k, v) VALUES ('schema', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")->execute([json_encode($n)]);
        $done[] = $n;
    }
    $pdo->prepare("INSERT INTO rb_meta (k, v) VALUES ('version', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")->execute([json_encode(RB_VERSION)]);
    return $done;
}

function rb_schema_latest(): int
{
    $files = glob(RB_ROOT . '/migrations/[0-9][0-9][0-9]_*.php') ?: [];
    return $files ? max(array_map(fn($f) => (int)substr(basename($f), 0, 3), $files)) : 0;
}
