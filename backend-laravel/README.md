# Varagh server (Laravel 12)

The backend of the Varagh (ورق) reading app: book catalog, free and paid downloads, purchases with
server-side payment verification, entitlements, protected PDF/audio delivery, sign-in (phone + SMS,
OpenID Connect, e-mail), library/social sync, usage analytics and an admin API.

It replaces the earlier Spring Boot server in `../backend`; the HTTP contract (paths, JSON shapes, error
codes) is the same, so the Android app and `../backend/tools/import_books.py` work unchanged.

- PHP 8.2+ (developed on 8.4), Laravel 12, `firebase/php-jwt`. No other runtime packages.
- Database: **PostgreSQL** in production; SQLite for development and tests.
- Files (PDF, audio, covers) live on the server's disk under `VARAGH_STORAGE_ROOT`, never in the database.

## Run it locally

```powershell
cd backend-laravel
composer install            # on networks where packagist.org is blocked, see "Composer mirror" below
copy .env.example .env      # then: php artisan key:generate
.\serve-local.ps1           # migrates the SQLite database and serves http://0.0.0.0:8080
php artisan varagh:bootstrap-admin admin@varagh.local "a-long-admin-password"
python ..\backend\tools\import_books.py --source "C:\path\to\Output" --api http://localhost:8080/v1 `
    --email admin@varagh.local --password "a-long-admin-password" --publish 01_Some_Book,02_Other_Book
```

Tests: `composer test` (SQLite in memory). Against PostgreSQL:
`DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_DATABASE=varagh_test DB_USERNAME=postgres vendor/bin/phpunit`.

## Publishing the Android download

In Varagh Studio, open **انتشار اندروید**, select the signed release APK, and click
**انتشار روی سایت ورق**. Use a higher Android version code for each new release.
Studio verifies the official APK signature and sends the file to its configured Varagh server.
The website's download button and QR code always use `/download/varagh.apk` on that server.

Configure the Studio developer token and deployment signing key before publishing.
Studio reads `~/.varagh-studio/deployment/deploy-private.pem` and Laravel uses the matching
`storage/app/deploy-public.pem`. Keep the server's storage between deployments. Use
`/download/varagh.json` to check the current version on the site.

## Uploading books (admin API)

There is no admin web panel yet; the admin API is complete and is what `import_books.py` uses:

| Action | Request |
| --- | --- |
| create a book (draft) | `POST /v1/admin/books` `{title, author, description, language, pageCount, priceAmount, priceCurrency, categories[], tags[]}` |
| upload / replace the PDF | `POST /v1/admin/books/{id}/content` (multipart field `file`) |
| cover image | `POST /v1/admin/books/{id}/cover` (multipart `file`, JPEG/PNG/WebP) |
| audio track | `POST /v1/admin/books/{id}/audio/tracks` (multipart `file`, `title`, `durationMs`, optional `position`, `chapters`) |
| publish / unpublish / archive | `POST /v1/admin/books/{id}/publish` · `/unpublish` · `/archive` |
| price 0 = free | `priceAmount: 0` — free books can be downloaded without an account while `VARAGH_LOGIN_REQUIRED=false` |

Every route needs `Authorization: Bearer <admin access token>` (`POST /v1/auth/login`). Readers cannot upload
books: the endpoints above require the `ADMIN` role, and nothing else in the API accepts book files.
Files are identified by their content (magic bytes), size-limited, and stored under random keys.

## Admin panel (`/admin`)

A Persian, right-to-left web panel for everything the admin API does. Sign in at `http://localhost:8080/admin`
with an administrator account (`php artisan varagh:bootstrap-admin`; locally `admin@varagh.local`).

- **Books**: full create/edit form (title, author, description, language, pages, price and currency, categories,
  tags, featured), PDF and cover upload/replace/remove, audiobook tracks (upload, chapters, order, delete),
  publish / unpublish / archive / delete, and **bulk pricing** (fixed price, free, or +/- percent on the ticked books).
- **Automatic add**: pick many PDFs, or give a folder on the server; title/author/page count are read from each
  PDF, covers next to the PDF are picked up, duplicates (same SHA-256) are skipped, and prices/categories/"publish"
  apply to the whole batch. Same thing from the shell: `php artisan varagh:import-folder <folder> --price=0 --publish`.
