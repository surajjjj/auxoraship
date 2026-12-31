"""Measures the panel's calls one by one and then with many users at once.
Use: python3 tools/speed.py http://localhost:8001 email password [users]"""
import sys, json, time, http.cookiejar, urllib.request, urllib.parse
from concurrent.futures import ThreadPoolExecutor
base, email, password = sys.argv[1:4]; users = int(sys.argv[4]) if len(sys.argv) > 4 else 0
jar = http.cookiejar.CookieJar(); web = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))
def call(method, path, body=None):
    r = urllib.request.Request(base + path, method=method, data=None if body is None else json.dumps(body).encode(), headers={'Accept': 'application/json', 'Content-Type': 'application/json'})
    for c in jar:
        if c.name == 'XSRF-TOKEN': r.add_header('X-XSRF-TOKEN', urllib.parse.unquote(c.value))
    t = time.time()
    try: code, data = 200, web.open(r, timeout=60).read()
    except urllib.error.HTTPError as e: code, data = e.code, e.read()
    return code, (time.time() - t) * 1000, data
call('GET', '/panel/csrf'); code, _, data = call('POST', '/panel/login', {'email': email, 'password': password})
if code != 200: sys.exit(data)
v = '/panel/v1/'
order = json.loads(call('GET', v + 'orders?limit=1')[2])['data'][0]; ship = json.loads(call('GET', v + 'shipments?limit=1')[2])['data'][0]
paths = ['me', 'overview?days=30', 'overview?days=90', 'orders?with_total=1', 'orders?status=ready&with_total=1', 'orders?q=L99', 'orders?q=Rohit', 'orders?q=L99999', 'orders/' + order['id'], 'shipments?with_total=1', 'shipments?status=delivered', 'shipments?q=LOAD777', 'shipments/' + ship['id'], 'ndr-cases?with_total=1', 'inventory?with_total=1', 'cod-due', 'forecast', 'predictions', 'events', 'audit-logs', 'customers']
extra = [('analytics/ask', {'question': 'RTO rate by courier last 30 days'}), ('reports/preview', {'type': 'orders', 'filters': {}}), ('reports/preview', {'type': 'shipments', 'filters': {}})]
for p in paths:
    a = [call('GET', v + p) for _ in range(3)]; print(f'{min(x[1] for x in a):7.0f} ms  {a[0][0]}  {p[:60]}')
for p, b in extra:
    a = [call('POST', v + p, b) for _ in range(2)]; print(f'{min(x[1] for x in a):7.0f} ms  {a[0][0]}  POST {p} {json.dumps(b)[:50]}')
if users:
    mix = ['orders?with_total=1', 'shipments?with_total=1', 'orders/' + order['id'], 'overview?days=30', 'ndr-cases']
    t = time.time()
    with ThreadPoolExecutor(users) as ex: r = list(ex.map(lambda i: call('GET', v + mix[i % len(mix)]), range(users * 15)))
    s = sorted(x[1] for x in r); print(f'{users} users: {len(r) / (time.time() - t):.0f} calls a second, half under {s[len(s) // 2]:.0f} ms, 95% under {s[int(len(s) * .95)]:.0f} ms, {sum(x[0] != 200 for x in r)} failed')
