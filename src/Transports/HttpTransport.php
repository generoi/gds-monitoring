<?php

namespace GeneroWP\Monitoring\Transports;

use GeneroWP\Monitoring\Buffer;
use GeneroWP\Monitoring\Config;
use GeneroWP\Monitoring\Event;

/**
 * Outbound HTTP push adapter.
 *
 * Deduplicates events into a local crash-safe Buffer and ships one JSON batch
 * every 5 minutes via WP-Cron so visitor requests never wait on outbound HTTP.
 * Brand-new urgent events (PHP/Acorn fatals) may fast-flush once per 60 s after
 * fastcgi_finish_request() with a 2 s timeout.
 */
final class HttpTransport implements Transport
{
    public const HOOK = 'gds_monitoring_push';

    public const SCHEDULE = 'gds_monitoring_5min';

    public const FAST_FLUSH_COOLDOWN = 60;

    private Buffer $buffer;

    private bool $fastFlushArmed = false;

    /** @var array<string, true> */
    private array $seenInRequest = [];

    public function __construct(?Buffer $buffer = null)
    {
        $this->buffer = $buffer ?? new Buffer;
    }

    public function register(): void
    {
        add_filter('cron_schedules', [$this, 'addSchedule']);
        add_action('init', [$this, 'ensure']);
        add_action(self::HOOK, function (): void {
            $this->flush();
        });
    }

    public function buffer(): Buffer
    {
        return $this->buffer;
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
        if (wp_doing_ajax() || ! Config::isConfigured()) {
            return;
        }

        if (is_main_site() && ! wp_next_scheduled(self::HOOK)) {
            wp_schedule_event(time(), self::SCHEDULE, self::HOOK);
        }
    }

    public function send(Event $event, int $now = 0): void
    {
        if (! Config::isConfigured()) {
            return;
        }

        $now = $now ?: time();
        $written = $this->buffer->record($event, $now);

        if ($written && $event->urgent && ! $this->fastFlushArmed && $this->isNewSignature($event->signature)) {
            $this->fastFlushArmed = true;
            register_shutdown_function([$this, 'fastFlush']);
        }
    }

    /**
     * Ship buffered events after the web response finishes, rate-limited so an
     * error burst never saturates PHP-FPM workers.
     */
    public function fastFlush(): void
    {
        if (! Config::isConfigured() || ! function_exists('fastcgi_finish_request')) {
            return;
        }

        if (! $this->allowFastFlush(time())) {
            return;
        }

        @fastcgi_finish_request();
        $this->flush(timeout: 2);
    }

    /**
     * Drain the local buffer and POST one JSON batch to the configured endpoint.
     */
    public function flush(int $timeout = 10, int $now = 0): bool
    {
        if (! Config::isConfigured()) {
            return false;
        }

        $now = $now ?: time();
        $events = $this->buffer->drain($now);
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
            'events' => array_map(static fn (Event $e): array => $e->toArray(), $events),
        ];

        $body = wp_json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (! is_string($body)) {
            $this->buffer->requeue($events, $now);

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
            $this->buffer->requeue($events, $now);
            do_action('gds/monitoring/push_failed', $response, $events);

            return false;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code >= 200 && $code < 300) {
            return true;
        }

        // Only requeue on transient server/rate-limit errors; permanent 4xx
        // (malformed batch, revoked token, wrong URL) should not loop forever.
        if ($code === 0 || $code === 408 || $code === 429 || $code >= 500) {
            $this->buffer->requeue($events, $now);
        }
        do_action('gds/monitoring/push_failed', $response, $events);

        return false;
    }

    /**
     * O(1) check whether this signature was recently fast-flushed. Uses APCu
     * when available in PHP-FPM (zero disk I/O); otherwise falls back to
     * per-request dedupe plus the 60 s fastFlush cooldown.
     */
    private function isNewSignature(string $signature): bool
    {
        if (isset($this->seenInRequest[$signature])) {
            return false;
        }
        $this->seenInRequest[$signature] = true;

        if (function_exists('apcu_enabled') && apcu_enabled() && function_exists('apcu_add')) {
            return (bool) apcu_add('gds_mon_sig:'.$signature, 1, self::FAST_FLUSH_COOLDOWN);
        }

        return true;
    }

    private function allowFastFlush(int $now): bool
    {
        if (function_exists('apcu_enabled') && apcu_enabled() && function_exists('apcu_add')) {
            return (bool) apcu_add('gds_mon_fast_flush:'.md5($this->buffer->file()), 1, self::FAST_FLUSH_COOLDOWN);
        }

        $stamp = $this->buffer->file().'.flush';
        if (! Config::isPathAllowed($stamp)) {
            return true;
        }
        $mtime = is_file($stamp) ? (int) @filemtime($stamp) : 0;
        if ($mtime > 0 && ($now - $mtime) < self::FAST_FLUSH_COOLDOWN) {
            return false;
        }

        @touch($stamp, $now);

        return true;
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

        $host = Event::currentBlogHost();

        return $host !== '' ? 'https://'.$host : '';
    }
}
