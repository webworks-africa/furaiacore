<?php

declare(strict_types=1);

namespace Domain\Staff\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $staff_user_id
 * @property string $token_hash
 * @property string $label
 * @property Carbon $issued_at
 * @property Carbon $expires_at
 * @property Carbon|null $revoked_at
 * @property Carbon $created_at
 */
class StaffCredential extends Model
{
    use HasUuids;

    protected $table = 'staff_credentials';

    public $timestamps = false;

    protected $fillable = [
        'staff_user_id',
        'token_hash',
        'label',
        'issued_at',
        'expires_at',
        'revoked_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'issued_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function isActive(\DateTimeInterface $at): bool
    {
        if ($this->revoked_at !== null) {
            return false;
        }

        return $this->expires_at->getTimestamp() > $at->getTimestamp();
    }
}
