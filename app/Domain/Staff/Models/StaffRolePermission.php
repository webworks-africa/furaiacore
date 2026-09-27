<?php

declare(strict_types=1);

namespace Domain\Staff\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $role_code
 * @property string $resource_kind
 * @property string $action
 */
class StaffRolePermission extends Model
{
    use HasUuids;

    protected $table = 'staff_role_permissions';

    public $timestamps = false;

    protected $fillable = [
        'role_code',
        'resource_kind',
        'action',
    ];
}
