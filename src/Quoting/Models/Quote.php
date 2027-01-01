<?php

namespace Rushing\Commerce\Quoting\Models;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Rushing\Commerce\Data\InvoiceLine;
use Rushing\Commerce\Events\QuoteAccepted;
use Rushing\Commerce\Events\QuoteDeclined;
use Rushing\Commerce\Events\QuoteSent;
use Rushing\Commerce\Exceptions\InvalidQuote;
use Rushing\Commerce\Exceptions\InvalidQuoteRecord;
use Rushing\Commerce\Exceptions\InvalidQuoteTransition;
use Rushing\Commerce\Quoting\Data\Quote as QuoteData;
use Rushing\Commerce\Quoting\Data\QuoteLine;
use Rushing\Commerce\Quoting\Enums\QuoteLineSourceKind;
use Rushing\Commerce\Quoting\Enums\QuoteStatus;

/**
 * A kept Quote (ADR-0007, CONTEXT.md "Revision", "Sent", "Accepted"): a Merchant's Quote for a Customer the host names
 * (`customer_ref`), in one currency, with numbered revisions. Start one with {@see draft()}; change it with
 * {@see revise()}, which edits the draft revision, or after sending makes a new draft revision so the sent one can no
 * longer be accepted; freeze the current revision with {@see send()}; then {@see accept()} the sent current revision,
 * {@see decline()} or {@see expire()} it. {@see toInvoiceLines()} gives the accepted revision's customer lines and stamps
 * `converted_at` once.
 *
 * Each transition is one guarded update (`where status = … and current_revision = …`), checked by its affected row
 * count, so of two racing transitions (two accepts, an accept and an edit) exactly one wins and the other throws
 * {@see InvalidQuoteTransition}. The lifecycle columns (status, the two revision numbers, `converted_at`) and the
 * Merchant and currency are written only by those transitions: saving the model with any of them changed throws
 * {@see InvalidQuoteRecord}, as does creating one that does not start as draft revision 1.
 *
 * A revision's lines are the shop's view, snapshots included, and are read back through {@see QuoteData}
 * ({@see toData()}), so every check of the Data Quote runs again on what was stored. What a Customer may see is
 * {@see customerLines()} and {@see toInvoiceLines()}. Delivery, reminders and the acceptance page stay the host's;
 * {@see QuoteSent}, {@see QuoteAccepted} and {@see QuoteDeclined} say when to act.
 *
 * @property string $id
 * @property string $merchant_id
 * @property string $customer_ref
 * @property string $currency
 * @property QuoteStatus $status
 * @property int $current_revision
 * @property int|null $accepted_revision
 * @property CarbonImmutable|null $converted_at
 *
 * The `attributes` column is the host's own (the package reads nothing in it). Eloquent keeps its own `$attributes`
 * property, so read the column with {@see hostAttributes()}.
 */
class Quote extends Model
{
    use HasUuids;

    private const LIFECYCLE = ['status', 'current_revision', 'accepted_revision', 'converted_at', 'merchant_id', 'currency'];

    protected $guarded = [];

    protected $casts = [
        'status' => QuoteStatus::class,
        'current_revision' => 'integer',
        'accepted_revision' => 'integer',
        'converted_at' => 'immutable_datetime',
        'attributes' => 'array',
    ];

    public function getTable(): string
    {
        return config('commerce.table_names.quotes', 'commerce_quotes');
    }

    /** @return HasMany<QuoteRevision, $this> */
    public function revisions(): HasMany
    {
        return $this->hasMany(QuoteRevision::class, 'quote_id')->orderBy('number');
    }

    public function revision(?int $number = null): QuoteRevision
    {
        return QuoteRevision::query()
            ->where('quote_id', $this->getKey())
            ->where('number', $number ?? $this->current_revision)
            ->firstOrFail();
    }

