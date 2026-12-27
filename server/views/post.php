<?php
namespace RajuBoard;
// 글 보기. 받는 값: $board, $post, $images, $attach, $preview, $unsaved(저장하지 않은 내용), $user, $nav(prev, next), $can_edit
$state = post_state($post);
$showAuthor = ($board['options']['show_author'] ?? true) !== false;
$showViews = ($board['options']['show_views'] ?? true) !== false;
?>
<article class="rb rb-post rb-kind-<?= e($board['kind']) ?>">
  <?php if ($preview): ?>
    <p class="rb-notice"><?= icon('eye') ?><span><?= !empty($unsaved) ? '아직 저장하지 않은 내용의 미리 보기입니다. 방문자에게는 보이지 않습니다.' : ($state === 'draft' ? '임시 저장된 글입니다. 방문자에게는 보이지 않습니다.' : ($state === 'scheduled' ? e(rb_date($post['published_at'], true)) . '에 게시될 예정인 글입니다.' : '휴지통에 있는 글입니다.')) ?></span></p>
  <?php endif; ?>

  <header class="rb-post-head">
    <a class="rb-crumb" href="<?= e(rb_url($board['slug'])) ?>"><?= icon('arrow-left') ?><?= e($board['name']) ?></a>
    <h1 class="rb-title"><?= e($post['title'] !== '' ? $post['title'] : '(제목 없음)') ?></h1>
    <p class="rb-meta">
      <?php if ($showAuthor): ?><span><?= e($post['author_name']) ?></span><?php endif; ?>
      <span><?= e(rb_date($post['published_at'] ?? $post['updated_at'], true)) ?></span>
      <?php if ($showViews): ?><span>조회 <?= number_format((int)$post['views']) ?></span><?php endif; ?>
    </p>
  </header>

  <?php if ($board['kind'] === 'video' && $post['video_id']): ?>
    <div class="rb-video">
      <iframe src="https://www.youtube-nocookie.com/embed/<?= e($post['video_id']) ?>" title="<?= e($post['video_title'] ?: $post['title']) ?>" loading="lazy"
        allow="accelerometer; encrypted-media; gyroscope; picture-in-picture" referrerpolicy="strict-origin-when-cross-origin" allowfullscreen></iframe>
    </div>
  <?php endif; ?>

  <?php // 본문에 이미 넣은 사진은 위에서 한 번 더 보여 주지 않는다
  if ($board['kind'] === 'gallery') $images = array_values(array_filter($images, fn($f) =>
    !str_contains($post['body'], 'src="' . $f['url'] . '"') && !preg_match('#/file/' . $f['id'] . '(?![0-9])#', $post['body']))); ?>
  <?php if ($board['kind'] === 'gallery' && $images): ?>
    <div class="rb-photos">
      <?php foreach ($images as $i => $f): ?>
        <figure>
          <a href="<?= e($f['url']) ?>" target="_blank" rel="noopener"><img src="<?= e($f['url']) ?>" alt="<?= e($f['caption'] ?: $post['title'] . ' ' . ($i + 1)) ?>"
            width="<?= (int)$f['width'] ?>" height="<?= (int)$f['height'] ?>" loading="<?= $i < 2 ? 'eager' : 'lazy' ?>"></a>
          <?php if ($f['caption'] !== ''): ?><figcaption><?= e($f['caption']) ?></figcaption><?php endif; ?>
        </figure>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <?php if ($post['body'] !== ''): ?>
    <div class="rb-body"><?= str_replace(['<table>', '</table>'], ['<div class="rb-table"><table>', '</table></div>'], $post['body']) /* 저장할 때 허용 목록으로 정리한 HTML */ ?></div>
  <?php endif; ?>

  <?php if ($attach): ?>
    <section class="rb-attach" aria-label="첨부파일">
      <h2><?= icon('paperclip') ?>첨부파일 <?= count($attach) ?></h2>
      <ul>
        <?php foreach ($attach as $f): ?>
          <li><a href="<?= e($f['url']) ?>" download>
            <span class="rb-name"><?= e($f['name']) ?></span>
            <span class="rb-size"><?= e(rb_size($f['size'])) ?></span>
            <?= icon('download') ?>
          </a></li>
        <?php endforeach; ?>
      </ul>
    </section>
  <?php endif; ?>

  <footer class="rb-post-foot">
    <?php if ($nav['prev'] || $nav['next']): ?>
      <nav class="rb-neighbors" aria-label="이전 글, 다음 글">
        <?php if ($nav['next']): ?><a class="next" href="<?= e(rb_url($board['slug'] . '/' . $nav['next']['id'])) ?>"><span class="rb-label"><?= icon('chevron-up') ?>다음 글</span><span class="rb-name"><?= e($nav['next']['title']) ?></span></a><?php endif; ?>
        <?php if ($nav['prev']): ?><a class="prev" href="<?= e(rb_url($board['slug'] . '/' . $nav['prev']['id'])) ?>"><span class="rb-label"><?= icon('chevron-down') ?>이전 글</span><span class="rb-name"><?= e($nav['prev']['title']) ?></span></a><?php endif; ?>
      </nav>
    <?php endif; ?>
    <p class="rb-actions">
      <a class="rb-btn" href="<?= e(rb_url($board['slug'])) ?>"><?= icon('list') ?>목록</a>
      <?php if ($can_edit): ?><a class="rb-btn" href="<?= e(rb_url($board['slug'] . '/write/' . $post['id'])) ?>"><?= icon('pencil') ?>고치기</a><?php endif; ?>
    </p>
  </footer>
</article>
