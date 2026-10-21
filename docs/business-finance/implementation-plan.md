# Business Finance: repository-grounded design and BF1 acceptance

2026-10-20. AWS deferred. Synthetic customer API plus local PostgreSQL/Redis and
mandatory CI remain the development target. This plan precedes BF1 implementation.

## Inventory

| Existing implementation | Reuse / boundary |
| --- | --- |
| SandboxPrincipal + sandbox.auth | Customer subject/tenant; no business identity inferred from email or contact |
| customers / accounts / currencies | Current identity, approved owned receiving accounts, supported enabled currency/exponent |
| IdempotencyStore / PostgresIdempotencyStore | Transactional claim lock, fingerprint conflict and FINAL response; scope includes tenant/business/actor/action/resource |
| AuditSink / PostgresAuditSink | Transactional immutable audit chain; IDs/actions only, no contact/settings payloads |
| CollectionController / existing collection command and rail callback workflow | Later confirmed money effects; never repost when allocating |
| MoneyWritesGate / Redis governance snapshots | Actual payment initiation/financial effects later; drafting/settings/viewing/calculation stay available |
| outbox/inbox / PostgresOutboxWorker / recovery ownership | Later delivery and confirmed-event allocation; notification failure never rolls back issuance |
| MakerCheckerService / executor / current staff authorization | Later privileged staff credits/refunds; no customer permission converted into staff power |
| Current private reviewer/Cognito routes | Separate staff surface; no public checkout path or customer business membership inherited |

Missing: business registration/memberships/grants/approved account associations;
contacts/settings; document numbering/immutable revisions/acceptance/invoices/PDFs;
public hashed links and enforced limiter; allocations/reversal histories/refund
integration; delivery adapters/reminders/reports and HTTP staff oversight routes.
No frontend repository was inspected or integration compatibility assumed.

## BF1 data and authority

bf_businesses: UUID, tenant, legal entity, owner customer, SANDBOX environment,
ACTIVE/SUSPENDED state. Provisioned only by a reviewed operator, not self-service.
bf_memberships: business+tenant+customer, ACTIVE/REVOKED, explicit permission list.
bf_receiving_accounts: approved association to owner-customer account, active flag.
Those three tables are SELECT-only for furaia_app. A bounded SECURITY DEFINER
function only locks authorized scope rows FOR SHARE; it changes no data and has
fixed search_path/no dynamic SQL/PUBLIC execute revoked. It prevents concurrent
membership/business/customer revocation from committing across an authorized
transaction; operator lock ordering must follow business then membership/customer.
A second lock-only function validates/locks association and current account scope.
No ledger function or privilege is expanded.

bf_settings and bf_contacts carry tenant+business composite foreign keys. Scope
columns are immutable to runtime; contacts archive, never DELETE. Settings include
seller display identity/address/contact, plain text branding/payment instructions,
configurable tax identifiers, enabled default currency, configured exact exclusive-tax
rules (unique IDs/labels/rates) and approved receiving-account ID. No HTML, logo fetch,
URL/file upload, tax-authority claim or account registration is implemented. Contact
preference is NONE/EMAIL, never proof of consent or a delivery send in BF1.
Profile edits do not change provisioned business identity or historical snapshots.
Runtime column grants permit only content/version/archive updates. Membership
administration and account approval remain operator-only; no default wildcard grants.

Distinct permissions: finance.view, contacts.write, settings.write, documents.draft,
documents.issue, documents.share, credit, refund, export. Every service call checks
current customer kind, exact tenant/business/member, current grants, ACTIVE business
and member, valid owner identity and non-suspended current customer identities.
Inaccessible scope is 404. Receiving account must be approved, OPEN, owned by the
business owner, same tenant/legal entity, customer-kind, enabled currency. Revoked
association/account is denied even if a previous setting referenced it.

## Arithmetic contract (version BF1-HALF-UP-LINE-v1)

Input money = integer minor-unit STRING, no decimal money/float. Quantity is a
positive decimal string, at most nine integer digits and <=6 fractional digits; discount/tax percentages decimal
strings <=6 fractional digits, range 0..100. Currency registry supplies exponent
0..6; supported enabled codes only, no FX. At most 100 lines. Each unit amount is
0..999999999999; totals/intermediates after rounding <=9000000000000000.
For each line: gross = HALF_UP(quantity * unit_minor) to integer; discount =
HALF_UP(gross * discount_percent / 100); net = gross - discount; tax = HALF_UP(net *
tax_percent / 100); total = net + tax. Sum these integers across lines. Tax is
exclusive; no compound/inclusive tax or aggregate discount. Use installed locked
Brick Math BigDecimal (already Laravel dependency), never binary floating point.
Rates are caller-configured preview inputs, not a statutory tax policy. Later
issued revisions snapshot currency exponent, rule version, inputs and outputs.
No balance, operation, collection, hold or journal is created by BF1. Preview
accepts explicit line rates; later issuance must snapshot configured rule selection.

## Future state machines and schema

- Quote aggregate: DRAFT -> ISSUED -> ACCEPTED/REJECTED/EXPIRED/CANCELLED. Revision
  content freezes at issue; correction creates next DRAFT revision with source ID.
  Acceptance references exact immutable issued revision and recipient identity/time;
  recipient capability cannot authenticate to dashboard. Acceptance is denied after
  expiry/cancellation/replacement; accept/expire race serializes same quote row.
