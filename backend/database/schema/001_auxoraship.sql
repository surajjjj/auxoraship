-- Auxoraship reference schema for PostgreSQL 16 or later (target: 18).
-- Generated from the planning model, 2026-12-31. Laravel migrations will follow this file module by module.
-- Money is always whole minor units (paise) in bigint. Weight is grams. Size is millimetres. Time is timestamptz (UTC).
-- Run as the owner role (auxoraship_owner). The application connects as auxoraship_app, which row-level security restricts.

create extension if not exists btree_gist;

do $$ begin
  if not exists (select from pg_roles where rolname = 'auxoraship_app') then create role auxoraship_app nologin; end if;
end $$;


-- ============ Platform and access ============

create table plans (
  id uuid primary key default gen_random_uuid(),
  code text not null,
  name text not null,
  monthly_price_minor bigint not null default 0,
  currency char(3) not null default 'INR',
  limits jsonb not null default '{}',
  is_active boolean not null default true,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (code)
);
comment on table plans is 'Subscription plans that Auxoraship sells';

create table tenants (
  id uuid primary key default gen_random_uuid(),
  name text not null,
  legal_name text,
  slug text not null,
  gstin text,
  pan text,
  country char(2) not null default 'IN',
  currency char(3) not null default 'INR',
  timezone text not null default 'Asia/Kolkata',
  status text not null default 'trial' check (status in ('trial', 'active', 'past_due', 'suspended', 'closed')),
  data_region text not null default 'in',
  settings jsonb not null default '{}',
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (slug)
);
comment on table tenants is 'A seller company, the unit of isolation';

create table users (
  id uuid primary key default gen_random_uuid(),
  email text not null,
  password_hash text,
  full_name text not null,
  phone text,
  email_verified_at timestamptz,
  mfa_required boolean not null default false,
  status text not null default 'active' check (status in ('active', 'locked', 'disabled')),
  last_login_at timestamptz,
  is_platform_admin boolean not null default false,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now()
);
comment on table users is 'A person who signs in, may belong to several tenants';
create unique index on users (lower(email));

create table user_mfa_methods (
  id uuid primary key default gen_random_uuid(),
  user_id uuid not null,
  type text not null check (type in ('totp', 'passkey', 'recovery_codes')),
  secret_ciphertext bytea not null,
  label text,
  confirmed_at timestamptz,
  last_used_at timestamptz,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now()
);
comment on table user_mfa_methods is 'TOTP, passkey and recovery-code methods';
create index on user_mfa_methods (user_id);

create table permissions (
  id uuid primary key default gen_random_uuid(),
  code text not null,
  module text not null,
  description text not null,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (code)
);
comment on table permissions is 'Fixed list of permission codes';

create table memberships (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  user_id uuid not null,
  status text not null default 'invited' check (status in ('invited', 'active', 'suspended')),
  invited_by uuid,
  joined_at timestamptz,
  warehouse_scope uuid[],
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, user_id)
);
comment on table memberships is 'Links a user to a tenant';
create index on memberships (user_id);

create table roles (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  code text not null,
  name text not null,
  is_system boolean not null default false,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, code)
);
comment on table roles is 'System and custom roles';

create table role_permissions (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  role_id uuid not null,
  permission_id uuid not null,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, role_id, permission_id)
);
comment on table role_permissions is 'Permissions granted by a role';

create table membership_roles (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  membership_id uuid not null,
  role_id uuid not null,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, membership_id, role_id)
);
comment on table membership_roles is 'Roles held by a member';

create table subscriptions (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  plan_id uuid not null,
  status text not null check (status in ('trialing', 'active', 'past_due', 'cancelled')),
  period_start date not null,
  period_end date not null,
  external_ref text,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id)
);
comment on table subscriptions is 'The plan a tenant is on';
create unique index on subscriptions (tenant_id) where status in ('trialing','active','past_due');

create table api_clients (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  name text not null,
  environment text not null default 'sandbox' check (environment in ('sandbox', 'live')),
  status text not null default 'active' check (status in ('active', 'disabled')),
  allowed_ips inet[],
  rate_limit_per_minute integer not null default 120,
  created_by uuid,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id)
);
comment on table api_clients is 'A developer application of the tenant';
create index on api_clients (tenant_id, environment);

create table api_keys (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  api_client_id uuid not null,
  prefix text not null,
  key_hash bytea not null,
  scopes text[] not null default '{}',
  expires_at timestamptz,
  last_used_at timestamptz,
  revoked_at timestamptz,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (prefix)
);
comment on table api_keys is 'Hashed API keys, shown once at creation';
create index on api_keys (tenant_id, api_client_id);

create table idempotency_keys (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  api_client_id uuid,
  key text not null,
  method text not null,
  path text not null,
  request_hash bytea not null,
  response_status integer,
  response_body jsonb,
  expires_at timestamptz not null,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique nulls not distinct (tenant_id, api_client_id, key)
);
comment on table idempotency_keys is 'Stored result of each write request';
create index on idempotency_keys (expires_at);

create table api_usage_daily (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  api_client_id uuid not null,
  usage_date date not null,
  route text not null,
  request_count bigint not null default 0,
  error_count bigint not null default 0,
  p95_ms integer,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, api_client_id, usage_date, route)
);
comment on table api_usage_daily is 'Request counts for usage analytics';

create table audit_logs (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  actor_type text not null check (actor_type in ('user', 'api_client', 'system', 'automation', 'support')),
  actor_id uuid,
  action text not null,
  subject_type text not null,
  subject_id uuid,
  before_data jsonb,
  after_data jsonb,
  ip inet,
  user_agent text,
  request_id text,
  created_at timestamptz not null default now(),
  unique (tenant_id, id)
);
comment on table audit_logs is 'Who did what, append only';
create index on audit_logs (tenant_id, created_at desc);
create index on audit_logs (tenant_id, subject_type, subject_id);

create table saved_views (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  user_id uuid,
  screen text not null,
  name text not null,
  definition jsonb not null,
  is_shared boolean not null default false,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id)
);
comment on table saved_views is 'Saved filters and column layouts';
create index on saved_views (tenant_id, screen);


-- ============ Connectors ============

create table connectors (
  id uuid primary key default gen_random_uuid(),
  code text not null,
  name text not null,
  kind text not null check (kind in ('channel', 'aggregator', 'courier', 'file', 'custom')),
  status text not null default 'planned' check (status in ('planned', 'beta', 'live', 'suspended', 'retired')),
  docs_url text,
  access_note text,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (code)
);
comment on table connectors is 'Catalogue of built-in adapters';

create table connector_versions (
  id uuid primary key default gen_random_uuid(),
  connector_id uuid not null,
  version text not null,
  adapter_class text not null,
  config_schema jsonb not null default '{}',
  released_at timestamptz,
  retired_at timestamptz,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (connector_id, version)
);
comment on table connector_versions is 'Released versions of an adapter';

create table connector_capabilities (
  id uuid primary key default gen_random_uuid(),
  connector_version_id uuid not null,
  capability text not null,
  support text not null check (support in ('supported', 'partial', 'manual', 'not_available', 'unverified')),
  evidence_url text,
  verified_at date,
  notes text,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (connector_version_id, capability),
  check (support not in ('supported','partial') or evidence_url is not null)
);
comment on table connector_capabilities is 'What the provider really supports, with evidence';

create table connector_status_maps (
  id uuid primary key default gen_random_uuid(),
  connector_id uuid not null,
  provider_code text not null,
  provider_text text,
  canonical_status text not null,
  is_ndr boolean not null default false,
  ndr_reason text,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (connector_id, provider_code)
);
comment on table connector_status_maps is 'Raw provider status to Auxoraship status';

create table custom_connectors (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  name text not null,
  kind text not null check (kind in ('channel', 'courier', 'erp', 'other')),
  status text not null default 'draft' check (status in ('draft', 'active', 'disabled')),
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, name)
);
comment on table custom_connectors is 'Connectors made in the integration builder';

create table custom_connector_versions (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  custom_connector_id uuid not null,
  version integer not null,
  base_url text not null,
  auth_type text not null check (auth_type in ('none', 'api_key', 'basic', 'bearer', 'oauth2')),
  definition jsonb not null,
  published_at timestamptz,
  created_by uuid,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, custom_connector_id, version)
);
comment on table custom_connector_versions is 'Immutable definition of each version';

create table custom_connector_tests (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  custom_connector_version_id uuid not null,
  operation text not null,
  request_redacted jsonb,
  response_redacted jsonb,
  succeeded boolean not null,
  error text,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id)
);
comment on table custom_connector_tests is 'Connection and sample payload test runs';
create index on custom_connector_tests (tenant_id, custom_connector_version_id);

create table integration_accounts (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  connector_version_id uuid,
  custom_connector_version_id uuid,
  kind text not null check (kind in ('channel', 'courier', 'erp')),
  label text not null,
  external_account_id text,
  environment text not null default 'live' check (environment in ('sandbox', 'live')),
  status text not null default 'pending' check (status in ('pending', 'active', 'error', 'disabled', 'revoked')),
  last_error text,
  last_success_at timestamptz,
  settings jsonb not null default '{}',
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  check (num_nonnulls(connector_version_id,custom_connector_version_id)=1)
);
comment on table integration_accounts is 'A connected store, courier or ERP account';
create unique index on integration_accounts (tenant_id, connector_version_id, environment, external_account_id) where external_account_id is not null;
create index on integration_accounts (tenant_id, kind, status);

create table integration_credentials (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  integration_account_id uuid not null,
  credential_type text not null check (credential_type in ('api_key', 'basic', 'oauth_access', 'oauth_refresh', 'webhook_secret', 'certificate')),
  ciphertext bytea not null,
  wrapped_data_key bytea not null,
  kms_key_id text not null,
  expires_at timestamptz,
  rotated_at timestamptz,
  superseded_at timestamptz,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id)
);
comment on table integration_credentials is 'Encrypted keys and tokens';
create unique index on integration_credentials (tenant_id, integration_account_id, credential_type) where superseded_at is null;
create index on integration_credentials (expires_at);

create table sync_cursors (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  integration_account_id uuid not null,
  resource text not null,
  cursor_value text,
  last_polled_at timestamptz,
  next_poll_at timestamptz,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, integration_account_id, resource)
);
comment on table sync_cursors is 'Where polling has reached';
create index on sync_cursors (next_poll_at);

create table sync_runs (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  integration_account_id uuid not null,
  resource text not null,
  mode text not null check (mode in ('webhook', 'poll', 'backfill', 'reconcile', 'manual')),
  status text not null check (status in ('running', 'succeeded', 'partial', 'failed')),
  read_count integer not null default 0,
  changed_count integer not null default 0,
  error_count integer not null default 0,
  error text,
  finished_at timestamptz,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id)
);
comment on table sync_runs is 'Each poll, import or reconcile run';
create index on sync_runs (tenant_id, integration_account_id, created_at desc);

create table provider_requests (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  integration_account_id uuid not null,
  operation text not null,
  method text not null,
  url text not null,
  request_redacted jsonb,
  response_status integer,
  response_redacted jsonb,
  duration_ms integer,
  correlation_id text,
  created_at timestamptz not null default now(),
  unique (tenant_id, id)
);
comment on table provider_requests is 'Redacted log of calls to providers';
create index on provider_requests (tenant_id, integration_account_id, created_at desc);
create index on provider_requests (tenant_id, correlation_id);


-- ============ Orders and products ============

create table sales_channels (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  integration_account_id uuid,
  name text not null,
  type text not null check (type in ('connected', 'manual', 'api', 'file')),
  default_warehouse_id uuid,
  import_from timestamptz,
  is_active boolean not null default true,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, name)
);
comment on table sales_channels is 'A store or marketplace shown to the seller';

