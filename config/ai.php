<?php

return [
    'enabled' => (bool) env('AI_ENABLED', false),
    'url' => env('AI_URL'),
    'secret' => env('AI_SECRET'),
    'timeout' => (int) env('AI_TIMEOUT', 25),
    'max_replies_per_conversation' => (int) env('AI_MAX_REPLIES', 20),
    'history' => (int) env('AI_HISTORY', 20),
];
