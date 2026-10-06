# ADR-034 — Guarded Cognito HTTP identity

Status: prepared; complete local and CI acceptance pending. No staging activation.
Date: 2026-10-06

## Context

ADR-033 prepares private synchronous session checks, but staff.auth still resolves
only synthetic staff credentials. Signature/session/binding services already
exist and must be reused, with business authorization remaining local.

## Decision

STAFF_AUTH_DRIVER defaults to synthetic, preserving existing synthetic behavior.
An explicit cognito driver requires STAFF_AUTH_ENABLED plus literal staging,
APP_DEBUG=false, session_transport=broker, session_broker_enabled=true and
session_check_enabled=true. Production remains rejected under the existing
production-environment guard; unknown drivers deny without fallback. These
settings do not create routes or enable any infrastructure workload.

Cognito requests require one Authorization header, exact Bearer scheme and a
three-segment ASCII JWT no longer than 16,384 bytes. No query/cookie credential
or synthetic fallback is accepted. Unsafe requests deny before initializing
ResolveCognitoStaffIdentity. Safe requests reuse its real signature verification,
trusted key freshness, uncached session check and current explicit local binding
and ACTIVE staff checks. Only a successful principal reaches the next handler.
Transport, binding/database and resolver initialization exceptions return a
sanitized UNAUTHENTICATED envelope with the request ID; underlying details and
tokens are not logged by this middleware. Availability monitoring remains an
operational requirement; generic denial deliberately does not distinguish users.

No permission comes from the JWT groups, email or successful authentication.
Each protected business handler must still invoke scoped local authorization and
its existing maker-checker controls. This change adds no business endpoints.
Revocation after an authorization read remains a separate concurrency limitation;
these tests do not prove prevention of every revocation race.

Synthetic mode preserves its existing local/non-production behavior. Selecting
Cognito disables synthetic fallback for that request. Deployment activation
must explicitly select Cognito; this batch does not declare synthetic mode safe
for staging staff access. Real staging staff access remains prohibited until the
complete reviewer client, private HTTPS access and operational matrix pass.

## Verification

No-DB guard tests cover disabled/unsafe environment/debug/transport flags,
unknown driver, missing/malformed/combined/duplicate/oversized headers,
synthetic token rejection and sanitized failures without resolver initialization.
Real mandatory PostgreSQL tests use the actual middleware and test-only HTTP
routes under furaia_app: signature/session/binding resolution, uncached outage
and recovery, local disable/revoke, and current scoped grants. Existing synthetic
HTTP behavior is exercised and cannot fall back when Cognito is selected.
Only external AWS service boundaries are replaced in automated tests.

StaffAuthMiddleware is now included in PHPStan. Existing exclusions for the
other three middleware files remain explicit; no new ignore/baseline is added.
Full no-skip tests, infrastructure validation, audit, isolated image checks and
both CI jobs remain batch acceptance criteria. Actual Cognito, Lambda endpoint,
IAM/DNS/latency/revocation and browser integration require staging evidence.

## Deferred next batch

Reviewer authorization-code PKCE S256, state/nonce, exact redirect handling,
secure token handling and refresh serialization, private DNS/TLS/access and
end-to-end HTTP acceptance. Do not infer those capabilities from middleware
verification. AppConfig dual approval and C3.1/C3.2 operations remain pending.
