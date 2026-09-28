<?php

declare(strict_types=1);

namespace Domain\Accounts\Models;

use Domain\Accounts\Enums\AccountClass;
use Domain\Accounts\Enums\AccountOwnerKind;
use Domain\Accounts\Enums\AccountState;
use Domain\Accounts\Enums\Side;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $legal_entity_id
 * @property string|null $tenant_id
 * @property string $currency
 * @property string $code
 * @property string|null $product_code
 * @property AccountOwnerKind $owner_kind
 * @property string|null $owner_id
 * @property AccountClass $class
 * @property Side $normal_side
 * @property bool $spendable
 * @property bool $allows_negative
 * @property AccountState $state
 * @property Carbon $created_at
 * @property AccountBalance|null $balance
 */
class Account extends Model
{
    use HasUuids;

    protected $table = 'accounts';

    public $timestamps = false;

    protected $fillable = [
        'id',
        'legal_entity_id',
        'tenant_id',
        'currency',
        'code',
        'product_code',
        'owner_kind',
        'owner_id',
        'class',
        'normal_side',
        'spendable',
        'allows_negative',
        'state',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'owner_kind' => AccountOwnerKind::class,
            'class' => AccountClass::class,
            'normal_side' => Side::class,
            'spendable' => 'boolean',
            'allows_negative' => 'boolean',
            'state' => AccountState::class,
            'created_at' => 'datetime',
        ];
    }

    public function balance(): HasOne
    {
        return $this->hasOne(AccountBalance::class, 'account_id');
    }
}
