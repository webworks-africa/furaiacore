# ADR-001: R1 synthetic scope

## Status
Accepted

## Context
R1 is the first release of the KES financial core. Live-money requires
external decisions (G01 issuer/sponsor, G02 safeguarding model) that are
not yet settled.

## Decision
R1 ships first as a synthetic-money core:
- KES only.
- A fake rail adapter with HMAC-signed callbacks.
- No FX, cross-border, rewards, credit, or partner self-service.
- No real provider integration.

Real rails and non-KES currencies are enabled only after signed provider
agreements, the safeguarding model, and per-currency accounting review.

## Consequences
- The ledger, idempotency, outbox, audit, holds, and reconciliation
  shapes are proved before real money is at risk.
- Provider-specific quirks are deferred to the integration phase.
- `post_journal` remains the only money-write gateway in all cases.