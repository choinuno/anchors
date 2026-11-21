"""아이폰 공유 시트용 'Anchors에 저장' 단축어를 만들고 서명한다 (맥에서만).

    python3 tools/make_shortcut.py            # ios/Anchors에 저장.shortcut (서명본)

- 받을 때 '연결 코드'를 묻는다(WFWorkflowImportQuestions). 파일에는 코드가 들어 있지 않다.
- 하는 일: 공유한 주소 → api.php?a=add (X-LB-Token) → 결과를 알림으로.
  입력 없이 실행하면 클립보드, 저장에 실패하면 받은 내용을 알림에 보여 준다.
- 서명: macOS `shortcuts sign --mode anyone` (iCloud 로그인 필요, 애플 서버에 접속).
"""
import plistlib
import subprocess
import sys
import tempfile
import uuid
from pathlib import Path

API = 'https://wherethelightis.link/anchors/api.php?a=add'
ROOT = Path(__file__).resolve().parent.parent
OUT = ROOT / 'ios' / 'Anchors에 저장.shortcut'


def uid():
    return str(uuid.uuid4()).upper()


def ref(u, name):
    return {'OutputUUID': u, 'Type': 'ActionOutput', 'OutputName': name}


def attach(r):
    return {'Value': r, 'WFSerializationType': 'WFTextTokenAttachment'}


INPUT = {'Type': 'ExtensionInput'}
INPUT_URL = {'Type': 'ExtensionInput', 'Aggrandizements': [
    {'Type': 'WFCoercionVariableAggrandizement', 'CoercionItemClass': 'WFURLContentItem'}]}


def text(*parts):
    """문자열과 변수(ref)를 이어 붙인 단축어 텍스트."""
    s, ranges = '', {}
    for p in parts:
        if isinstance(p, str):
            s += p
        else:
            ranges['{%d, 1}' % len(s)] = p
            s += '￼'
    return {'Value': {'string': s, 'attachmentsByRange': ranges}, 'WFSerializationType': 'WFTextTokenString'}


def dictionary(pairs):
    return {'Value': {'WFDictionaryFieldValueItems': [
        {'WFItemType': 0, 'WFKey': text(k), 'WFValue': text(v)} for k, v in pairs
    ]}, 'WFSerializationType': 'WFDictionaryFieldValue'}


def act(ident, **params):
    return {'WFWorkflowActionIdentifier': 'is.workflow.actions.' + ident, 'WFWorkflowActionParameters': params}


def if_(r, cond, g):  # cond 100 = 값이 있음, 101 = 값이 없음
    return act('conditional', GroupingIdentifier=g, WFControlFlowMode=0, WFCondition=cond,
               WFInput={'Type': 'Variable', 'Variable': attach(r)})


def else_(g):
    return act('conditional', GroupingIdentifier=g, WFControlFlowMode=1)


def end_(g):
    return act('conditional', GroupingIdentifier=g, WFControlFlowMode=2, UUID=uid())


def notify(*parts):
    return act('notification', WFNotificationActionTitle='Anchors', WFNotificationActionBody=text(*parts),
               WFNotificationActionSound=False)


def value(u_dict, key):
    u = uid()
    return u, act('getvalueforkey', UUID=u, WFInput=attach(ref(u_dict, 'Contents of URL')),
                  WFDictionaryKey=key, WFGetDictionaryValueType='Value')


def build():
    tok, url, first, name, res = (uid() for _ in range(5))
    g_dup, g_err = uid(), uid()
    dup, a_dup = value(res, 'dup')
    err, a_err = value(res, 'error')
    title, a_title = value(res, 'title')
    actions = [
        act('gettext', UUID=tok, WFTextActionText=''),  # 0: 받을 때 연결 코드가 들어감
        # 입력을 URL로 바꿔 읽는다. 'URL 가져오기'(detect.link)는 사파리 웹 페이지를 본문 글자로 바꿔 거기서 찾으므로 못 씀.
        # 주소가 없으면 빈 값이 가고 서버가 'http(s) 주소만…' 오류로 돌려준다
        act('getitemfromlist', UUID=url, WFInput=attach(INPUT_URL), WFItemSpecifier='First Item'),
        act('getitemfromlist', UUID=first, WFInput=attach(INPUT), WFItemSpecifier='First Item'),
        act('getitemname', UUID=name, WFInput=attach(ref(first, 'Item from List'))),
        act('downloadurl', UUID=res, WFURL=API, WFHTTPMethod='POST', ShowHeaders=True,
            WFHTTPHeaders=dictionary([('X-LB-Token', ref(tok, 'Text')), ('X-Requested-With', 'links')]),
            WFHTTPBodyType='JSON',
            WFJSONValues=dictionary([('url', ref(url, 'Item from List')), ('title', ref(name, 'Name'))])),
        a_dup,
        if_(ref(dup, 'Dictionary Value'), 100, g_dup),
        notify("이미 '", ref(dup, 'Dictionary Value'), "'에 있어요."),
        else_(g_dup),
        a_err,
        if_(ref(err, 'Dictionary Value'), 100, g_err),
        notify('저장하지 못했어요: ', ref(err, 'Dictionary Value'), '\n받은 내용: ', INPUT),
        else_(g_err),
        a_title,
        notify('인박스에 저장했어요\n', ref(title, 'Dictionary Value')),
        end_(g_err),
        end_(g_dup),
    ]
    return {
        'WFWorkflowClientVersion': '2607.0.2',
        'WFWorkflowMinimumClientVersion': 900,
        'WFWorkflowMinimumClientVersionString': '900',
        'WFWorkflowIcon': {'WFWorkflowIconStartColor': 255, 'WFWorkflowIconGlyphNumber': 59511},
        'WFWorkflowTypes': ['ActionExtension'],
        'WFWorkflowInputContentItemClasses': ['WFURLContentItem', 'WFSafariWebPageContentItem', 'WFStringContentItem'],
        'WFWorkflowHasShortcutInputVariables': True,
        # 공유 시트가 아니라 단축어 앱·위젯에서 바로 누르면 클립보드의 주소를 쓴다
        'WFWorkflowNoInputBehavior': {'Name': 'WFWorkflowNoInputBehaviorGetClipboard', 'Parameters': {}},
        'WFWorkflowOutputContentItemClasses': [],
        'WFWorkflowImportQuestions': [{
            'ActionIndex': 0, 'Category': 'Parameter', 'ParameterKey': 'WFTextActionText', 'DefaultValue': '',
            'Text': 'Anchors 연결 코드를 붙여넣으세요 (보드 ⋯ → 크롬 확장 · 북마클릿 → 발급)',
        }],
        'WFWorkflowActions': actions,
    }


def main():
    OUT.parent.mkdir(exist_ok=True)
    with tempfile.TemporaryDirectory() as d:
        raw = Path(d) / 'unsigned.shortcut'
        raw.write_bytes(plistlib.dumps(build(), fmt=plistlib.FMT_BINARY))
        if '--unsigned' in sys.argv:
            OUT.write_bytes(raw.read_bytes())
        else:
            subprocess.run(['shortcuts', 'sign', '--mode', 'anyone', '--input', str(raw), '--output', str(OUT)], check=True)
    print('만듦:', OUT, OUT.stat().st_size, 'bytes')


if __name__ == '__main__':
    main()
