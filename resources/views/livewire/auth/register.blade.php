<?php

use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\Rules;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('components.layouts.auth')] class extends Component {
    public string $name = '';
    public string $email = '';
    public string $password = '';
    public string $password_confirmation = '';

    /**
     * Finances has one account (.specs/finances.md). The route is closed by
     * the registration.open middleware once it exists, but a Livewire call
     * comes in on /livewire/update and never passes that route, so the check
     * is made again here, under a lock, so two people racing for the form
     * cannot both get an account.
     */
    public function mount(): void
    {
        if (! User::registrationOpen()) {
            $this->redirectRoute('login');
        }
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
            'password' => ['required', 'string', 'confirmed', Rules\Password::defaults()],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => 'Enter your name.',
            'email.required' => 'Enter the email address you will sign in with.',
            'email.email' => 'Enter a whole email address, such as name@example.com.',
            'email.lowercase' => 'Write the email address in lower case.',
            'email.unique' => 'That email already has an account. Sign in instead.',
            'password.required' => 'Choose a password.',
            'password.min' => 'Make the password at least :min characters.',
            'password.confirmed' => 'The two passwords differ. Type the same one twice.',
        ];
    }

    public function register(): void
    {
        $validated = $this->validate();

        try {
            $user = Cache::lock('register-the-one-account', 10)->block(5, function () use ($validated): ?User {
                if (! User::registrationOpen()) {
                    return null;
                }

                $user = new User([
                    'name' => $validated['name'],
                    'email' => $validated['email'],
                    'password' => Hash::make($validated['password']),
                ]);
                // The one account is also the one that may open /admin.
                $user->forceFill(['is_admin' => true])->save();

                return $user;
            });
        } catch (LockTimeoutException) {
            $this->addError('email', 'Someone is setting up the account right now. Wait a moment, then sign in.');

            return;
        }

        if ($user === null) {
            Session::flash('status', 'Finances already has its account. Sign in with it.');
            $this->redirectRoute('login', navigate: true);

            return;
        }

        event(new Registered($user));

        Auth::login($user);
        Session::regenerate();

        $this->redirect(route('dashboard', absolute: false), navigate: true);
    }
}; ?>

<div class="flex flex-col gap-6">
    <x-auth-header title="Set up your account" description="Finances has one account. Once it exists, sign-up closes." />

    <form wire:submit="register" class="flex flex-col gap-5">
        <flux:input wire:model="name" label="Name" type="text" name="name" required autofocus autocomplete="name" />
        <flux:input wire:model="email" label="Email address" type="email" name="email" required autocomplete="email" />
        <flux:input wire:model="password" label="Password" type="password" name="password" required autocomplete="new-password" />
        <flux:input wire:model="password_confirmation" label="Password again" type="password" name="password_confirmation" required autocomplete="new-password" />

        <flux:button type="submit" variant="primary" class="w-full">Create the account</flux:button>
    </form>

    <p class="text-sm text-slate">
        Already set up? <x-text-link href="{{ route('login') }}">Sign in</x-text-link>
    </p>
</div>
