# raju-board

PHP + MariaDB 웹호스팅 사이트에 넣어 쓰는 **게시판·갤러리 모듈**입니다. 교회 홈페이지처럼 공지, 사진, 설교 영상, 자료를 올리는 사이트를 위해 만들었습니다.

- 게시판 네 가지: **일반**, **갤러리**(사진 여러 장), **영상**(유튜브), **자료실**(첨부 중심)
- 로그인은 통합 로그인 [raju-auth](https://github.com/byraju-hub/raju-auth)가 맡습니다. raju-board 에는 자체 로그인이 없습니다.
- 카페24 같은 웹호스팅에 파일을 복사해서 설치합니다. 서버에 Composer·Node 가 필요 없습니다.
- 방문자 화면은 PHP 로 그려 사이트의 머리글·메뉴·바닥글 틀 안에 들어가고, 관리 화면은 Svelte 로 만든 정적 파일입니다.
- 소개: https://byraju-hub.github.io/raju-board/ · 설치·사용 매뉴얼: https://byraju-hub.github.io/raju-board/manual.html

## 기능

**읽기와 권한**
- 게시판마다 읽기 권한: 누구나 / 로그인한 회원 / 교인 확인 회원 / 지정한 사람만(비공개)
- 게시판 역할: 편집자(그 게시판의 모든 글, 상단 고정, 완전히 지우기, 편집자가 지운 글 되살리기), 작성자(쓰기, 자기 글 고치기), 열람자(비공개 게시판 읽기). 처음 오는 사람은 초대 링크로
- 관리자: raju-auth 의 최고관리자와 "게시판" 책임자. 관리 화면은 raju-auth 보안 수준 2(최근 비밀번호 확인)
- raju-auth 에 로그인한 브라우저는 게시판에 들어오면 [로그인]을 누르지 않아도 저절로 로그인됩니다(조용한 입장, raju-auth 연결 규칙 6 이상). 로그인하지 않은 방문자와 검색 로봇은 그대로 봅니다

**글쓰기 (관리 화면)**
- 본문 편집기(제목, 굵게, 정렬, 목록, 인용, 링크, 사진, 유튜브, 표). 사진은 여러 장을 한꺼번에 붙여 넣거나 끌어다 놓아도 되고, 첨부로 고른 사진도 본문에 보입니다(자료실 제외)
- 임시 저장 글은 고치는 대로 저절로 저장(저장하지 못한 내용은 브라우저에도 보관해 되살릴 수 있음), 저장하지 않고 미리 보기, 같이 고치다 덮어쓰지 않도록 알림, 예약 게시, 게시를 내렸다 다시 올려도 원래 게시 시각 유지, 상단 고정(기한), 휴지통(기본 30일 뒤 비움, 여러 글을 골라 한꺼번에 되살리기·지우기), 글쓴이 이름 바꾸기
- 아무것도 쓰지 않고 나온 새 글은 저절로 지움
- 갤러리: 사진 여러 장 한꺼번에 올리기, 끌어서 순서 바꾸기, 사진 설명, 대표 사진
- 첨부파일: 허용한 형식만, 크기 제한, 내려받기 수

**사진과 파일**
- 사진은 브라우저에서 먼저 줄여 올리고(긴 변 2560px), 서버가 WebP 보기용(1920px)·목록용(480px)으로 만든 뒤 원본은 남기지 않습니다. 회전 정보 반영, 위치 정보 제거
- 파일은 코드 폴더 밖의 `attach/` 에 둡니다. 공개 게시판의 게시한 글의 사진은 `attach/pub` 에서 바로 열리고, 그 밖의 파일(임시 저장·휴지통 글의 사진 포함)은 `attach/prv` 에 두어 권한을 확인한 뒤 내려줍니다. 글을 게시하거나 내리거나 지우면 사진도 따라 옮깁니다
- 본문 HTML 은 허용 목록으로 정리합니다(스크립트·이벤트 속성·외부 iframe 제거, 유튜브는 youtube-nocookie). 다른 사이트의 사진 주소는 [설정]에서 막을 수 있습니다

**저장공간 관리 (관리자)**
- 사용량(전체·종류별·게시판별·DB), 80%·95% 경고, 98%에서 올리기 막기
- 큰 파일 목록, 휴지통 지금 비우기
- 관리 기록 보기(게시판 만들기·권한·글 지우기 등)
- 정리: 본문에서 쓰지 않는 사진(다른 글이 가져다 쓰는 사진은 제외), 기록 없는 파일, 파일이 없는 기록 (방금 올린 파일은 건드리지 않고, 지우기 직전에 서버가 다시 확인)

**사이트와 어울리기**
- 사이트마다 포인트 색 하나(관리 화면 [설정] 또는 사이트 CSS). 나머지는 회색으로 두는 단순한 디자인, [Lucide](https://lucide.dev) 아이콘
- 글꼴 고르기: 기기 기본 글꼴, 사이트 글꼴 따르기, 무료 웹폰트 8가지(Pretendard, Noto Sans KR, 나눔고딕, IBM Plex Sans KR, 고운돋움, Noto Serif KR, 나눔명조, 고운바탕. 모두 SIL 오픈 폰트 라이선스)
- 메인 화면에 최근 글·사진을 넣는 PHP 함수(`embed.php`)
- 카카오톡·SNS 미리보기(og 태그), 검색 엔진용 사이트맵(`/board/sitemap.xml`), 게시판마다 RSS 구독(`/board/{게시판}/feed`). 모두 공개 게시판만

## 요구 사항

- PHP 8.1 이상, 8.4 에서 시험 (pdo_mysql, gd + WebP, fileinfo, mbstring, dom. 있으면 좋은 것: curl 유튜브 제목, exif 사진 회전)
- MariaDB 10.4 이상 또는 MySQL 8
- Apache + `.htaccess`(mod_rewrite)
- [raju-auth](https://github.com/byraju-hub/raju-auth) 연결 규칙 5 이상이 **같은 데이터베이스**에 먼저 설치되어 있어야 합니다 (조용한 입장은 6 이상)

## 설치

[Releases](https://github.com/byraju-hub/raju-board/releases)의 `raju-board-버전.zip` 을 받으면 관리 화면까지 만들어져 있습니다. 압축을 풀면 나오는 `board` 폴더가 아래의 `server/` 폴더입니다.

소스에서 만들 때 (Node 는 내 컴퓨터에만 있으면 됩니다):

```
cd admin
npm install
npm run build      # 관리 화면을 server/admin 으로 만듦
```

1. `server/` 폴더의 내용을 사이트의 `/board` 폴더에 올립니다.
2. `/board/data` 폴더에 쓰기 권한을 줍니다(707). 사이트 폴더에 `attach` 폴더를 만들 수 있어야 합니다.
3. `https://사이트/board/install/` 을 엽니다. 남이 먼저 설치하지 못하도록 설치 열쇠를 물으니, FTP 로 `board/data/install-key.txt` 를 열어 안의 글자를 넣고 DB 정보를 적습니다. 설치 화면이 표(`rb_` 로 시작)를 만들고, raju-auth 에 "게시판"으로 등록하고, `attach/` 와 보호 파일을 만듭니다. 기본 게시판(공지, 사진, 영상, 자료실)도 고를 수 있습니다.
4. `https://사이트/board/admin/` 에서 관리합니다.

**새 버전**: GitHub 에 새 Release 가 나오면 관리 화면 위에 알림이 뜹니다(관리자에게만, 하루 한 번 확인). `data/` 를 남기고 덮어쓴 뒤, 관리자로 로그인한 채 `/board/install/` 을 바로 한 번 엽니다(관리자만 열림). 표 변경을 적용하고 raju-auth 에 새 버전을 알립니다. 표 변경이 있는 버전은 이 화면을 열기 전까지 글 저장·찾기가 되지 않을 수 있습니다.

## 사이트와 붙이기

**화면 틀**: `data/config.php` 의 `layout` 에 사이트 틀 파일을 적습니다(사이트 폴더 기준, 예: `theme/board-layout.php`). 틀은 아래 값을 받아 그립니다. 본보기는 `server/views/layout.php`.

| 값 | 내용 |
|---|---|
| `$rb_title` | 문서 제목 |
| `$rb_head` | `<head>` 에 넣을 것 (설명, 미리보기 og 태그, 게시판 CSS, 포인트 색) |
| `$rb_content` | 본문 HTML |
| `$rb_auth` | 로그인 / ○○○님 · 로그아웃 조각 |
| `$rb_user`, `$rb_boards`, `$rb_board` | 로그인한 사람, 읽을 수 있는 게시판 목록, 지금 게시판 |
| `$rb_mode` | `''` 또는 `'write'` (글쓰기·고치기 화면) |

**글쓰기·고치기 화면**: 사이트 틀(머리글·바닥글) 안에서 관리 화면의 편집기가 열립니다. 편집기는 iframe 이라 스크롤은 사이트 화면 하나만 쓰고, 틀은 `$rb_mode === 'write'` 를 받습니다. 편집기는 폭이 920px 아래가 되면 오른쪽 칸(게시하기·임시 저장 …)이 아래로 내려갑니다. 틀에서 큰 사진이나 왼쪽 하위 메뉴를 넓은 화면에서만 감추고 싶다면 `1000px` 이상일 때만 감추세요(본보기: 명진교회 틀).

**포인트 색**: 관리 화면 [설정 → 포인트 색]에서 고르면 방문자 화면과 관리 화면의 버튼·상단 고정 표시·현재 메뉴·쪽 번호가 그 색으로 바뀝니다. 밝은 색이면 버튼 글자는 어둡게, 글자로 쓸 때는 조금 어둡게 저절로 맞춥니다. 사이트 CSS 에서 정해도 됩니다(사이트 쪽이 이김):

```css
:root { --rb-accent: #1d5b8f; --rb-accent-text: #164a75; --rb-font: "Pretendard", sans-serif; }
```

**글꼴**: 관리 화면 [설정 → 글꼴]에서 고르면 방문자 화면의 게시판 글자 전체와 글쓰기 편집기 본문이 그 글꼴로 바뀝니다. 웹폰트는 Google Fonts·jsDelivr 에서 받고, "기기 기본 글꼴"과 "사이트 글꼴 따르기"는 아무것도 내려받지 않습니다. 사이트 CSS 의 `--rb-font` 가 이깁니다.

**메인 화면의 최근 글**:

```php
require $_SERVER['DOCUMENT_ROOT'] . '/board/embed.php';
foreach (rb_latest('notice', 5) as $p) { /* $p['title'], $p['url'], $p['date'], $p['thumb'] */ }
foreach (rb_latest_photos('gallery', 8) as $p) { /* $p['thumb'] */ }
```

공개 게시판의 게시된 글만 돌려줍니다. raju-board 의 다른 함수는 `RajuBoard` 이름공간에 있어 사이트 함수와 겹치지 않습니다.

**주소**

| 주소 | 화면 |
|---|---|
| `/board/` | 게시판 목록 |
| `/board/{게시판}` | 글 목록 (`?q=` 찾기, `?page=`) |
| `/board/{게시판}/{번호}` | 글 보기 |
| `/board/{게시판}/write`, `/board/{게시판}/write/{번호}` | 글쓰기·고치기 (사이트 틀 안의 편집기, 최근 비밀번호 확인 필요) |
| `/board/{게시판}/feed` | RSS (공개 게시판) |
| `/board/sitemap.xml` | 사이트맵 (공개 게시판과 글) |
| `/board/file/{번호}` | 비공개 사진·첨부 내려받기 (권한 확인) |
| `/board/admin/` | 관리 화면 (`#/p/{번호}` 글 고치기, `#/b/{번호}/new` 새 글) |

## 구조

```
server/            사이트의 /board 폴더에 올리는 파일
  index.php        방문자 화면
  api/index.php    관리 API ({ok, data} JSON)
  embed.php        사이트 화면용 함수
  install/         설치·갱신 화면
  lib/             서버 코드 (RajuBoard 이름공간)
  views/           방문자 화면 틀
  assets/          방문자 화면 CSS
  migrations/      표 만들기·바꾸기
  data/            설정 파일 (설치 때 생김, 웹에서 열리지 않음)
  admin/           관리 화면 빌드 결과 (저장소에는 없음)
admin/             관리 화면 소스 (SvelteKit 정적 빌드, TipTap 편집기)
tests/run.php      자동 시험
admin/tests/       글쓰기 화면 시험 (크롬)
```

## 개발과 시험

MariaDB 를 띄우고, raju-auth 저장소를 옆 폴더(`../raju-auth`)에 두거나 `RAJU_AUTH_DIR` 로 알려 준 뒤:

```
php tests/run.php            # 자동 시험
php tests/run.php --editor   # 글쓰기 화면을 크롬으로 여는 시험까지 (관리 화면을 먼저 빌드, 크롬 필요)
php tests/run.php --serve    # 시험 뒤 시험 사이트를 띄워 둠 (http://127.0.0.1:8096/board/admin/)
```

시험용 DB `rbtest` 를 새로 만들어 raju-auth 와 raju-board 를 설치하고, 로그인·권한·글·사진·첨부·비공개 파일·휴지통·저장공간 정리·사이트 틀·로그아웃까지 확인합니다. DB 접속 정보는 `tests/env/db.cnf` 의 `[client]` 값이고, 이 파일은 저장소에 올리지 않습니다.

GitHub 에서는 main 에 올리거나 PR 을 열 때마다 같은 시험이 돕니다(`.github/workflows/test.yml`). `v0.2.0` 같은 버전 태그를 올리면 Release 파일을 만들어 붙입니다(`release.yml`, 태그와 `RB_VERSION` 이 같아야 함).

관리 화면 개발: 시험 사이트를 띄운 채 `cd admin && npm run dev` (http://localhost:5176, `/board`·`/auth` 를 시험 사이트로 넘김).

## 라이선스

[GNU AGPL-3.0](LICENSE). 연결 파일 `server/lib/raju-auth-client.php` 는 MIT, 아이콘(`server/lib/icons.php`)은 Lucide 의 ISC 라이선스입니다(각 파일 머리에 적힘).

**제작: [byraju](https://github.com/byraju-hub)**
