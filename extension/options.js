const DEF = { server: 'https://wherethelightis.link/anchors/', token: '', track: true, newtab: true };
// 2026-10-21 주소 이전 — background.js 의 newServer 와 같게
const newServer = (s) => s.replace(/^https:\/\/choinuno\.synology\.me\//, 'https://wherethelightis.link/')
  .replace(/^https:\/\/wherethelightis\.link\/links\/$/, 'https://wherethelightis.link/anchors/');
const $ = (s) => document.querySelector(s);

(async () => {
  const v = { ...DEF, ...(await chrome.storage.local.get(['server', 'token', 'track', 'newtab'])) };
  $('#server').value = newServer(v.server);
  $('#token').value = v.token;
  $('#track').checked = v.track !== false;
  $('#newtab').checked = v.newtab !== false;
})();

// 새 탭 설정은 연결 코드와 상관없이 바로 저장한다
$('#newtab').onchange = async () => {
  await chrome.storage.local.set({ newtab: $('#newtab').checked });
  say($('#newtab').checked ? '새 탭에 Anchors가 열려요' : '새 탭이 크롬 기본으로 돌아가요', true);
};

function say(text, ok) {
  $('#msg').textContent = text;
  $('#msg').className = ok ? 'ok' : 'bad';
}

// 패스키로 연결: 이 크롬에서 Anchors(또는 공통 로그인 /auth/)에 패스키로 들어와 있으면 연결 코드를 알아서 받아 온다
$('#pkConnect').onclick = async () => {
  let server = ($('#server').value.trim() || DEF.server).replace(/\/?$/, '/');
  if (!(await chrome.permissions.contains({ origins: [new URL(server).origin + '/*'] }))) return say('이 확장은 wherethelightis.link 서버에서만 쓸 수 있어요.', false);
  say('연결 코드 받는 중…', true);
  let r;
  try {
    r = await fetch(server + 'api.php?a=token', { method: 'POST', credentials: 'include',
      headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'links' }, body: JSON.stringify({ label: '크롬 확장 (패스키)' }) });
  } catch (e) { return say('서버에 연결하지 못했어요.', false); }
  if (r.status === 401) {
    chrome.tabs.create({ url: new URL(server).origin + '/auth/?next=' + encodeURIComponent(new URL(server).pathname) });
    return say('열린 탭에서 패스키로 로그인한 뒤 이 단추를 다시 눌러 주세요.', false);
  }
  const j = await r.json().catch(() => ({}));
  if (!r.ok || !j.token) return say(j.error || '연결 코드를 받지 못했어요.', false);
  $('#token').value = j.token;
  $('#save').click();
};

$('#save').onclick = async () => {
  let server = $('#server').value.trim() || DEF.server;
  if (!/^https:\/\//i.test(server)) return say('서버 주소는 https:// 로 시작해야 해요.', false);
  server = server.replace(/\/?$/, '/');
  const token = $('#token').value.trim();
  if (!/^[a-z0-9_-]+\.[0-9a-f]{40}$/.test(token)) return say('연결 코드 모양이 아니에요. Anchors에서 새로 발급해 붙여넣으세요.', false);

  // 스토어 버전은 manifest 의 서버(wherethelightis.link, 옛 choinuno.synology.me)에만 접근할 수 있다
  if (!(await chrome.permissions.contains({ origins: [new URL(server).origin + '/*'] }))) {
    return say('이 확장은 wherethelightis.link 서버에서만 쓸 수 있어요.', false);
  }

  await chrome.storage.local.set({ server, token, track: $('#track').checked });
  say('확인 중…', true);
  const r = await chrome.runtime.sendMessage('test');
  if (r && r.auth) say(`연결됐어요 — ${r.user} 계정`, true);
  else say((r && r.error) || '연결하지 못했어요. 연결 코드를 확인하세요.', false);
};
