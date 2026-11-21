# 스토어 스크린샷용 예시 계정(demo / demopass1)과 공개 사이트로만 된 보드·통계를 dev/ 에 만든다
#   python tools/seed_demo.py → 테스트 서버 → 헤드리스 크롬으로 http://localhost:8765/?shot=light|board|dark|stats
#   (자세한 명령은 tools/make_store_images.py 맨 위). 끝나면 dev/ 폴더를 지운다.
import json, os, random
from datetime import datetime, timedelta
import bcrypt

DEV = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), "dev")  # 회사 PC·맥 어디서든
os.makedirs(os.path.join(DEV, "data"), exist_ok=True)
os.makedirs(os.path.join(DEV, "stats"), exist_ok=True)

cats = [
    (0, "Work", [("Gmail", "https://mail.google.com"), ("Google Calendar", "https://calendar.google.com"), ("Notion", "https://www.notion.so"), ("Slack", "https://slack.com"), ("Figma", "https://www.figma.com"), ("Linear", "https://linear.app"), ("Google Drive", "https://drive.google.com")]),
    (0, "Reading", [("The New Yorker", "https://www.newyorker.com"), ("The Economist", "https://www.economist.com"), ("Medium", "https://medium.com"), ("Substack", "https://substack.com")]),
    (1, "Dev", [("GitHub", "https://github.com"), ("Stack Overflow", "https://stackoverflow.com"), ("MDN Web Docs", "https://developer.mozilla.org"), ("Can I use", "https://caniuse.com"), ("npm", "https://www.npmjs.com"), ("Vercel", "https://vercel.com"), ("Hacker News", "https://news.ycombinator.com")]),
    (1, "AI", [("Claude", "https://claude.ai"), ("Perplexity", "https://www.perplexity.ai"), ("Hugging Face", "https://huggingface.co")]),
    (2, "News", [("BBC News", "https://www.bbc.com/news"), ("Reuters", "https://www.reuters.com"), ("The Verge", "https://www.theverge.com"), ("TechCrunch", "https://techcrunch.com"), ("Bloomberg", "https://www.bloomberg.com"), ("Financial Times", "https://www.ft.com")]),
    (3, "Shopping", [("Amazon", "https://www.amazon.com"), ("eBay", "https://www.ebay.com"), ("IKEA", "https://www.ikea.com"), ("Apple", "https://www.apple.com")]),
    (3, "Music", [("Spotify", "https://open.spotify.com"), ("SoundCloud", "https://soundcloud.com"), ("Bandcamp", "https://bandcamp.com"), ("Rate Your Music", "https://rateyourmusic.com")]),
    (4, "Video", [("YouTube", "https://www.youtube.com"), ("Netflix", "https://www.netflix.com"), ("Vimeo", "https://vimeo.com"), ("Twitch", "https://www.twitch.tv")]),
    (2, "Inbox", [("Pinterest", "https://www.pinterest.com"), ("Dribbble", "https://dribbble.com"), ("Behance", "https://www.behance.net")]),
    (4, "Travel", [("Google Maps", "https://maps.google.com"), ("Airbnb", "https://www.airbnb.com"), ("Booking.com", "https://www.booking.com"), ("Skyscanner", "https://www.skyscanner.net")]),
]
categories = []
for i, (col, name, links) in enumerate(cats):
    categories.append({"id": f"c{i}", "name": name, "col": col, "collapsed": False,
                       "links": [{"id": f"l{i}_{j}", "title": t, "url": u} for j, (t, u) in enumerate(links)]})
tray = [
    {"id": "t1", "title": "Raycast — Your shortcut to everything", "url": "https://www.raycast.com", "added": "2026-10-07T09:12"},
    {"id": "t2", "title": "Things 3", "url": "https://culturedcode.com/things/", "added": "2026-10-07T08:40"},
    {"id": "t3", "title": "Obsidian", "url": "https://obsidian.md", "added": "2026-10-06T21:05"},
]
data = {"title": "Anchors", "columns": 5, "tray": tray, "categories": categories}
json.dump({"rev": 1, "data": data}, open(os.path.join(DEV, "data", "demo.json"), "w", encoding="utf-8"), ensure_ascii=False)

users = {"demo": {"hash": bcrypt.hashpw(b"demopass1", bcrypt.gensalt(4)).decode(), "admin": True, "created": "demo"}}
json.dump(users, open(os.path.join(DEV, "users.json"), "w", encoding="utf-8"))
json.dump({"invite": "demo"}, open(os.path.join(DEV, "config.json"), "w", encoding="utf-8"))

random.seed(7)
now = datetime(2026, 10, 7, 10)
links = {}
weights = {"l0_0": 40, "l2_0": 34, "l0_2": 28, "l3_0": 25, "l7_0": 18, "l2_1": 14, "l4_2": 11, "l0_1": 9, "l1_0": 7, "l6_0": 6, "l2_2": 5, "l5_0": 4}
total = 0
for lid, n in weights.items():
    i, j = map(int, lid[1:].split("_"))
    t, u = cats[i][2][j]
    links[lid] = {"n": n, "last": (now - timedelta(hours=random.randint(1, 60))).strftime("%Y-%m-%dT%H:%M"), "title": t, "url": u, "cat": cats[i][1]}
    total += n
days = {}
left = total
for d in range(29, -1, -1):
    day = (now - timedelta(days=d)).strftime("%Y-%m-%d")
    v = 0 if (now - timedelta(days=d)).weekday() >= 5 and random.random() < .6 else random.randint(3, 12)
    days[day] = v
s = sum(days.values())
days = {k: max(0, round(v * total / s)) for k, v in days.items()}
hours = [0] * 24
for h, w in {8: 6, 9: 22, 10: 26, 11: 18, 13: 14, 14: 20, 15: 17, 16: 13, 17: 9, 20: 8, 21: 12, 22: 10, 23: 4}.items():
    hours[h] = w
wdays = [9, 38, 41, 36, 39, 33, 5]
time = {"github.com": 41000, "mail.google.com": 26500, "notion.so": 21000, "claude.ai": 18800, "youtube.com": 15200, "figma.com": 9800, "stackoverflow.com": 7300, "newyorker.com": 4100}
stats = {"since": "2026-09-08", "total": total, "links": links, "days": days, "hours": hours, "wdays": wdays, "time": time, "timeDays": {}}
json.dump(stats, open(os.path.join(DEV, "stats", "demo.json"), "w", encoding="utf-8"), ensure_ascii=False)
print("ok", total)
