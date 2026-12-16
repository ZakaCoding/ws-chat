<?php

return [
    'enabled' => (bool) env('AI_ENABLED', false),
    'url' => env('AI_URL'),
    'secret' => env('AI_SECRET'),
    'timeout' => (int) env('AI_TIMEOUT', 25),
    'max_replies_per_conversation' => (int) env('AI_MAX_REPLIES', 20),
    'history' => (int) env('AI_HISTORY', 12),

    // Characters of history sent with each call (newest first), and the most
    // any one message contributes.
    'history_chars' => (int) env('AI_HISTORY_CHARS', 8000),
    'message_chars' => (int) env('AI_MESSAGE_CHARS', 1500),

    // While the AI answers a conversation, Zaka gets a push for its first
    // guest message, then at most one per this many minutes.
    'owner_push_every_minutes' => (int) env('AI_OWNER_PUSH_EVERY_MINUTES', 15),

    // A visitor's message in an AI conversation, like an old tweet.
    'guest_message_max' => (int) env('AI_GUEST_MESSAGE_MAX', 280),

    // Calls to the AI (attempts, not replies) across all conversations, and
    // per conversation.
    'budget' => [
        'per_minute' => (int) env('AI_BUDGET_PER_MINUTE', 10),
        'per_day' => (int) env('AI_BUDGET_PER_DAY', 400),
        'per_conversation' => (int) env('AI_BUDGET_PER_CONVERSATION', 25),
    ],

    // Visitor limits for AI conversations, counted per client network (an
    // IPv4 address or an IPv6 /64).
    'limits' => [
        'messages_per_minute' => (int) env('AI_MESSAGES_PER_MINUTE', 6),
        'messages_per_day_per_network' => (int) env('AI_MESSAGES_PER_DAY', 60),
        'conversations_per_day_per_network' => (int) env('AI_CONVERSATIONS_PER_DAY', 20),
    ],

    // Turnstile on AI conversations: without a valid token a conversation is
    // still created, but without the AI. The Worker holds the secret.
    'turnstile' => [
        'enabled' => (bool) env('AI_TURNSTILE', false),
        'url' => env('AI_TURNSTILE_URL'),
    ],
];
