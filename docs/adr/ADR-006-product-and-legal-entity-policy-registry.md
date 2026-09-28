# ADR-006: Product and legal-entity policy registry

## Status
Accepted

## Context
Client requests must not be able to choose the legal entity, currency,
account class, normal side, spendable, or allows-negative flags for an
account. If they can, a misconfigured or malicious client can open an
account that violates the ledger's accounting invariants.

Customer onboarding and account opening also need to be gated by
onboarding policy, and that policy needs to be versioned so that changes
do not silently affect live customers.

## Decision
Introduce two registries.

### `product_registry`
One row per approved product, keyed by `(code, legal_entity_id, currency)`.
Names:
- `account_class` — LIABILITY for customer wallets.
- `normal_side` — CREDIT for customer wallets.
- `spendable`, `allows_negative`.
- `status`, `effective_from`, `effective_to`.

### `customer_onboarding_policies`
One row per `(tenant_id, legal_entity_id, currency, product_code, policy_version)`.
Names:
- `allowed`.
- `requires_kyc`.
- `min_kyc_tier`.
- `status`, `effective_from`, `effective_to`.

### Enforcement
- `POST /v1/accounts` accepts only `product_code` and `currency`. The
  service resolves the product from the registry and the legal entity
  from the onboarding policy. Everything else comes from the registry.
- `POST /v1/customers` resolves the legal entity the same way. The client
  cannot supply a legal entity.
- A unique index on `(tenant_id, owner_id, product_code)` where
  `owner_kind = 'CUSTOMER'` enforces one approved product per customer.
- Account and zero-balance row creation is one transaction.

## Consequences
- Product and onboarding policy changes are data changes, not code
  changes.
- Onboarding becomes versioned. A new policy version can be introduced
  without rewriting history.
- The client cannot bypass accounting invariants by choosing an account's
  class or side.
- A real KYC provider slots in behind the same state machine, without
  changing the registry shape.