"""Writes one Eloquent model per tenant or global table from model.txt. Run: python3 tools/make_models.py"""
import re, os
root = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
src = open(os.path.join(root, 'tools/gen.py')).read().split('byn={')[0].replace("open('model.txt')", f"open('{root}/tools/model.txt')")
ns = {}; exec(src, ns); tabs = ns['tabs']
C = lambda n, **k: dict(name=n, type=k.get('type', 'text'), ref=k.get('ref'), comp=k.get('comp', False), nn=False, inn=None, default=None)
tabs += [
 dict(name='number_sequences', tenant=True, log=False, desc='Running document numbers', cols=[C('code'), C('last_value', type='bigint')]),
 dict(name='bulk_jobs', tenant=True, log=False, desc='Progress of a bulk action', cols=[C('type'), C('status'), C('total', type='integer'), C('results', type='jsonb'), C('finished_at', type='timestamptz')]),
 dict(name='membership_invites', tenant=True, log=False, desc='Invitations to join a company', cols=[C('email'), C('expires_at', type='timestamptz'), C('accepted_at', type='timestamptz')]),
]
irregular = {'awbs': 'Awb', 'customers': 'Customer', 'skus': 'Sku', 'returns': 'ReturnRequest', 'courier_performance_daily': 'CourierPerformanceDaily', 'api_usage_daily': 'ApiUsageDaily', 'order_addresses': 'OrderAddress', 'serviceability_cache': 'ServiceabilityCache'}
def sing(w):
    if w.endswith('ies'): return w[:-3] + 'y'
    if w.endswith('sses') or w.endswith('ches'): return w[:-2]
    if w.endswith('s') and not w.endswith('ss'): return w[:-1]
    return w
def cls(t):
    if t in irregular: return irregular[t]
    p = t.split('_'); p[-1] = sing(p[-1]); return ''.join(x.capitalize() for x in p)
def camel(s):
    p = s.split('_'); return p[0] + ''.join(x.capitalize() for x in p[1:])
back = {}
for t in tabs:
    for c in t['cols']:
        if c['ref'] and c['comp']: back.setdefault(c['ref'], []).append((t['name'], c['name']))
out = os.path.join(root, 'app/Models')
for t in tabs:
    if t['name'] == 'users': continue
    k = cls(t['name']); casts = []; rel = []; names = {c['name'] for c in t['cols']}
    for c in t['cols']:
        ty = c['type']
        if ty == 'jsonb': casts.append((c['name'], "'array'"))
        elif ty == 'timestamptz': casts.append((c['name'], "'immutable_datetime'"))
        elif ty == 'date': casts.append((c['name'], "'immutable_date:Y-m-d'"))
        elif ty == 'boolean': casts.append((c['name'], "'boolean'"))
        elif ty in ('bigint', 'integer'): casts.append((c['name'], "'integer'"))
        elif ty.startswith('numeric'): casts.append((c['name'], "'float'"))
        elif ty.endswith('[]'): casts.append((c['name'], '\\App\\Support\\PgArray::class'))
        elif ty == 'bytea': casts.append((c['name'], '\\App\\Support\\Bytea::class'))
        if c['ref']:
            n = camel(c['name'][:-3]) if c['name'].endswith('_id') else camel(c['name'])
            target = '\\App\\Models\\' + cls(c['ref'])
            if n in ('order',) and False: pass
            rel.append(f"    public function {n}(): \\Illuminate\\Database\\Eloquent\\Relations\\BelongsTo\n    {{\n        return $this->belongsTo({target}::class, '{c['name']}');\n    }}")
    seen = set()
    for (o, col) in back.get(t['name'], []):
        n = camel(o); base = sing(t['name']) + '_id'
        if col != base: n = n + 'By' + ''.join(x.capitalize() for x in col[:-3].split('_'))
        if n in seen or n in names: continue
        seen.add(n)
        rel.append(f"    public function {n}(): \\Illuminate\\Database\\Eloquent\\Relations\\HasMany\n    {{\n        return $this->hasMany(\\App\\Models\\{cls(o)}::class, '{col}');\n    }}")
    base = 'TenantModel' if t['tenant'] else 'GlobalModel'
    body = f"<?php\n\nnamespace App\\Models;\n\nuse App\\Support\\{base};\n\n/** {t['desc']}. */\nclass {k} extends {base}\n{{\n    protected $table = '{t['name']}';\n"
    if t['log']: body += "\n    public const UPDATED_AT = null;\n"
    body += "\n    protected $casts = [\n" + ''.join(f"        '{a}' => {b},\n" for a, b in casts) + "        'created_at' => 'immutable_datetime',\n" + ("" if t['log'] else "        'updated_at' => 'immutable_datetime',\n") + "    ];\n"
    if rel: body += "\n" + "\n\n".join(rel) + "\n"
    open(os.path.join(out, k + '.php'), 'w').write(body + "}\n")
print(len(tabs), 'tables')
