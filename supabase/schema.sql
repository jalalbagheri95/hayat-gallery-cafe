-- Cafe Digital Menu: Supabase schema
-- Run this file once in Supabase SQL Editor using a project owner account.

create extension if not exists pgcrypto;

create table if not exists public.admin_users (
  user_id uuid primary key references auth.users(id) on delete cascade,
  email text,
  created_at timestamptz not null default now()
);

create or replace function public.is_menu_admin()
returns boolean
language sql
stable
security definer
set search_path = ''
as $$
  select exists (
    select 1
    from public.admin_users au
    where au.user_id = auth.uid()
  );
$$;

revoke all on function public.is_menu_admin() from public;
grant execute on function public.is_menu_admin() to anon, authenticated;

create table if not exists public.menu_categories (
  id uuid primary key default gen_random_uuid(),
  name_fa text not null default '',
  name_en text not null default '',
  image_url text,
  sort_order integer not null default 0,
  is_active boolean not null default true,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  constraint menu_categories_has_name check (length(trim(name_fa)) > 0 or length(trim(name_en)) > 0)
);

create table if not exists public.menu_products (
  id uuid primary key default gen_random_uuid(),
  category_id uuid references public.menu_categories(id) on delete set null,
  name_fa text not null default '',
  name_en text not null default '',
  description_fa text not null default '',
  description_en text not null default '',
  price numeric(12,2),
  image_url text,
  variants jsonb not null default '[]'::jsonb,
  is_available boolean not null default true,
  is_active boolean not null default true,
  is_featured boolean not null default false,
  sort_order integer not null default 0,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  constraint menu_products_has_name check (length(trim(name_fa)) > 0 or length(trim(name_en)) > 0),
  constraint menu_products_price_nonnegative check (price is null or price >= 0),
  constraint menu_products_variants_array check (jsonb_typeof(variants) = 'array')
);

create table if not exists public.menu_settings (
  id smallint primary key default 1 check (id = 1),
  cafe_name_fa text not null default '',
  cafe_name_en text not null default '',
  tagline_fa text not null default '',
  tagline_en text not null default '',
  address_fa text not null default '',
  address_en text not null default '',
  logo_url text not null default '/brand/logo.webp',
  hero_image_url text not null default '/brand/courtyard-hero.webp',
  hero_video_url text not null default '',
  gallery_image_1_url text not null default '/brand/gallery-coffee.webp',
  gallery_image_2_url text not null default '/brand/gallery-interior.webp',
  currency text not null default 'تومان',
  default_language text not null default 'fa' check (default_language in ('fa','en')),
  show_prices boolean not null default true,
  design jsonb not null default '{}'::jsonb,
  updated_at timestamptz not null default now()
);

-- Safe upgrades for projects that already ran an earlier version of this schema.
alter table public.menu_settings add column if not exists hero_image_url text not null default '/brand/courtyard-hero.webp';
alter table public.menu_settings add column if not exists hero_video_url text not null default '';
alter table public.menu_settings add column if not exists gallery_image_1_url text not null default '/brand/gallery-coffee.webp';
alter table public.menu_settings add column if not exists gallery_image_2_url text not null default '/brand/gallery-interior.webp';
alter table public.menu_settings add column if not exists design jsonb not null default '{}'::jsonb;

insert into public.menu_settings (id)
values (1)
on conflict (id) do nothing;
-- Seed the requested brand identity only when the matching field is still blank.
update public.menu_settings
set cafe_name_fa = coalesce(nullif(trim(cafe_name_fa), ''), 'کافه گالری حیاط حیات'),
    cafe_name_en = coalesce(nullif(trim(cafe_name_en), ''), 'Hayat Gallery Café'),
    tagline_fa = coalesce(nullif(trim(tagline_fa), ''), 'جایی برای طعم، هنر و زندگی'),
    tagline_en = coalesce(nullif(trim(tagline_en), ''), 'A place for coffee, art & life'),
    logo_url = coalesce(nullif(trim(logo_url), ''), '/brand/logo.webp')
where id = 1;

-- A single public snapshot means visitors never see half-finished edits.
create table if not exists public.public_menu (
  id smallint primary key default 1 check (id = 1),
  snapshot jsonb not null,
  published_at timestamptz not null default now(),
  published_by uuid references auth.users(id) on delete set null
);

