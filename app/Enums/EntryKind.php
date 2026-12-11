<?php

namespace App\Enums;

/**
 * What an entry is. Later parts add move, exchange and correction.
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

    public function getLabel(): string
    {
        return match ($this) {
            self::Transaction => 'Transaction',
            self::Opening => 'Opening balance',
            self::Combined => 'Combined line',
        };
    }
}
