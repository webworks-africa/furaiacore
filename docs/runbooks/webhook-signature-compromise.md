# Runbook: Webhook signature compromise

## Trigger
Any of:
- A callback fails HMAC verification for a key that is known good.
- A callback arrives with an unknown `X-Fake-Signature-Kid`.
- A callback body matches a known instruction but the timestamp is
  outside the allowed skew.
- A provider operator notifies us of a key compromise.
- Anomalous distribution of callback outcomes for one key id.

## First five minutes
1. Record the provider, key id, callback count, and the earliest and
   latest suspicious timestamps.
2. Do not delete any `provider_events` rows.
3. Do not disable signature verification.
4. Page on-call engineering and the rail owner.

## Containment
- Rotate the compromised key:
  1. Register a new key id with the provider.
  2. Update `config/rail.php` `fake_keys` with the new id and secret.
  3. Restart the application to pick up the new config.
  4. Notify the provider to stop using the old key id.
- Reject all callbacks signed with the compromised key id until the
  provider confirms rotation.
- Do not accept unsigned callbacks as a fallback.

## Evidence to preserve
- All `provider_events` rows received in the compromise window,
  including raw body bytes and the sha256.
- The known-good and compromised key ids.
- Traces and logs of every callback that was accepted or rejected in the
  window.
- Any payload mismatches against instructions.

## Diagnosis
1. Identify the compromise window from the provider's notification or
   from anomaly detection.
2. For each callback in the window, determine whether it was
   accepted:
   - If accepted and the instruction state matches the callback, treat
     the change as valid but verify independently through the provider
     inquiry endpoint.
   - If accepted and the callback is inconsistent with the instruction
     (wrong amount, wrong payee), open a high-severity reconciliation
     exception.
3. Cross-check all state transitions in the window against the provider
   statement.

## Decision authority
- Rail owner: rotate and accept/reject callbacks.
- Finance controller: decide whether any money moved incorrectly.
- Security officer: incident classification and external notification.

## Recovery
- Complete the rotation.
- Reconcile every instruction whose state changed during the window.
- For any wrongly changed state, open a compensating journal with
  maker-checker.
- Resume accepting callbacks with the new key id.

## Recovery checks before resuming
- New key id verifies correctly for a signed test callback.
- Old key id is rejected.
- All instructions in the window reconcile against the provider
  statement.
- Any compensating postings are balanced and approved.

## Escalation
- Security officer.
- Provider security contact.
- Legal if the compromise affected customer data or funds.

## Post-incident
- Rotate any other key derived from the same secret.
- Add a test that a callback with the retired key id is rejected.
- Update the key rotation schedule if the provider supports periodic
  rotation.