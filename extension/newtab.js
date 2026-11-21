// 새 탭 → Anchors (1.0.1). 설정에서 끄면 크롬 기본 새 탭으로 보낸다
// 서버 주소는 background.js 의 cfg() 와 같은 규칙 (저장값 없으면 기본 주소, 옛 주소는 새 주소로)
const DEF_SERVER = 'https://wherethelightis.link/anchors/';
const newServer = (s) => s.replace(/^https:\/\/choinuno\.synology\.me\//, 'https://wherethelightis.link/')
  .replace(/^https:\/\/wherethelightis\.link\/links\/$/, 'https://wherethelightis.link/anchors/');

chrome.storage.local.get(['server', 'newtab']).then(({ server, newtab }) => {
  if (newtab === false) {
    // 크롬 기본 새 탭 (chrome://newtab 은 이 페이지로 다시 오므로 실제 주소로)
    chrome.tabs.getCurrent((t) => chrome.tabs.update(t.id, { url: 'chrome://new-tab-page/' }));
    return;
  }
  location.replace(newServer(server || DEF_SERVER).replace(/\/?$/, '/'));
});
