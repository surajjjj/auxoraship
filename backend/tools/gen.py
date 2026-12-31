import re,json,collections
mods=[];tabs=[];cur=None
for l in open('model.txt'):
    l=l.rstrip()
    if not l or l[0]=='#': continue
    if l.startswith('M '): mods.append(l[2:]); continue
    if l.startswith('T '):
        h,d=l[2:].split(' : ',1); p=h.split()
        cur=dict(name=p[0],tenant='tenant' in p,log='log' in p,desc=d,mod=mods[-1],cols=[],uq=[],ck=[],ix=[],ex=[],fk=[]); tabs.append(cur); continue
    for part in re.split(r'\s+;\s+',l):
        m=re.match(r'(uq|uqn|uqx|ix|ixx|ck|excl|fk)\((.*)$',part)
        if m:
            k,r=m.groups()
            if k in('uqx','ixx'):
                if ' where ' in r: a,w=r.split(' where ',1); a=a.strip()[:-1]
                else: a,w=r[:-1],None
                cur['ix'].append((k=='uqx',a,w))
            elif k=='uq': cur['uq'].append((r[:-1],False))
            elif k=='uqn': cur['uq'].append((r[:-1],True))
            elif k=='ix': cur['ix'].append((False,r[:-1],None))
            elif k=='ck': cur['ck'].append(r[:-1])
            elif k=='excl':
                a,w=r.split(' where ',1); cur['ex'].append((a.strip()[:-1],w))
            else:
                a,b=r.split(') ',1); cur['fk'].append((a,b))
            continue
        toks=part.split(' '); n=toks[0]; rest=' '.join(toks[1:])
        c=dict(name=n,nn=False,ref=None,comp=False,inn=None,default=None)
        m=re.search(r' in:(\S+)$',rest)
        if m: c['inn']=m[1].split(','); rest=rest[:m.start()]
        m=re.search(r' ->(\w+)(!?)$',rest)
        if m: c['ref']=m[1]; c['comp']=bool(m[2]); rest=rest[:m.start()]
        m=re.search(r' =(\S+)$',rest)
        if m: c['default']=m[1]; rest=rest[:m.start()]
        if rest.endswith('!'): c['nn']=True; rest=rest[:-1]
        c['type']=rest; assert ' ' not in rest.strip(),(cur['name'],part)
        cur['cols'].append(c)
byn={t['name']:t for t in tabs}
for t in tabs:
    for c in t['cols']:
        if c['ref']:
            assert c['ref'] in byn,(t['name'],c); assert byn[c['ref']]['tenant']==c['comp'],(t['name'],c['name'])
o=[];w=o.append
w("""-- Auxoraship reference schema for PostgreSQL 16 or later (target: 18).
-- Generated from the planning model, 2026-12-31. Laravel migrations will follow this file module by module.
-- Money is always whole minor units (paise) in bigint. Weight is grams. Size is millimetres. Time is timestamptz (UTC).
-- Run as the owner role (auxoraship_owner). The application connects as auxoraship_app, which row-level security restricts.

create extension if not exists btree_gist;

do $$ begin
  if not exists (select from pg_roles where rolname = 'auxoraship_app') then create role auxoraship_app nologin; end if;
end $$;
""")
for mod in mods:
    w(f"\n-- ============ {mod} ============\n")
    for t in [x for x in tabs if x['mod']==mod]:
        L=["id uuid primary key default gen_random_uuid()"]
        if t['tenant']: L.append("tenant_id uuid not null references tenants (id)")
        for c in t['cols']:
            s=f"{c['name']} {c['type']}"
            if c['nn']: s+=" not null"
            if c['default'] is not None: s+=f" default {c['default']}"
            if c['inn']: s+=f" check ({c['name']} in ("+", ".join(f"'{v}'" for v in c['inn'])+"))"
            L.append(s)
        L.append("created_at timestamptz not null default now()")
        if not t['log']: L.append("updated_at timestamptz not null default now()")
        if t['tenant']: L.append("unique (tenant_id, id)")
        for a,n in t['uq']: L.append(f"unique {'nulls not distinct ' if n else ''}({a.replace(',',', ')})")
        for c in t['ck']: L.append(f"check ({c})")
        for a,wh in t['ex']: L.append(f"exclude using gist ({a}) where ({wh})")
        w(f"create table {t['name']} (\n  "+",\n  ".join(L)+"\n);")
        w(f"comment on table {t['name']} is '{t['desc']}';")
        for u,a,wh in t['ix']:
            w(f"create {'unique ' if u else ''}index on {t['name']} ({a.replace(',',', ')})"+(f" where {wh}" if wh else "")+";")
        w("")
