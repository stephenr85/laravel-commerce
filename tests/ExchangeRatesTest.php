<?php

use Carbon\CarbonImmutable;
use Rushing\Commerce\Contracts\ExchangeRateSource;
use Rushing\Commerce\Data\Money;
use Rushing\Commerce\Exceptions\ExchangeRateUnavailable;
use Rushing\Commerce\Exchange\CurrencyConverter;
use Rushing\Commerce\Exchange\Data\ExchangeRate;
use Rushing\Commerce\Exchange\Drivers\FixedRates;
use Rushing\Commerce\Exchange\Drivers\TableRates;
use Rushing\Commerce\Exchange\ExchangeRateRecorder;
use Rushing\Commerce\Exchange\ExchangeRatesManager;

/**
 * Sourcing 05: exchange rates and the converter (ADR-0005). A converted amount is computed at read
 * time, in decimal maths, rounded half up once; a missing rate throws rather than guessing.
 */
function converterWithFixed(array $rates): CurrencyConverter
{
    config()->set('commerce.exchange.driver', 'fixed');
    config()->set('commerce.exchange.fixed', $rates);
    app(ExchangeRatesManager::class)->forgetDrivers(); // the fixed driver reads config when built

    return app(CurrencyConverter::class);
}

function recordRate(string $from, string $to, string $rate, string $asOf, string $source = 'ecb'): void
{
    app(ExchangeRateRecorder::class)->record(
        new ExchangeRate($from, $to, $rate, CarbonImmutable::parse($asOf, 'UTC'), $source)
    );
}

