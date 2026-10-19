-- Listening progress, reading library, sessions, the social graph and the audit trail.
create table audio_progress (
    user_id           uuid        not null references users (id) on delete cascade,
    book_id           uuid        not null references books (id) on delete cascade,
    track_id          uuid        references audio_tracks (id) on delete set null,
    position_ms       bigint      not null,
    completed         boolean     not null default false,
    client_updated_at timestamptz not null,
    updated_at        timestamptz not null,
    primary key (user_id, book_id),
    constraint ck_audio_progress_position check (position_ms >= 0)
);
create index ix_audio_progress_user on audio_progress (user_id, updated_at desc);

create table library_entries (
    id               uuid primary key,
    user_id          uuid        not null references users (id) on delete cascade,
    book_id          uuid        not null references books (id) on delete cascade,
    status           varchar(16) not null,
    rating           integer,
    progress_percent real,
    current_page     integer,
    created_at       timestamptz not null,
    updated_at       timestamptz not null,
    constraint ux_library_user_book unique (user_id, book_id),
    constraint ck_library_status check (status in ('WANT_TO_READ', 'READING', 'FINISHED', 'ABANDONED')),
    constraint ck_library_rating check (rating is null or rating between 0 and 5)
);
create index ix_library_book on library_entries (book_id);

create table reading_sessions (
    id         uuid primary key,
    user_id    uuid        not null references users (id) on delete cascade,
    book_id    uuid        not null references books (id) on delete cascade,
    started_at timestamptz not null,
    ended_at   timestamptz not null,
    pages_read integer     not null,
    constraint ux_reading_session unique (user_id, book_id, started_at),
    constraint ck_reading_session_pages check (pages_read >= 0)
);
create index ix_reading_sessions_user on reading_sessions (user_id, started_at desc);

create table follows (
    follower_id uuid        not null references users (id) on delete cascade,
    followee_id uuid        not null references users (id) on delete cascade,
    created_at  timestamptz not null,
    primary key (follower_id, followee_id),
    constraint ck_follows_self check (follower_id <> followee_id)
);
create index ix_follows_followee on follows (followee_id);

create table feed_events (
    id               uuid primary key,
    user_id          uuid        not null references users (id) on delete cascade,
    book_id          uuid        not null references books (id) on delete cascade,
    type             varchar(10) not null,
    progress_percent real,
    created_at       timestamptz not null,
    constraint ck_feed_type check (type in ('STARTED', 'READING', 'FINISHED'))
);
create index ix_feed_events_user on feed_events (user_id, created_at desc);

-- Security-relevant events (payments, entitlements, admin changes). Details never hold secrets.
create table audit_log (
    id          uuid primary key,
    occurred_at timestamptz  not null,
    actor_id    uuid,
    actor_type  varchar(10)  not null,
    action      varchar(60)  not null,
    entity_type varchar(40)  not null,
    entity_id   varchar(64),
    details     text
);
create index ix_audit_entity on audit_log (entity_type, entity_id);
create index ix_audit_time on audit_log (occurred_at desc);
