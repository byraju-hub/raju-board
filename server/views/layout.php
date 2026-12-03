<?php
namespace RajuBoard;
// 기본 화면 틀. 사이트 틀(설정의 layout)이 없을 때 쓴다. 사이트 틀을 만들 때 이 파일을 본보기로 삼으면 된다.
// 받는 값: $rb_title, $rb_head, $rb_content, $rb_user, $rb_auth, $rb_boards, $rb_board, $rb_mode (lib/view.php 참고)
?><!DOCTYPE html>
<html lang="ko">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($rb_title) ?></title>
<?= $rb_head ?>
</head>
<body class="rb-default<?= $rb_mode !== '' ? ' rb-mode-' . e($rb_mode) : '' ?>">
<header class="rb-top">
  <div class="rb-wrap rb-top-in">
    <a class="rb-brand" href="<?= e(rb_url('')) ?>"><?= e((string)setting('site_name') ?: '게시판') ?></a>
    <nav class="rb-menu" aria-label="게시판">
      <?php foreach ($rb_boards as $b): ?>
        <a href="<?= e(rb_url($b['slug'])) ?>"<?= $rb_board && $rb_board['id'] === $b['id'] ? ' aria-current="page"' : '' ?>><?= e($b['name']) ?></a>
      <?php endforeach; ?>
    </nav>
    <div class="rb-auth"><?= $rb_auth ?></div>
  </div>
</header>
<main class="rb-wrap rb-main">
<?= $rb_content ?>
</main>
</body>
</html>
