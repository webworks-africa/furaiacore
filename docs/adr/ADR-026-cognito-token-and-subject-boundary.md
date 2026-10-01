# ADR-026: Cognito token verification and explicit staff subject binding

Date: 2026-10-01
Status: C4.2b1 prepared; local/CI and staging acceptance pending

## Scope

C4.2a's identity foundation is locally and CI verified: 24 infrastructure tests,
governance 158/521 and full suite 447/2,997, no skips; Pint, PHPStan, dependency
audit and diff checks passed. The user confirmed both CI jobs green. No identity
stack or application workload has been deployed.

The existing HTTP staff middleware resolves synthetic credentials and rejects
production. A cryptographically valid Cognito token is not a local staff grant;
offline JWT verification does not check Cognito revocation. C4.2b therefore has
two implementation batches: this verification/mapping boundary, then live
revocation/key distribution/private client and HTTP integration. This batch does
not change middleware, routes, workload counts or STAFF_AUTH_ENABLED. Its services
are internal preparation components, not an activated authentication gateway.

## Token verification

Add firebase/php-jwt ^7.2.1 (resolved 7.2.1) and explicit ext-openssl. Composer
resolution installs this one package without updating existing dependencies.
Use its RSA/JWK and JWT signature routines, not custom signature implementation.
Pin accepted keys to RSA, RS256, signature use and 2048-4096 bits. A token may not
select an external key URL or embed its own trusted key. Headers other than alg,
kid and optional typ=JWT fail, including crit/jku/jwk/x5u/b64 extensions.
Accept canonical unpadded base64url segments; bound token/header/payload size.

Require the configured exact af-south-1 Cognito issuer and client_id,
token_use=access and the exact whitespace-separated furaia-staff/access scope.
ID tokens, HMAC/none algorithms, altered signatures, unknown keys, another
pool/client, missing scopes and malformed tokens fail closed. This implementation
does not configure OAuth resource binding or accept a caller-selected audience.
The required scope is only API entry, never PROPOSE/APPROVE or another business
permission. Restrict configuration to this staging region and scope.

Require canonical UUID subject, jti and origin_jti, and integer iat/exp/auth_time.
Expiry is strictly in the future, iat is not future, lifetime is positive and at
most 900 seconds, auth_time is no later than iat and at most eight hours old.
Optional nbf must be a nonnegative integer no later than now. No clock leeway
is granted by these checks even if another library consumer sets global leeway.
Use the machine clock and maintain time synchronization. Real token acceptance,
claim formats and managed-login behavior still need actual staging evidence.

The returned VerifiedCognitoIdentity contains issuer, subject, token/family IDs
and issue/expiry times only. Email and Cognito groups are discarded. This value
means signature/claim verification, not Cognito session validity or MFA attestation.
Token and key errors return null without logging tokens or exception payloads;
future HTTP wiring must add safe unavailable/invalid diagnostics without disclosure.

## Trusted key bundle

TrustedCognitoKeys reads an absolute operator-controlled local file, with no
network fetch, discovery, token URL or fallback. On each verification it reads
and validates at most 64 KiB of JSON, an exact issuer, integer fetched_at, and a
list of one to eight distinct public signature keys. Private RSA fields,
invalid components, duplicate kids, wrong algorithms and weak keys fail closed.
The whole bundle fails if any member is invalid; silently dropping bad entries
is not permitted. Future, missing, invalid, unreadable or stale bundles fail.
The age bound defaults to 3,600 seconds, may be tightened but never disabled or
extended past 3,600. This is a staff public-key bound; the independent governance
snapshot freshness bound remains 90 seconds and is unchanged.

fetched_at is an assertion by a trusted distributor, not proof supplied by Cognito.
A future separately reviewed distributor must fetch only the configured issuer's
JWKS over authenticated TLS, timestamp only successful verified retrievals and
atomically publish the bundle. Appending a new local timestamp to old keys is
forbidden. Runtime must not control the keys or timestamp. Do not embed a real
pool's long-lived key set in the application image or git. No distributor,
automatic refresher, key secret, key upload or AWS network operation is added now.
The isolated ECS workloads need a proven trusted distribution path before SSO.

Reading every call makes key removal, rotation and staleness effective without
restarting a long-lived PHP process. Publication must use atomic replacement;
partial reads fail closed. File-system ownership/permissions and actual delivery
are deployment acceptance requirements; a timestamped file is not a trust root
against an attacker who can replace it. The permissive JSON duplicate-member
behavior of the underlying decoder is not an independent canonical JSON guarantee.

