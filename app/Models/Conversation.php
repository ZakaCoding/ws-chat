<?php

namespace App\Models;

use App\ConversationStatus;
use App\ParticipantType;
use Database\Factories\ConversationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['status', 'last_message_at', 'contact_email', 'ai_enabled', 'ai_paused_at'])]
class Conversation extends Model
{
    /** @use HasFactory<ConversationFactory> */
    use HasFactory, HasUlids;

    public function participants(): HasMany
    {
        return $this->hasMany(Participant::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /**
     * Messages written by the AI first responder.
     */
    public function assistantMessages(): HasMany
    {
        return $this->messages()->whereHas(
            'participant',
            fn (Builder $query) => $query->where('type', ParticipantType::Assistant),
        );
    }

    /**
     * Whether the AI first responder may still answer the visitor in this conversation.
     */
    public function isAiActive(): bool
    {
        if (! config('ai.enabled') || ! $this->ai_enabled || $this->ai_paused_at !== null) {
            return false;
        }

        if ($this->status !== ConversationStatus::Open) {
            return false;
        }

        $assistantReplies = array_key_exists('assistant_messages_count', $this->attributes)
            ? (int) $this->attributes['assistant_messages_count']
            : $this->assistantMessages()->count();

        return $assistantReplies < (int) config('ai.max_replies_per_conversation', 20);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ConversationStatus::class,
            'last_message_at' => 'datetime',
            'contact_email' => 'encrypted',
            'ai_enabled' => 'boolean',
            'ai_paused_at' => 'datetime',
        ];
    }
}
