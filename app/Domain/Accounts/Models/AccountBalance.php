<?php

declare(strict_types=1);

namespace Domain\Accounts\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $account_id
 * @property int $posted_minor
 * @property int $reserved_minor
 * @property int $version
 * @property Carbon $updated_at
 * @property Account $account
 */
class AccountBalance extends Model
{
    protected $table = 'account_balances';

    protected $primaryKey = 'account_id';

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $fillable = [
        'account_id',
        'posted_minor',
        'reserved_minor',
        'version',
        'updated_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'posted_minor' => 'integer',
            'reserved_minor' => 'integer',
            'version' => 'integer',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Account, Model>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'account_id');
    }
}
