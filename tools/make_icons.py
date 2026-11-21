"""크롬 확장 아이콘(extension/icons/16·32·48·128.png)을 만든다: 잉크색 둥근 사각형 + 흰 닻.

    python tools/make_icons.py
"""
import os

from PIL import Image, ImageDraw

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
OUT = os.path.join(ROOT, "extension", "icons")
os.makedirs(OUT, exist_ok=True)

S = 512  # 크게 그린 뒤 줄여서 매끄럽게
img = Image.new("RGBA", (S, S), (0, 0, 0, 0))
d = ImageDraw.Draw(img)
d.rounded_rectangle([0, 0, S - 1, S - 1], radius=118, fill=(26, 26, 26, 255))

W = 34  # 선 굵기
white = (255, 255, 255, 255)
cx = S // 2
# 고리
d.ellipse([cx - 44, 88, cx + 44, 176], outline=white, width=W)
# 기둥
d.line([cx, 176, cx, 420], fill=white, width=W)
# 가로대
d.line([cx - 78, 236, cx + 78, 236], fill=white, width=W)
# 아래 호 (반원에 가깝게)
import math
box = [cx - 150, 150, cx + 150, 420]
d.arc(box, start=15, end=165, fill=white, width=W)
# 둥근 끝: 가로대 양끝, 기둥 아래, 호 양끝
r = W // 2
ends = [(cx - 78, 236), (cx + 78, 236)]
for ang in (15, 165):
    a = math.radians(ang)
    rx, ry = 150 - r, (420 - 150) / 2 - r
    ends.append((cx + rx * math.cos(a), 285 + ry * math.sin(a)))
for x, y in ends:
    d.ellipse([x - r, y - r, x + r, y + r], fill=white)

for n in (16, 32, 48, 128):
    img.resize((n, n), Image.LANCZOS).save(os.path.join(OUT, f"{n}.png"))
print("만들었어요:", OUT)

# 홈 화면 앱(PWA) 아이콘: web/icon-192.png, icon-512.png, apple-touch-icon.png(180)
# 둥근 모서리 없이 꽉 찬 잉크색 사각형 — 아이폰·안드로이드가 알아서 모양을 깎는다(maskable). 닻은 가운데 60%
WEB = os.path.join(ROOT, "web")
full = Image.new("RGBA", (S, S), (26, 26, 26, 255))
full.paste(img.resize((int(S * 0.78), int(S * 0.78)), Image.LANCZOS), (int(S * 0.11), int(S * 0.11)), img.resize((int(S * 0.78), int(S * 0.78)), Image.LANCZOS))
for name, n in (("icon-192.png", 192), ("icon-512.png", 512), ("apple-touch-icon.png", 180)):
    full.convert("RGB").resize((n, n), Image.LANCZOS).save(os.path.join(WEB, name))
print("만들었어요: web/icon-192.png, icon-512.png, apple-touch-icon.png")

# 스토어 아이콘: 크롬 웹 스토어 가이드라인 — 128×128 캔버스에 그림 96×96, 둘레 16px 투명
STORE = os.path.join(ROOT, "store")
os.makedirs(STORE, exist_ok=True)
store = Image.new("RGBA", (128, 128), (0, 0, 0, 0))
store.paste(img.resize((96, 96), Image.LANCZOS), (16, 16))
store.save(os.path.join(STORE, "icon-128.png"))
print("만들었어요:", os.path.join(STORE, "icon-128.png"))
