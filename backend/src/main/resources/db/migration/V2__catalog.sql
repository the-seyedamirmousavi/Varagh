-- Shared catalog. origin = CATALOG rows are curated and sold; COMMUNITY rows are metadata created
-- by readers adding books to their library (docs/api-contract.yaml) and are never sold or listed in the store.
create table books (
    id                      uuid primary key,
    origin                  varchar(12)  not null,
    title                   varchar(300) not null,
    author                  varchar(200),
    normalized_key          varchar(520) not null,
    description             text,
    language                varchar(8)   not null default 'fa',
    page_count              integer,
    status                  varchar(12)  not null,
    price_amount            bigint       not null default 0,
    price_currency          varchar(3)   not null default 'IRR',
    audiobook_enabled       boolean      not null default false,
    audio_track_count       integer      not null default 0,
    audio_total_duration_ms bigint       not null default 0,
    has_pdf                 boolean      not null default false,
    has_cover               boolean      not null default false,
    cover_version           integer      not null default 0,
    content_version         integer      not null default 0,
    featured                boolean      not null default false,
    published_at            timestamptz,
    created_at              timestamptz  not null,
    updated_at              timestamptz  not null,
    version                 bigint       not null default 0,
    constraint ck_books_origin check (origin in ('CATALOG', 'COMMUNITY')),
    constraint ck_books_status check (status in ('DRAFT', 'PUBLISHED', 'ARCHIVED')),
    constraint ck_books_price check (price_amount >= 0)
);
create index ix_books_store on books (origin, status, published_at desc);
create index ix_books_normalized_key on books (normalized_key);
create index ix_books_title_lower on books (lower(title));

alter table users
    add constraint fk_users_currently_reading foreign key (currently_reading_book_id)
        references books (id) on delete set null;

create table categories (
    id         uuid primary key,
    slug       varchar(60) not null unique,
    name_fa    varchar(80) not null,
    name_en    varchar(80) not null,
    sort_order integer     not null default 0
);

create table book_categories (
    book_id     uuid not null references books (id) on delete cascade,
    category_id uuid not null references categories (id) on delete restrict,
    primary key (book_id, category_id)
);
create index ix_book_categories_category on book_categories (category_id);

create table book_tags (
    book_id uuid        not null references books (id) on delete cascade,
    tag     varchar(40) not null,
    primary key (book_id, tag)
);

-- Binary content lives in the storage backend (filesystem/object store); only opaque keys are stored here.
create table book_assets (
    id            uuid primary key,
    book_id       uuid         not null references books (id) on delete cascade,
    kind          varchar(10)  not null,
    storage_key   varchar(120) not null,
    content_type  varchar(80)  not null,
    size_bytes    bigint       not null,
    sha256        varchar(64)     not null,
    version       integer      not null,
    active        boolean      not null default true,
    created_at    timestamptz  not null,
    constraint ck_book_assets_kind check (kind in ('PDF', 'COVER'))
);
create unique index ux_book_assets_active on book_assets (book_id, kind) where active;
create index ix_book_assets_book on book_assets (book_id);

create table audio_tracks (
    id           uuid primary key,
    book_id      uuid         not null references books (id) on delete cascade,
    position     integer      not null,
    title        varchar(200) not null,
    storage_key  varchar(120) not null,
    content_type varchar(80)  not null,
    size_bytes   bigint       not null,
    sha256       varchar(64)     not null,
    duration_ms  bigint       not null,
    created_at   timestamptz  not null,
    constraint ck_audio_tracks_duration check (duration_ms > 0),
    constraint ux_audio_tracks_position unique (book_id, position) deferrable initially deferred
);
create index ix_audio_tracks_book on audio_tracks (book_id);

create table audio_chapters (
    id       uuid primary key,
    track_id uuid         not null references audio_tracks (id) on delete cascade,
    position integer      not null,
    title    varchar(200) not null,
    start_ms bigint       not null,
    constraint ck_audio_chapters_start check (start_ms >= 0),
    constraint ux_audio_chapters_position unique (track_id, position) deferrable initially deferred
);
