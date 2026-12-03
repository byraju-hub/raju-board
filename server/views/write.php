<?php
namespace RajuBoard;
// 글쓰기·고치기 화면: 관리 화면의 편집기를 틀 안에 끼워 넣는다 (편집기의 스타일이 사이트 틀과 섞이지 않도록 iframe).
// 받는 값: $board, $post (새 글이면 null)
$src = rb_url('admin/') . '?embed=1#/' . ($post ? 'p/' . $post['id'] : 'b/' . $board['id'] . '/new');
?>
<div class="rb-write">
  <iframe id="rb-write-frame" class="rb-write-frame" src="<?= e($src) ?>" title="<?= $post ? '글 고치기' : '글쓰기' ?>" allow="clipboard-write"></iframe>
  <noscript><p><a href="<?= e(rb_url('admin/') . '#/' . ($post ? 'p/' . $post['id'] : 'b/' . $board['id'] . '/new')) ?>">관리 화면에서 열기</a></p></noscript>
</div>
<script>
(function () {
  var f = document.getElementById('rb-write-frame');
  function fit() {
    var h = window.innerHeight - f.getBoundingClientRect().top - 16;
    f.style.height = Math.max(560, h) + 'px';
  }
  fit();
  window.addEventListener('resize', fit);
  // 새 글은 임시 저장 글이 만들어지면 주소를 그 글의 것으로 바꿔, 새로고침해도 같은 글이 열리게 한다
  var base = <?= json_encode(rb_url($board['slug'] . '/write'), JSON_UNESCAPED_SLASHES) ?>;
  window.addEventListener('message', function (e) {
    if (e.origin !== location.origin || e.source !== f.contentWindow) return;
    var d = e.data;
    if (d && d.rb === 'post' && /^\d+$/.test(String(d.id))) history.replaceState(null, '', base + '/' + d.id);
  });
})();
</script>
