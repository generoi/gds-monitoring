<?php

namespace GeneroWP\Monitoring\Checks;

use GeneroWP\Monitoring\Event;
use GeneroWP\Monitoring\Log;
use GeneroWP\Monitoring\Plugin;
use GeneroWP\Monitoring\Throttle;

/**
 * Forwards surge and store-error events emitted by `gds-rate-limiter`
 * (`do_action('gds/rate_limiter/event', $event, $message, $context)`) into
 * monitoring as `kind: 'report', source: 'ratelimit'`.
 *
 * No hard dependency on gds-rate-limiter: if it isn't installed, the hook
 * simply never fires.
 */
final class RateLimiter implements Check
{
    public const HOOK = 'gds/rate_limiter/event';

    public const STORE_ERROR_THROTTLE = 12 * HOUR_IN_SECONDS;

    /**
     * Thresholds matching Foreman's SurgeEnd.Hurt(): a surge only warrants an
     * incident when it likely refused real visitors (>= 20 distinct IPs) or
     * lasted at least an hour. Routine low-IP surges are just the rate limiter
     * blocking a scraper, and surge_started is always redundant with surge_ended.
     */
    public const SURGE_HURT_IPS = 20;

    public const SURGE_HURT_SECONDS = HOUR_IN_SECONDS;

    public function register(): void
    {
        add_action(self::HOOK, [$this, 'onEvent'], 10, 3);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function onEvent(string $event, string $message, array $context = []): void
    {
        $clean = Log::clean($message);
        if (trim($clean) === '') {
            return;
        }

        $eventKey = preg_replace('/[^a-z0-9_-]/i', '', $event) ?: 'event';
        if ($eventKey === 'surge_started') {
            return;
        }
        if ($eventKey === 'surge_ended') {
            $ips = (int) ($context['ips'] ?? 0);
            $over = (int) ($context['surge_for'] ?? 0);
            if ($ips < self::SURGE_HURT_IPS && $over < self::SURGE_HURT_SECONDS) {
                return;
            }
        }
        if ($eventKey === 'store_error' && ! Throttle::allow('ratelimit-store-error', self::STORE_ERROR_THROTTLE, time())) {
            return;
        }

        $blogId = get_current_blog_id();
        Plugin::emit(Event::create(
            signature: Event::signature(sprintf('report:ratelimit:%d:%s', $blogId, $eventKey)),
            kind: 'report',
            source: 'ratelimit',
            level: $eventKey === 'store_error' ? 'error' : 'warning',
            message: $clean,
        ));
    }
}
