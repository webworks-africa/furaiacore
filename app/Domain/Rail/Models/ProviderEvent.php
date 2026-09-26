<?php

declare(strict_types=1);

namespace Domain\Rail\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $provider
 * @property string $provider_event_id
 * @property string $provider_reference
 * @property string $event_type
 * @property array<string, mixed> $raw_body
 * @property string $raw_body_sha256
 * @property string $signature_kid
 * @property Carbon|null $provider_occurred_at
 * @property Carbon $received_at
 */
class ProviderEvent extends Model
{
    use HasUuids;

    protected $table = 'provider_events';

    public $timestamps = false;

    protected $fillable = [
        'id',
        'provider',
        'provider_event_id',
        'provider_reference',
        'event_type',
        'raw_body',
        'raw_body_sha256',
        'signature_kid',
        'provider_occurred_at',
        'received_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'raw_body' => 'array',
            'provider_occurred_at' => 'datetime',
            'received_at' => 'datetime',
        ];
    }
}
