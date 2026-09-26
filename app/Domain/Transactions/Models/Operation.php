<?php

declare(strict_types=1);

namespace Domain\Transactions\Models;

use Domain\Transactions\Enums\OperationKind;
use Domain\Transactions\Enums\OperationState;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property OperationKind $kind
 * @property string $principal_id
 * @property string $tenant_id
 * @property string $legal_entity_id
 * @property string|null $source_account_id
 * @property string|null $destination_account_id
 * @property string $currency
 * @property int $amount_minor
 * @property int $fee_minor
 * @property OperationState $state
 * @property int $version
 * @property string $business_reference
 * @property string|null $provider_id
 * @property string|null $provider_reference
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class Operation extends Model
{
    use HasUuids;

    protected $table = 'operations';

    public $timestamps = true;

    protected $fillable = [
        'id',
        'kind',
        'principal_id',
        'tenant_id',
        'legal_entity_id',
        'source_account_id',
        'destination_account_id',
        'currency',
        'amount_minor',
        'fee_minor',
        'state',
        'version',
        'business_reference',
        'provider_id',
        'provider_reference',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => OperationKind::class,
            'state' => OperationState::class,
            'amount_minor' => 'integer',
            'fee_minor' => 'integer',
            'version' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }
}
