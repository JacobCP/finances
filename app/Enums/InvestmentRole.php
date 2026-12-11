<?php

namespace App\Enums;

/**
 * What a transaction linked to an investment is to it. Capital in and
 * Capital returned move the investment's value (its envelope's Assets) as
 * well as Cash; Income and Expense are its cash flow and move Cash only.
 */
enum InvestmentRole: string
{
    case CapitalIn = 'capital_in';
    case CapitalReturned = 'capital_returned';
    case Income = 'income';
    case Expense = 'expense';

    public function getLabel(): string
    {
        return ucfirst(str_replace('_', ' ', $this->value));
    }

    /** Whether it moves the investment's value as well as Cash. */
    public function isCapital(): bool
    {
        return $this === self::CapitalIn || $this === self::CapitalReturned;
    }

    /** +1 when money comes back to Jacob, -1 when it goes out. */
    public function sign(): int
    {
        return match ($this) {
            self::CapitalReturned, self::Income => 1,
            self::CapitalIn, self::Expense => -1,
        };
    }
}
