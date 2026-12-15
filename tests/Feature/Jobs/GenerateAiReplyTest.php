<?php

namespace Tests\Feature\Jobs;

use App\Events\AssistantTyping;
use App\Events\MessageCreated;
use App\Jobs\GenerateAiReply;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Participant;
use App\ParticipantType;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class GenerateAiReplyTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const AI_URL = 'https://ai.example.test/reply';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'ai.enabled' => true,
            'ai.url' => self::AI_URL,
            'ai.secret' => 'test-ai-secret',
            'ai.max_replies_per_conversation' => 20,
            'ai.history' => 20,
        ]);
    }

    public function test_history_maps_roles_in_order_and_respects_the_limit(): void
    {
        config(['ai.history' => 3]);
        Http::preventStrayRequests();
        Http::fake([self::AI_URL => Http::response(['reply' => 'Sure.', 'model' => 'test-model'])]);
        Event::fake([MessageCreated::class, AssistantTyping::class]);
        $conversation = Conversation::factory()->aiEnabled()->create();
        $guest = Participant::factory()->for($conversation)->create();
        $assistant = Participant::factory()->assistant()->for($conversation)->create();
        $operator = Participant::factory()->operator()->for($conversation)->create();
        Message::factory()->for($conversation)->for($guest)->create(['body' => 'Too old', 'created_at' => '2026-12-15 10:00:00']);
        Message::factory()->for($conversation)->for($assistant)->create(['body' => 'AI answer', 'created_at' => '2026-12-15 10:01:00']);
        Message::factory()->for($conversation)->for($operator)->create(['body' => 'Zaka answer', 'created_at' => '2026-12-15 10:02:00']);
        $latest = Message::factory()->for($conversation)->for($guest)->create(['body' => 'Latest question', 'created_at' => '2026-12-15 10:03:00']);

        GenerateAiReply::dispatchSync($latest->id);

        Http::assertSent(fn (Request $request): bool => $request['messages'] === [
            ['role' => 'assistant', 'body' => 'AI answer'],
            ['role' => 'zaka', 'body' => 'Zaka answer'],
            ['role' => 'visitor', 'body' => 'Latest question'],
        ]);
        $this->assertSame(2, $conversation->assistantMessages()->count());
    }

    public function test_reply_is_capped_at_4096_characters(): void
    {
        Http::preventStrayRequests();
        Http::fake([self::AI_URL => Http::response(['reply' => str_repeat('a', 5000), 'model' => 'test-model'])]);
        Event::fake([MessageCreated::class, AssistantTyping::class]);
        $message = $this->guestMessage(Conversation::factory()->aiEnabled()->create());

        GenerateAiReply::dispatchSync($message->id);

        $this->assertSame(4096, mb_strlen($message->conversation->assistantMessages()->sole()->body));
    }

    public function test_stale_job_stores_nothing_when_a_newer_guest_message_exists(): void
    {
        Http::preventStrayRequests();
        Event::fake([MessageCreated::class, AssistantTyping::class]);
        $conversation = Conversation::factory()->aiEnabled()->create();
        $older = $this->guestMessage($conversation);
        Message::factory()->for($conversation)->for($older->participant)->create();

        GenerateAiReply::dispatchSync($older->id);

        Http::assertNothingSent();
        $this->assertSame(0, $conversation->assistantMessages()->count());
        Event::assertNotDispatched(AssistantTyping::class);
    }

    public function test_reply_is_discarded_when_guest_writes_during_the_request(): void
    {
        Http::preventStrayRequests();
        Event::fake([MessageCreated::class, AssistantTyping::class]);
        $conversation = Conversation::factory()->aiEnabled()->create();
        $message = $this->guestMessage($conversation);
        Http::fake([self::AI_URL => function () use ($conversation, $message) {
            Message::factory()->for($conversation)->for($message->participant)->create();

            return Http::response(['reply' => 'Outdated answer', 'model' => 'test-model']);
        }]);

        GenerateAiReply::dispatchSync($message->id);

        $this->assertSame(0, $conversation->assistantMessages()->count());
        Event::assertDispatched(AssistantTyping::class, fn (AssistantTyping $event): bool => ! $event->typing);
    }

    public function test_reply_is_discarded_when_operator_takes_over_during_the_request(): void
    {
        Http::preventStrayRequests();
        Event::fake([MessageCreated::class, AssistantTyping::class]);
        $conversation = Conversation::factory()->aiEnabled()->create();
        $message = $this->guestMessage($conversation);
        Http::fake([self::AI_URL => function () use ($conversation) {
            Conversation::query()->whereKey($conversation->id)->update(['ai_paused_at' => now()]);

            return Http::response(['reply' => 'Too late', 'model' => 'test-model']);
        }]);

        GenerateAiReply::dispatchSync($message->id);

        $this->assertSame(0, $conversation->assistantMessages()->count());
        Event::assertDispatched(AssistantTyping::class, fn (AssistantTyping $event): bool => ! $event->typing);
    }

    public function test_closed_conversation_gets_no_reply(): void
    {
        Http::preventStrayRequests();
        Event::fake([MessageCreated::class, AssistantTyping::class]);
        $conversation = Conversation::factory()->aiEnabled()->closed()->create();
        $message = $this->guestMessage($conversation);

        GenerateAiReply::dispatchSync($message->id);

        Http::assertNothingSent();
        $this->assertSame(0, $conversation->assistantMessages()->count());
    }

    public function test_http_error_stores_nothing_and_logs_without_message_text(): void
    {
        Http::preventStrayRequests();
        Http::fake([self::AI_URL => Http::response(['error' => 'upstream'], 502)]);
        Event::fake([MessageCreated::class, AssistantTyping::class]);
        Log::spy();
        $conversation = Conversation::factory()->aiEnabled()->create();
        $message = $this->guestMessage($conversation, 'Secret project details');

        GenerateAiReply::dispatchSync($message->id);

        $this->assertSame(0, $conversation->assistantMessages()->count());
        Event::assertDispatched(AssistantTyping::class, fn (AssistantTyping $event): bool => ! $event->typing);
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $log, array $context): bool => $context === ['conversation_id' => $conversation->id, 'status' => 502]
                && ! str_contains($log, 'Secret project details'),
        );
    }

    public function test_connection_timeout_stores_nothing(): void
    {
        Http::preventStrayRequests();
        Http::fake([self::AI_URL => Http::failedConnection('Operation timed out')]);
        Event::fake([MessageCreated::class, AssistantTyping::class]);
        $conversation = Conversation::factory()->aiEnabled()->create();
        $message = $this->guestMessage($conversation);

        GenerateAiReply::dispatchSync($message->id);

        $this->assertSame(0, $conversation->assistantMessages()->count());
        Event::assertDispatched(AssistantTyping::class, fn (AssistantTyping $event): bool => ! $event->typing);
    }

    public function test_blank_reply_stores_nothing(): void
    {
        Http::preventStrayRequests();
        Http::fake([self::AI_URL => Http::response(['reply' => "  \n ", 'model' => 'test-model'])]);
        Event::fake([MessageCreated::class, AssistantTyping::class]);
        $conversation = Conversation::factory()->aiEnabled()->create();
        $message = $this->guestMessage($conversation);

        GenerateAiReply::dispatchSync($message->id);

        $this->assertSame(0, $conversation->assistantMessages()->count());
    }

    public function test_typing_event_broadcasts_on_the_conversation_channel(): void
    {
        $event = new AssistantTyping('01kconversation', true);

        $this->assertSame('assistant.typing', $event->broadcastAs());
        $this->assertSame(['typing' => true], $event->broadcastWith());
        $this->assertCount(1, $event->broadcastOn());
        $this->assertSame('private-conversation.01kconversation', $event->broadcastOn()[0]->name);
    }

    private function guestMessage(Conversation $conversation, string $body = 'Hello'): Message
    {
        $guest = Participant::factory()->for($conversation)->create(['type' => ParticipantType::Guest]);

        return Message::factory()->for($conversation)->for($guest)->create(['body' => $body]);
    }
}
