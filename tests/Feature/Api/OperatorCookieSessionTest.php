<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class OperatorCookieSessionTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const COOKIE = '__Host-zc_desk';

    private const ORIGIN = 'https://zakacoding.dev';

    protected function setUp(): void
    {
        parent::setUp();
        config(['cors.allowed_origins' => [self::ORIGIN], 'chat.operator_session.days' => 30]);
    }

    private function operator(): User
    {
        return User::factory()->create(['email' => 'zaka@example.com', 'password' => Hash::make('a-long-password'), 'is_operator' => true]);
    }

    private function deskHeaders(string $origin = self::ORIGIN): array
    {
        return ['Origin' => $origin, 'X-Requested-With' => 'XMLHttpRequest'];
    }

    private function cookieToken(User $user): string
    {
        return $user->createToken('Zaka Desk · Web', ['chat:read', 'chat:reply'], now()->addDays(30))->plainTextToken;
    }

    public function test_cookie_login_sets_an_http_only_host_cookie_and_keeps_the_token_out_of_the_body(): void
    {
        $user = $this->operator();

        $response = $this->withHeaders($this->deskHeaders())->postJson('/api/operator/auth/login', [
            'email' => 'zaka@example.com', 'password' => 'a-long-password', 'device_name' => 'Zaka Desk · Web', 'cookie' => true,
        ]);

        $response->assertOk()->assertJsonPath('data.session', 'cookie')->assertJsonPath('data.operator.id', (string) $user->id);
        $this->assertArrayNotHasKey('token', $response->json('data'));
        $cookie = collect($response->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === self::COOKIE);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertTrue($cookie->isSecure());
        $this->assertSame('strict', $cookie->getSameSite());
        $this->assertSame('/', $cookie->getPath());
        $this->assertNull($cookie->getDomain());
        $this->assertNotNull(PersonalAccessToken::findToken($cookie->getValue()));
    }

    public function test_bearer_login_is_unchanged(): void
    {
        $this->operator();

        $this->postJson('/api/operator/auth/login', ['email' => 'zaka@example.com', 'password' => 'a-long-password', 'device_name' => 'cli'])
            ->assertOk()->assertJsonPath('data.token_type', 'Bearer')->assertJsonStructure(['data' => ['token']])
            ->assertCookieMissing(self::COOKIE);
    }

    public function test_the_cookie_authenticates_desk_requests(): void
    {
        $token = $this->cookieToken($this->operator());

        $this->withCredentials()->withUnencryptedCookie(self::COOKIE, $token)->withHeaders($this->deskHeaders())
            ->getJson('/api/operator/conversations')->assertOk();
    }

    public function test_a_cookie_request_without_the_desk_header_is_refused(): void
    {
        $token = $this->cookieToken($this->operator());

        $this->withCredentials()->withUnencryptedCookie(self::COOKIE, $token)->withHeaders(['Origin' => self::ORIGIN])
            ->getJson('/api/operator/conversations')->assertForbidden();
    }

    public function test_a_cookie_request_from_another_origin_is_refused(): void
    {
        $token = $this->cookieToken($this->operator());

        $this->withCredentials()->withUnencryptedCookie(self::COOKIE, $token)->withHeaders($this->deskHeaders('https://evil.example'))
            ->postJson('/api/operator/conversations/01h00000000000000000000000/messages', ['body' => 'hi'])->assertForbidden();
    }

    public function test_a_same_origin_get_without_origin_needs_only_the_desk_header(): void
    {
        $token = $this->cookieToken($this->operator());

        $this->withCredentials()->withUnencryptedCookie(self::COOKIE, $token)->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->getJson('/api/operator/auth/me')->assertOk();
    }

    public function test_a_cookie_outside_operator_routes_is_ignored(): void
    {
        $token = $this->cookieToken($this->operator());

        $status = $this->withCredentials()->withUnencryptedCookie(self::COOKIE, $token)
            ->getJson('/api/push/config')->getStatusCode();
        $this->assertNotSame(403, $status);
    }

    public function test_an_unknown_cookie_token_is_unauthenticated(): void
    {
        $this->withCredentials()->withUnencryptedCookie(self::COOKIE, 'not-a-token')->withHeaders($this->deskHeaders())
            ->getJson('/api/operator/auth/me')->assertUnauthorized();
    }

    public function test_me_slides_the_session_forward_and_refreshes_the_cookie(): void
    {
        $user = $this->operator();
        $token = $user->createToken('Zaka Desk · Web', ['chat:read', 'chat:reply'], now()->addDays(2));

        $response = $this->withCredentials()->withUnencryptedCookie(self::COOKIE, $token->plainTextToken)->withHeaders($this->deskHeaders())
            ->getJson('/api/operator/auth/me');

        $response->assertOk();
        $this->assertTrue($token->accessToken->fresh()->expires_at->gt(now()->addDays(29)));
        $cookie = collect($response->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === self::COOKIE);
        $this->assertNotNull($cookie);
        $this->assertGreaterThan(now()->addDays(29)->getTimestamp(), $cookie->getExpiresTime());
    }

    public function test_bearer_me_does_not_slide(): void
    {
        $user = $this->operator();
        $token = $user->createToken('cli', ['chat:read', 'chat:reply'], now()->addDays(2));

        $this->withToken($token->plainTextToken)->getJson('/api/operator/auth/me')->assertOk()->assertCookieMissing(self::COOKIE);
        $this->assertTrue($token->accessToken->fresh()->expires_at->lt(now()->addDays(3)));
    }

    public function test_logout_revokes_the_token_and_clears_the_cookie(): void
    {
        $token = $this->cookieToken($this->operator());

        $response = $this->withCredentials()->withUnencryptedCookie(self::COOKIE, $token)->withHeaders($this->deskHeaders())
            ->deleteJson('/api/operator/auth/logout');

        $response->assertOk();
        $this->assertNull(PersonalAccessToken::findToken($token));
        $cookie = collect($response->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === self::COOKIE);
        $this->assertTrue($cookie->isCleared());
    }

    public function test_the_cookie_authenticates_operator_broadcast_auth(): void
    {
        $token = $this->cookieToken($this->operator());

        $this->withCredentials()->withUnencryptedCookie(self::COOKIE, $token)->withHeaders($this->deskHeaders())
            ->postJson('/api/operator/broadcasting/auth', ['socket_id' => '123.456', 'channel_name' => 'private-operator.inbox'])
            ->assertOk();
    }
}
