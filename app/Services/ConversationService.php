<?php

namespace App\Services;

use App\ConversationStatus;
use App\Models\Conversation;
use App\Models\Participant;
use App\ParticipantType;
use Illuminate\Support\Facades\DB;

class ConversationService
{
    /**
     * @return array{conversation: Conversation, token: string}
     */
    public function createForGuest(bool $aiEnabled = false): array
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        $conversation = DB::transaction(function () use ($token, $aiEnabled): Conversation {
            $conversation = Conversation::query()->create([
                'status' => ConversationStatus::Open,
                'ai_enabled' => $aiEnabled,
            ]);

            Participant::query()->create([
                'conversation_id' => $conversation->id,
                'type' => ParticipantType::Guest,
                'name' => null,
                'token_hash' => hash('sha256', $token),
            ]);

            return $conversation;
        });

        return ['conversation' => $conversation, 'token' => $token];
    }

    /**
     * Change the status and/or pause or resume the AI first responder.
     *
     * Pausing only applies to conversations that were created with the AI enabled.
     */
    public function update(Conversation $conversation, ?ConversationStatus $status = null, ?bool $aiPaused = null): Conversation
    {
        return DB::transaction(function () use ($conversation, $status, $aiPaused): Conversation {
            $lockedConversation = Conversation::query()
                ->lockForUpdate()
                ->findOrFail($conversation->id);

            if ($status !== null) {
                $lockedConversation->status = $status;
            }

            if ($aiPaused !== null && $lockedConversation->ai_enabled) {
                $lockedConversation->ai_paused_at = $aiPaused
                    ? ($lockedConversation->ai_paused_at ?? now())
                    : null;
            }

            $lockedConversation->save();

            return $lockedConversation;
        });
    }
}
