-- Usage analytics: one row per installed app (anonymous random id made on the phone) and one row per
-- thing the reader did. Deliberately no foreign key to users: the log must survive account deletion
-- being a separate decision, and an install exists before anybody signs in.
create table analytics_installs (
    install_id    uuid primary key,
    first_seen_at timestamptz not null,
    last_seen_at  timestamptz not null,
    open_count    integer     not null default 0,
    platform      varchar(16),
    os_version    varchar(32),
    app_version   varchar(32),
    device_model  varchar(64),
    locale        varchar(16),
    user_id       uuid
);
create index ix_analytics_installs_last_seen on analytics_installs (last_seen_at);
create index ix_analytics_installs_first_seen on analytics_installs (first_seen_at);

create table analytics_events (
    id          bigserial primary key,
    event_id    uuid        not null,
    install_id  uuid        not null,
    session_id  uuid,
    user_id     uuid,
    name        varchar(48) not null,
    screen      varchar(48),
    props       jsonb,
    -- which launch of the app this happened in: 1 is the very first time the app was opened
    open_index  integer,
    client_time timestamptz not null,
    received_at timestamptz not null,
    constraint ux_analytics_event unique (install_id, event_id)
);
create index ix_analytics_events_name_time on analytics_events (name, received_at);
create index ix_analytics_events_install_time on analytics_events (install_id, client_time);
create index ix_analytics_events_received on analytics_events (received_at);
