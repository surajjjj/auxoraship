"""Calls every GET of the public API and compares the answers with docs/openapi.yaml.
Use: python3 tools/contract.py http://localhost:8000 email password (an owner of a company with data)"""
import sys, re, json, yaml, urllib.request, urllib.parse, http.cookiejar, os
from jsonschema import Draft202012Validator
base, email, password = sys.argv[1:4]
spec = yaml.safe_load(open(os.path.join(os.path.dirname(os.path.abspath(__file__)), '../docs/openapi.yaml')))
jar = http.cookiejar.CookieJar(); web = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))
def call(m, p, b=None, h={}):
    r = urllib.request.Request(base + p, method=m, data=None if b is None else json.dumps(b).encode(), headers={'Accept': 'application/json', 'Content-Type': 'application/json', **h})
    for c in jar:
        if c.name == 'XSRF-TOKEN': r.add_header('X-XSRF-TOKEN', urllib.parse.unquote(c.value))
    try: s = web.open(r, timeout=40); return s.status, s.read(), s.headers.get('Content-Type', '')
    except urllib.error.HTTPError as e: return e.code, e.read(), e.headers.get('Content-Type', '')
call('GET', '/panel/csrf'); assert call('POST', '/panel/login', {'email': email, 'password': password})[0] == 200
scopes = list(json.loads(call('GET', '/panel/v1/roles')[1])['scopes'])
client = json.loads(call('POST', '/panel/v1/api-clients', {'name': 'Contract test', 'environment': 'live', 'rate_limit_per_minute': 600})[1])
key = json.loads(call('POST', '/panel/v1/api-keys', {'api_client_id': client['id'], 'scopes': scopes})[1]); auth = {'Authorization': 'Bearer ' + key['key']}
def deref(x):
    while isinstance(x, dict) and '$ref' in x:
        y = spec
        for k in x['$ref'][2:].split('/'): y = y[k]
        x = y
    return x
ids, bad, n = {}, 0, 0
paths = sorted((p for p in spec['paths'] if 'get' in spec['paths'][p]), key=lambda p: p.count('{'))
for p in paths:
    if '{' in p:
        parent = p.split('/{')[0]
        if not ids.get(parent): print(f'skip   {p} (no record to look at)'); continue
        url = re.sub(r'\{[^}]+\}', lambda _: ids[parent], p)
    else: url = p
    code, body, kind = call('GET', '/v1' + url, h=auth); n += 1
    if code != 200: bad += 1; print(f'{code}    {p} {body[:200]}'); continue
    if 'json' not in kind: continue
    data = json.loads(body)
    if isinstance(data, dict) and isinstance(data.get('data'), list) and data['data'] and isinstance(data['data'][0], dict): ids.setdefault(p, data['data'][0].get('code' if p == '/connectors' else 'id')); p == '/shipments' and ids.setdefault('/tracking', data['data'][0]['awb_numbers'][0])
    ok = deref(spec['paths'][p]['get']['responses'].get('200')); schema = (ok or {}).get('content', {}).get('application/json', {}).get('schema')
    if not schema: continue
    e = list(Draft202012Validator({**schema, 'components': spec['components']}).iter_errors(data))
    if e:
        bad += 1; print(f'differs {p}')
        for x in list({(re.sub(r"\d+", "N", x.json_path), re.sub(r"^.{120,}?(?= is )", "…", x.message)[:200]) for x in e})[:6]: print('       ', *x)
call('DELETE', f"/panel/v1/api-keys/{key['id']}"); print(f'{n} calls checked, {bad} with differences'); sys.exit(bool(bad))
