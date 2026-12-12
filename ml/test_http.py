"""Read-only endpoint checks plus a rejected-CSRF POST against local demo accounts."""
import csv
import hashlib
import http.cookiejar
import io
import json
import re
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

BASE = 'http://localhost/2027/score-system/'
ROOT = Path(__file__).resolve().parents[1]


def request(client, path, data=None):
    payload = urllib.parse.urlencode(data).encode() if data is not None else None
    try:
        with client.open(BASE + path, payload, timeout=20) as response:
            return response.status, response.read(), response.headers
    except urllib.error.HTTPError as error:
        return error.code, error.read(), error.headers


def login(identifier, password):
    client = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
    status, body, _ = request(client, 'auth/login.php?role=teacher')
    assert status == 200
    token = re.search(rb'name="_csrf" value="([a-f0-9]+)"', body).group(1).decode()
    status, body, _ = request(client, 'auth/login.php?role=teacher',
        {'_csrf': token, 'role': 'teacher', 'identifier': identifier, 'password': password})
    assert status == 200 and b'auth-wrap' not in body, 'Demo login failed.'
    return client


if __name__ == '__main__':
    teacher = login('teacher1', 'teacher123')
    status, body, _ = request(teacher, 'teacher/risk_demo.php')
    assert status == 200 and b'logreg-synthetic-v1-' in body and b'SYN-' in body
    assert 'เปิด AI Coach ตัวอย่าง'.encode() in body
    assert body.count(b'<tr>') == 26, 'Demo page should paginate 25 records.'
    assert b'Fatal error' not in body and b'Warning:' not in body
    status, body, _ = request(teacher, 'teacher/risk_demo.php?split=all&p=40')
    assert status == 200 and b'SYN-100000' in body and b'SYN-0001' not in body
    status, body, headers = request(teacher, 'teacher/risk_demo.php?download=dataset')
    assert status == 200 and 'attachment' in headers['Content-Disposition']
    assert len(list(csv.DictReader(io.StringIO(body.decode())))) == 100000
    model = json.loads((ROOT / 'includes/models/risk_synthetic_v1.json').read_text())
    assert hashlib.sha256(body).hexdigest() == model['dataset']['sha256']
    cases = json.loads((ROOT / 'ml/artifacts/parity_cases.json').read_text())
    scenario = next(case['row'] for case in cases
        if case['row']['overdue_missing_count'] >= 2 and case['row']['due_soon_count'] >= 1
        and case['row']['submitted_count'] + case['row']['late_count'] + case['row']['overdue_missing_count'] >= 3)
    coach_path = 'teacher/risk_coach.php?demo=' + scenario['synthetic_id']
    status, body, _ = request(teacher, coach_path)
    assert status == 200 and b'AI COACH' in body and 'What-if Simulation'.encode() in body
    assert model['model_version'].encode() in body and 'บุคคลสังเคราะห์'.encode() in body
    status, body, _ = request(teacher, coach_path + '&resolve=1')
    assert status == 200 and 'หลังส่งงานค้าง 1 ชิ้น'.encode() in body and 'จุดร้อยละ'.encode() in body
    assert request(teacher, 'teacher/risk_coach.php?demo=SYN-9999')[0] == 404
    status, body, _ = request(teacher, 'teacher/risk.php')
    assert status == 200 and 'AI สาธิต'.encode() in body
    assert b'Fatal error' not in body and b'Warning:' not in body
    status, _, _ = request(teacher, 'teacher/risk.php?subject=2')
    assert status == 403, 'Teacher 1 must not see teacher 2 subject.'
    status, _, _ = request(teacher, 'teacher/risk_coach.php?student=1&subject=2')
    assert status == 403, 'Teacher 1 must not open a coach page for teacher 2 subject.'
    status, _, _ = request(teacher, 'teacher/risk.php', {'action': 'snapshot', 'subject_id': 0, '_csrf': 'invalid'})
    assert status == 403, 'Invalid CSRF POST must be rejected without a server error.'
    admin = login('admin', 'admin123')
    for path in ['teacher/risk_demo.php', 'teacher/risk_demo.php?download=dataset',
                 'teacher/risk.php', 'teacher/risk_coach.php?demo=' + scenario['synthetic_id']]:
        assert request(admin, path)[0] == 403, 'Admin cannot access academic predictions.'
    anonymous = urllib.request.build_opener()
    status, body, _ = request(anonymous, 'teacher/risk_demo.php?download=dataset')
    assert b'auth-wrap' in body and b'SYN-0001' not in body, 'Anonymous download must require login.'
    status, body, _ = request(anonymous, 'teacher/risk_coach.php?demo=' + scenario['synthetic_id'])
    assert b'auth-wrap' in body and b'AI COACH' not in body, 'Anonymous coach access must require login.'
    for path in ['ml/train_demo.py', 'ml/artifacts/synthetic_students.csv',
                 'includes/models/risk_synthetic_v1.json', 'tests/risk_model_test.php']:
        assert request(anonymous, path)[0] == 403, 'Direct artifact access must be denied.'
    print('PASS: demo pagination, AI Coach/What-if, 100000-row download/hash, serving page, teacher scope, CSRF, admin/anonymous isolation and artifact protection.')
