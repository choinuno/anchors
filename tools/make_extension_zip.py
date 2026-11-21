"""크롬 웹 스토어 업로드용 zip 을 만든다: extension/ 의 파일들을 zip 최상위에.

    python tools/make_extension_zip.py

회사 PC 사내 DRM이 Documents·다운로드·바탕화면의 .zip 을 1~2분 뒤 암호화(.sLDH)하므로
zip 은 %LOCALAPPDATA%\\Temp 아래에 만든다 (AppData 는 암호화 대상이 아님). 만든 뒤 바로 업로드할 것.
"""
import json
import os
import zipfile

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
EXT = os.path.join(ROOT, "extension")
FILES = ["manifest.json", "background.js", "options.html", "options.js",
         "popup.html", "popup.js", "newtab.html", "newtab.js",
         "icons/16.png", "icons/32.png", "icons/48.png", "icons/128.png"]

manifest = json.load(open(os.path.join(EXT, "manifest.json"), encoding="utf-8"))
ver = manifest["version"]
out_dir = os.path.join(os.environ.get("LOCALAPPDATA", os.path.expanduser("~")), "Temp", "anchors-store")
os.makedirs(out_dir, exist_ok=True)
out = os.path.join(out_dir, f"anchors-extension-{ver}.zip")

with zipfile.ZipFile(out, "w", zipfile.ZIP_DEFLATED) as z:
    for f in FILES:
        z.write(os.path.join(EXT, f), f)

with zipfile.ZipFile(out) as z:
    m = json.loads(z.read("manifest.json"))
    assert m["version"] == ver
    print("파일:", z.namelist())
print("버전:", ver, "| 단축키:", ", ".join(f"{k}={v['suggested_key']['default']}" for k, v in m.get("commands", {}).items()))
print("만들었어요:", out, f"({os.path.getsize(out)} bytes)")
