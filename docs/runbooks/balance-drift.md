# Runbook: Balance drift

## Trigger
Any of:
- `post_journal` raises `negative balance` where policy allows negative
  and the balance is not expected to be negative.
- A reconciliation query comparing `account_balances.posted_minor` to a
  replay of posted `journal_lines` differs for any account.
- A daily reconciliation run returns `reconciled = false`.
- An operations alert `balance_drift` fires.

## First five minutes
1. Record the UTC time, legal entity, currency, and the detecting query.
2. Do not edit the ledger, projections, or audit tables. Do not issue
   compensating postings.
3. On-call engineer opens an incident and pages finance.
4. Incident commander is the on-call engineering lead until finance takes
   ownership of the accounting resolution.

## Containment
- Disable new money commands for the affected legal entity and currency
  via the feature flag `furaia.money_writes_enabled` (or the equivalent
  admission control for that entity).
- Read-only views remain available and are marked "stale as of <time>".
- Do not delete outbox, inbox, or provider events.

## Evidence to preserve
- A WAL snapshot of the primary database.
- The detecting query and its output, saved verbatim.
- All audit rows since the previous clean daily reconciliation.
- The outbox and inbox rows for the affected operation ids.
- Any provider callbacks or statement files referenced by the affected
  rail instructions.
- Traces and structured logs from the last clean reconciliation.

## Diagnosis
1. Compare total posted amount by currency and legal entity against a
   direct replay of `journal_lines`.
2. For each mismatched account, list every journal line posted against it
   since the previous clean daily reconciliation.
3. Check whether a `post_journal` call ever ran with a projection that
   was missing (search logs for `missing projection`).
4. Check whether a recently deployed migration changed a constraint,
   index, or projection maintenance code path.
5. Check for duplicate journal posting keyed on the same `event_id` or
   `(operation_id, posting_kind)`.

## Recovery
- If projection drift only (replay matches journals, projection differs):
  1. Rebuild the projection in an isolated environment.
  2. Obtain finance confirmation that the rebuilt projection matches the
     journal replay.
  3. Deploy the projection under a controlled migration.
- If a true financial loss or duplicate external execution:
  1. Contact the provider. Freeze related instructions.
  2. Open a reconciliation exception.
  3. Prepare a compensating correction with maker-checker approval,
     reason, and evidence. Never edit in place.

## Recovery checks before resuming
- Replay of `journal_lines` equals `account_balances.posted_minor` for
  every affected account.
- Sum of customer liability balances equals safeguarding cash.
- Daily reconciliation equation passes.
- Unresolved exposure quantified and approved by finance.
- Incident commander, finance, and security approve resumption.

## Escalation
- Engineering: on-call lead.
- Finance: controller.
- Compliance: officer on call.
- Legal: counsel on call for any customer-facing or regulatory
  communication.
- Notification timing decided by counsel under applicable rules.

## Post-incident
- Written post-incident review within five business days.
- Regression test added to the invariant suite.
- If the drift was caused by an operational procedure, update this
  runbook.