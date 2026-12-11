<?php

namespace App\Support;

use App\Enums\BalanceSource;
use App\Models\Account;
use App\Models\BalanceCheck;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Reconciliation (.specs/finances.md): a feed-connected account is checked
 * against the balance its bank reports, every sync; a cash or import-only
 * account against a balance Jacob enters on a date. The books' balance at
 * the end of that day is compared with it; a difference is fixed with a
 * correction entry carrying a note (Ledger::correct).
 */
class Reconciliation
{
    /** The balance check that counts for an account: the bank's for a fed one, else the latest entered. */
    public static function latest(Account $account): ?BalanceCheck
    {
        return $account->balanceChecks()
            ->where('source', $account->isFed() ? BalanceSource::Bank : BalanceSource::Statement)
            ->orderByDesc('date')->orderByDesc('id')
            ->first();
    }

    /**
     * How the books stand against the latest check: what the books say on
     * that day, and what they are off by (the check less the books, which
     * is the correction that would clear it).
     *
     * @return array{check: BalanceCheck, books: int, difference: int}|null
     */
    public static function status(Account $account): ?array
    {
        $check = static::latest($account);
        if (! $check) {
            return null;
        }

        $books = Balances::account($account, Carbon::parse($check->date));

        return ['check' => $check, 'books' => $books, 'difference' => $check->amount - $books];
    }

    /**
     * Every account the books disagree with, by account id: what each is
     * off by. For the accounts list and, later, the main screen's Needs you.
     *
     * @return array<int, int>
     */
    public static function differences(): array
    {
        $off = [];
        foreach (Account::query()->whereHas('balanceChecks')->get() as $account) {
            $status = static::status($account);
            if ($status && $status['difference'] !== 0) {
                $off[$account->id] = $status['difference'];
            }
        }

        return $off;
    }

    /** Record a balance Jacob read off a statement; one per account and day. */
    public static function enter(Account $account, CarbonInterface $date, int $amount): BalanceCheck
    {
        return static::record($account, $date, BalanceSource::Statement, $amount);
    }

    /**
     * Keep one balance per account, day and source: a later one that day
     * replaces it. Matched with whereDate, since the date column comes back
     * with a time on some databases and an exact match would miss it.
     */
    public static function record(Account $account, CarbonInterface $date, BalanceSource $source, int $amount): BalanceCheck
    {
        $check = $account->balanceChecks()->where('source', $source)->whereDate('date', $date->toDateString())->first()
            ?? new BalanceCheck(['account_id' => $account->id, 'date' => $date->toDateString(), 'source' => $source]);
        $check->amount = $amount;
        $check->save();

        return $check;
    }
}
