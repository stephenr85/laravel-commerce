<?php

namespace Rushing\Commerce\Quoting\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Rushing\Commerce\Exceptions\InvalidQuoteRecord;
use Rushing\Commerce\Quoting\Data\QuoteLine;
use Throwable;

/**
 * One revision of a kept Quote (ADR-0007, CONTEXT.md "Revision"): its number, its lines in QuoteLine form (the shop's
 * view, snapshots included), and, once sent, when it was sent and when it expires. A sent revision is frozen: saving
 * it with changed lines, or deleting it, throws {@see InvalidQuoteRecord}. The freeze is held in the database, not in
 * this instance: every update and delete is `where sent_at is null` with its row count checked, so an instance loaded
 * before the revision was sent, or a quiet save, cannot write over it. Its lines are read back through the Quote
 * ({@see Quote::toData()}), so every check runs again; this model checks only that each stored line reads as a QuoteLine.
 * `sent_at` and `expires_at` are set only by {@see Quote::send()}.
 *
 * @property string $id
 * @property string $quote_id
 * @property int $number
 * @property array<int, array<string, mixed>> $lines
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $expires_at
 */
class QuoteRevision extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $casts = [
        'number' => 'integer',
        'lines' => 'array',
        'sent_at' => 'immutable_datetime',
        'expires_at' => 'immutable_datetime',
    ];

    public function getTable(): string
    {
        return config('commerce.table_names.quote_revisions', 'commerce_quote_revisions');
    }

    /** @return BelongsTo<Quote, $this> */
    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class, 'quote_id');
    }

    public function isSent(): bool
    {
        return $this->sent_at !== null;
    }

    /** Update only while the row is still unsent in the database; a frozen row refuses, whatever this instance read. */
    protected function performUpdate(Builder $query)
    {
        if ($this->fireModelEvent('updating') === false) {
            return false;
        }

        if ($this->usesTimestamps()) {
            $this->updateTimestamps();
        }

        $dirty = $this->getDirtyForUpdate();

        if (count($dirty) > 0) {
            if ($this->setKeysForSaveQuery($query)->whereNull('sent_at')->update($dirty) !== 1) {
                throw InvalidQuoteRecord::frozen((int) $this->getOriginal('number'));
            }

            $this->syncChanges();
            $this->fireModelEvent('updated', false);
        }

        return true;
    }

    /** Delete only while the row is still unsent in the database. */
    protected function performDeleteOnModel()
    {
        if ($this->setKeysForSaveQuery($this->newModelQuery())->whereNull('sent_at')->delete() !== 1) {
            throw InvalidQuoteRecord::frozen((int) $this->getOriginal('number'));
        }

        $this->exists = false;
    }

    protected static function booted(): void
    {
        static::creating(function (QuoteRevision $revision): void {
            if ($revision->sent_at !== null || $revision->expires_at !== null) {
                throw InvalidQuoteRecord::revision('starts unsent; only sending the quote sets sent_at and expires_at');
            }
        });

        static::updating(function (QuoteRevision $revision): void {
            foreach (['quote_id', 'number', 'sent_at', 'expires_at'] as $column) {
                if ($revision->isDirty($column)) {
                    throw InvalidQuoteRecord::lifecycle($column);
                }
            }

            if ($revision->getOriginal('sent_at') !== null && $revision->isDirty('lines')) {
                throw InvalidQuoteRecord::frozen((int) $revision->getOriginal('number'));
            }
        });

        static::saving(function (QuoteRevision $revision): void {
            if (trim((string) $revision->quote_id) === '') {
                throw InvalidQuoteRecord::revision('needs its quote');
            }

            if ((int) $revision->number < 1) {
                throw InvalidQuoteRecord::revision('is numbered from 1');
            }

            $lines = $revision->lines;

            if (! is_array($lines) || ! array_is_list($lines)) {
                throw InvalidQuoteRecord::revision('keeps its lines as a list');
            }

            foreach ($lines as $line) {
                try {
                    QuoteLine::from($line);
                } catch (Throwable $e) {
                    throw InvalidQuoteRecord::revision('keeps only lines that read as a QuoteLine: '.$e->getMessage());
                }
            }
        });

        static::deleting(function (QuoteRevision $revision): void {
            if ($revision->getOriginal('sent_at') !== null) {
                throw InvalidQuoteRecord::frozen((int) $revision->getOriginal('number'));
            }
        });
    }
}
