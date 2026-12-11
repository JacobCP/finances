<?php

namespace App\Enums;

/** Who said what an account held: the bank's feed, or Jacob from a statement. */
enum BalanceSource: string
{
    case Bank = 'bank';
    case Statement = 'statement';

    public function getLabel(): string
    {
        return ucfirst($this->value);
    }
}
