<?php

declare(strict_types=1);

namespace Domain\Reconciliation\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $observation_id
 * @property string $operation_id
 * @property string $instruction_id
 * @property string $match_rule
 * @property Carbon $approved_at
 * @property Carbon $created_at
 */
class ReconciliationMatch extends Model
{
    use HasUuids;

    protected $table = 'reconciliation_matches';

    public $timestamps = false;

    protected $fillable = [
        'observation_id',
        'operation_id',
        'instruction_id',
        'match_rule',
        'approved_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'approved_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
