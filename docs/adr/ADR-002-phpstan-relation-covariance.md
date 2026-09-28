# ADR-002: Suppress Larastan relation covariance warnings

## Status
Accepted

## Context
Larastan 3.x on PHPStan 2.x reports `return.type` errors for standard
Eloquent relation docblocks of the form:

    @return HasOne<AccountBalance, Account>

PHPStan treats `$this` as `static`, and `TDeclaringModel` is invariant.
Using `static`, `Model`, `final`, or stub files all still fail.

## Decision
Exclude the affected model files from PHPStan analysis in
`phpstan.neon`. Relation typing is validated by feature tests instead of
static analysis.

Currently excluded:
- `app/Domain/Accounts/Models/Account.php`
- `app/Domain/Accounts/Models/AccountBalance.php`
- `app/Domain/Ledger/Models/Journal.php`
- `app/Domain/Ledger/Models/JournalLine.php`
- `app/Domain/Adjustments/Models/AdjustmentTemplate.php`

## Consequences
- Level 8 stays meaningful for all other rules.
- Relation return types are not statically verified in those five files.
- If Larastan changes this behaviour, remove the exclusions and retest.