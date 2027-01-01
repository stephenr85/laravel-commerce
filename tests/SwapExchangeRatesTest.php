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

/**
 * A PSR-18 client answering every request from a script, bound in the container for `http_client`.
 * Each answer is a status and a body, or a Throwable to throw; `$seen` collects the requested URLs.
 */
function swapHttp(array &$answer, array &$seen = []): void
{
    app()->instance('swap-test.http', new class($answer, $seen) implements Psr\Http\Client\ClientInterface
    {
        public function __construct(private array &$answer, private array &$seen) {}

        public function sendRequest(Psr\Http\Message\RequestInterface $request): Psr\Http\Message\ResponseInterface
        {
            $this->seen[] = (string) $request->getUri();

            if ($this->answer[0] instanceof Throwable) {
                throw $this->answer[0];
            }

            return new GuzzleHttp\Psr7\Response($this->answer[0], [], $this->answer[1]);
        }
    });
}

/** The ECB's feed shape, one day's EUR rates. */
function ecbXml(string $date, string $usd): string
{
    return <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <gesmes:Envelope xmlns:gesmes="http://www.gesmes.org/xml/2002-08-01" xmlns="http://www.ecb.int/vocabulary/2002-08-01/eurofxref">
            <gesmes:subject>Reference rates</gesmes:subject>
            <Cube><Cube time="{$date}"><Cube currency="USD" rate="{$usd}"/></Cube></Cube>
        </gesmes:Envelope>
        XML;
}

