# BF1 local operation and acceptance

AWS deferred. This batch adds seven working sandbox account-holder routes, settings,
contacts, operator-provisioned membership/account approval and exact calculation.
Read implementation-plan.md and ../openapi/business-finance-bf1.json. No quotations,
invoices, payment links, notifications, public checkout or staff oversight APIs are
implemented/advertised by BF1. It does not enable any AWS/staff/provider feature.

## Preparation and database permissions

Apply the complete batch files together. Keep the default test DB on the migrator
role and the existing separate pgsql_app connection pointed at real furaia_app.
Use only the dedicated local test database with existing credentials; RefreshDatabase
and DatabaseMigrations are destructive TEST fixtures, not production migration tools.
The local PostgreSQL role/grant bootstrap must already exist as for prior batches.
Tests apply the complete grant script after migrations. No new ledger privileges are
added, no money projection is changed and no synthetic seed financial flow is run.

Migration creates bf_businesses, bf_memberships, bf_receiving_accounts, bf_settings,
bf_contacts and two lock-only SECURITY DEFINER functions owned by the migrator.
PUBLIC EXECUTE is revoked and app execution explicitly granted in furaia_app.sql.
Tenant access is enforced by application/domain services; this is not database
row-level security against compromised runtime credentials. The functions do no DML, use fixed pg_catalog/pg_temp search_path and explicit public
relations, and expose no membership write or ledger bypass. Runtime cannot insert,
update or delete business/membership/account approval rows, delete contacts, or alter
contact/settings scope columns. Existing bank role grants remain in force.

For manual local usage, an independently reviewed operator must provision a
SANDBOX ACTIVE business referencing an existing same-tenant/legal-entity owner
customer, ACTIVE membership for each existing customer principal with explicit
permissions, and active receiving-account associations. No self-service business
registration/membership/grant API is included; BF1 intentionally requires trusted
provisioning until a governed administration batch exists. Do not promote every
personal customer to a business. BF1 associates current CUSTOMER-owned wallets with a business; it does not
reclassify bank accounts or implement corporate KYC/onboarding. Business IDs must
be supplied from trusted provisioning until business discovery/administration APIs
are added. The default owner fixture in tests is synthetic,
not legal/business identity evidence. Tenant/owner scope is revalidated by services.
Use existing token issuance outside runtime; no passwords/tokens are placed here.

Supported permissions are finance.view, contacts.write, settings.write,
documents.draft, documents.issue, documents.share, credit, refund and export. Only
the first four are used by BF1 routes. Unknown/wildcard permissions confer nothing.
Staff principals/recipient tokens do not inherit customer rights. Business membership
permission checks live in the services; direct PHP callers cannot bypass them.
Business/owner/member suspension or grant revocation denies current requests and
old private FINAL responses. Membership/account rows stay locked through the
transaction, preventing a concurrent committed revocation from crossing the write.
Provisioning transactions should lock business before membership/customer rows and
be bounded; deadlocks/timeouts fail/retry, never authorize. The app saves/restores
the prior lock_timeout and limits each lock wait to 3 seconds. A conflict returns
BUSINESS_FINANCE_BUSY / HTTP 503 / retryable=true; same-key retry is safe.

Receiving account selection requires a current approved association, OPEN customer
account owned by that business's owner in the exact tenant/legal entity and an
enabled currency. Membership does not let an employee choose their personal bank
account. A formerly selected but now revoked account denies settings viewing/replay;
settings.write can explicitly clear receiving_account_id=null to repair that link.
This is association selection, not authorization of an actual collection.

## API behavior

Paths are under /api/v1/businesses/{business}/finance and require the existing
sandbox customer bearer token. GET settings; PATCH settings; GET/POST contacts;
PATCH contacts/{contact}; POST contacts/{contact}/archive; POST calculations.
Account-holder dashboard is the intended client. Partner scope and authorized
staff oversight will be added separately, without a permission bypass.

Settings/contact mutations require Idempotency-Key [A-Za-z0-9._:-], 1..128 chars.
Fingerprints canonicalize object-key order while preserving list order; UUID scope
case is normalized. Same scope/key + different payload returns 409. FINAL replay
returns the original body after CURRENT authorization/selected-account checks;
failures roll back the claim and audit. Consequential mutations do not automatically
expire/delete keys in this batch. Scope includes actor, business, tenant, action and
resource so one user's private response is not replayed to another member.

PATCH settings/contact and archive require integer expected_version. Initial
settings and newly created contacts have version 0; each successful change increments
once. Stale values return STATE_CONFLICT / 409. Settings PATCH merges top-level
content; supplied address replaces its whole previous object. Address must have at
least one supported field. No HTML rendering/URL fetch/logo upload is performed;
clients must render all text as text, not trusted HTML. Settings always expose the
fixed calculation_rule_version; it cannot be overridden by a caller. Default currency must be enabled; tax_rules store unique IDs/labels and exact
0..100 exclusive-tax percentages with six-place precision. Preview accepts explicit
line rates; later issued documents must snapshot selected configured rules. Tax identifiers
are configurable descriptive strings, not verification or electronic tax invoices.
Contact EMAIL preference requires email and is not a consent/compliance assertion.
BF1 records preferences but sends nothing. Sensitive audit metadata contains only
business/resource IDs and version; no settings/contact content or tokens.

Body bound 65536 bytes. Unknown input/scope fields, floats for money/quantities,
unsupported currency, excessive lines/precision and overflow are rejected. Error
codes use the existing envelope/request ID. Lists return data + next_cursor, default
20/max 100, ordered UUID cursor; archived contacts stay listed with archived=true.
No contact deletion/unarchive is supported. Drafting/viewing/calculation are
nonmonetary and do not consult MoneyWritesGate; actual collection/refund initiation
and public traffic limits remain prerequisites for later batches. BF1 adds no
public endpoints and does not mislabel advisory headers as enforced limits.

Exact calculation accepts quantity/rates as decimal STRINGS, unit_minor as integer
STRING and returns integer minor amounts, exponent and fixed rule version. Gross
rounds per line, then discount, net, exclusive tax, total; each rounding is HALF_UP
at minor unit. Totals are sums of rounded line amounts. No inclusive/compound taxes,
aggregate discount, FX or tax-authority compliance is claimed. Supported currency
registry and enabled flag are authoritative. See implementation-plan.md for bounds.

## One complete verification command on Windows

Ensure PostgreSQL, real Redis and Docker Linux are running, and keep the previously
working local test environment (including Redis 127.0.0.1:6380 where configured).
The script installs pinned Python test tooling, clears config, runs focused BF1
unit/feature/runtime/two-session tests, Pint, PHPStan and offline OpenAPI validation,
then the previous full acceptance chain (browser/Node, full no-skip PHP, mandatory
Redis, infrastructure, image checks, audit and whitespace). It never deploys or sends.

powershell -NoProfile -ExecutionPolicy Bypass -File infrastructure/tests/verify_business_finance_bf1.ps1

In CI, all pushes still trigger both jobs. Main test job installs Python contract
tooling after Composer and validates official OpenAPI schema + actual Laravel route
inventory before PHPUnit; actual success/error response fixtures also validate
against contract components. All BF1 integration tests require PostgreSQL and real
runtime role, never SQLite/skips. Two-session tests use committed fixtures with
3-second app lock waits and 5-second server statement timeouts, no polling sleeps.

Review only BF1-FILES.txt for staging after complete local acceptance. Exclude
caches, local reports, .env and credentials. Push and require BOTH CI jobs green
before BF2. Local/CI code acceptance is separate from live provider and staging proof.