describe('the converter', function () {
    it('converts 100.00 EUR at 1.0832 into 108.32 USD, and says which rate it used', function () {
        $converted = converterWithFixed(['EUR' => ['USD' => '1.0832']])
            ->convert(Money::of(10000, 'EUR'), 'USD');

        expect($converted->money)->toEqual(Money::of(10832, 'USD'))
            ->and($converted->rate->from)->toBe('EUR')
            ->and($converted->rate->to)->toBe('USD')
            ->and($converted->rate->rate)->toBe('1.0832')
            ->and($converted->rate->source)->toBe('config');
    });

    it('converts ¥1,000 at 0.0064 into 6.40 USD (a zero-decimal source)', function () {
        $converted = converterWithFixed(['JPY' => ['USD' => '0.0064']])
            ->convert(Money::of(1000, 'JPY'), 'USD');

        expect($converted->money)->toEqual(Money::of(640, 'USD'));
    });

    it('converts 1.000 KWD into USD by its three decimals', function () {
        $converted = converterWithFixed(['KWD' => ['USD' => '3.2587']])
            ->convert(Money::of(1000, 'KWD'), 'USD');

        expect($converted->money)->toEqual(Money::of(326, 'USD')); // 3.2587 rounds half up to 3.26
    });

    it('rounds half up, once, at the end', function () {
        $converter = converterWithFixed(['EUR' => ['USD' => '1.005']]);

        expect($converter->convert(Money::of(100, 'EUR'), 'USD')->money->minorUnits)->toBe(101) // 100.5 -> 101
            ->and($converter->convert(Money::of(300, 'EUR'), 'USD')->money->minorUnits)->toBe(302); // 301.5 -> 302
    });

    it('converts over the inverse pair when only that one is known, and returns the inverse rate', function () {
        $converted = converterWithFixed(['USD' => ['EUR' => '0.8']])
            ->convert(Money::of(10000, 'EUR'), 'USD');

        expect($converted->money)->toEqual(Money::of(12500, 'USD'))
            ->and($converted->rate->from)->toBe('USD')
            ->and($converted->rate->to)->toBe('EUR')
            ->and($converted->rate->rate)->toBe('0.8');
    });

    it('prefers the direct pair over the inverse one', function () {
        $converted = converterWithFixed(['EUR' => ['USD' => '1.10'], 'USD' => ['EUR' => '0.5']])
            ->convert(Money::of(10000, 'EUR'), 'USD');

        expect($converted->money)->toEqual(Money::of(11000, 'USD'));
    });

    it('throws ExchangeRateUnavailable naming both currencies when neither direction has a rate', function () {
        $converter = converterWithFixed(['EUR' => ['USD' => '1.0832']]);

        try {
            $converter->convert(Money::of(1000, 'GBP'), 'USD');
            $this->fail('A conversion with no rate must throw.');
        } catch (ExchangeRateUnavailable $e) {
            expect($e->from)->toBe('GBP')
                ->and($e->to)->toBe('USD')
                ->and($e->getMessage())->toContain('GBP')
                ->and($e->getMessage())->toContain('USD');
        }
    });

    it('returns the same Money and no rate when the currency already matches, without asking for one', function () {
        $money = Money::of(4321, 'USD');
        $converted = converterWithFixed([])->convert($money, 'usd');

        expect($converted->money)->toBe($money)
            ->and($converted->rate)->toBeNull();
    });

    it('rounds a half to JPY up and just below it down, direct and inverse', function () {
        $direct = converterWithFixed(['USD' => ['JPY' => '100.5']]);
        expect($direct->convert(Money::of(100, 'USD'), 'JPY')->money)->toEqual(Money::of(101, 'JPY'));

        $direct = converterWithFixed(['USD' => ['JPY' => '100.499999999999']]);
        expect($direct->convert(Money::of(100, 'USD'), 'JPY')->money)->toEqual(Money::of(100, 'JPY'));

        // Only JPY to USD is known: USD 2.01 / 0.02 = 100.5 JPY, and / 0.020001 = 100.49... JPY.
        $inverse = converterWithFixed(['JPY' => ['USD' => '0.02']]);
        expect($inverse->convert(Money::of(201, 'USD'), 'JPY')->money)->toEqual(Money::of(101, 'JPY'));

        $inverse = converterWithFixed(['JPY' => ['USD' => '0.020001']]);
        expect($inverse->convert(Money::of(201, 'USD'), 'JPY')->money)->toEqual(Money::of(100, 'JPY'));
    });

    it('rounds a half to KWD\'s three decimals up and just below it down, direct and inverse', function () {
        // USD 1.00 is 1000 in KWD's scale: * 0.3075 = 307.5 fils, * 0.30749 = 307.49 fils.
        $direct = converterWithFixed(['USD' => ['KWD' => '0.3075']]);
        expect($direct->convert(Money::of(100, 'USD'), 'KWD')->money)->toEqual(Money::of(308, 'KWD'));

        $direct = converterWithFixed(['USD' => ['KWD' => '0.30749']]);
        expect($direct->convert(Money::of(100, 'USD'), 'KWD')->money)->toEqual(Money::of(307, 'KWD'));

        // Only KWD to USD is known: USD 0.98 is 980 in KWD's scale; / 8 = 122.5 fils, / 8.0001 = 122.49... fils.
        $inverse = converterWithFixed(['KWD' => ['USD' => '8']]);
        expect($inverse->convert(Money::of(98, 'USD'), 'KWD')->money)->toEqual(Money::of(123, 'KWD'));

        $inverse = converterWithFixed(['KWD' => ['USD' => '8.0001']]);
        expect($inverse->convert(Money::of(98, 'USD'), 'KWD')->money)->toEqual(Money::of(122, 'KWD'));
    });

    it('refuses a rate that is not positive', function () {
        converterWithFixed(['EUR' => ['USD' => '0']])->convert(Money::of(100, 'EUR'), 'USD');
    })->throws(InvalidArgumentException::class);
});