create table if not exists public.menu_revisions (
  id uuid primary key default gen_random_uuid(),
  version bigint not null unique,
  summary text not null default '',
  snapshot jsonb not null,
  published_at timestamptz not null default now(),
  published_by uuid references auth.users(id) on delete set null
);

create index if not exists menu_products_category_sort_idx on public.menu_products(category_id, sort_order);
create index if not exists menu_categories_sort_idx on public.menu_categories(sort_order);
create index if not exists menu_revisions_published_idx on public.menu_revisions(published_at desc);

-- Keep updated_at current.
create or replace function public.set_updated_at()
returns trigger
language plpgsql
set search_path = ''
as $$
begin
  new.updated_at = now();
  return new;
end;
$$;

drop trigger if exists menu_categories_updated_at on public.menu_categories;
create trigger menu_categories_updated_at before update on public.menu_categories
for each row execute function public.set_updated_at();

drop trigger if exists menu_products_updated_at on public.menu_products;
create trigger menu_products_updated_at before update on public.menu_products
for each row execute function public.set_updated_at();

drop trigger if exists menu_settings_updated_at on public.menu_settings;
create trigger menu_settings_updated_at before update on public.menu_settings
for each row execute function public.set_updated_at();

-- Publish the current editable tables as one atomic public snapshot and save a revision.
create or replace function public.publish_menu()
returns jsonb
language plpgsql
security definer
set search_path = ''
as $$
declare
  v_settings public.menu_settings%rowtype;
  v_categories jsonb;
  v_products jsonb;
  v_snapshot jsonb;
  v_version bigint;
  v_summary text;
begin
  if not public.is_menu_admin() then
    raise exception 'not_authorized';
  end if;

  -- Serialize publishes before reading/writing the public snapshot and revision number.
  perform pg_advisory_xact_lock(hashtext('cafe-menu-publish'));

  select * into v_settings from public.menu_settings where id = 1;
  if not found then
    insert into public.menu_settings(id) values (1) returning * into v_settings;
  end if;

  select coalesce(jsonb_agg(to_jsonb(c) order by c.sort_order, c.created_at), '[]'::jsonb)
    into v_categories
    from public.menu_categories c
    where c.is_active = true;

  select coalesce(jsonb_agg(to_jsonb(p) order by p.sort_order, p.created_at), '[]'::jsonb)
    into v_products
    from public.menu_products p
    join public.menu_categories c on c.id = p.category_id and c.is_active = true
    where p.is_active = true;

  v_snapshot := jsonb_build_object(
    'settings', to_jsonb(v_settings),
    'categories', v_categories,
    'products', v_products,
    'published_at', now()
  );

  insert into public.public_menu(id, snapshot, published_at, published_by)
  values (1, v_snapshot, now(), auth.uid())
  on conflict (id) do update
    set snapshot = excluded.snapshot,
        published_at = excluded.published_at,
        published_by = excluded.published_by;

  select coalesce(max(version), 0) + 1 into v_version from public.menu_revisions;
  v_summary := jsonb_array_length(v_products)::text || ' products · ' || jsonb_array_length(v_categories)::text || ' categories';

  insert into public.menu_revisions(version, summary, snapshot, published_at, published_by)
  values (v_version, v_summary, v_snapshot, now(), auth.uid());

  return jsonb_build_object('version', v_version, 'published_at', now());
end;
$$;

revoke all on function public.publish_menu() from public;
grant execute on function public.publish_menu() to authenticated;


