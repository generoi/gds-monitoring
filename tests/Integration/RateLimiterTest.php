<?php

namespace GeneroWP\Monitoring\Tests\Integration;

use GeneroWP\Monitoring\Checks\RateLimiter;
use GeneroWP\Monitoring\Tests\Support\TestCase;

class RateLimiterTest extends TestCase
{
    public function test_surge_events_are_forwarded_without_12h_throttling(): void
    {
        do_action(
            RateLimiter::HOOK,
            'surge_started',
            'Surge: 600 requests in 60s over the site limit of 500; each IP gets 10 a window for 300s',
            ['requests' => 600, 'site_limit' => 500],
        );
        do_action(
            RateLimiter::HOOK,
            'surge_ended',
            'Surge ended: peak 650 requests in 60s, refused 42 requests from 8 IPs over 300s',
            ['peak' => 650, 'refused' => 42, 'ips' => 8],
        );

        $this->assertSame([
            'gds-monitoring: report ratelimit blog 1: Surge: 600 requests in 60s over the site limit of 500; each IP gets 10 a window for 300s',
            'gds-monitoring: report ratelimit blog 1: Surge ended: peak 650 requests in 60s, refused 42 requests from 8 IPs over 300s',
        ], $this->lines);
    }

    public function test_store_error_is_throttled_to_once_per_12_hours(): void
    {
        do_action(RateLimiter::HOOK, 'store_error', 'Store error: redis down', ['error' => 'redis down']);
        do_action(RateLimiter::HOOK, 'store_error', 'Store error: redis still down', ['error' => 'redis still down']);

        $this->assertSame([
            'gds-monitoring: report ratelimit blog 1: Store error: redis down',
        ], $this->lines);
    }
}
