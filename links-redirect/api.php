<?php
// 2026-10-21 주소가 /links/ → /anchors/ 로 바뀜. 확장 1.0.0 은 /links/api.php 고정이라 새 폴더의 api.php 를 그대로 실행한다
// (데이터·설정은 anchors/api.php 의 __DIR__ = web/anchors/ 를 쓴다)
require __DIR__ . '/../anchors/api.php';
