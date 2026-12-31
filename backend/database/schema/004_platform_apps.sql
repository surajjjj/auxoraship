-- The apps that Auxoraship registers once with Shopify, Amazon and others, so that every company can connect with one click.
-- They belong to the platform, not to a company. Only the platform administrator can write them, and the panel never shows a secret again.

create table platform_apps (
  code text primary key,
  sealed text not null,
  updated_by uuid references users (id),
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now()
);
comment on column platform_apps.sealed is 'Encrypted with the credential master key';
grant select, insert, update, delete on platform_apps to auxoraship_app;
create trigger touch before update on platform_apps for each row execute function touch_updated_at();
