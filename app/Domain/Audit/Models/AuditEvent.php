<?php

declare(strict_types=1);

namespace Domain\Audit\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $chain_position
 * @property string $id
 * @property string $event_type
 * @property string $actor_kind
 * @property string|null $actor_id
 * @property string $resource_kind
 * @property string|null $resource_id
 * @property string|null $request_id
 * @property string $outcome
 * @property array<string, mixed> $redacted_metadata
 * @property string|null $previous_hash
 * @property string $hash
 * @property Carbon $occurred_at
 */
class AuditEvent extends Model
{
    use HasUuids;

    protected $table = 'audit_events';

    public $timestamps = false;

    protected $fillable = [
        'chain_position',
        'event_type',
        'actor_kind',
        'actor_id',
        'resource_kind',
        'resource_id',
        'request_id',
        'outcome',
        'redacted_metadata',
        'previous_hash',
        'hash',
        'occurred_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'chain_position' => 'integer',
            'redacted_metadata' => 'array',
            'occurred_at' => 'datetime',
        ];
    }
}
