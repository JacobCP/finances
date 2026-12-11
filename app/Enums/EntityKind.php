<?php

namespace App\Enums;

/** Who owns an account: Jacob, one of his businesses, or the charity. */
enum EntityKind: string
{
    case Personal = 'personal';
    case Business = 'business';
    case Charity = 'charity';

    public function getLabel(): string
    {
        return ucfirst($this->value);
    }
}
