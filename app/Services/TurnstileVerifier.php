<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Checks a Turnstile token before a conversation gets the AI. The Turnstile
 * secret lives only in the zc-chat-ai Worker, which calls siteverify; this
 * asks the Worker with the shared AI secret.
 */
class TurnstileVerifier
{
    public function enabled(): bool
    {
        return (bool) config('ai.turnstile.enabled') && filled($this->url());
    }

    public function verify(?string $token, string $ip): bool
    {
        if (! is_string($token) || $token === '' || strlen($token) > 2048) {
            return false;
        }

        try {
            $response = Http::timeout(8)->acceptJson()->withToken((string) config('ai.secret'))
                ->post($this->url(), ['token' => $token, 'ip' => $ip]);
        } catch (ConnectionException $exception) {
            Log::warning('Turnstile check could not reach the AI service.', ['error' => $exception::class]);

            return false;
        }

        return $response->successful() && $response->json('success') === true;
    }

    private function url(): ?string
    {
        $url = config('ai.turnstile.url');
        if (filled($url)) {
            return (string) $url;
        }

        $reply = (string) config('ai.url');

        return str_ends_with($reply, '/v1/reply') ? substr($reply, 0, -strlen('/v1/reply')).'/v1/verify' : null;
    }
}