create table customers (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  name text,
  phone_e164 text,
  email text,
  phone_hash bytea,
  order_count integer not null default 0,
  rto_count integer not null default 0,
  is_blocked boolean not null default false,
  anonymised_at timestamptz,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id)
);
comment on table customers is 'Buyer, one row per phone per tenant';
create unique index on customers (tenant_id, phone_hash) where phone_hash is not null;

create table products (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  name text not null,
  brand text,
  category text,
  hsn_code text,
  tax_rate_bp integer,
  is_active boolean not null default true,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id)
);
comment on table products is 'Product master';
create index on products (tenant_id, name);

create table skus (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  product_id uuid not null,
  code text not null,
  barcode text,
  weight_g integer,
  length_mm integer,
  width_mm integer,
  height_mm integer,
  cost_minor bigint,
  is_active boolean not null default true,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, code)
);
comment on table skus is 'Sellable variant with weight and size';
create unique index on skus (tenant_id, barcode) where barcode is not null;

create table channel_listings (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  sales_channel_id uuid not null,
  sku_id uuid,
  external_product_id text not null,
  external_variant_id text not null default '',
  external_sku text,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, sales_channel_id, external_product_id, external_variant_id)
);
comment on table channel_listings is 'Maps a channel product to a SKU';

create table orders (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  sales_channel_id uuid not null,
  customer_id uuid,
  external_order_id text not null,
  order_number text not null,
  status text not null default 'new' check (status in ('new', 'on_hold', 'ready', 'processing', 'completed', 'cancelled')),
  fulfillment_status text not null default 'unfulfilled' check (fulfillment_status in ('unfulfilled', 'partial', 'fulfilled', 'returned')),
  payment_method text not null check (payment_method in ('prepaid', 'cod', 'partial_cod')),
  payment_status text not null default 'pending' check (payment_status in ('pending', 'paid', 'partially_paid', 'refunded')),
  currency char(3) not null,
  subtotal_minor bigint not null,
  discount_minor bigint not null default 0,
  shipping_minor bigint not null default 0,
  tax_minor bigint not null default 0,
  total_minor bigint not null,
  cod_amount_minor bigint not null default 0,
  warehouse_id uuid,
  placed_at timestamptz not null,
  source_updated_at timestamptz,
  source_version text,
  cancelled_at timestamptz,
  tags text[] not null default '{}',
  notes text,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, sales_channel_id, external_order_id),
  check (total_minor>=0 and cod_amount_minor between 0 and total_minor),
  check (payment_method<>'prepaid' or cod_amount_minor=0)
);
comment on table orders is 'The normalised order';
create index on orders (tenant_id, status, placed_at desc);
create index on orders (tenant_id, customer_id);

create table order_addresses (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  order_id uuid not null,
  type text not null check (type in ('shipping', 'billing')),
  name text not null,
  phone_e164 text,
  line1 text not null,
  line2 text,
  landmark text,
  city text,
  state text,
  postal_code text,
  country char(2) not null,
  latitude numeric(9,6),
  longitude numeric(9,6),
  quality text not null default 'unchecked' check (quality in ('unchecked', 'ok', 'warning', 'invalid')),
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, order_id, type)
);
comment on table order_addresses is 'Billing and shipping address snapshot';

create table order_items (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  order_id uuid not null,
  sku_id uuid,
  external_item_id text not null,
  name text not null,
  quantity integer not null,
  fulfilled_quantity integer not null default 0,
  cancelled_quantity integer not null default 0,
  returned_quantity integer not null default 0,
  unit_price_minor bigint not null,
  discount_minor bigint not null default 0,
  tax_minor bigint not null default 0,
  total_minor bigint not null,
  hsn_code text,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, order_id, external_item_id),
  check (quantity>0 and fulfilled_quantity>=0 and cancelled_quantity>=0 and fulfilled_quantity+cancelled_quantity<=quantity and returned_quantity between 0 and fulfilled_quantity)
);
comment on table order_items is 'Line items';

create table order_charges (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  order_id uuid not null,
  type text not null check (type in ('tax', 'discount', 'shipping', 'cod_fee', 'other')),
  code text,
  label text not null,
  rate_bp integer,
  amount_minor bigint not null,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id)
);
comment on table order_charges is 'Tax, discount and fee lines';
create index on order_charges (tenant_id, order_id);

create table order_events (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  order_id uuid not null,
  event_type text not null,
  from_status text,
  to_status text,
  source text not null,
  data jsonb,
  created_at timestamptz not null default now(),
  unique (tenant_id, id)
);
comment on table order_events is 'Status and edit history';
create index on order_events (tenant_id, order_id, created_at);

create table order_sync_events (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  order_id uuid not null,
  direction text not null check (direction in ('inbound', 'outbound')),
  operation text not null,
  status text not null check (status in ('succeeded', 'failed', 'skipped')),
  external_version text,
  error text,
  payload_ref text,
  created_at timestamptz not null default now(),
  unique (tenant_id, id)
);
comment on table order_sync_events is 'What was read from or written to the channel';
create index on order_sync_events (tenant_id, order_id, created_at desc);

create table import_jobs (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  type text not null check (type in ('orders', 'products', 'inventory', 'rate_card', 'courier_invoice', 'cod_remittance')),
  file_key text not null,
  file_sha256 bytea not null,
  status text not null default 'queued' check (status in ('queued', 'validating', 'importing', 'completed', 'failed')),
  total_rows integer,
  failed_rows integer,
  created_by uuid,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, type, file_sha256)
);
comment on table import_jobs is 'CSV, Excel and SFTP imports';

create table import_job_errors (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  import_job_id uuid not null,
  row_number integer not null,
  field text,
  message text not null,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id)
);
comment on table import_job_errors is 'Row errors from an import';
create index on import_job_errors (tenant_id, import_job_id);


-- ============ Warehouse and inventory ============

create table warehouses (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  code text not null,
  name text not null,
  contact_name text,
  phone text,
  line1 text not null,
  line2 text,
  city text not null,
  state text not null,
  postal_code text not null,
  country char(2) not null default 'IN',
  gstin text,
  timezone text not null default 'Asia/Kolkata',
  cutoff_time time,
  is_return_location boolean not null default true,
  is_active boolean not null default true,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, code)
);
comment on table warehouses is 'Ship-from and return location';

create table warehouse_provider_locations (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  warehouse_id uuid not null,
  integration_account_id uuid not null,
  provider_location_id text not null,
  status text not null default 'pending' check (status in ('pending', 'verified', 'rejected')),
  verified_at timestamptz,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, warehouse_id, integration_account_id)
);
comment on table warehouse_provider_locations is 'The same warehouse registered with a courier';

create table locations (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  warehouse_id uuid not null,
  parent_id uuid,
  code text not null,
  type text not null check (type in ('zone', 'rack', 'bin', 'staging', 'quarantine')),
  barcode text,
  is_pickable boolean not null default true,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, warehouse_id, code)
);
comment on table locations is 'Zone, rack and bin';

create table inventory_levels (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  warehouse_id uuid not null,
  location_id uuid not null,
  sku_id uuid not null,
  on_hand integer not null default 0,
  reserved integer not null default 0,
  damaged integer not null default 0,
  lock_version integer not null default 0,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, location_id, sku_id),
  check (on_hand>=0 and reserved>=0 and damaged>=0 and reserved<=on_hand)
);
comment on table inventory_levels is 'Current stock per bin and SKU';
create index on inventory_levels (tenant_id, sku_id, warehouse_id);

create table inventory_reservations (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  order_item_id uuid not null,
  inventory_level_id uuid not null,
  quantity integer not null,
  status text not null default 'held' check (status in ('held', 'picked', 'released', 'consumed')),
  expires_at timestamptz,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  check (quantity>0)
);
comment on table inventory_reservations is 'Stock held for an order line';
create index on inventory_reservations (tenant_id, order_item_id);

create table inventory_movements (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  sku_id uuid not null,
  location_id uuid not null,
  quantity integer not null,
  reason text not null check (reason in ('receipt', 'sale', 'return', 'transfer_in', 'transfer_out', 'adjustment', 'damage')),
  reference_type text,
  reference_id uuid,
  actor_id uuid,
  created_at timestamptz not null default now(),
  unique (tenant_id, id),
  check (quantity<>0)
);
comment on table inventory_movements is 'Every stock change, append only';
create index on inventory_movements (tenant_id, sku_id, created_at desc);

create table stock_transfers (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  number text not null,
  from_warehouse_id uuid not null,
  to_warehouse_id uuid not null,
  status text not null default 'draft' check (status in ('draft', 'in_transit', 'received', 'cancelled')),
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, number),
  check (from_warehouse_id<>to_warehouse_id)
);
comment on table stock_transfers is 'Stock moving between warehouses';

create table stock_transfer_items (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  stock_transfer_id uuid not null,
  sku_id uuid not null,
  quantity integer not null,
  received_quantity integer not null default 0,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, stock_transfer_id, sku_id),
  check (quantity>0)
);
comment on table stock_transfer_items is 'SKUs in a transfer';

create table vendors (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  code text not null,
  name text not null,
  gstin text,
  phone text,
  email text,
  is_active boolean not null default true,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, code)
);
comment on table vendors is 'Suppliers';

create table purchase_orders (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  number text not null,
  vendor_id uuid not null,
  warehouse_id uuid not null,
  status text not null default 'draft' check (status in ('draft', 'sent', 'partial', 'received', 'cancelled')),
  expected_on date,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, number)
);
comment on table purchase_orders is 'Orders to suppliers';

create table purchase_order_items (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  purchase_order_id uuid not null,
  sku_id uuid not null,
  quantity integer not null,
  received_quantity integer not null default 0,
  unit_cost_minor bigint not null,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, purchase_order_id, sku_id),
  check (quantity>0)
);
comment on table purchase_order_items is 'SKUs on a purchase order';

create table pick_lists (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  number text not null,
  warehouse_id uuid not null,
  status text not null default 'open' check (status in ('open', 'picking', 'picked', 'cancelled')),
  assigned_to uuid,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, number)
);
comment on table pick_lists is 'Picking work for a warehouse';

create table pick_list_items (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  pick_list_id uuid not null,
  reservation_id uuid not null,
  picked_quantity integer not null default 0,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, pick_list_id, reservation_id)
);
comment on table pick_list_items is 'Lines to pick';

create table scan_events (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  warehouse_id uuid not null,
  stage text not null check (stage in ('receive', 'pick', 'pack', 'dispatch', 'return')),
  barcode text not null,
  result text not null check (result in ('match', 'mismatch', 'unknown', 'duplicate')),
  package_id uuid,
  user_id uuid,
  created_at timestamptz not null default now(),
  unique (tenant_id, id)
);
comment on table scan_events is 'Barcode scans at pick, pack and dispatch';
create index on scan_events (tenant_id, warehouse_id, created_at desc);


-- ============ Couriers and rates ============

create table couriers (
  id uuid primary key default gen_random_uuid(),
  code text not null,
  name text not null,
  country char(2) not null default 'IN',
  website text,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (code)
);
comment on table couriers is 'The company that carries the parcel';

create table courier_services (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  integration_account_id uuid not null,
  courier_id uuid,
  provider_service_code text not null,
  name text not null,
  mode text not null check (mode in ('surface', 'air', 'express', 'hyperlocal', 'international')),
  supports_cod boolean not null default false,
  supports_reverse boolean not null default false,
  supports_multi_package boolean not null default false,
  max_weight_g integer,
  volumetric_divisor integer not null default 5000,
  is_enabled boolean not null default true,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, integration_account_id, provider_service_code),
  check (volumetric_divisor>0)
);
comment on table courier_services is 'A bookable service on one connected account';

create table postal_codes (
  id uuid primary key default gen_random_uuid(),
  country char(2) not null,
  code text not null,
  city text,
  district text,
  state text,
  is_metro boolean not null default false,
  is_remote boolean not null default false,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (country, code)
);
comment on table postal_codes is 'Pincode master';

