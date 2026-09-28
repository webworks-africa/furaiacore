<?php

declare(strict_types=1);

namespace Domain\Onboarding\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $code
 * @property string $label
 * @property string $legal_entity_id
 * @property string $currency
 * @property string $account_class
 * @property string $normal_side
 * @property bool $spendable
 * @property bool $allows_negative
 * @property string $status
 * @property Carbon $effective_from
 * @property Carbon|null $effective_to
 * @property Carbon $created_at
 */
class ProductRegistryEntry extends Model
{
    use HasUuids;

    protected $table = 'product_registry';

    public $timestamps = false;

    protected $fillable = [
        'code',
        'label',
        'legal_entity_id',
        'currency',
        'account_class',
        'normal_side',
        'spendable',
        'allows_negative',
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
            'spendable' => 'boolean',
            'allows_negative' => 'boolean',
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
