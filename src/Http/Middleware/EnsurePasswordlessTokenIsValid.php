<?php

namespace Torqie\LaravelPasswordless\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class EnsurePasswordlessTokenIsValid
{
    public function handle(Request $request, Closure $next): mixed
    {
        if (! $request->hasValidSignature()) {
            if (config('passwordless.api_only')) {
                throw ValidationException::withMessages(['token' => 'This magic link is invalid or has expired.']);
            }

            return redirect()
                ->to((string) config('passwordless.redirects.invalid_token', '/login'))
                ->withErrors(['token' => 'This magic link is invalid or has expired.']);
        }

        return $next($request);
    }
}
