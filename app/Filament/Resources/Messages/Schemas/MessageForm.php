<?php

namespace App\Filament\Resources\Messages\Schemas;

use App\Enums\MessageStatus;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class MessageForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('user_id')
                    ->relationship('user', 'name')
                    ->required(),
                TextInput::make('recipient')
                    ->required(),
                Textarea::make('body')
                    ->required()
                    ->columnSpanFull(),
                // Everything below is written by App\Jobs\SendMessage, so the
                // panel shows it and does not touch it. An editable status here
                // is a second way to move a message through its states — one
                // that skips the job, the carrier call and the failure email,
                // and leaves a row saying SENT that nobody ever sent.
                //
                // This is not a Filament quirk, it is what --generate produces
                // for any enum-backed column, so the same hole is one command
                // away in every resource you generate. The panel reads state;
                // the app writes it.
                Select::make('status')
                    ->options(MessageStatus::class)
                    ->disabled(),
                Textarea::make('failure_reason')
                    ->disabled()
                    ->columnSpanFull(),
                DateTimePicker::make('sent_at')
                    ->disabled(),
            ]);
    }
}
