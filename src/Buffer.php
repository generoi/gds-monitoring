<?php

namespace GeneroWP\Monitoring;

/**
 * Local, bounded, crash-safe Event buffer backed by an append-only NDJSON file.
 *
 * Writes are a single O_APPEND (`FILE_APPEND | LOCK_EX`) with zero reads or
 * re-encoding, capped at MAX_BYTES so an error storm can never stall workers or
 * fill disk. drain() atomically renames the file to a private draining path and
 * deduplicates events by signature in memory with zero lock contention against
 * incoming requests.
 */
final class Buffer
{
    public const MAX_BUCKETS = 100;

    public const MAX_BYTES = 262144; // 256 KB storm cap

    public const MAX_AGE = 24 * 3600;

    private ?string $path;

    public function __construct(?string $path = null)
    {
        $this->path = $path;
    }

    /**
     * Append one Event line to the buffer. Returns false if the buffer has hit
     * MAX_BYTES (storm cap) or could not be written.
     */
    public function record(Event $event, int $now = 0): bool
    {
        $path = $this->file();
        if (! self::ensureDir($path)) {
            return false;
        }

        clearstatcache(true, $path);
        if (is_file($path) && (int) @filesize($path) >= self::MAX_BYTES) {
            return false;
        }

        $encoded = json_encode($event->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (! is_string($encoded)) {
            return false;
        }

        return @file_put_contents($path, $encoded."\n", FILE_APPEND | LOCK_EX) !== false;
    }

    /**
     * Atomically swap out the buffer file via rename() and return deduplicated,
     * pruned Events without holding a lock during parsing or HTTP delivery.
     *
     * @return list<Event>
     */
    public function drain(int $now = 0): array
    {
        $path = $this->file();
        if (! Config::isPathAllowed($path)) {
            return [];
        }
        clearstatcache(true, $path);
        if (! is_file($path)) {
            return [];
        }

        // Avoid getmypid(): Kinsta containers include getmypid in disable_functions.
        $draining = $path.'.drain.'.bin2hex(random_bytes(8));
        if (! @rename($path, $draining)) {
            return [];
        }

        try {
            return $this->readCollapsed($draining, $now ?: time());
        } finally {
            @unlink($draining);
        }
    }

    /**
     * Append failed-to-deliver Events back to the buffer (already collapsed),
     * dropping stale rows and respecting MAX_BYTES.
     *
     * @param  list<Event>  $events
     */
    public function requeue(array $events, int $now = 0): void
    {
        if ($events === []) {
            return;
        }

        $path = $this->file();
        if (! self::ensureDir($path)) {
            return;
        }

        $now = $now ?: time();
        $buckets = [];
        foreach ($events as $event) {
            $sig = $event->signature;
            $buckets[$sig] = isset($buckets[$sig]) ? $buckets[$sig]->merge($event) : $event;
        }
        $buckets = self::cap(self::prune($buckets, $now));
        if ($buckets === []) {
            return;
        }

        $lines = [];
        foreach ($buckets as $event) {
            $encoded = json_encode($event->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (is_string($encoded)) {
                $lines[] = $encoded;
            }
        }
        if ($lines === []) {
            return;
        }

        $chunk = implode("\n", $lines)."\n";
        clearstatcache(true, $path);
        $currentSize = is_file($path) ? (int) @filesize($path) : 0;
        if ($currentSize + strlen($chunk) > self::MAX_BYTES) {
            return;
        }

        @file_put_contents($path, $chunk, FILE_APPEND | LOCK_EX);
    }

    /**
     * Read and collapse pending Events without clearing the buffer.
     *
     * @return list<Event>
     */
    public function peek(int $now = 0): array
    {
        $path = $this->file();
        if (! Config::isPathAllowed($path)) {
            return [];
        }
        clearstatcache(true, $path);
        if (! is_file($path)) {
            return [];
        }

        return $this->readCollapsed($path, $now ?: time());
    }

    public function clear(): void
    {
        $path = $this->file();
        if (! Config::isPathAllowed($path)) {
            return;
        }
        if (is_file($path)) {
            @unlink($path);
        }
    }

    public function file(): string
    {
        return $this->path ?? Config::bufferFile();
    }

    /**
     * @return list<Event>
     */
    private function readCollapsed(string $path, int $now): array
    {
        $fp = @fopen($path, 'r');
        if ($fp === false) {
            return [];
        }

        /** @var array<string, Event> $buckets */
        $buckets = [];
        try {
            while (($line = fgets($fp)) !== false) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                $row = json_decode($line, true);
                if (! is_array($row)) {
                    continue;
                }
                $event = Event::fromArray($row);
                if ($event === null) {
                    continue;
                }
                $sig = $event->signature;
                $buckets[$sig] = isset($buckets[$sig]) ? $buckets[$sig]->merge($event) : $event;
            }
        } finally {
            @fclose($fp);
        }

        return array_values(self::cap(self::prune($buckets, $now)));
    }

    private static function ensureDir(string $path): bool
    {
        $dir = dirname($path);
        if (! Config::isPathAllowed($path) || ! Config::isPathAllowed($dir)) {
            return false;
        }

        return is_dir($dir) || @mkdir($dir, 0750, true) || is_dir($dir);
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
