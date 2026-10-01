<?php

declare(strict_types=1);

namespace Domain\Audit\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $event_id
 * @property string $event_type
 * @property string $aggregate_kind
 * @property string $aggregate_id
 * @property int $aggregate_version
 * @property array<string, mixed> $payload
 * @property string $status
 * @property int $attempts
 * @property Carbon $available_at
 * @property string|null $lease_token
 * @property Carbon|null $lease_expires_at
 * @property Carbon|null $published_at
 * @property Carbon $created_at
 */
class OutboxEvent extends Model
{
    use HasUuids;

    protected $table = 'outbox';

    public $timestamps = false;

    protected $fillable = [
        'event_id',
        'event_type',
        'aggregate_kind',
        'aggregate_id',
        'aggregate_version',
        'payload',
        'status',
        'attempts',
        'available_at',
        'published_at',
        'lease_token',
        'lease_expires_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'aggregate_version' => 'integer',
            'attempts' => 'integer',
            'available_at' => 'datetime',
            'published_at' => 'datetime',
            'lease_expires_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
