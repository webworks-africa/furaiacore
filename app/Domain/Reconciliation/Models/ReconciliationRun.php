<?php

declare(strict_types=1);

namespace Domain\Reconciliation\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $provider
 * @property string $legal_entity_id
 * @property string $currency
 * @property string $statement_date
 * @property string $source_sha256
 * @property string $source_uri
 * @property string $state
 * @property int $ingested_count
 * @property int $matched_count
 * @property int $exception_count
 * @property int $total_amount_minor
 * @property int $total_exceptions_value_minor
 * @property string|null $threshold_decision
 * @property string $alert_state
 * @property string|null $alert_error
 * @property string|null $error_message
 * @property Carbon $started_at
 * @property Carbon|null $completed_at
 * @property Carbon $created_at
 */
class ReconciliationRun extends Model
{
    use HasUuids;

    protected $table = 'reconciliation_runs';

    public $timestamps = false;

    protected $fillable = [
        'provider',
        'legal_entity_id',
        'currency',
        'statement_date',
        'source_sha256',
        'source_uri',
        'state',
        'ingested_count',
        'matched_count',
        'exception_count',
        'total_amount_minor',
        'total_exceptions_value_minor',
        'threshold_decision',
        'alert_state',
        'alert_error',
        'error_message',
        'started_at',
        'completed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'statement_date' => 'date',
            'ingested_count' => 'integer',
            'matched_count' => 'integer',
            'exception_count' => 'integer',
            'total_amount_minor' => 'integer',
            'total_exceptions_value_minor' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
