<?php

namespace App\Enums;

enum CategoryKind: string
{
    case Income = 'income';
    case Expense = 'expense';

    public function getLabel(): string
    {
        return ucfirst($this->value);
    }
}
