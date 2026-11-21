// ⚓ 버튼·Alt+Shift+S 팝업: 저장할 곳(임시 보관함 또는 카테고리)을 골라 저장한다 (1.0.1)
// 맨 위 '임시 보관함'이 처음부터 골라져 있어 Enter 한 번이면 예전처럼 보관함에 저장된다
const $ = (s) => document.querySelector(s);
const TRAY = { id: '', name: '임시 보관함' };
let cats = [];
let shown = [];
let sel = 0;
let tab = null;

function say(text, ok) {
  $('#msg').hidden = false;
  $('#msg').textContent = text;
  $('#msg').className = ok ? 'ok' : 'bad';
}

function render() {
  const q = $('#q').value.trim().toLowerCase();
  shown = [TRAY, ...cats].filter((c) => !q || c.name.toLowerCase().includes(q));
  sel = Math.min(sel, Math.max(0, shown.length - 1));
  const ul = $('#list');
  ul.textContent = '';
  shown.forEach((c, i) => {
    const li = document.createElement('li');
    li.textContent = c.name;
    if (c === TRAY) {
      li.className = 'tray';
      const s = document.createElement('small');
      s.textContent = '나중에 정리';
      li.append(s);
    }
    if (i === sel) li.classList.add('on');
    li.onmouseenter = () => { sel = i; mark(); };
    li.onclick = () => save(c);
    ul.append(li);
  });
}

function mark() {
  [...$('#list').children].forEach((li, i) => li.classList.toggle('on', i === sel));
  $('#list').children[sel]?.scrollIntoView({ block: 'nearest' });
}

let busy = false;
async function save(c) {
  if (busy || !c) return;
  busy = true;
  say('저장하는 중…', true);
  const r = await chrome.runtime.sendMessage({ type: 'save', url: tab.url, title: tab.title, tabId: tab.id, cat: c.id });
  if (r && r.ok) {
    say(r.text, true);
    setTimeout(() => window.close(), 700);
  } else {
    busy = false;
    say((r && r.text) || '저장하지 못했어요', false);
  }
}

$('#q').addEventListener('input', () => { sel = 0; render(); });
document.addEventListener('keydown', (e) => {
  if (e.key === 'ArrowDown') { sel = Math.min(sel + 1, shown.length - 1); mark(); e.preventDefault(); }
  else if (e.key === 'ArrowUp') { sel = Math.max(sel - 1, 0); mark(); e.preventDefault(); }
  else if (e.key === 'Enter') { save(shown[sel]); e.preventDefault(); }
  else if (e.key === 'Escape') window.close();
});

(async () => {
  [tab] = await chrome.tabs.query({ active: true, currentWindow: true });
  $('#title').textContent = (tab && tab.title) || '';
  try { $('#host').textContent = new URL(tab.url).hostname; } catch (e) {}
  if (!tab || !/^https?:\/\//i.test(tab.url || '')) {
    $('#q').hidden = true;
    return say('이 페이지는 저장할 수 없어요', false);
  }
  render();
  $('#q').focus();
  const r = await chrome.runtime.sendMessage({ type: 'cats' });
  if (r && r.setup) { chrome.runtime.openOptionsPage(); return window.close(); }
  if (r && Array.isArray(r.cats)) { cats = r.cats.filter((c) => c.id); render(); }
  else say((r && r.error) || '카테고리를 불러오지 못했어요 (보관함에는 저장할 수 있어요)', false);
})();
