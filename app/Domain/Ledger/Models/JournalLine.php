<?php

declare(strict_types=1);

namespace Domain\Ledger\Models;

use Domain\Accounts\Enums\Side;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $journal_id
 * @property string $account_id
 * @property Side $side
 * @property int $amount_minor
 * @property int $line_no
 */
class JournalLine extends Model
{
    use HasUuids;

    protected $table = 'journal_lines';

    public $timestamps = false;

    protected $fillable = [
        'journal_id',
        'account_id',
        'side',
        'amount_minor',
        'line_no',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'side' => Side::class,
            'amount_minor' => 'integer',
            'line_no' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Journal, Model>
     */
    public function journal(): BelongsTo
    {
        return $this->belongsTo(Journal::class, 'journal_id');
    }
}
