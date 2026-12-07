<?php

use App\Enums\MessageStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Livewire\Volt\Volt;

Route::get('/', function () {
    return view('welcome');
})->name('home');

// Two small reads, kept here rather than in a controller because that is all
// the dashboard is. Give it a third and it has earned a controller.
Route::get('dashboard', function (Request $request) {
    return view('dashboard', [
        'statuses' => MessageStatus::cases(),
        'counts' => $request->user()->messages()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status'),
        'recent' => $request->user()->messages()->latest()->limit(5)->get(),
    ]);
})->middleware(['auth', 'verified'])->name('dashboard');

Route::middleware(['auth'])->group(function () {
    Volt::route('messages', 'messages.index')->name('messages');

    Route::redirect('settings', 'settings/profile');

    Volt::route('settings/profile', 'settings.profile')->name('settings.profile');
    Volt::route('settings/password', 'settings.password')->name('settings.password');
    Volt::route('settings/appearance', 'settings.appearance')->name('settings.appearance');
});

require __DIR__.'/auth.php';
