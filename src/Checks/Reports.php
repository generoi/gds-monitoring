<?php

namespace GeneroWP\Monitoring\Checks;

use GeneroWP\Monitoring\Event;
use GeneroWP\Monitoring\Log;
use GeneroWP\Monitoring\Plugin;
use GeneroWP\Monitoring\Throttle;

/**
 * The one way a problem reaches monitoring. The built-in checks emit through
 * it, and so can any plugin, for what only it can see (an import that failed,
 * an API that refused it):
 *
 *     do_action('gds/monitoring/report', 'plm', 'Failed to sync recipe: timed out');
 *
 * A plugin's report is emitted once per source in 12 h by default, since one
 * run can report an error per item; a third argument names another throttle
 * key, or false emits every one.
 *
 * A fourth argument, true, marks it critical: a visitor's request may not
 * have reached its recipient. It is sent at level `critical` and right away
 * rather than in the next batch, and Genero Tools posts it to Chat on sites
 * that opt in. Everything else is a warning, seen in the daily digest. A
 * site overrides the flag with the `gds/monitoring/report/critical` filter.
 */
final class Reports implements Check
{
    public const HOOK = 'gds/monitoring/report';

    public const THROTTLE = 12 * HOUR_IN_SECONDS;

    public function register(): void
    {
        add_action(self::HOOK, [$this, 'report'], 10, 4);
    }

    /**
     * From another plugin: its message is cleaned and masked like the rest.
     */
    public function report(string $source, string $message, string|false $throttle = '', bool $critical = false): void
    {
        self::write($source, Log::clean($message), $throttle, critical: $critical);
    }

    /**
     * From the built-in checks, which clean what came from outside themselves.
     *
     * @param  string|false  $throttle  a key to emit once per 12 h by, '' for the source, false for every time
     * @param  int  $now  the scheduled run's time; 0 for now
     * @param  bool  $critical  a visitor's request may not have reached its recipient
     */
    public static function write(string $source, string $message, string|false $throttle = '', int $now = 0, bool $critical = false): void
    {
        if (trim($message) === '') {
            return;
        }

        if ($throttle !== false && ! Throttle::allow('report-'.($throttle ?: $source), self::THROTTLE, $now ?: time())) {
            return;
        }

        /**
         * Whether this report is critical, posted to Chat right away. A site
         * changes what counts for it here, e.g. to keep a feed it doesn't
         * rely on out of Chat, or to make one of its own reports critical.
         */
        $critical = (bool) apply_filters('gds/monitoring/report/critical', $critical, $source, $message);

        $blogId = get_current_blog_id();
        $sigKey = is_string($throttle) && $throttle !== ''
            ? sprintf('report:%s:%d:%s', $source, $blogId, $throttle)
            : sprintf('report:%s:%d:%s', $source, $blogId, $message);

        Plugin::emit(Event::create(
            signature: Event::signature($sigKey),
            kind: 'report',
            source: $source,
            level: $critical ? 'critical' : 'warning',
            message: $message,
            now: $now,
            urgent: $critical,
        ), $now);
    }
}