create table serviceability_cache (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  courier_service_id uuid not null,
  origin_postal text not null,
  destination_postal text not null,
  direction text not null check (direction in ('forward', 'reverse')),
  prepaid boolean not null,
  cod boolean not null,
  eta_days integer,
  fetched_at timestamptz not null,
  expires_at timestamptz not null,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, courier_service_id, origin_postal, destination_postal, direction)
);
comment on table serviceability_cache is 'Last serviceability answer from a provider';

create table rate_cards (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  integration_account_id uuid not null,
  courier_service_id uuid not null,
  name text not null,
  currency char(3) not null,
  valid_from date not null,
  valid_to date,
  fuel_bp integer not null default 0,
  gst_bp integer not null,
  cod_fixed_minor bigint not null default 0,
  cod_bp integer not null default 0,
  status text not null default 'draft' check (status in ('draft', 'active', 'retired')),
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  check (valid_to is null or valid_to>=valid_from),
  exclude using gist (tenant_id with =, courier_service_id with =, daterange(valid_from,valid_to,'[]') with &&) where (status='active')
);
comment on table rate_cards is 'Contract prices, versioned by date';

create table rate_card_slabs (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  rate_card_id uuid not null,
  zone text not null,
  direction text not null check (direction in ('forward', 'reverse', 'rto')),
  base_weight_g integer not null,
  base_price_minor bigint not null,
  step_weight_g integer not null,
  step_price_minor bigint not null,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, rate_card_id, zone, direction, base_weight_g),
  check (base_weight_g>0 and step_weight_g>0)
);
comment on table rate_card_slabs is 'Price by zone, direction and weight';

create table rate_card_surcharges (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  rate_card_id uuid not null,
  code text not null,
  calculation text not null check (calculation in ('fixed', 'percent', 'per_kg')),
  value integer not null,
  condition jsonb not null default '{}',
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, rate_card_id, code)
);
comment on table rate_card_surcharges is 'Remote area, handling and other extras';

create table rate_requests (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  order_id uuid,
  origin_postal text not null,
  destination_postal text not null,
  destination_country char(2) not null default 'IN',
  actual_weight_g integer not null,
  volumetric_weight_g integer not null,
  payment_method text not null check (payment_method in ('prepaid', 'cod')),
  cod_amount_minor bigint not null default 0,
  declared_value_minor bigint not null,
  direction text not null default 'forward' check (direction in ('forward', 'reverse')),
  requested_by text not null,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  check (actual_weight_g>0)
);
comment on table rate_requests is 'One comparison';
create index on rate_requests (tenant_id, order_id);

create table rate_quotes (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  rate_request_id uuid not null,
  courier_service_id uuid not null,
  source text not null check (source in ('provider_api', 'rate_card')),
  status text not null check (status in ('quoted', 'not_serviceable', 'error')),
  chargeable_weight_g integer,
  freight_minor bigint,
  cod_fee_minor bigint,
  surcharge_minor bigint,
  tax_minor bigint,
  total_minor bigint,
  currency char(3),
  eta_days integer,
  score numeric(6,3),
  score_detail jsonb,
  provider_quote_ref text,
  expires_at timestamptz,
  error text,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, rate_request_id, courier_service_id, source),
  check (status<>'quoted' or (total_minor is not null and currency is not null))
);
comment on table rate_quotes is 'One price from one service';

create table allocation_rules (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  name text not null,
  priority integer not null,
  conditions jsonb not null,
  strategy text not null check (strategy in ('cheapest', 'fastest', 'best_performing', 'recommended', 'fixed')),
  courier_service_ids uuid[] not null default '{}',
  max_price_minor bigint,
  is_active boolean not null default true,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id)
);
comment on table allocation_rules is 'Courier choice rules';
create unique index on allocation_rules (tenant_id, priority) where is_active;

create table allocation_decisions (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  rate_request_id uuid not null,
  selected_quote_id uuid,
  rule_id uuid,
  is_manual_override boolean not null default false,
  override_reason text,
  decided_by uuid,
  explanation jsonb not null,
  created_at timestamptz not null default now(),
  unique (tenant_id, id),
  check (not is_manual_override or override_reason is not null)
);
comment on table allocation_decisions is 'Why a courier was chosen';
create index on allocation_decisions (tenant_id, rate_request_id);

create table courier_performance_daily (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  courier_service_id uuid not null,
  stat_date date not null,
  destination_zone text not null,
  shipped integer not null default 0,
  delivered integer not null default 0,
  rto integer not null default 0,
  ndr integer not null default 0,
  delayed integer not null default 0,
  total_transit_hours bigint not null default 0,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, courier_service_id, stat_date, destination_zone)
);
comment on table courier_performance_daily is 'Delivery, RTO and delay facts per lane';


-- ============ Shipments ============

create table shipments (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  order_id uuid not null,
  warehouse_id uuid not null,
  courier_service_id uuid,
  rate_quote_id uuid,
  number text not null,
  direction text not null default 'forward' check (direction in ('forward', 'reverse', 'exchange')),
  status text not null default 'draft' check (status in ('draft', 'booking', 'booking_unknown', 'booked', 'booking_failed', 'pickup_scheduled', 'picked_up', 'in_transit', 'out_for_delivery', 'ndr', 'delivered', 'rto_initiated', 'rto_in_transit', 'rto_delivered', 'cancel_requested', 'cancelled', 'lost', 'damaged')),
  payment_method text not null check (payment_method in ('prepaid', 'cod')),
  cod_amount_minor bigint not null default 0,
  declared_value_minor bigint not null,
  currency char(3) not null,
  provider_shipment_id text,
  provider_confirmed_at timestamptz,
  chargeable_weight_g integer,
  promised_delivery_on date,
  picked_up_at timestamptz,
  delivered_at timestamptz,
  eway_bill_number text,
  customs jsonb,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, number),
  check (payment_method<>'prepaid' or cod_amount_minor=0),
  check (status in ('draft','booking','booking_unknown','booking_failed','cancelled') or (provider_confirmed_at is not null and courier_service_id is not null))
);
comment on table shipments is 'One consignment with one courier service';
create index on shipments (tenant_id, status, created_at desc);
create index on shipments (tenant_id, order_id);

create table shipment_items (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  shipment_id uuid not null,
  order_item_id uuid not null,
  package_id uuid,
  quantity integer not null,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique nulls not distinct (tenant_id, shipment_id, order_item_id, package_id),
  check (quantity>0)
);
comment on table shipment_items is 'Order lines inside a shipment';

create table packages (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  shipment_id uuid not null,
  sequence integer not null,
  weight_g integer not null,
  length_mm integer not null,
  width_mm integer not null,
  height_mm integer not null,
  barcode text,
  packed_at timestamptz,
  packed_by uuid,
  dispatched_at timestamptz,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, shipment_id, sequence),
  check (weight_g>0 and length_mm>0 and width_mm>0 and height_mm>0)
);
comment on table packages is 'A physical box';

create table booking_attempts (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  shipment_id uuid not null,
  attempt integer not null,
  idempotency_key text not null,
  status text not null check (status in ('sent', 'confirmed', 'rejected', 'unknown', 'resolved_not_booked')),
  provider_reference text,
  provider_request_id uuid,
  error_code text,
  error_message text,
  resolved_at timestamptz,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, shipment_id, attempt),
  unique (tenant_id, idempotency_key)
);
comment on table booking_attempts is 'Each call that tried to book';
create unique index on booking_attempts (tenant_id, shipment_id) where status in ('sent','confirmed','unknown');

create table awbs (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  shipment_id uuid,
  package_id uuid,
  integration_account_id uuid not null,
  awb_number text not null,
  is_primary boolean not null default true,
  source text not null check (source in ('booking_response', 'provider_pool')),
  status text not null default 'assigned' check (status in ('available', 'assigned', 'cancelled')),
  provider_request_id uuid not null,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, integration_account_id, awb_number)
);
comment on table awbs is 'Tracking numbers, given by the provider only';
create index on awbs (tenant_id, shipment_id);
create index on awbs (awb_number);

create table documents (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  type text not null check (type in ('label', 'invoice', 'manifest', 'pod', 'customs', 'other')),
  shipment_id uuid,
  storage_key text not null,
  mime_type text not null,
  sha256 bytea not null,
  source text not null check (source in ('provider', 'auxoraship')),
  format text,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id)
);
comment on table documents is 'Labels, invoices, manifests and proof files';
create index on documents (tenant_id, shipment_id, type);

create table pickups (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  warehouse_id uuid not null,
  integration_account_id uuid not null,
  pickup_date date not null,
  slot_start time,
  slot_end time,
  status text not null default 'requested' check (status in ('requested', 'confirmed', 'failed', 'completed', 'missed', 'cancelled')),
  provider_pickup_id text,
  expected_packages integer not null,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id)
);
comment on table pickups is 'Pickup request to a courier';
create index on pickups (tenant_id, pickup_date, status);

create table pickup_shipments (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  pickup_id uuid not null,
  shipment_id uuid not null,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, pickup_id, shipment_id)
);
comment on table pickup_shipments is 'Shipments in a pickup';

create table manifests (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  number text not null,
  warehouse_id uuid not null,
  integration_account_id uuid not null,
  document_id uuid,
  status text not null default 'open' check (status in ('open', 'closed', 'handed_over')),
  closed_at timestamptz,
  handed_over_at timestamptz,
  receiver_name text,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, number)
);
comment on table manifests is 'Handover list given to the rider';

create table manifest_shipments (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  manifest_id uuid not null,
  shipment_id uuid not null,
  scanned_at timestamptz,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, manifest_id, shipment_id)
);
comment on table manifest_shipments is 'Shipments on a manifest';

create table shipment_exceptions (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  shipment_id uuid not null,
  type text not null check (type in ('booking_unknown', 'pickup_delayed', 'stuck_in_transit', 'lost', 'damaged', 'address', 'weight', 'other')),
  status text not null default 'open' check (status in ('open', 'assigned', 'resolved')),
  assigned_to uuid,
  detail text,
  resolved_at timestamptz,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id)
);
comment on table shipment_exceptions is 'Problems that need a person';
create index on shipment_exceptions (tenant_id, status, type);

create table tracking_events (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  shipment_id uuid not null,
  awb_id uuid,
  source text not null check (source in ('webhook', 'poll', 'manual')),
  provider_event_id text,
  dedupe_hash bytea not null,
  provider_status text not null,
  canonical_status text not null,
  location text,
  remarks text,
  occurred_at timestamptz not null,
  inbound_event_id uuid,
  created_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, shipment_id, dedupe_hash)
);
comment on table tracking_events is 'Normalised scans, append only';
create index on tracking_events (tenant_id, shipment_id, occurred_at desc);


-- ============ NDR, RTO and returns ============

create table ndr_cases (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  shipment_id uuid not null,
  case_number text not null,
  reason text not null check (reason in ('customer_unavailable', 'refused', 'address_issue', 'phone_unreachable', 'cod_not_ready', 'reschedule', 'out_of_area', 'other')),
  provider_reason text,
  attempt_count integer not null default 1,
  status text not null default 'open' check (status in ('open', 'awaiting_customer', 'action_sent', 'resolved', 'converted_to_rto')),
  respond_by timestamptz,
  assigned_to uuid,
  resolved_at timestamptz,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, case_number)
);
comment on table ndr_cases is 'A failed delivery that needs action';
create unique index on ndr_cases (tenant_id, shipment_id) where status not in ('resolved','converted_to_rto');
create index on ndr_cases (tenant_id, status, respond_by);

