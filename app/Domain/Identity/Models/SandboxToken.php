<?php

declare(strict_types=1);

namespace Domain\Identity\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $token_hash
 * @property string $subject_kind
 * @property string $subject_id
 * @property string $tenant_id
 * @property string $label
 * @property Carbon $issued_at
 * @property Carbon $expires_at
 * @property Carbon|null $revoked_at
 * @property string|null $issued_by
 * @property Carbon $created_at
 */
class SandboxToken extends Model
{
    use HasUuids;

    public const PORTAL_CHALLENGE_LABEL = 'portal-session-only';

    protected $table = 'sandbox_tokens';

    public $timestamps = false;

    protected $fillable = [
        'token_hash',
        'subject_kind',
        'subject_id',
        'tenant_id',
        'label',
        'issued_at',
        'expires_at',
        'revoked_at',
        'issued_by',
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

        $expires = CarbonImmutable::createFromInterface($this->expires_at)->utc();
        $now = CarbonImmutable::createFromInterface($at)->utc();

        return $expires->greaterThan($now);
    }
}