    /** Keep `$quote` for the Customer the host calls `$customerRef`, as a draft at revision 1. */
    public static function draft(QuoteData $quote, string $customerRef): self
    {
        return DB::transaction(function () use ($quote, $customerRef): self {
            $kept = self::create([
                'merchant_id' => $quote->merchantId,
                'customer_ref' => $customerRef,
                'currency' => $quote->currency,
                'status' => QuoteStatus::Draft,
                'current_revision' => 1,
                'attributes' => $quote->attributes,
            ]);

            QuoteRevision::create([
                'quote_id' => $kept->getKey(),
                'number' => 1,
                'lines' => self::storedLines($quote),
            ]);

            return $kept;
        });
    }

    /**
     * Replace the quote's lines and attributes with `$quote`'s, which must keep its Merchant and currency. A draft's
     * current revision is edited in place. A sent quote gets a new draft revision (current + 1), so the sent one is
     * superseded and can no longer be accepted. An accepted, declined or expired quote cannot be revised.
     */
    public function revise(QuoteData $quote): self
    {
        $this->refresh();

        if ($quote->merchantId !== $this->merchant_id) {
            throw InvalidQuoteTransition::mismatch('Merchant');
        }

        if ($quote->currency !== $this->currency) {
            throw InvalidQuoteTransition::mismatch('currency');
        }

        $current = $this->current_revision;
        $lines = self::storedLines($quote);

        DB::transaction(function () use ($quote, $current, $lines): void {
            if ($this->status === QuoteStatus::Draft) {
                $edited = QuoteRevision::query()
                    ->where('quote_id', $this->getKey())
                    ->where('number', $current)
                    ->whereNull('sent_at')
                    ->update(['lines' => json_encode($lines), 'updated_at' => now()]);

                $moved = $this->guarded(QuoteStatus::Draft, $current, ['attributes' => json_encode($quote->attributes)]);

                if ($edited !== 1 || ! $moved) {
                    throw InvalidQuoteTransition::raced('revised');
                }

                return;
            }

            if ($this->status !== QuoteStatus::Sent) {
                throw InvalidQuoteTransition::status('revised', $this->status->value);
            }

            // Claim the transition first, so of two racing edits the loser throws here, before it writes a revision.
            $moved = $this->guarded(QuoteStatus::Sent, $current, [
                'status' => QuoteStatus::Draft->value,
                'current_revision' => $current + 1,
                'attributes' => json_encode($quote->attributes),
            ]);

            if (! $moved) {
                throw InvalidQuoteTransition::raced('revised');
            }

            QuoteRevision::create(['quote_id' => $this->getKey(), 'number' => $current + 1, 'lines' => $lines]);
        });

        return $this->refresh();
    }

    /**
     * Freeze the current revision and mark the quote sent; `$expiresAt`, when given, must be in the future. In one
     * transaction the revision is frozen first (`where sent_at is null`), so nothing can change it, then read back
     * through the Data Quote: a draft saved directly that the Data Quote refuses (two lines with one key, a line in
     * another currency, a bad roll-up), or a supplier-listing line with no snapshot, throws and nothing is sent.
     */
    public function send(?DateTimeInterface $expiresAt = null): self
    {
        $this->refresh();

        if ($this->status !== QuoteStatus::Draft) {
            throw InvalidQuoteTransition::status('sent', $this->status->value);
        }

        $now = self::instant(CarbonImmutable::now());
        $expires = $expiresAt === null ? null : self::instant($expiresAt);

        if ($expires !== null && $expires->lessThanOrEqualTo($now)) {
            throw InvalidQuoteTransition::expiry();
        }

        $current = $this->current_revision;

        DB::transaction(function () use ($current, $now, $expires): void {
            $frozen = QuoteRevision::query()
                ->where('quote_id', $this->getKey())
                ->where('number', $current)
                ->whereNull('sent_at')
                ->update(['sent_at' => $now, 'expires_at' => $expires, 'updated_at' => $now]);

            if ($frozen !== 1) {
                throw InvalidQuoteTransition::raced('sent');
            }

            // Thrown from here, the transaction rolls the freeze back.
            foreach ($this->toData($current)->shopLines() as $line) {
                if ($line->source->kind === QuoteLineSourceKind::SupplierListing && $line->snapshot === null) {
                    throw InvalidQuote::unsnapshotted($line->key);
                }
            }

            if (! $this->guarded(QuoteStatus::Draft, $current, ['status' => QuoteStatus::Sent->value])) {
                throw InvalidQuoteTransition::raced('sent');
            }
        });

        $this->refresh();
        QuoteSent::dispatch($this, $current);

        return $this;
    }

