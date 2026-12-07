<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * The state vocabulary, shared by the database and the UI.
 * The value stored is the word shown — `queued` renders as Queued — so there is
 * never a translation table between what is stored and what is read.
 */
enum MessageStatus: string implements HasColor, HasLabel
{
    case Queued = 'queued';
    case Scheduled = 'scheduled';
    case Sent = 'sent';
    case Failed = 'failed';

    /** Filament reads these two so the admin badge matches the app. */
    public function getLabel(): string
    {
        return ucfirst($this->value);
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Queued => 'warning',
            self::Scheduled => 'primary',
            self::Sent => 'success',
            self::Failed => 'danger',
        };
    }

    /** A text colour from tokens.css. The word is shown too: colour is never the only signal. */
    public function tone(): string
    {
        return match ($this) {
            self::Queued => 'text-flag',
            self::Scheduled => 'text-signal',
            self::Sent => 'text-ok',
            self::Failed => 'text-alert',
        };
    }
}
