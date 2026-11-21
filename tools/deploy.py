"""Anchors 를 NAS 에 배포한다 — 공용 도구 `Projects/NAS 배포 도구/nas_deploy.py links` 를 부른다.

    python tools/deploy.py                index.html·api.php 중 바뀐 것 올리기
    python tools/deploy.py privacy.html   다른 파일도 (허용 목록 안에서만)
    python tools/deploy.py --check        올리지 않고 PC·NAS 비교
    python tools/deploy.py --rollback     마지막 배포 직전으로 되돌리기
    python tools/deploy.py --setup        DSM 배포 계정 저장 (사용자가 직접 입력)

자세한 규칙·배포 기록은 [[NAS 배포 도구]] 노트.
"""
import os
import subprocess
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
TOOL = os.path.join(os.path.dirname(ROOT), "NAS 배포 도구", "nas_deploy.py")
args = sys.argv[1:]
cmd = [sys.executable, TOOL] + (args if "--setup" in args else ["links"] + args)
sys.exit(subprocess.call(cmd))
