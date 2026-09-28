# Runbook: Suspected manual adjustment fraud

## Trigger
Any of:
- A PT-15 manual adjustment is proposed or executed outside normal
  hours or by an operator with no prior adjustment history.
- Multiple PT-15 adjustments share the same `case_reference` or
  `evidence_uri` in a short window.
- A reconciliation exception is resolved with `ACCEPT_AS_VALID` or
  `CONFIRM_BREAK` but the underlying discrepancy is not cleared.
- A pattern of adjustments between the same account pair, or with the
  same amount, above a threshold.
- A staff credential is used from a new IP or device after a long
  dormancy.
- An operations reviewer reports a suspicion.

## First five minutes
1. Record the UTC time, all affected case ids, template ids, journal
   ids, and staff ids.
2. Do not delete any case, journal, execution, or audit rows.
3. Do not contact the suspected staff member.
4. Page the security officer and the finance controller. Notify the
   incident commander.

## Containment
- Revoke the suspected staff credentials immediately:
  `php artisan furaia:staff-revoke-credential --token=<plaintext>`
  or via a direct update to `staff_credentials.revoked_at`.
- Suspend the staff user:
  `UPDATE staff_users SET status = 'SUSPENDED' WHERE id = <id>;`
- Disable the affected adjustment template:
  `UPDATE adjustment_templates SET status = 'SUSPENDED' WHERE id = <id>;`
- Do not delete the maker-checker cases. They are evidence.
- If the pattern involves a specific legal entity, disable money writes
  for that entity and currency via the feature flag.

## Evidence to preserve
- All `maker_checker_cases` rows proposed or decided by the staff user
  in the last 90 days.
- All `maker_checker_executions` rows for those cases.
- All `journals` with `reference_kind = 'maker_checker_case'` and
  `reference_id` matching those case ids.
- All `journal_lines` for those journals.
- All `audit_events` for the affected staff user, cases, and journals.
- Staff credential issuance and revocation history.
- IP addresses and user agents from structured logs.
- Any evidence URIs referenced by the affected cases.

## Diagnosis
1. Reconstruct the chain: proposal → approval → execution → journal.
2. For each executed case, verify that the approval was made by a
   distinct staff user with the correct role and grant.
3. Verify that no case was approved after expiry or in a state other
   than PROPOSED at the time of approval.
4. Verify that no case was executed more than once (multiple
   `maker_checker_executions` rows with state SUCCEEDED for the same
   case).
5. Verify that each journal posts to the account pair the template
   named, and that the amount matches the approved payload.
6. Cross-check against the corresponding reconciliation exception or
   provider statement where applicable.

## Decision authority
- Security officer: classify the incident and lead the investigation.
- Finance controller: decide whether money moved incorrectly and the
  exposure amount.
- Legal: customer and regulator notification decisions.
- Incident commander: coordinate containment and recovery.

## Recovery
- Freeze all further adjustments by the suspect.
- For each invalid adjustment, prepare a compensating adjustment with
  a distinct maker and checker, a reason code, and evidence.
- Do not modify or delete the original journal. Compensate via new
  postings.
- Restore the affected account balances to the state they should have
  been in.
- Reconcile the daily equation after corrections.

## Recovery checks before resuming
- The suspect's credentials are revoked and the staff user is
  suspended.
- All suspect adjustments are accounted for and compensated where
  required.
- The daily equation passes and the safeguarding tie-out passes.
- The security officer, finance controller, and incident commander
  agree to resume.

## Escalation
- Security officer.
- Finance controller.
- Compliance officer.
- External counsel.
- If customer funds or data are involved, the privacy owner and the
  regulator as advised by counsel.

## Post-incident
- Written post-incident review within five business days.
- Regression test added to the maker-checker suite.
- Update the maker-checker grant policy if the pattern exploited a
  missing control.
- Review whether the affected adjustment template should remain
  ACTIVE or be retired.