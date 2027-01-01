<?php

namespace Rushing\Commerce\Quoting\Data;

use Rushing\Commerce\Data\InvoiceLine;
use Rushing\Commerce\Data\Money;
use Rushing\Commerce\Exceptions\InvalidQuote;
use Schemastud\DataSchemas\Contracts\SchemaIdentity;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * A Quote as a value (ADR-0006, CONTEXT.md, Quoting): a Merchant, a currency, its lines in order, and `attributes`,
 * the host's own (the package reads nothing in it). Building one throws {@see InvalidQuote} for a line in another
 * currency or two lines with one key, so a Quote that exists can always be invoiced: its customer view,
 * {@see toInvoiceLines()}, passes the Invoice's check, and {@see total()} is what that Invoice totals.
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
     * @param  array<int, QuoteLine>  $lines
     * @param  array<string, mixed>  $attributes
     */
    public readonly string $currency;

    /** @var list<QuoteLine> */
    #[DataCollectionOf(QuoteLine::class)]
    public readonly array $lines;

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

        $rebuilt = [];
        $keys = [];

        foreach (array_values($lines) as $given) {
            $line = $given->rebuilt(); // both Money re-read, the amount re-extended, the codes upper-cased

            if ($line->unitAmount->currency !== $code) {
                throw InvalidQuote::currency($line->key, $line->unitAmount->currency, $code);
            }

            if (isset($keys[$line->key])) {
                throw InvalidQuote::duplicateKey($line->key);
            }

            $keys[$line->key] = true;
            $rebuilt[] = $line;
        }

        $this->currency = $code;
        $this->lines = $rebuilt;
    }

    /** The sum of the lines' amounts, in the quote's currency; zero for a quote with no lines. */
    public function total(): Money
    {
        return array_reduce(
            $this->lines,
            fn (Money $sum, QuoteLine $line): Money => $sum->plus($line->amount), // plus() returns a new Money
            Money::zero($this->currency),
        );
    }

    /**
     * The customer view as InvoiceLines, in line order: one for each line, with its amount as it stands. An Invoice of
     * them ({@see \Rushing\Commerce\Data\Invoice::forLines()}, in the quote's currency) totals {@see total()}.
     *
     * @return list<InvoiceLine>
     */
    public function toInvoiceLines(): array
    {
        return array_map(fn (QuoteLine $line): InvoiceLine => $line->toInvoiceLine(), $this->lines);
    }

    public static function schemaName(): string
    {
        return 'commerce/quote';
    }

    public static function schemaVersion(): int
    {
        return 1;
    }
}
