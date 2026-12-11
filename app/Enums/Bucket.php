<?php

namespace App\Enums;

/**
 * The three things an envelope holds, each kept apart per currency. Only
 * Cash has to match the real accounts. Assets are the envelope's
 * investments' value; Loans what its loans still owe, positive for money
 * lent and negative for money owed.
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
