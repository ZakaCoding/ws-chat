<?php

namespace Tests\Unit;

use Illuminate\Cache\RateLimiter;
use Tests\TestCase;

class ReverbConfigTest extends TestCase
{
    /**
     * Env values are strings; Reverb's limiter passes decay_seconds to Carbon,
     * which rejects strings. A TypeError there becomes "4200 Invalid message
     * format" for every client message (seen in production, 7 Dec 2026).
     */
    public function test_rate_limit_values_are_integers_usable_by_the_limiter(): void
    {
        putenv('REVERB_APP_RATE_LIMIT_MAX_ATTEMPTS=60');
        putenv('REVERB_APP_RATE_LIMIT_DECAY_SECONDS=60');
        putenv('REVERB_APP_RATE_LIMITING_ENABLED=true');
        putenv('REVERB_APP_MAX_CONNECTIONS=200');

        try {
            $app = (require base_path('config/reverb.php'))['apps']['apps'][0];
        } finally {
            foreach (['REVERB_APP_RATE_LIMIT_MAX_ATTEMPTS', 'REVERB_APP_RATE_LIMIT_DECAY_SECONDS', 'REVERB_APP_RATE_LIMITING_ENABLED', 'REVERB_APP_MAX_CONNECTIONS'] as $name) {
                putenv($name);
            }
        }

        $limits = $app['rate_limiting'];
        $this->assertTrue($limits['enabled']);
        $this->assertSame(60, $limits['max_attempts']);
        $this->assertSame(60, $limits['decay_seconds']);
        $this->assertSame(200, $app['max_connections']);

        $limiter = new RateLimiter(app('cache')->store('array'));
        $this->assertFalse($limiter->tooManyAttempts('k', $limits['max_attempts']));
        $limiter->increment('k', $limits['decay_seconds']);
        $this->assertSame(1, $limiter->attempts('k'));
    }
}
