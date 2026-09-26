<?php

declare(strict_types=1);

namespace Domain\Transactions\Models;

use Domain\Transactions\Enums\HoldState;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $operation_id
 * @property string $account_id
 * @property string $currency
 * @property int $amount_minor
 * @property HoldState $state
 * @property int $version
 * @property Carbon $expires_at
 * @property Carbon $created_at
 * @property Carbon|null $resolved_at
 */
class Hold extends Model
{
    use HasUuids;

    protected $table = 'holds';

    public $timestamps = false;

    protected $fillable = [
        'id',
        'operation_id',
        'account_id',
        'currency',
        'amount_minor',
        'state',
        'version',
        'expires_at',
        'resolved_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'state' => HoldState::class,
            'amount_minor' => 'integer',
            'version' => 'integer',
            'expires_at' => 'datetime',
            'created_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }
}
