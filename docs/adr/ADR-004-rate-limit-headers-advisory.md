# ADR-004: Rate-limit headers are advisory

## Status
Accepted

## Context
Clients need to know how much budget remains. Real enforcement is
delegated to the API gateway and, in future, to per-tenant quotas. The
application emits headers but does not yet enforce limits itself.

## Decision
- Every response includes `RateLimit-Limit`, `RateLimit-Remaining`, and
  `RateLimit-Reset`.
- On `429` responses, `Retry-After` is set to the window length.
- Until per-route and per-tenant quotas are configured, the headers are
  informational only.

## Consequences
- Clients can throttle themselves.
- The headers must not be relied on for security or capacity control.
- When real limits land, the same headers become authoritative and the
  middleware is replaced with a proper limiter.
## Amendment: BF2b1 recipient enforcement (2026-10-21)

The original advisory policy remains for existing routes. The new public quotation
view/decision routes enforce atomic Redis fixed windows before domain access:
60 requests/minute per direct network address across both routes, plus20/minute
per capability for views and5/minute for decisions. No process/array fallback.
Invalid Redis/configuration fails closed503; exhausted budget returns429 with
Retry-After. Token keys are SHA256 hashes; address keys use app-key HMAC. Trusted
proxy/client-address design must be reviewed before a public deployment; supplied
forwarded-address headers cannot choose the budget identity. Shared NAT addresses
share the IP budget. Fixed windows permit bursts at boundaries; gateway/global
capacity protection and tenant quotas are still pending R1 work.

The global advisory-header middleware preserves headers from an enforced route;
it must not overwrite its actual remaining budget or Retry-After. Recipient
responses prohibit caching and referrers; no URL bearer/query capability. Real
Redis tests are mandatory in CI and local complete acceptance. This amendment
does not claim enforcement on unrelated existing account/staff routes or readiness
for public production deployment. Recipient access is disabled by default and
blocked outside local/testing environments in this batch.
