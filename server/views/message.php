<?php namespace RajuBoard; ?>
<?php // 안내 화면. 받는 값: $title, $message, $login, $status ?>
<div class="rb rb-message">
  <span class="rb-mark"><?= icon($login || $status === 403 ? 'lock' : 'triangle-alert') ?></span>
  <h1 class="rb-title"><?= e($title) ?></h1>
  <p><?= e($message) ?></p>
  <p class="rb-actions">
    <?php if ($login): ?><a class="rb-btn primary" href="<?= e(rb_url('login', ['r' => $_SERVER['REQUEST_URI'] ?? ''])) ?>"><?= icon('log-in') ?>로그인</a><?php endif; ?>
    <a class="rb-btn" href="<?= e(rb_url('')) ?>"><?= icon('list') ?>게시판 목록</a>
  </p>
</div>
