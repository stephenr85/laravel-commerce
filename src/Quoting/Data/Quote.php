<?php

namespace Rushing\Commerce\Quoting\Data;

use Rushing\Commerce\Data\InvoiceLine;
use Rushing\Commerce\Data\Money;
use Rushing\Commerce\Exceptions\InvalidQuote;
use Rushing\Commerce\Exceptions\RollUpCurrencyMismatch;
use Rushing\Commerce\Exceptions\RollUpNested;
use Rushing\Commerce\Exceptions\RollUpOutOfRange;
use Rushing\Commerce\Exceptions\RollUpTargetMissing;
use Rushing\Commerce\Exceptions\RollUpTaxCodeMismatch;
use Schemastud\DataSchemas\Contracts\SchemaIdentity;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * A Quote as a value (ADR-0006, CONTEXT.md, Quoting): a Merchant, a currency, its lines in order, and `attributes`,
 * the host's own (the package reads nothing in it). Building one throws {@see InvalidQuote} for a line in another
 * currency or two lines with one key, so a Quote that exists can always be invoiced: its customer view,
 * {@see toInvoiceLines()}, passes the Invoice's check, and {@see total()} is what that Invoice totals.
 *
 * A line may roll into another ({@see QuoteLine::$rollsInto}): building checks that the target exists, is one level
 * deep, and shares the line's currency and tax code, each with its own {@see \Rushing\Commerce\Exceptions\InvalidRollUp}.
 * The shop sees every line ({@see shopLines()}); the Customer sees {@see customerLines()}.
 *
 * Every line is rebuilt when the quote is built ({@see QuoteLine::rebuilt()}), so a line changed after it was made,
 * or its Money written to, is checked again; the properties are readonly, and {@see total()} and the customer view
 * hand out Money of their own.
 *
 * Nothing here is stored, drafted or issued: keeping a Quote and sending it are a later step (ADR-0007), and an
 * invoice draft stays the host's.
 */
class Quote extends Data implements SchemaIdentity
{
    /**
     * The largest magnitude, in minor units, a line and its roll-ups may sum to: what `InvoiceLine::extend` can take
     * at quantity 1 without its scaled, doubled intermediate leaving a 64-bit integer.
     */
    public const ROLL_UP_LIMIT = 461_168_601_842_738; // intdiv(PHP_INT_MAX - 10_000, 20_000)

    public readonly string $currency;

    /** @var list<QuoteLine> */
    #[DataCollectionOf(QuoteLine::class)]
    public readonly array $lines;

    /**
     * @param  array<int, QuoteLine>  $lines
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(
        public readonly string $merchantId,
        string $currency,
        array $lines = [],
        public readonly array $attributes = [],
    ) {
        $code = strtoupper($currency);

        if (preg_match('/^[A-Z]{3}$/', $code) !== 1) {
            throw InvalidQuote::currencyCode($currency);
        }

        /** @var array<string, QuoteLine> $byKey */
        $byKey = [];

        foreach (array_values($lines) as $given) {
            $line = $given->rebuilt(); // both Money re-read, the amount re-extended, the codes upper-cased

            if (isset($byKey[$line->key])) {
                throw InvalidQuote::duplicateKey($line->key);
            }

            $byKey[$line->key] = $line;
        }

        // The roll-ups before the quote's currency, so a roll-up across currencies is named as one.
        foreach ($byKey as $line) {
            if ($line->rollsInto === null) {
                continue;
            }

            $target = $byKey[$line->rollsInto] ?? throw RollUpTargetMissing::for($line->key, $line->rollsInto);

            if ($target->rollsInto !== null || $target === $line) {
                throw RollUpNested::for($line->key, $target->key);
            }

            if ($line->unitAmount->currency !== $target->unitAmount->currency) {
                throw RollUpCurrencyMismatch::for($line->key, $line->unitAmount->currency, $target->key, $target->unitAmount->currency);
            }

            if ($line->taxCode !== $target->taxCode) {
                throw RollUpTaxCodeMismatch::for($line->key, $line->taxCode, $target->key, $target->taxCode);
            }
        }

