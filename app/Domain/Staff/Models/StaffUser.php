<?php

declare(strict_types=1);

namespace Domain\Staff\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $display_name
 * @property string $email_ref
 * @property string $status
 * @property Carbon $created_at
 */
class StaffUser extends Model
{
    use HasUuids;

    protected $table = 'staff_users';

    public $timestamps = false;

    protected $fillable = [
        'display_name',
        'email_ref',
        'status',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }
}
