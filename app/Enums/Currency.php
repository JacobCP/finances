<?php

namespace App\Enums;

/**
 * The two currencies money is kept in. Envelopes hold each apart; combined
 * totals are a view only, at the day's rate, never stored.
 */
enum Currency: string
{
    case CAD = 'CAD';
    case USD = 'USD';

    /** "Canadian dollars", as the balance cards head them. */
    public function getLabel(): string
    {
        return match ($this) {
            self::CAD => 'Canadian dollars',
            self::USD => 'US dollars',
        };
    }
}
