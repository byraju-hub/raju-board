<?php namespace RajuBoard; ?>
<?php // 게시판 목록. 받는 값: $boards
$kindIcon = ['normal' => 'file-text', 'gallery' => 'images', 'video' => 'square-play', 'files' => 'folder-open'];
?>
<div class="rb">
  <div class="rb-head"><h1 class="rb-title">게시판</h1></div>
  <?php if (!$boards): ?>
    <p class="rb-empty">아직 게시판이 없습니다.</p>
  <?php else: ?>
    <ul class="rb-boards">
      <?php foreach ($boards as $b): ?>
        <li><a href="<?= e(rb_url($b['slug'])) ?>">
          <?= icon($kindIcon[$b['kind']] ?? 'file-text', 'rb-kind') ?>
          <span class="rb-name"><strong><?= e($b['name']) ?></strong><?php if ($b['description'] !== ''): ?><span><?= e($b['description']) ?></span><?php endif; ?></span>
          <?= icon('chevron-right', 'rb-go') ?>
        </a></li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</div>
