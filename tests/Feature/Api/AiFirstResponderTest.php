<?php

namespace Tests\Feature\Api;

use App\Events\AssistantTyping;
use App\Events\MessageCreated;
use App\Jobs\GenerateAiReply;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Participant;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AiFirstResponderTest extends TestCase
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
        ]);
    }

    public function test_guest_creates_ai_conversation_when_requested(): void
    {
        $response = $this->postJson('/api/conversations', ['ai' => true]);

        $response->assertCreated()
            ->assertJsonPath('data.ai_enabled', true)
            ->assertJsonPath('data.ai_active', true);
        $this->assertDatabaseHas('conversations', ['id' => $response->json('data.id'), 'ai_enabled' => true]);
    }

    public function test_conversation_without_ai_flag_stays_human_only(): void
    {
        $response = $this->postJson('/api/conversations');

        $response->assertCreated()
            ->assertJsonPath('data.ai_enabled', false)
            ->assertJsonPath('data.ai_active', false);
        $this->assertDatabaseHas('conversations', ['id' => $response->json('data.id'), 'ai_enabled' => false]);
    }

    public function test_ai_flag_must_be_boolean(): void
    {
        $this->postJson('/api/conversations', ['ai' => 'please'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ai']);

        $this->assertDatabaseCount('conversations', 0);
    }

    public function test_guest_message_receives_assistant_reply(): void
    {
        Http::preventStrayRequests();
        Http::fake([self::AI_URL => Http::response(['reply' => "  Hi! Zaka will be here soon.  \n", 'model' => 'test-model'])]);
        Event::fake([MessageCreated::class, AssistantTyping::class]);
        [$conversationId, $token] = $this->createGuestConversation(ai: true);

        $this->withToken($token)
            ->postJson('/api/conversations/'.$conversationId.'/messages', ['body' => 'Are you available?'])
            ->assertCreated();

        Http::assertSent(fn (Request $request): bool => $request->url() === self::AI_URL
            && $request->hasHeader('Authorization', 'Bearer test-ai-secret')
            && $request->data() === [
                'conversation_id' => $conversationId,
                'messages' => [['role' => 'visitor', 'body' => 'Are you available?']],
                'last' => false,
            ]);
        $reply = Message::query()->with('participant')->where('conversation_id', $conversationId)->latest('id')->firstOrFail();
        $this->assertSame('Hi! Zaka will be here soon.', $reply->body);
        $this->assertSame('assistant', $reply->participant->type->value);
        $this->assertSame("Zaka's AI", $reply->participant->name);
        $this->assertNull($reply->participant->user_id);
        $this->assertNull($reply->participant->token_hash);
        Event::assertDispatchedTimes(MessageCreated::class, 2);
        Event::assertDispatched(AssistantTyping::class, fn (AssistantTyping $event): bool => $event->conversationId === $conversationId && $event->typing);
        Event::assertNotDispatched(AssistantTyping::class, fn (AssistantTyping $event): bool => ! $event->typing);

        $this->withToken($token)->getJson('/api/conversations/'.$conversationId)
            ->assertOk()
            ->assertJsonPath('data.messages.1.sender', ['type' => 'assistant', 'name' => "Zaka's AI"])
            ->assertJsonPath('data.messages.1.body', 'Hi! Zaka will be here soon.');
    }

    public function test_no_reply_is_queued_when_ai_is_disabled_globally(): void
    {
        config(['ai.enabled' => false]);
        Queue::fake([GenerateAiReply::class]);
        Event::fake([MessageCreated::class]);
        [$conversationId, $token] = $this->createGuestConversation(ai: true);

        $this->withToken($token)
            ->postJson('/api/conversations/'.$conversationId.'/messages', ['body' => 'Hello'])
            ->assertCreated();

        Queue::assertNotPushed(GenerateAiReply::class);
    }

    public function test_no_reply_is_queued_for_human_only_conversation(): void
    {
        Queue::fake([GenerateAiReply::class]);
        Event::fake([MessageCreated::class]);
        [$conversationId, $token] = $this->createGuestConversation(ai: false);

        $this->withToken($token)
            ->postJson('/api/conversations/'.$conversationId.'/messages', ['body' => 'Hello'])
            ->assertCreated();

        Queue::assertNotPushed(GenerateAiReply::class);
    }

    public function test_no_reply_is_queued_when_ai_is_paused(): void
    {
        Queue::fake([GenerateAiReply::class]);
        Event::fake([MessageCreated::class]);
        [$conversationId, $token] = $this->createGuestConversation(ai: true);
        Conversation::query()->findOrFail($conversationId)->update(['ai_paused_at' => now()]);

        $this->withToken($token)
            ->postJson('/api/conversations/'.$conversationId.'/messages', ['body' => 'Hello'])
            ->assertCreated();

        Queue::assertNotPushed(GenerateAiReply::class);
    }

    public function test_the_last_allowed_reply_is_marked_so_the_ai_signs_off(): void
    {
        config(['ai.max_replies_per_conversation' => 2]);
        Http::preventStrayRequests();
        Http::fake([self::AI_URL => Http::response(['reply' => 'Battery low, Zaka takes it from here!', 'model' => 'test-model'])]);
        Event::fake([MessageCreated::class, AssistantTyping::class]);
        [$conversationId, $token] = $this->createGuestConversation(ai: true);

        $this->withToken($token)->postJson('/api/conversations/'.$conversationId.'/messages', ['body' => 'One'])->assertCreated();
        $this->withToken($token)->postJson('/api/conversations/'.$conversationId.'/messages', ['body' => 'Two'])->assertCreated();

        $sent = Http::recorded()->map(fn (array $pair): bool => $pair[0]->data()['last'])->values()->all();
        $this->assertSame([false, true], $sent);
        $this->assertFalse(Conversation::query()->findOrFail($conversationId)->isAiActive());
    }

    public function test_no_reply_is_queued_when_reply_limit_is_reached(): void
    {
        config(['ai.max_replies_per_conversation' => 1]);
        Queue::fake([GenerateAiReply::class]);
        Event::fake([MessageCreated::class]);
        [$conversationId, $token] = $this->createGuestConversation(ai: true);
        $assistant = Participant::factory()->assistant()->create(['conversation_id' => $conversationId]);
        Message::factory()->create(['conversation_id' => $conversationId, 'participant_id' => $assistant->id]);

        $this->withToken($token)
            ->postJson('/api/conversations/'.$conversationId.'/messages', ['body' => 'Hello again'])
            ->assertCreated();

        Queue::assertNotPushed(GenerateAiReply::class);
    }

    public function test_idempotent_retry_does_not_queue_a_second_reply(): void
    {
        Queue::fake([GenerateAiReply::class]);
        Event::fake([MessageCreated::class]);
        [$conversationId, $token] = $this->createGuestConversation(ai: true);
        $body = ['body' => 'My project', 'client_message_id' => '2731a75c-4e87-4e55-a938-3f21d951c334'];
        $url = '/api/conversations/'.$conversationId.'/messages';

        $first = $this->withToken($token)->postJson($url, $body)->assertCreated();
        $this->withToken($token)->postJson($url, $body)->assertOk();

        Queue::assertPushedTimes(GenerateAiReply::class, 1);
        Queue::assertPushed(GenerateAiReply::class, fn (GenerateAiReply $job): bool => $job->messageId === $first->json('data.id'));
    }

    public function test_operator_reply_pauses_ai(): void
    {
        Event::fake([MessageCreated::class]);
        $this->freezeSecond();
        $conversation = Conversation::factory()->aiEnabled()->create();

        $this->withToken($this->operatorToken())
            ->postJson('/api/operator/conversations/'.$conversation->id.'/messages', ['body' => 'Zaka here.'])
            ->assertCreated();

        $conversation->refresh();
        $this->assertTrue($conversation->ai_paused_at->equalTo(now()));
        $this->assertFalse($conversation->isAiActive());
    }

    public function test_operator_reply_leaves_human_only_conversation_unpaused(): void
    {
        Event::fake([MessageCreated::class]);
        $conversation = Conversation::factory()->create();

        $this->withToken($this->operatorToken())
            ->postJson('/api/operator/conversations/'.$conversation->id.'/messages', ['body' => 'Zaka here.'])
            ->assertCreated();

        $this->assertNull($conversation->refresh()->ai_paused_at);
    }

    public function test_operator_pauses_and_resumes_ai(): void
    {
        $conversation = Conversation::factory()->aiEnabled()->create();
        $token = $this->operatorToken();
        $url = '/api/operator/conversations/'.$conversation->id;

        $this->withToken($token)->patchJson($url, ['ai_paused' => true])
            ->assertOk()
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.ai_enabled', true)
            ->assertJsonPath('data.ai_active', false);
        $this->assertNotNull($conversation->refresh()->ai_paused_at);

        $this->withToken($token)->patchJson($url, ['ai_paused' => false])
            ->assertOk()
            ->assertJsonPath('data.ai_active', true)
            ->assertJsonPath('data.ai_paused_at', null);
        $this->assertNull($conversation->refresh()->ai_paused_at);
    }

    public function test_pausing_human_only_conversation_changes_nothing(): void
    {
        $conversation = Conversation::factory()->create();

        $this->withToken($this->operatorToken())
            ->patchJson('/api/operator/conversations/'.$conversation->id, ['ai_paused' => true])
            ->assertOk()
            ->assertJsonPath('data.ai_enabled', false)
            ->assertJsonPath('data.ai_active', false)
            ->assertJsonPath('data.ai_paused_at', null);
    }

    public function test_conversation_update_requires_status_or_ai_paused(): void
    {
        $conversation = Conversation::factory()->aiEnabled()->create();
        $token = $this->operatorToken();

        $this->withToken($token)
            ->patchJson('/api/operator/conversations/'.$conversation->id, [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);

        $this->withToken($token)
            ->patchJson('/api/operator/conversations/'.$conversation->id, ['ai_paused' => 'maybe'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ai_paused']);
    }

    public function test_closing_conversation_deactivates_ai(): void
    {
        $conversation = Conversation::factory()->aiEnabled()->create();

        $this->withToken($this->operatorToken())
            ->patchJson('/api/operator/conversations/'.$conversation->id, ['status' => 'closed'])
            ->assertOk()
            ->assertJsonPath('data.ai_enabled', true)
            ->assertJsonPath('data.ai_active', false);
    }

    public function test_operator_list_reports_ai_state_per_conversation(): void
    {
        config(['ai.max_replies_per_conversation' => 1]);
        $active = Conversation::factory()->aiEnabled()->create(['last_message_at' => '2026-12-15 11:00:00']);
        $exhausted = Conversation::factory()->aiEnabled()->create(['last_message_at' => '2026-12-15 10:00:00']);
        $assistant = Participant::factory()->assistant()->for($exhausted)->create();
        Message::factory()->for($exhausted)->for($assistant)->create();

        $this->withToken($this->operatorToken())->getJson('/api/operator/conversations')
            ->assertOk()
            ->assertJsonPath('data.0.id', $active->id)
            ->assertJsonPath('data.0.ai_active', true)
            ->assertJsonPath('data.1.id', $exhausted->id)
            ->assertJsonPath('data.1.ai_enabled', true)
            ->assertJsonPath('data.1.ai_active', false);
    }

    public function test_guest_conversation_resource_exposes_ai_state(): void
    {
        [$conversationId, $token] = $this->createGuestConversation(ai: true);

        $this->withToken($token)->getJson('/api/conversations/'.$conversationId)
            ->assertOk()
            ->assertJsonPath('data.ai_enabled', true)
            ->assertJsonPath('data.ai_active', true)
            ->assertJsonPath('data.ai_paused_at', null);

        config(['ai.enabled' => false]);

        $this->withToken($token)->getJson('/api/conversations/'.$conversationId)
            ->assertOk()
            ->assertJsonPath('data.ai_enabled', true)
            ->assertJsonPath('data.ai_active', false);
    }

    /**
     * @return array{string, string}
     */
    private function createGuestConversation(bool $ai): array
    {
        $response = $this->postJson('/api/conversations', $ai ? ['ai' => true] : [])->assertCreated();

        return [$response->json('data.id'), $response->json('data.token')];
    }

    private function operatorToken(): string
    {
        $operator = User::factory()->create(['is_operator' => true]);

        return $operator->createToken('test', ['chat:read', 'chat:reply'])->plainTextToken;
    }
}
