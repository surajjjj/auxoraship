-- ============ The buyer confirms a cash order ============

create table cod_confirmations (
  id uuid primary key default gen_random_uuid(),
  tenant_id uuid not null references tenants (id),
  order_id uuid not null,
  status text not null default 'waiting' check (status in ('waiting', 'confirmed', 'declined', 'no_answer', 'closed')),
  amount_minor bigint not null,
  sent_count integer not null default 0,
  last_sent_at timestamptz,
  expires_at timestamptz not null,
  answered_at timestamptz,
  answered_by text check (answered_by in ('buyer', 'team')),
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique (tenant_id, id),
  unique (tenant_id, order_id),
  foreign key (tenant_id, order_id) references orders (tenant_id, id)
);
comment on table cod_confirmations is 'Whether the buyer still wants a cash on delivery order';
create index on cod_confirmations (tenant_id, expires_at) where status = 'waiting';
alter table notifications add column order_id uuid;
alter table notifications add foreign key (tenant_id, order_id) references orders (tenant_id, id);
create index on notifications (tenant_id, order_id);

grant select, insert, update, delete on cod_confirmations to auxoraship_app;
create trigger touch before update on cod_confirmations for each row execute function touch_updated_at();
alter table cod_confirmations enable row level security;
create policy own_tenant on cod_confirmations to auxoraship_app using (tenant_id = current_tenant()) with check (tenant_id = current_tenant());
