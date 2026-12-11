<?php

namespace App\Support\Import;

use Carbon\CarbonImmutable;

/** One line of a bank file, read but not yet written. Amount in cents, negative for money out. */
final class StatementLine
{
    public function __construct(
        public readonly CarbonImmutable $date,
        public readonly int $amount,
        public readonly ?string $payee,
        public readonly ?string $bankId = null,
    ) {}
}
