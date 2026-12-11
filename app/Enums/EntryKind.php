<?php

namespace App\Enums;

/**
 * What an entry is. Later parts add move and exchange.
 *
 * An opening balance sets a starting amount. It is never income: it never
 * triggers ma'aser and never counts toward a return.
 *
 * A combined line holds the envelope side for several bank transactions,
 * its originals, which keep their own account side and point at it.
 */
enum EntryKind: string
{
    case Transaction = 'transaction';
    case Opening = 'opening';
    case Combined = 'combined';
    case Transfer = 'transfer';
    case Correction = 'correction';

    public function getLabel(): string
    {
        return match ($this) {
            self::Transaction => 'Transaction',
            self::Opening => 'Opening balance',
            self::Combined => 'Combined line',
            self::Transfer => 'Transfer',
            self::Correction => 'Correction',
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
}
