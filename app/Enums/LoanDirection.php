<?php

namespace App\Enums;

/**
 * A loan Jacob gave (money lent, owed to him) or took (money borrowed,
 * owed by him). A loan given sits in its envelope's Loans as a positive
 * amount, read "lent"; a loan taken as a negative one, read "owed".
 */
enum LoanDirection: string
{
    case Given = 'given';
    case Taken = 'taken';

    public function getLabel(): string
    {
        return ucfirst($this->value);
    }

    /** The word before what is still owed: "lent 15,000.00 CAD". */
    public function word(): string
    {
        return $this === self::Given ? 'lent' : 'owed';
    }

    /** +1 for a loan given, whose balance is positive; -1 for one taken. */
    public function sign(): int
    {
        return $this === self::Given ? 1 : -1;
    }
}
