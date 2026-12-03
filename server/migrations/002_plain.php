<?php
declare(strict_types=1);

// 글 찾기용 본문 글자(태그를 뺀 전체). 예전에는 앞 200자(요약)만 찾았다.
// MariaDB 와 MySQL 둘 다 되도록 칸이 있는지 information_schema 로 확인한다 (다시 실행해도 된다).

return function (PDO $pdo): void {
    $has = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE table_schema = DATABASE() AND table_name = 'rb_posts' AND column_name = 'plain'")->fetchColumn();
    if (!$has) $pdo->exec('ALTER TABLE rb_posts ADD COLUMN plain MEDIUMTEXT NULL AFTER excerpt');
    $sel = $pdo->prepare('SELECT id, body FROM rb_posts WHERE plain IS NULL AND id > ? ORDER BY id LIMIT 200');
    $upd = $pdo->prepare('UPDATE rb_posts SET plain = ? WHERE id = ?');
    $last = 0;
    while (true) {
        $sel->execute([$last]);
        $rows = $sel->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) break;
        foreach ($rows as $r) {
            $upd->execute([\RajuBoard\rb_plain_text((string)$r['body']), $r['id']]);
            $last = (int)$r['id'];
        }
    }
};
