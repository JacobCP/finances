<?php

namespace App\Enums;

/**
 * How a bank connection's last sync went. Connected: it worked. Expired: the
 * bank wants Jacob to sign in again, and syncing waits until he does.
 * Failing: something else went wrong; the next sync tries again.
 */
enum ConnectionStatus: string
{
    case Connected = 'connected';
    case Expired = 'expired';
    case Failing = 'failing';

    public function getLabel(): string
    {
        return ucfirst($this->value);
    }
}
