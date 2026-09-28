<?php

declare(strict_types=1);

namespace Domain\Staff\Models;

use Domain\Staff\Enums\MakerCheckerExecutionState;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $case_id
 * @property string $idempotency_key
 * @property MakerCheckerExecutionState $state
 * @property array<string, mixed>|null $result
 * @property string|null $failure_reason
 * @property string $executed_by
 * @property Carbon $started_at
 * @property Carbon|null $completed_at
 * @property Carbon $created_at
 */
class MakerCheckerExecution extends Model
{
    use HasUuids;

    protected $table = 'maker_checker_executions';

    public $timestamps = false;

    protected $fillable = [
        'case_id',
        'idempotency_key',
        'state',
        'result',
        'failure_reason',
        'executed_by',
        'started_at',
        'completed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'state' => MakerCheckerExecutionState::class,
            'result' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
