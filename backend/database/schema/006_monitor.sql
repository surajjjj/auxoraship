-- ============ Who hears about server problems, and which problems are open ============
-- They belong to the platform, not to a company. Only the platform administrator can write the settings.

create table platform_settings (
  code text primary key,
  sealed text not null,
  updated_by uuid references users (id),
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now()
);
comment on column platform_settings.sealed is 'Encrypted with the credential master key';

create table platform_problems (
  code text primary key,
  message text not null,
  since timestamptz not null default now(),
  last_sent_at timestamptz,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now()
);
comment on table platform_problems is 'Server problems that are open now. A solved one is removed after the message about it';

grant select, insert, update, delete on platform_settings, platform_problems to auxoraship_app;
create trigger touch before update on platform_settings for each row execute function touch_updated_at();
create trigger touch before update on platform_problems for each row execute function touch_updated_at();
