# Trusted Cognito key receiver acceptance

Preparation only. No new bucket, publisher, role or ECS mount is present or assumed.
Do not enable distribution, run --fetch against AWS or activate staff HTTP access.
The tests replace only S3 service access; RSA and filesystem behavior remain real.

## Local acceptance

Run against your existing disposable PostgreSQL test database and real Redis.
No migration, grants, Composer install/update or Python dependency change is needed.

```powershell
cd C:\Users\user\furaia
php artisan config:clear
if ($LASTEXITCODE -ne 0) { throw "Config clear failed." }
php artisan staff:refresh-cognito-keys
if ($LASTEXITCODE -ne 0) { throw "Safe command check failed." }
php vendor/bin/phpunit --fail-on-skipped tests/Unit/Staff
if ($LASTEXITCODE -ne 0) { throw "Staff unit tests failed." }
php vendor/bin/phpunit --fail-on-skipped tests/Feature/Staff/StaffRefreshCognitoKeysTest.php
if ($LASTEXITCODE -ne 0) { throw "Receiver command tests failed." }
php vendor/bin/phpunit --fail-on-skipped tests/Feature/Staff
if ($LASTEXITCODE -ne 0) { throw "Staff regressions failed." }
php vendor/bin/phpunit --fail-on-skipped tests/Feature/Governance
if ($LASTEXITCODE -ne 0) { throw "Governance regressions failed." }
php vendor/bin/pint --test
if ($LASTEXITCODE -ne 0) { throw "Pint failed." }
php vendor/bin/phpstan analyse --memory-limit=1G --no-progress
if ($LASTEXITCODE -ne 0) { throw "PHPStan failed." }
php vendor/bin/phpunit --fail-on-skipped
if ($LASTEXITCODE -ne 0) { throw "Full suite failed." }
python infrastructure/validate_staging.py
if ($LASTEXITCODE -ne 0) { throw "Infrastructure validation failed." }
composer audit --locked
if ($LASTEXITCODE -ne 0) { throw "Dependency audit failed." }
git diff --check
if ($LASTEXITCODE -ne 0) { throw "Whitespace check failed." }
git status --short
```

The subprocess test is mandatory on Windows and CI. It uses the current PHP
binary with -n, a self-contained reader, a 5-second internal stop and 7-second
parent timeout. No AWS calls or global PHP configuration changes are needed.
Report skips separately; they do not count as acceptance. Review output before
manifest-only commit and push. Both CI jobs must pass before the next batch.

## Future deployment inputs and sequence

The existing STAFF_COGNITO_JWKS_BUNDLE_PATH must identify a task-local file in a
private existing directory. Future infrastructure must supply sharing so only
the supervised receiver writes it and the API mounts it read-only. The verifier
continues to require exact issuer/client and key age at most 3,600 seconds.

New receiver settings default to inert values:
- STAFF_COGNITO_KEY_DISTRIBUTION_ENABLED=false
- STAFF_COGNITO_KEY_BUCKET= (new dedicated staging bucket to be defined)
- STAFF_COGNITO_KEY_BUCKET_OWNER= (deployment-supplied 12-digit staging account)

The object key is fixed to staff/cognito-jwks.json, region af-south-1. Source bytes
must be the existing bundle format with issuer, integer fetched_at and keys.
Only the future trusted publisher should write the object and its timestamp.
Installing an object does not change fetched_at. Default command mode performs
no source resolution/file operation; explicit --fetch performs one guarded cycle.
A failed update leaves the prior file; readers still reject it when stale.

C4.2b3b must first define and offline-validate the new publisher/bucket policies,
AWS provenance, scheduling and telemetry, exact read-only task permission, private
connectivity and per-task shared-volume/health wiring. Do not enable this receiver
before that complete infrastructure is reviewed and deployment explicitly approved.
This batch introduces no AWS resource or recurring infrastructure cost. Future
publisher execution, storage and per-task GetObject rates depend on its chosen
refresh interval and task count and must be costed in that infrastructure batch.

Actual staging evidence must include initial publish, genuine Cognito rotation,
wrong owner/denied read, publisher/download outage, invalid/stale data, abrupt
receiver death, lock recovery, task restart and fresh recovery. Verify atomic
POSIX replacement and read-only API permissions in the actual Linux container.
Windows tests establish development portability, not those operational properties.
No live-money or complete staff SSO claim follows from this batch.
