# Staging staff-key publisher preparation

No AWS calls, resource creation or notifications are authorized in this batch.
Do not deploy, invoke Lambda or enable the publisher schedule. Staff API access
and receiver distribution remain disabled. The preparer writes offline inputs only.

## Acceptance on Windows PowerShell

Use existing PHP/PostgreSQL/real Redis and the Python dependencies already installed.
Infrastructure tests also call local `php` to generate genuine RSA fixture keys.
There is no new Python package requirement for offline tests; deployed Lambda uses
its managed runtime AWS SDK, whose actual versions must be captured in staging.

```powershell
cd C:\Users\user\furaia
python -m unittest discover -s infrastructure/tests -p test_staff_key_publisher.py -v
if ($LASTEXITCODE -ne 0) { throw "Publisher tests failed." }
python infrastructure/validate_staging.py
if ($LASTEXITCODE -ne 0) { throw "Infrastructure validation failed." }
php vendor/bin/phpunit --fail-on-skipped tests/Unit/Staff
if ($LASTEXITCODE -ne 0) { throw "Staff unit tests failed." }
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
composer audit --locked
if ($LASTEXITCODE -ne 0) { throw "Audit failed." }
git diff --check
if ($LASTEXITCODE -ne 0) { throw "Whitespace check failed." }
git status --short
```

All existing CI jobs remain mandatory; CI adds the new template lint and automatically
discovers publisher tests. Embedded source must exactly match the Python source.
Do not manually patch only one copy. Review results before manifest-only commit/push.

## Inputs required before separately authorized deployment

- Dedicated staging account ID, supplied at deployment time; guarded against the
  actual AWS account. Region is fixed af-south-1.
- Actual dedicated staff pool ID from the newly provisioned identity stack, reviewed
  against expected issuer/client. No existing infrastructure/pool is assumed.
- A unique publisher stack name within Lambda's function-name length limit (use
  at most 53 characters, leaving room for the `-staff-keys` suffix).
- Available regional Lambda reserved concurrency. Publisher requires one reserved
  slot; AWS regional/account quota and unreserved allocation must permit it.
- Optional SNS topic name in this account/region, created in separately approved
  infrastructure, with confirmed email subscription and service publish policy.
  Empty means no notification action. No SNS topic/subscription is created here.
- Reviewed ownership, retention, KMS policies, cost budget and deployment/change
  approval access. No AWS credentials are accepted in generated parameter files.

The offline generator accepts --account-id, --staff-pool-id, optional
--alarm-topic-name and --output. It validates inputs, writes PublisherEnabled=false
and refuses to overwrite an existing reviewed file. Supply genuine values when
available; no sample account/pool is a deployable configuration.

## Provisioning order (future authorization required)

1. Create the dedicated staging account and foundation/identity stacks after review.
2. Prepare this publisher's parameters from actual identity outputs; deploy with
   PublisherEnabled=false. The function and schedule both remain inert.
3. Complete C4.2b3b2 receiver policy/mount/supervision/health preparation, including
   the exact S3 endpoint allowance. Current endpoint policy only admits ECR layers.
4. After explicit activation authorization, enable the publisher, verify encrypted
   versioned output/provenance/telemetry, then permit supervised receivers to read.
5. Prove rotation, rejected invalid data, publisher/receiver outage, stale rejection,
   restart/recovery, restricted API writes and actual SNS delivery. Enable staff
   HTTP authentication only after private session-check and reviewer login work.

No CloudFormation resource is created by source import, parameter generation,
unit tests, template lint or validation. Retained KMS/bucket resources continue
costing money after stack deletion; decommissioning needs explicit reviewed cleanup.

## Expected incremental cost

Plan roughly USD 5–10/month for this small publisher stack before tax, excluding
all existing ECS/RDS/Redis/endpoints, receiver requests, support and notification
volume. This is a planning allowance, not an af-south-1 quotation. Obtain a regional
AWS Pricing Calculator estimate before provisioning; do not assume free-tier credits.

A two-minute schedule gives 21,600 invocations/PUTs in a 30-day month. At 128 MiB,
compute is 2,700 GB-seconds times average invocation seconds (up to 54,000 GB-seconds
at the 20-second configured timeout). Add one KMS key's monthly storage/rotation
charges, GenerateDataKey requests, 21,600 S3 PUTs, current plus 30-day noncurrent
history, one custom metric, one alarm and 30-day logs. Bundle storage is bounded
by 64 KiB per version (about 1.32 GiB for 21,600 maximum-size versions). Future
receiver GetObject/KMS decrypt volume must be priced with task count/interval.
With scheduling disabled, key/metric/alarm retention can still incur fixed costs.

Pricing references (regional values must be rechecked):
- https://aws.amazon.com/kms/pricing/
- https://aws.amazon.com/lambda/pricing/
- https://aws.amazon.com/cloudwatch/pricing/
- https://aws.amazon.com/s3/pricing/
