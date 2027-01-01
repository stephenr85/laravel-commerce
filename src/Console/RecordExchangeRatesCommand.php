<?php

namespace Rushing\Commerce\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Rushing\Commerce\Contracts\ExchangeRateSource;
use Rushing\Commerce\Exchange\Data\ExchangeRate;
use Rushing\Commerce\Exchange\ExchangeRateRecorder;
use Rushing\Commerce\Exchange\ExchangeRatesManager;
use Throwable;

/**
 * Snapshots exchange rates into the `exchange_rates` table, which the `table` driver reads: each pair
 * is fetched through the configured source (or `--driver`) and written with ExchangeRateRecorder, all
 * as of one instant, the start of the run, with the source that gave it. A host schedules it; the
 * package schedules nothing.
 *
 * Every pair is tried. A pair the source has no rate for, or that fails or is refused, is reported
 * and writes nothing; the others are still written, and the command then exits with failure. Pairs
 * are checked before any is fetched, so a mistyped pair writes nothing at all.
 */
class RecordExchangeRatesCommand extends Command
{
    protected $signature = 'commerce:exchange-rates:record
        {pairs* : Currency pairs to record, as EUR/USD}
        {--driver= : The exchange-rate driver to fetch through (defaults to commerce.exchange.driver)}';

    protected $description = 'Fetch exchange rates and record them into the exchange_rates table, as of one instant.';

    public function handle(ExchangeRateRecorder $recorder): int
    {
        $pairs = [];

        foreach ((array) $this->argument('pairs') as $pair) {
            if (! preg_match('/\A([A-Za-z]{3})\/([A-Za-z]{3})\z/', $pair, $m)) {
                $this->error("'{$pair}' is not a currency pair such as EUR/USD; nothing was recorded.");

                return self::INVALID;
            }

            $pairs[] = [strtoupper($m[1]), strtoupper($m[2])];
        }

        $source = $this->option('driver')
            ? $this->laravel->make(ExchangeRatesManager::class)->driver((string) $this->option('driver'))
            : $this->laravel->make(ExchangeRateSource::class);

        $asOf = CarbonImmutable::now('UTC');
        $failed = 0;

        foreach ($pairs as [$from, $to]) {
            try {
                $rate = $source->rate($from, $to);

                if ($rate === null) {
                    $failed++;
                    $this->error("{$from}/{$to}: the source has no rate; nothing recorded.");

                    continue;
                }

                $recorder->record(new ExchangeRate($from, $to, $rate->rate, $asOf, $rate->source));
                $this->line("{$from}/{$to}: {$rate->rate} from {$rate->source}, as of {$asOf->toIso8601ZuluString('microsecond')}.");
            } catch (Throwable $e) {
                $failed++;
                $this->error("{$from}/{$to}: {$e->getMessage()}; nothing recorded.");
            }
        }

        if ($failed > 0) {
            $this->error("{$failed} of ".count($pairs).' pairs were not recorded.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
