<?php

declare(strict_types=1);

namespace Domain\Identity\Models;

use Domain\Identity\Enums\CustomerState;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $legal_entity_id
 * @property string $tenant_id
 * @property string $identity_ref
 * @property CustomerState $state
 * @property string $risk_tier
 * @property string $kyc_version
 * @property int $kyc_lock_version
 * @property string|null $kyc_evidence_sha256
 * @property string|null $idempotency_key
 * @property Carbon $created_at
 */
class Customer extends Model
{
    use HasUuids;

    protected $table = 'customers';

    public $timestamps = false;

    protected $fillable = [
        'id',
        'legal_entity_id',
        'tenant_id',
        'identity_ref',
        'state',
        'risk_tier',
        'kyc_version',
        'idempotency_key',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'state' => CustomerState::class,
            'created_at' => 'datetime',
        ];
    }
}
