"""크롬 웹 스토어 홍보 이미지(store/promo-440x280.png)를 만든다: 잉크색 배경 + 흰 닻 + Anchors.

    python tools/make_store_images.py

스크린샷(store/screenshot-*.png, 1280x800)은 테스트 서버의 ?shot= 화면을 헤드리스 크롬으로 찍는다:
    chrome --headless=new --window-size=1280,800 --virtual-time-budget=15000 --screenshot=out.png "http://localhost:8765/?shot=light"
"""
import math
import os

from PIL import Image, ImageDraw, ImageFont

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
OUT = os.path.join(ROOT, "store")
os.makedirs(OUT, exist_ok=True)
FONTS = r"C:\Windows\Fonts"

W, H, K = 440, 280, 3  # 3배로 그린 뒤 줄인다
img = Image.new("RGB", (W * K, H * K), (26, 26, 26))
d = ImageDraw.Draw(img)

# 닻 (왼쪽)
cx, top, s, lw = 118 * K, 72 * K, 1.0 * K, 9 * K
white = (255, 255, 255)
d.ellipse([cx - 12 * s, top, cx + 12 * s, top + 24 * s], outline=white, width=lw)
d.line([cx, top + 24 * s, cx, top + 132 * s], fill=white, width=lw)
d.line([cx - 24 * s, top + 50 * s, cx + 24 * s, top + 50 * s], fill=white, width=lw)
box = [cx - 52 * s, top + 40 * s, cx + 52 * s, top + 134 * s]
d.arc(box, start=15, end=165, fill=white, width=lw)
r = lw / 2
ends = [(cx - 24 * s, top + 50 * s), (cx + 24 * s, top + 50 * s)]
for ang in (15, 165):
    a = math.radians(ang)
    ends.append((cx + (52 * s - r) * math.cos(a), top + 87 * s + (47 * s - r) * math.sin(a)))
for x, y in ends:
    d.ellipse([x - r, y - r, x + r, y + r], fill=white)

# 글자 (오른쪽)
title = ImageFont.truetype(os.path.join(FONTS, "georgiai.ttf"), 46 * K)
sub = ImageFont.truetype(os.path.join(FONTS, "malgun.ttf"), 15 * K)
d.text((182 * K, 100 * K), "Anchors", font=title, fill=white)
d.text((185 * K, 162 * K), "링크를 걸어 두는 곳", font=sub, fill=(170, 170, 176))

img.resize((W, H), Image.LANCZOS).save(os.path.join(OUT, "promo-440x280.png"))
print("만들었어요:", os.path.join(OUT, "promo-440x280.png"))
