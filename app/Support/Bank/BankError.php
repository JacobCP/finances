<?php

namespace App\Support\Bank;

use RuntimeException;

/**
 * A bank feed refused or failed. The message is written for Jacob and says
 * what to do next; `loginRequired` means the bank wants him to sign in again,
 * so syncing waits until he does rather than knocking every few hours.
 */
final class BankError extends RuntimeException
{
    public function __construct(string $message, public readonly bool $loginRequired = false, public readonly ?string $code_ = null)
    {
        parent::__construct($message);
    }
}
