"""로컬 테스트 서버: web/api.php 와 같은 API를 파이썬으로 흉내 낸다 (NAS에는 올리지 않는다).

    python tools/dev_server.py   -> http://127.0.0.1:8765/
    (vault 루트 .claude/launch.json 의 links-dev 로도 띄울 수 있다)

데이터는 dev/ 폴더(users.json, data/<아이디>.json, config.json)에 저장한다. 테스트가 끝나면 지운다.
가입 코드는 dev/config.json 의 invite. 첫 가입자는 코드 없이 관리자가 된다(내부망 취급).
api.php 를 고치면 여기도 같이 고친다 (API 이름·응답 모양을 맞춘다).
"""
import hashlib
import json
import os
import re
import secrets
import ssl
import threading
import time
import urllib.request
from datetime import datetime
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import urlparse, parse_qs

import bcrypt

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
WEB = os.path.join(ROOT, "web")
DEV = os.path.join(ROOT, "dev")
SESSIONS = {}  # 토큰 -> 아이디
LOCK = threading.Lock()


def rd(name, default):
    p = os.path.join(DEV, name)
    if not os.path.exists(p):
        return default
    with open(p, encoding="utf-8") as f:
        return json.load(f)


def wr(name, obj):
    p = os.path.join(DEV, name)
    os.makedirs(os.path.dirname(p), exist_ok=True)
    with open(p, "w", encoding="utf-8") as f:
        json.dump(obj, f, ensure_ascii=False, indent=1)


def hpw(pw):
    return bcrypt.hashpw(pw.encode(), bcrypt.gensalt(4)).decode()


def now_iso():  # api.php 의 date('c') 와 같은 모양 (+09:00)
    return datetime.now().astimezone().isoformat(timespec="seconds")


def url_key(u):
    u = re.sub(r"^https?://(www\.)?", "", u.strip().lower())
    return u.rstrip("/#")


def empty_stats():
    return {"since": datetime.now().strftime("%Y-%m-%d"), "total": 0, "links": {}, "days": {}, "hours": [0] * 24, "wdays": [0] * 7, "time": {}, "timeDays": {}}


def new_board(title):
    return {"title": title, "columns": 5, "categories": [{"id": "inbox", "name": "Inbox", "col": 0, "collapsed": False, "links": []}]}


