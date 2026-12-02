<?php

namespace Torqie\LaravelPasswordless\Support;

use Illuminate\Support\Facades\URL;

class SignedUrlBuilder
{
    /**
     * Build a temporary signed route URL.
     *
     * @param  array<string, mixed>  $parameters
     */
    public function build(string $routeName, int $ttlMinutes, array $parameters = []): string
    {
        return URL::temporarySignedRoute(
            $routeName,
            now()->addMinutes($ttlMinutes),
            $parameters
        );
    }

    /**
     * Build the magic link authenticate URL for a plain-text token.
     */
    public function buildMagicLinkUrl(string $plainToken, int $ttlMinutes): string
    {
        $url = $this->build(
            'passwordless.magic-link.authenticate',
            $ttlMinutes,
            ['token' => $plainToken]
        );

        if (! config('passwordless.api_only')) {
            return $url;
        }

        $callback = (string) config('passwordless.frontend_callback_url');
        $parts = parse_url($callback);
        if (! filter_var($callback, FILTER_VALIDATE_URL)
            || ! in_array($parts['scheme'] ?? null, ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            throw new \LogicException('Configure an HTTP(S) PASSWORDLESS_FRONTEND_CALLBACK_URL without credentials or a fragment.');
        }

        return $callback.'#passwordless='.rawurlencode($url);
    }
}
