# ADR-002: Suppress Larastan relation covariance warnings

## Status
Accepted

## Context
Larastan 3.x on PHPStan 2.x reports return.type errors for standard
Eloquent relation docblocks like `HasOne<AccountBalance, Account>`.

## Decision
Ignore the specific message pattern in `phpstan.neon`. Relation typing
is validated by feature tests rather than static analysis.

## Consequences
- Level 8 remains meaningful for all other rules.
- Relation return types are not statically verified.