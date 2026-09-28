<?php

declare(strict_types=1);

namespace Domain\Adjustments\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $code
 * @property string $label
 * @property string $legal_entity_id
 * @property string $currency
 * @property string $adjustment_type
 * @property string $debit_account_code
 * @property string $credit_account_code
 * @property bool $requires_evidence
 * @property string $status
 * @property Carbon $effective_from
 * @property Carbon|null $effective_to
 * @property Carbon $created_at
 */
class AdjustmentTemplate extends Model
{
    use HasUuids;

    protected $table = 'adjustment_templates';

    public $timestamps = false;

    protected $fillable = [
        'code',
        'label',
        'legal_entity_id',
        'currency',
        'adjustment_type',
        'debit_account_code',
        'credit_account_code',
        'requires_evidence',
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
            'requires_evidence' => 'boolean',
            'effective_from' => 'datetime',
            'effective_to' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<AdjustmentTemplateReasonCode, AdjustmentTemplate>
     */
    public function reasonCodes(): HasMany
    {
        return $this->hasMany(AdjustmentTemplateReasonCode::class, 'template_id');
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
