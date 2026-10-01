# Cognito verification and subject binding preparation

Status: C4.2b1 prepared; local/CI acceptance and staging verification pending.
Staff HTTP authentication and staging workloads remain disabled. See ADR-026.

## Local acceptance

Use the existing disposable PostgreSQL test database with its migrator and locked
furaia_app role, and real Redis. Install the delivered composer.lock; do not run
an unrestricted dependency update. The new dependency is firebase/php-jwt 7.2.1,
with ext-openssl explicitly required. No AWS credentials, pool or real JWT are
needed for automated tests. RSA keys are generated only by the test fixture.

Apply the new migration as the migrator, then runtime grants. Never apply it as
furaia_app or grant runtime INSERT/UPDATE/DELETE on subject bindings. The feature
tests preflight actual SET LOCAL ROLE and verify SQLSTATE 42501 on mutation,
with no database or privilege skips. Existing CI supplies PostgreSQL and Redis;
all-branch push triggers and both jobs remain mandatory.

From the repository root in PowerShell:

```powershell
composer install --no-interaction --prefer-dist
if ($LASTEXITCODE -ne 0) { throw "Composer install failed." }
composer check-platform-reqs
if ($LASTEXITCODE -ne 0) { throw "Platform requirements failed." }
php artisan config:clear
if ($LASTEXITCODE -ne 0) { throw "Configuration clear failed." }
php artisan migrate
if ($LASTEXITCODE -ne 0) { throw "Migration failed." }
php artisan furaia:apply-grants
if ($LASTEXITCODE -ne 0) { throw "Runtime grants failed." }

php vendor/bin/phpunit --fail-on-skipped tests/Unit/Staff/CognitoAccessTokenVerifierTest.php
if ($LASTEXITCODE -ne 0) { throw "Cognito signature tests failed." }
php vendor/bin/phpunit --fail-on-skipped tests/Feature/Staff/CognitoStaffIdentityTest.php
if ($LASTEXITCODE -ne 0) { throw "Cognito runtime identity tests failed." }
php vendor/bin/phpunit --fail-on-skipped tests/Feature/Staff
if ($LASTEXITCODE -ne 0) { throw "Staff regressions failed." }
php vendor/bin/phpunit --fail-on-skipped tests/Feature/Governance
if ($LASTEXITCODE -ne 0) { throw "Governance regressions failed." }
php vendor/bin/pint --test
if ($LASTEXITCODE -ne 0) { throw "Pint failed." }
php vendor/bin/phpstan analyse --memory-limit=1G --no-progress
if ($LASTEXITCODE -ne 0) { throw "PHPStan failed." }
php vendor/bin/phpunit --fail-on-skipped
if ($LASTEXITCODE -ne 0) { throw "Full suite failed or skipped tests." }
py -3 infrastructure/validate_staging.py
if ($LASTEXITCODE -ne 0) { throw "Infrastructure checks failed." }
composer audit --locked
if ($LASTEXITCODE -ne 0) { throw "Composer audit failed." }
git diff --check
if ($LASTEXITCODE -ne 0) { throw "Diff check failed." }
git status --short
```

Expected focused cases: 30 signature/key/claim unit cases and 12 mandatory
PostgreSQL binding cases. Existing 447 tests remain; expected full suite is 489.
Compare actual results, not just the count. No skipped tests are acceptable for
batch local/CI acceptance. Actual AWS delivery/MFA/login remains a separate gate.

## Configuration and trusted bundle format

| Setting | Meaning |
| --- | --- |
| STAFF_COGNITO_ISSUER | Exact af-south-1 pool issuer from the reviewed identity stack |
| STAFF_COGNITO_CLIENT_ID | Exact reviewer app client ID from that stack |
| STAFF_COGNITO_JWKS_BUNDLE_PATH | Absolute local file path, controlled by a trusted distributor; Windows drive paths and Unix absolute paths accepted |
| STAFF_COGNITO_JWKS_MAX_AGE_SECONDS | 1-3,600 seconds; default 3,600; no stale fallback |

Settings default empty and do not activate any route or make an AWS call.
The existing STAFF_AUTH_ENABLED and middleware are unchanged. Do not turn that
flag on in staging to test this preparatory resolver: it still selects synthetic
authentication, not the new Cognito service.

The local UTF-8 JSON bundle is an object with these fields:

| Field | Required value |
| --- | --- |
| issuer | Exact configured pool issuer |
| fetched_at | Integer Unix seconds recorded after successful trusted TLS JWKS retrieval; not a copied old-key timestamp |
| keys | One to eight distinct actual Cognito public JWK objects, each with kid, kty=RSA, alg=RS256, use=sig, n and e |