## Immutable subject binding

Create staff_external_identities with ID, staff_user_id FK, exact pool issuer,
UUID subject, creation time and nullable revocation time. Unique issuer/subject
preserves a subject's original binding permanently; a partial unique index permits
at most one active binding per issuer/local staff member. A trigger rejects
identity-field/creation-time edits and deletion, and makes revocation final.
Revoke PUBLIC access; the grants script explicitly revokes all runtime privileges
then grants SELECT only. No runtime provisioning, rebinding, revocation or deletion
is added. Do not grant UPDATE merely to enable SELECT FOR UPDATE; the resolver
uses one read-only join against the current local staff row.

The reviewed provisioning operator must bind a known Cognito subject to the
correct existing staff member after independently verifying identity. Never
auto-link by email, create staff/grants from claims, or map token groups to money
permissions. Provisioning is not automated here and no real binding is created.
Suspended/disabled staff or revoked/missing bindings do not resolve. Local status
and binding are re-read on each resolve, without an authentication result cache.
DB availability failures propagate rather than authorizing a cached principal.

Supervised account replacement revokes the old binding and inserts a new subject
binding for the same local staff ID. That preserves existing maker-checker actor
identity and prevents account replacement itself from changing proposer identity.
The old issuer/subject cannot be reused or restored. Replacement must be audited
and separately authorized; a provisioning workflow with approvals remains pending.
No concurrency guarantee against disable after the authorization read is claimed.

ResolveCognitoStaffIdentity produces the existing StaffPrincipal only from a
verified token and current active explicit binding. credentialId identifies the
external binding UUID, not a staff_credentials row. Business authorization stays
in existing scoped StaffAuthorizationService and maker-checker services. Runtime
permissions on other existing staff tables remain trusted application capabilities;
this is not SQL RLS or protection against a compromised table owner.

## Required next batch and operational gates

Before HTTP use, implement real Cognito session/revocation validation with a
bounded timeout and fail-closed outage behavior, trusted JWKS distribution into
isolated tasks, and explicit middleware routing with no synthetic fallback in
staging/production. Current OAuth scopes omit aws.cognito.signin.user.admin;
do not assume a GetUser revocation check is already authorized. Review the
service/scope/private-endpoint integration in that batch. Token signatures,
short lifetimes or local binding revocation do not assert global Cognito revocation.

The actual reviewer client must implement PKCE S256, state/nonce binding, exact
redirects, secure token/session storage, refresh rotation and logout. Settle private
DNS/TLS/access and enrollment/recovery inputs before activation. Verify passkey
user verification and password/TOTP bootstrap with actual Cognito identities.
Preserve current maker-checker and disabled-gate FINAL replay behavior. No real
money, deployment, AWS resource, account modification or notification is authorized.

## Acceptance

Run real RSA unit tests first, then mandatory PostgreSQL runtime mapping and
constraint tests, existing staff/governance regressions, Pint, PHPStan, full
no-skip PostgreSQL/Redis suite, infrastructure validation, Composer audit and both
CI jobs. Tests generate RSA keys only in automated test fixtures; production
uses operator-supplied actual public keys. Do not substitute a fake verifier in
mapping tests or silently skip database/grant checks.

## References

- https://docs.aws.amazon.com/cognito/latest/developerguide/amazon-cognito-user-pools-using-tokens-verifying-a-jwt.html
- https://docs.aws.amazon.com/cognito/latest/developerguide/token-revocation.html
- https://github.com/googleapis/php-jwt

Reviewed on 2026-10-01. Passing these tests does not complete staff SSO, independent
security review, staging operational drills or live-money readiness.

Preparation verification passed: real RSA unit tests 30 / 108, Pint, PHPStan,
platform requirements, Composer audit (no advisories), and all three template
validations with 24 infrastructure cases. The preparation runtime is PHP 8.3;
Windows PHP 8.2 remains the user acceptance baseline. The 12 PostgreSQL binding
cases could not execute here; full-suite attempt returned 489 cases, 321 errors
and 50 skips without database/Redis services. No PostgreSQL/full-suite pass is
claimed, and those skips do not satisfy acceptance. Require user no-skip output
and both CI jobs before proceeding to C4.2b2.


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
