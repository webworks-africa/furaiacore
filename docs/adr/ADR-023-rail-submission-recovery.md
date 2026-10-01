# ADR-023: Conservative rail submission recovery

Date: 2026-10-01
Status: Accepted; locally and CI verified; staging pending

## Existing crash window

RailSubmitConsumer committed inbox claim and SUBMITTING before the external call.
A timeout, process termination or later posting failure left the inbox committed;
redelivery returned immediately on duplicate claim and could publish the outbox
while the instruction remained SUBMITTING. Outbox expiry recovery alone could
not repair that suppressed consumer work. The response application also lacked
state/version fencing, so a late response could overwrite newer instruction state.

## Decision

Lock the instruction, require PENDING or SUBMITTING for external submission,
validate the original recorded outbox command and selected provider, then persist
SUBMITTING with a new instruction version. Do not claim inbox before the call.
After the external response, lock the instruction again and require the same
SUBMITTING version and unchanged command. Apply existing result/financial effects
and claim the inbox in that transaction. Posting, hold, result or inbox failures
roll back completion together. A crash after durable completion is a no-op on
redelivery. Durable SUBMITTED/UNKNOWN/final/exception states are not resubmitted.

A legacy committed inbox row is not proof of provider completion. For SUBMITTING
or PENDING with such a row, allow retry only if the adapter's manifest matches
the provider, declares idempotentSubmit, positive retention and positive maximum
timeout. Use database clock: created_at must not be in the future and creation
plus retention must exceed now plus declared timeout. Creation is a conservative
lower bound on first submission, not a timestamp that retries can extend.
Do not delete legacy inbox claims. A false completion claim return is acceptable
only because the instruction/result/effects transaction is the completion authority.

Reuse the same reference, operation, direction, currency, amount, destination
and existing zero fee. Validate scalar types strictly against the recorded event;
canonicalize destination object keys while preserving list order and scalar types.
OUT expects destination; IN expects the recorded payer_reference. Future fee or
command shape support requires an explicit contract change, not guessing. Preserve
stored IN direction instead of the previous hardcoded OUT adapter command.
Require response reference to match. Unknown instruction/command/provider mismatch,
unsupported/expired recovery or a late state/version returns an error, never a
silent successful uncertain retry. Outbox backoff and maximum attempts still apply.

## Safety limits

Automatic recovery relies on a trusted, independently verified adapter idempotency
contract and bounded call duration. The current adapter is synthetic; no real
provider guarantee is established by its manifest or test mock. If retention is
unsupported or expired, leave SUBMITTING unchanged and protect its hold. Dead
letters are operational uncertainty, not non-execution proof. Keep the original
reference, creation time and command; never reset state or clear inbox to bypass.

Overlapping attempts may call the same provider reference. State/version fencing
protects local result application, not the external provider effect; stable
provider idempotency is essential. A response losing the version race is rejected,
then outbox redelivery observes durable newer state. The version is not an
external distributed lock. Request and response are outside/inside the respective
transactions; consumer interruption cannot atomically undo an external effect.

UNKNOWN is not automatically resubmitted or settled. The inquiry DTO lacks a
never-submitted outcome and no inquiry-to-posting recovery runner is introduced.
Existing signed callback and direct final-result settlement behavior needs its
own ordering/finality review before real-provider activation. This repair prevents
late submission overwrite but does not prove every callback interleaving safe.
Internal event/state writes remain trusted; no SQL isolation or tamper-proof event
boundary is added. Gates, FINAL customer replay and 90-second snapshots are unchanged.

## Acceptance tests

Fifteen new tests use real PostgreSQL under asserted furaia_app, with controlled
adapter responses only. Cover new inbox timing and terminal replay, uncertain
external exception and same-command retry (also while the command gate is disabled),
legacy inbox, non-idempotent/zero/expired retention, due-hold protection, command
drift, response-reference mismatch, late reject versus newer completion, real
post_journal overflow rollback, denied inbox INSERT rollback, actual outbox retry,
definitive reject release, UNKNOWN retention and inbound collection direction.
All prior rail/outbox/transaction/governance assertions remain intact.

Catch simulated external exceptions inside the role transaction so the committed
SUBMITTING claim remains visible rather than accidentally rolling it back in a
test wrapper. Failure tests verify financial effects, hold, instruction and inbox.
Deterministic same-session interleaving proves version guards, not actual concurrent
provider calls. Outbox/lease tests retain bounded two-session coverage. No unbounded
worker loops, sleeps, platform skips or fake database/authorization are introduced.

Run focused recovery, rail/outbox/transactions, governance, Pint, PHPStan, full
suite, dependency audit, diff checks and both CI jobs. Staging needs actual bounded
process termination before and after synthetic provider acceptance, retained
reference effects and local completion evidence. Independent real-provider
contract tests are required before real rail activation.

## Rollout and preparation

No migration or privilege change. Stop old consumers before a later authorized
code rollout and ensure in-flight external calls ended; mixed early-inbox/new
consumer versions are unsafe. Existing incomplete/incompatible event commands
require controlled manual review, not automatic payload backfill.

PHP syntax, Pint and PHPStan passed in the isolated PHP 8.3 preparation runtime.
Focused PHPUnit failed before tests ran due to AssertionSucceededSubscriber
bootstrap. No PostgreSQL pass count is claimed here. Windows PHP 8.2 and both CI
jobs remain acceptance requirements. No resources, provider/AWS sends, deployment
or live-money enablement occurred. Audit serialization, staff identity, AppConfig
approval and operational staging evidence remain separate outstanding work.


## Local and CI acceptance

On 2026-10-01, local acceptance passed: recovery 15 tests / 320 assertions;
rail/outbox/transaction regressions 83 / 1,008; governance 158 / 521; full suite
433 / 2,851, no skips. Pint (345 files), PHPStan, dependency audit and diff
checks passed. The user confirmed green CI. Staging termination and independent
real-provider evidence, UNKNOWN resolution and callback finality remain pending.