function ecbConfig(array $extra = []): void
{
    config()->set('commerce.exchange.swap', [
        'providers' => ['european_central_bank' => []],
        'http_client' => 'swap-test.http',
        'cache' => null,
        ...$extra,
    ]);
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
            ->and(SwapExchangeRates::decimal(1 / 3))->toBe('0.3333333333333333')
            // the nearest 16-digit candidate of 2^-24 misses; an adjacent one round-trips
            ->and(SwapExchangeRates::decimal(2 ** -24))->toBe('0.00000005960464477539063')
            ->and((float) SwapExchangeRates::decimal(2 ** -24))->toBe(2 ** -24);

        $before = [ini_get('precision'), ini_get('serialize_precision')];
        ini_set('precision', '4');
        ini_set('serialize_precision', '4');
        try {
            expect(SwapExchangeRates::decimal(1.08325))->toBe('1.08325')
                ->and(ini_get('serialize_precision'))->toBe('4');
        } finally {
            ini_set('precision', $before[0]);
            ini_set('serialize_precision', $before[1]);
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

    it('throws when the ECB answers an HTTP error, an empty body or malformed XML, and is null only for a date its answer lacks', function () {
        CarbonImmutable::setTestNow('2027-01-05 09:30:00');
        $answer = [200, ecbXml('2026-12-21', '1.0801')];
        swapHttp($answer);
        ecbConfig();
        $driver = app(ExchangeRatesManager::class)->driver('swap');
        $at = CarbonImmutable::parse('2026-12-20', 'UTC');

        expect($driver->rate('EUR', 'USD', $at))->toBeNull()
            ->and($driver->rate('EUR', 'USD', CarbonImmutable::parse('2026-12-21', 'UTC'))->rate)->toBe('1.0801');

        foreach ([
            [[503, ''], 'answered HTTP 503'],
            [[503, ecbXml('2026-12-20', '1.0791')], 'answered HTTP 503'],
            [[200, ''], 'answered with an empty body'],
            [[200, "  \n"], 'answered with an empty body'],
            [[200, '<Cube><Cube time="2026-12-20"'], 'Unable to parse XML'],
        ] as [$reply, $message]) {
            $answer = $reply;
            expect(fn () => $driver->rate('EUR', 'USD', $at))->toThrow(ExchangeRateFeedFailed::class, $message);
            expect(fn () => $driver->rate('EUR', 'USD'))->toThrow(ExchangeRateFeedFailed::class, $message);
        }
    });

    it('falls back past a provider\'s HTTP error to the next provider', function () {
        $answer = [503, ''];
        swapHttp($answer);
        ecbConfig(['providers' => ['european_central_bank' => [], 'array' => [['EUR/USD' => 1.0832]]]]);

        expect(app(ExchangeRatesManager::class)->driver('swap')->rate('EUR', 'USD')->source)->toBe('swap:array');
    });

    it('keeps a provider key out of its failure message', function () {
        $answer = [new RuntimeException('cURL error 7: Failed to connect to openexchangerates.org for https://openexchangerates.org/api/latest.json?app_id=SECRET123&base=EUR')];
        $seen = [];
        swapHttp($answer, $seen);
        ecbConfig(['providers' => ['open_exchange_rates' => ['app_id' => 'SECRET123']]]);
        config()->set('commerce.exchange.driver', 'swap');

        try {
            app(ExchangeRatesManager::class)->driver('swap')->rate('USD', 'EUR');
            $this->fail('no throw');
        } catch (ExchangeRateFeedFailed $e) {
            expect($e->getMessage())->not->toContain('SECRET123')
                ->and($e->getMessage())->toContain('USD/EUR')
                ->and($e->getMessage())->toContain('openexchangerates.org/api/latest.json could not be reached')
                ->and($e->getPrevious())->toBeNull();
        }

        expect($seen[0])->toContain('app_id=SECRET123');

        $this->artisan('commerce:exchange-rates:record', ['pairs' => ['USD/EUR']])
            ->doesntExpectOutputToContain('SECRET123')
            ->expectsOutputToContain('USD/EUR: The swap feed failed to fetch USD/EUR')
            ->assertFailed();

        expect(ExchangeRateFeedFailed::redact('GET https://u:p@x.test/a?app_id=1 and access_key=2&x=3'))
            ->toBe('GET https://x.test/a and access_key=[redacted]&x=3');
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

    it('expires a cached latest rate, by default after an hour, so a later snapshot sees a new rate', function () {
        config()->set('cache.stores.swap-test', ['driver' => 'array']);
        $answer = [200, ecbXml('2027-01-05', '1.0832')];
        swapHttp($answer);
        ecbConfig(['cache' => 'swap-test']);
        config()->set('commerce.exchange.driver', 'swap');
        $this->travelTo(CarbonImmutable::parse('2027-01-05 09:00', 'UTC'));

        $this->artisan('commerce:exchange-rates:record', ['pairs' => ['EUR/USD']])->assertSuccessful();
        $answer = [200, ecbXml('2027-01-05', '1.0901')];
        $this->travel(30)->minutes();
        $this->artisan('commerce:exchange-rates:record', ['pairs' => ['EUR/USD']])->assertSuccessful();
        $this->travel(31)->minutes();
        $this->artisan('commerce:exchange-rates:record', ['pairs' => ['EUR/USD']])->assertSuccessful();

        expect(DB::table('commerce_exchange_rates')->orderBy('as_of')->pluck('rate')->map(fn ($r) => (string) (float) $r)->all())
            ->toBe(['1.0832', '1.0832', '1.0901'])
            ->and(SwapExchangeRates::DEFAULT_CACHE_TTL)->toBe(3600);
    });

    it('refuses a cache_ttl that would keep a rate for good', function (array $extra) {
        config()->set('cache.stores.swap-test', ['driver' => 'array']);
        config()->set('commerce.exchange.swap', ['providers' => ['array' => [[]]], 'cache' => 'swap-test', ...$extra]);

        expect(fn () => app(ExchangeRatesManager::class)->driver('swap'))
            ->toThrow(ExchangeRateFeedFailed::class, 'caches only for a finite time');
    })->with([
        'null default' => [['options' => ['cache_ttl' => null]]],
        'zero default' => [['options' => ['cache_ttl' => 0]]],
        'null per query' => [['query' => ['cache_ttl' => null]]],
    ]);

    it('sends the query options with each query, so cache false skips a configured store', function () {
        config()->set('cache.stores.swap-test', ['driver' => 'array']);
        config()->set('commerce.exchange.swap', [
            'providers' => ['array' => [['EUR/USD' => 1.0832], ['2026-12-20' => ['EUR/USD' => 1.0791]]]],
            'query' => ['cache' => false],
            'cache' => 'swap-test',
        ]);
        $store = cache()->store('swap-test')->getStore();
        $driver = app(ExchangeRatesManager::class)->driver('swap');

        $driver->rate('EUR', 'USD');
        $driver->rate('EUR', 'USD', CarbonImmutable::parse('2026-12-20', 'UTC'));

        expect(count((fn () => $this->storage)->call($store)))->toBe(0);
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
        $asked = [];
        app(ExchangeRatesManager::class)->extend('slow', static function () use (&$asked) {
            return new class($asked) implements Rushing\Commerce\Contracts\ExchangeRateSource
            {
                public function __construct(private array &$asked) {}

                public function rate(string $from, string $to, ?CarbonImmutable $at = null): ?Rushing\Commerce\Exchange\Data\ExchangeRate
                {
                    $this->asked[] = $at?->toIso8601ZuluString('microsecond');
                    CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(5));

                    return new Rushing\Commerce\Exchange\Data\ExchangeRate($from, $to, '1.1', CarbonImmutable::now(), 'slow');
                }
            };
        });

        $this->artisan('commerce:exchange-rates:record', ['pairs' => ['EUR/USD', 'GBP/USD', 'JPY/USD'], '--driver' => 'slow'])->assertSuccessful();

        expect(DB::table('commerce_exchange_rates')->pluck('as_of')->unique()->all())->toBe(['2027-01-05 09:30:00.000000'])
            ->and($asked)->toBe(array_fill(0, 3, '2027-01-05T09:30:00.000000Z'));
    });

    it('does not copy a table row added during the run under the run\'s earlier instant', function () {
        CarbonImmutable::setTestNow('2027-01-05 09:30:00');
        $recorder = app(Rushing\Commerce\Exchange\ExchangeRateRecorder::class);
        $recorder->record(new Rushing\Commerce\Exchange\Data\ExchangeRate('GBP', 'USD', '1.25', CarbonImmutable::parse('2027-01-04 09:00', 'UTC'), 'feed'));
        $recorder->record(new Rushing\Commerce\Exchange\Data\ExchangeRate('EUR', 'USD', '1.08', CarbonImmutable::parse('2027-01-04 09:00', 'UTC'), 'feed'));
        // After the first pair, a newer GBP/USD row lands and the clock moves on.
        app(ExchangeRatesManager::class)->extend('midrun', static fn ($app) => new class($app->make(ExchangeRatesManager::class)->driver('table'), $recorder) implements Rushing\Commerce\Contracts\ExchangeRateSource
        {
            private int $calls = 0;

            public function __construct(private $table, private $recorder) {}

            public function rate(string $from, string $to, ?CarbonImmutable $at = null): ?Rushing\Commerce\Exchange\Data\ExchangeRate
            {
                if ($this->calls++ === 1) {
                    CarbonImmutable::setTestNow('2027-01-05 09:30:05');
                    $this->recorder->record(new Rushing\Commerce\Exchange\Data\ExchangeRate('GBP', 'USD', '1.30', CarbonImmutable::now('UTC'), 'feed'));
                }

                return $this->table->rate($from, $to, $at);
            }
        });

        $this->artisan('commerce:exchange-rates:record', ['pairs' => ['EUR/USD', 'GBP/USD'], '--driver' => 'midrun'])->assertSuccessful();

        expect((string) (float) DB::table('commerce_exchange_rates')->where('base', 'GBP')->where('as_of', '2027-01-05 09:30:00.000000')->value('rate'))->toBe('1.25');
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
            ->expectsOutputToContain('EUR/USD: The swap feed failed to fetch EUR/USD: ')
            ->assertFailed();

        expect(DB::table('commerce_exchange_rates')->count())->toBe(0);
    });

    it('names every pair as failed when the source cannot be built', function () {
        config()->set('commerce.exchange.swap', ['providers' => []]);

        $this->artisan('commerce:exchange-rates:record', ['pairs' => ['EUR/USD', 'GBP/USD'], '--driver' => 'swap'])
            ->expectsOutputToContain('EUR/USD: the source could not be built: The `swap` exchange-rate driver names no provider')
            ->expectsOutputToContain('GBP/USD: the source could not be built')
            ->expectsOutputToContain('2 of 2 pairs were not recorded.')
            ->assertFailed();

        expect(DB::table('commerce_exchange_rates')->count())->toBe(0);
    });

    it('refuses a rate the source gives for another pair', function () {
        app(ExchangeRatesManager::class)->extend('inverted', static fn () => new class implements Rushing\Commerce\Contracts\ExchangeRateSource
        {
            public function rate(string $from, string $to, ?CarbonImmutable $at = null): ?Rushing\Commerce\Exchange\Data\ExchangeRate
            {
                return new Rushing\Commerce\Exchange\Data\ExchangeRate($to, $from, '0.92', CarbonImmutable::now(), 'inverted');
            }
        });

        $this->artisan('commerce:exchange-rates:record', ['pairs' => ['EUR/USD'], '--driver' => 'inverted'])
            ->expectsOutputToContain('EUR/USD: the source answered for USD/EUR; nothing recorded.')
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
