-- Sign-in by mobile number (SMS code) and by OpenID Connect. Accounts created that way have neither a
-- password nor necessarily an e-mail address, so both columns become optional. The unique indexes on
-- lower(email) and lower(username) already allow any number of NULLs.
alter table users alter column email drop not null;
alter table users alter column password_hash drop not null;
alter table users add column phone varchar(20);
create unique index ux_users_phone on users (phone) where phone is not null;

-- A sign-in at an OpenID Connect provider: (issuer-scoped provider id, "sub" claim) identifies one reader.
create table auth_identities (
    id         uuid primary key,
    user_id    uuid         not null references users (id) on delete cascade,
    provider   varchar(40)  not null,
    subject    varchar(255) not null,
    email      varchar(254),
    created_at timestamptz  not null,
    constraint ux_auth_identity unique (provider, subject)
);
create index ix_auth_identities_user on auth_identities (user_id);

-- One SMS code. Only an HMAC of the code is stored; attempts are counted so a code cannot be guessed.
create table otp_challenges (
    id          uuid primary key,
    phone       varchar(20) not null,
    code_hash   varchar(64) not null,
    created_at  timestamptz not null,
    expires_at  timestamptz not null,
    attempts    integer     not null default 0,
    consumed_at timestamptz,
    client_ip   varchar(64)
);
create index ix_otp_challenges_phone on otp_challenges (phone, created_at desc);
