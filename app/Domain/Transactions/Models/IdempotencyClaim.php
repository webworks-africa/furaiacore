<?php

declare(strict_types=1);

namespace Domain\Transactions\Models;

use Domain\Transactions\Enums\IdempotencyStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $scope
 * @property string $key
 * @property string $fingerprint
 * @property string|null $operation_id
 * @property IdempotencyStatus $status
 * @property int|null $http_status
 * @property array<string, mixed>|null $response_body
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon $expires_at
 */
class IdempotencyClaim extends Model
{
    use HasUuids;

    protected $table = 'idempotency';

    public $timestamps = true;

    protected $fillable = [
        'id',
        'scope',
        'key',
        'fingerprint',
        'operation_id',
        'status',
        'http_status',
        'response_body',
        'expires_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => IdempotencyStatus::class,
            'http_status' => 'integer',
            'response_body' => 'array',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'expires_at' => 'datetime',
            'fingerprint' => 'string',
        ];
    }
}
