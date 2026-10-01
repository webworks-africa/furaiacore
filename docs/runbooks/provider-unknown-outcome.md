# Runbook: Provider UNKNOWN outcome

## Trigger
Any of:
- `RailAdapter::submit` returns `UNKNOWN`.
- A provider timeout occurs after the instruction was accepted.
- A callback has not arrived within the provider's stated settlement
  window.
- Conflicting callbacks are received for one instruction.
- Inquiry endpoint is unavailable.

## First five minutes
1. Record the operation id, instruction id, provider reference, amount,
   currency, and the UTC time of the ambiguous moment.
2. Confirm the instruction is in `UNKNOWN` state. If it is `SUBMITTED`
   with no callback, treat it as `UNKNOWN` for operational purposes.
3. Page the on-call engineer and the rail owner.
4. Do not retry submission unless the provider contract guarantees stable
   idempotency for the same provider reference.

## Containment
- Do not mark the operation paid. Do not mark it failed.
- Do not release the hold.
- Preserve the clearing obligation until authoritative evidence exists.
- Publish the operation state as `UNKNOWN` to customer-facing views with
  a "pending provider confirmation" message.

## Evidence to preserve
- Raw submission request and response bytes, including headers.
- Any callback bytes and signature headers.
- The inquiry request and response, if attempted.
- The provider's published settlement window and cut-off times.
- The instruction row and its version history.

## Diagnosis
1. Query the provider inquiry endpoint with bounded retry and backoff.
2. Ingest any signed callback. Correlate on provider reference, amount,
   currency, payee, and timestamp.
3. Pull the provider statement file for the settlement date. Do not
   discard the raw file.
4. Cross-check against the safeguarding bank cash statement.

## Decision authority
- If the provider confirms success: post once, reconcile, close.
- If the provider confirms non-execution: reverse or release as
  applicable.
- If evidence conflicts: high-severity exception, pause the route, page
  finance.
- If evidence is absent: escalate to the provider. Set an age threshold
  (default 24 hours) after which a controlled manual decision is
  required.

## Recovery checks before closing
- Exactly one authoritative source proves the outcome.
- The corresponding journal is posted and reconciled.
- The hold is either captured or released exactly once.
- The customer-facing state matches the ledger.

## Escalation
- Rail owner first.
- Provider account manager second.
- Finance for any exposure above the daily threshold.
- Legal for regulatory notification decisions.

## Post-incident
- Add the specific provider ambiguity pattern to the FakeRailAdapter
  scenario catalogue so a regression test can prove handling.
- Update the provider capability manifest with the observed behaviour.

## Prepared SUBMITTING recovery (ADR-023)

The new consumer records inbox completion with its result/posting transaction.
For SUBMITTING (or a legacy inbox claim with PENDING), it permits retry only when
the selected adapter declares stable idempotent submission, positive retention
and timeout, and the original instruction creation time leaves enough retention
for that timeout. The same provider reference and unchanged recorded command
are required. Creation time is conservative; do not refresh it to extend a window.
An existing legacy inbox row does not prove external completion and is not deleted.

Unsupported/expired retention, command/provider/reference mismatch or stale result
raises an error. Outbox backoff/dead-letter applies; SUBMITTING holds remain
protected from expiry. A dead letter does not mean a provider failed or no money
moved. Escalate and retain the hold until authoritative evidence and controlled
resolution exist. Do not reset state to PENDING, change the reference, delete
inbox rows or alter command/creation time to bypass these checks.

UNKNOWN results are recorded atomically and not blindly resubmitted by this
consumer. No automated inquiry/reconciliation-to-settlement command is added.
The inquiry DTO has no definitive never-submitted outcome. Bounded inquiry,
signed callbacks and provider statements remain operational evidence, not
permission to invent a new submission reference or release an uncertain hold.

This batch is prepared; local/CI and staging acceptance remain pending. Staging
later must terminate the synthetic worker after claim and after simulated provider
acceptance before local completion, recover through the outbox, and prove one
provider effect plus one dispatch posting under actual reference idempotency.
Use bounded fault injection and verify active holds and outbox ownership. Do not
interpret deterministic same-session tests as actual process-kill proof.

Before a later authorized rollout, stop old consumers and wait for in-flight
requests to finish. Do not run old early-inbox consumers beside the new version.
Existing zero-fee OUT/IN event shapes are validated; missing or incompatible
legacy payloads require manual review rather than guessed command reconstruction.
The application trusts its internal event/state writes; these checks do not
provide SQL isolation from a compromised runtime role.

Existing direct submission final-result mappings and early/out-of-order callbacks
need dedicated finality review before enabling a real provider. This repair
prevents late submission responses from overwriting newer state; it does not
repair every callback/settlement ordering case. No provider calls, notifications
or deployment are authorized by preparing or testing this batch.
