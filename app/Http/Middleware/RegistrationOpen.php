<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sign-up is for the first account only (.specs/finances.md: single user).
 * Once it exists, /register sends people to sign in instead.
 */
class RegistrationOpen
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! User::registrationOpen()) {
            return redirect()->route('login')
                ->with('status', 'Finances already has its account. Sign in with it.');
        }

        return $next($request);
    }
}