-- Atomically replace the editable draft from an imported backup or an older revision.
-- The public snapshot is untouched until publish_menu() is called separately.
create or replace function public.replace_menu_draft(p_snapshot jsonb)
returns void
language plpgsql
security definer
set search_path = ''
as $$
begin
  if not public.is_menu_admin() then
    raise exception 'not_authorized';
  end if;
  -- Prevent a restore/import from racing with a menu publication.
  perform pg_advisory_xact_lock(hashtext('cafe-menu-publish'));
  if p_snapshot is null or jsonb_typeof(p_snapshot) <> 'object' then
    raise exception 'invalid_snapshot';
  end if;
  if jsonb_typeof(coalesce(p_snapshot->'categories', '[]'::jsonb)) <> 'array'
     or jsonb_typeof(coalesce(p_snapshot->'products', '[]'::jsonb)) <> 'array' then
    raise exception 'invalid_snapshot_arrays';
  end if;

  update public.menu_categories set is_active = false;
  update public.menu_products set is_active = false;

  insert into public.menu_categories (id, name_fa, name_en, image_url, sort_order, is_active)
  select coalesce(x.id, gen_random_uuid()), coalesce(x.name_fa, ''), coalesce(x.name_en, ''), x.image_url,
         coalesce(x.sort_order, 0), coalesce(x.is_active, true)
  from jsonb_to_recordset(coalesce(p_snapshot->'categories', '[]'::jsonb)) as x(
    id uuid, name_fa text, name_en text, image_url text, sort_order integer, is_active boolean
  )
  on conflict (id) do update set
    name_fa = excluded.name_fa,
    name_en = excluded.name_en,
    image_url = excluded.image_url,
    sort_order = excluded.sort_order,
    is_active = excluded.is_active;

  insert into public.menu_products (
    id, category_id, name_fa, name_en, description_fa, description_en, price, image_url,
    variants, is_available, is_active, is_featured, sort_order
  )
  select coalesce(x.id, gen_random_uuid()), x.category_id, coalesce(x.name_fa, ''), coalesce(x.name_en, ''),
         coalesce(x.description_fa, ''), coalesce(x.description_en, ''), x.price, x.image_url,
         coalesce(x.variants, '[]'::jsonb), coalesce(x.is_available, true), coalesce(x.is_active, true),
         coalesce(x.is_featured, false), coalesce(x.sort_order, 0)
  from jsonb_to_recordset(coalesce(p_snapshot->'products', '[]'::jsonb)) as x(
    id uuid, category_id uuid, name_fa text, name_en text, description_fa text, description_en text,
    price numeric, image_url text, variants jsonb, is_available boolean, is_active boolean,
    is_featured boolean, sort_order integer
  )
  on conflict (id) do update set
    category_id = excluded.category_id,
    name_fa = excluded.name_fa,
    name_en = excluded.name_en,
    description_fa = excluded.description_fa,
    description_en = excluded.description_en,
    price = excluded.price,
    image_url = excluded.image_url,
    variants = excluded.variants,
    is_available = excluded.is_available,
    is_active = excluded.is_active,
    is_featured = excluded.is_featured,
    sort_order = excluded.sort_order;

  insert into public.menu_settings (
    id, cafe_name_fa, cafe_name_en, tagline_fa, tagline_en, address_fa, address_en,
    logo_url, hero_image_url, hero_video_url, gallery_image_1_url, gallery_image_2_url,
    currency, default_language, show_prices, design
  ) values (
    1,
    coalesce(p_snapshot->'settings'->>'cafe_name_fa', 'کافه گالری حیاط حیات'),
    coalesce(p_snapshot->'settings'->>'cafe_name_en', 'Hayat Gallery Café'),
    coalesce(p_snapshot->'settings'->>'tagline_fa', ''),
    coalesce(p_snapshot->'settings'->>'tagline_en', ''),
    coalesce(p_snapshot->'settings'->>'address_fa', ''),
    coalesce(p_snapshot->'settings'->>'address_en', ''),
    coalesce(p_snapshot->'settings'->>'logo_url', '/brand/logo.webp'),
    coalesce(p_snapshot->'settings'->>'hero_image_url', '/brand/courtyard-hero.webp'),
    coalesce(p_snapshot->'settings'->>'hero_video_url', ''),
    coalesce(p_snapshot->'settings'->>'gallery_image_1_url', '/brand/gallery-coffee.webp'),
    coalesce(p_snapshot->'settings'->>'gallery_image_2_url', '/brand/gallery-interior.webp'),
    coalesce(p_snapshot->'settings'->>'currency', 'تومان'),
    case when p_snapshot->'settings'->>'default_language' in ('fa','en') then p_snapshot->'settings'->>'default_language' else 'fa' end,
    coalesce((p_snapshot->'settings'->>'show_prices')::boolean, true),
    coalesce(p_snapshot->'settings'->'design', '{}'::jsonb)
  )
  on conflict (id) do update set
    cafe_name_fa = excluded.cafe_name_fa,
    cafe_name_en = excluded.cafe_name_en,
    tagline_fa = excluded.tagline_fa,
    tagline_en = excluded.tagline_en,
    address_fa = excluded.address_fa,
    address_en = excluded.address_en,
    logo_url = excluded.logo_url,
    hero_image_url = excluded.hero_image_url,
    hero_video_url = excluded.hero_video_url,
    gallery_image_1_url = excluded.gallery_image_1_url,
    gallery_image_2_url = excluded.gallery_image_2_url,
    currency = excluded.currency,
    default_language = excluded.default_language,
    show_prices = excluded.show_prices,
    design = excluded.design;
