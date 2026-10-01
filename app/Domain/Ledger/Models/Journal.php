<?php

declare(strict_types=1);

namespace Domain\Ledger\Models;

use Domain\Ledger\Enums\JournalStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $event_id
 * @property string|null $reference_kind
 * @property string|null $reference_id
 * @property string|null $operation_id
 * @property string $posting_kind
 * @property string $legal_entity_id
 * @property string $currency
 * @property JournalStatus $status
 * @property string|null $original_journal_id
 * @property string $reason_code
 * @property Carbon $occurred_at
 * @property Carbon|null $posted_at
 * @property Carbon $created_at
 */
class Journal extends Model
{
    use HasUuids;

    protected $table = 'journals';

    public $timestamps = false;

    protected $fillable = [
        'event_id',
        'operation_id',
        'reference_kind',
        'reference_id',
        'posting_kind',
        'legal_entity_id',
        'currency',
        'status',
        'original_journal_id',
        'reason_code',
        'occurred_at',
        'posted_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => JournalStatus::class,
            'occurred_at' => 'datetime',
            'posted_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<JournalLine, Model>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class, 'journal_id');
    }
}
