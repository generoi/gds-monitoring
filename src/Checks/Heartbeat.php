<?php

namespace GeneroWP\Monitoring\Checks;

use GeneroWP\Monitoring\Event;
use GeneroWP\Monitoring\Plugin;
use GeneroWP\Monitoring\Throttle;

/**
 * One heartbeat a day, so monitoring can tell a quiet site from one where cron,
 * PHP or this plugin stopped.
 */
final class Heartbeat implements Scheduled
{
    public function perSite(): bool
    {
        return false;
    }

    public function run(int $now): void
    {
        if (Throttle::allow('heartbeat', DAY_IN_SECONDS, $now)) {
            Plugin::emit(Event::create(
                signature: 'heartbeat',
                kind: 'heartbeat',
                source: 'monitoring',
                level: 'info',
                message: 'heartbeat',
                now: $now,
            ), $now);
        }
    }
}
