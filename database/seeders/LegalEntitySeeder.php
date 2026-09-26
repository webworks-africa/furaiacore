<?php

declare(strict_types=1);

namespace Database\Seeders;

use Domain\Identity\Models\LegalEntity;
use Illuminate\Database\Seeder;

class LegalEntitySeeder extends Seeder
{
    public function run(): void
    {
        LegalEntity::updateOrCreate(
            ['name' => 'Furaia Kenya Ltd', 'country' => 'KE', 'effective_from' => '2026-01-01 00:00:00+00'],
            ['status' => 'ACTIVE'],
        );
    }
}
