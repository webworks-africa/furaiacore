<?php

declare(strict_types=1);

namespace Domain\Accounts\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $code
 * @property int $exponent
 * @property bool $enabled
 * @property string $policy_version
 * @property Carbon $effective_at
 * @property Carbon $created_at
 */
class Currency extends Model
{
    protected $table = 'currencies';

    protected $primaryKey = 'code';

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $fillable = [
        'code',
        'exponent',
        'enabled',
        'policy_version',
        'effective_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'exponent' => 'integer',
            'enabled' => 'boolean',
            'effective_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
