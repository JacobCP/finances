<?php

namespace App\Providers;

use App\Services\Sms;
use Illuminate\Mail\Markdown;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One instance, so a test can swap it with $this->swap(Sms::class, ...).
        $this->app->singleton(Sms::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Emails carry text visitors typed: a name, a message body, a contact
        // form. Escape it as Markdown too, or "[Pay here](https://…)" becomes a
        // working link in an email sent under this app's name. Off in Laravel
        // by default; keep it when the example domain goes.
        Markdown::withSecuredEncoding();
    }
}
