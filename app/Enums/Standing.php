<?php

namespace App\Enums;

/**
 * Whether an account's or envelope's starting balance is settled. Starting
 * balances are added piece by piece and backdated, so each one says which
 * it is until Jacob has checked it.
 */
enum Standing: string
{
    case Confirmed = 'confirmed';
    case Provisional = 'provisional';

    public function getLabel(): string
    {
        return ucfirst($this->value);
    }
}
