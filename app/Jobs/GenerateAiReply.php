<?php

namespace App\Jobs;

use App\Events\AssistantTyping;
use App\Models\Conversation;
use App\Models\Message;
use App\ParticipantType;
use App\Services\AiBudget;
use App\Services\MessageService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class GenerateAiReply implements ShouldQueue
{
    use Queueable;

    private const MAX_REPLY_LENGTH = 4096;

    /**
     * No retries: if the AI cannot answer, the visitor simply waits for the human.
     */
    public int $tries = 1;

    public int $timeout = 50;

    public bool $failOnTimeout = true;

    public function __construct(public string $messageId)
    {
        // Its own queue and worker: a slow model must not hold up push
        // notifications to Zaka.
        $this->onQueue('ai');
    }

    public function handle(MessageService $messages, AiBudget $budget): void
    {
        $message = Message::query()->with(['participant', 'conversation'])->find($this->messageId);
        if ($message === null || $message->participant->type !== ParticipantType::Guest) {
            return;
        }

        $conversation = $message->conversation;
        if (! $conversation->isAiActive() || $this->newerGuestMessageExists($message)) {
            return;
        }

        if (blank(config('ai.url'))) {
            Log::warning('AI first responder is enabled but AI_URL is not set.', ['conversation_id' => $conversation->id]);

            return;
        }

        if (! $budget->take($conversation->id)) {
            Log::info('AI first responder budget spent; leaving the visitor to Zaka.', ['conversation_id' => $conversation->id]);
            DispatchMessageNotifications::dispatch($message->id, true);

            return;
        }

        $this->broadcastTyping($conversation->id, true);
        $stored = false;

        try {
            $reply = $this->requestReply($conversation);
            if ($reply === null) {
                // No answer from the AI: make sure Zaka hears about this one.
                DispatchMessageNotifications::dispatch($message->id, true);

                return;
            }

            $stored = DB::transaction(function () use ($conversation, $message, $messages, $reply): bool {
                $lockedConversation = Conversation::query()->lockForUpdate()->find($conversation->id);
                if ($lockedConversation === null || ! $lockedConversation->isAiActive() || $this->newerGuestMessageExists($message)) {
                    return false;
                }

                $messages->createForAssistant($lockedConversation, $reply);

                return true;
            });
        } finally {
            if (! $stored) {
                $this->broadcastTyping($conversation->id, false);
            }
        }
    }

    private function newerGuestMessageExists(Message $message): bool
    {
        return Message::query()
            ->where('conversation_id', $message->conversation_id)
            ->where('id', '>', $message->id)
            ->whereHas('participant', fn (Builder $query) => $query->where('type', ParticipantType::Guest))
            ->exists();
    }

    /**
     * Ask the AI service for a reply. Returns null (and logs why) when there is nothing usable.
     */
    private function requestReply(Conversation $conversation): ?string
    {
        $history = Message::query()
            ->with('participant')
            ->where('conversation_id', $conversation->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(max(1, (int) config('ai.history', 12)))
            ->get();

        // Newest first, each message cut to message_chars, until history_chars
        // is used up; the newest always goes.
        $budget = max(1, (int) config('ai.history_chars', 8000));
        $each = max(1, (int) config('ai.message_chars', 1500));
        $kept = [];
        foreach ($history as $item) {
            $body = mb_substr($item->body, 0, $each);
            if ($kept !== [] && $budget - mb_strlen($body) < 0) {
                break;
            }
            $budget -= mb_strlen($body);
            $kept[] = [
                'role' => match ($item->participant->type) {
                    ParticipantType::Guest => 'visitor',
                    ParticipantType::Assistant => 'assistant',
                    ParticipantType::Operator => 'zaka',
                },
                'body' => $body,
            ];
        }
        $history = array_reverse($kept);

        $context = ['conversation_id' => $conversation->id];

        try {
            $response = Http::timeout($this->httpTimeout())
                ->acceptJson()
                ->withToken((string) config('ai.secret'))
                ->post((string) config('ai.url'), [
                    'conversation_id' => $conversation->id,
                    'messages' => $history,
                    // The last reply Zaka's AI may send here signs off with a joke.
                    'last' => $conversation->assistantMessages()->count() + 1 >= (int) config('ai.max_replies_per_conversation', 20),
                ]);
        } catch (ConnectionException $exception) {
            Log::warning('AI first responder request failed.', $context + ['error' => $exception::class]);

            return null;
        }

        if (! $response->successful()) {
            Log::warning('AI first responder returned an error.', $context + ['status' => $response->status()]);

            return null;
        }

        $reply = $response->json('reply');
        $reply = is_string($reply) ? trim($reply) : '';
        if ($reply === '') {
            Log::warning('AI first responder returned an empty reply.', $context);

            return null;
        }

        return rtrim(mb_substr($reply, 0, self::MAX_REPLY_LENGTH));
    }

    /**
     * Keep the HTTP timeout safely below the job timeout.
     */
    private function httpTimeout(): int
    {
        return min(max(1, (int) config('ai.timeout', 25)), $this->timeout - 10);
    }

    private function broadcastTyping(string $conversationId, bool $typing): void
    {
        try {
            AssistantTyping::dispatch($conversationId, $typing);
        } catch (Throwable $exception) {
            Log::warning('AI first responder typing broadcast failed.', ['conversation_id' => $conversationId, 'error' => $exception::class]);
        }
    }
}
