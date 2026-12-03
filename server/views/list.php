<?php
namespace RajuBoard;
// 글 목록. 게시판 종류에 따라 모양이 다르다: 일반·자료실은 줄 목록, 갤러리는 사진 칸, 영상은 썸네일 칸.
// 받는 값: $board, $list(pinned, items, total, page, pages), $search, $covers(번호 → 파일), $user
$kind = $board['kind'];
$thumbOf = function (array $p) use ($covers, $kind): ?string {
    if ($kind === 'video' && $p['video_id']) return youtube_thumb($p['video_id']);
    $f = $p['cover_file_id'] ? ($covers[$p['cover_file_id']] ?? null) : null;
    return $f ? file_url($f, 'thumb') : null;
};
$all = [...$list['pinned'], ...$list['items']];
$pinCount = count($list['pinned']);
$showAuthor = ($board['options']['show_author'] ?? true) !== false;
$showViews = ($board['options']['show_views'] ?? true) !== false;
$url = fn(array $p) => rb_url($board['slug'] . '/' . $p['id']);
?>
<div class="rb rb-kind-<?= e($kind) ?>">
  <div class="rb-head">
    <h1 class="rb-title"><?= e($board['name']) ?></h1>
    <?php if ($board['description'] !== ''): ?><p class="rb-desc"><?= icon(board_icon_name($board), 'rb-desc-ico') ?><span><?= e($board['description']) ?></span></p><?php endif; ?>
  </div>

  <div class="rb-tools">
    <span class="rb-count"><?= $search !== '' ? '찾은 글 ' : '글 ' ?><?= number_format($list['count']) ?>개</span>
    <div class="rb-tools-end">
      <form class="rb-search" method="get" role="search">
        <?= icon('search') ?>
        <input type="search" name="q" value="<?= e($search) ?>" placeholder="제목·내용 찾기" aria-label="찾을 말">
      </form>
      <?php if (can_write($board, $user)): ?>
        <a class="rb-btn primary" href="<?= e(rb_url('admin/') . '#/b/' . $board['id'] . '/new') ?>"><?= icon('pen-line') ?>글쓰기</a>
      <?php endif; ?>
    </div>
  </div>

  <?php if (!$all): ?>
    <p class="rb-empty"><?= $search !== '' ? '“' . e($search) . '”이(가) 들어간 글이 없습니다.' : '아직 글이 없습니다.' ?></p>
  <?php elseif ($kind === 'gallery' || $kind === 'video'): ?>
    <ul class="rb-grid">
      <?php foreach ($all as $i => $p): $th = $thumbOf($p); $pin = $i < $pinCount; ?>
        <li<?= $pin ? ' class="pinned"' : '' ?>>
          <a href="<?= e($url($p)) ?>">
            <span class="rb-thumb<?= $kind === 'video' ? ' video' : '' ?>">
              <?php if ($th): ?><img src="<?= e($th) ?>" alt="" loading="lazy"><?php else: ?><?= icon($kind === 'video' ? 'square-play' : 'images', 'rb-noimg') ?><?php endif; ?>
              <?php if ($kind === 'video'): ?><span class="rb-play"><?= icon('play') ?></span><?php endif; ?>
            </span>
            <span class="rb-grid-title"><?php if ($pin): ?><?= icon('pin', 'rb-pin') ?><span class="rb-sr">고정 글</span><?php endif; ?><span><?= e($p['title']) ?></span></span>
            <span class="rb-meta"><span><?= e(rb_date($p['published_at'])) ?></span><?php if ($showViews): ?><span>조회 <?= number_format((int)$p['views']) ?></span><?php endif; ?></span>
          </a>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php else: ?>
    <ul class="rb-list">
      <?php foreach ($all as $i => $p): $pin = $i < $pinCount; ?>
        <li<?= $pin ? ' class="pinned"' : '' ?>>
          <a href="<?= e($url($p)) ?>">
            <span class="rb-list-title">
              <?php if ($pin): ?><?= icon('pin', 'rb-pin') ?><span class="rb-sr">고정 글</span><?php endif; ?>
              <span><?= e($p['title']) ?></span>
              <?php if ((int)($p['file_count'] ?? 0) > 0): ?><?= icon('paperclip', 'rb-clip') ?><span class="rb-sr">첨부 <?= (int)$p['file_count'] ?>개</span><?php endif; ?>
            </span>
            <span class="rb-meta">
              <?php if ($showAuthor): ?><span><?= e($p['author_name']) ?></span><?php endif; ?>
              <?php if ($showViews): ?><span>조회 <?= number_format((int)$p['views']) ?></span><?php endif; ?>
              <span class="rb-date"><?= e(rb_date($p['published_at'])) ?></span>
            </span>
          </a>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>

  <?= rb_pager($list['page'], $list['pages'], ['q' => $search]) ?>
</div>
