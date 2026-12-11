<?php

namespace App\Enums;

/**
 * What an entry is.
 *
 * An opening balance sets a starting amount. It is never income: it never
 * triggers ma'aser and never counts toward a return.
 *
 * A combined line holds the envelope side for several bank transactions,
 * its originals, which keep their own account side and point at it.
 *
 * A move and an exchange touch envelopes only, never an account: a move is
 * two envelope postings in one currency, an exchange four in two. Neither
 * changes a real balance, and neither is ever income.
 *
 * A revaluation is an investment's dated value, entered by hand. Its one
 * posting is the change in the envelope's Assets since the value before,
 * worked out again whenever anything about the investment changes
 * (Ledger::restate). With an income category it is virtual income or
 * loss, and counts toward ma'aser like any other income.
 */
enum EntryKind: string
{
    case Transaction = 'transaction';
    case Opening = 'opening';
    case Combined = 'combined';
    case Transfer = 'transfer';
    case Correction = 'correction';
    case Move = 'move';
    case Exchange = 'exchange';
    case Revaluation = 'revaluation';

    public function getLabel(): string
    {
        return match ($this) {
            self::Transaction => 'Transaction',
            self::Opening => 'Opening balance',
            self::Combined => 'Combined line',
            self::Transfer => 'Transfer',
            self::Correction => 'Correction',
            self::Move => 'Envelope move',
            self::Exchange => 'Currency exchange',
            self::Revaluation => 'Valuation',
        };
    }

    /** Whether bank transactions point at this entry through combined_id. */
    public function holdsOriginals(): bool
    {
        return $this === self::Combined || $this === self::Transfer;
    }

    /** Whether this entry has its own account side and waits to be placed. */
    public function isPlacedLikeATransaction(): bool
    {
        return $this === self::Transaction || $this === self::Correction;
    }

    /** Whether this entry moves money between envelopes and touches no account. */
    public function isBetweenEnvelopes(): bool
    {
        return $this === self::Move || $this === self::Exchange;
    }
}