describe('the fixed driver', function () {
    it('refuses a float rate in config', function () {
        (new FixedRates(['EUR' => ['USD' => 1.0832]]))->rate('EUR', 'USD');
    })->throws(InvalidArgumentException::class, 'decimal string');

    it('stamps a rate with the instant asked for, and with now when none is', function () {
        $driver = new FixedRates(['EUR' => ['USD' => '1.10']]);
        $at = CarbonImmutable::parse('2026-12-15 12:00:00.250000', 'UTC');
        CarbonImmutable::setTestNow('2026-12-31 08:00:00');

        try {
            expect($driver->rate('EUR', 'USD', $at)->asOf->format('Y-m-d H:i:s.u'))->toBe('2026-12-15 12:00:00.250000')
                ->and($driver->rate('EUR', 'USD')->asOf->toDateTimeString())->toBe('2026-12-31 08:00:00');
        } finally {
            CarbonImmutable::setTestNow();
        }
    });
});

describe('the table driver', function () {
    it('picks the latest rate at or before $at and ignores later ones', function () {
        recordRate('EUR', 'USD', '1.0500', '2026-12-01 00:00:00');
        recordRate('EUR', 'USD', '1.0800', '2026-12-15 00:00:00');
        recordRate('EUR', 'USD', '1.2000', '2026-12-31 00:00:00'); // after $at: never used

        $rate = (new TableRates)->rate('EUR', 'USD', CarbonImmutable::parse('2026-12-20 12:00:00', 'UTC'));

        expect($rate->rate)->toBe('1.08')
            ->and($rate->asOf->toDateTimeString())->toBe('2026-12-15 00:00:00')
            ->and($rate->source)->toBe('ecb');
    });

    it('counts a rate recorded exactly at $at as at or before it', function () {
        recordRate('EUR', 'USD', '1.0800', '2026-12-15 00:00:00');

        expect((new TableRates)->rate('EUR', 'USD', CarbonImmutable::parse('2026-12-15 00:00:00', 'UTC'))->rate)
            ->toBe('1.08');
    });

    it('has no rate when every row is after $at', function () {
        recordRate('EUR', 'USD', '1.0800', '2026-12-15 00:00:00');

        expect((new TableRates)->rate('EUR', 'USD', CarbonImmutable::parse('2026-12-14 23:59:59', 'UTC')))->toBeNull();
    });

    it('makes a conversion at a time before every row throw, not fall back to a later rate', function () {
        config()->set('commerce.exchange.driver', 'table');
        recordRate('EUR', 'USD', '1.0800', '2026-12-15 00:00:00');

        app(CurrencyConverter::class)->convert(Money::of(100, 'EUR'), 'USD', CarbonImmutable::parse('2026-12-01', 'UTC'));
    })->throws(ExchangeRateUnavailable::class, 'EUR to USD');

    it('keeps one row per pair, time and source: recording it again replaces the rate', function () {
        recordRate('EUR', 'USD', '1.0800', '2026-12-15 00:00:00');
        recordRate('EUR', 'USD', '1.0900', '2026-12-15 00:00:00');

        expect((new TableRates)->rate('EUR', 'USD', CarbonImmutable::parse('2026-12-16', 'UTC'))->rate)->toBe('1.09');
    });

    it('keeps a rate exact through the table, even where SQLite would read a float', function () {
        // As a float, 100.499999999999 reads back as 100.5 and USD 1.00 would become JPY 101.
        config()->set('commerce.exchange.driver', 'table');
        recordRate('USD', 'JPY', '100.499999999999', '2026-12-15 00:00:00');

        $converted = app(CurrencyConverter::class)->convert(Money::of(100, 'USD'), 'JPY');

        expect($converted->rate->rate)->toBe('100.499999999999')
            ->and($converted->money)->toEqual(Money::of(100, 'JPY'));
    });

    it('refuses to record a rate the decimal(24,12) column would round', function (string $rate) {
        recordRate('EUR', 'USD', $rate, '2026-12-15 00:00:00');
    })->with([
        'thirteen decimals' => '1.0832000000001',
        'thirteen integer digits' => '1234567890123',
    ])->throws(InvalidArgumentException::class, '12 digits');

    it('compares times to the microsecond: before, equal to and after a rate within one second', function () {
        recordRate('EUR', 'USD', '1.0800', '2026-12-15 12:00:00.900000');
        $driver = new TableRates;

        expect($driver->rate('EUR', 'USD', CarbonImmutable::parse('2026-12-15 12:00:00.100000', 'UTC')))->toBeNull()
            ->and($driver->rate('EUR', 'USD', CarbonImmutable::parse('2026-12-15 12:00:00.899999', 'UTC')))->toBeNull()
            ->and($driver->rate('EUR', 'USD', CarbonImmutable::parse('2026-12-15 12:00:00.900000', 'UTC'))->rate)->toBe('1.08')
            ->and($driver->rate('EUR', 'USD', CarbonImmutable::parse('2026-12-15 12:00:00.900001', 'UTC'))->rate)->toBe('1.08')
            ->and($driver->rate('EUR', 'USD', CarbonImmutable::parse('2026-12-15 12:00:00.900001', 'UTC'))->asOf->format('Y-m-d H:i:s.u'))
            ->toBe('2026-12-15 12:00:00.900000');
    });

    it('keeps two rates from one source within the same second apart', function () {
        recordRate('EUR', 'USD', '1.0800', '2026-12-15 12:00:00.100000');
        recordRate('EUR', 'USD', '1.0900', '2026-12-15 12:00:00.600000');
        $driver = new TableRates;

        expect($driver->rate('EUR', 'USD', CarbonImmutable::parse('2026-12-15 12:00:00.500000', 'UTC'))->rate)->toBe('1.08')
            ->and($driver->rate('EUR', 'USD', CarbonImmutable::parse('2026-12-15 12:00:00.600000', 'UTC'))->rate)->toBe('1.09');
    });

    it('compares a time given with another offset as the same instant in UTC', function () {
        // Recorded at 13:00:00.500 in +01:00, which is 12:00:00.500 UTC.
        app(ExchangeRateRecorder::class)->record(new ExchangeRate(
            'EUR', 'USD', '1.08', CarbonImmutable::parse('2026-12-15T13:00:00.500+01:00'), 'ecb'
        ));
        $driver = new TableRates;

        expect($driver->rate('EUR', 'USD', CarbonImmutable::parse('2026-12-15T12:00:00.499Z')))->toBeNull()
            ->and($driver->rate('EUR', 'USD', CarbonImmutable::parse('2026-12-15T07:00:00.500-05:00'))->rate)->toBe('1.08')
            ->and($driver->rate('EUR', 'USD', CarbonImmutable::parse('2026-12-15T07:00:00.499-05:00')))->toBeNull();
    });

    it('converts through the manager when the table driver is selected', function () {
        config()->set('commerce.exchange.driver', 'table');
        recordRate('EUR', 'USD', '1.0832', '2026-12-15 00:00:00');

        $converted = app(CurrencyConverter::class)->convert(Money::of(10000, 'EUR'), 'USD');

        expect($converted->money)->toEqual(Money::of(10832, 'USD'))
            ->and($converted->rate->source)->toBe('ecb');
    });
});