create table ndr_actions (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  ndr_case_id uuid not null,
  action text not null check (action in ('reattempt', 'reschedule', 'update_address', 'update_phone', 'return_to_origin', 'contact_customer')),
  payload jsonb not null default '{}',
  requested_by text not null check (requested_by in ('seller', 'customer', 'automation')),
  status text not null default 'queued' check (status in ('queued', 'sent', 'accepted', 'rejected', 'unsupported')),
  provider_response jsonb,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id)
);
comment on table ndr_actions is 'Reattempt, address change or RTO request';
create index on ndr_actions (tenant_id, ndr_case_id);

create table rto_records (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  shipment_id uuid not null,
  ndr_case_id uuid,
  reason text,
  initiated_at timestamptz not null,
  delivered_at timestamptz,
  rto_charge_minor bigint,
  stock_result text check (stock_result in ('restocked', 'damaged', 'missing')),
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, shipment_id)
);
comment on table rto_records is 'Return to origin journey';

create table returns (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  order_id uuid not null,
  reverse_shipment_id uuid,
  exchange_order_id uuid,
  number text not null,
  type text not null check (type in ('return', 'exchange')),
  status text not null default 'requested' check (status in ('requested', 'approved', 'rejected', 'pickup_booked', 'in_transit', 'received', 'inspected', 'closed')),
  refund_status text not null default 'none' check (refund_status in ('none', 'pending', 'processed', 'failed')),
  requested_by text not null check (requested_by in ('customer', 'seller', 'channel')),
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, number)
);
comment on table returns is 'Customer return or exchange';
create index on returns (tenant_id, status);

create table return_items (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  return_id uuid not null,
  order_item_id uuid not null,
  quantity integer not null,
  reason_code text not null,
  reason_text text,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, return_id, order_item_id),
  check (quantity>0)
);
comment on table return_items is 'Items being returned, with reason';

create table return_inspections (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  return_item_id uuid not null,
  result text not null check (result in ('pass', 'fail', 'partial')),
  disposition text not null check (disposition in ('restock', 'repair', 'scrap', 'send_back')),
  quantity integer not null,
  photos text[] not null default '{}',
  notes text,
  inspected_by uuid,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  check (quantity>0)
);
comment on table return_inspections is 'Quality check at the warehouse';
create index on return_inspections (tenant_id, return_item_id);


-- ============ Finance ============

create table ledger_accounts (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  code text not null,
  name text not null,
  type text not null check (type in ('asset', 'liability', 'income', 'expense', 'equity')),
  currency char(3) not null,
  integration_account_id uuid,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, code, currency),
  unique (tenant_id, id, currency)
);
comment on table ledger_accounts is 'Chart of accounts';

create table ledger_journals (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  posting_key text not null,
  type text not null check (type in ('freight_estimate', 'freight_billed', 'cod_expected', 'cod_received', 'wallet_topup', 'wallet_debit', 'refund', 'adjustment', 'reversal', 'tax')),
  currency char(3) not null,
  occurred_at timestamptz not null,
  source_type text not null,
  source_id uuid,
  reverses_journal_id uuid,
  memo text,
  created_by uuid,
  created_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, posting_key),
  unique (tenant_id, id, currency),
  check ((type='reversal')=(reverses_journal_id is not null))
);
comment on table ledger_journals is 'A balanced money event, append only';
create unique index on ledger_journals (tenant_id, reverses_journal_id) where reverses_journal_id is not null;

create table ledger_entries (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  journal_id uuid not null,
  account_id uuid not null,
  currency char(3) not null,
  amount_minor bigint not null,
  created_at timestamptz not null default now(),
  unique (tenant_id, id),
  check (amount_minor<>0)
);
comment on table ledger_entries is 'Debit and credit lines, append only';
create index on ledger_entries (tenant_id, journal_id);
create index on ledger_entries (tenant_id, account_id, created_at);

create table wallets (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  integration_account_id uuid not null,
  ledger_account_id uuid not null,
  provider_balance_minor bigint,
  provider_balance_at timestamptz,
  low_balance_minor bigint,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, integration_account_id)
);
comment on table wallets is 'Balance held with a provider';

create table wallet_transactions (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  wallet_id uuid not null,
  provider_transaction_id text not null,
  type text not null check (type in ('recharge', 'debit', 'credit', 'reversal')),
  amount_minor bigint not null,
  balance_after_minor bigint,
  awb_number text,
  occurred_at timestamptz not null,
  journal_id uuid,
  created_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, wallet_id, provider_transaction_id)
);
comment on table wallet_transactions is 'Lines as the provider reports them';

create table shipment_charges (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  shipment_id uuid not null,
  stage text not null check (stage in ('quoted', 'booked', 'billed')),
  type text not null check (type in ('freight', 'rto_freight', 'reverse_freight', 'cod_fee', 'fuel', 'remote_area', 'handling', 'weight_adjustment', 'tax', 'other')),
  amount_minor bigint not null,
  currency char(3) not null,
  courier_invoice_line_id uuid,
  journal_id uuid,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id)
);
comment on table shipment_charges is 'Quoted and billed cost of a shipment';
create index on shipment_charges (tenant_id, shipment_id, stage);

create table courier_invoices (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  integration_account_id uuid not null,
  invoice_number text not null,
  period_start date not null,
  period_end date not null,
  currency char(3) not null,
  subtotal_minor bigint not null,
  tax_minor bigint not null,
  total_minor bigint not null,
  due_on date,
  status text not null default 'imported' check (status in ('imported', 'matching', 'matched', 'disputed', 'approved', 'paid')),
  document_id uuid,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, integration_account_id, invoice_number),
  check (period_end>=period_start)
);
comment on table courier_invoices is 'Bill from a courier';

create table courier_invoice_lines (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  courier_invoice_id uuid not null,
  line_number integer not null,
  awb_number text not null,
  shipment_id uuid,
  charge_type text not null,
  billed_weight_g integer,
  zone text,
  amount_minor bigint not null,
  tax_minor bigint not null default 0,
  match_status text not null default 'unmatched' check (match_status in ('unmatched', 'matched', 'mismatch', 'duplicate', 'disputed', 'accepted')),
  expected_minor bigint,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, courier_invoice_id, line_number)
);
comment on table courier_invoice_lines is 'One billed charge';
create index on courier_invoice_lines (tenant_id, awb_number);
create index on courier_invoice_lines (tenant_id, match_status);

create table weight_discrepancies (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  shipment_id uuid not null,
  courier_invoice_line_id uuid,
  declared_weight_g integer not null,
  charged_weight_g integer not null,
  difference_minor bigint not null,
  status text not null default 'open' check (status in ('open', 'accepted', 'disputed', 'won', 'lost')),
  dispute_by timestamptz,
  evidence_keys text[] not null default '{}',
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id)
);
comment on table weight_discrepancies is 'Declared weight against billed weight';
create index on weight_discrepancies (tenant_id, status, dispute_by);

create table billing_disputes (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  courier_invoice_id uuid,
  weight_discrepancy_id uuid,
  cod_remittance_id uuid,
  number text not null,
  claimed_minor bigint not null,
  settled_minor bigint,
  status text not null default 'open' check (status in ('open', 'submitted', 'accepted', 'partly_accepted', 'rejected', 'closed')),
  provider_ticket text,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, number),
  check (num_nonnulls(courier_invoice_id,weight_discrepancy_id,cod_remittance_id)=1)
);
comment on table billing_disputes is 'A dispute raised with a courier';

create table cod_remittances (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  integration_account_id uuid not null,
  provider_reference text not null,
  bank_utr text,
  remitted_on date not null,
  gross_minor bigint not null,
  deductions_minor bigint not null default 0,
  net_minor bigint not null,
  currency char(3) not null,
  status text not null default 'imported' check (status in ('imported', 'matched', 'partly_matched', 'disputed', 'closed')),
  journal_id uuid,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, integration_account_id, provider_reference),
  check (net_minor=gross_minor-deductions_minor)
);
comment on table cod_remittances is 'COD money paid by a courier';

create table cod_remittance_lines (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  cod_remittance_id uuid not null,
  awb_number text not null,
  shipment_id uuid,
  expected_minor bigint,
  remitted_minor bigint not null,
  match_status text not null default 'unmatched' check (match_status in ('unmatched', 'matched', 'short', 'excess', 'duplicate')),
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, cod_remittance_id, awb_number)
);
comment on table cod_remittance_lines is 'COD paid for each AWB';
create index on cod_remittance_lines (tenant_id, shipment_id);

create table invoices (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  number text not null,
  financial_year text not null,
  type text not null check (type in ('tax_invoice', 'credit_note', 'platform_invoice')),
  order_id uuid,
  issued_on date not null,
  place_of_supply text,
  currency char(3) not null,
  taxable_minor bigint not null,
  cgst_minor bigint not null default 0,
  sgst_minor bigint not null default 0,
  igst_minor bigint not null default 0,
  total_minor bigint not null,
  status text not null default 'draft' check (status in ('draft', 'issued', 'cancelled')),
  document_id uuid,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, type, financial_year, number),
  check (total_minor=taxable_minor+cgst_minor+sgst_minor+igst_minor),
  check (igst_minor=0 or (cgst_minor=0 and sgst_minor=0))
);
comment on table invoices is 'GST invoice to a buyer or from Auxoraship';

create table invoice_lines (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  invoice_id uuid not null,
  line_number integer not null,
  description text not null,
  hsn_sac text,
  quantity integer not null,
  taxable_minor bigint not null,
  gst_bp integer not null,
  tax_minor bigint not null,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, invoice_id, line_number)
);
comment on table invoice_lines is 'Lines of a GST invoice';

create table refunds (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  order_id uuid not null,
  return_id uuid,
  amount_minor bigint not null,
  currency char(3) not null,
  method text not null,
  status text not null default 'pending' check (status in ('pending', 'processed', 'failed')),
  external_reference text,
  journal_id uuid,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  check (amount_minor>0)
);
comment on table refunds is 'Money owed back to a buyer';
create index on refunds (tenant_id, order_id);

create table reconciliation_runs (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  type text not null check (type in ('cod', 'freight', 'wallet', 'orders', 'tracking')),
  integration_account_id uuid,
  period_start date not null,
  period_end date not null,
  status text not null check (status in ('running', 'completed', 'failed')),
  matched_count integer not null default 0,
  mismatch_count integer not null default 0,
  difference_minor bigint not null default 0,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id)
);
comment on table reconciliation_runs is 'A COD, freight, wallet or order check';
create index on reconciliation_runs (tenant_id, type, created_at desc);

create table reconciliation_items (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  reconciliation_run_id uuid not null,
  subject_type text not null,
  subject_id uuid,
  expected_minor bigint,
  actual_minor bigint,
  status text not null default 'open' check (status in ('open', 'explained', 'adjusted', 'disputed')),
  note text,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id)
);
comment on table reconciliation_items is 'Each mismatch found';
create index on reconciliation_items (tenant_id, reconciliation_run_id, status);


-- ============ Webhooks and events ============

create table inbound_endpoints (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  integration_account_id uuid not null,
  public_token text not null,
  verification text not null check (verification in ('hmac_sha256', 'shared_header', 'jwt', 'ip_allowlist', 'basic')),
  is_active boolean not null default true,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (public_token)
);
comment on table inbound_endpoints is 'Unique incoming URL for each account';

create table inbound_events (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  inbound_endpoint_id uuid not null,
  provider_event_id text,
  dedupe_key text not null,
  topic text not null,
  headers_redacted jsonb not null,
  body bytea not null,
  signature_valid boolean not null,
  status text not null default 'received' check (status in ('received', 'processing', 'processed', 'ignored', 'failed', 'dead')),
  attempts integer not null default 0,
  next_attempt_at timestamptz,
  last_error text,
  processed_at timestamptz,
  replay_of_id uuid,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id)
);
comment on table inbound_events is 'Raw webhook, saved before processing';
create unique index on inbound_events (tenant_id, inbound_endpoint_id, dedupe_key) where replay_of_id is null;
create index on inbound_events (status, next_attempt_at);

