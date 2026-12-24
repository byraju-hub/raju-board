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
  // 스크롤은 이 화면 하나만 쓴다: 편집기가 알려 주는 높이로 틀을 늘리고, 보이는 영역은 편집기에 알려 준다
  function view() {
    var r = f.getBoundingClientRect();
    f.contentWindow.postMessage({ rb: 'view', top: Math.max(0, -r.top), bottom: Math.max(0, Math.min(window.innerHeight - r.top, r.height)) }, location.origin);
  }
  window.addEventListener('scroll', view, { passive: true });
  window.addEventListener('resize', view);
  // 편집기 틀 밖에 파일을 놓으면 브라우저가 그 파일을 열면서 쓰던 글이 닫힌다
  ['dragover', 'drop'].forEach(function (t) {
    window.addEventListener(t, function (e) { if (e.dataTransfer && e.dataTransfer.types.indexOf('Files') >= 0) e.preventDefault(); });
  });
  // 새 글은 임시 저장 글이 만들어지면 주소를 그 글의 것으로 바꿔, 새로고침해도 같은 글이 열리게 한다
  var base = <?= json_encode(rb_url($board['slug'] . '/write'), JSON_UNESCAPED_SLASHES) ?>;
  window.addEventListener('message', function (e) {
    if (e.origin !== location.origin || e.source !== f.contentWindow) return;
    var d = e.data;
    if (!d) return;
    if (d.rb === 'height' && d.h > 0) {
      f.style.height = Math.max(320, d.h) + 'px';
      view();
    } else if (d.rb === 'post' && /^\d+$/.test(String(d.id))) {
      history.replaceState(null, '', base + '/' + d.id);
    }
  });
})();
</script>
