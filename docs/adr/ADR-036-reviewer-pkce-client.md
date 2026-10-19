# ADR-036: Private staging reviewer PKCE client

Status: local checks passed; user authorized progression after CI checkpoint. Actual staging pending.
Date: 2026-10-06. Follows ADR-034 and ADR-035. No deployment authorization.

## Context

The dedicated Cognito public client, trusted signing-key distribution, uncached
session broker and local immutable identity binding exist. The private HTTPS
foundation has passed user local acceptance and CI. A reviewer still needs a
concrete browser client before those controls can be exercised together. This
batch provides an identity check only; it introduces no financial/staff action,
permission management, synthetic credential, login proxy or AWS resource.

## Decision

Serve a small dependency-free module client at `/staff/reviewer`, with exact
callback `/staff/callback` and signed-out `/staff/signed-out`. Routes are stateless
and separate from Laravel's cookie/session web middleware. All are hidden with
404 unless literal staging, debug off, reviewer enabled, staff auth enabled in
Cognito mode, and broker/session flags are enabled. The exact configured DNS
host must match. Defaults remain disabled, including the ECS environment; counts
remain zero. TLS terminates at the private ALB as in ADR-035. The application
checks host/configuration, not trusted forwarded scheme; the browser rejects
non-HTTPS origins and ports. An enabled configuration must never be exposed over
an alternative plaintext listener. The prepared template does not activate it.

Use authorization code with S256 PKCE, fresh 256-bit random state/nonce/verifier,
`prompt=login`, and only `openid furaia-staff/access aws.cognito.signin.user.admin`.
The reserved Cognito scope is necessary for the existing live session check;
its self-service implications and account controls remain governed by ADR-027.
No client secret is used. Managed-login/token/revoke browser requests use public
Cognito HTTPS, not the API VPC or Lambda endpoint. This requires developer browser
network access to the reviewed Cognito domain. Token CORS must be proved in staging.

Only pending correlation (state, nonce, verifier, timestamp, origin and client ID)
is in sessionStorage, for at most five minutes. It is consumed before callback
validation/network activity. Reject duplicate/unknown URL parameters, wrong
state/origin/path, fragments, missing/future/expired correlation. Access, ID and
refresh tokens exist only in private JavaScript memory; reload/navigation clears
them and requires a new login. Storage restrictions fail closed. Multiple tabs
have separate sessions; no cross-tab refresh coordination is claimed.

After code exchange, submit the ID token, expected nonce and access bearer to
`POST /staff/reviewer/identity`. Existing staff.auth validates the access
signature, current trusted keys, uncached broker session and current local binding
under the locked runtime role. The controller validates the signed ID token using
the same trusted bundle: canonical bounded JWT, duplicate decoded JSON-key denial,
RS256, exact issuer/audience/use, access subject, nonce and integer time bounds.
Optional at_hash must match the exact access bearer. Only flat scalar/string-list
claims are supported, not nested provider profiles. Extra JWT header fields deny.
The response contains only the local staff UUID and access expiry. Groups, email,
ID tokens and the reviewer page never grant business permissions or create records.

The expected nonce and refresh indication are supplied by the browser. There is
no independent server-stored OAuth session. They correlate this honest client's
login; they are not an additional server authorization credential. A direct caller
with a valid locally bound bearer can request the same read-only identity check.
The backend still requires the signed ID subject to match that bearer. Actual
state/PKCE browser behavior remains a separate acceptance boundary.

Adopt tokens only after successful private API verification. Refresh when less
than 60 seconds remain, with one shared in-flight promise per tab and zero retries.
Require a rotated refresh token and verify each new signed ID/access pair before
replacement. Per OIDC refresh rules, nonce may be absent on refresh; if present it
must equal the original. Pin the API-verified ID subject/auth_time and local staff
UUID to the original session. Decode the ID payload in the client only after the
API verified that exact token; it supplies no authorization decisions. Generation
checks prevent logout or a newer login being undone by old responses/failures.
Every identity recheck still calls the uncached server session/local-binding path.