create table outbox_events (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  event_type text not null,
  event_version integer not null default 1,
  aggregate_type text not null,
  aggregate_id uuid not null,
  sequence bigint not null,
  payload jsonb not null,
  occurred_at timestamptz not null,
  published_at timestamptz,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, aggregate_type, aggregate_id, sequence)
);
comment on table outbox_events is 'Domain events saved with the change that made them';
create index on outbox_events (created_at, id) where published_at is null;

create table webhook_subscriptions (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  api_client_id uuid,
  url text not null,
  topics text[] not null,
  status text not null default 'active' check (status in ('active', 'paused', 'disabled')),
  secret_ciphertext bytea not null,
  previous_secret_ciphertext bytea,
  previous_secret_expires_at timestamptz,
  consecutive_failures integer not null default 0,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  check (url like 'https://%')
);
comment on table webhook_subscriptions is 'A customer URL and its topics';
create index on webhook_subscriptions (tenant_id, status);

create table webhook_deliveries (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  webhook_subscription_id uuid not null,
  outbox_event_id uuid not null,
  status text not null default 'pending' check (status in ('pending', 'delivering', 'delivered', 'retrying', 'dead')),
  attempts integer not null default 0,
  next_attempt_at timestamptz,
  delivered_at timestamptz,
  replay_of_id uuid,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id)
);
comment on table webhook_deliveries is 'One event for one subscription';
create unique index on webhook_deliveries (tenant_id, webhook_subscription_id, outbox_event_id) where replay_of_id is null;
create index on webhook_deliveries (status, next_attempt_at);

create table webhook_attempts (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  webhook_delivery_id uuid not null,
  attempt integer not null,
  response_status integer,
  response_excerpt text,
  duration_ms integer,
  error text,
  created_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, webhook_delivery_id, attempt)
);
comment on table webhook_attempts is 'Each HTTP try, with its answer';


-- ============ Automation, messages and AI ============

create table automation_rules (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  name text not null,
  trigger_event text not null,
  priority integer not null default 100,
  status text not null default 'draft' check (status in ('draft', 'active', 'paused')),
  current_version integer not null default 1,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id)
);
comment on table automation_rules is 'A rule and its current version';
create index on automation_rules (tenant_id, trigger_event, status, priority);

create table automation_rule_versions (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  automation_rule_id uuid not null,
  version integer not null,
  definition jsonb not null,
  created_by uuid,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, automation_rule_id, version)
);
comment on table automation_rule_versions is 'Immutable copy of the rule graph';

create table automation_runs (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  automation_rule_version_id uuid not null,
  trigger_event_id uuid,
  status text not null check (status in ('running', 'waiting', 'succeeded', 'skipped', 'failed')),
  resume_at timestamptz,
  error text,
  finished_at timestamptz,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique nulls not distinct (tenant_id, automation_rule_version_id, trigger_event_id)
);
comment on table automation_runs is 'One execution';
create index on automation_runs (status, resume_at);

create table automation_run_steps (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  automation_run_id uuid not null,
  step_key text not null,
  type text not null check (type in ('condition', 'delay', 'action')),
  status text not null check (status in ('succeeded', 'failed', 'skipped', 'retrying')),
  attempts integer not null default 1,
  input jsonb,
  output jsonb,
  error text,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, automation_run_id, step_key)
);
comment on table automation_run_steps is 'Each condition, delay or action';

create table notification_templates (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  code text not null,
  channel text not null check (channel in ('email', 'sms', 'whatsapp', 'in_app')),
  language text not null default 'en',
  subject text,
  body text not null,
  provider_template_id text,
  status text not null default 'draft' check (status in ('draft', 'approved', 'rejected')),
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, code, channel, language)
);
comment on table notification_templates is 'Message templates by channel and language';

create table notifications (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  template_id uuid,
  customer_id uuid,
  user_id uuid,
  shipment_id uuid,
  channel text not null check (channel in ('email', 'sms', 'whatsapp', 'in_app')),
  purpose text not null check (purpose in ('transactional', 'service', 'marketing')),
  status text not null default 'queued' check (status in ('queued', 'sent', 'delivered', 'read', 'failed', 'suppressed')),
  provider_message_id text,
  error text,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id)
);
comment on table notifications is 'Messages sent to buyers and users';
create index on notifications (tenant_id, status, created_at);
create index on notifications (tenant_id, shipment_id);

create table ai_predictions (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  type text not null check (type in ('courier_recommendation', 'rto_risk', 'delay', 'cod_fraud', 'address_anomaly', 'cost_anomaly')),
  subject_type text not null,
  subject_id uuid not null,
  model_version text not null,
  score numeric(5,4),
  label text,
  reasons jsonb not null,
  feature_snapshot jsonb,
  created_at timestamptz not null default now(),
  unique (tenant_id, id),
  check (score is null or score between 0 and 1)
);
comment on table ai_predictions is 'Score, model version and reasons';
create index on ai_predictions (tenant_id, type, subject_id, created_at desc);

create table ai_actions (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  ai_prediction_id uuid not null,
  action text not null,
  status text not null default 'suggested' check (status in ('suggested', 'approved', 'rejected', 'executed')),
  authorised_by_user uuid,
  authorised_by_rule uuid,
  decided_at timestamptz,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  check (status not in ('approved','executed') or num_nonnulls(authorised_by_user,authorised_by_rule)>=1)
);
comment on table ai_actions is 'Suggested action and who allowed it';

create table report_exports (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  type text not null,
  filters jsonb not null,
  status text not null default 'queued' check (status in ('queued', 'running', 'ready', 'failed', 'expired')),
  file_key text,
  expires_at timestamptz,
  requested_by uuid,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id)
);
comment on table report_exports is 'CSV and report files';
create index on report_exports (tenant_id, created_at desc);

create table data_requests (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  customer_id uuid,
  type text not null check (type in ('access', 'correction', 'erasure')),
  status text not null default 'open' check (status in ('open', 'verified', 'completed', 'rejected')),
  due_on date not null,
  completed_at timestamptz,
  note text,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id)
);
comment on table data_requests is 'Privacy access and erasure requests';
create index on data_requests (tenant_id, status, due_on);


-- ============ Foreign keys ============
-- Links between tenant tables include tenant_id, so a row can never point at another tenant's row.