- **Closing a reader's access by hand**: *Users → کتاب‌ها و دسترسی* shows every book a reader has, with **«بستن دسترسی»**
  (blocked: no reading, no buying and no re-claiming until you press «باز کردن دسترسی»; works for free books too) and
  the same buttons per reader on each book's page. API: `POST/DELETE /v1/admin/users/{id}/entitlements/{bookId}/block`,
  `GET /v1/admin/users/{id}/entitlements`, `GET /v1/admin/books/{id}/access`. A refund, in contrast, only revokes
  (a new purchase undoes it). Readers who download free books without an account have no identity to block: to close
  a free book for everyone, unpublish it.
- **Categories**, **orders** (filter, refund), **manual access** (give or take a book from a reader),
  **users** (disable, give/take the admin role), **analytics** (+ CSV download).

**Covers:** a book added without a cover (form, API, import) gets a generated one automatically — a dark colour
gradient with soft translucent circles, different for every book, made in pure PHP (no GD needed). It is only a
placeholder: uploading a real cover replaces it, publishing never overwrites an uploaded one, and the book page has a
*ساخت جلد تصادفی* button (`POST /v1/admin/books/{id}/cover/generate`) that rolls a new picture. Switch off with
`VARAGH_AUTO_COVER=false`.

The same operations are available as JSON for scripts: `POST /v1/admin/books/import` (multipart `files[]`),
`POST /v1/admin/books/import-folder`, `POST /v1/admin/books/prices`, `GET /v1/admin/users`,
`PATCH /v1/admin/users/{id}`, next to the existing `/v1/admin/books/*` endpoints.

## Discounts with conditions

*Panel → تخفیف‌ها* (or through the MCP server below). A discount says **how much** (1-100 %, 100 = free), **on what**
(all paid books, some categories, some books), **for whom** (everybody, or the first N installations of the app counted
from the start, optionally only for N days after each one installed), **how many people** (the first N who use it) and
**when** (start, optional end; Tehran time). The largest running discount wins.

- The app sends `X-Install-Id` (its anonymous installation id) with every request; without accounts that is "a person".
  The store then shows `price` (what this reader pays), `originalPrice` and `discount` {name, occasion, percent, endsAt}.
- A book that becomes free for a reader can be downloaded without an account, and the download counts as a use of the
  discount; orders are priced with the discount (`orders.discount_id`, `original_amount`) and paying counts as a use.
- In this app version readers cannot pay, so only 100 % discounts reach them; smaller ones show a lower price and "coming soon".
- Installation ids are chosen by the phone: they identify, they do not prove. Someone who reinstalls is a new installation.

## MCP server for the developer (Claude Code)

`POST /v1/mcp` speaks the Model Context Protocol (JSON-RPC 2.0, Streamable HTTP answered as JSON, no sessions). Make a
token in *Panel → توسعه‌دهنده (MCP)* (admins only, shown once, stored as a hash, revocable, dies with the owner's admin
role) and add it to Claude Code:

```
claude mcp add --transport http varagh https://<your-site>/v1/mcp --scope user --header "Authorization: Bearer vrg_..."
```

Tools: `store_overview`, `list_categories`, `search_books`, `list_discounts`, `preview_discount`, `create_discount`,
`update_discount`, `set_discount_active`, `delete_discount`, `discount_uses`, `usage_summary`. The server's instructions
tell the model to preview first and create only after you agree; then you can say things like «به مناسبت شب یلدا
کتاب‌های انگیزشی را برای ۱۰۰ نفر اول رایگان کن». Everything it does is in the audit log (`via=MCP`).

## Sign-in (and the switch to turn it off)

| Setting | Default | Meaning |
| --- | --- | --- |
| `VARAGH_LOGIN_REQUIRED` | `false` | `false`: anyone may browse and download **free** books without an account (version 1). Paid books, purchases, library sync and social features always need one. |
| `VARAGH_LOGIN_PHONE` | `true` | sign-in with a mobile number and an SMS code |
| `VARAGH_LOGIN_OIDC` | `true` | OpenID Connect (Google, Microsoft, Apple, Keycloak, …) |
| `VARAGH_LOGIN_PASSWORD` | `true` | e-mail + password |

`GET /v1/config` (public, no token) tells the app which of these are on; the app reads it at start.

