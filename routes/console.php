<?php

use App\Enums\ConnectionStatus;
use App\Jobs\SyncBankConnection;
use App\Models\BankConnection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// Bank feeds: every connection that isn't waiting for Jacob to sign in
// again. Every four hours keeps well inside SimpleFIN's limit of about 24
// requests a day. Needs the scheduler running (DEPLOY.md).
Artisan::command('bank:sync', function () {
    $connections = BankConnection::query()->where('status', '!=', ConnectionStatus::Expired)->pluck('id');
    foreach ($connections as $id) {
        SyncBankConnection::dispatch($id);
    }
    $this->info("Queued {$connections->count()} bank syncs.");
})->purpose('Queue a sync of every bank connection');

Schedule::command('bank:sync')->everyFourHours();
