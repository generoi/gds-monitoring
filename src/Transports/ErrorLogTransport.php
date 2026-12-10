<?php

namespace GeneroWP\Monitoring\Transports;

use GeneroWP\Monitoring\Config;
use GeneroWP\Monitoring\Event;
use GeneroWP\Monitoring\Log;

/**
 * Writes events as single `gds-monitoring:` lines to PHP's error log (via Log),
 * where log-based watchers pick them up. Skips events that PHP or Acorn already
 * wrote to the error log themselves.
 */
final class ErrorLogTransport implements Transport
{
    public function register(): void
    {
        add_action('init', [Log::class, 'flush'], 0);
    }

    public function send(Event $event, int $now = 0): void
    {
        if ($event->alreadyLogged || ! Config::writeErrorLog()) {
            return;
        }

        Log::write($event->toLogLine());
    }
}
