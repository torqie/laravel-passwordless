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
use Torqie\LaravelPasswordless\Contracts\AuthenticatesViaMagicLink;
use Torqie\LaravelPasswordless\Contracts\GeneratesMagicLink;
use Torqie\LaravelPasswordless\Contracts\ResolvesUserForSend;
use Torqie\LaravelPasswordless\Events\MagicLinkSent;
use Torqie\LaravelPasswordless\Notifications\MagicLinkNotification;

class MagicLinkController extends Controller
{
    /**
     * GET /auth/magic-link
     */
    public function request(): View|InertiaResponse|RedirectResponse
    {
        if (Auth::guard((string) config('passwordless.guard', 'web'))->check()) {
            return redirect()->to((string) config('passwordless.redirects.after_login', '/dashboard'));
        }
        if (config('passwordless.inertia')) {
            /** @var string $component */
            $component = config('passwordless.components.magic_link_request', 'Auth/MagicLinkRequest');

            return Inertia::render($component);
        }
        $view = config('passwordless.views.magic_link_request') ?? 'laravel-passwordless::magic-link.request';

        return view($view);
    }

    /**
     * POST /auth/magic-link
     */
    public function send(Request $request, GeneratesMagicLink $action, ResolvesUserForSend $resolver): View|InertiaResponse|Response
    {
        $request->validate(['email' => ['required', 'email']]);
        $user = $resolver->handle((string) $request->input('email'), (string) $request->ip());
        // Always show the "sent" view to avoid user enumeration
        if ($user !== null) {
            $url = $action->generate($user);
            // @phpstan-ignore method.notFound ($user is expected to use the Notifiable trait)
            $user->notify(new MagicLinkNotification($url));
            event(new MagicLinkSent($user, $url));
        }
        if (config('passwordless.api_only')) {
            return response()->noContent(202, ['Cache-Control' => 'no-store']);
        }

        if (config('passwordless.inertia')) {
            /** @var string $component */
            $component = config('passwordless.components.magic_link_sent', 'Auth/MagicLinkSent');

            return Inertia::render($component);
        }
        $view = config('passwordless.views.magic_link_sent') ?? 'laravel-passwordless::magic-link.sent';

        return view($view);
    }

    /**
     * GET /auth/magic-link/{token}
     * Signature validation is handled by the `passwordless.signed` middleware.
     */
    public function authenticate(
        Request $request,
        string $token,
        AuthenticatesViaMagicLink $action
    ): Response {
        if (config('passwordless.api_only')) {
            $request->validate(['email' => ['required', 'email']]);
            $action->authenticate($token);

            return response()->noContent(headers: ['Cache-Control' => 'no-store']);
        }

        return $action->authenticate($token);
    }
}
