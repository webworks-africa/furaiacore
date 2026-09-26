# Furaia

Kenya shilling e-money core. Phase 0 synthetic R1 build.

## Status

- Ledger core with `post_journal` as the only money-write gateway.
- Locked runtime role (`furaia_app`) with no direct DML on `journals`, `journal_lines`, `account_balances`.
- Internal transfer, collection, and payout flows with idempotency.
- Fake rail adapter for outbound and inbound with HMAC-signed callbacks.
- Outbox with at-least-once delivery, inbox dedup, and dead-letter.
- Immutable audit hash chain.
- 39 tests, 173 assertions.

Real rail, FX, rewards, credit, and partner platform are out of scope for R1.

## Requirements

- PHP 8.2+ with extensions: `pdo_pgsql`, `pgsql`, `bcmath`
- Composer 2
- PostgreSQL 17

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

## Running the synthetic rail end-to-end

Start the outbox worker (one-shot):

    php artisan furaia:outbox-publish

Or run it in a loop:

    php artisan furaia:outbox-publish --loop

Expire stale holds:

    php artisan furaia:expire-holds

## Invariants

- Every posted journal balances by currency and legal entity.
- Runtime role cannot UPDATE or DELETE posted journals or journal lines.
- Runtime role cannot write `account_balances` directly.
- Concurrent same-key requests produce a single journal.
- Concurrent distinct-key debits against a depleted balance produce exactly one success.
- Provider UNKNOWN outcomes block hold expiry.
- Duplicate webhook event IDs are deduplicated.
- Conflicting callbacks open `EXCEPTION` and preserve both events.
- Outbox at-least-once with inbox dedup and dead-letter after max attempts.

## Documentation

- `docs/adr/` — architecture decision records
- `docs/runbooks/` — incident runbooks (to be written as the system grows)

## Postgres roles

- `furaia_migrator` — owns schema, runs migrations, owns `post_journal`
- `furaia_app` — runtime role; no direct DML on posted ledger tables

## Non-negotiables

- No direct edit of customer balances.
- Every monetary movement is a balanced journal.
- Every external result is authenticated, deduplicated, and reconciled.
- An ambiguous rail timeout is `UNKNOWN`.
- Money writes fail closed if ledger, idempotency, or policy is unavailable.