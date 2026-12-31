-- ============ Service accounts: SMS, WhatsApp, SFTP, e-invoice ============

alter table connectors drop constraint connectors_kind_check, add constraint connectors_kind_check check (kind in ('channel', 'aggregator', 'courier', 'file', 'custom', 'service'));
alter table integration_accounts drop constraint integration_accounts_kind_check, add constraint integration_accounts_kind_check check (kind in ('channel', 'courier', 'erp', 'service'));
alter table notifications add column data jsonb;
create index on notifications (tenant_id, provider_message_id) where provider_message_id is not null;

-- ============ Sign-in for other companies' apps (OAuth 2, authorization code with PKCE) ============

create table oauth_apps (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  name text not null,
  website text,
  environment text not null default 'live' check (environment in ('sandbox', 'live')),
  redirect_uris text[] not null,
  scopes text[] not null,
  secret_hash bytea not null,
  status text not null default 'active' check (status in ('active', 'disabled')),
  created_by uuid,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id)
);
comment on table oauth_apps is 'An app that other companies can allow to use their data';

create table oauth_grants (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  oauth_app_id uuid not null references oauth_apps (id),
  api_client_id uuid not null,
  user_id uuid not null references users (id),
  scopes text[] not null,
  code_hash bytea,
  code_challenge text,
  redirect_uri text,
  code_expires_at timestamptz,
  refresh_hash bytea,
  refresh_expires_at timestamptz,
  previous_refresh_hash bytea,
  revoked_at timestamptz,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  foreign key (tenant_id, api_client_id) references api_clients (tenant_id, id)
);
comment on table oauth_grants is 'A company that allowed an app, and the hashed codes and refresh tokens';
create index on oauth_grants (tenant_id, oauth_app_id);
create unique index on oauth_grants (code_hash) where code_hash is not null;
create unique index on oauth_grants (refresh_hash) where refresh_hash is not null;
create index on oauth_grants (previous_refresh_hash) where previous_refresh_hash is not null;

-- ============ E-invoice (IRN) ============

create table e_invoices (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  invoice_id uuid not null,
  integration_account_id uuid not null,
  status text not null default 'pending' check (status in ('pending', 'registered', 'rejected', 'unknown', 'cancelled')),
  irn text,
  ack_number text,
  ack_at timestamptz,
  signed_qr text,
  error text,
  cancelled_at timestamptz,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, invoice_id),
  foreign key (tenant_id, invoice_id) references invoices (tenant_id, id),
  foreign key (tenant_id, integration_account_id) references integration_accounts (tenant_id, id)
);
comment on table e_invoices is 'Registration of a B2B invoice on the GST invoice portal';

-- ============ Buyers with a GSTIN, and shipping abroad ============

alter table orders add column buyer_gstin text, add column customs jsonb;
alter table products add column origin_country char(2), add column customs_description text;

-- ============ Rights ============

grant select, insert, update, delete on oauth_apps, oauth_grants, e_invoices to auxoraship_app;
create trigger touch before update on oauth_apps for each row execute function touch_updated_at();
create trigger touch before update on oauth_grants for each row execute function touch_updated_at();
create trigger touch before update on e_invoices for each row execute function touch_updated_at();
alter table oauth_apps enable row level security;
create policy own_tenant on oauth_apps to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table oauth_grants enable row level security;
create policy own_tenant on oauth_grants to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table e_invoices enable row level security;
create policy own_tenant on e_invoices to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());

-- Lookups before the company is known, as for API keys. They run as the owner and return only what is listed.
create function resolve_oauth_app(p_id uuid) returns table (id uuid, name text, website text, company text, environment text, redirect_uris text[], scopes text[], secret_hash bytea)
  language sql stable security definer set search_path = public as $$
  select a.id, a.name, a.website, t.name, a.environment, a.redirect_uris, a.scopes, a.secret_hash from oauth_apps a join tenants t on t.id = a.tenant_id
  where a.id = p_id and a.status = 'active' and t.status not in ('suspended', 'closed') $$;
create function resolve_oauth_grant(p_hash bytea) returns table (tenant_id uuid, grant_id uuid)
  language sql stable security definer set search_path = public as $$
  select g.tenant_id, g.id from oauth_grants g where g.code_hash = p_hash or g.refresh_hash = p_hash or g.previous_refresh_hash = p_hash limit 1 $$;
revoke execute on function resolve_oauth_app(uuid), resolve_oauth_grant(bytea) from public;
grant execute on function resolve_oauth_app(uuid), resolve_oauth_grant(bytea) to auxoraship_app;