w("\n-- ============ Foreign keys ============\n-- Links between tenant tables include tenant_id, so a row can never point at another tenant's row.\n")
for t in tabs:
    for c in t['cols']:
        if c['ref']:
            if c['comp']: w(f"alter table {t['name']} add foreign key (tenant_id, {c['name']}) references {c['ref']} (tenant_id, id);")
            else: w(f"alter table {t['name']} add foreign key ({c['name']}) references {c['ref']} (id);")
    for a,b in t['fk']: w(f"alter table {t['name']} add foreign key ({a.replace(',',', ')}) references {b.replace('(',' (').replace(',',', ')};")
# index every fk lacking a leading index
w("\n-- ============ Indexes for foreign keys ============\n")
for t in tabs:
    have=[re.sub(r'\s+(desc|asc)','',a).replace(' ','') for u,a,wh in t['ix'] if not wh]+[a for a,_ in t['uq']]
    for c in t['cols']:
        if c['ref']:
            k=('tenant_id,' if c['comp'] else '')+c['name']
            if not any((h+',').startswith(k+',') for h in have):
                w(f"create index on {t['name']} ({k.replace(',',', ')});")
logs=[t['name'] for t in tabs if t['log']]
w("""
-- ============ Append-only tables ============

create function forbid_change() returns trigger language plpgsql as $$
begin
  raise exception '% is append only; write a new row instead', tg_table_name using errcode = 'restrict_violation';
end $$;
""")
for n in logs: w(f"create trigger append_only before update or delete on {n} for each row execute function forbid_change();")
w("""
create function touch_updated_at() returns trigger language plpgsql as $$
begin new.updated_at := now(); return new; end $$;
""")
for t in tabs:
    if not t['log']: w(f"create trigger touch before update on {t['name']} for each row execute function touch_updated_at();")
w("""
-- ============ Double-entry rule: every journal has at least two lines that add up to zero ============

create function check_journal_balance() returns trigger language plpgsql as $$
declare j uuid; n integer; s numeric;
begin
  if tg_table_name = 'ledger_journals' then j := new.id; else j := new.journal_id; end if;
  select count(*), coalesce(sum(amount_minor), 0) into n, s from ledger_entries where tenant_id = new.tenant_id and journal_id = j;
  if n < 2 or s <> 0 then
    raise exception 'journal % is not balanced (lines %, sum %)', j, n, s using errcode = 'check_violation';
  end if;
  return null;
end $$;
create constraint trigger balanced after insert on ledger_journals deferrable initially deferred for each row execute function check_journal_balance();
create constraint trigger balanced after insert on ledger_entries deferrable initially deferred for each row execute function check_journal_balance();

-- ============ Tenant isolation ============
-- The app runs `select set_config('app.tenant_id', $1, true)` at the start of each transaction.
-- With no tenant set, every query on a tenant table returns no rows.

create function current_tenant() returns uuid language sql stable as $$
  select nullif(current_setting('app.tenant_id', true), '')::uuid
$$;

grant usage on schema public to auxoraship_app;
grant select, insert, update, delete on all tables in schema public to auxoraship_app;
alter table tenants enable row level security;
create policy own_tenant on tenants to auxoraship_app using (id = current_tenant()) with check (id = current_tenant());""")
for t in tabs:
    if t['tenant']: w(f"alter table {t['name']} enable row level security;\ncreate policy own_tenant on {t['name']} to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());")
