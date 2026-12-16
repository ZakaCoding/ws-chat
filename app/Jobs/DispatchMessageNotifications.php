<?php

namespace App\Jobs;

use App\Models\Message;
use App\Models\PushSubscription;
use App\ParticipantType;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class DispatchMessageNotifications implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * $force: send even while the AI is answering (it could not reply).
     */
    public function __construct(public string $messageId, public bool $force = false) {}

    public function handle(): void
    {
        if (! config('push.enabled')) {
            return;
        }
        $message = Message::with('participant')->find($this->messageId);
        if ($message === null || $message->participant->type === ParticipantType::Assistant) {
            return;
        }
        if ($message->participant->type === ParticipantType::Guest && ! $this->force && $this->aiIsHandlingIt($message)) {
            return;
        }

        $query = PushSubscription::query();
        if ($message->participant->type === ParticipantType::Guest) {
            $query->whereNotNull('personal_access_token_id');
        } else {
            $query->whereHas('participant', fn ($query) => $query->where('conversation_id', $message->conversation_id));
        }
        $query->chunkById(100, function ($subscriptions): void {
            foreach ($subscriptions as $subscription) {
                SendWebPush::dispatch($subscription->id, $this->messageId);
            }
        });
    }

    /**
     * While Zaka's AI is answering a conversation, Zaka hears about its first
     * guest message and then at most once per window; once he takes over (or
     * the AI is off), every message reaches him again.
     */
    private function aiIsHandlingIt(Message $message): bool
    {
        $conversation = $message->conversation;
        if ($conversation === null || ! $conversation->isAiActive()) {
            return false;
        }

        $minutes = max(1, (int) config('ai.owner_push_every_minutes', 15));

        return ! Cache::add('owner-push:'.$conversation->id, true, now()->addMinutes($minutes));
    }
}
