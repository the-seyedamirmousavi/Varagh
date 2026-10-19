# Varagh server (Spring Boot — superseded)

> **The server is now `../backend-laravel` (Laravel 12).** It has the same HTTP contract plus phone/OIDC sign-in,
> the login switch and usage analytics. This Spring Boot version is kept only as a reference and is no longer
> developed; `tools/import_books.py` here still works against the Laravel server.

Spring Boot 3.5 / Java 21, PostgreSQL, Flyway. Implements `docs/api-contract.yaml` (auth, library sync, sessions, stats, social)
plus the store: catalog, orders and verified payments, entitlements, PDF delivery, audiobooks with listening progress, admin API.
Live OpenAPI: `/v3/api-docs` and `/swagger-ui.html` (disabled under the `prod` profile).

## Run
```bash
export JAVA_HOME=<JDK 21+>            # e.g. Android Studio's jbr
export VARAGH_DB_URL=jdbc:postgresql://localhost:5432/varagh VARAGH_DB_USER=varagh VARAGH_DB_PASSWORD=...
export VARAGH_JWT_SECRET=<32+ random bytes>   # required with SPRING_PROFILES_ACTIVE=prod
export VARAGH_PUBLIC_BASE_URL=https://api.example.com   # used for callbacks and media URLs (https in prod)
export VARAGH_ADMIN_EMAIL=you@example.com VARAGH_ADMIN_PASSWORD=<12+ chars>   # creates the first admin once
./mvnw spring-boot:run
```
Dev without a payment gateway: `VARAGH_PAYMENT_SANDBOX_ENABLED=true VARAGH_PAYMENT_SANDBOX_SECRET=...` (refused under `prod`).

## Payments
Zarinpal is implemented (`VARAGH_ZARINPAL_ENABLED=true`, `VARAGH_ZARINPAL_MERCHANT_ID`, `VARAGH_ZARINPAL_CURRENCY` = IRR or IRT, matching catalog prices).
Verified only against a mocked gateway: StartPay and sandbox URLs are configurable (`varagh.payment.zarinpal.*`) and must be checked against
Zarinpal's current docs and a real merchant account before launch. Google Play Billing, Bazaar and Myket are not implemented; if the app ships
through those stores, add a `PaymentProvider` for them. Storage is the local filesystem (`VARAGH_STORAGE_ROOT`); implement `StorageService` for S3.

## Importing books
`tools/import_books.py` loads a folder of per-book directories (`NN_Slug/NN_Slug.pdf`, `assets/cover.jpg`, `quality_report.txt`) through the
admin API. It is idempotent and creates every book as an unpublished **draft**; readers see a book only after you publish it.
```bash
python tools/import_books.py --source "C:/Users/AMIR/Documents/Book/Output" --api https://api.example.com/v1     --email admin@example.com --password '...'                       # drafts only
python tools/import_books.py ... --publish 02_Great_Expectations     # publish only books you have the rights to
```
Default price is 0 (free download); use `--price` for paid books. Run it with `--dry-run` first to see the plan.

## Local data (development)
`local-data/` (git-ignored) holds a throwaway database and the uploaded files. Start the database with
`java -cp "target/test-classes;target/classes;$(cat target/cp.txt)" com.mid.varagh.server.tools.DevPostgres 54330 local-data/pg`
(`./mvnw dependency:build-classpath -Dmdep.outputFile=target/cp.txt -Dmdep.includeScope=test` creates `cp.txt`), then run the server with
`VARAGH_DB_URL=jdbc:postgresql://localhost:54330/postgres VARAGH_DB_USER=postgres VARAGH_STORAGE_ROOT=$PWD/local-data/storage`.
For a real database create a role and database first (`create role varagh login password '...'; create database varagh owner varagh;`).

## Tests
`./mvnw test` runs 59 tests (unit plus integration on embedded PostgreSQL, no Docker). For a faster loop start
`com.mid.varagh.server.tools.DevPostgres` once and add `-Dvaragh.test.jdbcUrl=jdbc:postgresql://localhost:54329/postgres?user=postgres`.
