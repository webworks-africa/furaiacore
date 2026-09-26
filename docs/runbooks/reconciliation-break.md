# Runbook: Reconciliation break

## Trigger
Any of:
- `reconciliation_exceptions` table receives a row with severity `HIGH`
  or `CRITICAL`.
- Daily reconciliation returns `reconciled = false`.
- A daily equation variance exceeds the configured threshold.
- A safeguarding variance exists between customer liabilities and
  safeguarding cash.

## First five minutes
1. Record the exception id, category, provider, amount, and settlement
   date.
2. Do not modify the observation or exception rows.
3. Do not auto-balance the amount.
4. Page finance and the reconciliation owner.

## Containment
- Continue to accept new money commands unless a second exception of the
  same category is opened within the same hour for the same provider.
- Disable the affected provider route if two or more duplicate
  observations land for the same instruction.
- Preserve raw statement files and their hashes.

## Evidence to preserve
- The original statement file bytes and the sha256 that produced the
  observation.
- The observation row and its match state at the time of detection.
- All rail instructions for the settlement date, regardless of state.
- The customer-facing operations tied to those instructions.
- The safeguarding bank cash statement for the same date.

## Diagnosis
1. Confirm the exception category:
   - `UNMATCHED_OBSERVATION`: provider claims money moved, we do not have
     an instruction.
   - `DUPLICATE_OBSERVATION`: two observations match one instruction, or
     two instructions match one observation.
   - `MISSING_OBSERVATION`: we have an instruction, provider has no
     statement row.
   - `AMOUNT_MISMATCH`, `CURRENCY_MISMATCH`, `DIRECTION_MISMATCH`:
     attribute-level divergences.
   - `AMENDED_FILE`: a statement was reissued for the same date with
     different content.
2. For `UNMATCHED_OBSERVATION`, look for an orphan instruction or an
   unrecorded inbound that bypassed the rail adapter.
3. For `DUPLICATE_OBSERVATION`, check whether the provider resent a row
   with a different hash, or whether the instruction was matched twice.
4. For `MISSING_OBSERVATION`, check settlement timing and cut-off.

## Decision authority
- Category `UNMATCHED_OBSERVATION` above the daily threshold: finance
  controller.
- Category `DUPLICATE_OBSERVATION`: reconciliation owner, with finance
  sign-off before any correction posting.
- Category `MISSING_OBSERVATION` beyond the provider's settlement window:
  finance controller and provider account manager.

## Recovery
- Correct via a new posting only. Never edit or delete existing rows.
- For a genuine duplicate external execution, open a recovery case with
  the provider and record the expected return in `reconciliation_
  exceptions` until funds are returned.
- Close the exception only when:
  - the corrected state matches the provider statement,
  - the safeguarding tie-out passes,
  - finance has countersigned the resolution.

## Escalation
- Reconciliation owner.
- Finance controller.
- Provider account manager.
- Compliance officer if the break involves customer money at risk.

## Post-incident
- Add the exact pattern to `ReconciliationTest`.
- If the parser or matcher is at fault, fix and re-run the affected
  statement end-to-end.