alter table user_mfa_methods add foreign key (user_id) references users (id);
alter table memberships add foreign key (user_id) references users (id);
alter table memberships add foreign key (invited_by) references users (id);
alter table role_permissions add foreign key (tenant_id, role_id) references roles (tenant_id, id);
alter table role_permissions add foreign key (permission_id) references permissions (id);
alter table membership_roles add foreign key (tenant_id, membership_id) references memberships (tenant_id, id);
alter table membership_roles add foreign key (tenant_id, role_id) references roles (tenant_id, id);
alter table subscriptions add foreign key (plan_id) references plans (id);
alter table api_clients add foreign key (created_by) references users (id);
alter table api_keys add foreign key (tenant_id, api_client_id) references api_clients (tenant_id, id);
alter table idempotency_keys add foreign key (tenant_id, api_client_id) references api_clients (tenant_id, id);
alter table api_usage_daily add foreign key (tenant_id, api_client_id) references api_clients (tenant_id, id);
alter table saved_views add foreign key (user_id) references users (id);
alter table connector_versions add foreign key (connector_id) references connectors (id);
alter table connector_capabilities add foreign key (connector_version_id) references connector_versions (id);
alter table connector_status_maps add foreign key (connector_id) references connectors (id);
alter table custom_connector_versions add foreign key (tenant_id, custom_connector_id) references custom_connectors (tenant_id, id);
alter table custom_connector_versions add foreign key (created_by) references users (id);
alter table custom_connector_tests add foreign key (tenant_id, custom_connector_version_id) references custom_connector_versions (tenant_id, id);
alter table integration_accounts add foreign key (connector_version_id) references connector_versions (id);
alter table integration_accounts add foreign key (tenant_id, custom_connector_version_id) references custom_connector_versions (tenant_id, id);
alter table integration_credentials add foreign key (tenant_id, integration_account_id) references integration_accounts (tenant_id, id);
alter table sync_cursors add foreign key (tenant_id, integration_account_id) references integration_accounts (tenant_id, id);
alter table sync_runs add foreign key (tenant_id, integration_account_id) references integration_accounts (tenant_id, id);
alter table provider_requests add foreign key (tenant_id, integration_account_id) references integration_accounts (tenant_id, id);
alter table sales_channels add foreign key (tenant_id, integration_account_id) references integration_accounts (tenant_id, id);
alter table sales_channels add foreign key (tenant_id, default_warehouse_id) references warehouses (tenant_id, id);
alter table skus add foreign key (tenant_id, product_id) references products (tenant_id, id);
alter table channel_listings add foreign key (tenant_id, sales_channel_id) references sales_channels (tenant_id, id);
alter table channel_listings add foreign key (tenant_id, sku_id) references skus (tenant_id, id);
alter table orders add foreign key (tenant_id, sales_channel_id) references sales_channels (tenant_id, id);
alter table orders add foreign key (tenant_id, customer_id) references customers (tenant_id, id);
alter table orders add foreign key (tenant_id, warehouse_id) references warehouses (tenant_id, id);
alter table order_addresses add foreign key (tenant_id, order_id) references orders (tenant_id, id);
alter table order_items add foreign key (tenant_id, order_id) references orders (tenant_id, id);
alter table order_items add foreign key (tenant_id, sku_id) references skus (tenant_id, id);
alter table order_charges add foreign key (tenant_id, order_id) references orders (tenant_id, id);
alter table order_events add foreign key (tenant_id, order_id) references orders (tenant_id, id);
alter table order_sync_events add foreign key (tenant_id, order_id) references orders (tenant_id, id);
alter table import_jobs add foreign key (created_by) references users (id);
alter table import_job_errors add foreign key (tenant_id, import_job_id) references import_jobs (tenant_id, id);
alter table warehouse_provider_locations add foreign key (tenant_id, warehouse_id) references warehouses (tenant_id, id);
alter table warehouse_provider_locations add foreign key (tenant_id, integration_account_id) references integration_accounts (tenant_id, id);
alter table locations add foreign key (tenant_id, warehouse_id) references warehouses (tenant_id, id);
alter table locations add foreign key (tenant_id, parent_id) references locations (tenant_id, id);
alter table inventory_levels add foreign key (tenant_id, warehouse_id) references warehouses (tenant_id, id);
alter table inventory_levels add foreign key (tenant_id, location_id) references locations (tenant_id, id);
alter table inventory_levels add foreign key (tenant_id, sku_id) references skus (tenant_id, id);
alter table inventory_reservations add foreign key (tenant_id, order_item_id) references order_items (tenant_id, id);
alter table inventory_reservations add foreign key (tenant_id, inventory_level_id) references inventory_levels (tenant_id, id);
alter table inventory_movements add foreign key (tenant_id, sku_id) references skus (tenant_id, id);
alter table inventory_movements add foreign key (tenant_id, location_id) references locations (tenant_id, id);
alter table stock_transfers add foreign key (tenant_id, from_warehouse_id) references warehouses (tenant_id, id);
alter table stock_transfers add foreign key (tenant_id, to_warehouse_id) references warehouses (tenant_id, id);
alter table stock_transfer_items add foreign key (tenant_id, stock_transfer_id) references stock_transfers (tenant_id, id);
alter table stock_transfer_items add foreign key (tenant_id, sku_id) references skus (tenant_id, id);
alter table purchase_orders add foreign key (tenant_id, vendor_id) references vendors (tenant_id, id);
alter table purchase_orders add foreign key (tenant_id, warehouse_id) references warehouses (tenant_id, id);
alter table purchase_order_items add foreign key (tenant_id, purchase_order_id) references purchase_orders (tenant_id, id);
alter table purchase_order_items add foreign key (tenant_id, sku_id) references skus (tenant_id, id);
alter table pick_lists add foreign key (tenant_id, warehouse_id) references warehouses (tenant_id, id);
alter table pick_lists add foreign key (assigned_to) references users (id);
alter table pick_list_items add foreign key (tenant_id, pick_list_id) references pick_lists (tenant_id, id);
alter table pick_list_items add foreign key (tenant_id, reservation_id) references inventory_reservations (tenant_id, id);
alter table scan_events add foreign key (tenant_id, warehouse_id) references warehouses (tenant_id, id);
alter table scan_events add foreign key (tenant_id, package_id) references packages (tenant_id, id);
alter table scan_events add foreign key (user_id) references users (id);
alter table courier_services add foreign key (tenant_id, integration_account_id) references integration_accounts (tenant_id, id);
alter table courier_services add foreign key (courier_id) references couriers (id);
alter table serviceability_cache add foreign key (tenant_id, courier_service_id) references courier_services (tenant_id, id);
alter table rate_cards add foreign key (tenant_id, integration_account_id) references integration_accounts (tenant_id, id);
alter table rate_cards add foreign key (tenant_id, courier_service_id) references courier_services (tenant_id, id);
alter table rate_card_slabs add foreign key (tenant_id, rate_card_id) references rate_cards (tenant_id, id);
alter table rate_card_surcharges add foreign key (tenant_id, rate_card_id) references rate_cards (tenant_id, id);
alter table rate_requests add foreign key (tenant_id, order_id) references orders (tenant_id, id);
alter table rate_quotes add foreign key (tenant_id, rate_request_id) references rate_requests (tenant_id, id);
alter table rate_quotes add foreign key (tenant_id, courier_service_id) references courier_services (tenant_id, id);
alter table allocation_decisions add foreign key (tenant_id, rate_request_id) references rate_requests (tenant_id, id);
alter table allocation_decisions add foreign key (tenant_id, selected_quote_id) references rate_quotes (tenant_id, id);
alter table allocation_decisions add foreign key (tenant_id, rule_id) references allocation_rules (tenant_id, id);
alter table allocation_decisions add foreign key (decided_by) references users (id);
alter table courier_performance_daily add foreign key (tenant_id, courier_service_id) references courier_services (tenant_id, id);
alter table shipments add foreign key (tenant_id, order_id) references orders (tenant_id, id);
alter table shipments add foreign key (tenant_id, warehouse_id) references warehouses (tenant_id, id);
alter table shipments add foreign key (tenant_id, courier_service_id) references courier_services (tenant_id, id);
alter table shipments add foreign key (tenant_id, rate_quote_id) references rate_quotes (tenant_id, id);
alter table shipment_items add foreign key (tenant_id, shipment_id) references shipments (tenant_id, id);
alter table shipment_items add foreign key (tenant_id, order_item_id) references order_items (tenant_id, id);
alter table shipment_items add foreign key (tenant_id, package_id) references packages (tenant_id, id);
alter table packages add foreign key (tenant_id, shipment_id) references shipments (tenant_id, id);
alter table packages add foreign key (packed_by) references users (id);
alter table booking_attempts add foreign key (tenant_id, shipment_id) references shipments (tenant_id, id);
alter table booking_attempts add foreign key (tenant_id, provider_request_id) references provider_requests (tenant_id, id);
alter table awbs add foreign key (tenant_id, shipment_id) references shipments (tenant_id, id);
alter table awbs add foreign key (tenant_id, package_id) references packages (tenant_id, id);
alter table awbs add foreign key (tenant_id, integration_account_id) references integration_accounts (tenant_id, id);
alter table awbs add foreign key (tenant_id, provider_request_id) references provider_requests (tenant_id, id);
alter table documents add foreign key (tenant_id, shipment_id) references shipments (tenant_id, id);
alter table pickups add foreign key (tenant_id, warehouse_id) references warehouses (tenant_id, id);
alter table pickups add foreign key (tenant_id, integration_account_id) references integration_accounts (tenant_id, id);
alter table pickup_shipments add foreign key (tenant_id, pickup_id) references pickups (tenant_id, id);
alter table pickup_shipments add foreign key (tenant_id, shipment_id) references shipments (tenant_id, id);
alter table manifests add foreign key (tenant_id, warehouse_id) references warehouses (tenant_id, id);
alter table manifests add foreign key (tenant_id, integration_account_id) references integration_accounts (tenant_id, id);
alter table manifests add foreign key (tenant_id, document_id) references documents (tenant_id, id);
alter table manifest_shipments add foreign key (tenant_id, manifest_id) references manifests (tenant_id, id);
alter table manifest_shipments add foreign key (tenant_id, shipment_id) references shipments (tenant_id, id);
alter table shipment_exceptions add foreign key (tenant_id, shipment_id) references shipments (tenant_id, id);
alter table shipment_exceptions add foreign key (assigned_to) references users (id);
alter table tracking_events add foreign key (tenant_id, shipment_id) references shipments (tenant_id, id);
alter table tracking_events add foreign key (tenant_id, awb_id) references awbs (tenant_id, id);
alter table tracking_events add foreign key (tenant_id, inbound_event_id) references inbound_events (tenant_id, id);
alter table ndr_cases add foreign key (tenant_id, shipment_id) references shipments (tenant_id, id);
alter table ndr_cases add foreign key (assigned_to) references users (id);
alter table ndr_actions add foreign key (tenant_id, ndr_case_id) references ndr_cases (tenant_id, id);
alter table rto_records add foreign key (tenant_id, shipment_id) references shipments (tenant_id, id);
alter table rto_records add foreign key (tenant_id, ndr_case_id) references ndr_cases (tenant_id, id);
alter table returns add foreign key (tenant_id, order_id) references orders (tenant_id, id);
alter table returns add foreign key (tenant_id, reverse_shipment_id) references shipments (tenant_id, id);
alter table returns add foreign key (tenant_id, exchange_order_id) references orders (tenant_id, id);
alter table return_items add foreign key (tenant_id, return_id) references returns (tenant_id, id);
alter table return_items add foreign key (tenant_id, order_item_id) references order_items (tenant_id, id);
alter table return_inspections add foreign key (tenant_id, return_item_id) references return_items (tenant_id, id);
alter table return_inspections add foreign key (inspected_by) references users (id);
alter table ledger_accounts add foreign key (tenant_id, integration_account_id) references integration_accounts (tenant_id, id);
alter table ledger_journals add foreign key (tenant_id, reverses_journal_id) references ledger_journals (tenant_id, id);
alter table ledger_journals add foreign key (created_by) references users (id);
alter table ledger_entries add foreign key (tenant_id, journal_id, currency) references ledger_journals (tenant_id, id, currency);
alter table ledger_entries add foreign key (tenant_id, account_id, currency) references ledger_accounts (tenant_id, id, currency);
alter table wallets add foreign key (tenant_id, integration_account_id) references integration_accounts (tenant_id, id);
alter table wallets add foreign key (tenant_id, ledger_account_id) references ledger_accounts (tenant_id, id);
alter table wallet_transactions add foreign key (tenant_id, wallet_id) references wallets (tenant_id, id);
alter table wallet_transactions add foreign key (tenant_id, journal_id) references ledger_journals (tenant_id, id);
alter table shipment_charges add foreign key (tenant_id, shipment_id) references shipments (tenant_id, id);
alter table shipment_charges add foreign key (tenant_id, courier_invoice_line_id) references courier_invoice_lines (tenant_id, id);
alter table shipment_charges add foreign key (tenant_id, journal_id) references ledger_journals (tenant_id, id);
alter table courier_invoices add foreign key (tenant_id, integration_account_id) references integration_accounts (tenant_id, id);
alter table courier_invoices add foreign key (tenant_id, document_id) references documents (tenant_id, id);
alter table courier_invoice_lines add foreign key (tenant_id, courier_invoice_id) references courier_invoices (tenant_id, id);
alter table courier_invoice_lines add foreign key (tenant_id, shipment_id) references shipments (tenant_id, id);
alter table weight_discrepancies add foreign key (tenant_id, shipment_id) references shipments (tenant_id, id);
alter table weight_discrepancies add foreign key (tenant_id, courier_invoice_line_id) references courier_invoice_lines (tenant_id, id);
alter table billing_disputes add foreign key (tenant_id, courier_invoice_id) references courier_invoices (tenant_id, id);
alter table billing_disputes add foreign key (tenant_id, weight_discrepancy_id) references weight_discrepancies (tenant_id, id);
alter table billing_disputes add foreign key (tenant_id, cod_remittance_id) references cod_remittances (tenant_id, id);
alter table cod_remittances add foreign key (tenant_id, integration_account_id) references integration_accounts (tenant_id, id);
alter table cod_remittances add foreign key (tenant_id, journal_id) references ledger_journals (tenant_id, id);
alter table cod_remittance_lines add foreign key (tenant_id, cod_remittance_id) references cod_remittances (tenant_id, id);
alter table cod_remittance_lines add foreign key (tenant_id, shipment_id) references shipments (tenant_id, id);
alter table invoices add foreign key (tenant_id, order_id) references orders (tenant_id, id);
alter table invoices add foreign key (tenant_id, document_id) references documents (tenant_id, id);
alter table invoice_lines add foreign key (tenant_id, invoice_id) references invoices (tenant_id, id);
alter table refunds add foreign key (tenant_id, order_id) references orders (tenant_id, id);
alter table refunds add foreign key (tenant_id, return_id) references returns (tenant_id, id);
alter table refunds add foreign key (tenant_id, journal_id) references ledger_journals (tenant_id, id);
alter table reconciliation_runs add foreign key (tenant_id, integration_account_id) references integration_accounts (tenant_id, id);
alter table reconciliation_items add foreign key (tenant_id, reconciliation_run_id) references reconciliation_runs (tenant_id, id);
alter table inbound_endpoints add foreign key (tenant_id, integration_account_id) references integration_accounts (tenant_id, id);
alter table inbound_events add foreign key (tenant_id, inbound_endpoint_id) references inbound_endpoints (tenant_id, id);
alter table inbound_events add foreign key (tenant_id, replay_of_id) references inbound_events (tenant_id, id);
alter table webhook_subscriptions add foreign key (tenant_id, api_client_id) references api_clients (tenant_id, id);
alter table webhook_deliveries add foreign key (tenant_id, webhook_subscription_id) references webhook_subscriptions (tenant_id, id);
alter table webhook_deliveries add foreign key (tenant_id, outbox_event_id) references outbox_events (tenant_id, id);
alter table webhook_deliveries add foreign key (tenant_id, replay_of_id) references webhook_deliveries (tenant_id, id);
alter table webhook_attempts add foreign key (tenant_id, webhook_delivery_id) references webhook_deliveries (tenant_id, id);
alter table automation_rule_versions add foreign key (tenant_id, automation_rule_id) references automation_rules (tenant_id, id);
alter table automation_rule_versions add foreign key (created_by) references users (id);
alter table automation_runs add foreign key (tenant_id, automation_rule_version_id) references automation_rule_versions (tenant_id, id);
alter table automation_runs add foreign key (tenant_id, trigger_event_id) references outbox_events (tenant_id, id);
alter table automation_run_steps add foreign key (tenant_id, automation_run_id) references automation_runs (tenant_id, id);
alter table notifications add foreign key (tenant_id, template_id) references notification_templates (tenant_id, id);
alter table notifications add foreign key (tenant_id, customer_id) references customers (tenant_id, id);
alter table notifications add foreign key (user_id) references users (id);
alter table notifications add foreign key (tenant_id, shipment_id) references shipments (tenant_id, id);
alter table ai_actions add foreign key (tenant_id, ai_prediction_id) references ai_predictions (tenant_id, id);
alter table ai_actions add foreign key (authorised_by_user) references users (id);
alter table ai_actions add foreign key (tenant_id, authorised_by_rule) references automation_rules (tenant_id, id);
alter table report_exports add foreign key (requested_by) references users (id);
alter table data_requests add foreign key (tenant_id, customer_id) references customers (tenant_id, id);

