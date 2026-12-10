<?php

namespace GeneroWP\Monitoring;

/**
 * Local, bounded, crash-safe Event buffer backed by a single JSON file with
 * flock(). Deduplicates identical events by signature so an error storm
 * collapses into a counter increment instead of flooding disk or HTTP workers,
 * and still works when MySQL or Redis is unreachable.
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
     * Merge an Event into the buffer by signature. Returns true when this
     * signature was not already waiting in the buffer.
     */
    public function record(Event $event, int $now = 0): bool
    {
        $now = $now ?: time();
        $isNew = false;

        $this->withLock(function (array $buckets) use ($event, $now, &$isNew): array {
            $buckets = self::prune($buckets, $now);
            $sig = $event->signature;

            if (isset($buckets[$sig])) {
                $buckets[$sig] = $buckets[$sig]->merge($event);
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
     * Put events back into the buffer after a failed delivery, merging with any
     * new occurrences recorded while the request was in flight.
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
                $sig = $event->signature;
                $buckets[$sig] = isset($buckets[$sig])
                    ? $event->merge($buckets[$sig])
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
                $serialized = array_map(static fn (Event $e): array => $e->toArray(), $next);
                $encoded = json_encode($serialized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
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
            if (! is_string($key) || ! is_array($row)) {
                continue;
            }
            $event = Event::fromArray($row);
            if ($event !== null) {
                $out[$key] = $event;
            }
        }

        return $out;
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
            static fn (Event $event): bool => strcmp($event->lastSeen, $cutoff) >= 0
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

        uasort($buckets, static fn (Event $a, Event $b): int => strcmp($a->lastSeen, $b->lastSeen));

        return array_slice($buckets, -self::MAX_BUCKETS, null, true);
    }
}
