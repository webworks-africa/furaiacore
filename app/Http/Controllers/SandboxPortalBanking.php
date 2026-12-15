<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Application\Queries\GetStatement\GetStatementHandler;
use Domain\BusinessFinance\Services\BusinessFinanceService;
use Domain\Errors\ResourceNotFoundException;
use Domain\Identity\Models\SandboxToken;
use Domain\Identity\ValueObjects\SandboxPrincipal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;
use UnexpectedValueException;

final class SandboxPortalBanking
{
    public const VIEW_PERMISSION = 'banking.read';

    public function __construct(
        private readonly BusinessFinanceService $finance,
        private readonly GetStatementHandler $statements,
    ) {}

    public function allowed(SandboxToken $token, string $business): bool
    {
        try {
            $this->finance->authorized($this->principal($token), $business, self::VIEW_PERMISSION, static fn (): array => []);

            return true;
        } catch (ResourceNotFoundException) {
            return false;
        }
    }

    /** @return array<string, mixed> */
    public function read(SandboxToken $token, string $business, ?string $accountId = null): array
    {
        if ($accountId !== null && ! Str::isUuid($accountId)) {
            throw new ResourceNotFoundException('Account not found.');
        }

        return $this->finance->authorized($this->principal($token), $business, self::VIEW_PERMISSION, function () use ($token, $business, $accountId): array {
            $scope = DB::table('bf_businesses')->where('id', $business)->where('tenant_id', $token->tenant_id)->first();
            if ($scope === null) {
                throw new ResourceNotFoundException('Business not found.');
            }

            $query = DB::table('bf_receiving_accounts as r')
                ->join('accounts as a', 'a.id', '=', 'r.account_id')
                ->join('account_balances as balance', 'balance.account_id', '=', 'a.id')
                ->join('currencies as currency', 'currency.code', '=', 'a.currency')
                ->where('r.business_id', $business)
                ->where('r.tenant_id', $token->tenant_id)
                ->where('r.active', true)
                ->where('a.tenant_id', $token->tenant_id)
                ->where('a.legal_entity_id', $scope->legal_entity_id)
                ->where('a.owner_id', $scope->owner_customer_id)
                ->where('a.owner_kind', 'CUSTOMER')
                ->where('a.state', 'OPEN')
                ->where('currency.enabled', true)
                ->whereIn('a.currency', ['KES', 'USD'])
                ->orderBy('a.code')
                ->select(['a.id', 'a.currency', 'balance.posted_minor', 'balance.reserved_minor']);

            $freshness = ['asOf' => now()->utc()->format('Y-m-d\TH:i:s\Z'), 'stale' => false];
            if ($accountId === null) {
                return [...$freshness, 'items' => $query->get()->map(fn (stdClass $row): array => $this->account($row))->all()];
            }

            $row = $query->where('a.id', $accountId)->first();
            if ($row === null) {
                throw new ResourceNotFoundException('Account not found.');
            }

            $link = DB::selectOne('SELECT CASE WHEN public.bf_lock_receiving_account(?::uuid, ?::uuid, ?::uuid) THEN 1 ELSE 0 END AS allowed', [$token->tenant_id, $business, (string) $row->id]);
            if ($link === null || (int) $link->allowed !== 1) {
                throw new ResourceNotFoundException('Account not found.');
            }

            // The business link and membership above authorize this specific account.
            // Core's statement query additionally checks its actual owner and legal entity.
            $owner = new SandboxPrincipal('CUSTOMER', (string) $scope->owner_customer_id, $token->tenant_id);
            $statement = $this->statements->handle($owner, (string) $scope->legal_entity_id, (string) $row->id, null, 50);
            if ($statement === null) {
                throw new ResourceNotFoundException('Account not found.');
            }

            $items = array_map(static function (array $entry): array {
                /** @var array{amount_minor: int} $amount */
                $amount = $entry['amount'];

                return [
                    'id' => (string) $entry['id'],
                    'side' => (string) $entry['side'],
                    'amountMinor' => (string) $amount['amount_minor'],
                    'postingKind' => (string) $entry['posting_kind'],
                    'postedAt' => Carbon::parse((string) $entry['posted_at'])->utc()->format('Y-m-d\TH:i:s\Z'),
                ];
            }, $statement['items']);

            return [...$freshness, 'account' => $this->account($row), 'items' => $items];
        });
    }

    /** @return array<string, string> */
    private function account(stdClass $row): array
    {
        $id = (string) $row->id;
        $currency = (string) $row->currency;
        $posted = (string) $row->posted_minor;
        $reserved = (string) $row->reserved_minor;
        if (! is_numeric($posted) || ! is_numeric($reserved)) {
            throw new UnexpectedValueException('Invalid ledger balance.');
        }

        return [
            'id' => $id,
            'name' => $currency.' receiving account',
            'currency' => $currency,
            'maskedNumber' => '•••• '.substr($id, -4),
            'ledgerMinor' => $posted,
            'heldMinor' => $reserved,
            'availableMinor' => bcsub($posted, $reserved, 0),
            'status' => 'Active',
        ];
    }

    private function principal(SandboxToken $token): SandboxPrincipal
    {
        return new SandboxPrincipal($token->subject_kind, $token->subject_id, $token->tenant_id);
    }
}