-- ============ Indexes for foreign keys ============

create index on memberships (invited_by);
create index on role_permissions (permission_id);
create index on membership_roles (tenant_id, role_id);
create index on subscriptions (plan_id);
create index on api_clients (created_by);
create index on saved_views (user_id);
create index on custom_connector_versions (created_by);
create index on integration_accounts (connector_version_id);
create index on integration_accounts (tenant_id, custom_connector_version_id);
create index on integration_credentials (tenant_id, integration_account_id);
create index on sales_channels (tenant_id, integration_account_id);
create index on sales_channels (tenant_id, default_warehouse_id);
create index on skus (tenant_id, product_id);
create index on channel_listings (tenant_id, sku_id);
create index on orders (tenant_id, warehouse_id);
create index on order_items (tenant_id, sku_id);
create index on import_jobs (created_by);
create index on warehouse_provider_locations (tenant_id, integration_account_id);
create index on locations (tenant_id, parent_id);
create index on inventory_levels (tenant_id, warehouse_id);
create index on inventory_reservations (tenant_id, inventory_level_id);
create index on inventory_movements (tenant_id, location_id);
create index on stock_transfers (tenant_id, from_warehouse_id);
create index on stock_transfers (tenant_id, to_warehouse_id);
create index on stock_transfer_items (tenant_id, sku_id);
create index on purchase_orders (tenant_id, vendor_id);
create index on purchase_orders (tenant_id, warehouse_id);
create index on purchase_order_items (tenant_id, sku_id);
create index on pick_lists (tenant_id, warehouse_id);
create index on pick_lists (assigned_to);
create index on pick_list_items (tenant_id, reservation_id);
create index on scan_events (tenant_id, package_id);
create index on scan_events (user_id);
create index on courier_services (courier_id);
create index on rate_cards (tenant_id, integration_account_id);
create index on rate_cards (tenant_id, courier_service_id);
create index on rate_quotes (tenant_id, courier_service_id);
create index on allocation_decisions (tenant_id, selected_quote_id);
create index on allocation_decisions (tenant_id, rule_id);
create index on allocation_decisions (decided_by);
create index on shipments (tenant_id, warehouse_id);
create index on shipments (tenant_id, courier_service_id);
create index on shipments (tenant_id, rate_quote_id);
create index on shipment_items (tenant_id, order_item_id);
create index on shipment_items (tenant_id, package_id);
create index on packages (packed_by);
create index on booking_attempts (tenant_id, provider_request_id);
create index on awbs (tenant_id, package_id);
create index on awbs (tenant_id, provider_request_id);
create index on pickups (tenant_id, warehouse_id);
create index on pickups (tenant_id, integration_account_id);
create index on pickup_shipments (tenant_id, shipment_id);
create index on manifests (tenant_id, warehouse_id);
create index on manifests (tenant_id, integration_account_id);
create index on manifests (tenant_id, document_id);
create index on manifest_shipments (tenant_id, shipment_id);
create index on shipment_exceptions (tenant_id, shipment_id);
create index on shipment_exceptions (assigned_to);
create index on tracking_events (tenant_id, awb_id);
create index on tracking_events (tenant_id, inbound_event_id);
create index on ndr_cases (tenant_id, shipment_id);
create index on ndr_cases (assigned_to);
create index on rto_records (tenant_id, ndr_case_id);
create index on returns (tenant_id, order_id);
create index on returns (tenant_id, reverse_shipment_id);
create index on returns (tenant_id, exchange_order_id);
create index on return_items (tenant_id, order_item_id);
create index on return_inspections (inspected_by);
create index on ledger_accounts (tenant_id, integration_account_id);
create index on ledger_journals (tenant_id, reverses_journal_id);
create index on ledger_journals (created_by);
create index on wallets (tenant_id, ledger_account_id);
create index on wallet_transactions (tenant_id, journal_id);
create index on shipment_charges (tenant_id, courier_invoice_line_id);
create index on shipment_charges (tenant_id, journal_id);
create index on courier_invoices (tenant_id, document_id);
create index on courier_invoice_lines (tenant_id, shipment_id);
create index on weight_discrepancies (tenant_id, shipment_id);
create index on weight_discrepancies (tenant_id, courier_invoice_line_id);
create index on billing_disputes (tenant_id, courier_invoice_id);
create index on billing_disputes (tenant_id, weight_discrepancy_id);
create index on billing_disputes (tenant_id, cod_remittance_id);
create index on cod_remittances (tenant_id, journal_id);
create index on invoices (tenant_id, order_id);
create index on invoices (tenant_id, document_id);
create index on refunds (tenant_id, return_id);
create index on refunds (tenant_id, journal_id);
create index on reconciliation_runs (tenant_id, integration_account_id);
create index on inbound_endpoints (tenant_id, integration_account_id);
create index on inbound_events (tenant_id, inbound_endpoint_id);
create index on inbound_events (tenant_id, replay_of_id);
create index on webhook_subscriptions (tenant_id, api_client_id);
create index on webhook_deliveries (tenant_id, webhook_subscription_id);
create index on webhook_deliveries (tenant_id, outbox_event_id);
create index on webhook_deliveries (tenant_id, replay_of_id);
create index on automation_rule_versions (created_by);
create index on automation_runs (tenant_id, trigger_event_id);
create index on notifications (tenant_id, template_id);
create index on notifications (tenant_id, customer_id);
create index on notifications (user_id);
create index on ai_actions (tenant_id, ai_prediction_id);
create index on ai_actions (authorised_by_user);
create index on ai_actions (tenant_id, authorised_by_rule);
create index on report_exports (requested_by);
create index on data_requests (tenant_id, customer_id);

-- ============ Append-only tables ============

create function forbid_change() returns trigger language plpgsql as $$
begin
  raise exception '% is append only; write a new row instead', tg_table_name using errcode = 'restrict_violation';
end $$;

create trigger append_only before update or delete on audit_logs for each row execute function forbid_change();
create trigger append_only before update or delete on provider_requests for each row execute function forbid_change();
create trigger append_only before update or delete on order_events for each row execute function forbid_change();
create trigger append_only before update or delete on order_sync_events for each row execute function forbid_change();
create trigger append_only before update or delete on inventory_movements for each row execute function forbid_change();
create trigger append_only before update or delete on scan_events for each row execute function forbid_change();
create trigger append_only before update or delete on allocation_decisions for each row execute function forbid_change();
create trigger append_only before update or delete on tracking_events for each row execute function forbid_change();
create trigger append_only before update or delete on ledger_journals for each row execute function forbid_change();
create trigger append_only before update or delete on ledger_entries for each row execute function forbid_change();
create trigger append_only before update or delete on wallet_transactions for each row execute function forbid_change();
create trigger append_only before update or delete on webhook_attempts for each row execute function forbid_change();
create trigger append_only before update or delete on ai_predictions for each row execute function forbid_change();

create function touch_updated_at() returns trigger language plpgsql as $$
begin new.updated_at := now(); return new; end $$;

