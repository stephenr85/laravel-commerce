<?php

use Carbon\CarbonImmutable;
use Exchanger\Contract\ExchangeRateQuery;
use Exchanger\Contract\ExchangeRateService;
use Exchanger\Exception\Exception as SwapException;
use Illuminate\Support\Facades\DB;
use Rushing\Commerce\Exceptions\ExchangeRateFeedFailed;
use Rushing\Commerce\Exchange\Drivers\SwapExchangeRates;
use Rushing\Commerce\Exchange\Drivers\TableRates;
use Rushing\Commerce\Exchange\ExchangeRatesManager;

/**
 * Sourcing 06: the `swap` exchange-rate driver and the record command. Every rate comes from swap's
 * own in-memory `array` provider (Exchanger\Service\PhpArray) or a fake service: no test reaches the
 * network.
 */
function swapConfig(array $latest, array $historical = []): void
{
    config()->set('commerce.exchange.swap', [
        'providers' => ['array' => [$latest, $historical]],
        'options' => [],
        'cache' => null,
    ]);
}

/** A swap service that fails as a network outage would. */
function swapOutage(): ExchangeRateService
{
    return new class implements ExchangeRateService
    {
        public function getExchangeRate(ExchangeRateQuery $exchangeQuery): Exchanger\Contract\ExchangeRate
        {
            throw new SwapException('connection refused');
        }

        public function supportQuery(ExchangeRateQuery $exchangeQuery): bool
        {
            return true;
        }

        public function getName(): string
        {
            return 'outage';
        }
    };
}

function swapWith(ExchangeRateService ...$services): SwapExchangeRates
{
    $builder = new Swap\Builder;

    foreach ($services as $service) {
        $builder->addExchangeRateService($service);
    }

    return new SwapExchangeRates($builder->build());
}

afterEach(fn () => CarbonImmutable::setTestNow());

