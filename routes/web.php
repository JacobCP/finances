<?php

use App\Models\Attachment;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;

Route::redirect('/', '/dashboard')->name('home');

Volt::route('dashboard', 'dashboard')->middleware(['auth'])->name('dashboard');

Route::middleware(['auth'])->group(function () {
    Volt::route('accounts', 'accounts.index')->name('accounts');
    Volt::route('accounts/{account}', 'accounts.show')->name('accounts.show');

    Volt::route('envelopes', 'envelopes.index')->name('envelopes');
    Volt::route('envelopes/{envelope}', 'envelopes.show')->name('envelopes.show');

    Volt::route('transactions', 'transactions.index')->name('transactions');
    Volt::route('transactions/new', 'transactions.edit')->name('transactions.create');
    Volt::route('transactions/{entry}', 'transactions.edit')->name('transactions.show');

    Volt::route('combined/{entry}', 'transactions.combined')->name('combined.show');

    Volt::route('transfers/{entry}', 'transfers.show')->name('transfers.show');

    Volt::route('moves/new', 'moves.edit')->name('moves.create');
    Volt::route('moves/{entry}', 'moves.edit')->name('moves.show');

    Volt::route('exchanges/new', 'exchanges.edit')->name('exchanges.create');
    Volt::route('exchanges/{entry}', 'exchanges.edit')->name('exchanges.show');

    Volt::route('investments', 'investments.index')->name('investments');
    Volt::route('investments/{investment}', 'investments.show')->name('investments.show');

    Volt::route('loans', 'loans.index')->name('loans');
    Volt::route('loans/{loan}', 'loans.show')->name('loans.show');

    Volt::route('maaser', 'maaser.index')->name('maaser');
    Volt::route('maaser/{entry}', 'maaser.show')->name('maaser.show');

    Volt::route('review', 'review.index')->name('review');
    Volt::route('rules', 'rules.index')->name('rules');
    Volt::route('imports/new', 'imports.create')->name('imports.create');
    Volt::route('connections', 'connections.index')->name('connections');

    Volt::route('categories', 'categories.index')->name('categories');

    Volt::route('reports', 'reports.index')->name('reports');
    Volt::route('todos', 'todos.index')->name('todos');

    // A linked file, only ever through here: the disk is private.
    Route::get('files/{attachment}', function (Attachment $attachment) {
        return Storage::disk($attachment->disk)->download($attachment->path, $attachment->name);
    })->name('attachments.show');

    Route::redirect('settings', 'settings/profile');

    Volt::route('settings/profile', 'settings.profile')->name('settings.profile');
    Volt::route('settings/password', 'settings.password')->name('settings.password');
    Volt::route('settings/appearance', 'settings.appearance')->name('settings.appearance');
});

require __DIR__.'/auth.php';
