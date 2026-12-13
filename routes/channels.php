<?php

use App\Broadcasting\ConversationChannel;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('conversation.{conversationId}', ConversationChannel::class, [
    'guards' => ['sanctum', 'web', 'guest'],
]);

Broadcast::channel('operator.inbox', fn (User $user): bool => $user->is_operator, [
    'guards' => ['sanctum'],
]);

Broadcast::channel('work.desk', fn ($guest): array => ['id' => $guest->id, 'name' => $guest->name], [
    'guards' => ['work-desk'],
]);