    /**
     * Accept revision `$revision`: it must be the current revision, sent, and not expired, and the quote must be sent
     * (so not already accepted, declined or expired). The checks here give the reason; the write is the authority: it
     * carries every one of them, the expiry included (`expires_at is null or > now`, read again at the write), so a
     * deadline crossed or a rival transition between check and write makes it throw.
     */
    public function accept(int $revision): self
    {
        $this->refresh();
        $checkedAt = self::instant(CarbonImmutable::now());

        if ($this->status !== QuoteStatus::Sent) {
            throw InvalidQuoteTransition::status('accepted', $this->status->value);
        }

        if ($revision !== $this->current_revision) {
            throw InvalidQuoteTransition::superseded($revision, $this->current_revision);
        }

        $kept = $this->revision($revision);

        if (! $kept->isSent()) {
            throw InvalidQuoteTransition::unsent($revision);
        }

        if ($kept->expires_at !== null && $kept->expires_at->lessThanOrEqualTo($checkedAt)) {
            throw InvalidQuoteTransition::expired($revision);
        }

        $now = self::instant(CarbonImmutable::now()); // read again: the write decides at its own moment
        $revisions = (new QuoteRevision)->getTable();
        $quotes = $this->getTable();

        $moved = $this->guarded(QuoteStatus::Sent, $revision, [
            'status' => QuoteStatus::Accepted->value,
            'accepted_revision' => $revision,
        ], fn ($query) => $query->whereNull('accepted_revision')->whereExists(fn ($sub) => $sub
            ->from($revisions)
            ->whereColumn("{$revisions}.quote_id", "{$quotes}.id")
            ->where("{$revisions}.number", $revision)
            ->whereNotNull("{$revisions}.sent_at")
            ->where(fn ($expiry) => $expiry->whereNull("{$revisions}.expires_at")->orWhere("{$revisions}.expires_at", '>', $now))));

        if (! $moved) {
            $kept = $this->revision($revision);

            if ($kept->expires_at !== null && $kept->expires_at->lessThanOrEqualTo($now)) {
                throw InvalidQuoteTransition::expired($revision);
            }

            throw InvalidQuoteTransition::raced('accepted');
        }

        $this->refresh();
        QuoteAccepted::dispatch($this, $revision);

        return $this;
    }

    public function decline(): self
    {
        $revision = $this->close(QuoteStatus::Declined, 'declined');
        QuoteDeclined::dispatch($this, $revision);

        return $this;
    }

    public function expire(): self
    {
        $this->close(QuoteStatus::Expired, 'expired');

        return $this;
    }

    /**
     * The accepted revision as invoice lines: its customer view ({@see QuoteData::toInvoiceLines()}), which passes
     * `Invoice::forLines`. The first call stamps `converted_at`, in one guarded write (accepted, at that revision,
     * not yet converted) whose row count is checked. Finding nothing to stamp, it reads the quote again: if that same
     * accepted revision is already stamped, the call is a repeat and gets the same lines; otherwise it throws.
     *
     * @return list<InvoiceLine>
     */
    public function toInvoiceLines(): array
    {
        $this->refresh();

        if ($this->status !== QuoteStatus::Accepted || $this->accepted_revision === null) {
            throw InvalidQuoteTransition::status('converted to invoice lines', $this->status->value);
        }

        $accepted = $this->accepted_revision;
        $lines = $this->toData($accepted)->toInvoiceLines();
        $now = self::instant(CarbonImmutable::now());

        $stamped = self::query()->whereKey($this->getKey())
            ->where('status', QuoteStatus::Accepted->value)
            ->where('accepted_revision', $accepted)
            ->where('current_revision', $accepted)
            ->whereNull('converted_at')
            ->update(['converted_at' => $now, 'updated_at' => $now]);

        $this->refresh();

        if ($stamped !== 1
            && ! ($this->status === QuoteStatus::Accepted && $this->accepted_revision === $accepted && $this->converted_at !== null)) {
            throw InvalidQuoteTransition::raced('converted to invoice lines');
        }

        return $lines;
    }

