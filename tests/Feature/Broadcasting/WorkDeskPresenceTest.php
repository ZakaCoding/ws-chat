<?php

namespace Tests\Feature\Broadcasting;

use App\Events\WorkDeskCursorMoved;
use App\Services\WorkDeskIdentity;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class WorkDeskPresenceTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_join_normalizes_name_and_creates_independent_tab_identities(): void
    {
        $first = $this->postJson('/api/work/desk/join', ['name' => '  Ada   Lovelace  '])->assertCreated()->json('data');
        $second = $this->postJson('/api/work/desk/join', ['name' => 'Ada Lovelace'])->assertCreated()->json('data');

        $this->assertSame('Ada Lovelace', $first['name']);
        $this->assertNotSame($first['id'], $second['id']);
        $this->assertSame(['id' => $first['id'], 'name' => $first['name']], app(WorkDeskIdentity::class)->fromToken($first['token']));
    }

    public function test_invalid_names_are_rejected(): void
    {
        foreach ([' ', 'A', '<script>', str_repeat('a', 25), "A\nB"] as $name) {
            $this->postJson('/api/work/desk/join', ['name' => $name])->assertUnprocessable();
        }
    }

    public function test_only_work_credentials_can_join_work_presence(): void
    {
        $identity = $this->postJson('/api/work/desk/join', ['name' => 'Ada'])->json('data');
        $payload = ['channel_name' => 'presence-work.desk', 'socket_id' => '1234.5678'];

        $authorized = $this->withToken($identity['token'])
            ->postJson('/api/work/desk/broadcasting/auth', $payload)
            ->assertOk()->assertJsonStructure(['auth', 'channel_data']);
        $this->assertSame($identity['id'], json_decode($authorized->json('channel_data'), true)['user_info']['id']);

        $this->withToken('chat-token')
            ->postJson('/api/work/desk/broadcasting/auth', $payload)
            ->assertUnauthorized();

        $this->withToken($identity['token'])
            ->postJson('/broadcasting/auth', $payload)
            ->assertForbidden();

        $this->withToken($identity['token'])
            ->postJson('/api/work/desk/broadcasting/auth', ['channel_name' => 'private-conversation.01HX0000000000000000000000', 'socket_id' => '1234.5678'])
            ->assertForbidden();
    }

    public function test_cursor_relay_uses_signed_identity_and_validates_coordinates(): void
    {
        Event::fake([WorkDeskCursorMoved::class]);
        $identity = $this->postJson('/api/work/desk/join', ['name' => 'Ada'])->json('data');

        $this->withToken($identity['token'])
            ->postJson('/api/work/desk/cursor', ['active' => true, 'x' => 0.42, 'y' => 0.87, 'name' => 'Impostor', 'id' => 'impostor'])
            ->assertAccepted();

        Event::assertDispatched(WorkDeskCursorMoved::class, fn (WorkDeskCursorMoved $event): bool => $event->id === $identity['id'] && $event->x === 0.42 && $event->y === 0.87);

        $this->withToken($identity['token'])
            ->postJson('/api/work/desk/cursor', ['active' => false])
            ->assertAccepted();

        $this->withToken($identity['token'])
            ->postJson('/api/work/desk/cursor', ['active' => true, 'x' => 1.2, 'y' => 0.5])
            ->assertUnprocessable();

        $this->withToken('chat-token')
            ->postJson('/api/work/desk/cursor', ['active' => true, 'x' => 0.5, 'y' => 0.5])
            ->assertUnauthorized();
    }

    public function test_expired_identity_is_rejected(): void
    {
        $identity = $this->postJson('/api/work/desk/join', ['name' => 'Ada'])->json('data');
        $this->travel(61)->minutes();

        $this->withToken($identity['token'])
            ->postJson('/api/work/desk/broadcasting/auth', ['channel_name' => 'presence-work.desk', 'socket_id' => '1234.5678'])
            ->assertUnauthorized();
    }
}
