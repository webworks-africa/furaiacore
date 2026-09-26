<?php

declare(strict_types=1);

namespace Domain\Reconciliation\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $category
 * @property string $severity
 * @property string|null $operation_id
 * @property string|null $observation_id
 * @property string|null $instruction_id
 * @property string $state
 * @property string $reason
 * @property array<string, mixed> $evidence
 * @property Carbon $opened_at
 * @property Carbon|null $closed_at
 */
class ReconciliationException extends Model
{
    use HasUuids;

    protected $table = 'reconciliation_exceptions';

    public $timestamps = false;

    protected $fillable = [
        'category',
        'severity',
        'operation_id',
        'observation_id',
        'instruction_id',
        'state',
        'reason',
        'evidence',
        'opened_at',
        'closed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'evidence' => 'array',
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }
}
