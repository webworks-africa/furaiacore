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