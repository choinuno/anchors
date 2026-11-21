# 링크 보드(Anchors) — Claude 작업 규칙

이 폴더는 NAS `web/anchors/`에 올리는 여러 사용자용 링크 보드 **Anchors**(Papaly 대체)와 그 크롬 확장이다. 허브 노트는 `링크 보드.md`.

## 작업 전에
- `링크보드 01 구조와 설계.md`(데이터 형식·API·코드 구조)와 `링크보드 04 개선 백로그.md`를 읽는다.
- NAS의 파일이 이 폴더보다 새것일 수 있다(맥에서 고쳤을 수 있음). 고치기 전에 사용자에게 NAS 쪽을 바꿨는지 묻거나, `https://wherethelightis.link/anchors/index.html` 을 브라우저로 열어 비교한다.

## 고칠 때
- NAS 배포본은 `web/`의 세 파일뿐: `index.html`(화면 전부, 빌드 없음), `api.php`(PHP 7.4), `config.php`(처음 배포 때만).
- `api.php`
  - PHP 7.4 문법만. `mbstring`·`ctype` 함수 금지(꺼져 있을 수 있음). 고친 뒤 `node tools/phpcheck.cjs`.
  - API를 바꾸면 `tools/dev_server.py`도 같이 바꾼다(이 PC에 PHP가 없어 이걸로 테스트한다).
  - 비공개 파일은 `write_private`/`read_private`로만(첫 줄 PHP 보호 줄).
- `index.html`
  - 데이터 변경은 반드시 `commit()`을 거친다(저장·되돌리기).
  - 서버에 저장되는 데이터 형식을 바꾸면 `normalize()`가 예전 형식도 읽게 한다.
  - 사용자 입력은 `textContent`로만 넣는다(`innerHTML` 금지). 링크 주소는 `safeUrl()`.
  - 색은 `:root` 변수로. 밝게/어둡게 둘 다 확인.
  - 임시 보관함은 특별 카테고리(`TRAY`, `trayCat()`)로 다룬다. 링크를 찾거나 돌 때는 `data.categories`가 아니라 `allCats()`·`findLink()`.
  - 디자인은 미니멀 에디토리얼: 무채색 + `--accent` 하나, 카드 테두리 없음, 주요 버튼은 `--ink`. 새 화면도 이 톤으로.
- `extension/`: MV3. 인증은 연결 코드(`X-LB-Token`)만, 서버는 코드로 `state`·`add`·`time`만 허용. 코드를 고치면 사용자에게 `chrome://extensions`에서 새로고침하라고 안내.
- 테스트: vault 루트 `.claude/launch.json`의 `links-dev` → 크롬 탭 `http://localhost:8765/`. 끝나면 `dev/` 폴더를 지운다.
- 배포할 변경이면 **버전을 올린다**: `index.html`의 `APP_VERSION`·`APP_DATE`와 `api.php`의 `APP_VERSION`을 같은 값으로 (기능 추가 = 둘째 자리, 고침 = 셋째 자리). 사용자에게 올릴 파일과 새 버전을 함께 알려 주고, NAS에 올린 뒤 메뉴 맨 아래 버전으로 확인하게 한다.
- NAS 배포는 Claude가 직접: `python tools/deploy.py`(공용 `Projects/NAS 배포 도구/nas_deploy.py links`). 고치기 전에 `--check`로 NAS와 비교, 올린 뒤 확인 줄·백업 위치를 알린다. 멈추면(NAS가 더 새 버전 등) `--force` 없이 사용자에게 먼저 묻는다. 계정 저장(`--setup`)은 사용자가 직접 입력한다.
- 버전을 올리면 `index.html`의 `CHANGES` 배열 맨 위에도 추가한다(메뉴 → 업데이트 내역, 다른 사용자도 보는 글). `items`는 사용자가 알아들을 쉬운 말로 기능·눈에 보이는 개선만, 자잘한 오류 수정은 `fix: true`(화면에 'Bug fix'). 내부 작업(테스트 서버·노트·아이콘 저장소 손질 등)은 쓰지 않는다.
- 끝나면 `링크보드 변경 이력.md`에 한 줄(+ 버전 표), 필요하면 01~05 노트도 고친다.

## 하지 말 것
- vault의 `web/config.php`를 NAS에 다시 올리라고 안내하지 않는다(가입 코드·로그인이 초기화됨).
- 비밀번호·가입 코드·`secret` 값을 노트에 적지 않는다.
