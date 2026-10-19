-- Accounts, roles and refresh-token sessions.
create table users (
    id                        uuid primary key,
    email                     varchar(254) not null,
    username                  varchar(20)  not null,
    password_hash             varchar(100) not null,
    display_name              varchar(40)  not null default '',
    bio                       varchar(160) not null default '',
    avatar_key                varchar(120),
    is_public                 boolean      not null default false,
    currently_reading_book_id uuid,
    enabled                   boolean      not null default true,
    created_at                timestamptz  not null,
    updated_at                timestamptz  not null
);
create unique index ux_users_email on users (lower(email));
create unique index ux_users_username on users (lower(username));

create table user_roles (
    user_id uuid        not null references users (id) on delete cascade,
    role    varchar(20) not null,
    primary key (user_id, role),
    constraint ck_user_roles_role check (role in ('USER', 'ADMIN'))
);

-- Opaque refresh tokens, stored only as SHA-256 hashes. Rotated on every use; presenting a token
-- that was already used revokes its whole family (theft detection).
create table refresh_tokens (
    id          uuid primary key,
    user_id     uuid        not null references users (id) on delete cascade,
    family_id   uuid        not null,
    token_hash  varchar(64)    not null,
    issued_at   timestamptz not null,
    expires_at  timestamptz not null,
    used_at     timestamptz,
    revoked_at  timestamptz,
    user_agent  varchar(200)
);
create unique index ux_refresh_tokens_hash on refresh_tokens (token_hash);
create index ix_refresh_tokens_user on refresh_tokens (user_id);
create index ix_refresh_tokens_family on refresh_tokens (family_id);
