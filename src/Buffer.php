<?php

namespace GeneroWP\Monitoring;

/**
 * Local, bounded, crash-safe event buffer backed by a single JSON file with
 * flock(). Deduplicates identical events by signature so an error storm
 * collapses into a counter increment instead of flooding disk or HTTP workers,
 * and still works when MySQL or Redis is unreachable.
 *
 * @phpstan-type Event array{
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
final class Buffer
{
    public const MAX_BUCKETS = 100;

    public const MAX_AGE = 24 * 3600;

    private ?string $path;

    public function __construct(?string $path = null)
    {
        $this->path = $path;
    }

    /**
     * Merge an event into the buffer by signature. Returns true when this
     * signature was not already waiting in the buffer (a brand-new event in
     * this window).
     *
     * @param  Event  $event
     */
    public function record(array $event, int $now = 0): bool
    {
        $now = $now ?: time();
        $isNew = false;

        $this->withLock(function (array $buckets) use ($event, $now, &$isNew): array {
            $buckets = self::prune($buckets, $now);
            $sig = $event['signature'];

            if (isset($buckets[$sig])) {
                $buckets[$sig] = self::merge($buckets[$sig], $event);
            } else {
                $isNew = true;
                $buckets[$sig] = $event;
            }

            return self::cap($buckets);
        });

        return $isNew;
    }

    /**
     * Atomically take all pending events and clear the buffer.
     *
     * @return list<Event>
     */
    public function drain(int $now = 0): array
    {
        $now = $now ?: time();
        $drained = [];

        $this->withLock(function (array $buckets) use ($now, &$drained): array {
            $drained = array_values(self::prune($buckets, $now));

            return [];
        });

        return $drained;
    }

    /**
     * Put events back into the buffer after a failed push, merging with any
     * new occurrences recorded while the HTTP request was in flight.
     *
     * @param  list<Event>  $events
     */
    public function requeue(array $events, int $now = 0): void
    {
        if ($events === []) {
            return;
        }

        $now = $now ?: time();

        $this->withLock(function (array $buckets) use ($events, $now): array {
            $buckets = self::prune($buckets, $now);

            foreach ($events as $event) {
                $sig = $event['signature'];
                $buckets[$sig] = isset($buckets[$sig])
                    ? self::merge($event, $buckets[$sig])
                    : $event;
            }

            return self::cap($buckets);
        });
    }

    /**
     * Read pending events without clearing them.
     *
     * @return list<Event>
     */
    public function peek(int $now = 0): array
    {
        $now = $now ?: time();
        $result = [];

        $this->withLock(function (array $buckets) use ($now, &$result): array {
            $result = array_values(self::prune($buckets, $now));

            return $buckets;
        }, write: false);

        return $result;
    }

    public function clear(): void
    {
        $path = $this->file();
        if (is_file($path)) {
            @unlink($path);
        }
    }

    public function file(): string
    {
        return $this->path ?? Config::bufferFile();
    }

    /**
     * @param  callable(array<string, Event>): array<string, Event>  $fn
     */
    private function withLock(callable $fn, bool $write = true): void
    {
        $path = $this->file();
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
            return;
        }

        $fp = @fopen($path, $write ? 'c+' : 'r');
        if ($fp === false) {
            return;
        }

        try {
            $mode = $write ? LOCK_EX : LOCK_SH;
            if (! @flock($fp, $mode)) {
                return;
            }

            $raw = stream_get_contents($fp);
            $buckets = self::decode(is_string($raw) ? $raw : '');
            $next = $fn($buckets);

            if ($write) {
                $encoded = json_encode($next, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                if (is_string($encoded)) {
                    rewind($fp);
                    ftruncate($fp, 0);
                    fwrite($fp, $encoded);
                    fflush($fp);
                }
            }
        } finally {
            @flock($fp, LOCK_UN);
            @fclose($fp);
        }
    }

    /**
     * @return array<string, Event>
     */
    private static function decode(string $raw): array
    {
        if (trim($raw) === '') {
            return [];
        }

        $data = json_decode($raw, true);
        if (! is_array($data)) {
            return [];
        }

        $out = [];
        foreach ($data as $key => $row) {
            if (is_string($key) && is_array($row) && isset($row['signature'], $row['count'], $row['first_seen'], $row['last_seen'])) {
                /** @var Event $row */
                $out[$key] = $row;
            }
        }

        return $out;
    }

    /**
     * @param  Event  $existing
     * @param  Event  $incoming
     * @return Event
     */
    private static function merge(array $existing, array $incoming): array
    {
        $merged = $incoming;
        $merged['count'] = $existing['count'] + $incoming['count'];
        $merged['first_seen'] = strcmp($existing['first_seen'], $incoming['first_seen']) <= 0
            ? $existing['first_seen']
            : $incoming['first_seen'];
        $merged['last_seen'] = strcmp($existing['last_seen'], $incoming['last_seen']) >= 0
            ? $existing['last_seen']
            : $incoming['last_seen'];

        return $merged;
    }

    /**
     * @param  array<string, Event>  $buckets
     * @return array<string, Event>
     */
    private static function prune(array $buckets, int $now): array
    {
        $cutoff = gmdate('Y-m-d\TH:i:s\Z', $now - self::MAX_AGE);

        return array_filter(
            $buckets,
            static fn (array $event): bool => strcmp($event['last_seen'], $cutoff) >= 0
        );
    }

    /**
     * @param  array<string, Event>  $buckets
     * @return array<string, Event>
     */
    private static function cap(array $buckets): array
    {
        if (count($buckets) <= self::MAX_BUCKETS) {
            return $buckets;
        }

        uasort($buckets, static fn (array $a, array $b): int => strcmp($a['last_seen'], $b['last_seen']));

        return array_slice($buckets, -self::MAX_BUCKETS, null, true);
    }
}
