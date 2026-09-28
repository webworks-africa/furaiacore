# ADR-003: X-Request-Id policy

## Status
Accepted

## Context
Operators need a stable correlation id across API responses, logs,
traces, and audit rows.

## Decision
- Every HTTP response carries an `X-Request-Id` header.
- If the incoming request supplies a valid UUID in `X-Request-Id`, it is
  reused.
- If the header is missing or invalid, the server generates a UUIDv7.
- The request id is stored on the request and echoed in the error
  envelope as `error.request_id`.
- The request id is captured in audit and outbox rows where applicable.

## Consequences
- Clients can correlate their request with Furaia responses and audit.
- An invalid incoming id is silently replaced; the response always has
  one.
- The request id is not a security token. It is a correlation handle
  only.