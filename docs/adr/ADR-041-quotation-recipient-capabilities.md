# ADR-041: sandbox quotation recipient capabilities (BF2b1)

2026-10-21. AWS deferred. BF2a local acceptance665 tests/4278 assertions,
142 infrastructure tests and both CI jobs confirmed by user. No provider/staging
or live-money evidence is implied.

## Complete batch boundary

BF2b1 delivers manual capability sharing/replacement/revocation, public JSON view
and exact-revision accept/reject. No emails, notification jobs, PDFs, checkout or
money commands. BF2b2 must add actual notification delivery through existing
OutboxPublisher/OutboxWorker, retries and attempt/failure visibility as a separate
related batch. We deliberately do not enqueue an event that the current default
outbox dispatcher would log and falsely describe as delivered. Manual sharing
has no delivery-status claim. Issuance does not depend on notification success.

Local/testing only, disabled by default via BF_RECIPIENT_ACCESS_ENABLED=false.
Production and staging cannot enable these endpoints in this batch; deployment,
production customer identity, public ingress and operational controls remain
separate work. No AWS configuration is needed to run local acceptance.

## Capabilities and replay

bf_quote_shares belongs to exact tenant/business/quote/revision and issuer customer.
Only current documents.share membership can create/revoke. Creation requires an
undecided current issued revision, exact aggregate version, issued buyer name/
email, and expiry strictly future, <=7 days and <=quotation valid_until. New share
revokes every prior capability for that quotation in the same locked transaction.

32 random bytes encoded64 lowercase hex characters. Persist SHA256 hash only;
never plaintext, reversible ciphertext, URL, outbox payload, audit payload or
idempotency response. First creation response returns token once with no-store.
FINAL replay returns original committed metadata with token_available=false;
this explicit one-time-secret exception affects only share creation, never money
command FINAL replay. A lost response requires a new key to replace the share;
this revokes the old capability. No secret-recovery endpoint exists.

Use X-Quotation-Token header for public requests. Never put token in a query/path,
email log, shell history or analytics. Current backend provides no hosted recipient
page: a later frontend may place a capability in an HTTPS URL fragment, remove it
from history immediately, keep it in memory and send the header. That UI is not
implemented or verified here. Recipient responses are no-store/no-referrer,
JSON/nosniff/CSP default-src none. Do not render plain text fields as HTML.

Capability eligibility is checked on every call, including decision replay:
current business/member/issuer/owner state and documents.share grant via the BF1
lock function; nonrevoked/unexpired capability, current issued revision and
quotation validity. Revoked issuer membership invalidates previously issued shares.
A recipient never becomes a customer-dashboard principal, partner or staff actor.
Uniform404 for unavailable capabilities/scope. Public exceptions are handled before
Laravel's debug renderer can expose request headers. No raw exception/token logging.

## Decision and lifecycle

bf_quote_decisions is append-only, primary key(quote_id,revision), composite FK
binds share to exact quote/revision. ACCEPTED or REJECTED is separate from document
state: bf_quotes.state remains ISSUED; private resource decision shows the terminal
current-revision decision. Existing BF2a FINAL bodies may lack this new optional
field and must replay unchanged. A decided revision cannot be cancelled/revised
through the private service; DB trigger also blocks further aggregate updates.
Issued revision snapshot and decision evidence remain immutable. Future BF3
conversion must check ACCEPTED decision and unique exact source revision.

Public decision input: exact integer revision, decision ACCEPTED/REJECTED,
acknowledged=true and Idempotency-Key. It records bound issued recipient name/
email, share reference, revision, decision and database timestamp. This identifies
the intended recipient and capability used; bearer possession does NOT prove a
verified person's identity, email delivery, legal signature or tax compliance.

Same still-valid share/key/input replays the decision without another business
transition or decision audit event. Same key/different input ->409 fingerprint
conflict; different key/decision after terminal decision ->409. Expired/revoked
capabilities cannot replay private information indefinitely. No monetary operation
exists here, so these capability rules do not change existing monetary FINAL replay.
Each allowed view/retry is separately audited using IDs/revision only, without PII.

All mutation, invalidation and decision paths lock the quote row; public access
then re-reads capability and current authority. Two-session bounded tests cover
in-flight decision vs cancellation, revision vs acceptance, revocation vs acceptance.
Expiry is checked after lock acquisition at exact UTC instant. PostgreSQL timeout/
deadlock/serialization errors become retryable503 and rollback. Audit failure
rolls back new share/revocation, decision and version together. Number/snapshot/
balance remain unchanged; MoneyWritesGate is not consulted for nonmonetary work.

## Rate enforcement and remaining operational scope

ADR-004 amended for these public routes only. Native phpredis connection with
bounded connect/read timeouts, separate Redis DB default2. Atomic two-key Lua
limits: IP60/minute across routes; capability views20/minute; decisions5/minute.
An IP is direct REMOTE_ADDR, not a client-supplied forwarded header; shared NAT
clients share that budget. Redis hash-tag keeps keys in one slot; keys contain
app-key-HMAC address and token hash only. No raw IP/token. Missing/invalid Redis,
configuration or unsupported client fails closed503; no array fallback. Existing
advisory headers preserve enforced route values. Exhaustion returns429 and actual
Retry-After. These fixed windows are not a global DDoS/gateway control; shared
proxy handling/global budgets/tenant quotas/public deployment remain R1 work.

Public request body<=8192 bytes, capability header<=256 bytes (valid token exactly
64), JSON only, query parameters forbidden. Public response explicitly includes
number/revision/validity, seller and buyer names, terms, lines/tax selection and
calculation/decision/time. It excludes recipient email/address/phone, tenant,
customer/business/contact IDs, seller tax identifiers and payment instructions.
No cookies, browser redirect or customer assertion is evidence of payment.

## Verification

Run complete BF2b1 verifier. New tests require actual Redis and PostgreSQL/runtime
sessions; no integration skip is introduced. Actual public response is validated
against OpenAPI; existing BF2a contract accommodates optional decision for preserved
older FINAL bodies. Full contract inventory19 routes. Full existing mandatory
suite, Pint/PHPStan, browser/infrastructure/container/dependency checks and both
CI jobs still required. Local/CI completion, delivery/provider integration and
staging evidence are separate statuses. Acceptance notes report executed results.
