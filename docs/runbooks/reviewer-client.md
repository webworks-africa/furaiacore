# Private staging reviewer client — preparation and acceptance

This batch is offline preparation only. Do not create accounts/resources/users,
change deployed redirects, enable workloads/authentication, or send notifications.
It provides a read-only identity check, not an operations console. See ADR-036.

## Local acceptance on Windows

Use the existing PostgreSQL migrator/test setup and real Redis at the configured
port (locally 6380). Node 24 is now required in addition to PHP, Composer, Python
infrastructure dependencies and Docker Desktop's Linux engine. No npm packages
are needed. Keep your existing test environment variables; don't point tests at
staging or production databases. If a service/dependency is missing, stop and fix
it; `--fail-on-skipped` remains mandatory.

After extracting the complete ZIP once in the repository root:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File infrastructure/tests/verify_reviewer_client.ps1
```

The fail-fast script runs Node protocol tests, focused offline contracts, real-RSA
ID-token and actual reviewer route/runtime-role tests, prior HTTPS/staff regressions,
Pint, PHPStan, full no-skip suite, all offline templates/variants/contracts/CA hash,
locked audit, whitespace and both mandatory isolated Docker image checks.
The image build itself uses network to download reviewed bases/dependencies; its
isolated check containers disable network. No AWS API call is part of acceptance.

Share failures before committing. Once every local check passes, stage only paths
listed in Reviewer-Client-FILES.txt, review the staged diff and commit/push the branch
to origin. Every branch push triggers CI; committing alone cannot trigger remote CI.
Require both test and staging-foundation jobs green for that exact pushed commit.
Do not include run-failed.txt, caches, credentials or exported deployment inputs.
Do not advance from local success alone.

## Reviewed deployment inputs (do not execute deployment now)

| Input | Source and constraint |
|---|---|
| Account/region | Dedicated reviewed staging account ID; af-south-1 |
| Reviewer origin | Foundation ReviewerOrigin; exact https DNS host, no port/path |
| Callback | That origin plus /staff/callback, exact Cognito registration |
| Signed-out URL | That origin plus /staff/signed-out, exact Cognito registration |
| Managed login | Identity StaffLoginBaseUrl; fixed af-south-1 Cognito prefix domain |
| Issuer/client | Identity StaffIssuer/StaffClientId; exact pool matched to publisher keys |
| Trust/session | Reviewed publisher/broker/private endpoint outputs; no static credentials |
| Runtime/image | Reviewed immutable ECR digest and prior locked-role acceptance |

The optional `--staff-identity-outputs` argument to prepare_workload_parameters.py
reads the reviewed identity stack output export, requires `--staff-key-outputs`,
and matches its pool to the publisher. Existing foundation/key/session flags stay
disabled and all counts remain zero. The helper never fetches an export or calls AWS.
Without identity outputs it deliberately leaves client/domain empty, even if the
foundation export contains similarly named values. Reviewer origin remains bounded.

The prepared ECS API has STAFF_REVIEWER_ENABLED=false and STAFF_AUTH_ENABLED=false.
There is no enablement parameter in this batch. Do not override entrypoints/env or
hand-edit deployed tasks to bypass that boundary. A separately reviewed activation
batch must wire all guards consistently after infrastructure and identity evidence.
For application-level acceptance, the required configuration is: literal staging,
APP_DEBUG=false, STAFF_REVIEWER_ENABLED=true, STAFF_AUTH_ENABLED=true,
STAFF_AUTH_DRIVER=cognito, exact reviewer/Cognito origins, issuer/client, fresh
trusted bundle, STAFF_COGNITO_SESSION_TRANSPORT=broker, broker and session-check enabled. These
values describe eventual prerequisites, not instructions to enable your local app.

## Authorized staging provisioning and browser evidence, later

Use the existing foundation, staff identity, publisher, broker and workload runbooks
in their documented order. Establish HTTPS/certificate/private DNS/approved SSM
access first. Preserve API/data subnet isolation. Configure exact canonical OAuth
redirects, public client with no secret, required scopes, 15-minute access/ID tokens,
rotating refresh tokens and eight-hour session limit. Only after explicit approval
may application activation and test staff provisioning occur. The client adds no
new AWS service cost; browser checks reuse existing Cognito/ALB/relay/broker costs.
Do not include tokens, codes, PKCE verifier, raw HAR files or SDK request bodies in
evidence. Record timestamps, request IDs, redacted outcomes and reviewed config IDs.

1. Prove reviewer access only through the authenticated fixed TLS tunnel: exact
   hostname and trusted certificate, wrong-host denial, no plaintext path, private
   database/Redis isolation. Confirm workstation resolution/tunnel bind as ADR-035.
2. Load /staff/reviewer; verify CSP, no-store, no-referrer, external first-party
   modules and no auth tokens in cookies/localStorage/sessionStorage. During login
   only correlation is in sessionStorage. Prove code/state disappear from history
   and Apache logs omit query/auth/referrer data. Confirm other logging/tracing tools
   do not capture credentials. Actual logging proof is pending, not established by
   the offline configuration test.
3. Complete the real dedicated Cognito MFA/passkey login. Prove exact callback,
   browser CORS to the token endpoint, actual signed ID nonce validation and local
   binding under furaia_app. Verify only the local staff ID appears; no records,
   permissions or financial action are created. Arbitrary query/state/expired
   correlation and signed wrong audience/subject must deny.
4. Wait for actual expiry/early refresh; issue simultaneous rechecks in one tab.
   Prove exactly one refresh request, rotation, same subject/auth_time and staff
   ID, expected handling of omitted/present nonce, new tokens verified before
   adoption. Do not alter clocks or claim mock tests establish Cognito behavior.
   Prove session expiry and failed refresh demand a new login without retry.
5. Verify reload, tab close, back navigation and logout clear local credentials.
   Prove /oauth2/revoke is accepted and old refresh cannot mint tokens; verify the
   uncached broker denies old access, managed-login logout actually clears browser
   login, and subsequent login requires the configured assurance. Test revoke
   outage separately: local clearing succeeds while remote result is unconfirmed.
   Sign-out of other devices/sessions is not claimed.
6. Prove local staff disable/binding revocation, Cognito disable/global sign-out,
   session broker outage, removed key, >3600-second stale bundle and recovery deny
   or recover on actual requests. Preserve the separate 90-second governance
   bound and FINAL replay tests. Complete ADR-034/035/key/broker drills too.

A reviewer page response or green unit tests do not establish the above evidence.
Keep operational C4.2, governance drills/SNS confirmed delivery, AppConfig two-person
approval, enforced rate limiting/monitoring and live-money readiness pending.