- Invoice document: DRAFT -> ISSUED -> CANCELLED only by explicit approved rules
  before collection, otherwise traceable issued credit notes. Payment state separate:
  UNPAID/PARTIAL/PAID; overdue derives from due date and outstanding. Atomic per-
  business series counters, immutable issued number/version/seller/buyer/items/totals.
  No deletion/reuse of issued numbers. Accepted quote conversion has unique source
  revision and idempotency claim; implemented alongside invoice service in BF3.
- Link: ACTIVE -> EXPIRED/REVOKED/REPLACED. Store hashes only; one-time returned token
  delivered through explicit outbox workflow; regeneration revokes old token and
  creates new one. No later recovery of stored plaintext. Public checkout before
  activation requires enforced rate limits, bounded responses and token redaction.
- Payment attempt: existing collection/rail operation state, including UNKNOWN.
  Redirect/customer assertion never settles. Gate-off denies new attempts before key
  claim; FINAL replay is preserved by existing monetary command semantics. Existing
  UNKNOWN callbacks/recovery are reconciled, not converted to success by link view.
- Allocation immutable event history: confirmed collection event -> allocations with
  unique event+invoice identifiers and locked invoice/payment limits. No second
  posting. Partial/multiple payments allowed; excess stays unapplied credit, not a
  negative outstanding. Reordered/duplicate events deduplicate via inbox/unique keys.
  Confirmed reversal appends compensating allocation and recalculates outstanding;
  original receipt/history remains traceable with reversal status. No UNKNOWN receipt.
- Credit note: DRAFT -> ISSUED with reason/source references; reduces receivable,
  does not move money. Refund separate existing controlled monetary command;
  pending/UNKNOWN refund is not paid. Maker-checker for privileged staff actions.
- Delivery attempt: PENDING/SENT/FAILED with bounded retry/dedup key per document
  version/recipient/channel; reminder dedup per invoice/rule/date. Never roll back
  issuance on notification failure. Aging/issued/collected/unapplied/refund reports
  separate by currency; no implied bank balance equality or implicit FX.

## Implementation sequence / explicit acceptance

| Batch | Scope | Acceptance |
| --- | --- | --- |
| BF1 | Boundary/settings/contacts/exact calculator + API contracts | Cross tenant/business/grant/account denials; archive and current revocation; runtime role allows content but denies scope/membership/ledger writes; exact rounding/overflow; idempotency replay/conflict/rollback; gate-off nonmoney access; no journals |
| BF2a | Private quotes/revisions/numbering/cancellation | Frozen snapshots, scoped current authority, exact expiry, bounded two-session numbering/issue contention, no money |
| BF2b1 | Manual secure recipient sharing/acceptance and public limits | Exact decision revision, hashed one-time capabilities, expiry/revision/revocation/decision races, real fail-closed Redis limits |
| BF2b2 | Automated quotation delivery through existing outbox | Bounded actual sends, persisted attempt/failure evidence, preference handling and retries without duplicate business effects |
| BF3 | Immutable invoices/PDF/share + quote conversion | Concurrent issue/conversion unique; frozen output; accepted-source reference; notification retries no reissue; no money posting |
| BF4 | Enforced public limiter/token/redaction + fake initiation | Invalid/revoked/expired link; amount/eligibility authoritative; request bounds; FINAL replay/gate-off denied key unused; public/private separation; no callback spoofing |
| BF5 | Confirmed allocation/receipts/partial/excess/reversals | Separate DB sessions concurrent limits; duplicate/reordered/forged callback; UNKNOWN no paid/receipt; rollback and runtime grants; no duplicate ledger post |
| BF6 | Credits/refund requests and staff oversight | History preserved, permissions/maker-checker, separate monetary refund/gate/idempotency/UNKNOWN |
| BF7 | Reminders/reports/delivery visibility | Dedup/retries/preference suppression; consistent aging/currency-separated measures; authorized ops reads |
| BF8 | Contract completion/dashboard guide/security/concurrency | Actual frontend workflow mapping; no undocumented endpoints; real Redis mandatory; local/CI evidence distinct from provider/staging |

BF1 OpenAPI describes only implemented BF1 paths. Later API families: quotations,
revisions/issue/share/accept/convert, invoices/issue/share/download, links/checkout,
allocations/receipts, credit-notes/refund-requests and receivables reports. Their
schemas will be added with working endpoints, not fake advertised routes.
All consequential mutations use Idempotency-Key, canonical fingerprint and scoped
claim; semantic conflict 409, concurrent request serialized and finalized replay.
BF1 key required even for settings/contact writes. Missing permissions are checked
before claiming or replaying; revocation prevents retrieval of previous private data.

## Verification / status

Run focused BF1 unit/feature contracts, Pint, PHPStan, mandatory full no-skip PHP
suite, OpenAPI route/schema validation, dependency audit and existing CI. Never
weaken existing tests or replace real Redis. No sends, providers, AWS activation or
live money. Code preparation, user local acceptance, CI acceptance, real provider
integration and staging proof are separate ROADMAP statuses. BF1 does not complete
unrelated staff APIs, production customer auth or operational hardening.

BF1 local/CI acceptance confirmed by user 2026-10-20 (full651/4159). BF2a is the
next prepared batch; see ADR-040 and bf2a-local-guide.md. Acceptance results must
be recorded separately from implementation; BF2b and BF3-BF8 remain pending.

BF2a local/CI confirmed by user (665/4278). BF2b1 prepared as the complete manual
recipient-access workflow; see ADR-041. BF2b2 automatic delivery is separate and
pending; no notification is claimed sent by BF2b1. AWS remains deferred.
