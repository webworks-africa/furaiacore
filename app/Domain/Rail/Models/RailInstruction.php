<?php

declare(strict_types=1);

namespace Domain\Rail\Models;

use Domain\Rail\Enums\InstructionState;
use Domain\Rail\Enums\RailDirection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $operation_id
 * @property string|null $hold_id
 * @property string $provider
 * @property string $provider_reference
 * @property RailDirection $direction
 * @property string $currency
 * @property int $amount_minor
 * @property int $fee_minor
 * @property InstructionState $state
 * @property int $version
 * @property array<string, mixed> $destination_payload
 * @property string|null $last_provider_state
 * @property Carbon|null $submitted_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class RailInstruction extends Model
{
    use HasUuids;

    protected $table = 'rail_instructions';

    public $timestamps = true;

    protected $fillable = [
        'id',
        'operation_id',
        'hold_id',
        'provider',
        'provider_reference',
        'direction',
        'currency',
        'amount_minor',
        'fee_minor',
        'state',
        'version',
        'destination_payload',
        'last_provider_state',
        'submitted_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'direction' => RailDirection::class,
            'state' => InstructionState::class,
            'amount_minor' => 'integer',
            'fee_minor' => 'integer',
            'version' => 'integer',
            'destination_payload' => 'array',
            'submitted_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }
}
