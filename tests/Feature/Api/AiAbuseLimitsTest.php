<?php

namespace Tests\Feature\Api;

use App\Events\AssistantTyping;
use App\Events\MessageCreated;
use App\Jobs\GenerateAiReply;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Participant;
use App\ParticipantType;
use App\Services\AiBudget;
use App\Support\ClientNetwork;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AiAbuseLimitsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const AI_URL = 'https://ai.example.test/v1/reply';

    private const VERIFY_URL = 'https://ai.example.test/v1/verify';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'ai.enabled' => true,
            'ai.url' => self::AI_URL,
            'ai.secret' => 'test-ai-secret',
            'ai.turnstile.enabled' => false,
        ]);
    }

    /** @return array{0: string, 1: string} conversation id and guest token */
    private function aiConversation(): array
    {
        $response = $this->postJson('/api/conversations', ['ai' => true])->assertCreated();

        return [$response->json('data.id'), $response->json('data.token')];
    }

    public function test_an_ai_conversation_takes_messages_of_up_to_280_characters(): void
    {
        Queue::fake();
        [$id, $token] = $this->aiConversation();

        $this->withToken($token)->postJson("/api/conversations/{$id}/messages", ['body' => str_repeat('😀', 280)])->assertCreated();
        $this->withToken($token)->postJson("/api/conversations/{$id}/messages", ['body' => str_repeat('a', 281)])
            ->assertUnprocessable()->assertJsonValidationErrors('body');
    }

    public function test_a_human_only_conversation_keeps_the_long_limit(): void
    {
        Queue::fake();
        $response = $this->postJson('/api/conversations')->assertCreated();

        $this->withToken($response->json('data.token'))
            ->postJson('/api/conversations/'.$response->json('data.id').'/messages', ['body' => str_repeat('a', 2000)])
            ->assertCreated();
    }

    public function test_a_loop_of_messages_is_held_to_six_a_minute(): void
    {
        Queue::fake();
        [$id, $token] = $this->aiConversation();

        for ($i = 1; $i <= 6; $i++) {
            $this->withToken($token)->postJson("/api/conversations/{$id}/messages", ['body' => "hi {$i}"])->assertCreated();
        }
        $this->withToken($token)->postJson("/api/conversations/{$id}/messages", ['body' => 'hi 7'])->assertTooManyRequests();
    }

    public function test_ai_conversations_are_counted_per_day_per_network(): void
    {
        config(['ai.limits.conversations_per_day_per_network' => 2, 'chat.rate_limits.conversation_creation_per_minute' => 100]);

        $this->postJson('/api/conversations', ['ai' => true])->assertCreated();
        $this->postJson('/api/conversations', ['ai' => true])->assertCreated();
        $this->postJson('/api/conversations', ['ai' => true])->assertTooManyRequests();
        $this->postJson('/api/conversations')->assertCreated();
    }

    public function test_ipv6_clients_count_per_64(): void
    {
        $this->assertSame(ClientNetwork::of('2001:db8:1:2:aaaa::1'), ClientNetwork::of('2001:db8:1:2:ffff::9'));
        $this->assertNotSame(ClientNetwork::of('2001:db8:1:2::1'), ClientNetwork::of('2001:db8:1:3::1'));
        $this->assertSame('203.0.113.7', ClientNetwork::of('203.0.113.7'));
    }

    public function test_the_ai_job_runs_on_its_own_queue(): void
    {
        Queue::fake();
        [$id, $token] = $this->aiConversation();

        $this->withToken($token)->postJson("/api/conversations/{$id}/messages", ['body' => 'hello'])->assertCreated();

        Queue::assertPushedOn('ai', GenerateAiReply::class);
    }

    public function test_a_spent_budget_makes_no_call(): void
    {
        config(['ai.budget.per_minute' => 1]);
        Http::preventStrayRequests();
        Http::fake([self::AI_URL => Http::response(['reply' => 'Hi.', 'model' => 'm'])]);
        Event::fake([MessageCreated::class, AssistantTyping::class]);

        GenerateAiReply::dispatchSync($this->guestMessage(Conversation::factory()->aiEnabled()->create())->id);
        GenerateAiReply::dispatchSync($this->guestMessage(Conversation::factory()->aiEnabled()->create())->id);

        Http::assertSentCount(1);
    }

    public function test_failed_calls_count_against_a_conversation(): void
    {
        config(['ai.budget.per_conversation' => 2]);
        Http::preventStrayRequests();
        Http::fake([self::AI_URL => Http::response(['error' => 'no_reply'], 502)]);
        Event::fake([MessageCreated::class, AssistantTyping::class]);
        $conversation = Conversation::factory()->aiEnabled()->create();

        foreach (range(1, 3) as $i) {
            GenerateAiReply::dispatchSync($this->guestMessage($conversation, "try {$i}")->id);
        }

        Http::assertSentCount(2);
        $this->assertFalse(app(AiBudget::class)->take($conversation->id));
    }

    public function test_history_is_cut_to_the_character_budget(): void
    {
        config(['ai.history_chars' => 2000, 'ai.message_chars' => 1500]);
        Http::preventStrayRequests();
        Http::fake([self::AI_URL => Http::response(['reply' => 'Ok.', 'model' => 'm'])]);
        Event::fake([MessageCreated::class, AssistantTyping::class]);
        $conversation = Conversation::factory()->aiEnabled()->create();
        $operator = Participant::factory()->operator()->for($conversation)->create();
        Message::factory()->for($conversation)->for($operator)->create(['body' => str_repeat('o', 1000), 'created_at' => '2026-12-15 10:00:00']);
        Message::factory()->for($conversation)->for($operator)->create(['body' => str_repeat('z', 5000), 'created_at' => '2026-12-15 10:01:00']);
        $guest = Participant::factory()->for($conversation)->create(['type' => ParticipantType::Guest]);
        $latest = Message::factory()->for($conversation)->for($guest)->create(['body' => 'latest', 'created_at' => '2026-12-15 10:02:00']);

        GenerateAiReply::dispatchSync($latest->id);

        Http::assertSent(fn (Request $request): bool => $request['messages'] === [
            ['role' => 'zaka', 'body' => str_repeat('z', 1500)],
            ['role' => 'visitor', 'body' => 'latest'],
        ]);
    }

    public function test_turnstile_decides_whether_the_ai_answers(): void
    {
        config(['ai.turnstile.enabled' => true]);
        Http::preventStrayRequests();
        Http::fake([self::VERIFY_URL => Http::sequence()->push(['success' => true])->push(['success' => false])]);

        $this->postJson('/api/conversations', ['ai' => true, 'turnstile' => 'good-token'])
            ->assertCreated()->assertJsonPath('data.ai_enabled', true);
        $this->postJson('/api/conversations', ['ai' => true, 'turnstile' => 'bad-token'])
            ->assertCreated()->assertJsonPath('data.ai_enabled', false);
        $this->postJson('/api/conversations', ['ai' => true])
            ->assertCreated()->assertJsonPath('data.ai_enabled', false);

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::VERIFY_URL
            && $request['token'] === 'good-token' && $request->hasHeader('Authorization', 'Bearer test-ai-secret'));
    }

    private function guestMessage(Conversation $conversation, string $body = 'Hello'): Message
    {
        $guest = Participant::factory()->for($conversation)->create(['type' => ParticipantType::Guest]);

        return Message::factory()->for($conversation)->for($guest)->create(['body' => $body]);
    }
}
