<?php

namespace App\Enums;

/**
 * The three things an envelope holds, each kept apart per currency. Only
 * Cash has to match the real accounts. Assets and Loans arrive with
 * investments and loans.
 */
enum Bucket: string
{
    case Cash = 'cash';
    case Assets = 'assets';
    case Loans = 'loans';

    public function getLabel(): string
    {
        return ucfirst($this->value);
    }
}
