# ADR-030 — Supervised trusted staff-key receiver container

Status: prepared; local and CI acceptance pending. No AWS deployment authorized.
Date: 2026-10-01

## Context

ADR-028 supplies a bounded one-shot receiver and ADR-029 supplies the prepared
publisher. The API cannot depend on a manually refreshed file. Container startup,
process supervision, volume permissions and freshness health need explicit checks
before ECS task definitions and private S3 access can be wired.

## Decision

Add the `staff-keys` image command. It runs a dedicated preflight and supervises
`staff:refresh-cognito-keys --fetch --no-interaction`. Each attempt has a 15-second
TERM timeout and a further five-second hard-kill bound. The supervisor waits
60 seconds after completion or failure, giving a maximum normal attempt interval
of 80 seconds. Failed refreshes retain the existing file without extending its
publisher timestamp. TERM/INT stops and waits for the active timeout process or
sleep child. No detached worker, restart storm or unbounded command is introduced.

The receiver requires explicitly enabled staging, af-south-1, an owner-pinned
account-derived bucket, the exact staff-pool issuer and ECS workload credential
URI. It rejects application, database, Redis, fake-rail and static AWS credentials.
It does not need APP_KEY or a database connection. No SDK call happens before
successful preflight; starting this mode with valid deployment credentials and
configuration is an explicit future activation action, not a dry run.

The image prepares `/var/run/furaia-staff-keys` with UID/GID 1000 and mode 0700,
then declares that exact Dockerfile VOLUME path. This prepares container volume
initialization; an already existing volume is not repaired automatically. Wrong
ownership, permissions, symlink or unwritable directory cause startup rejection.
Actual Fargate initialization remains a staging acceptance requirement.

`staff-keys-health.php` reads the configured bundle without booting Laravel or
constructing an SDK client. The existing TrustedCognitoKeys validator checks real
RSA keys, exact issuer and original integer fetched_at. Missing, invalid, stale,
future or symlinked bundles fail health. Configuration can tighten the maximum
age but never exceed 3,600 seconds. The supervised receiver pins its deployed
bound to 3,600 seconds. No heartbeat or filesystem mtime can extend validity.
Governance freshness remains independently fixed at 90 seconds.

A future API task will mount this volume read-only and use receiver HEALTHY as a
startup dependency. ECS has a task IAM role, not a separate IAM role per sidecar.
Receiver/API sharing therefore requires exact read-only S3/KMS permissions at the
API task boundary; writable mount separation does not create IAM isolation.
Those task definitions, gateway allowance and permissions are deliberately not
changed in this container batch. Existing tasks still run their existing commands,
services default to zero and staff HTTP authentication remains disabled.

## Verification and limits

Portable PHP tests generate real RSA bundles and run the actual health script
with bounded subprocesses. Mandatory isolated Docker CI checks verify non-root
preflight, named-volume initialization, read-only consumer denial, real bundle
health, failed-refresh retention, stale rejection, timeout and TERM cleanup. Only
automated supervisor tests replace fetching through a temporary PATH wrapper;
all containers have network disabled. Production continues to use the real S3
transport. Neither skipped Docker checks nor unavailable database/Redis checks
constitute acceptance.

Staging must separately demonstrate publisher-to-S3-to-receiver delivery, Fargate
ownership, task replacement/startup behavior, rotation, outage, expiry and recovery.
No account, bucket, role, user, schedule or notification is created by this batch.
