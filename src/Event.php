<?php

namespace GeneroWP\Monitoring;

/**
 * A single monitoring event emitted by any check and delivered by each
 * configured Transport (PHP error_log, outbound HTTP push, or a custom one).
 *
 * @phpstan-type EventArray array{
 *     signature: string,
 *     kind: string,
 *     source: string,
 *     level: string,
 *     blog_id: int,
 *     blog_host: string,
 *     message: string,
 *     file?: string,
 *     line?: int,
 *     trace?: list<string>,
 *     count: int,
 *     first_seen: string,
 *     last_seen: string,
 * }
 */
final class Event
{
    /**
     * @param  list<string>  $trace
     */
    public function __construct(
        public readonly string $signature,
        public readonly string $kind,
        public readonly string $source,
        public readonly string $level,
        public readonly string $message,
        public readonly int $blogId,
        public readonly string $blogHost,
        public readonly string $firstSeen,
        public readonly string $lastSeen,
        public readonly int $count = 1,
        public readonly string $file = '',
        public readonly int $line = 0,
        public readonly array $trace = [],
        public readonly bool $urgent = false,
        public readonly bool $alreadyLogged = false,
    ) {}

    /**
     * Build a new Event with current site and timestamp defaults populated.
     *
     * @param  list<string>  $trace
     */
    public static function create(
        string $signature,
        string $kind,
        string $source,
        string $level,
        string $message,
        int $now = 0,
        string $file = '',
        int $line = 0,
        array $trace = [],
        bool $urgent = false,
        bool $alreadyLogged = false,
    ): self {
        $ts = gmdate('Y-m-d\TH:i:s\Z', $now ?: time());

        return new self(
            signature: $signature,
            kind: $kind,
            source: $source,
            level: $level,
            message: $message,
            blogId: self::currentBlogId(),
            blogHost: self::currentBlogHost(),
            firstSeen: $ts,
            lastSeen: $ts,
            count: 1,
            file: $file,
            line: $line,
            trace: $trace,
            urgent: $urgent,
            alreadyLogged: $alreadyLogged,
        );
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
     * Render the single-line error_log format (without Log::PREFIX).
     */
    public function toLogLine(): string
    {
        if ($this->kind === 'heartbeat') {
            return 'heartbeat';
        }

        return sprintf('report %s blog %d: %s', $this->source, $this->blogId, $this->message);
    }

    /**
     * Merge another occurrence of the same signature into a combined Event.
     */
    public function merge(self $incoming): self
    {
        return new self(
            signature: $incoming->signature,
            kind: $incoming->kind,
            source: $incoming->source,
            level: $incoming->level,
            message: $incoming->message,
            blogId: $incoming->blogId,
            blogHost: $incoming->blogHost,
            firstSeen: strcmp($this->firstSeen, $incoming->firstSeen) <= 0 ? $this->firstSeen : $incoming->firstSeen,
            lastSeen: strcmp($this->lastSeen, $incoming->lastSeen) >= 0 ? $this->lastSeen : $incoming->lastSeen,
            count: $this->count + $incoming->count,
            file: $incoming->file,
            line: $incoming->line,
            trace: $incoming->trace,
            urgent: $this->urgent || $incoming->urgent,
            alreadyLogged: $this->alreadyLogged && $incoming->alreadyLogged,
        );
    }

    /**
     * @return EventArray
     */
    public function toArray(): array
    {
        $data = [
            'signature' => $this->signature,
            'kind' => $this->kind,
            'source' => $this->source,
            'level' => $this->level,
            'blog_id' => $this->blogId,
            'blog_host' => $this->blogHost,
            'message' => $this->message,
            'count' => $this->count,
            'first_seen' => $this->firstSeen,
            'last_seen' => $this->lastSeen,
        ];

        if ($this->file !== '') {
            $data['file'] = $this->file;
        }
        if ($this->line > 0) {
            $data['line'] = $this->line;
        }
        if ($this->trace !== []) {
            $data['trace'] = $this->trace;
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        if (
            ! isset($data['signature'], $data['kind'], $data['source'], $data['level'], $data['message'], $data['count'], $data['first_seen'], $data['last_seen'])
            || ! is_string($data['signature'])
            || ! is_string($data['kind'])
            || ! is_string($data['source'])
            || ! is_string($data['level'])
            || ! is_string($data['message'])
            || ! is_int($data['count'])
            || ! is_string($data['first_seen'])
            || ! is_string($data['last_seen'])
        ) {
            return null;
        }

        $trace = [];
        if (isset($data['trace']) && is_array($data['trace'])) {
            foreach ($data['trace'] as $frame) {
                if (is_string($frame)) {
                    $trace[] = $frame;
                }
            }
        }

        return new self(
            signature: $data['signature'],
            kind: $data['kind'],
            source: $data['source'],
            level: $data['level'],
            message: $data['message'],
            blogId: isset($data['blog_id']) && is_int($data['blog_id']) ? $data['blog_id'] : 1,
            blogHost: isset($data['blog_host']) && is_string($data['blog_host']) ? $data['blog_host'] : '',
            firstSeen: $data['first_seen'],
            lastSeen: $data['last_seen'],
            count: $data['count'],
            file: isset($data['file']) && is_string($data['file']) ? $data['file'] : '',
            line: isset($data['line']) && is_int($data['line']) ? $data['line'] : 0,
            trace: $trace,
        );
    }

    private static function currentBlogId(): int
    {
        return function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 1;
    }

    /**
     * Current site's host; falls back to WP_HOME / HTTP_HOST when DB is down.
     */
    public static function currentBlogHost(): string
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
}
