# ADR-037: Mandatory reviewer browser acceptance and lifecycle repair

Status: prepared; complete user local/CI acceptance and actual staging pending.
Date: 2026-10-19. Follows ADR-036. No deployment or activation authorization.

## Problem and decision

The prior reviewer batch passed local PHP/Node/infrastructure/container checks and
the user authorized progression after the two-job CI checkpoint. It still lacked
execution in a browser. Node's fetch implementation did not expose a production
browser defect: assigning native fetch to this.fetcher and invoking it as a session
property gives Window.fetch an invalid receiver. Chromium rejected the code exchange
before any token request. A failed callback also left the Sign in button disabled.
These are functional defects; prior green results did not establish browser readiness.

Wrap the injected/default fetch function in a standalone call. Keep request targets,
credentials omission, redirects, deadlines, streamed body limits, PKCE/state/nonce,
ID verification, actor pinning and refresh/revoke behavior unchanged. Restore Sign in
after denial only when validated configuration produced a session. Configuration
failure keeps it disabled. Storage cleanup exceptions are contained without a network
fallback. Pagehide still preserves only intentional pending correlation; if storage
becomes unavailable it clears memory. Persisted pageshow clears the session and resets
the UI so a restored page cannot present its previous signed-in state.

Add Chromium Playwright tests under tests/ReviewerBrowser, with a separate private
package and lockfile. Pin @playwright/test 1.64.1, including its matching browser
revision, as resolved from the package registry and Microsoft's release on preparation.
This is test-only tooling, not a production browser library or a frontend migration.
Node 24 remains required. The production HTML, CSS and native JS remain dependency-free.
Ignore nested node_modules and browser output in git and Docker context; do not bundle
or publish them. Installing test tooling/browser downloads requires network access.

## Test boundaries

The CLI-only PHP fixture boots the real application and obtains page, asset and
configuration bodies plus security headers from the actual StaffReviewerController.
It overrides guards only inside that test process. It starts no HTTP server, creates
no DB records and calls no SDK. Production defaults, IAM, templates and counts do not
change. The production route guards and signed identity/runtime DB tests remain
mandatory in PHP; the browser fixture does not replace those integration checks.

Playwright fulfills these actual responses in a fresh context on a synthetic HTTPS
reviewer origin. All other page requests are explicitly fulfilled by test doubles or
aborted and treated as unexpected-request failures. There is no route.continue/fetch,
remote server, service worker, shared login profile or saved authentication state.
Cognito's authorize/logout doubles navigate using synthetic HTML; they do not prove
AWS redirect behavior. Token/revoke and private identity responses are fake boundaries
used only in automated tests. Actual browser fetch, WebCrypto, module loading, CSP,
DOM, navigation, cookies and storage execute. HTTPS interception does not perform
certificate validation, TLS negotiation, DNS or PrivateLink/IAM tests. No actual
Cognito token validation, MFA, CORS availability or revocation is established here.

Cover successful exchange/recheck, malformed state and denied callbacks, token/API
failures and retry, pending correlation, orphan callback, reload, actual back
navigation, local denial, second-tab isolation, early refresh and rotated credentials,
revoke success/failure, unavailable config/storage, inline-script and unapproved-fetch
CSP rejection. The browser clock advances only in the automated refresh test; the
staging runbook still requires real expiry. A separate synthetic persisted pageshow
event checks the handler; it does not prove BFCache admission or all browser variants.
The Node regression requires the injected fetch receiver to remain undefined.

Each test is bounded to 20 seconds, actions to five seconds, navigation to ten seconds,
and the suite to 180 seconds. One worker, zero retries and forbidOnly prevent green
results from hidden focus/retry behavior. A custom reporter requires one passing execution per test, denying empty suites,
skips, expected failures and retry histories. Node checks exercise that guard. Chrome contexts are disposed by the
test runner. No tracing, screenshots, video, HAR or credential snapshots are enabled;
any framework diagnostic DOM files contain only synthetic identities. No artifact
upload step is introduced. Do not adapt these doubles to use real tokens or accounts.

## CI and acceptance

Keep the existing two jobs and all-branch push/PR/manual triggers. After Composer
installation, the test job installs locked test-only npm dependencies with scripts
disabled, runs npm audit, installs matching Chromium with OS dependencies and runs the
browser checks as a required step. Existing Node protocol tests, PHP full no-skip
suite, real PostgreSQL/Redis, Pint, PHPStan, Composer audit and isolated image job
remain mandatory. A missing browser or failed download is an acceptance failure,
not a reason to skip or silently change browser versions.

The Windows verify_reviewer_browser.ps1 script performs the same browser setup/tests
and delegates to the complete existing verifier. Review the manifest, commit/push and
wait for both CI jobs for the exact commit before advancing. This batch is code/test
preparation only. Actual browser/AWS staging evidence, operational completion and
live-money readiness remain pending. AppConfig two-person change approval and the
operational limiter/monitoring work are still separate backlog items.

## Primary references

- https://github.com/microsoft/playwright/releases (1.64.1)
- https://playwright.dev/docs/intro
- https://playwright.dev/docs/network
- https://playwright.dev/docs/api/class-browsercontext (routing and serviceWorkers)
