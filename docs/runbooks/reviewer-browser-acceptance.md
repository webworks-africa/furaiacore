# Reviewer Chromium acceptance — local and CI

This batch repairs native browser fetch binding and reviewer retry/lifecycle handling,
and adds mandatory browser tests. No AWS resources, users, notifications, deployment
or activation are authorized. Use the existing reviewer-client/private-HTTPS runbooks
for eventual staging evidence; these tests cannot substitute for it.

## Prerequisites and one-command Windows acceptance

Use the existing PHP/Composer/PostgreSQL test configuration, real Redis (locally
127.0.0.1:6380), Node 24 with npm, Python infrastructure dependencies and Docker
Desktop Linux engine. Do not point any acceptance check at staging/live databases.
No new PHP dependencies or migrations are included. Test-only npm dependencies have
a separate committed lockfile under tests/ReviewerBrowser; no npm install is needed
in the repository root. The production image uses no browser test packages.

After extracting the ZIP once at the repository root:

```powershell
cd C:\Users\user\furaia
powershell -NoProfile -ExecutionPolicy Bypass -File infrastructure/tests/verify_reviewer_browser.ps1
```

The fail-fast script clears configuration, installs the locked test dependencies
without install scripts, audits them, installs matching Chromium and runs browser
acceptance. It then runs the previous complete verifier: Node protocol tests,
focused RSA/route/runtime-role and staff/governance tests, Pint, PHPStan, full
no-skip suite, offline templates/contracts/variants/CA hash, locked Composer audit,
whitespace and both mandatory isolated Docker image checks. npm/browser installation
and Docker dependency builds use network; the browser test HTTP requests are mocked
and isolated image check containers have no network. No AWS API is called.

If the new browser step fails, the focused rerun is:

```powershell
node tests/ReviewerBrowser/node_modules/@playwright/test/cli.js test --config tests/ReviewerBrowser/playwright.config.mjs
```

Do not skip browser installation, replace its pinned version, enable retries or use
an existing signed-in browser profile. A download/OS dependency failure is an
acceptance failure: share the exact output and repair it within this batch. Do not
use ignore-HTTPS-errors or real AWS credentials to make the tests pass.

## What the checks prove

The browser executes actual controller-provided HTML/headers/assets with native
fetch, WebCrypto, CSP, DOM and storage. Test-only request interception supplies fake
Cognito authorization/token/revoke/logout and private identity responses. Unexpected
requests abort and fail the test; service workers are blocked. No test server is
published and no real Cognito/AWS requests or login occur. The PHP fixture enables
settings only inside its CLI test process and uses no runtime database. Real signature,
session/local binding and PostgreSQL runtime-role coverage remain in mandatory PHP
tests. Successful interception over an HTTPS URL does not validate any certificate.

Evidence includes retry after denial, fresh correlation, no tokens in browser storage
or cookies, callback query removal, reload/back behavior, tab isolation, storage/config
failure, CSP rejection, one UI refresh and rotated-token adoption, and logout when
revocation fails. A browser clock is advanced only for automated expiry coverage.
The explicit persisted pageshow event is handler coverage; record actual BFCache
behavior separately in authorized staging/browser review. Firefox/WebKit, assistive
technology and independent security review are not covered by this Chromium batch.

The suite permits no focused/empty/skipped acceptance, uses zero retries, one worker,
20-second tests and a 180-second global deadline. No traces, videos, screenshots, HARs,
stored authentication profiles or remote artifact uploads are configured. Any error
context files contain synthetic DOM only and remain ignored. Never run these doubles
with real credentials or share real browser network captures.

## Review and CI checkpoint

After all checks pass, review only Reviewer-Browser-FILES.txt paths. Keep node_modules,
test-results, playwright-report, Python caches, run-failed.txt and deployment exports
out of the commit. Commit and push the current branch; committing alone cannot trigger
GitHub CI. All branch pushes still trigger both jobs. Require test and staging-foundation
to pass for the exact pushed commit before the next batch. Both local success and CI
are required; staging activation and live-money authorization remain separate.

Actual TLS/SSM/DNS/IAM/Cognito CORS, assurance, refresh rotation, expiry, revocation,
key/session outages and recovery remain pending under ADR-034–036 and their runbooks.
Keep the 90-second governance freshness bound, FINAL replay behavior, disabled new
idempotency-key preservation, and C3.1/C3.2 operational gates intact. No operational
completion is claimed by browser mocks or offline template checks.
