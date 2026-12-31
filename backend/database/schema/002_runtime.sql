-- Additions the running application needs on top of the reference schema.

create table sessions (
  id text primary key,
  user_id uuid references users (id) on delete cascade,
  ip_address text,
  user_agent text,
  payload text not null,
  last_activity integer not null
);
create index on sessions (user_id);
create index on sessions (last_activity);

create table password_reset_tokens (
  email text primary key,
  token text not null,
  created_at timestamptz
);

create table failed_jobs (
  id bigint generated always as identity primary key,
  uuid text not null unique,
  connection text not null,
  queue text not null,
  payload text not null,
  exception text not null,
  failed_at timestamptz not null default now()
);

create table number_sequences (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  code text not null,
  last_value bigint not null default 0,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, code)
);
comment on table number_sequences is 'Running numbers for shipments, manifests, invoices and other documents';

create table bulk_jobs (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  type text not null,
  status text not null default 'queued' check (status in ('queued', 'running', 'completed', 'failed')),
  total integer not null default 0,
  succeeded integer not null default 0,
  failed integer not null default 0,
  results jsonb not null default '[]',
  created_by uuid references users (id),
  finished_at timestamptz,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id)
);
comment on table bulk_jobs is 'Progress of a bulk action, one result per item';

create table membership_invites (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  email text not null,
  role_code text not null,
  token_hash text not null unique,
  invited_by uuid references users (id),
  expires_at timestamptz not null,
  accepted_at timestamptz,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id)
);
comment on table membership_invites is 'Invitations to join a company; only a hash of the link is stored';
create index on membership_invites (tenant_id, email);

alter table shipments add column is_test boolean not null default false;
alter table shipments add column last_tracked_at timestamptz;
comment on column shipments.is_test is 'Booked with the built-in test courier: no parcel moves and no money is recorded';

do $$ declare t text; begin
  foreach t in array array['number_sequences', 'bulk_jobs', 'membership_invites'] loop
    execute format('create trigger touch before update on %I for each row execute function touch_updated_at()', t);
    execute format('alter table %I enable row level security', t);
    execute format('create policy own_tenant on %I to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant())', t);
  end loop;
end $$;
grant select, insert, update, delete on sessions, password_reset_tokens, failed_jobs, number_sequences, bulk_jobs, membership_invites to auxoraship_app;

-- Lookups and one write that happen before a tenant is known. They run as the owner and do only what is written here.
create function register_tenant(p_name text, p_slug text) returns uuid
  language sql volatile security definer set search_path = public as $$
  insert into tenants (name, slug) values (p_name, p_slug) returning id $$;

create function resolve_invite(p_token_hash text) returns table (tenant_id uuid, invite_id uuid, tenant_name text, email text)
  language sql stable security definer set search_path = public as $$
  select i.tenant_id, i.id, t.name, i.email from membership_invites i join tenants t on t.id = i.tenant_id
  where i.token_hash = p_token_hash and i.accepted_at is null and i.expires_at > now() $$;

create function working_tenants() returns table (tenant_id uuid)
  language sql stable security definer set search_path = public as $$
  select id from tenants where status in ('trial', 'active', 'past_due') $$;

create or replace function tenants_with_due_work() returns table (tenant_id uuid)
  language sql stable security definer set search_path = public as $$
  select o.tenant_id from outbox_events o where o.published_at is null
  union select d.tenant_id from webhook_deliveries d where d.status in ('pending','retrying','delivering') and coalesce(d.next_attempt_at, now()) <= now()
  union select i.tenant_id from inbound_events i where i.status in ('received','processing','failed') and coalesce(i.next_attempt_at, now()) <= now()
  union select r.tenant_id from automation_runs r where r.status = 'waiting' and r.resume_at <= now()
  union select s.tenant_id from sync_cursors s where s.next_poll_at <= now() $$;

create function platform_overview() returns table (tenant_id uuid, name text, slug text, status text, created_at timestamptz, members bigint, orders_30d bigint, shipments_30d bigint, failing_accounts bigint)
  language sql stable security definer set search_path = public as $$
  select t.id, t.name, t.slug, t.status, t.created_at,
    (select count(*) from memberships m where m.tenant_id = t.id and m.status = 'active'),
    (select count(*) from orders o where o.tenant_id = t.id and o.created_at > now() - interval '30 days'),
    (select count(*) from shipments s where s.tenant_id = t.id and not s.is_test and s.created_at > now() - interval '30 days'),
    (select count(*) from integration_accounts a where a.tenant_id = t.id and a.status = 'error')
  from tenants t order by t.created_at desc $$;

create function set_tenant_status(p_tenant uuid, p_status text) returns void
  language sql volatile security definer set search_path = public as $$
  update tenants set status = p_status where id = p_tenant $$;

revoke execute on function register_tenant(text, text), resolve_invite(text), working_tenants(), platform_overview(), set_tenant_status(uuid, text) from public;
grant execute on function register_tenant(text, text), resolve_invite(text), working_tenants(), platform_overview(), set_tenant_status(uuid, text) to auxoraship_app;
revoke update on tenants from auxoraship_app;
grant update (name, legal_name, gstin, pan, timezone, settings, updated_at) on tenants to auxoraship_app;

alter table notifications add column title text, add column body text, add column link text, add column recipient text;