create trigger touch before update on plans for each row execute function touch_updated_at();
create trigger touch before update on tenants for each row execute function touch_updated_at();
create trigger touch before update on users for each row execute function touch_updated_at();
create trigger touch before update on user_mfa_methods for each row execute function touch_updated_at();
create trigger touch before update on permissions for each row execute function touch_updated_at();
create trigger touch before update on memberships for each row execute function touch_updated_at();
create trigger touch before update on roles for each row execute function touch_updated_at();
create trigger touch before update on role_permissions for each row execute function touch_updated_at();
create trigger touch before update on membership_roles for each row execute function touch_updated_at();
create trigger touch before update on subscriptions for each row execute function touch_updated_at();
create trigger touch before update on api_clients for each row execute function touch_updated_at();
create trigger touch before update on api_keys for each row execute function touch_updated_at();
create trigger touch before update on idempotency_keys for each row execute function touch_updated_at();
create trigger touch before update on api_usage_daily for each row execute function touch_updated_at();
create trigger touch before update on saved_views for each row execute function touch_updated_at();
create trigger touch before update on connectors for each row execute function touch_updated_at();
create trigger touch before update on connector_versions for each row execute function touch_updated_at();
create trigger touch before update on connector_capabilities for each row execute function touch_updated_at();
create trigger touch before update on connector_status_maps for each row execute function touch_updated_at();
create trigger touch before update on custom_connectors for each row execute function touch_updated_at();
create trigger touch before update on custom_connector_versions for each row execute function touch_updated_at();
create trigger touch before update on custom_connector_tests for each row execute function touch_updated_at();
create trigger touch before update on integration_accounts for each row execute function touch_updated_at();
create trigger touch before update on integration_credentials for each row execute function touch_updated_at();
create trigger touch before update on sync_cursors for each row execute function touch_updated_at();
create trigger touch before update on sync_runs for each row execute function touch_updated_at();
create trigger touch before update on sales_channels for each row execute function touch_updated_at();
create trigger touch before update on customers for each row execute function touch_updated_at();
create trigger touch before update on products for each row execute function touch_updated_at();
create trigger touch before update on skus for each row execute function touch_updated_at();
create trigger touch before update on channel_listings for each row execute function touch_updated_at();
create trigger touch before update on orders for each row execute function touch_updated_at();
create trigger touch before update on order_addresses for each row execute function touch_updated_at();
create trigger touch before update on order_items for each row execute function touch_updated_at();
create trigger touch before update on order_charges for each row execute function touch_updated_at();
create trigger touch before update on import_jobs for each row execute function touch_updated_at();
create trigger touch before update on import_job_errors for each row execute function touch_updated_at();
create trigger touch before update on warehouses for each row execute function touch_updated_at();
create trigger touch before update on warehouse_provider_locations for each row execute function touch_updated_at();
create trigger touch before update on locations for each row execute function touch_updated_at();
create trigger touch before update on inventory_levels for each row execute function touch_updated_at();
create trigger touch before update on inventory_reservations for each row execute function touch_updated_at();
create trigger touch before update on stock_transfers for each row execute function touch_updated_at();
create trigger touch before update on stock_transfer_items for each row execute function touch_updated_at();
create trigger touch before update on vendors for each row execute function touch_updated_at();
create trigger touch before update on purchase_orders for each row execute function touch_updated_at();
create trigger touch before update on purchase_order_items for each row execute function touch_updated_at();
create trigger touch before update on pick_lists for each row execute function touch_updated_at();
create trigger touch before update on pick_list_items for each row execute function touch_updated_at();
create trigger touch before update on couriers for each row execute function touch_updated_at();
create trigger touch before update on courier_services for each row execute function touch_updated_at();
create trigger touch before update on postal_codes for each row execute function touch_updated_at();
create trigger touch before update on serviceability_cache for each row execute function touch_updated_at();
create trigger touch before update on rate_cards for each row execute function touch_updated_at();
create trigger touch before update on rate_card_slabs for each row execute function touch_updated_at();
create trigger touch before update on rate_card_surcharges for each row execute function touch_updated_at();
create trigger touch before update on rate_requests for each row execute function touch_updated_at();
create trigger touch before update on rate_quotes for each row execute function touch_updated_at();
create trigger touch before update on allocation_rules for each row execute function touch_updated_at();
create trigger touch before update on courier_performance_daily for each row execute function touch_updated_at();
create trigger touch before update on shipments for each row execute function touch_updated_at();
create trigger touch before update on shipment_items for each row execute function touch_updated_at();
create trigger touch before update on packages for each row execute function touch_updated_at();
create trigger touch before update on booking_attempts for each row execute function touch_updated_at();
create trigger touch before update on awbs for each row execute function touch_updated_at();
create trigger touch before update on documents for each row execute function touch_updated_at();
create trigger touch before update on pickups for each row execute function touch_updated_at();
create trigger touch before update on pickup_shipments for each row execute function touch_updated_at();
create trigger touch before update on manifests for each row execute function touch_updated_at();
create trigger touch before update on manifest_shipments for each row execute function touch_updated_at();
create trigger touch before update on shipment_exceptions for each row execute function touch_updated_at();
create trigger touch before update on ndr_cases for each row execute function touch_updated_at();
create trigger touch before update on ndr_actions for each row execute function touch_updated_at();
create trigger touch before update on rto_records for each row execute function touch_updated_at();
create trigger touch before update on returns for each row execute function touch_updated_at();
create trigger touch before update on return_items for each row execute function touch_updated_at();
create trigger touch before update on return_inspections for each row execute function touch_updated_at();
create trigger touch before update on ledger_accounts for each row execute function touch_updated_at();
create trigger touch before update on wallets for each row execute function touch_updated_at();
create trigger touch before update on shipment_charges for each row execute function touch_updated_at();
create trigger touch before update on courier_invoices for each row execute function touch_updated_at();
create trigger touch before update on courier_invoice_lines for each row execute function touch_updated_at();
create trigger touch before update on weight_discrepancies for each row execute function touch_updated_at();
create trigger touch before update on billing_disputes for each row execute function touch_updated_at();
create trigger touch before update on cod_remittances for each row execute function touch_updated_at();
create trigger touch before update on cod_remittance_lines for each row execute function touch_updated_at();
create trigger touch before update on invoices for each row execute function touch_updated_at();
create trigger touch before update on invoice_lines for each row execute function touch_updated_at();
create trigger touch before update on refunds for each row execute function touch_updated_at();
create trigger touch before update on reconciliation_runs for each row execute function touch_updated_at();
create trigger touch before update on reconciliation_items for each row execute function touch_updated_at();
create trigger touch before update on inbound_endpoints for each row execute function touch_updated_at();
create trigger touch before update on inbound_events for each row execute function touch_updated_at();
create trigger touch before update on outbox_events for each row execute function touch_updated_at();
create trigger touch before update on webhook_subscriptions for each row execute function touch_updated_at();
create trigger touch before update on webhook_deliveries for each row execute function touch_updated_at();
create trigger touch before update on automation_rules for each row execute function touch_updated_at();
create trigger touch before update on automation_rule_versions for each row execute function touch_updated_at();
create trigger touch before update on automation_runs for each row execute function touch_updated_at();
create trigger touch before update on automation_run_steps for each row execute function touch_updated_at();
create trigger touch before update on notification_templates for each row execute function touch_updated_at();
create trigger touch before update on notifications for each row execute function touch_updated_at();
create trigger touch before update on ai_actions for each row execute function touch_updated_at();
create trigger touch before update on report_exports for each row execute function touch_updated_at();
create trigger touch before update on data_requests for each row execute function touch_updated_at();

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
create policy own_tenant on tenants to auxoraship_app using (id = current_tenant()) with check (id = current_tenant());
alter table memberships enable row level security;
create policy own_tenant on memberships to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table roles enable row level security;
create policy own_tenant on roles to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table role_permissions enable row level security;
create policy own_tenant on role_permissions to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table membership_roles enable row level security;
create policy own_tenant on membership_roles to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table subscriptions enable row level security;
create policy own_tenant on subscriptions to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table api_clients enable row level security;
create policy own_tenant on api_clients to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table api_keys enable row level security;
create policy own_tenant on api_keys to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table idempotency_keys enable row level security;
create policy own_tenant on idempotency_keys to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table api_usage_daily enable row level security;
create policy own_tenant on api_usage_daily to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table audit_logs enable row level security;
create policy own_tenant on audit_logs to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table saved_views enable row level security;
create policy own_tenant on saved_views to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table custom_connectors enable row level security;
create policy own_tenant on custom_connectors to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table custom_connector_versions enable row level security;
create policy own_tenant on custom_connector_versions to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table custom_connector_tests enable row level security;
create policy own_tenant on custom_connector_tests to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table integration_accounts enable row level security;
create policy own_tenant on integration_accounts to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table integration_credentials enable row level security;
create policy own_tenant on integration_credentials to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table sync_cursors enable row level security;
create policy own_tenant on sync_cursors to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table sync_runs enable row level security;
create policy own_tenant on sync_runs to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table provider_requests enable row level security;
create policy own_tenant on provider_requests to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table sales_channels enable row level security;
create policy own_tenant on sales_channels to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table customers enable row level security;
create policy own_tenant on customers to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table products enable row level security;
create policy own_tenant on products to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table skus enable row level security;
create policy own_tenant on skus to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table channel_listings enable row level security;
create policy own_tenant on channel_listings to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table orders enable row level security;
create policy own_tenant on orders to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table order_addresses enable row level security;
create policy own_tenant on order_addresses to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table order_items enable row level security;
create policy own_tenant on order_items to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table order_charges enable row level security;
create policy own_tenant on order_charges to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table order_events enable row level security;
create policy own_tenant on order_events to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table order_sync_events enable row level security;
create policy own_tenant on order_sync_events to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table import_jobs enable row level security;
create policy own_tenant on import_jobs to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table import_job_errors enable row level security;
create policy own_tenant on import_job_errors to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table warehouses enable row level security;
create policy own_tenant on warehouses to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table warehouse_provider_locations enable row level security;
create policy own_tenant on warehouse_provider_locations to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table locations enable row level security;
create policy own_tenant on locations to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table inventory_levels enable row level security;
create policy own_tenant on inventory_levels to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table inventory_reservations enable row level security;
create policy own_tenant on inventory_reservations to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table inventory_movements enable row level security;
create policy own_tenant on inventory_movements to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table stock_transfers enable row level security;
create policy own_tenant on stock_transfers to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table stock_transfer_items enable row level security;
create policy own_tenant on stock_transfer_items to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table vendors enable row level security;
create policy own_tenant on vendors to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table purchase_orders enable row level security;
create policy own_tenant on purchase_orders to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table purchase_order_items enable row level security;
create policy own_tenant on purchase_order_items to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table pick_lists enable row level security;
create policy own_tenant on pick_lists to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table pick_list_items enable row level security;
create policy own_tenant on pick_list_items to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table scan_events enable row level security;
create policy own_tenant on scan_events to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table courier_services enable row level security;
create policy own_tenant on courier_services to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table serviceability_cache enable row level security;
create policy own_tenant on serviceability_cache to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table rate_cards enable row level security;
create policy own_tenant on rate_cards to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table rate_card_slabs enable row level security;
create policy own_tenant on rate_card_slabs to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table rate_card_surcharges enable row level security;
create policy own_tenant on rate_card_surcharges to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table rate_requests enable row level security;
create policy own_tenant on rate_requests to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table rate_quotes enable row level security;
create policy own_tenant on rate_quotes to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table allocation_rules enable row level security;
create policy own_tenant on allocation_rules to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table allocation_decisions enable row level security;
create policy own_tenant on allocation_decisions to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table courier_performance_daily enable row level security;
create policy own_tenant on courier_performance_daily to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table shipments enable row level security;
create policy own_tenant on shipments to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table shipment_items enable row level security;
create policy own_tenant on shipment_items to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table packages enable row level security;
create policy own_tenant on packages to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table booking_attempts enable row level security;
create policy own_tenant on booking_attempts to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table awbs enable row level security;
create policy own_tenant on awbs to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table documents enable row level security;
create policy own_tenant on documents to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table pickups enable row level security;
create policy own_tenant on pickups to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table pickup_shipments enable row level security;
create policy own_tenant on pickup_shipments to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table manifests enable row level security;
create policy own_tenant on manifests to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table manifest_shipments enable row level security;
create policy own_tenant on manifest_shipments to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table shipment_exceptions enable row level security;
create policy own_tenant on shipment_exceptions to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table tracking_events enable row level security;
create policy own_tenant on tracking_events to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table ndr_cases enable row level security;
create policy own_tenant on ndr_cases to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table ndr_actions enable row level security;
create policy own_tenant on ndr_actions to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table rto_records enable row level security;
create policy own_tenant on rto_records to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table returns enable row level security;
create policy own_tenant on returns to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table return_items enable row level security;
create policy own_tenant on return_items to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table return_inspections enable row level security;
create policy own_tenant on return_inspections to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table ledger_accounts enable row level security;
create policy own_tenant on ledger_accounts to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table ledger_journals enable row level security;
create policy own_tenant on ledger_journals to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table ledger_entries enable row level security;
create policy own_tenant on ledger_entries to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table wallets enable row level security;
create policy own_tenant on wallets to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table wallet_transactions enable row level security;
create policy own_tenant on wallet_transactions to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table shipment_charges enable row level security;
create policy own_tenant on shipment_charges to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table courier_invoices enable row level security;
create policy own_tenant on courier_invoices to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table courier_invoice_lines enable row level security;
create policy own_tenant on courier_invoice_lines to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table weight_discrepancies enable row level security;
create policy own_tenant on weight_discrepancies to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table billing_disputes enable row level security;
create policy own_tenant on billing_disputes to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table cod_remittances enable row level security;
create policy own_tenant on cod_remittances to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table cod_remittance_lines enable row level security;
create policy own_tenant on cod_remittance_lines to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table invoices enable row level security;
create policy own_tenant on invoices to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table invoice_lines enable row level security;
create policy own_tenant on invoice_lines to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table refunds enable row level security;
create policy own_tenant on refunds to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table reconciliation_runs enable row level security;
create policy own_tenant on reconciliation_runs to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table reconciliation_items enable row level security;
create policy own_tenant on reconciliation_items to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table inbound_endpoints enable row level security;
create policy own_tenant on inbound_endpoints to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table inbound_events enable row level security;
create policy own_tenant on inbound_events to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table outbox_events enable row level security;
create policy own_tenant on outbox_events to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table webhook_subscriptions enable row level security;
create policy own_tenant on webhook_subscriptions to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table webhook_deliveries enable row level security;
create policy own_tenant on webhook_deliveries to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table webhook_attempts enable row level security;
create policy own_tenant on webhook_attempts to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table automation_rules enable row level security;
create policy own_tenant on automation_rules to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table automation_rule_versions enable row level security;
create policy own_tenant on automation_rule_versions to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table automation_runs enable row level security;
create policy own_tenant on automation_runs to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table automation_run_steps enable row level security;
create policy own_tenant on automation_run_steps to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table notification_templates enable row level security;
create policy own_tenant on notification_templates to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table notifications enable row level security;
create policy own_tenant on notifications to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table ai_predictions enable row level security;
create policy own_tenant on ai_predictions to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table ai_actions enable row level security;
create policy own_tenant on ai_actions to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table report_exports enable row level security;
create policy own_tenant on report_exports to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
alter table data_requests enable row level security;
create policy own_tenant on data_requests to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());

revoke update, delete on audit_logs from auxoraship_app;
revoke update, delete on provider_requests from auxoraship_app;
revoke update, delete on order_events from auxoraship_app;
revoke update, delete on order_sync_events from auxoraship_app;
revoke update, delete on inventory_movements from auxoraship_app;
revoke update, delete on scan_events from auxoraship_app;
revoke update, delete on allocation_decisions from auxoraship_app;
revoke update, delete on tracking_events from auxoraship_app;
revoke update, delete on ledger_journals from auxoraship_app;
revoke update, delete on ledger_entries from auxoraship_app;
revoke update, delete on wallet_transactions from auxoraship_app;
revoke update, delete on webhook_attempts from auxoraship_app;
revoke update, delete on ai_predictions from auxoraship_app;
revoke insert, update, delete on plans, permissions, connectors, connector_versions, connector_capabilities, connector_status_maps, couriers, postal_codes from auxoraship_app;
revoke insert, delete on tenants from auxoraship_app;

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
