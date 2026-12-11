<?php

namespace App\Jobs;

use App\Support\Rates;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Fetch the day's CAD/USD rate off the request (AGENTS.md: anything with a
 * network in the way goes on a queue). Nothing is left mid-flight: a rate
 * is written whole or not at all, and a failure only logs.
 */
class FetchExchangeRates implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function handle(): void
    {
        Rates::fetch();
    }
}
