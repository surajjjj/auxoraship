-- ============ Prepaid wallet: a company recharges first and ships from the balance ============
-- Not the table "wallets", which holds the balance a company keeps with a courier.

create table prepaid_wallets (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  mode text not null default 'prepaid' check (mode in ('prepaid', 'exempt')),
  balance_minor bigint not null default 0,
  low_balance_minor bigint check (low_balance_minor >= 0),
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id)
);
comment on column prepaid_wallets.mode is 'prepaid: no booking without balance. exempt: Auxora''s own companies, the balance may go below zero';
comment on column prepaid_wallets.balance_minor is 'Only the trigger on prepaid_entries changes it. Always the sum of the entries, in paise of INR';

create table prepaid_recharges (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  number text not null,
  amount_minor bigint not null check (amount_minor > 0),
  status text not null default 'created' check (status in ('created', 'paid', 'failed')),
  provider_order_id text unique,
  provider_payment_id text unique,
  error text,
  created_by uuid,
  checked_at timestamptz,
  paid_at timestamptz,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, number),
  check ((status = 'paid') = (paid_at is not null))
);
comment on table prepaid_recharges is 'Online payments through Razorpay. Money counts only when Razorpay says it is captured';
create index on prepaid_recharges (tenant_id, created_at) where status = 'created';

create table prepaid_holds (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  shipment_id uuid not null,
  booking_attempt_id uuid not null,
  amount_minor bigint not null check (amount_minor >= 0),
  price jsonb not null,
  status text not null default 'open' check (status in ('open', 'charged', 'released')),
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, booking_attempt_id),
  foreign key (tenant_id, shipment_id) references shipments (tenant_id, id),
  foreign key (tenant_id, booking_attempt_id) references booking_attempts (tenant_id, id)
);
comment on table prepaid_holds is 'Money kept aside while the courier has not answered. price says how the amount was made';
create index on prepaid_holds (tenant_id) where status = 'open';

create table prepaid_entries (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  entry_key text not null,
  type text not null check (type in ('recharge', 'shipment', 'shipment_refund', 'rto', 'extra_weight', 'correction', 'payout')),
  amount_minor bigint not null check (amount_minor <> 0),
  balance_after_minor bigint not null,
  shipment_id uuid,
  recharge_id uuid,
  bank_reference text unique,
  memo text,
  created_by uuid,
  created_at timestamptz not null default clock_timestamp(),
  unique (tenant_id, id),
  unique (tenant_id, entry_key),
  foreign key (tenant_id, shipment_id) references shipments (tenant_id, id),
  foreign key (tenant_id, recharge_id) references prepaid_recharges (tenant_id, id)
);
comment on table prepaid_entries is 'Every change of a prepaid wallet, append only. Plus is money in, minus is money out';
comment on column prepaid_entries.entry_key is 'Makes each money event happen only once';
comment on column prepaid_entries.bank_reference is 'UTR of a bank transfer. Unique over all companies, so one transfer is never credited twice';
create index on prepaid_entries (tenant_id, created_at);
create index on prepaid_entries (tenant_id, shipment_id);

-- The balance follows the entries inside the database, so the app cannot write a balance of its own.
create function prepaid_apply() returns trigger language plpgsql security definer set search_path = public as $$
begin
  update prepaid_wallets set balance_minor = balance_minor + new.amount_minor, updated_at = now() where tenant_id = new.tenant_id returning balance_minor into new.balance_after_minor;
  if not found then raise exception 'This company has no prepaid wallet'; end if;
  return new;
end $$;
create trigger apply before insert on prepaid_entries for each row execute function prepaid_apply();
create trigger append_only before update or delete on prepaid_entries for each row execute function forbid_change();

do $$ declare t text; begin
  foreach t in array array['prepaid_wallets', 'prepaid_recharges', 'prepaid_holds'] loop
    execute format('create trigger touch before update on %I for each row execute function touch_updated_at()', t);
  end loop;
  foreach t in array array['prepaid_wallets', 'prepaid_recharges', 'prepaid_holds', 'prepaid_entries'] loop
    execute format('alter table %I enable row level security', t);
    execute format('create policy own_tenant on %I to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant())', t);
    execute format('revoke all on %I from auxoraship_app', t);
  end loop;
end $$;
grant select, insert (id, tenant_id, mode, low_balance_minor, created_at, updated_at), update (mode, low_balance_minor, updated_at) on prepaid_wallets to auxoraship_app;
grant select, insert, update on prepaid_recharges, prepaid_holds to auxoraship_app;
grant select, insert on prepaid_entries to auxoraship_app;

-- Razorpay calls without naming a company; the order number leads to it.
create function prepaid_order_tenant(p_order text) returns uuid
  language sql stable security definer set search_path = public as $$
  select tenant_id from prepaid_recharges where provider_order_id = p_order $$;

create function prepaid_overview() returns table (tenant_id uuid, name text, mode text, balance_minor bigint, held_minor bigint, recharged_minor bigint, spent_minor bigint)
  language sql stable security definer set search_path = public as $$
  select t.id, t.name, coalesce(w.mode, 'prepaid'), coalesce(w.balance_minor, 0),
    coalesce((select sum(h.amount_minor) from prepaid_holds h where h.tenant_id = t.id and h.status = 'open'), 0)::bigint,
    coalesce((select sum(e.amount_minor) from prepaid_entries e where e.tenant_id = t.id and e.type = 'recharge'), 0)::bigint,
    coalesce((select -sum(e.amount_minor) from prepaid_entries e where e.tenant_id = t.id and e.type in ('shipment', 'shipment_refund', 'rto', 'extra_weight')), 0)::bigint
  from tenants t left join prepaid_wallets w on w.tenant_id = t.id order by t.name $$;
revoke execute on function prepaid_apply(), prepaid_order_tenant(text), prepaid_overview() from public;
grant execute on function prepaid_order_tenant(text), prepaid_overview() to auxoraship_app;

-- The companies that exist today are Auxora's own. Every later one starts as prepaid.
insert into prepaid_wallets (tenant_id, mode) select id, 'exempt' from tenants;