    /** @return array<string, mixed> the `attributes` column: the host's own */
    public function hostAttributes(): array
    {
        return $this->getAttribute('attributes') ?? [];
    }

    /** A revision (the current one by default) read back as a Data Quote: the shop's view, rebuilt and checked again. */
    public function toData(?int $revision = null): QuoteData
    {
        return new QuoteData(
            merchantId: $this->merchant_id,
            currency: $this->currency,
            lines: array_map(fn (array $line) => QuoteLine::from($line), $this->revision($revision)->lines),
            attributes: $this->hostAttributes(),
        );
    }

    /** @return list<QuoteLine> the shop's lines of a revision (the current one by default), snapshots included */
    public function shopLines(?int $revision = null): array
    {
        return $this->toData($revision)->shopLines();
    }

    /** @return list<QuoteLine> what the Customer may see of a revision (the current one by default) */
    public function customerLines(?int $revision = null): array
    {
        return $this->toData($revision)->customerLines();
    }

    protected static function booted(): void
    {
        static::creating(function (Quote $quote): void {
            if ($quote->status !== QuoteStatus::Draft
                || (int) $quote->current_revision !== 1
                || $quote->accepted_revision !== null
                || $quote->converted_at !== null) {
                throw InvalidQuoteRecord::start();
            }
        });

        static::updating(function (Quote $quote): void {
            foreach (self::LIFECYCLE as $column) {
                if ($quote->isDirty($column)) {
                    throw InvalidQuoteRecord::lifecycle($column);
                }
            }
        });

        static::saving(function (Quote $quote): void {
            if (! $quote->exists) {
                $quote->currency = strtoupper((string) $quote->currency);
            }

            foreach (['merchant_id', 'customer_ref'] as $column) {
                if (trim((string) $quote->{$column}) === '') {
                    throw InvalidQuoteRecord::blank($column);
                }
            }

            if (preg_match('/\A[A-Z]{3}\z/', (string) $quote->currency) !== 1) {
                throw InvalidQuoteRecord::currency((string) $quote->currency);
            }

            if ($quote->getAttribute('attributes') === null) {
                $quote->setAttribute('attributes', []);
            }
        });
    }

    private function close(QuoteStatus $to, string $action): int
    {
        $this->refresh();

        if ($this->status !== QuoteStatus::Sent) {
            throw InvalidQuoteTransition::status($action, $this->status->value);
        }

        $revision = $this->current_revision;

        if (! $this->guarded(QuoteStatus::Sent, $revision, ['status' => $to->value])) {
            throw InvalidQuoteTransition::raced($action);
        }

        $this->refresh();

        return $revision;
    }

    /**
     * Update this quote only if it still stands at `$status` and `$revision`; true when it did.
     *
     * @param  array<string, mixed>  $values
     */
    private function guarded(QuoteStatus $status, int $revision, array $values, ?callable $also = null): bool
    {
        $query = self::query()->whereKey($this->getKey())
            ->where('status', $status->value)
            ->where('current_revision', $revision);

        if ($also !== null) {
            $also($query);
        }

        return $query->update($values + ['updated_at' => self::instant(CarbonImmutable::now())]) === 1;
    }

    /**
     * An instant as the database keeps it: in the application's timezone (Eloquent writes a date without its offset
     * and reads it back in that zone) and to the second, so what is checked is what is stored.
     */
    private static function instant(DateTimeInterface $at): CarbonImmutable
    {
        return CarbonImmutable::instance($at)->setTimezone(date_default_timezone_get())->startOfSecond();
    }

    /** @return list<array<string, mixed>> */
    private static function storedLines(QuoteData $quote): array
    {
        return array_map(fn (QuoteLine $line) => $line->toArray(), $quote->shopLines());
    }
}
