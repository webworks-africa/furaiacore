# Cognito session-validity batch acceptance

Preparation only. Do not deploy, provision users, enable staff HTTP access or
run manual Cognito API operations as part of this acceptance. Real SDK transport
is production code; tests install a fake or AWS MockHandler at its service boundary.

## Local acceptance (Windows PowerShell)

Run in the existing disposable PostgreSQL test environment with real Redis and
runtime-role test membership already configured. No new migration or grant change.
Composer dependencies are unchanged. Existing Cognito RSA fixtures use the bundled
test-only OpenSSL configuration; no global PHP/OpenSSL configuration change needed.

```powershell
cd C:\Users\user\furaia
php artisan config:clear
if ($LASTEXITCODE -ne 0) { throw "Config clear failed." }
php vendor/bin/phpunit --fail-on-skipped tests/Unit/Staff
if ($LASTEXITCODE -ne 0) { throw "Staff unit tests failed." }
php vendor/bin/phpunit --fail-on-skipped tests/Feature/Staff/CognitoStaffIdentityTest.php
if ($LASTEXITCODE -ne 0) { throw "Cognito mapping tests failed." }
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
if ($LASTEXITCODE -ne 0) { throw "Offline infrastructure validation failed." }
composer audit --locked
if ($LASTEXITCODE -ne 0) { throw "Dependency audit failed." }
git diff --check
if ($LASTEXITCODE -ne 0) { throw "Whitespace check failed." }
git status --short
```

Use the already configured Python infrastructure dependencies; if missing, install
`python -m pip install -r infrastructure/requirements.txt` before validation.
No skipped PostgreSQL/Redis tests count as acceptance. Expected pure staff unit
coverage is 48 cases; Cognito mapping coverage is 16 cases. Report actual assertions
and full suite totals. Commit/push from the batch manifest only after results have
been reviewed; both existing CI jobs must pass before the next batch.

## Configuration and staging evidence still required

STAFF_COGNITO_SESSION_CHECK_ENABLED=false remains the shipped default. A future
explicitly authorized staging configuration must supply the exact issuer/client,
trusted local key bundle and enable checking along with reviewed HTTP activation.
The reviewer PKCE authorization request must ask for openid, email,
furaia-staff/access and aws.cognito.signin.user.admin. Requesting a permitted scope
is separate from listing it in the app client. The client explicitly reads sub;
attribute writes remain email only. No groups or email claims grant Furaia access.

GetUser uses the actual bearer token and does not use IAM/SigV4 credentials or an
admin Cognito role. Each resolver call adds one regional HTTPS request. Quotas,
latency, service availability and any applicable AWS request pricing need review
at projected traffic. No resources or additional running infrastructure are
created by this batch. Isolated ECS private endpoint/DNS/TLS connectivity remains
pending; no task subnet route or role is changed here.

After authorized provisioning and full HTTP integration, retain evidence for:
valid mapped user; revoked refresh-token family; global sign-out; disabled user;
local binding revocation; local grant removal; wrong issuer/client/sub; timeout,
throttling and recovery; key rotation/stale rejection; token expiration during
checking; no synthetic fallback. Exercise the reserved scope's self-service
capabilities against required MFA and admin recovery policy. Measure AWS
propagation rather than assuming instant revocation. Distinguish managed-login
browser-cookie logout from access/refresh token invalidation. PKCE/state/nonce,
private reviewer access, key distribution and operational deployment are separate
batches, not complete because this suite passes.
