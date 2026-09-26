<?php

declare(strict_types=1);

namespace Domain\Reconciliation\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $provider
 * @property string $source_sha256
 * @property int $row_number
 * @property string $provider_reference
 * @property string $currency
 * @property int $amount_minor
 * @property string $direction
 * @property Carbon $occurred_at
 * @property string $settlement_date
 * @property string $raw_evidence_uri
 * @property string $match_state
 * @property Carbon $created_at
 */
class ExternalObservation extends Model
{
    use HasUuids;

    protected $table = 'external_observations';

    public $timestamps = false;

    protected $fillable = [
        'provider',
        'source_sha256',
        'row_number',
        'provider_reference',
        'currency',
        'amount_minor',
        'direction',
        'occurred_at',
        'settlement_date',
        'raw_evidence_uri',
        'match_state',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'row_number' => 'integer',
            'amount_minor' => 'integer',
            'occurred_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