Clear local tokens immediately on logout, then make a bounded best-effort revoke
request and navigate to the exact managed-login logout URL. An accepted revoke
response is not evidence of all remote sessions being invalidated. Remote failure
never restores local tokens. The signed-out page reports local completion only.
No token retry queue, background persistence or service worker exists.

Token/identity calls have a 12-second deadline and 64-KiB streamed response bound;
configuration has the same deadline and 4-KiB streamed bound. Redirects/cookies are
excluded. Errors shown to the user are generic. Callback query is removed from
browser history at module initialization. Referrer-Policy is no-referrer, responses
are no-store, assets are first-party, CSP has no inline scripts/styles, framing and
forms are denied. Apache now logs method/path/status/bytes without query, request
line, referer or auth/cookie headers. ALB access logging remains unconfigured:
adding it requires explicit query-code redaction/retention review. Browser network
inspection still sees its own credentials; do not share HAR files or token payloads.

## Inputs and compatibility

The HTTPS helper now requires canonical exact callback/signed-out URLs without
explicit `:443`. Older reviewed parameter files with different paths must be
reprepared and reviewed, not silently rewritten. Existing deployed Cognito redirect
configuration, if any, requires a separately authorized change.

Workload inputs add empty-default ReviewerOrigin, StaffLoginBaseUrl and StaffClientId.
Only API receives them; STAFF_REVIEWER_ENABLED and STAFF_AUTH_ENABLED stay false.
The workload helper optionally consumes reviewed identity outputs alongside key
outputs and checks that the pool matches, region/domain/client are bounded, and
foundation cannot inject the identity configuration. It never enables resources.
No additional IAM actions, secrets, network routes or workloads are introduced.
Activation wiring and actual provisioning remain a later explicitly authorized step.

## Verification and limits

Node's built-in tests exercise actual WebCrypto PKCE, fake network boundaries,
correlation, bounded response/deadline behavior, token adoption, actor/auth-time
pinning, serialized refresh, logout races and no persisted tokens. They run in CI
with Node 24. PHP tests use real local RSA signatures, actual routes and mandatory
PostgreSQL runtime-role tests with only the external Cognito service faked. Offline
contracts check disabled inputs, existing isolation and safe Apache log format.
Keep all real Redis tests mandatory; do not weaken or skip failing integration tests.

Passing these checks does not establish browser interoperability, Cognito/MFA
configuration, network/TLS/IAM correctness or security completeness. The runbook
requires actual authorized browser login/callback/CORS, refresh rotation, revocation,
local disable/rebinding denial, stale-key rejection and recovery. Rate-limit
enforcement (ADR-004), operation monitoring, CSP/browser evaluation, accessibility
review and independent security review remain prerequisites to wider use. No
operational C4.2, C3.1/C3.2 or live-money completion is claimed.

## Primary references

- https://docs.aws.amazon.com/cognito/latest/developerguide/authorization-endpoint.html
- https://docs.aws.amazon.com/cognito/latest/developerguide/token-endpoint.html
- https://docs.aws.amazon.com/cognito/latest/developerguide/amazon-cognito-user-pools-using-the-id-token.html
- https://docs.aws.amazon.com/cognito/latest/developerguide/refresh-token-rotation.html
- https://docs.aws.amazon.com/cognito/latest/developerguide/revocation-endpoint.html
- https://openid.net/specs/openid-connect-core-1_0.html (3.1.3.7, 12.2)

## Follow-up: actual browser acceptance

ADR-037 adds mandatory Chromium coverage and repairs browser-native fetch binding,
callback retry and storage/navigation handling. The earlier PHP/Node mocks did not
establish native browser behavior. No staging activation or AWS evidence follows
from those checks; the original operational requirements still apply.
