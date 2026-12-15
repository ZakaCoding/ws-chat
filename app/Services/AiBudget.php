<?php

namespace App\Services;

use Illuminate\Support\Facades\RateLimiter;

/**
 * Counts calls to the AI, not stored replies: a call that fails, is refused or
 * is thrown away still costs. Checked before every call; a spent budget leaves
 * the visitor to Zaka.
 */
class AiBudget
{
    /**
     * Take one call from every budget, or none when any is spent.
     */
    public function take(string $conversationId): bool
    {
        $buckets = [
            'ai-budget:minute' => [(int) config('ai.budget.per_minute', 10), 60],
            'ai-budget:day' => [(int) config('ai.budget.per_day', 400), 86400],
            'ai-budget:conversation:'.$conversationId => [(int) config('ai.budget.per_conversation', 25), 30 * 86400],
        ];

        foreach ($buckets as $key => [$limit]) {
            if (RateLimiter::tooManyAttempts($key, max(0, $limit))) {
                return false;
            }
        }

        foreach ($buckets as $key => [, $decay]) {
            RateLimiter::hit($key, $decay);
        }

        return true;
    }
}