Do not supply private key fields, token-controlled URLs or test keys. No real
bundle is shipped or fetched here. Missing/malformed/stale/future/unreadable data
fails closed; bundle age is rechecked on every token. A 3,600-second key bound
does not change the independent 90-second governance snapshot bound.
Unknown kid does not trigger an outbound request. Key publication must use
atomic file replacement and a distributor inaccessible to application writers.
An incomplete file rejects authentication rather than returning cached keys.
Protect the bundle and its timestamp as integrity-sensitive configuration, even
though public keys are not secrets. Test TLS pinning to the configured issuer,
wrong pool rejection, distribution failures, rotation overlap, removal, recovery
and staleness before enabling any real staff session.

## Provisioning boundary for future staging use

No real users or subject bindings are created in this batch. Under separately
authorized provisioning, a reviewed operator must independently confirm the
human's Cognito subject and existing local staff ID, then create the explicit
issuer/subject binding under a narrowly scoped provisioning role. Never use an
email match or Cognito group to create it, and never grant that capability to API,
worker or refresher roles. Preserve existing staff grants and maker-checker IDs.

Bindings cannot be edited/deleted; revocation is final. A supervised replacement
first revokes the old binding, then creates a new subject binding for the same
local staff ID. Only one active binding per issuer/staff member is allowed.
Keep old revoked records and retain the old subject's unique binding. Do not
invent a new local actor to work around maker-checker separation of duties.
Provisioning/approval/audit automation and operator IAM/database grants remain
future work; this batch does not create a broadly privileged administrator role.

## HTTP activation prerequisites

1. Implement and verify actual Cognito revocation/session checks with bounded
   timeout and fail-closed outages. Offline signatures and local binding checks
   do not detect Cognito logout, global sign-out or token-family revocation.
2. Settle necessary app client scopes and private API connectivity for that check;
   C4.2a does not currently grant aws.cognito.signin.user.admin. Do not assume an
   authorized GetUser check works with the present scope list.
3. Implement supervised trusted key retrieval/distribution into isolated ECS.
   Prove its TLS issuer restriction, ownership, freshness and atomic publication.
   Do not assume public JWKS is reachable via existing private service endpoints.
4. Wire middleware explicitly for the verified Cognito path with no synthetic
   fallback in staging/production, safe unavailable diagnostics, current local
   permission checks and revocation-aware session handling. Block activation until
   every dependency is present. Reject unsigned/ID/other-client tokens.
5. Supply the approved private reviewer HTTPS client/access path and implement
   PKCE S256, state/nonce, exact redirects, secure token storage, serialized refresh
   rotation and logout. Verify passkey enrollment/user verification and bootstrap
   recovery against the actual Cognito pool.
6. Obtain explicit authorization for staging provisioning/activation, run real
   identity and outage drills, and retain sanitized evidence. AppConfig two-person
   controls and C3.1/C3.2 staging/SNS evidence remain separate acceptance gates.

No staff SSO operational completion or live-money readiness follows from these
offline tests. Existing broad runtime privileges on other staff tables are trusted
internal capabilities, not a SQL-level protection against application compromise.

## Rollback

The new table begins empty and existing authentication is untouched. A migration
rollback drops bindings and their structural protection; do not roll it back
after real bindings exist without authorization, evidence preservation and an
identity recovery plan. Stop any future consumers before changing schema. Do not
weaken uniqueness, immutable history, grants or token tests to bypass a failure.


## Session-validity amendment (ADR-027)

The prepared resolver now also requires an enabled, successful Cognito GetUser
check on every call and exact returned sub. Tokens require both the API-entry
scope and aws.cognito.signin.user.admin. The undeployed reviewer client adds
that reserved scope and sub read access; existing business permissions remain
local. The scope permits Cognito self-service operations as documented in
ADR-027. STAFF_COGNITO_SESSION_CHECK_ENABLED defaults false; this flag does not
activate HTTP routes or staging workloads. Live checks, private connectivity,
key distribution and complete reviewer login remain pending. Automated tests
replace only the AWS service boundary; no AWS calls are made by the test suite.


## Trusted receiver preparation (ADR-028)

C4.2b3a adds a guarded one-shot S3 receiver and validated local file installer.
The default command is inert; no publisher/bucket/role/mount/supervisor is assumed.
See staff-cognito-key-receiver.md. Distribution and HTTP activation remain pending.