class H(SimpleHTTPRequestHandler):
    def __init__(self, *a, **kw):
        super().__init__(*a, directory=WEB, **kw)

    def log_message(self, fmt, *args):
        pass

    def send_json(self, code, obj, cookie=None):
        body = json.dumps(obj, ensure_ascii=False).encode("utf-8")
        self.send_response(code)
        self.send_header("Content-Type", "application/json; charset=utf-8")
        self.send_header("Cache-Control", "no-store")
        if cookie is not None:
            self.send_header("Set-Cookie", f"lb_auth={cookie}; Path=/; HttpOnly; SameSite=Strict" + ("" if cookie else "; Max-Age=0"))
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def me(self):
        m = re.search(r"lb_auth=([A-Za-z0-9_-]+)", self.headers.get("Cookie", ""))
        u = SESSIONS.get(m.group(1)) if m else None
        return u if u and u in rd("users.json", {}) else ""

    def body(self):
        n = int(self.headers.get("Content-Length") or 0)
        return json.loads(self.rfile.read(n) or b"{}")

    def login_as(self, u, extra=None):
        tok = secrets.token_urlsafe(16)
        SESSIONS[tok] = u
        self.send_json(200, extra or {"ok": True}, tok)

    def do_GET(self):
        u = urlparse(self.path)
        if u.path.endswith("/api.php"):
            return self.api("GET", parse_qs(u.query))
        # 휴대폰 폭 확인용: /phones?s=light,search,menu,edit → 390×844 액자를 나란히 (헤드리스 크롬은 창을 그만큼 좁게 못 만든다)
        if u.path == "/phones":
            shots = parse_qs(u.query).get("s", ["light"])[0].split(",")
            frames = "".join(f'<iframe src="/?shot={s}" width="390" height="844" style="border:0;margin-right:10px;background:#fff"></iframe>' for s in shots)
            body = f'<!doctype html><body style="margin:0;background:#c8c8c8;white-space:nowrap">{frames}</body>'.encode("utf-8")
            self.send_response(200)
            self.send_header("Content-Type", "text/html; charset=utf-8")
            self.send_header("Content-Length", str(len(body)))
            self.end_headers()
            self.wfile.write(body)
            return
        shot = parse_qs(u.query).get("shot", [""])[0]
        if shot and u.path in ("/", "/index.html"):
            return self.screenshot_page(shot)
        return super().do_GET()

    # 스토어 스크린샷용 (테스트 서버 전용): ?shot=board|dark|stats → demo 계정으로 로그인한 화면
    def screenshot_page(self, shot):
        html = open(os.path.join(WEB, "index.html"), encoding="utf-8").read()
        extra = {
            "board": "",
            "light": "try{localStorage.setItem('lb-theme','light')}catch(e){};applyTheme();",
            "dark": "try{localStorage.setItem('lb-theme','dark')}catch(e){};applyTheme();",
            "stats": "try{localStorage.setItem('lb-theme','light')}catch(e){};applyTheme();setTimeout(()=>openStats(),1500);",
            "search": "setTimeout(()=>{const q=$('#q');q.focus();q.value='google';showResults();},1500);",
            "menu": "setTimeout(()=>$('#menuBtn').click(),1500);",
            "scrolled": "setTimeout(()=>{$('#board').scrollLeft=230;},1500);",
            "list": "try{localStorage.setItem('lb-mview','list')}catch(e){};setTimeout(()=>render(),100);",
            "edit": "setTimeout(()=>{toggleEdit(true);toggleSel('l0_0');toggleSel('l0_2');},1500);",
        }.get(shot, "")
        html = html.replace("</body>", f"<script>{extra}</script></body>")
        tok = secrets.token_urlsafe(16)
        SESSIONS[tok] = "demo"
        body = html.encode("utf-8")
        self.send_response(200)
        self.send_header("Content-Type", "text/html; charset=utf-8")
        self.send_header("Set-Cookie", f"lb_auth={tok}; Path=/; HttpOnly; SameSite=Strict")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_POST(self):
        u = urlparse(self.path)
        if u.path.endswith("/api.php"):
            return self.api("POST", parse_qs(u.query))
        self.send_error(404)

    def api(self, method, q):
        # 느린 서버 흉내: dev/slow 파일이 있으면 API 응답을 3초 늦춘다 (미리 그리기 시험용)
        if os.path.exists(os.path.join(DEV, "slow")):
            time.sleep(3)
        # 아이콘은 파일을 건드리지 않고 외부(구글) 응답이 느릴 수 있어 줄 세우지 않는다
        if q.get("a", [""])[0] == "icon":
            return self.api_locked(method, q)
        # api.php 의 flock 대신: 요청을 하나씩 처리해 파일이 겹쳐 써지지 않게
        with LOCK:
            return self.api_locked(method, q)

    def api_locked(self, method, q):
        a = q.get("a", [""])[0]
        if method == "POST" and self.headers.get("X-Requested-With") != "links":
            return self.send_json(400, {"error": "bad request"})
        users = rd("users.json", {})
        cfg = rd("config.json", {"invite": ""})
        me = self.me()
        tok = self.headers.get("X-LB-Token", "")
        via_token = False
        if not me and tok:
            tu = tok.split(".", 1)[0]
            h = hashlib.sha256(tok.encode()).hexdigest()
            if tu in users and any(t["hash"] == h for t in users[tu].get("tokens", [])):
                me, via_token = tu, True
            else:
                return self.send_json(401, {"error": "연결 코드가 맞지 않아요. 보드 메뉴에서 새로 발급하세요."})
            if a not in ("state", "cats", "add", "time"):
                return self.send_json(403, {"error": "연결 코드로는 할 수 없는 작업이에요."})
        admin = bool(me and not via_token and users[me].get("admin"))
        if a == "state":
            # 버전은 api.php 의 APP_VERSION 을 그대로 읽는다 (두 서버가 같은 값을 말하게)
            ver = re.search(r"const APP_VERSION = '([^']+)'", open(os.path.join(WEB, "api.php"), encoding="utf-8").read())
            return self.send_json(200, {"auth": bool(me), "user": me, "admin": admin, "firstUser": not users, "httpsOk": True, "version": ver.group(1) if ver else ""})
        if a == "signup" and method == "POST":
            b = self.body()
            uid = str(b.get("user", "")).strip().lower()
            pw = str(b.get("password", ""))
            if not re.fullmatch(r"[a-z0-9][a-z0-9_-]{2,19}", uid):
                return self.send_json(400, {"error": "아이디는 영문 소문자·숫자·-·_ 3~20자로 해주세요."})
            if len(pw) < 8:
                return self.send_json(400, {"error": "비밀번호는 8자 이상으로 해주세요."})
            first = not users
            if not first and (not cfg["invite"] or b.get("invite") != cfg["invite"]):
                return self.send_json(403, {"error": "가입 코드가 맞지 않아요."})
            if uid in users:
                return self.send_json(409, {"error": "이미 있는 아이디예요."})
            users[uid] = {"hash": hpw(pw), "admin": first, "created": "dev"}
            wr("users.json", users)
            if not os.path.exists(os.path.join(DEV, "data", uid + ".json")):
                wr(f"data/{uid}.json", {"rev": 1, "data": new_board("JR Board" if first else uid + "의 보드")})
            if first and not cfg["invite"]:
                cfg["invite"] = secrets.token_hex(4)
                wr("config.json", cfg)
            return self.login_as(uid)
        if a == "login" and method == "POST":
            b = self.body()
            uid = str(b.get("user", "")).strip().lower()
            u = users.get(uid)
            if not u or not bcrypt.checkpw(str(b.get("password", "")).encode(), u["hash"].encode()):
                return self.send_json(401, {"error": "아이디나 비밀번호가 틀렸어요."})
            return self.login_as(uid)
        if a == "logout" and method == "POST":
            return self.send_json(200, {"ok": True}, "")
        if not me:
            return self.send_json(401, {"error": "login"})
        if a == "token" and method == "POST":
            token = me + "." + secrets.token_hex(20)
            users[me].setdefault("tokens", []).append({"hash": hashlib.sha256(token.encode()).hexdigest(), "label": "크롬 확장", "created": "dev"})
            users[me]["tokens"] = users[me]["tokens"][-5:]
            wr("users.json", users)
            return self.send_json(200, {"token": token})
        if a == "password" and method == "POST":
            b = self.body()
            if not bcrypt.checkpw(str(b.get("old", "")).encode(), users[me]["hash"].encode()):
                return self.send_json(403, {"error": "지금 비밀번호가 틀렸어요."})
            if len(str(b.get("new", ""))) < 8:
                return self.send_json(400, {"error": "새 비밀번호는 8자 이상으로 해주세요."})
            users[me]["hash"] = hpw(b["new"])
            users[me].pop("temp", None)
            wr("users.json", users)
            return self.send_json(200, {"ok": True})
        if a == "load":
            d = rd(f"data/{me}.json", {"rev": 0, "data": new_board(me + "의 보드")})
            fp = os.path.join(DEV, "data", me + ".json")
            if not d.get("updated") and os.path.exists(fp):  # api.php 처럼 옛 파일은 파일 수정 시각으로
                d["updated"] = datetime.fromtimestamp(os.path.getmtime(fp)).astimezone().isoformat(timespec="seconds")
            d["mustChange"] = bool(users[me].get("temp"))
            return self.send_json(200, d)
        if a == "save" and method == "POST":
            b = self.body()
            cur = rd(f"data/{me}.json", {"rev": 0, "data": None})
            if b.get("rev") != cur["rev"]:
                return self.send_json(409, cur)
            new = {"rev": cur["rev"] + 1, "data": b["data"], "updated": now_iso()}
            wr(f"data/{me}.json", new)
            return self.send_json(200, {"rev": new["rev"], "updated": new["updated"]})
        if a == "cats":
            d = rd(f"data/{me}.json", {"rev": 0, "data": new_board(me + "의 보드")})["data"]
            cats = sorted(enumerate(d.get("categories", [])), key=lambda x: (int(x[1].get("col", 0)), x[0]))
            return self.send_json(200, {"cats": [{"id": c.get("id", ""), "name": c.get("name", "")} for _, c in cats]})
        if a == "add" and method == "POST":
            b = self.body()
            cat = str(b.get("cat", ""))
            url = str(b.get("url", "")).strip()
            if not re.fullmatch(r"https?://\S+", url, re.I):
                return self.send_json(400, {"error": "http(s) 주소만 저장할 수 있어요."})
            title = str(b.get("title", "")).strip()[:200] or urlparse(url).hostname or url
            cur = rd(f"data/{me}.json", {"rev": 0, "data": new_board(me + "의 보드")})
            d = cur["data"]
            key = url_key(url)

            def move_top(links, i):  # api.php 와 같이: 인박스에 이미 있으면 맨 위로
                if i == 0:
                    return False
                links.insert(0, links.pop(i))
                wr(f"data/{me}.json", {"rev": cur["rev"] + 1, "data": d, "updated": now_iso()})
                return True

            for i, l in enumerate(d.setdefault("tray", [])):
                if url_key(l["url"]) == key:
                    return self.send_json(200, {"dup": "임시 보관함", "moved": move_top(d["tray"], i)})
            for c in d["categories"]:
                for i, l in enumerate(c["links"]):
                    if url_key(l["url"]) == key:
                        inbox = bool(re.fullmatch(r"(?i)(inbox|인박스)", c["name"].strip()))
                        return self.send_json(200, {"dup": c["name"], "moved": inbox and move_top(c["links"], i)})
            where = ""
            if cat:
                c = next((c for c in d["categories"] if c.get("id") == cat), None)
                if not c:
                    return self.send_json(404, {"error": "카테고리를 찾을 수 없어요. 보드에서 지웠을 수 있어요."})
                c.setdefault("links", []).insert(0, {"id": "l" + secrets.token_hex(5), "title": title, "url": url})
                where = c["name"]
            else:
                d.setdefault("tray", []).insert(0, {"id": "t" + secrets.token_hex(5), "title": title, "url": url, "added": datetime.now().strftime("%Y-%m-%dT%H:%M")})
            new = {"rev": cur["rev"] + 1, "data": d, "updated": now_iso()}
            wr(f"data/{me}.json", new)
            return self.send_json(200, {"ok": True, "rev": new["rev"], "title": title, "cat": where})
        if a == "hit" and method == "POST":
            b = self.body()
            s = rd(f"stats/{me}.json", empty_stats())
            now = datetime.now()
            l = s["links"].get(b["id"], {"n": 0})
            l.update(n=l["n"] + 1, last=now.strftime("%Y-%m-%dT%H:%M"), title=b.get("title", ""), url=b.get("url", ""), cat=b.get("cat", ""))
            s["links"][b["id"]] = l
            day = now.strftime("%Y-%m-%d")
            s["days"][day] = s["days"].get(day, 0) + 1
            s["hours"][now.hour] += 1
            s["wdays"][(now.weekday() + 1) % 7] += 1  # PHP date('w'): 일요일 0
            s["total"] += 1
            wr(f"stats/{me}.json", s)
            return self.send_json(200, {"ok": True})
        if a == "time" and method == "POST":
            s = rd(f"stats/{me}.json", empty_stats())
            day = datetime.now().strftime("%Y-%m-%d")
            for it in self.body().get("items", []):
                host, sec = str(it.get("host", "")).lower(), int(it.get("sec", 0))
                if host and 0 < sec <= 86400:
                    s["time"][host] = s["time"].get(host, 0) + sec
                    s["timeDays"][day] = s["timeDays"].get(day, 0) + sec
            wr(f"stats/{me}.json", s)
            return self.send_json(200, {"ok": True})
        if a == "icon":
            # 간단 버전: 구글 favicon(404면 없음)만. refresh=1 은 늘 바뀌지 않음으로 답한다
            host = urlparse(q.get("u", [""])[0]).hostname or ""
            if "refresh" in q:
                return self.send_json(200, {"changed": False})
            try:
                req = urllib.request.Request(f"https://www.google.com/s2/favicons?sz=64&domain={host}", headers={"User-Agent": "Mozilla/5.0"})
                # 회사 PC는 SSL 검사 장비가 인증서를 바꿔 끼워 검증이 실패한다 → 테스트 서버에서만 검증 생략
                with urllib.request.urlopen(req, timeout=2, context=ssl._create_unverified_context()) as r:
                    body, ctype = r.read(), r.headers.get("Content-Type", "image/png")
                self.send_response(200)
                self.send_header("Content-Type", ctype)
                self.send_header("Cache-Control", "private, max-age=604800")
                self.end_headers()
                self.wfile.write(body)
            except Exception:
                self.send_response(404)
                self.end_headers()
            return
        if a == "stats":
            return self.send_json(200, rd(f"stats/{me}.json", empty_stats()))
        if a == "title":
            url = q.get("url", [""])[0]
            title = ""
            try:
                req = urllib.request.Request(url, headers={"User-Agent": "Mozilla/5.0"})
                html = urllib.request.urlopen(req, timeout=4).read(65536).decode("utf-8", "ignore")
                m = re.search(r"<title[^>]*>(.*?)</title>", html, re.S | re.I)
                title = re.sub(r"\s+", " ", m.group(1)).strip() if m else ""
            except Exception:
                pass
            return self.send_json(200, {"title": title})
        if a in ("admin", "invite", "deluser", "resetpw") and not admin:
            return self.send_json(403, {"error": "관리자만 할 수 있어요."})
        if a == "admin":
            lst = []
            for uid, u in users.items():
                d = rd(f"data/{uid}.json", {"data": {"categories": []}})
                lst.append({"user": uid, "admin": bool(u.get("admin")), "created": u.get("created", ""), "links": sum(len(c.get("links", [])) for c in d["data"]["categories"])})
            return self.send_json(200, {"invite": cfg["invite"], "users": lst})
        if a == "invite" and method == "POST":
            inv = str(self.body().get("invite", "")).strip()
            if not 4 <= len(inv) <= 40:
                return self.send_json(400, {"error": "가입 코드는 4~40자로 해주세요."})
            cfg["invite"] = inv
            wr("config.json", cfg)
            return self.send_json(200, {"ok": True})
        if a in ("deluser", "resetpw") and method == "POST":
            uid = str(self.body().get("user", ""))
            if uid not in users:
                return self.send_json(404, {"error": "없는 사용자예요."})
            if uid == me:
                return self.send_json(400, {"error": "내 계정은 여기서 바꿀 수 없어요."})
            if a == "deluser":
                del users[uid]
                wr("users.json", users)
                return self.send_json(200, {"ok": True})
            temp = secrets.token_urlsafe(8)[:10]
            users[uid]["hash"] = hpw(temp)
            users[uid]["temp"] = True
            wr("users.json", users)
            return self.send_json(200, {"temp": temp})
        return self.send_json(404, {"error": "unknown"})


if __name__ == "__main__":
    port = int(os.environ.get("LB_DEV_PORT", "8765"))  # 8765를 다른 프로그램이 쓰고 있을 때
    print(f"http://127.0.0.1:{port}/")
    ThreadingHTTPServer(("127.0.0.1", port), H).serve_forever()
