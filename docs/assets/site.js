// raju-auth · raju-board 소개·매뉴얼 공통 스크립트
(function () {
  // 머리글: 내려가면 아래 줄을 보인다
  var top = document.querySelector('.top');
  function onTop() { if (top) top.classList.toggle('scrolled', window.scrollY > 8); }
  window.addEventListener('scroll', onTop, { passive: true });
  onTop();

  // 첫 화면: 아래 작은 그림을 누르면 큰 화면을 바꾼다
  var tabs = [].slice.call(document.querySelectorAll('.thumbs [role="tab"]'));
  if (tabs.length) {
    var shots = [].slice.call(document.querySelectorAll('#stage img'));
    var url = document.getElementById('stage-url');
    var cap = document.getElementById('stage-cap');
    var pick = function (n, focus) {
      tabs.forEach(function (t, i) {
        var on = i === n;
        t.setAttribute('aria-selected', on ? 'true' : 'false');
        t.tabIndex = on ? 0 : -1;
        if (shots[i]) {
          shots[i].classList.toggle('on', on);
          if (on) shots[i].removeAttribute('aria-hidden');
          else shots[i].setAttribute('aria-hidden', 'true');
        }
      });
      document.getElementById('stage').setAttribute('aria-labelledby', tabs[n].id);
      url.textContent = tabs[n].dataset.url;
      cap.innerHTML = tabs[n].dataset.cap;
      if (focus) tabs[n].focus();
    };
    tabs.forEach(function (t, i) {
      t.tabIndex = i === 0 ? 0 : -1;
      t.addEventListener('click', function () { pick(i); });
      t.addEventListener('keydown', function (e) {
        var k = e.key, n = i;
        if (k === 'ArrowRight') n = (i + 1) % tabs.length;
        else if (k === 'ArrowLeft') n = (i - 1 + tabs.length) % tabs.length;
        else if (k === 'Home') n = 0;
        else if (k === 'End') n = tabs.length - 1;
        else return;
        e.preventDefault();
        pick(n, true);
      });
    });
  }

  // 매뉴얼 목차: 지금 읽는 구역을 표시하고, 그 구역이 속한 묶음만 펼친다
  var toc = document.getElementById('toc');
  if (toc) {
    var links = [].slice.call(toc.querySelectorAll('a[href^="#"]'));
    var secs = links.map(function (a) { return document.getElementById(a.getAttribute('href').slice(1)); });
    toc.classList.add('js');
    var last = null;
    var spy = function () {
      var y = window.scrollY + 120, cur = 0;
      secs.forEach(function (s, i) { if (s && s.getBoundingClientRect().top + window.scrollY <= y) cur = i; });
      if (cur === last) return;
      last = cur;
      links.forEach(function (a, i) { a.classList.toggle('on', i === cur); });
      var grp = links[cur].closest('.grp');
      [].forEach.call(toc.querySelectorAll('.grp'), function (g) { g.classList.toggle('open', g === grp); });
    };
    window.addEventListener('scroll', spy, { passive: true });
    window.addEventListener('resize', function () { last = null; spy(); });
    spy();
  }
})();
