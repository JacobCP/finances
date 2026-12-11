<?php

namespace App\Enums;

enum AccountKind: string
{
    case Bank = 'bank';
    case Card = 'card';
    case Cash = 'cash';
    case Brokerage = 'brokerage';

    public function getLabel(): string
    {
        return ucfirst($this->value);
    }
}
