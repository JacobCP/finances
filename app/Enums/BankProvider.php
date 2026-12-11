<?php

namespace App\Enums;

/** Where a bank feed comes from: Plaid first, SimpleFIN Bridge when Plaid can't. */
enum BankProvider: string
{
    case Plaid = 'plaid';
    case SimpleFin = 'simplefin';

    public function getLabel(): string
    {
        return match ($this) {
            self::Plaid => 'Plaid',
            self::SimpleFin => 'SimpleFIN',
        };
    }
}