/*
 * Conformance: what every exchange-rate driver must do, shipped or a host's. Each case builds the driver
 * with one known pair, EUR to USD at 1.0832, as of 2026-12-15.
 */
dataset('exchange-rate drivers', [
    'fixed' => [function (): ExchangeRateSource {
        config()->set('commerce.exchange.fixed', ['EUR' => ['USD' => '1.0832']]);

        return app(ExchangeRatesManager::class)->driver('fixed');
    }],
    'table' => [function (): ExchangeRateSource {
        recordRate('EUR', 'USD', '1.0832', '2026-12-15 00:00:00');

        return app(ExchangeRatesManager::class)->driver('table');
    }],
    'swap' => [function (): ExchangeRateSource {
        // swap's own in-memory provider: swap gives the rate as a float, which the driver converts exactly.
        config()->set('commerce.exchange.swap', [
            'providers' => ['array' => [['EUR/USD' => 1.0832], ['2026-12-20' => ['EUR/USD' => 1.0832]]]],
        ]);

        return app(ExchangeRatesManager::class)->driver('swap');
    }],
]);

describe('every exchange-rate driver', function () {
    it('answers a known pair with the pair it was asked, a decimal-string rate, a time and a source', function (Closure $make) {
        $rate = $make()->rate('eur', 'usd', CarbonImmutable::parse('2026-12-20', 'UTC'));

        expect($rate)->toBeInstanceOf(ExchangeRate::class)
            ->and($rate->from)->toBe('EUR')
            ->and($rate->to)->toBe('USD')
            ->and($rate->rate)->toBe('1.0832')
            ->and($rate->asOf)->toBeInstanceOf(CarbonImmutable::class)
            ->and($rate->source)->not->toBe('');
    })->with('exchange-rate drivers');

    it('answers null for a pair it has no rate for, and does not invert on its own', function (Closure $make) {
        $source = $make();

        expect($source->rate('GBP', 'USD', CarbonImmutable::parse('2026-12-20', 'UTC')))->toBeNull()
            ->and($source->rate('USD', 'EUR', CarbonImmutable::parse('2026-12-20', 'UTC')))->toBeNull();
    })->with('exchange-rate drivers');
});