        // Each target's customer-view amount must still extend as an InvoiceLine at quantity 1.
        foreach ($byKey as $target) {
            $sum = $target->amount->minorUnits;

            foreach ($byKey as $line) {
                if ($line->rollsInto === $target->key) {
                    $sum += $line->amount->minorUnits; // an int overflow turns the sum into a float, refused below
                }
            }

            if (! is_int($sum) || abs($sum) > self::ROLL_UP_LIMIT) {
                throw RollUpOutOfRange::for($target->key, self::ROLL_UP_LIMIT);
            }
        }

        foreach ($byKey as $line) {
            if ($line->unitAmount->currency !== $code) {
                throw InvalidQuote::currency($line->key, $line->unitAmount->currency, $code);
            }
        }

        $this->currency = $code;
        $this->lines = array_values($byKey);
    }

    /**
     * The Merchant's view: every line as entered, rolled-in lines included, each a copy of its own.
     *
     * @return list<QuoteLine>
     */
    public function shopLines(): array
    {
        return array_map(fn (QuoteLine $line): QuoteLine => $line->rebuilt(), $this->lines);
    }

    /**
     * The Customer's view, in line order, with no source on any line: a rolled-in line is left out; a line that takes roll-ups shows as quantity 1
     * at a unit amount of its own amount plus every amount rolled into it, so its amount is that sum exactly and
     * rounds nowhere (two at $10.00 with a $0.01 fee rolled in is one line of $20.01, never 2 x $10.005); every
     * other line is as entered. It totals {@see total()}. No line in it rolls anywhere.
     *
     * @return list<QuoteLine>
     */
    public function customerLines(): array
    {
        $rolled = [];

        foreach ($this->lines as $line) {
            if ($line->rollsInto !== null) {
                $rolled[$line->rollsInto] = ($rolled[$line->rollsInto] ?? 0) + $line->amount->minorUnits;
            }
        }

        $view = [];

        foreach ($this->lines as $line) {
            if ($line->rollsInto !== null) {
                continue;
            }

            // No source reaches the Customer: it names the Merchant's suppliers and catalog (ADR-0006).
            $view[] = isset($rolled[$line->key])
                ? QuoteLine::for(
                    key: $line->key,
                    description: $line->description,
                    unitAmount: new Money($line->amount->minorUnits + $rolled[$line->key], $this->currency),
                    quantity: 1,
                    taxCode: $line->taxCode,
                    source: QuoteLineSource::none(),
                )
                : new QuoteLine(
                    key: $line->key,
                    description: $line->description,
                    quantity: $line->quantity,
                    unitAmount: new Money($line->unitAmount->minorUnits, $line->unitAmount->currency),
                    amount: new Money($line->amount->minorUnits, $line->amount->currency),
                    taxCode: $line->taxCode,
                    source: QuoteLineSource::none(),
                );
        }

        return $view;
    }

    /**
     * The sum of every line's amount, rolled-in lines included, in the quote's currency; zero for a quote with no lines.
     * The shop's lines and the customer's view both total it.
     */
    public function total(): Money
    {
        return array_reduce(
            $this->lines,
            fn (Money $sum, QuoteLine $line): Money => $sum->plus($line->amount), // plus() returns a new Money
            Money::zero($this->currency),
        );
    }

    /**
     * The customer view ({@see customerLines()}) as InvoiceLines, in order, with each amount as it stands. An Invoice
     * of them ({@see \Rushing\Commerce\Data\Invoice::forLines()}, in the quote's currency) totals {@see total()}.
     *
     * @return list<InvoiceLine>
     */
    public function toInvoiceLines(): array
    {
        return array_map(fn (QuoteLine $line): InvoiceLine => $line->toInvoiceLine(), $this->customerLines());
    }

    public static function schemaName(): string
    {
        return 'commerce/quote';
    }

    /**
     * Version 2 (sourcing 10): its own properties are as in v1, but its lines are `commerce/quote-line/2`, which gained
     * `rollsInto` (additive, nullable, defaulted), so the v1 -> v2 step is the identity on a stored payload.
     */
    public static function schemaVersion(): int
    {
        return 2;
    }
}