- **Phone**: `POST /v1/auth/phone/request {phone}` → SMS code; `POST /v1/auth/phone/verify {phone, code}` →
  tokens (the account is created on first use). Codes are 6 digits, valid 2 minutes, 5 attempts, 60 s between
  requests, 10 per number per day; stored only as an HMAC. `VARAGH_SMS_PROVIDER=LOG` prints codes to
  `storage/logs/laravel.log` (development); `SMSIR` (sms.ir) sends real SMS and needs `VARAGH_SMSIR_API_KEY`,
  `VARAGH_SMSIR_TEMPLATE_ID` (the numeric id of an approved *verify* template whose text carries `#CODE#`) and
  `VARAGH_SMS_PEPPER`; `KAVENEGAR` is the alternative (`VARAGH_KAVENEGAR_API_KEY`, `VARAGH_KAVENEGAR_TEMPLATE`).
  *Both clients follow the providers' public documentation and are tested against a mocked gateway;
  neither has been run against a live account — send one real code with your key before launch.*
- **OpenID Connect**: `POST /v1/auth/oidc {provider, idToken, nonce?}`. The app signs the reader in at the
  provider and sends the ID token; the server verifies signature (keys discovered from the issuer), issuer,
  expiry, audience, verified e-mail and nonce. Configure providers as JSON:
  `VARAGH_OIDC_PROVIDERS=[{"id":"google","name":"Google","issuer":"https://accounts.google.com","client_ids":["<android/web client id>"]}]`.
  A verified e-mail joins an existing account with the same address; unverified e-mails never do.
  *Needs a real client id from the provider; untested against live providers.*

## Usage analytics

The app sends small batches of events (`POST /v1/analytics/events`, anonymous install id, retries are safe)
and the admin reads them:

- `GET /v1/admin/analytics/summary?days=30` — installs, active users (1/7/30 days), **how many times the app
  was opened** (distribution and average), what new readers did in their **first launch**, top screens,
  searches, books added/opened/downloaded, genres, daily activity.
- `GET /v1/admin/analytics/flow?days=30` — **screen behaviour**: visits per screen (and per phone, with the
  maximum one phone reached), average time on each screen, bottom-bar tab taps, the most common from→to moves,
  how many phones visited a screen 1 / 2-3 / 4-10 / 11-30 / 31+ times, and foreground/background durations.
- `GET /v1/admin/analytics/reading?days=30[&installId=]` — **reading time per day**: minutes, sessions and pages per
  day (every day listed) and per device (total, active days, average per active day). Each `reading_session` event
  is added to its device's row for the day, and a session that runs past midnight is split between the two days.
  Days are counted in `VARAGH_ANALYTICS_TIMEZONE` (default `Asia/Tehran`). `GET .../reading.csv` is every device and day.
- `GET /v1/admin/analytics/installs` — every installation with its open count.
- `GET /v1/admin/analytics/installs/{installId}` — one phone: visits per screen, tab taps, event kinds, and its
  whole timeline launch by launch.
- `GET /v1/admin/analytics/events?installId=&name=&from=&to=&firstLaunchOnly=` — the raw log.
- `GET /v1/admin/analytics/export.csv` — the full log for a spreadsheet or pandas (formula-safe, UTF-8 BOM).

The app records, besides launches: every `screen_view` (with `from`, `visit` = nth time in this launch,
`prev_seconds` on the screen it left), `tab_select`, `app_background`/`app_foreground`, store searches and filters,
filter-panel toggles, book opens/downloads, reading sessions. The panel shows all of it under *آمار و رفتار کاربران*
(overview, screens and flow, each phone with its timeline, raw events).

It is personal data: `VARAGH_ANALYTICS_ENABLED=false` switches it off, `VARAGH_ANALYTICS_RETENTION_DAYS`
(365) deletes old events nightly, and `DELETE /v1/analytics/installs/{installId}` erases one phone's data
(the app calls it when the reader opts out). Disclose it in your privacy policy.

## Hosting: the short way (MySQL, nothing to install)

`python backend-laravel/deploy/build-package.py` builds `dist/varagh-backend.zip` (production dependencies included, no
tests or local files). On the host: upload and unzip, make the site's root the `public` folder (or leave it: the
`.htaccess` next to it forwards to `public`), rename `.env.example` to `.env` and write **only** `DB_USERNAME` and
`DB_PASSWORD` (plus `DB_DATABASE` if the database is not named like the user). Open `/admin`. That is the whole setup:

