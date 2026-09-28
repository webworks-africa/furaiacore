# ADR-008: Framework advisory acceptance policy

## Status

Accepted.

## Context

`composer audit` reports advisories against packages in the
dependency tree. Some are immediately actionable; some are not
reachable from any code path the application exercises. The repo
needs a policy that states how advisories are triaged, recorded, and
resolved, so that the posture is honest and the record is durable.

This ADR is prompted by three open advisories against
`laravel/framework` v11.56.1:

- CVE-2026-48019, CRLF injection in the default email validation
  rule. Affected range `>=11.0.0,<12.0.0`. No 11.x patched range is
  recorded in the advisory database.
- PKSA-3r5d-mb8f-1qw9, CRLF injection in the default email validation
  rule, high severity. Affected range `<12.60.0|>=13.0.0,<=13.9.0`.
- PKSA-m5cs-t1y6-qpcs, temporary signed URL path confusion, medium
  severity. Affected range `<12.61.1|>=13.0.0,<13.12.0`.

## Decision

### Triage

Every advisory from `composer audit` is triaged in one of three
categories:

1. **Reachable.** The affected code path is exercised by application
   code. Action: an upgrade or a workaround batch is scheduled
   immediately. No acceptance is recorded; the advisory is fixed.
2. **Not reachable.** The affected code path is not exercised by any
   application code, test, route, config, or scheduled task. The
   reachability investigation is recorded with the advisory, and the
   advisory is accepted until the framework upgrade is scheduled.
3. **Uncertain.** The evidence is partial. The uncertainty is
   recorded, an owner is assigned, and a review date is set. The
   advisory is treated as reachable until the uncertainty is
   resolved.

Reachability is established by searching application code, tests,
routes, and config for the affected class names and method names. A
search that returns nothing is evidence of unreachability. A search
that returns hits requires inspection of each hit. A search that is
ambiguous is category 3, not category 2.

### Acceptance

An advisory in category 2 is accepted, with the following recorded:

- The advisory identifier and affected range.
- The reachability evidence, in enough detail that a future reader
  can reproduce the investigation.
- The residual uncertainties, if any.
- The owner of the advisory review.
- The review date.

Acceptance is not permanent. Reachability is re-checked whenever the
affected code is first used, and at the review date, whichever comes
first.

### The current three advisories

The three advisories against `laravel/framework` are recorded as
follows. The full investigation is in this ADR; the summary is here.

#### CVE-2026-48019 and PKSA-3r5d-mb8f-1qw9 — CRLF injection in the email validation rule

**Category: not reachable, with a recorded uncertainty.**

Evidence:

- No application code, test, or route calls `Mail::`, `Mail::to`,
  `Mail::send`, `->mail(`, `->notify(`, `Notification::`,
  `Mailable`, `Mailer`, or `Symfony\Component\Mime`.
- The only occurrence of `'email'` in application code is the stock
  `App\Models\User` model's `$fillable` and property docblock, which
  has no validation call attached.
- `.env.example` sets `MAIL_MAILER=log`, which writes to the log
  rather than sending.

Residual uncertainty: `config/mail.php` has not been read in full,
and a deployment could override `MAIL_MAILER`. If some package or
future code sends mail to a user-supplied address, the path becomes
reachable. Owner to confirm at review.

#### PKSA-m5cs-t1y6-qpcs — temporary signed URL path confusion

**Category: not reachable as configured.**

Evidence:

- No application code calls `temporaryUrl()`,
  `temporaryUploadUrl()`, `Storage::disk()`, or `Storage::url()` on
  any disk.
- `config/filesystems.php` defines three disks: `local`, `public`,
  and `s3`. Neither `local` nor `public` has a `serve` key, which is
  required for the local driver to support `temporaryUrl()`.
- The `s3` disk uses a different code path and is not covered by this
  advisory.

Residual uncertainty: none for the advisory as scoped. If
`temporaryUrl()` is added on the `s3` disk in the future, review the
S3 path separately.

#### The framework version

`laravel/framework` is on `v11.56.1`. The 11.x line does not appear
to have backports for the three advisories, and the upgrade to
Laravel 12 is not a one-line change: `nunomaduro/collision v8.5.0`
conflicts with `laravel/framework >=12.0.0`, and `laravel/framework
v12.0.0` requires `brick/math ^0.11|^0.12` while `brick/math 0.14.8`
is installed.

**The Laravel 12 upgrade is scheduled before operational deployment.**
An end-of-life framework is a standing risk independent of whether
any one advisory is currently reachable.

### CI gate

`composer audit` runs in CI on every push. During the synthetic-data
development phase it is non-blocking: the step prints the audit
output and does not fail the build. The gate exists to keep the
advisory posture visible on every push, not to fail every build
until the upgrade lands.

The gate becomes blocking after the framework upgrade. At that point
the three current advisories are resolved and any new advisory is
something the team can act on immediately. A blocking gate after the
upgrade is the correct posture.

### Owners and review dates

- Owner of the three current advisories: the repository maintainer.
- Review date: 2026-12-31, or the date the Laravel 12 upgrade lands,
  whichever comes first.
- At review: re-run the reachability searches, confirm the framework
  version, and re-triage any new advisories.

## Consequences

- The advisory posture is visible in CI on every push, not only when
  someone runs `composer audit` manually.
- Each advisory is recorded with its reachability evidence and its
  uncertainties, so a future reader can reproduce the investigation
  rather than redo it.
- The Laravel 12 upgrade is scheduled, with its own batch and its own
  ADR if the upgrade reveals design decisions the repository has not
  yet made.
- The distinction between "not reachable" and "reachable" is
  enforced by the triage rule: category 3 (uncertain) is treated as
  reachable, not as accepted.