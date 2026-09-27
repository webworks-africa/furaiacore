<?php

declare(strict_types=1);

namespace Application\Queries\ListOperations;

use Domain\Transactions\Models\Operation;

final class ListOperationsHandler
{
    /**
     * @return array{items: list<array<string, mixed>>, next_cursor: string|null}
     */
    public function handle(ListOperationsQuery $query): array
    {
        $builder = Operation::query()
            ->where('tenant_id', $query->principal->tenantId)
            ->where('principal_id', $query->principal->subjectId)
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($query->kind !== null) {
            $builder->where('kind', $query->kind);
        }

        if ($query->state !== null) {
            $builder->where('state', $query->state);
        }

        if ($query->cursor !== null) {
            /** @var array{created_at?: string, id?: string}|null $decoded */
            $decoded = json_decode(base64_decode($query->cursor, true) ?: '', true);
            if (is_array($decoded) && isset($decoded['created_at'], $decoded['id'])) {
                $builder->where(function ($b) use ($decoded): void {
                    $b->where('created_at', '<', $decoded['created_at'])
                        ->orWhere(function ($b2) use ($decoded): void {
                            $b2->where('created_at', '=', $decoded['created_at'])
                                ->where('id', '<', $decoded['id']);
                        });
                });
            }
        }

        $rows = $builder->limit($query->limit + 1)->get();

        $nextCursor = null;
        if ($rows->count() > $query->limit) {
            /** @var Operation|null $last */
            $last = $rows->pop();
            if ($last !== null) {
                $nextCursor = base64_encode(json_encode([
                    'created_at' => $last->created_at->toIso8601String(),
                    'id' => $last->id,
                ], JSON_THROW_ON_ERROR));
            }
        }

        $items = array_values($rows->map(function (Operation $op): array {
            return [
                'id' => $op->id,
                'kind' => $op->kind->value,
                'state' => $op->state->value,
                'amount' => [
                    'currency' => $op->currency,
                    'amount_minor' => $op->amount_minor,
                ],
                'business_reference' => $op->business_reference,
                'created_at' => $op->created_at->toIso8601String(),
            ];
        })->all());

        return ['items' => $items, 'next_cursor' => $nextCursor];
    }
}
