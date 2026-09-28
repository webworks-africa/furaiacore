<?php

declare(strict_types=1);

namespace Domain\Adjustments\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $template_id
 * @property string $reason_code
 * @property Carbon $created_at
 */
class AdjustmentTemplateReasonCode extends Model
{
    use HasUuids;

    protected $table = 'adjustment_template_reason_codes';

    public $timestamps = false;

    protected $fillable = [
        'template_id',
        'reason_code',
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