end;
$$;

revoke all on function public.replace_menu_draft(jsonb) from public;
grant execute on function public.replace_menu_draft(jsonb) to authenticated;

-- Row Level Security
alter table public.admin_users enable row level security;
alter table public.menu_categories enable row level security;
alter table public.menu_products enable row level security;
alter table public.menu_settings enable row level security;
alter table public.public_menu enable row level security;
alter table public.menu_revisions enable row level security;

drop policy if exists "Admins can read their own admin record" on public.admin_users;
create policy "Admins can read their own admin record" on public.admin_users
for select to authenticated using (user_id = auth.uid());

drop policy if exists "Admins manage categories" on public.menu_categories;
create policy "Admins manage categories" on public.menu_categories
for all to authenticated using (public.is_menu_admin()) with check (public.is_menu_admin());

drop policy if exists "Admins manage products" on public.menu_products;
create policy "Admins manage products" on public.menu_products
for all to authenticated using (public.is_menu_admin()) with check (public.is_menu_admin());

drop policy if exists "Admins manage settings" on public.menu_settings;
create policy "Admins manage settings" on public.menu_settings
for all to authenticated using (public.is_menu_admin()) with check (public.is_menu_admin());

drop policy if exists "Public can read published menu snapshot" on public.public_menu;
create policy "Public can read published menu snapshot" on public.public_menu
for select to anon, authenticated using (true);

drop policy if exists "Admins can read revisions" on public.menu_revisions;
create policy "Admins can read revisions" on public.menu_revisions
for select to authenticated using (public.is_menu_admin());

-- Public image bucket. Admin-only writes; visitors may read published images.
insert into storage.buckets (id, name, public, file_size_limit, allowed_mime_types)
values ('menu-images', 'menu-images', true, 52428800, array['image/jpeg','image/png','image/webp','image/avif','video/mp4','video/webm','font/woff2','font/woff','font/ttf','font/otf','application/font-woff','application/x-font-ttf'])
on conflict (id) do update set public = true, file_size_limit = 52428800,
  allowed_mime_types = array['image/jpeg','image/png','image/webp','image/avif','video/mp4','video/webm','font/woff2','font/woff','font/ttf','font/otf','application/font-woff','application/x-font-ttf'];

drop policy if exists "Public can view menu images" on storage.objects;
create policy "Public can view menu images" on storage.objects
for select to anon, authenticated using (bucket_id = 'menu-images');

drop policy if exists "Admins can upload menu images" on storage.objects;
create policy "Admins can upload menu images" on storage.objects
for insert to authenticated with check (bucket_id = 'menu-images' and public.is_menu_admin());

drop policy if exists "Admins can update menu images" on storage.objects;
create policy "Admins can update menu images" on storage.objects
for update to authenticated using (bucket_id = 'menu-images' and public.is_menu_admin())
with check (bucket_id = 'menu-images' and public.is_menu_admin());

drop policy if exists "Admins can delete menu images" on storage.objects;
create policy "Admins can delete menu images" on storage.objects
for delete to authenticated using (bucket_id = 'menu-images' and public.is_menu_admin());

-- Explicit table grants; RLS policies remain the actual access boundary.
grant usage on schema public to anon, authenticated;
grant select on public.public_menu to anon, authenticated;
grant select on public.admin_users to authenticated;
grant select, insert, update, delete on public.menu_categories, public.menu_products, public.menu_settings to authenticated;
grant select on public.menu_revisions to authenticated;
