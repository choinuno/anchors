// Anchors 크롬 확장 (Manifest V3 서비스 워커)
// 1) 툴바 버튼·Alt+Shift+S → 팝업(popup.html)에서 저장할 곳(보관함·카테고리)을 골라 저장 (api.php?a=add, 1.0.1)
//    오른쪽 클릭 메뉴 → 바로 임시 보관함에 저장
// 3) Alt+A → Anchors 탭으로 바로 가기 (1.0.1)
// 4) 새 탭·크롬 시작 → Anchors (newtab.html, 설정 newtab 으로 끔, 1.0.1)
// 2) 사이트별로 '실제로 보고 있던 시간'을 모아 5분마다 서버로 보냄 (api.php?a=time)
//    세는 조건: 크롬 창이 맨 앞 + 그 창의 활성 탭 + (2분 안에 키보드·마우스 입력이 있었거나, 탭에서 소리가 나는 중)
// 인증은 쿠키가 아니라 보드 메뉴에서 발급한 연결 코드(X-LB-Token).

const DEF = { server: 'https://wherethelightis.link/anchors/', token: '', track: true, newtab: true };
// 2026-10-21 주소 이전 (choinuno.synology.me → wherethelightis.link, /links/ → /anchors/). 저장된 옛 주소는 새 주소로 바꿔 쓴다
const newServer = (s) => s.replace(/^https:\/\/choinuno\.synology\.me\//, 'https://wherethelightis.link/')
  .replace(/^https:\/\/wherethelightis\.link\/links\/$/, 'https://wherethelightis.link/anchors/');
const IDLE_SEC = 120;          // 이만큼 입력이 없으면 자리 비움
const SEG_MAX = 150;           // 한 구간 최대 초 (1분 알람이 놓쳐도 과다 집계 방지)
const TITLE = 'Anchors에 저장 (Alt+Shift+S)';

async function cfg() {
  const v = await chrome.storage.local.get(['server', 'token', 'track', 'newtab']);
  if (typeof v.server === 'string' && newServer(v.server) !== v.server) {
    v.server = newServer(v.server);
    await chrome.storage.local.set({ server: v.server });
  }
  return { ...DEF, ...Object.fromEntries(Object.entries(v).filter(([, x]) => x !== undefined)) };
}

async function call(a, body) {
  const c = await cfg();
  if (!c.token) throw new Error('setup');
  const base = c.server.replace(/\/?$/, '/');
  const r = await fetch(`${base}api.php?a=${a}`, {
    method: body ? 'POST' : 'GET',
    credentials: 'omit',
    headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'links', 'X-LB-Token': c.token },
    body: body ? JSON.stringify(body) : undefined,
  });
  let j = {};
  try { j = await r.json(); } catch (e) {}
  return { status: r.status, httpOk: r.ok, ...j };
}

/* ---------- 저장 ---------- */
function badge(tabId, text, color, title) {
  chrome.action.setBadgeText({ tabId, text });
  chrome.action.setBadgeBackgroundColor({ tabId, color });
  chrome.action.setTitle({ tabId, title });
  setTimeout(() => {
    chrome.action.setBadgeText({ tabId, text: '' });
    chrome.action.setTitle({ tabId, title: TITLE });
  }, 3000);
}

// 페이지 오른쪽 아래에 잠깐 뜨는 알림 (크롬 내부 페이지 등에서는 조용히 실패)
async function pageToast(tabId, msg, ok) {
  try {
    await chrome.scripting.executeScript({
      target: { tabId },
      args: [msg, ok],
      func: (m, good) => {
        const id = '__anchors_toast';
        document.getElementById(id)?.remove();
        const d = document.createElement('div');
        d.id = id;
        d.textContent = (good ? '⚓ ' : '⚠ ') + m;
        d.style.cssText = 'position:fixed;right:20px;bottom:20px;z-index:2147483647;padding:10px 16px;border-radius:10px;' +
          'background:#1a1a1a;color:#fff;font:600 13px/1.4 -apple-system,"Segoe UI","Malgun Gothic",sans-serif;' +
          'box-shadow:0 10px 30px rgba(0,0,0,.25);opacity:0;transform:translateY(6px);transition:all .18s ease-out;max-width:360px';
        document.documentElement.appendChild(d);
        requestAnimationFrame(() => { d.style.opacity = '1'; d.style.transform = 'none'; });
        setTimeout(() => { d.style.opacity = '0'; setTimeout(() => d.remove(), 250); }, 2200);
      },
    });
  } catch (e) {}
}

