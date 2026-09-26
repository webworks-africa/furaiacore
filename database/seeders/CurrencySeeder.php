<?php

declare(strict_types=1);

namespace Database\Seeders;

use Domain\Accounts\Models\Currency;
use Illuminate\Database\Seeder;

class CurrencySeeder extends Seeder
{
    public function run(): void
    {
        Currency::updateOrCreate(
            ['code' => 'KES'],
            [
                'exponent' => 2,
                'enabled' => true,
                'policy_version' => 'kes-v1',
                'effective_at' => now(),
            ],
        );
    }
}
