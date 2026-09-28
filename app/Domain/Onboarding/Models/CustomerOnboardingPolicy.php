<?php

declare(strict_types=1);

namespace Domain\Onboarding\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $tenant_id
 * @property string $legal_entity_id
 * @property string $currency
 * @property string $product_code
 * @property bool $allowed
 * @property bool $requires_kyc
 * @property string $min_kyc_tier
 * @property string $policy_version
 * @property string $status
 * @property Carbon $effective_from
 * @property Carbon|null $effective_to
 * @property Carbon $created_at
 */
class CustomerOnboardingPolicy extends Model
{
    use HasUuids;

    protected $table = 'customer_onboarding_policies';

    public $timestamps = false;

    protected $fillable = [
        'tenant_id',
        'legal_entity_id',
        'currency',
        'product_code',
        'allowed',
        'requires_kyc',
        'min_kyc_tier',
        'policy_version',
        'status',
        'effective_from',
        'effective_to',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'allowed' => 'boolean',
            'requires_kyc' => 'boolean',
            'effective_from' => 'datetime',
            'effective_to' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function isActive(\DateTimeInterface $at): bool
    {
        if ($this->status !== 'ACTIVE') {
            return false;
        }

        if ($this->effective_from->getTimestamp() > $at->getTimestamp()) {
            return false;
        }

        if ($this->effective_to !== null && $this->effective_to->getTimestamp() <= $at->getTimestamp()) {
            return false;
        }

        return true;
    }
}
