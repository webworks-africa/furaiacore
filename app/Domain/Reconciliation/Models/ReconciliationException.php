<?php

declare(strict_types=1);

namespace Domain\Reconciliation\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $category
 * @property string $severity
 * @property string|null $operation_id
 * @property string|null $observation_id
 * @property string|null $instruction_id
 * @property string $state
 * @property string $reason
 * @property array<string, mixed> $evidence
 * @property int $version
 * @property string|null $resolved_by
 * @property string|null $resolved_by_kind
 * @property string|null $resolution_note
 * @property string|null $evidence_sha256
 * @property Carbon $opened_at
 * @property Carbon|null $closed_at
 */
class ReconciliationException extends Model
{
    use HasUuids;

    protected $table = 'reconciliation_exceptions';

    public $timestamps = false;

    protected $fillable = [
        'category',
        'severity',
        'operation_id',
        'observation_id',
        'instruction_id',
        'state',
        'reason',
        'evidence',
        'version',
        'resolved_by',
        'resolved_by_kind',
        'resolution_note',
        'evidence_sha256',
        'opened_at',
        'closed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'evidence' => 'array',
            'version' => 'integer',
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    /**
     * @param  array<string, mixed>  $evidence
     */
    public static function evidenceHash(array $evidence): string
    {
        return hash('sha256', json_encode(
            self::ksortRecursive($evidence),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        ));
    }

    /**
     * @param  array<string, mixed>  $array
     * @return array<string, mixed>
     */
    private static function ksortRecursive(array $array): array
    {
        ksort($array);
        foreach ($array as $k => $v) {
            if (is_array($v)) {
                $array[$k] = self::ksortRecursive($v);
            }
        }

        return $array;
    }
}
