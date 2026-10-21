-- Runtime role privileges for furaia_app.
-- Apply after every migrate:fresh or schema-changing migration.
-- Never grant direct UPDATE/DELETE on journals, journal_lines, account_balances.

-- Read/insert-only on the ledger gateway tables.
GRANT SELECT, INSERT ON journals TO furaia_app;
GRANT SELECT, INSERT ON journal_lines TO furaia_app;

-- Read-only on projections. Writes happen inside post_journal (SECURITY DEFINER).
GRANT SELECT ON account_balances TO furaia_app;

-- Accounts, currencies, legal entities, customers.
GRANT SELECT, INSERT ON accounts TO furaia_app;
GRANT SELECT, INSERT ON currencies TO furaia_app;
GRANT SELECT, INSERT ON legal_entities TO furaia_app;
GRANT SELECT, INSERT ON customers TO furaia_app;

-- Transactions domain.
GRANT SELECT, INSERT, UPDATE ON operations TO furaia_app;
GRANT SELECT, INSERT, UPDATE ON idempotency TO furaia_app;

-- Audit and outbox.
GRANT SELECT, INSERT, UPDATE ON outbox TO furaia_app;
GRANT SELECT, INSERT ON inbox TO furaia_app;
GRANT SELECT, INSERT ON audit_events TO furaia_app;

-- Explicitly revoke anything the app role does not need on ledger tables.
REVOKE UPDATE, DELETE ON journals FROM furaia_app;
REVOKE UPDATE, DELETE ON journal_lines FROM furaia_app;
REVOKE INSERT, UPDATE, DELETE ON account_balances FROM furaia_app;

-- Posting function is the only money write.
GRANT EXECUTE ON FUNCTION post_journal(uuid) TO furaia_app;

-- Sequences.
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO furaia_app;

GRANT SELECT ON holds TO furaia_app;
REVOKE INSERT, UPDATE, DELETE ON holds FROM furaia_app;
GRANT SELECT, INSERT, UPDATE ON rail_instructions TO furaia_app;
GRANT SELECT, INSERT ON provider_events TO furaia_app;

GRANT SELECT, INSERT, UPDATE ON external_observations TO furaia_app;
GRANT SELECT, INSERT ON reconciliation_matches TO furaia_app;
GRANT SELECT, INSERT, UPDATE ON reconciliation_exceptions TO furaia_app;

GRANT SELECT, INSERT, UPDATE ON reconciliation_runs TO furaia_app;

GRANT SELECT, INSERT, UPDATE ON staff_users TO furaia_app;
GRANT SELECT, INSERT, UPDATE ON staff_credentials TO furaia_app;
GRANT SELECT, INSERT, UPDATE ON staff_roles TO furaia_app;
GRANT SELECT, INSERT, UPDATE ON staff_role_permissions TO furaia_app;
GRANT SELECT, INSERT, UPDATE ON staff_grants TO furaia_app;
GRANT SELECT, INSERT, UPDATE ON maker_checker_cases TO furaia_app;
GRANT SELECT, INSERT, UPDATE ON maker_checker_executions TO furaia_app;
GRANT SELECT, INSERT, UPDATE ON adjustment_templates TO furaia_app;
GRANT SELECT, INSERT, UPDATE ON adjustment_template_reason_codes TO furaia_app;
GRANT SELECT, INSERT, UPDATE ON product_registry TO furaia_app;
GRANT SELECT, INSERT, UPDATE ON customer_onboarding_policies TO furaia_app;

-- Synthetic onboarding: allow only the customer fields verification changes.
-- Column UPDATE also permits SELECT FOR UPDATE on customers in PostgreSQL.
GRANT UPDATE (state, risk_tier, kyc_version) ON customers TO furaia_app;

-- Governed maker-checker KYC: evidence freeze token and optimistic lock counter.
-- State is already permitted above; identity and scope columns remain immutable.
GRANT UPDATE (kyc_lock_version, kyc_evidence_sha256) ON customers TO furaia_app;

-- Token issuance/revocation stays outside this runtime onboarding grant.
GRANT SELECT ON sandbox_tokens TO furaia_app;

-- Only zero initialization; no amount parameter or projection UPDATE capability.
GRANT EXECUTE ON FUNCTION public.initialize_customer_account_balance(uuid, uuid, uuid) TO furaia_app;


-- Reservation transitions change only reserved_minor and hold state.
GRANT EXECUTE ON FUNCTION public.reserve_customer_hold(uuid, uuid, uuid, text, bigint, timestamptz) TO furaia_app;
GRANT EXECUTE ON FUNCTION public.resolve_customer_hold(uuid, text) TO furaia_app;

-- External staff subject bindings are provisioned only by a reviewed operator.
REVOKE ALL ON staff_external_identities FROM furaia_app;
GRANT SELECT ON staff_external_identities TO furaia_app;

-- Business Finance: provisioning/grants/account approval are operator-only.
REVOKE ALL ON bf_businesses, bf_memberships, bf_receiving_accounts, bf_settings, bf_contacts FROM furaia_app;
GRANT SELECT ON bf_businesses, bf_memberships, bf_receiving_accounts, bf_settings, bf_contacts TO furaia_app;
GRANT INSERT ON bf_settings, bf_contacts TO furaia_app;
GRANT UPDATE (receiving_account_id, content, version) ON bf_settings TO furaia_app;
GRANT UPDATE (content, version, archived_at) ON bf_contacts TO furaia_app;
GRANT EXECUTE ON FUNCTION public.bf_lock_business(uuid, uuid, uuid, text) TO furaia_app;
GRANT EXECUTE ON FUNCTION public.bf_lock_receiving_account(uuid, uuid, uuid) TO furaia_app;

-- BF2a: nonmonetary quotation content; no counter DML, history deletion or scope update.
REVOKE ALL ON public.bf_quote_counters, public.bf_quotes, public.bf_quote_revisions FROM furaia_app;
GRANT SELECT ON public.bf_quote_counters, public.bf_quotes, public.bf_quote_revisions TO furaia_app;
GRANT INSERT (id, business_id, tenant_id) ON public.bf_quotes TO furaia_app;
GRANT INSERT (quote_id, business_id, tenant_id, revision, content) ON public.bf_quote_revisions TO furaia_app;
GRANT UPDATE (state, current_revision, version, number, cancel_reason) ON public.bf_quotes TO furaia_app;
GRANT UPDATE (content, snapshot, issued_at) ON public.bf_quote_revisions TO furaia_app;
GRANT EXECUTE ON FUNCTION public.bf_next_quote_number(uuid, uuid, uuid) TO furaia_app;
GRANT EXECUTE ON FUNCTION public.bf_quote_currency(uuid, uuid, uuid, text) TO furaia_app;

-- BF2b1: hashed manual recipient capabilities and append-only revision decisions.
REVOKE ALL ON public.bf_quote_shares, public.bf_quote_decisions FROM furaia_app;
GRANT SELECT, INSERT ON public.bf_quote_shares, public.bf_quote_decisions TO furaia_app;
GRANT UPDATE (revoked_at) ON public.bf_quote_shares TO furaia_app;
