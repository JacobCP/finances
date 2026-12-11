<?php

use Illuminate\Auth\Events\Lockout;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use App\Models\User;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('components.layouts.auth')] class extends Component {
    public string $email = '';

    public string $password = '';

    public bool $remember = false;

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'email.required' => 'Enter the email address you signed up with.',
            'email.email' => 'Enter a whole email address, such as name@example.com.',
            'password.required' => 'Enter your password.',
        ];
    }

    public function with(): array
    {
        return ['registrationOpen' => User::registrationOpen()];
    }

    /**
     * Handle an incoming authentication request.
     */
    public function login(): void
    {
        $this->validate();

        $this->ensureIsNotRateLimited();

        if (! Auth::attempt(['email' => $this->email, 'password' => $this->password], $this->remember)) {
            RateLimiter::hit($this->throttleKey());

            throw ValidationException::withMessages([
                'email' => 'That email and password don\'t match. Check both and try again.',
            ]);
        }

        RateLimiter::clear($this->throttleKey());
        Session::regenerate();

        $this->redirectIntended(default: route('dashboard', absolute: false), navigate: true);
    }

    /**
     * Ensure the authentication request is not rate limited.
     */
    protected function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        event(new Lockout(request()));

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'email' => __('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /**
     * Get the authentication rate limiting throttle key.
     */
    protected function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->email).'|'.request()->ip());
    }
}; ?>

<div class="flex flex-col gap-6">
    <x-auth-header title="Sign in" />

    <x-auth-session-status :status="session('status')" />

    <form wire:submit="login" class="flex flex-col gap-5">
        <flux:input wire:model="email" label="Email address" type="email" name="email" required autofocus autocomplete="email" />

        <div class="relative">
            <flux:input
                wire:model="password"
                label="Password"
                type="password"
                name="password"
                required
                autocomplete="current-password"
            />

            @if (Route::has('password.request'))
                <x-text-link class="absolute right-0 top-0" href="{{ route('password.request') }}">Forgot it?</x-text-link>
            @endif
        </div>

        <flux:checkbox wire:model="remember" label="Keep me signed in" />

        <flux:button variant="primary" type="submit" class="w-full">Sign in</flux:button>
    </form>

    @if ($registrationOpen)
        <p class="text-sm text-slate">
            First time here? <x-text-link href="{{ route('register') }}">Set up your account</x-text-link>
        </p>
    @endif
</div>
