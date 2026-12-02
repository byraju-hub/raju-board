<?php
declare(strict_types=1);

namespace RajuBoard;
use Throwable;

// 기록: 게시판 만들기·권한 변경·글 지우기 같은 관리 작업을 남긴다.

function audit(string $action, string $target = '', string $detail = '', ?int $accountId = null): void
{
    try {
        q('INSERT INTO ' . t('log') . ' (account_id, action, target, detail, ip) VALUES (?, ?, ?, ?, ?)',
            [$accountId, mb_substr($action, 0, 40), mb_substr($target, 0, 60), mb_substr($detail, 0, 500), client_ip()]);
    } catch (Throwable) {
        // 기록 실패로 작업을 막지 않는다
    }
}
