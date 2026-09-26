# ADR-005: Audit semantics for committed vs rejected money commands

## Status
Accepted

## Context
Command handlers run inside a database transaction. If the handler throws,
the transaction rolls back. Audit rows written inside that transaction are
rolled back too.

Two different needs exist:

1. A durable record of money that actually moved.
2. A durable record of money commands that were rejected before any money
   moved.

These are not the same obligation and must not be conflated.

## Decision

### Committed money writes
- Audit rows for successful postings (`operation.succeeded`,
  `operation.reserved`, `operation.received`) are written inside the same
  transaction as the journal.
- If the transaction commits, the audit row commits.
- If the transaction rolls back, no money moved, so the audit row is
  discarded with it.

The audit event is a record of a real money mutation. It must never exist
without the mutation it describes.

### Rejected attempts
- A rolled-back transaction must not be the only record of a rejected
  attempt.
- Rejections that are meaningful to operations, security, or compliance
  are recorded in a separate, transaction-independent sink.
- That sink is the request log and, when applicable, an operational
  exception record (see `reconciliation_exceptions` for reconciliation
  rejects, and future `access_events` for auth failures).

Concretely:
- A rejected internal transfer (`INSUFFICIENT_AVAILABLE_FUNDS`) is
  captured by the HTTP layer: the response body includes the error code,
  the request id, and the timestamp. The request is logged at `warning`
  level with the code and no PII. No audit row inside the money
  transaction.
- A rejected authentication or authorization attempt is captured by
  middleware and written to a separate, append-only access log.
- A reconciliation exception is written by the reconciliation engine in
  its own transaction, independent of any money transaction.

## Consequences
- Audit events always describe money that moved. This makes the audit
  hash chain an honest record of the ledger.
- Rejected attempts live in log and exception stores, outside the money
  transaction. This is where an investigator looks.
- Do not "write the audit first, then roll back". It creates a false
  record.
- Do not "write the audit outside the transaction" for a successful
  money write. It creates an audit row with no matching journal.