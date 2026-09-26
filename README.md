# Furaia

Kenya KES financial core. Phase 0 synthetic R1.

## Local setup

Requirements:
- PHP 8.2+ with `pdo_pgsql`, `pgsql`, `bcmath`
- Composer 2
- PostgreSQL 17

## Database

Create the database and roles once (see docs/setup.md).

After every `php artisan migrate:fresh --seed`:

    php artisan furaia:apply-grants

## Quality gates

    .\vendor\bin\pint
    .\vendor\bin\pint --test
    .\vendor\bin\phpstan analyse --memory-limit=1G
    php artisan test

## Invariants

Ledger invariants L01–L05, concurrency I01/C01, and outbox/audit assertions are
in `tests/Feature/`. Money writes go only through `post_journal`.