<?php

namespace App\Enums;

/**
 * Whether a Plaid connection may read its investment accounts' transactions,
 * which are a product apart from the bank and card ones. Unsupported: the
 * bank does not give them to Plaid. Needed: Jacob has to allow it once, in
 * Plaid's window. Allowed: the sync reads them.
 */
enum InvestmentAccess: string
{
    case Unsupported = 'unsupported';
    case Needed = 'needed';
    case Allowed = 'allowed';
}
