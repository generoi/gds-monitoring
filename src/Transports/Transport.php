<?php

namespace GeneroWP\Monitoring\Transports;

use GeneroWP\Monitoring\Event;

/**
 * A destination for monitoring events (PHP error_log, outbound HTTP push, or a
 * custom adapter registered via the `gds/monitoring/transports` filter).
 */
interface Transport
{
    public function register(): void;

    public function send(Event $event, int $now = 0): void;
}