- the keys are generated on the first request (`storage/app/secrets.json`, keep a backup),
- the tables are created automatically (`VARAGH_AUTO_MIGRATE=false` to turn it off) and updated the same way after an upload,
- the first administrator is created on the `/admin` page (proof: the database password),
- the site address is taken from the request (`VARAGH_PUBLIC_BASE_URL` only if you need to pin it),
- scheduled work (order expiry, payment checks, purging) runs after ordinary requests, no cron needed
  (`VARAGH_INTERNAL_CRON=false` if you set up a real cron).

Works on MySQL 5.7+/8, MariaDB 10.3+, PostgreSQL 14+ and SQLite; the test suite passes on SQLite and MySQL 8.4
(`DB_CONNECTION=mysql DB_HOST=... vendor/bin/phpunit`). Needs PHP 8.2+. Persian instructions for the host owner are in
`deploy/README-DEPLOY.md` (inside the package as `README-DEPLOY.md`).

## Production

1. PHP 8.2+ with `pdo_pgsql`, `mbstring`, `intl`, `openssl`, `fileinfo`; PostgreSQL 14+; HTTPS in front.
2. `composer install --no-dev --optimize-autoloader`, `php artisan key:generate`, `php artisan migrate --force`,
   `php artisan config:cache route:cache`.
3. `.env`: `APP_ENV=production`, `APP_DEBUG=false`, `DB_CONNECTION=pgsql …`, `VARAGH_PUBLIC_BASE_URL=https://api.example.ir`,
   `VARAGH_JWT_SECRET` (≥ 32 random bytes), `VARAGH_STORAGE_ROOT` (outside the web root, backed up),
   SMS/OIDC/payment settings. The server **refuses to boot** in production with the sandbox gateway on, a
   non-HTTPS base URL, phone sign-in without a real SMS gateway/pepper, or a weak admin password.
4. Scheduler (expires unpaid orders, re-verifies lost payments, nightly purge): add to cron
   `* * * * * php /path/to/artisan schedule:run`.
5. Web server: document root `public/`. Raise the PHP upload limits to your largest book, e.g. in `php.ini`
   `upload_max_filesize=600M`, `post_max_size=620M`, `memory_limit=256M`, `max_execution_time=300`, and the same
   `client_max_body_size` in nginx. Books are streamed from disk in ranges; nothing is loaded into memory.
6. Payments: set `VARAGH_ZARINPAL_MERCHANT_ID` (Zarinpal switches itself on; `VARAGH_ZARINPAL_ENABLED=false` forces it off), then turn on the bank gateway in the panel («ورود و پرداخت»); keep
   `VARAGH_PAYMENT_SANDBOX_ENABLED=false`. Success is only ever decided by the server asking the gateway
   (never by the app or the browser redirect); the amount comes from the server-side price.
7. First administrator: `php artisan varagh:bootstrap-admin <email> <password>` (or the `VARAGH_ADMIN_*` variables).

### Composer mirror (Iran / blocked networks)

If `repo.packagist.org` is unreachable, add a mirror to `composer.json`, e.g.
`"repositories": {"packagist.org": false, "aliyun": {"type": "composer", "url": "https://mirrors.aliyun.com/composer/"}}`
(this repository is already configured that way). Mirrors can lag: `composer.json` pins `symfony/console ~7.3`
and `phpunit ~11.1` because newer releases were not yet available on the mirror used.

## Security notes

- Access tokens: HS256 JWT, 15 minutes. Refresh tokens: opaque, hashed (SHA-256) at rest, rotated on every
  use; presenting an already-used token revokes the whole session family.
- Passwords: bcrypt over a SHA-256 prehash (no 72-byte truncation). Unknown e-mail and wrong password are
  indistinguishable (same response, comparable time).
- Authorization is by token subject only; ids in bodies/headers are never trusted. Another reader's order is
  reported as missing (404), not forbidden.
- Rate limits: auth/SMS (per IP), purchases (per reader), gateway callbacks, analytics. In-memory per instance:
  put a shared limiter in front when running several instances.
- Locks (`SELECT … FOR UPDATE`) make payment settlement idempotent on PostgreSQL; SQLite (tests) has none.

## Layout

`app/Services/*` hold the logic (Identity, Catalog, Commerce + Payment providers, Media, Activity, Admin,
Analytics, Storage, Sms); `app/Http/Controllers/*` are thin; `routes/api.php` lists every endpoint (also
`php artisan route:list`); `tests/` mirrors the old Spring suite plus the new login and analytics tests.
