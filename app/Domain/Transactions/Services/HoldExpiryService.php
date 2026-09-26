<?php

declare(strict_types=1);

namespace Domain\Transactions\Services;

use Domain\Rail\Enums\InstructionState;
use Domain\Rail\Models\RailInstruction;
use Domain\Transactions\Enums\HoldState;
use Domain\Transactions\Models\Hold;
use Illuminate\Support\Facades\DB;

final class HoldExpiryService
{
    /**
     * Expire ACTIVE holds whose expires_at has passed AND whose associated
     * instruction is not UNKNOWN, SUBMITTING, or SUBMITTED. Never release
     * funds on UNKNOWN without authoritative non-execution evidence.
     *
     * @return int number of holds expired
     */
    public function expireDue(int $batchSize = 100): int
    {
        $expired = 0;

        $candidates = Hold::query()
            ->where('state', HoldState::ACTIVE->value)
            ->where('expires_at', '<=', now())
            ->orderBy('expires_at')
            ->limit($batchSize)
            ->get();

        foreach ($candidates as $hold) {
            DB::transaction(function () use ($hold, &$expired): void {
                /** @var Hold $locked */
                $locked = Hold::query()->lockForUpdate()->findOrFail($hold->id);

                if ($locked->state !== HoldState::ACTIVE) {
                    return;
                }

                // Check the linked rail instruction. UNKNOWN, SUBMITTING,
                // and SUBMITTED all block expiry.
                $blocking = RailInstruction::query()
                    ->where('hold_id', $locked->id)
                    ->whereIn('state', [
                        InstructionState::UNKNOWN->value,
                        InstructionState::SUBMITTING->value,
                        InstructionState::SUBMITTED->value,
                    ])
                    ->exists();

                if ($blocking) {
                    return;
                }

                DB::table('account_balances')
                    ->where('account_id', $locked->account_id)
                    ->update([
                        'reserved_minor' => DB::raw('reserved_minor - '.$locked->amount_minor),
                        'version' => DB::raw('version + 1'),
                        'updated_at' => now(),
                    ]);

                $locked->state = HoldState::EXPIRED;
                $locked->version = $locked->version + 1;
                $locked->resolved_at = now();
                $locked->save();

                $expired++;
            });
        }

        return $expired;
    }
}