w("")
for n in logs: w(f"revoke update, delete on {n} from auxoraship_app;")
ref=[t['name'] for t in tabs if not t['tenant'] and t['name'] not in('users','user_mfa_methods','tenants')]
w(f"revoke insert, update, delete on {', '.join(ref)} from auxoraship_app;")
w("revoke insert, delete on tenants from auxoraship_app;")
w("""
-- Four narrow lookups that must happen before the tenant is known. They run as the owner and return only what is listed.
create function resolve_inbound_endpoint(p_token text) returns table (tenant_id uuid, endpoint_id uuid, account_id uuid)
  language sql stable security definer set search_path = public as $$
  select e.tenant_id, e.id, e.integration_account_id from inbound_endpoints e where e.public_token = p_token and e.is_active $$;
create function resolve_api_key(p_prefix text) returns table (tenant_id uuid, api_key_id uuid, api_client_id uuid, key_hash bytea, scopes text[])
  language sql stable security definer set search_path = public as $$
  select k.tenant_id, k.id, k.api_client_id, k.key_hash, k.scopes from api_keys k
  join api_clients c on c.tenant_id = k.tenant_id and c.id = k.api_client_id
  where k.prefix = p_prefix and k.revoked_at is null and (k.expires_at is null or k.expires_at > now()) and c.status = 'active' $$;
create function tenants_for_user(p_user uuid) returns table (tenant_id uuid, tenant_name text)
  language sql stable security definer set search_path = public as $$
  select t.id, t.name from memberships m join tenants t on t.id = m.tenant_id where m.user_id = p_user and m.status = 'active' $$;
create function tenants_with_due_work() returns table (tenant_id uuid)
  language sql stable security definer set search_path = public as $$
  select o.tenant_id from outbox_events o where o.published_at is null
  union select d.tenant_id from webhook_deliveries d where d.status in ('pending','retrying') and coalesce(d.next_attempt_at, now()) <= now()
  union select i.tenant_id from inbound_events i where i.status in ('received','failed') and coalesce(i.next_attempt_at, now()) <= now()
  union select s.tenant_id from sync_cursors s where s.next_poll_at <= now() $$;
revoke execute on function resolve_inbound_endpoint(text), resolve_api_key(text), tenants_for_user(uuid), tenants_with_due_work() from public;
grant execute on function resolve_inbound_endpoint(text), resolve_api_key(text), tenants_for_user(uuid), tenants_with_due_work() to auxoraship_app;
""")
import os; os.makedirs('out',exist_ok=True)
open('out/auxoraship-schema.sql','w').write("\n".join(o))
json.dump([{k:t[k] for k in('name','tenant','log','desc','mod')} for t in tabs],open('tables.json','w'))
# ER by module via graphviz
pal=['#dbeafe','#e0e7ff','#dcfce7','#fef3c7','#fde2e2','#fce7f3','#ede9fe','#d1fae5','#e2e8f0','#ffedd5']
col={m:pal[i%10] for i,m in enumerate(mods)}
def esc(s): return s.replace('&','&amp;').replace('<','&lt;').replace('>','&gt;')
def dot(mod):
    g=[f'digraph g{{graph[rankdir=LR,nodesep=.35,ranksep=1.1,fontname="Helvetica",label="{mod}",labelloc=t,labeljust=l,fontsize=28,pad=.4];node[shape=plain,fontname="Helvetica",fontsize=11];edge[color="#64748b",arrowhead=none,arrowtail=crow,dir=both];']
    inside=[t for t in tabs if t['mod']==mod]; ext={}
    for t in inside:
        rows=''.join(f'<TR><TD ALIGN="LEFT" PORT="{c["name"]}">{"<B>" if c["ref"] else ""}{c["name"]}{"</B>" if c["ref"] else ""}</TD><TD ALIGN="LEFT"><FONT COLOR="#475569">{esc(c["type"])}{"" if c["nn"] else " ?"}</FONT></TD></TR>' for c in t['cols'])
        g.append(f'{t["name"]}[label=<<TABLE BORDER="1" COLOR="#94a3b8" CELLBORDER="0" CELLSPACING="0" CELLPADDING="3"><TR><TD COLSPAN="2" BGCOLOR="{col[mod]}" PORT="id"><B>{t["name"]}</B></TD></TR>{rows}</TABLE>>];')
        for c in t['cols']:
            if c['ref'] and c['ref'] not in('users',):
                r=byn[c['ref']]
                if r['mod']!=mod: ext[r['name']]=r
                g.append(f'{t["name"]}:{c["name"]}->{r["name"]}{":id" if r["mod"]==mod else ""};')
        for a,b in t['fk']:
            g.append(f'{t["name"]}:{a.split(",")[1]}->{b.split("(")[0]}:id;')
    for n,r in ext.items(): g.append(f'{n}[shape=box,style="filled,rounded",fillcolor="{col[r["mod"]]}",color="#94a3b8",label="{n}"];')
    return '\n'.join(g)+'}'
for i,m in enumerate(mods): open(f'er{i:02}.dot','w').write(dot(m))
print(len(tabs),'tables',sum(t['tenant'] for t in tabs),'tenant',len(logs),'append-only',len(mods),mods)
