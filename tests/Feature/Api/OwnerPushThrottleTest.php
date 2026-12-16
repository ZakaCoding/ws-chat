<?php

namespace Tests\Feature\Api;

use App\Jobs\DispatchMessageNotifications;
use App\Jobs\SendWebPush;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Participant;
use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class OwnerPushThrottleTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['push.enabled' => true, 'ai.enabled' => true, 'ai.owner_push_every_minutes' => 15]);
        Queue::fake([SendWebPush::class]);

        $operator = User::factory()->create(['is_operator' => true]);
        $token = $operator->createToken('desk');
        PushSubscription::factory()->create([
            'participant_id' => Participant::factory()->operator($operator),
            'personal_access_token_id' => $token->accessToken->id,
        ]);
    }

    private function guestSays(Conversation $conversation): Message
    {
        $guest = Participant::query()->where('conversation_id', $conversation->id)->where('type', 'guest')->first()
            ?? Participant::factory()->create(['conversation_id' => $conversation->id]);

        return Message::factory()->create(['conversation_id' => $conversation->id, 'participant_id' => $guest->id]);
    }

    private function notify(Message $message, bool $force = false): void
    {
        (new DispatchMessageNotifications($message->id, $force))->handle();
    }

    public function test_ai_conversation_pushes_its_first_message_then_once_per_window(): void
    {
        $conversation = Conversation::factory()->aiEnabled()->create();

        foreach (range(1, 15) as $ignored) {
            $this->notify($this->guestSays($conversation));
        }
        Queue::assertPushed(SendWebPush::class, 1);

        $this->travel(16)->minutes();
        $this->notify($this->guestSays($conversation));
        Queue::assertPushed(SendWebPush::class, 2);
    }

    public function test_each_ai_conversation_has_its_own_window(): void
    {
        $this->notify($this->guestSays(Conversation::factory()->aiEnabled()->create()));
        $this->notify($this->guestSays(Conversation::factory()->aiEnabled()->create()));

        Queue::assertPushed(SendWebPush::class, 2);
    }

    public function test_after_zaka_takes_over_every_message_pushes(): void
    {
        $conversation = Conversation::factory()->aiEnabled()->create();
        $this->notify($this->guestSays($conversation));
        $conversation->update(['ai_paused_at' => now()]);

        $this->notify($this->guestSays($conversation));
        $this->notify($this->guestSays($conversation));

        Queue::assertPushed(SendWebPush::class, 3);
    }

    public function test_human_only_conversation_pushes_every_message(): void
    {
        $conversation = Conversation::factory()->create();
        $this->notify($this->guestSays($conversation));
        $this->notify($this->guestSays($conversation));

        Queue::assertPushed(SendWebPush::class, 2);
    }

    public function test_a_forced_push_gets_through_when_the_ai_could_not_answer(): void
    {
        $conversation = Conversation::factory()->aiEnabled()->create();
        $this->notify($this->guestSays($conversation));
        $this->notify($this->guestSays($conversation), force: true);

        Queue::assertPushed(SendWebPush::class, 2);
    }
}