// cat: 카테고리 id ('' = 임시 보관함). 팝업이 쓸 수 있게 결과 {ok, text}를 돌려준다
async function save(url, title, tabId, cat = '') {
  if (!/^https?:\/\//i.test(url || '')) {
    badge(tabId, '×', '#888888', '이 페이지는 저장할 수 없어요');
    return { ok: false, text: '이 페이지는 저장할 수 없어요' };
  }
  try {
    const r = await call('add', { url, title: title || '', cat });
    if (r.dup) {
      badge(tabId, '✓', '#888888', `이미 '${r.dup}'에 있어요`);
      pageToast(tabId, `이미 '${r.dup}'에 있어요`, true);
      return { ok: true, text: `이미 '${r.dup}'에 있어요` };
    }
    if (r.httpOk && r.ok) {
      const text = r.cat ? `'${r.cat}'에 저장했어요` : '보관함에 저장했어요';
      badge(tabId, '✓', '#1f8a5b', text);
      pageToast(tabId, 'Anchors ' + text, true);
      return { ok: true, text };
    }
    badge(tabId, '!', '#d14343', r.error || '저장하지 못했어요');
    pageToast(tabId, r.error || '저장하지 못했어요', false);
    if (r.status === 401) chrome.runtime.openOptionsPage();
    return { ok: false, text: r.error || '저장하지 못했어요' };
  } catch (e) {
    if (e.message === 'setup') { chrome.runtime.openOptionsPage(); return { ok: false, text: '설정에서 연결 코드를 넣어 주세요' }; }
    badge(tabId, '!', '#d14343', '서버에 연결할 수 없어요');
    pageToast(tabId, 'Anchors 서버에 연결할 수 없어요', false);
    return { ok: false, text: 'Anchors 서버에 연결할 수 없어요' };
  }
}

/* ---------- Anchors 탭으로 바로 가기 (Alt+A, 1.0.1) ---------- */
// 지금 창에 열린 Anchors 탭을 먼저, 없으면 다른 창의 탭을 앞으로. 하나도 없으면 새 탭으로 연다
async function focusAnchors() {
  const { server } = await cfg();
  const base = server.replace(/\/?$/, '/');
  const all = await chrome.tabs.query({});
  const mine = all.filter((t) => (t.url || '').startsWith(base) && !/[?&]add=/.test(t.url || '')); // 북마클릿 작은 창은 제외
  if (!mine.length) return chrome.tabs.create({ url: base });
  const win = await chrome.windows.getLastFocused().catch(() => null);
  const tab = mine.find((t) => win && t.windowId === win.id) || mine[0];
  await chrome.tabs.update(tab.id, { active: true });
  await chrome.windows.update(tab.windowId, { focused: true });
}
chrome.commands.onCommand.addListener((cmd) => { if (cmd === 'open-anchors') focusAnchors(); });

/* ---------- 크롬 시작 → Anchors (1.0.1) ---------- */
// 시작 설정이 '새 탭'이면 newtab.html 이 이미 연다. '중단한 위치에서 계속' 등으로 Anchors 탭이 없을 때만 하나 연다
async function openOnStartup() {
  const c = await cfg();
  if (!c.newtab) return;
  await new Promise((r) => setTimeout(r, 3000)); // 복원되는 탭·새 탭이 다 열릴 때까지
  const base = c.server.replace(/\/?$/, '/');
  const all = await chrome.tabs.query({});
  const has = all.some((t) => [t.url, t.pendingUrl].some((u) => (u || '').startsWith(base) || /^chrome:\/\/newtab\/?$/.test(u || '')
    || (u || '').startsWith(chrome.runtime.getURL('newtab.html'))));
  if (!has) chrome.tabs.create({ url: base });
}