describe('the manager', function () {
    it('is the default ExchangeRateSource, bound with bindIf', function () {
        expect(app(ExchangeRateSource::class))->toBe(app(ExchangeRatesManager::class));
    });

    it('selects the driver from commerce.exchange.driver, default fixed', function () {
        expect(app(ExchangeRatesManager::class)->getDefaultDriver())->toBe('fixed');

        config()->set('commerce.exchange.driver', 'table');

        expect(app(ExchangeRatesManager::class)->driver())->toBeInstanceOf(TableRates::class);
    });

    it('reports the three shipped drivers as factories, building none to list them', function () {
        $manager = app(ExchangeRatesManager::class);

        expect(array_map(strval(...), $manager->keys()))->toBe([
            'commerce.exchange.drivers.fixed',
            'commerce.exchange.drivers.table',
            'commerce.exchange.drivers.swap',
        ])->and($manager->resolve('fixed'))->toBeInstanceOf(Closure::class);
    });

    it('builds a host driver the way the docs show: a static closure taking the container', function () {
        app()->instance('tests.rate-feed', new FixedRates(['EUR' => ['USD' => '1.2']]));

        $manager = app(ExchangeRatesManager::class)
            ->extend('feed', static fn ($app) => $app->make('tests.rate-feed'));

        expect($manager->driver('feed')->rate('EUR', 'USD')->rate)->toBe('1.2');
    });

    it('uses a replacement driver even when the old one was already built', function () {
        config()->set('commerce.exchange.fixed', ['EUR' => ['USD' => '1.0832']]);
        $manager = app(ExchangeRatesManager::class);

        expect($manager->rate('EUR', 'USD')->rate)->toBe('1.0832');

        $manager->extend('fixed', static fn () => new FixedRates(['EUR' => ['USD' => '2']]));

        expect($manager->rate('EUR', 'USD')->rate)->toBe('2')
            ->and(app(CurrencyConverter::class)->convert(Money::of(100, 'EUR'), 'USD')->money)->toEqual(Money::of(200, 'USD'));
    });

    it('routes a host driver through extend() into the keyspace', function () {
        $manager = app(ExchangeRatesManager::class)->extend('feed', fn (): FixedRates => new FixedRates(['EUR' => ['USD' => '1.1']]));

        expect($manager->has('feed'))->toBeTrue()
            ->and($manager->driver('feed')->rate('EUR', 'USD')->rate)->toBe('1.1');
    });
});
