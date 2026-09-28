<?php

declare(strict_types=1);

namespace Domain\Staff\Models;

use Domain\Staff\Enums\MakerCheckerState;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $kind
 * @property string $resource_kind
 * @property string|null $resource_id
 * @property string $tenant_id
 * @property string $legal_entity_id
 * @property array<string, mixed> $payload
 * @property string $payload_sha256
 * @property MakerCheckerState $state
 * @property string $proposed_by
 * @property string|null $decided_by
 * @property string|null $decision
 * @property string|null $decision_reason
 * @property int $version
 * @property Carbon $expires_at
 * @property Carbon|null $decided_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class MakerCheckerCase extends Model
{
    use HasUuids;

    protected $table = 'maker_checker_cases';

    public $timestamps = true;

    protected $fillable = [
        'id',
        'kind',
        'resource_kind',
        'resource_id',
        'tenant_id',
        'legal_entity_id',
        'payload',
        'payload_sha256',
        'state',
        'proposed_by',
        'decided_by',
        'decision',
        'decision_reason',
        'version',
        'expires_at',
        'decided_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'state' => MakerCheckerState::class,
            'version' => 'integer',
            'expires_at' => 'datetime',
            'decided_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }
}