describe('the swap driver', function () {
    it('answers a pair as an ExchangeRate with a decimal-string rate, the provider date and swap:<provider>', function () {
        CarbonImmutable::setTestNow('2027-01-05 09:30:00');
        swapConfig(['EUR/USD' => 1.0832], ['2026-12-20' => ['EUR/USD' => '1.0791']]);
        $driver = app(ExchangeRatesManager::class)->driver('swap');

        $latest = $driver->rate('eur', 'usd');
        $historical = $driver->rate('EUR', 'USD', CarbonImmutable::parse('2026-12-20 15:00', 'UTC'));

        expect($driver)->toBeInstanceOf(SwapExchangeRates::class)
            ->and([$latest->from, $latest->to, $latest->rate, $latest->source])->toBe(['EUR', 'USD', '1.0832', 'swap:array'])
            // swap stamps a latest rate with the real clock, not Carbon's test time
            ->and(abs($latest->asOf->getTimestamp() - time()))->toBeLessThan(60)
            ->and($latest->asOf->getTimezone()->getName())->toBe('UTC')
            ->and([$historical->rate, $historical->source, $historical->asOf->toDateString()])->toBe(['1.0791', 'swap:array', '2026-12-20']);
    });

    it('asks for the latest rate for a time today or later, and the historical rate before', function () {
        CarbonImmutable::setTestNow('2027-01-05 09:30:00');
        swapConfig(['EUR/USD' => 1.09], ['2027-01-04' => ['EUR/USD' => 1.08]]);
        $driver = app(ExchangeRatesManager::class)->driver('swap');

        expect($driver->rate('EUR', 'USD', CarbonImmutable::parse('2027-01-05 00:00:01', 'UTC'))->rate)->toBe('1.09')
            ->and($driver->rate('EUR', 'USD', CarbonImmutable::parse('2027-01-09', 'UTC'))->rate)->toBe('1.09')
            ->and($driver->rate('EUR', 'USD', CarbonImmutable::parse('2027-01-04 23:59:59', 'UTC'))->rate)->toBe('1.08')
            ->and($driver->rate('EUR', 'USD', CarbonImmutable::parse('2027-01-03', 'UTC')))->toBeNull();
    });

    it('converts swap\'s float exactly, to the shortest decimal that reads back as the same float', function () {
        expect(SwapExchangeRates::decimal(1.0832))->toBe('1.0832')
            ->and(SwapExchangeRates::decimal(0.1 + 0.2))->toBe('0.30000000000000004')
            ->and(SwapExchangeRates::decimal(0.0000067234))->toBe('0.0000067234')
            ->and(SwapExchangeRates::decimal(149.5))->toBe('149.5')
            ->and(SwapExchangeRates::decimal(2.0))->toBe('2')
            ->and(SwapExchangeRates::decimal(1 / 3))->toBe('0.3333333333333333');

        $before = ini_get('precision');
        ini_set('precision', '4');
        try {
            expect(SwapExchangeRates::decimal(1.08325))->toBe('1.08325');
        } finally {
            ini_set('precision', $before);
        }
    });

    it('refuses a rate that is not a finite positive number', function (float $value) {
        expect(fn () => SwapExchangeRates::decimal($value, 'EUR', 'USD', 'array'))
            ->toThrow(ExchangeRateFeedFailed::class, 'not a finite positive rate');
    })->with([0.0, -1.2, INF, NAN]);

    it('answers null when no provider supports the pair, and does not invert', function () {
        swapConfig(['EUR/USD' => 1.0832]);
        $driver = app(ExchangeRatesManager::class)->driver('swap');

        expect($driver->rate('GBP', 'USD'))->toBeNull()
            ->and($driver->rate('USD', 'EUR'))->toBeNull();
    });

    it('throws on a provider failure rather than reading it as no rate', function () {
        $driver = swapWith(swapOutage());

        expect(fn () => $driver->rate('EUR', 'USD'))->toThrow(ExchangeRateFeedFailed::class, 'connection refused');
    });

    it('falls back along the chain, naming the provider that answered', function () {
        $driver = swapWith(swapOutage(), new Exchanger\Service\PhpArray(['EUR/USD' => 1.0832]));

        expect($driver->rate('EUR', 'USD')->source)->toBe('swap:array');
    });

    it('throws a message naming florianv/swap when the package is not installed', function () {
        expect(fn () => SwapExchangeRates::fromConfig(['providers' => ['array' => [[]]]], null, 'Swap\\MissingBuilder'))
            ->toThrow(ExchangeRateFeedFailed::class, 'florianv/swap');
    });

    it('refuses a configuration with no provider', function () {
        config()->set('commerce.exchange.swap', ['providers' => []]);

        expect(fn () => app(ExchangeRatesManager::class)->driver('swap'))
            ->toThrow(ExchangeRateFeedFailed::class, 'names no provider');
    });

    it('caches through a named Laravel store', function () {
        config()->set('cache.stores.swap-test', ['driver' => 'array']);
        config()->set('commerce.exchange.swap', [
            'providers' => ['array' => [['EUR/USD' => 1.0832]]],
            'options' => ['cache_ttl' => 60],
            'cache' => 'swap-test',
        ]);

        $store = cache()->store('swap-test')->getStore();
        $held = fn (): int => count((fn () => $this->storage)->call($store));

        expect($held())->toBe(0);
        app(ExchangeRatesManager::class)->driver('swap')->rate('EUR', 'USD');
        expect($held())->toBeGreaterThan(0);
    });
});

