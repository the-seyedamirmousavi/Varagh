-- Orders, payment transactions and purchase entitlements.
create table orders (
    id               uuid primary key,
    user_id          uuid        not null references users (id) on delete restrict,
    book_id          uuid        not null references books (id) on delete restrict,
    status           varchar(20) not null,
    amount           bigint      not null,
    currency         varchar(3)  not null,
    idempotency_key  varchar(80),
    created_at       timestamptz not null,
    updated_at       timestamptz not null,
    paid_at          timestamptz,
    expires_at       timestamptz not null,
    version          bigint      not null default 0,
    constraint ck_orders_status check (status in
        ('PENDING', 'PAID', 'FAILED', 'CANCELLED', 'EXPIRED', 'REFUNDED', 'DISPUTED')),
    constraint ck_orders_amount check (amount >= 0)
);
create unique index ux_orders_user_idempotency on orders (user_id, idempotency_key) where idempotency_key is not null;
-- A reader has at most one open order per book; repeated "buy" taps reuse it.
create unique index ux_orders_one_open on orders (user_id, book_id) where status = 'PENDING';
create index ix_orders_user on orders (user_id, created_at desc);
create index ix_orders_book on orders (book_id);

create table payment_transactions (
    id                  uuid primary key,
    order_id            uuid         not null references orders (id) on delete restrict,
    provider            varchar(30)  not null,
    status              varchar(20)  not null,
    provider_reference  varchar(120) not null,
    provider_payment_id varchar(120),
    amount              bigint       not null,
    currency            varchar(3)   not null,
    failure_reason      varchar(200),
    created_at          timestamptz  not null,
    updated_at          timestamptz  not null,
    verified_at         timestamptz,
    version             bigint       not null default 0,
    constraint ck_payment_status check (status in
        ('INITIATED', 'SUCCEEDED', 'FAILED', 'CANCELLED', 'REFUNDED', 'DISPUTED'))
);
-- The gateway reference identifies exactly one transaction; one gateway payment can fund only one order.
create unique index ux_payment_provider_reference on payment_transactions (provider, provider_reference);
create unique index ux_payment_provider_payment_id on payment_transactions (provider, provider_payment_id)
    where provider_payment_id is not null;
create index ix_payment_order on payment_transactions (order_id);

create table entitlements (
    id            uuid primary key,
    user_id       uuid         not null references users (id) on delete restrict,
    book_id       uuid         not null references books (id) on delete restrict,
    order_id      uuid         references orders (id) on delete set null,
    source        varchar(20)  not null,
    status        varchar(10)  not null,
    granted_at    timestamptz  not null,
    revoked_at    timestamptz,
    revoke_reason varchar(200),
    constraint ck_entitlements_source check (source in ('PURCHASE', 'FREE', 'ADMIN_GRANT')),
    constraint ck_entitlements_status check (status in ('ACTIVE', 'REVOKED')),
    constraint ux_entitlements_user_book unique (user_id, book_id)
);
create index ix_entitlements_user on entitlements (user_id, status);
