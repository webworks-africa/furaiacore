<?php

declare(strict_types=1);

namespace Database\Seeders;

use Domain\Identity\Models\LegalEntity;
use Illuminate\Database\Seeder;
use Symfony\Component\Uid\Uuid;

class LegalEntitySeeder extends Seeder
{
    public function run(): void
    {
        $existing = LegalEntity::query()
            ->where('name', 'Furaia Kenya Ltd')
            ->where('country', 'KE')
            ->first();

        if ($existing !== null) {
            return;
        }

        LegalEntity::create([
            'id' => Uuid::v7()->toRfc4122(),
            'name' => 'Furaia Kenya Ltd',
            'country' => 'KE',
            'status' => 'ACTIVE',
            'effective_from' => '2026-01-01 00:00:00+00',
        ]);
    }
}
