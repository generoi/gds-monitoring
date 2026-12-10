<?php

namespace GeneroWP\Monitoring;

/**
 * Outbound push transport for gds-monitoring events.
 *
 * Events are deduplicated in Buffer on local disk and shipped every 5 minutes
 * via WP-Cron so visitor requests never wait on an outbound HTTP call. For a
 * brand-new fatal, an optional rate-limited fast-flush runs after
 * fastcgi_finish_request() with a 2 s timeout so urgent alerts arrive within
 * seconds without blocking browsers or exhausting PHP-FPM workers.
 *
 * @phpstan-import-type Event from Buffer
 */
final class Push
{
    public const HOOK = 'gds_monitoring_push';

    public const SCHEDULE = 'gds_monitoring_5min';

    public const FAST_FLUSH_COOLDOWN = 60;

    private static ?Buffer $buffer = null;

    private static bool $fastFlushArmed = false;

    public function register(): void
    {
        add_filter('cron_schedules', [$this, 'addSchedule']);
        add_action('init', [$this, 'ensure']);
        add_action(self::HOOK, static function (): void {
            self::flush();
        });
    }

    /**
     * @param  array<string, array{interval: int, display: string}>  $schedules
     * @return array<string, array{interval: int, display: string}>
     */
    public function addSchedule(array $schedules): array
    {
        $schedules[self::SCHEDULE] = [
            'interval' => 5 * MINUTE_IN_SECONDS,
            'display' => 'Every 5 minutes (GDS Monitoring)',
        ];

        return $schedules;
    }

    public function ensure(): void
    {
        if (! Config::isConfigured()) {
            return;
        }

        if (is_main_site() && ! wp_next_scheduled(self::HOOK)) {
            wp_schedule_event(time(), self::SCHEDULE, self::HOOK);
        }
    }

    public static function buffer(): Buffer
    {
        return self::$buffer ??= new Buffer;
    }

    public static function setBuffer(?Buffer $buffer): void
    {
        self::$buffer = $buffer;
        self::$fastFlushArmed = false;
    }

    /**
     * Record a structured monitoring event for outbound delivery.
     *
     * @param  Event  $event
     */
    public static function record(array $event, bool $urgent = false, int $now = 0): void
    {
        /**
         * Observe or suppress a structured event before buffering; tests capture
         * events here without needing an ingest endpoint configured.
         *
         * @param  bool  $send
         * @param  Event  $event
         */
        if (! apply_filters('gds/monitoring/event', true, $event)) {
            return;
        }

        if (! Config::isConfigured()) {
            return;
        }

        $now = $now ?: time();
        $isNew = self::buffer()->record($event, $now);

        if ($urgent && $isNew && ! self::$fastFlushArmed) {
            self::$fastFlushArmed = true;
            register_shutdown_function([self::class, 'fastFlush']);
        }
    }

    /**
     * Build an event array with common site/time defaults populated.
     *
     * @param  array{
     *     signature: string,
     *     kind: string,
     *     source: string,
     *     level: string,
     *     message: string,
     *     file?: string,
     *     line?: int,
     *     trace?: list<string>,
     * }  $data
     * @return Event
     */
    public static function event(array $data, int $now = 0): array
    {
        $ts = gmdate('Y-m-d\TH:i:s\Z', $now ?: time());

        $event = [
            'signature' => $data['signature'],
            'kind' => $data['kind'],
            'source' => $data['source'],
            'level' => $data['level'],
            'blog_id' => self::blogId(),
            'blog_host' => self::blogHost(),
            'message' => $data['message'],
            'count' => 1,
            'first_seen' => $ts,
            'last_seen' => $ts,
        ];

        if (isset($data['file']) && $data['file'] !== '') {
            $event['file'] = $data['file'];
        }
        if (isset($data['line']) && $data['line'] > 0) {
            $event['line'] = $data['line'];
        }
        if (isset($data['trace']) && $data['trace'] !== []) {
            $event['trace'] = $data['trace'];
        }

        return $event;
    }

    /**
     * Ship buffered events immediately after the HTTP response finishes,
     * rate-limited so a burst of new errors never hammers PHP-FPM workers.
     */
    public static function fastFlush(): void
    {
        if (! Config::isConfigured()) {
            return;
        }

        // Only push inline when the web response can be closed first;
        // otherwise wait for the 5-minute cron flush.
        if (! function_exists('fastcgi_finish_request')) {
            return;
        }

        if (! self::allowFastFlush(time())) {
            return;
        }

        @fastcgi_finish_request();
        self::flush(timeout: 2);
    }

