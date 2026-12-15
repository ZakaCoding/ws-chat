<?php

namespace App\Providers;

use App\Auth\ConversationGuestGuard;
use App\Auth\WorkDeskGuestGuard;
use App\Models\Conversation;
use App\Support\ClientNetwork;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Minishlink\WebPush\WebPush;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(WebPush::class, fn () => new WebPush(
            ['VAPID' => ['subject' => config('push.subject'), 'publicKey' => config('push.public_key'), 'privateKey' => config('push.private_key')]],
            ['TTL' => 86400, 'urgency' => 'high'],
            15,
            ['allow_redirects' => false],
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Model::preventLazyLoading(! $this->app->isProduction());

        Auth::extend('conversation-guest', fn (): ConversationGuestGuard => new ConversationGuestGuard);
        Auth::extend('work-desk-guest', fn (): WorkDeskGuestGuard => new WorkDeskGuestGuard);

        RateLimiter::for('work-join', fn (Request $request): Limit => Limit::perMinute(6)->by('work-join|'.$request->ip()));
        RateLimiter::for('work-auth', fn (Request $request): Limit => Limit::perMinute(30)->by('work-auth|'.hash('sha256', (string) $request->bearerToken()).'|'.$request->ip()));
        RateLimiter::for('work-cursor', fn (Request $request): Limit => Limit::perSecond(15)->by('work-cursor|'.hash('sha256', (string) $request->bearerToken()).'|'.$request->ip()));

        RateLimiter::for('conversation-creation', function (Request $request): array {
            $network = ClientNetwork::key($request);
            $limits = [Limit::perMinute((int) config('chat.rate_limits.conversation_creation_per_minute'))->by('conversation-create|'.$network)];

            // Each AI conversation is a fresh budget of AI replies, so they are
            // also counted per day.
            if ($request->boolean('ai')) {
                $limits[] = Limit::perDay((int) config('ai.limits.conversations_per_day_per_network'))->by('ai-conversation-create|'.$network);
            }

            return $limits;
        });

        RateLimiter::for('guest-messages', function (Request $request): array {
            $conversation = $request->route('conversation');
            $conversationId = is_object($conversation) ? (string) $conversation->getKey() : (string) $conversation;
            $credentialKey = hash('sha256', (string) $request->bearerToken());
            $network = ClientNetwork::key($request);

            $limits = [Limit::perMinute((int) config('chat.rate_limits.guest_messages_per_minute'))
                ->by('guest-message|'.$conversationId.'|'.$credentialKey.'|'.$network)];

            // Every message in an AI conversation may cost a call, so a script
            // sending in a loop is held to a person's pace.
            // Limiters run before route binding, so the id may still be a string.
            $aiEnabled = $conversation instanceof Conversation
                ? $conversation->ai_enabled
                : (bool) Conversation::query()->whereKey($conversationId)->value('ai_enabled');
            if ($aiEnabled) {
                $limits[] = Limit::perMinute((int) config('ai.limits.messages_per_minute'))->by('ai-message|'.$conversationId);
                $limits[] = Limit::perDay((int) config('ai.limits.messages_per_day_per_network'))->by('ai-message-day|'.$network);
            }

            return $limits;
        });

        RateLimiter::for('broadcast-auth', function (Request $request): Limit {
            $operator = $request->user();
            $principalKey = $operator instanceof Authenticatable
                ? 'operator:'.$operator->getAuthIdentifier()
                : 'guest:'.hash('sha256', (string) $request->bearerToken());

            return Limit::perMinute((int) config('chat.rate_limits.broadcast_auth_per_minute'))
                ->by('broadcast-auth|'.$principalKey.'|'.$request->ip());
        });
        RateLimiter::for('operator-login', fn (Request $request): Limit => Limit::perMinute(
            (int) config('chat.rate_limits.operator_login_per_minute'),
        )->by('operator-login|'.strtolower((string) $request->input('email')).'|'.$request->ip()));
        RateLimiter::for('operator-messages', fn (Request $request): Limit => Limit::perMinute(
            (int) config('chat.rate_limits.operator_messages_per_minute'),
        )->by('operator-message|'.($request->user()?->getAuthIdentifier() ?? 'unknown').'|'.$request->ip()));
    }
}
