<?php

namespace Torqie\LaravelPasswordless\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;
use Torqie\LaravelPasswordless\Contracts\AuthenticatesViaLoginCode;
use Torqie\LaravelPasswordless\Contracts\GeneratesLoginCode;
use Torqie\LaravelPasswordless\Contracts\ResolvesUserForSend;
use Torqie\LaravelPasswordless\Events\LoginCodeSent;
use Torqie\LaravelPasswordless\Notifications\LoginCodeNotification;

class LoginCodeController extends Controller
{
    /**
     * GET /auth/code
     * Show the code request form.
     */
    public function request(): View|InertiaResponse|RedirectResponse
    {
        if (Auth::guard((string) config('passwordless.guard', 'web'))->check()) {
            return redirect()->to((string) config('passwordless.redirects.after_login', '/dashboard'));
        }
        if (config('passwordless.inertia')) {
            /** @var string $component */
            $component = config('passwordless.components.login_code_request', 'Auth/LoginCodeRequest');

            return Inertia::render($component);
        }
        $view = config('passwordless.views.login_code_request') ?? 'laravel-passwordless::login-code.request';

        return view($view);
    }

    /**
     * POST /auth/code
     * Send the one-time code to the provided email address.
     */
    public function send(Request $request, GeneratesLoginCode $action, ResolvesUserForSend $resolver): Response
    {
        $request->validate([
            'email' => ['required', 'email'],
        ]);
        $user = $resolver->handle((string) $request->input('email'), (string) $request->ip());
        // Always proceed to the verify screen to prevent user enumeration
        if ($user !== null) {
            $code = $action->generate($user);
            // @phpstan-ignore method.notFound ($user is expected to use the Notifiable trait)
            $user->notify(new LoginCodeNotification($code));
            event(new LoginCodeSent($user));
        }
        if (config('passwordless.api_only')) {
            return response()->noContent(202, ['Cache-Control' => 'no-store']);
        }

        // Store the email in session so the verify form knows whose code to check
        $request->session()->put('passwordless.pending_email', $request->input('email'));

        return redirect()->route('passwordless.login-code.verify');
    }

    /**
     * GET /auth/code/verify
     * Show the code entry form.
     */
    public function verify(Request $request): View|InertiaResponse|RedirectResponse
    {
        if (Auth::guard((string) config('passwordless.guard', 'web'))->check()) {
            return redirect()->to((string) config('passwordless.redirects.after_login', '/dashboard'));
        }
        $email = $request->session()->get('passwordless.pending_email');
        if ($email === null) {
            return redirect()->route('passwordless.login-code.request')
                ->withErrors(['email' => 'Please request a new code.']);
        }
        if (config('passwordless.inertia')) {
            /** @var string $component */
            $component = config('passwordless.components.login_code_verify', 'Auth/LoginCodeVerify');

            return Inertia::render($component, ['email' => $email]);
        }
        $view = config('passwordless.views.login_code_verify') ?? 'laravel-passwordless::login-code.verify';

        return view($view, ['email' => $email]);
    }

    /**
     * POST /auth/code/verify
     * Verify the submitted code and authenticate the user.
     */
    public function authenticate(Request $request, AuthenticatesViaLoginCode $action): Response
    {
        $rules = ['code' => ['required', 'string']];
        if (config('passwordless.api_only')) {
            $validated = $request->validate($rules + ['email' => ['required', 'email']]);
            $action->authenticate((string) $validated['email'], (string) $validated['code']);

            return response()->noContent(headers: ['Cache-Control' => 'no-store']);
        }

        $request->validate($rules);
        $email = $request->session()->get('passwordless.pending_email');
        if ($email === null) {
            return redirect()->route('passwordless.login-code.request')
                ->withErrors(['email' => 'Session expired. Please request a new code.']);
        }
        $response = $action->authenticate($email, (string) $request->input('code'));
        // Clear the pending email from session on success
        $request->session()->forget('passwordless.pending_email');

        return $response;
    }
}
