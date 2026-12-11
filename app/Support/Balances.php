<?php

namespace App\Support;

use App\Enums\Bucket;
use App\Enums\Currency;
use App\Models\Account;
use App\Models\Posting;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Every balance, summed from postings at the moment it is asked for. Nothing
 * here is stored (.specs/finances.md: balances are always calculated).
 */
class Balances
{
    /** One account's balance, as of the end of a day if one is given. */
    public static function account(Account $account, ?CarbonInterface $asOf = null): int
    {
        return (int) Posting::query()
            ->where('account_id', $account->id)
            ->when($asOf, fn ($query) => $query->whereHas('entry', fn ($entry) => $entry->whereDate('date', '<=', $asOf)))
            ->sum('amount');
    }

    /**
     * Every account's balance, keyed by account id.
     *
     * @return Collection<int, int>
     */
    public static function accounts(): Collection
    {
        return Posting::query()
            ->whereNotNull('account_id')
            ->selectRaw('account_id, sum(amount) as total')
            ->groupBy('account_id')
            ->pluck('total', 'account_id')
            ->map(fn ($total) => (int) $total);
    }

    /**
     * Every envelope's Cash, keyed by envelope id, then by currency code.
     *
     * @return array<int, array<string, int>>
     */
    public static function envelopeCash(): array
    {
        $cash = [];

        Posting::query()
            ->whereNotNull('envelope_id')
            ->where('bucket', Bucket::Cash)
            ->selectRaw('envelope_id, currency, sum(amount) as total')
            ->groupBy('envelope_id', 'currency')
            ->get()
            ->each(function ($row) use (&$cash) {
                $cash[$row->envelope_id][$row->currency->value] = (int) $row->total;
            });

        return $cash;
    }

    /**
     * Every envelope's Assets and Loans, keyed by envelope id, then bucket,
     * then currency code. Only those with any appear.
     *
     * @return array<int, array<string, array<string, int>>>
     */
    public static function envelopeHoldings(): array
    {
        $holdings = [];

        Posting::query()
            ->whereNotNull('envelope_id')
            ->whereIn('bucket', [Bucket::Assets, Bucket::Loans])
            ->selectRaw('envelope_id, bucket, currency, sum(amount) as total')
            ->groupBy('envelope_id', 'bucket', 'currency')
            ->get()
            ->each(function ($row) use (&$holdings) {
                if ((int) $row->total !== 0) {
                    $holdings[$row->envelope_id][$row->bucket->value][$row->currency->value] = (int) $row->total;
                }
            });

        return $holdings;
    }

    /** One envelope's Cash in one currency, as of the end of a day if given. */
    public static function envelope(int $envelopeId, Currency $currency, ?CarbonInterface $asOf = null): int
    {
        return (int) Posting::query()
            ->where('envelope_id', $envelopeId)
            ->where('bucket', Bucket::Cash)
            ->where('currency', $currency)
            ->when($asOf, fn ($query) => $query->whereHas('entry', fn ($entry) => $entry->whereDate('date', '<=', $asOf)))
            ->sum('amount');
    }

    /**
     * The balance check, per currency: all envelopes' Cash against all
     * accounts' balances. `toPlace` is what the accounts hold that no envelope
     * does; negative when the envelopes hold more than the accounts.
     *
     * @return array<string, array{currency: Currency, envelopes: int, accounts: int, toPlace: int, balanced: bool}>
     */
    public static function check(): array
    {
        $accounts = Posting::query()
            ->whereNotNull('account_id')
            ->selectRaw('currency, sum(amount) as total')
            ->groupBy('currency')
            ->pluck('total', 'currency');

        $envelopes = Posting::query()
            ->whereNotNull('envelope_id')
            ->where('bucket', Bucket::Cash)
            ->selectRaw('currency, sum(amount) as total')
            ->groupBy('currency')
            ->pluck('total', 'currency');

        $check = [];

        foreach (Currency::cases() as $currency) {
            $inAccounts = (int) ($accounts[$currency->value] ?? 0);
            $inEnvelopes = (int) ($envelopes[$currency->value] ?? 0);

            $check[$currency->value] = [
                'currency' => $currency,
                'envelopes' => $inEnvelopes,
                'accounts' => $inAccounts,
                'toPlace' => $inAccounts - $inEnvelopes,
                'balanced' => $inAccounts === $inEnvelopes,
            ];
        }

        return $check;
    }
}