    /**
     * Drain the local buffer and POST one batch to the configured endpoint.
     */
    public static function flush(int $timeout = 10, int $now = 0): bool
    {
        if (! Config::isConfigured()) {
            return false;
        }

        $now = $now ?: time();
        $events = self::buffer()->drain($now);
        if ($events === []) {
            return true;
        }

        $siteUrl = self::siteUrl();
        $host = (string) parse_url($siteUrl, PHP_URL_HOST);

        $payload = [
            'schema_version' => Config::SCHEMA_VERSION,
            'plugin_version' => Config::VERSION,
            'site_url' => $siteUrl,
            'host' => $host,
            'environment' => Config::environment(),
            'sent_at' => gmdate('Y-m-d\TH:i:s\Z', $now),
            'events' => $events,
        ];

        $body = wp_json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (! is_string($body)) {
            self::buffer()->requeue($events, $now);

            return false;
        }

        $args = [
            'timeout' => $timeout,
            'redirection' => 0,
            'headers' => [
                'Content-Type' => 'application/json; charset=utf-8',
                'Authorization' => 'Bearer '.Config::token(),
                'X-GDS-Monitoring-Version' => (string) Config::SCHEMA_VERSION,
            ],
            'body' => $body,
        ];

        /**
         * Filter wp_remote_post arguments before delivering a monitoring batch.
         *
         * @param  array<string, mixed>  $args
         * @param  array<string, mixed>  $payload
         */
        $args = apply_filters('gds/monitoring/http_args', $args, $payload);

        $response = wp_remote_post(Config::endpoint(), $args);
        if (is_wp_error($response)) {
            self::buffer()->requeue($events, $now);
            do_action('gds/monitoring/push_failed', $response, $events);

            return false;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code >= 200 && $code < 300) {
            return true;
        }

        self::buffer()->requeue($events, $now);
        do_action('gds/monitoring/push_failed', $response, $events);

        return false;
    }

    /**
     * Normalize a string into a stable grouping signature (strips release
     * directories, Kinsta paths, hex IDs, and numbers) and hash it.
     */
    public static function signature(string $raw): string
    {
        $s = (string) preg_replace('#/www/[^/\s]+/#', '/www/*/', $raw);
        $s = (string) preg_replace('#/releases/[^/\s]+/#', '/releases/*/', $s);
        $s = (string) preg_replace('/\b[0-9a-f]{8,}\b/i', 'H', $s);
        $s = (string) preg_replace('/\d+/', 'N', $s);

        return substr(hash('sha256', trim($s)), 0, 16);
    }

    /**
     * File-based cooldown for fastFlush() so it works without DB/Redis.
     */
    private static function allowFastFlush(int $now): bool
    {
        $stamp = self::buffer()->file().'.flush';
        $mtime = is_file($stamp) ? (int) @filemtime($stamp) : 0;
        if ($mtime > 0 && ($now - $mtime) < self::FAST_FLUSH_COOLDOWN) {
            return false;
        }

        @touch($stamp, $now);

        return true;
    }

    private static function blogId(): int
    {
        return function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 1;
    }

    /**
     * Current site's host; falls back to HTTP_HOST / WP_HOME when DB is down.
     */
    public static function blogHost(): string
    {
        if (function_exists('home_url')) {
            try {
                $host = parse_url(home_url(), PHP_URL_HOST);
                if (is_string($host) && $host !== '') {
                    return strtolower($host);
                }
            } catch (\Throwable) {
            }
        }

        $fallback = Config::fallbackHomeUrl();
        if ($fallback !== '') {
            $host = parse_url($fallback, PHP_URL_HOST);
            if (is_string($host) && $host !== '') {
                return strtolower($host);
            }
        }

        if (isset($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST'])) {
            $host = strtolower(trim(explode(':', $_SERVER['HTTP_HOST'])[0]));
            if ($host !== '' && preg_match('/^[a-z0-9.-]+$/', $host) === 1) {
                return $host;
            }
        }

        return '';
    }

    private static function siteUrl(): string
    {
        if (function_exists('network_home_url')) {
            try {
                $url = network_home_url();
                if ($url !== '') {
                    return rtrim($url, '/');
                }
            } catch (\Throwable) {
            }
        }

        $fallback = Config::fallbackHomeUrl();
        if ($fallback !== '') {
            return $fallback;
        }

        $host = self::blogHost();

        return $host !== '' ? 'https://'.$host : '';
    }
}
