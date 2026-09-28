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