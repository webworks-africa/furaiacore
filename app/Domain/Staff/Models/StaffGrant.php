<?php

declare(strict_types=1);

namespace Domain\Staff\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $staff_user_id
 * @property string $role_code
 * @property string $tenant_id
 * @property string $legal_entity_id
 * @property string|null $resource_kind
 * @property string|null $resource_id
 * @property Carbon $granted_at
 * @property Carbon|null $revoked_at
 */
class StaffGrant extends Model
{
    use HasUuids;

    protected $table = 'staff_grants';

    public $timestamps = false;

    protected $fillable = [
        'staff_user_id',
        'role_code',
        'tenant_id',
        'legal_entity_id',
        'resource_kind',
        'resource_id',
        'granted_at',
        'revoked_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'granted_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }
}
