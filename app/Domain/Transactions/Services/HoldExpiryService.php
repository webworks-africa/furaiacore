<?php

declare(strict_types=1);

namespace Domain\Transactions\Services;

use Domain\Transactions\Enums\HoldState;
use Domain\Transactions\Models\Hold;
use Illuminate\Support\Facades\DB;

final class HoldExpiryService
{
    /**
     * Expire due ACTIVE holds through the guarded database transition.
     * UNKNOWN, SUBMITTING and SUBMITTED instructions block expiry.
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
            ->orderBy('id')
            ->limit($batchSize)
            ->get();

        foreach ($candidates as $hold) {
            $changed = DB::transaction(function () use ($hold): bool {
                $row = DB::selectOne('SELECT public.resolve_customer_hold(?, ?) AS expired', [$hold->id, 'EXPIRED']);

                if ($row === null) {
                    throw new \RuntimeException('Missing hold expiry result.');
                }

                return in_array($row->expired, [true, 1, '1', 't'], true);
            });

            if ($changed) {
                $expired++;
            }
        }

        return $expired;
    }
}
