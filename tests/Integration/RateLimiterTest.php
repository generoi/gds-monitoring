<?php

namespace GeneroWP\Monitoring\Tests\Integration;

use GeneroWP\Monitoring\Checks\RateLimiter;
use GeneroWP\Monitoring\Tests\Support\TestCase;

class RateLimiterTest extends TestCase
{
    public function test_surge_started_and_routine_surge_ended_are_ignored(): void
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
            'Surge ended: peak 274 requests in 60s, refused 14 requests from 1 IPs over 300s',
            ['peak' => 274, 'refused' => 14, 'ips' => 1, 'surge_for' => 300],
        );
        do_action(
            RateLimiter::HOOK,
            'surge_ended',
            'Surge ended: peak 519 requests in 60s, refused 0 requests from 0 IPs over 300s',
            ['peak' => 519, 'refused' => 0, 'ips' => 0, 'surge_for' => 300],
        );

        $this->assertSame([], $this->lines);
    }

    public function test_visitor_impacting_or_long_surges_are_forwarded(): void
    {
        do_action(
            RateLimiter::HOOK,
            'surge_ended',
            'Surge ended: peak 650 requests in 60s, refused 420 requests from 20 IPs over 300s',
            ['peak' => 650, 'refused' => 420, 'ips' => 20, 'surge_for' => 300],
        );
        do_action(
            RateLimiter::HOOK,
            'surge_ended',
            'Surge ended: peak 310 requests in 60s, refused 50 requests from 3 IPs over 3600s',
            ['peak' => 310, 'refused' => 50, 'ips' => 3, 'surge_for' => 3600],
        );

        $this->assertSame([
            'gds-monitoring: report ratelimit blog 1: Surge ended: peak 650 requests in 60s, refused 420 requests from 20 IPs over 300s',
            'gds-monitoring: report ratelimit blog 1: Surge ended: peak 310 requests in 60s, refused 50 requests from 3 IPs over 3600s',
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
