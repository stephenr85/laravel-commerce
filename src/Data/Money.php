<?php

namespace Rushing\Commerce\Data;

use InvalidArgumentException;
use Schemastud\DataSchemas\Contracts\SchemaIdentity;
use Spatie\LaravelData\Data;

/**
 * An immutable amount as minor units plus an ISO-4217 currency. Arithmetic that
 * crosses currencies throws — the engine never silently converts.
 */
class Money extends Data implements SchemaIdentity
{
    /** Stripe's zero-decimal currencies: the amount is in whole units of the currency itself. */
    private const ZERO_DECIMAL = ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];

    /** Stripe's three-decimal currencies. */
    private const THREE_DECIMAL = ['BHD', 'JOD', 'KWD', 'OMR', 'TND'];

    public function __construct(
        public int $minorUnits,
        public string $currency,
    ) {}

    public static function of(int $minorUnits, string $currency = 'USD'): self
    {
        return new self($minorUnits, strtoupper($currency));
    }

    public static function zero(string $currency = 'USD'): self
    {
        return new self(0, strtoupper($currency));
    }

    /**
     * The single rounding point between sub-cent cost metering and a chargeable
     * amount (ADR-0002): a fractional-USD total rounds once, here, into minor
     * units. Assumes a two-decimal (cents) currency.
     */
    public static function fromUsd(float $usd, string $currency = 'USD'): self
    {
        return new self((int) round($usd * 100), strtoupper($currency));
    }

    public function plus(Money $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->minorUnits + $other->minorUnits, $this->currency);
    }

    public function times(int $quantity): self
    {
        return new self($this->minorUnits * $quantity, $this->currency);
    }

    /**
     * How many decimal places the currency's major unit has, as Stripe counts its minor units: none for the yen and
     * the other zero-decimal currencies, three for the dinars, two for the rest.
     */
    public function decimals(): int
    {
        return match (true) {
            in_array(strtoupper($this->currency), self::ZERO_DECIMAL, true) => 0,
            in_array(strtoupper($this->currency), self::THREE_DECIMAL, true) => 3,
            default => 2,
        };
    }

    public function isZero(): bool
    {
        return $this->minorUnits === 0;
    }

    private function assertSameCurrency(Money $other): void
    {
        if ($this->currency !== $other->currency) {
            throw new InvalidArgumentException(
                "Cannot combine {$this->currency} with {$other->currency}."
            );
        }
    }

    public static function schemaName(): string
    {
        return 'commerce/money';
    }

    public static function schemaVersion(): int
    {
        return 1;
    }
}
