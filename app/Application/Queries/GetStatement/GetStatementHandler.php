<?php

declare(strict_types=1);

namespace Application\Queries\GetStatement;

use Domain\Accounts\Models\Account;
use Domain\Identity\ValueObjects\SandboxPrincipal;
use Illuminate\Support\Facades\DB;

final class GetStatementHandler
{
    /**
     * @return array{items: list<array<string, mixed>>, next_cursor: string|null}|null
     */
    public function handle(
        SandboxPrincipal $principal,
        string $legalEntityId,
        string $accountId,
        ?string $cursor,
        int $limit,
    ): ?array {
        $account = Account::query()
            ->where('id', $accountId)
            ->where('legal_entity_id', $legalEntityId)
            ->where('tenant_id', $principal->tenantId)
            ->where('owner_kind', 'CUSTOMER')
            ->where('owner_id', $principal->subjectId)
            ->first();

        if ($account === null) {
            return null;
        }

        $builder = DB::table('journal_lines as l')
            ->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->where('l.account_id', $accountId)
            ->where('j.status', 'POSTED')
            ->orderByDesc('j.posted_at')
            ->orderByDesc('l.id')
            ->select([
                'l.id',
                'l.side',
                'l.amount_minor',
                'l.line_no',
                'j.id as journal_id',
                'j.posting_kind',
                'j.reason_code',
                'j.posted_at',
            ]);

        if ($cursor !== null) {
            /** @var array{posted_at?: string, id?: string}|null $decoded */
            $decoded = json_decode(base64_decode($cursor, true) ?: '', true);
            if (is_array($decoded) && isset($decoded['posted_at'], $decoded['id'])) {
                $builder->where(function ($b) use ($decoded): void {
                    $b->where('j.posted_at', '<', $decoded['posted_at'])
                        ->orWhere(function ($b2) use ($decoded): void {
                            $b2->where('j.posted_at', '=', $decoded['posted_at'])
                                ->where('l.id', '<', $decoded['id']);
                        });
                });
            }
        }

        $rows = $builder->limit($limit + 1)->get();

        $nextCursor = null;
        if ($rows->count() > $limit) {
            $last = $rows->pop();
            if ($last !== null) {
                $nextCursor = base64_encode(json_encode([
                    'posted_at' => $last->posted_at,
                    'id' => $last->id,
                ], JSON_THROW_ON_ERROR));
            }
        }

        $items = array_values($rows->map(function ($row): array {
            return [
                'id' => $row->id,
                'journal_id' => $row->journal_id,
                'posting_kind' => $row->posting_kind,
                'reason_code' => $row->reason_code,
                'side' => $row->side,
                'amount' => [
                    'amount_minor' => (int) $row->amount_minor,
                ],
                'line_no' => (int) $row->line_no,
                'posted_at' => $row->posted_at,
            ];
        })->all());

        return ['items' => $items, 'next_cursor' => $nextCursor];
    }
}