describe('the record command', function () {
    it('writes each pair at one instant, which the table driver then answers with', function () {
        CarbonImmutable::setTestNow('2027-01-05 09:30:00.123456');
        swapConfig(['EUR/USD' => 1.0832, 'GBP/USD' => 1.2701]);
        config()->set('commerce.exchange.driver', 'swap');

        $this->artisan('commerce:exchange-rates:record', ['pairs' => ['EUR/USD', 'gbp/usd']])->assertSuccessful();

        $rows = DB::table('commerce_exchange_rates')->orderBy('base')->get();
        $table = app(ExchangeRatesManager::class)->driver('table');

        expect($rows)->toHaveCount(2)
            ->and($rows->pluck('as_of')->unique()->all())->toBe(['2027-01-05 09:30:00.123456'])
            ->and($rows->pluck('source')->unique()->all())->toBe(['swap:array'])
            ->and($table)->toBeInstanceOf(TableRates::class)
            ->and($table->rate('EUR', 'USD', CarbonImmutable::parse('2027-01-05 10:00', 'UTC'))->rate)->toBe('1.0832')
            ->and($table->rate('GBP', 'USD', CarbonImmutable::parse('2027-01-05 10:00', 'UTC'))->rate)->toBe('1.2701');
    });

    it('stamps every pair with the run\'s start, however long the fetches take', function () {
        CarbonImmutable::setTestNow('2027-01-05 09:30:00');
        app(ExchangeRatesManager::class)->extend('slow', static fn () => new class implements Rushing\Commerce\Contracts\ExchangeRateSource
        {
            public function rate(string $from, string $to, ?CarbonImmutable $at = null): ?Rushing\Commerce\Exchange\Data\ExchangeRate
            {
                CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(5));

                return new Rushing\Commerce\Exchange\Data\ExchangeRate($from, $to, '1.1', CarbonImmutable::now(), 'slow');
            }
        });

        $this->artisan('commerce:exchange-rates:record', ['pairs' => ['EUR/USD', 'GBP/USD', 'JPY/USD'], '--driver' => 'slow'])->assertSuccessful();

        expect(DB::table('commerce_exchange_rates')->pluck('as_of')->unique()->all())->toBe(['2027-01-05 09:30:00.000000']);
    });

    it('fetches through --driver when given', function () {
        config()->set('commerce.exchange.fixed', ['EUR' => ['USD' => '1.5']]);

        $this->artisan('commerce:exchange-rates:record', ['pairs' => ['EUR/USD'], '--driver' => 'fixed'])->assertSuccessful();

        expect(DB::table('commerce_exchange_rates')->value('source'))->toBe('config');
    });

    it('tries every pair, writes none of a failed one, and exits with failure naming it', function () {
        // EUR/USD is fine; GBP/USD has no rate; JPY/USD has more decimals than the table keeps.
        swapConfig(['EUR/USD' => 1.0832, 'JPY/USD' => 0.0067234123456789]);
        config()->set('commerce.exchange.driver', 'swap');

        $this->artisan('commerce:exchange-rates:record', ['pairs' => ['GBP/USD', 'JPY/USD', 'EUR/USD']])
            ->expectsOutputToContain('GBP/USD: the source has no rate; nothing recorded.')
            ->expectsOutputToContain('JPY/USD: An exchange rate must fit 12 digits')
            ->expectsOutputToContain('2 of 3 pairs were not recorded.')
            ->assertFailed();

        expect(DB::table('commerce_exchange_rates')->pluck('base')->all())->toBe(['EUR']);
    });

    it('carries on past a provider outage and reports it', function () {
        app(ExchangeRatesManager::class)->extend('flaky', static fn () => swapWith(swapOutage()));

        $this->artisan('commerce:exchange-rates:record', ['pairs' => ['EUR/USD'], '--driver' => 'flaky'])
            ->expectsOutputToContain('EUR/USD: The swap feed failed to fetch EUR to USD: ')
            ->assertFailed();

        expect(DB::table('commerce_exchange_rates')->count())->toBe(0);
    });

    it('refuses a mistyped pair before fetching any', function () {
        swapConfig(['EUR/USD' => 1.0832]);
        config()->set('commerce.exchange.driver', 'swap');

        $this->artisan('commerce:exchange-rates:record', ['pairs' => ['EUR/USD', 'EURUSD']])
            ->expectsOutputToContain("'EURUSD' is not a currency pair")
            ->assertExitCode(2);

        expect(DB::table('commerce_exchange_rates')->count())->toBe(0);
    });
});
