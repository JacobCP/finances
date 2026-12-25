<?php

namespace App\Support\Bank;

use App\Enums\InvestmentAccess;
use App\Support\Import\StatementLine;

/**
 * What one sync brought back from a bank, before anything is written.
 *
 * `accounts` is the bank's list of accounts, each with the balance it
 * reports in cents, signed the way the books sign it: a card that owes is
 * negative. `added` and `modified` are lines by the bank's account id;
 * `removed` is the bank's transaction ids that no longer exist, by account. `cursor` is
 * where the next sync starts (Plaid only). `investments` is whether the
 * bank's investment transactions may be read (Plaid only).
 */
final class FeedResult
{
    /**
     * @param  list<array{id: string, name: string, mask: string|null, currency: string|null, type: string|null, balance: int|null}>  $accounts
     * @param  array<string, list<StatementLine>>  $added
     * @param  array<string, list<StatementLine>>  $modified
     * @param  array<string, list<string>>  $removed
     */
    public function __construct(
        public readonly array $accounts,
        public readonly array $added = [],
        public readonly array $modified = [],
        public readonly array $removed = [],
        public readonly ?string $cursor = null,
        public readonly ?InvestmentAccess $investments = null,
    ) {}
}