chrome.runtime.onInstalled.addListener(async (d) => {
  chrome.contextMenus.removeAll(() => {
    chrome.contextMenus.create({ id: 'page', title: '이 페이지를 Anchors 보관함에', contexts: ['page'] });
    chrome.contextMenus.create({ id: 'link', title: '이 링크를 Anchors 보관함에', contexts: ['link'] });
  });
  setupAlarms();
  if (d.reason === 'install') chrome.runtime.openOptionsPage();
});
chrome.runtime.onStartup.addListener(() => { setupAlarms(); openOnStartup(); });

chrome.contextMenus.onClicked.addListener((info, tab) => {
  if (info.menuItemId === 'link') save(info.linkUrl, info.selectionText || '', tab.id);
  else save(tab.url, tab.title, tab.id);
});

/* ---------- 머문 시간 ---------- */
function setupAlarms() {
  chrome.idle.setDetectionInterval(IDLE_SEC);
  chrome.alarms.create('tick', { periodInMinutes: 1 });
  chrome.alarms.create('flush', { periodInMinutes: 5 });
}
setupAlarms();

// 지금 '보고 있는' 사이트 (없으면 null)
async function viewing() {
  const win = await chrome.windows.getLastFocused().catch(() => null);
  if (!win || !win.focused) return null;
  const [tab] = await chrome.tabs.query({ active: true, windowId: win.id });
  if (!tab || !/^https?:\/\//i.test(tab.url || '')) return null;
  const { idle = 'active' } = await chrome.storage.session.get('idle');
  if (idle !== 'active' && !tab.audible) return null;
  try { return new URL(tab.url).hostname.replace(/^www\./, ''); } catch (e) { return null; }
}

// 지금까지의 구간을 닫아 쌓고, 지금 상태로 새 구간을 연다
let ticking = Promise.resolve();
function tick() {
  ticking = ticking.then(async () => {
    const c = await cfg();
    const now = Date.now();
    const { cur } = await chrome.storage.session.get('cur');
    if (cur && cur.host) {
      const sec = Math.min(Math.round((now - cur.start) / 1000), SEG_MAX);
      if (sec > 0) {
        const { pend = {} } = await chrome.storage.local.get('pend');
        pend[cur.host] = (pend[cur.host] || 0) + sec;
        await chrome.storage.local.set({ pend });
      }
    }
    const host = c.track && c.token ? await viewing() : null;
    await chrome.storage.session.set({ cur: host ? { host, start: now } : null });
  }).catch(() => {});
  return ticking;
}

async function flush() {
  await tick();
  const { pend = {} } = await chrome.storage.local.get('pend');
  const items = Object.entries(pend).filter(([, s]) => s > 0).slice(0, 200).map(([host, sec]) => ({ host, sec }));
  if (!items.length) return;
  try {
    const r = await call('time', { items });
    if (r.httpOk) {
      // 보내는 동안 새로 쌓인 몫은 남긴다
      const { pend: now = {} } = await chrome.storage.local.get('pend');
      for (const { host, sec } of items) { now[host] -= sec; if (now[host] <= 0) delete now[host]; }
      await chrome.storage.local.set({ pend: now });
    }
  } catch (e) {}
}

chrome.alarms.onAlarm.addListener((a) => { if (a.name === 'tick') tick(); if (a.name === 'flush') flush(); });
chrome.tabs.onActivated.addListener(() => tick());
chrome.tabs.onUpdated.addListener((id, ch, tab) => { if (tab.active && (ch.url || ch.audible !== undefined)) tick(); });
chrome.windows.onFocusChanged.addListener(() => tick());
chrome.idle.onStateChanged.addListener(async (state) => { await chrome.storage.session.set({ idle: state }); tick(); });

// 설정 화면·팝업에서 쓰는 메시지
chrome.runtime.onMessage.addListener((msg, sender, reply) => {
  if (msg === 'test') { call('state').then(reply, (e) => reply({ error: e.message })); return true; }
  if (msg === 'flush') { flush().then(() => reply({ ok: true })); return true; }
  if (msg && msg.type === 'cats') {
    call('cats').then(reply, (e) => reply(e.message === 'setup' ? { setup: true } : { error: 'Anchors 서버에 연결할 수 없어요' }));
    return true;
  }
  if (msg && msg.type === 'save') { save(msg.url, msg.title, msg.tabId, msg.cat || '').then(reply); return true; }
});
