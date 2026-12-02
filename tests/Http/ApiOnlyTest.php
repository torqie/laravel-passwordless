<?php

namespace Torqie\LaravelPasswordless\Tests\Http;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Torqie\LaravelPasswordless\Notifications\LoginCodeNotification;
use Torqie\LaravelPasswordless\Notifications\MagicLinkNotification;
use Torqie\LaravelPasswordless\Tests\Models\User;
use Torqie\LaravelPasswordless\Tests\TestCase;

class ApiOnlyTest extends TestCase
{
    public function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        config()->set('passwordless.api_only', true);
        config()->set('passwordless.frontend_callback_url', 'https://app.example.test/sign-in/confirm');
    }

    #[Test]
    public function it_establishes_a_session_with_a_code_without_server_rendered_forms(): void
    {
        $user = User::create(['email' => 'member@example.test']);
        Notification::fake();

        $this->getJson('/auth/csrf')->assertOk()->assertJsonStructure(['token']);
        $this->getJson('/auth/code')->assertStatus(405);
        $this->postJson('/auth/code', ['email' => 'unknown@example.test'])->assertNoContent(202);
        Notification::assertNothingSent();
        $this->postJson('/auth/code', ['email' => $user->email])->assertNoContent(202);
        $code = Notification::sent($user, LoginCodeNotification::class)->sole()->code;

        $credentials = ['email' => $user->email, 'code' => $code];
        $this->postJson('/auth/code/verify', $credentials)->assertNoContent();
        $this->assertAuthenticatedAs($user);
        Auth::logout();
        $this->postJson('/auth/code/verify', $credentials)->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->assertGuest();
    }

    #[Test]
    public function it_emails_a_frontend_link_and_redeems_it_only_once_by_post(): void
    {
        $user = User::create(['email' => 'member@example.test']);
        Notification::fake();
        $this->postJson('/auth/magic-link', ['email' => $user->email])->assertNoContent(202);
        $link = Notification::sent($user, MagicLinkNotification::class)->sole()->magicLinkUrl;
        [$callback, $fragment] = explode('#', $link, 2);
        self::assertSame('https://app.example.test/sign-in/confirm', $callback);
        parse_str($fragment, $params);
        $endpoint = $params['passwordless'];

        $this->getJson($endpoint)->assertStatus(405);
        $this->postJson($endpoint, ['email' => 'other@example.test'])->assertUnprocessable()->assertJsonValidationErrors('token');
        $this->postJson($endpoint.'&extra=1', ['email' => $user->email])->assertUnprocessable()->assertJsonValidationErrors('token');
        $this->assertGuest();

        $this->postJson($endpoint, ['email' => $user->email])->assertNoContent();
        $this->assertAuthenticatedAs($user);
        Auth::logout();
        $this->postJson($endpoint, ['email' => $user->email])->assertUnprocessable()->assertJsonValidationErrors('token');
        $this->assertGuest();
    }
}
