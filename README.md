# Furaia

Kenya shilling e-money core. Phase 0 synthetic R1 build.

## Status

R1 synthetic is functionally complete and green in CI.

Implemented:

- Ledger core with `post_journal` as the only money-write gateway.
- Locked runtime role (`furaia_app`) with no direct DML on `journals`, `journal_lines`, `account_balances`.
- Internal transfers, collections, and payouts with idempotency and typed error handling.
- Hold lifecycle with UNKNOWN-aware expiry.
- Fake rail adapter for outbound and inbound, HMAC-signed callbacks.
- Outbox with at-least-once delivery, inbox dedup, dead-letter.
- Immutable audit hash chain.
- Reconciliation engine: observations, exact matching, exceptions, idempotent file re-ingestion.
- Daily reconciliation equation and tie-out.
- `X-Request-Id` on every response, validated if incoming.
- Rate-limit headers as advisory.
- Uniform error envelope produced by `ErrorResponder`.
- Contract tests across all implemented R1 routes.
- CI runs `migrate:fresh --seed`, `furaia:apply-grants`, Pint, PHPStan, and the full test suite on every push.

Out of scope for R1: real rail integration, FX, cross-border, rewards, credit, partner self-service, and AI authorization.

## Requirements

- PHP 8.2+ with extensions `pdo_pgsql`, `pgsql`, `bcmath`
- Composer 2
- PostgreSQL 17
- Git

## Local setup

Create the database and roles once:

    psql -U postgres -h 127.0.0.1 -d postgres
    CREATE USER furaia_migrator WITH PASSWORD 'change_me_migrator' CREATEDB;
    CREATE USER furaia_app WITH PASSWORD 'change_me_app';
    CREATE DATABASE furaia_dev OWNER furaia_migrator;
    \c furaia_dev
    CREATE EXTENSION IF NOT EXISTS pgcrypto;
    GRANT CONNECT ON DATABASE furaia_dev TO furaia_app;
    GRANT USAGE ON SCHEMA public TO furaia_app;
    \q

Configure `.env`:

    DB_CONNECTION=pgsql
    DB_HOST=127.0.0.1
    DB_PORT=5432
    DB_DATABASE=furaia_dev
    DB_USERNAME=furaia_migrator
    DB_PASSWORD=change_me_migrator
    DB_APP_USERNAME=furaia_app
    DB_APP_PASSWORD=change_me_app

Install and bootstrap:

    composer install
    php artisan key:generate
    php artisan migrate:fresh --seed
    php artisan furaia:apply-grants

## Quality gates

    ./vendor/bin/pint --test
    ./vendor/bin/phpstan analyse --memory-limit=1G
    php artisan test

## Commands

    php artisan furaia:apply-grants       Re-apply runtime grants after migrate:fresh.
    php artisan furaia:outbox-publish     Dispatch pending outbox events (one-shot).
    php artisan furaia:outbox-publish --loop
                                          Loop until interrupted.
    php artisan furaia:expire-holds       Expire stale ACTIVE holds.
    php artisan furaia:reconcile-daily    Compute the daily reconciliation equation.

## Running the synthetic rail end-to-end

1. Submit a payout:

        POST /api/v1/payouts

   Returns `202` with an operation id.

2. Dispatch the outbox:

        php artisan furaia:outbox-publish

   The FakeRailAdapter submits the instruction and moves it to `SUBMITTED`.

3. Send a signed callback:

        POST /api/v1/webhooks/fake

   HMAC-SHA256 over `timestamp.body`. Signature header `X-Fake-Signature`,
   key id `X-Fake-Signature-Kid`, timestamp `X-Fake-Timestamp`.

4. Settle or fail. PT-06 on success. PT-07 on failure.

## Invariants enforced by tests

- Every posted journal balances by currency and legal entity.
- Runtime role cannot `UPDATE` or `DELETE` posted journals or journal lines.
- Runtime role cannot write `account_balances` directly.
- Concurrent same-key requests produce a single journal.
- Concurrent distinct-key debits against a depleted balance produce exactly one success.
- Provider `UNKNOWN` outcomes block hold expiry.
- Duplicate webhook event IDs are deduplicated.
- Conflicting callbacks open `EXCEPTION` and preserve both events.
- Outbox at-least-once with inbox dedup and dead-letter after max attempts.
- Every response carries `X-Request-Id`; incoming request ids are validated.
- Every route has a contract test.

## Runtime roles

- `furaia_migrator` — owns the schema, runs migrations, owns `post_journal`.
- `furaia_app` — runtime role; no direct DML on posted ledger tables.

## Documentation

- `docs/adr/` — architecture decision records.
- `docs/runbooks/` — operational runbooks.

## Non-negotiables

- No direct edit of customer balances.
- Every monetary movement is a balanced journal.
- Every external result is authenticated, deduplicated, and reconciled.
- An ambiguous rail timeout is `UNKNOWN`.
- Money writes fail closed if ledger, idempotency, or policy is unavailable.
- No AI output can post a journal, change a limit, or approve KYC.