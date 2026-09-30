# ADR-011: Upgrade to Laravel 12 on PHP 8.2

Date: 2026-09-30
Status: Implemented and locally verified; CI verification pending

## Context

The inspected lock contains Laravel 11.56.1, Collision 8.5.0, PHPUnit
10.5.65, Carbon 3.14.1, Larastan 3.12.2 and Ignition 2.12.0. Local
Batch 02 acceptance passed with 285 tests and 908 assertions, no skips,
Pint and PHPStan; the user confirmed green CI. Laravel 11 advisory
acceptance in ADR-008 is historical evidence, not an upgrade substitute.

The official Laravel 12 upgrade guide recommends PHPUnit 11 and requires
Carbon 3. It changes HasUuids model generation to UUIDv7. The existing
Carbon lock is already on version 3. Larastan and Ignition permit Laravel
12. Collision 8.5 is incompatible with Laravel 12; Collision 8.9.5 permits
it and requires PHPUnit at least 11.5.50.

## Decision

- Require laravel/framework ^12.69.3, nunomaduro/collision ^8.9.5,
  and phpunit/phpunit ^11.5.50. Laravel 13 is outside this batch.
- Keep PHP ^8.2 and resolve Composer's PHP platform as 8.2.26, matching
  the verified local runtime. This platform setting is a dependency
  compatibility target, not a recommendation against PHP security updates.
- Preserve the deliberate AWS SDK 3.372.0 pin from ADR-007. Preserve
  existing dependency constraints unless resolution or testing demonstrates
  that a related change is necessary.
- Use a targeted Composer update with all dependencies and minimal changes.
  Generate the complete new lock using Composer; never manually fabricate it.
- Keep model HasUuids traits. Laravel 12 generates UUIDv7 for model-assigned
  IDs. Existing identifiers, explicitly supplied IDs and PostgreSQL posting
  identifiers are not rewritten. Tests check representative account and
  operation ID generation; existing ownership and transaction tests cover
  persisted behavior.
- Leave the test base bootstrap unchanged initially. Change it only if actual
  upgraded runtime results require a compatibility correction. Preserve
  Mockery teardown and all existing assertions.
- Make composer audit --locked blocking in CI. Check actual platform
  requirements. Explicitly run PHPUnit with --fail-on-skipped and retain the
  existing skip-failure extension and real PostgreSQL/Redis CI services.

## Inspected upgrade surfaces

A source search found no uses of Concurrency::run, Schema table-listing
inspection methods, Storage disk calls, mergeIfMissing or Carbon diffIn
methods in app/database/tests. Explicit filesystem config remains present.
Models do use HasUuids. Container resolution, validation, route contracts,
console commands and the PHPUnit skip subscriber still need runtime
verification under the resolved dependencies. A source search is not proof
that no behavior can change.

## Acceptance

1. Targeted dependency resolution succeeds on PHP 8.2 without ignoring
   platform requirements or disabling security blocking.
2. Record the exact installed versions and review composer.lock changes.
3. composer audit --locked reports no advisories; investigate any failure.
   No new blanket acceptance or suppression is introduced by this ADR.
4. Focused UUID, ledger, transaction, HTTP contract and governance tests pass;
   then Pint and PHPStan, then the full suite without skipped integration tests.
5. composer install reproduces the lock and CI passes with real Redis.
6. Update status only after evidence arrives. No staging deployment,
   infrastructure creation, notification sends or live-money enabling is
   authorized by this batch.

## Sources

- https://laravel.com/framework/docs/12.x/upgrade
- https://github.com/laravel/framework/releases/tag/v12.69.3
- https://packagist.org/packages/nunomaduro/collision

## Verification status

Local results supplied on 2026-09-30:

- Composer validation passed with the existing deliberate AWS exact-pin warning.
- Actual platform requirements passed on PHP 8.2.26.
- composer audit --locked found no advisories and exited 0.
- Resolved Laravel 12.69.3, Collision 8.9.5 and PHPUnit 11.5.56.
- Focused tests: 20 tests, 100 assertions; governance: 147 tests, 432 assertions.
- Full suite: 287 tests, 912 assertions, zero skips; exit code 0.
- Pint: 324 files passed; PHPStan: no errors; git diff --check passed.

The user-generated lock was reviewed against the original. Package version
changes are the framework, Collision, PHPUnit and its related dependency
family, plus added side-effects-detector and PHP 8.4 polyfill. Carbon,
Larastan, Ignition and brick/math versions are unchanged. The complete AWS
SDK package record is unchanged. The PHP platform override is 8.2.26.
The existing test base bootstrap worked without alteration.

CI reproduction through composer install and mandatory real Redis tests
remains pending. These results verify the tested behavior under the resolved
local dependencies; they do not establish staging or live-money readiness.
No deployments, AWS resources or notification sends occurred in this batch.
