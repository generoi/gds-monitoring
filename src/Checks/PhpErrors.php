<?php

namespace GeneroWP\Monitoring\Checks;

use GeneroWP\Monitoring\Event;
use GeneroWP\Monitoring\Log;
use GeneroWP\Monitoring\Plugin;

/**
 * Captures PHP fatal errors and uncaught exceptions at shutdown — before
 * plugins, themes or Acorn load — and emits compact, masked Events without
 * request bodies, locals or stack-frame arguments.
 *
 * Uses register_shutdown_function() + error_get_last() rather than replacing
 * set_exception_handler(), so WordPress recovery mode and Acorn's handler
 * stay untouched. A small reserved buffer is freed on shutdown so OOM errors
 * ("Allowed memory size ... exhausted") still have memory to record.
 */
final class PhpErrors implements Check
{
    public const FATAL_TYPES = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

    public const MAX_TRACE_FRAMES = 8;

    private const RESERVE_BYTES = 32768;

    /** Ad-hoc WP-CLI commands whose fatals are developer/ops one-offs, not site bugs. */
    private const AD_HOC_CLI_COMMANDS = ['eval', 'eval-file', 'shell'];

    /**
     * Reserved memory freed on shutdown so OOMs can be recorded.
     *
     * @phpstan-ignore property.onlyWritten
     */
    private ?string $reserve = null;

    private bool $registered = false;

    public function register(): void
    {
        if (self::isAdHocCliCommand()) {
            return;
        }

        if (Plugin::capturesLoggedErrors()) {
            $this->arm();

            return;
        }

        // Re-check after plugins/themes load in case endpoint/token or a custom
        // transport is registered via WordPress filters rather than .env.
        add_action('after_setup_theme', function (): void {
            if (Plugin::capturesLoggedErrors()) {
                $this->arm();
            }
        }, 5);
    }

    private function arm(): void
    {
        if ($this->registered) {
            return;
        }
        $this->registered = true;
        $this->reserve = str_repeat('x', self::RESERVE_BYTES);
        register_shutdown_function([$this, 'onShutdown']);
    }

    public function onShutdown(): void
    {
        $this->reserve = null;

        $error = error_get_last();
        if (! is_array($error)) {
            return;
        }

        $event = $this->buildEvent($error);
        if ($event !== null) {
            Plugin::emit($event);
        }
    }

    /**
     * Turn an error_get_last() array into a normalized Event, or null when the
     * error is non-fatal (warnings, notices, deprecations).
     *
     * @param  array{type: int, message: string, file: string, line: int}  $error
     */
    public function buildEvent(array $error, int $now = 0): ?Event
    {
        if (($error['type'] & self::FATAL_TYPES) === 0) {
            return null;
        }

        if (self::isAdHocCliError($error)) {
            return null;
        }

        $rawMessage = $error['message'];
        [$headline, $trace] = self::splitTrace($rawMessage);

        $isOom = stripos($headline, 'Allowed memory size') !== false;
        $file = self::relativePath($error['file']);
        $line = $error['line'];
        $cleanMessage = $isOom ? 'Allowed memory size exhausted' : Log::clean($headline, 240);
        if ($cleanMessage === '') {
            $cleanMessage = 'PHP fatal error';
        }

        $sigInput = $isOom
            ? 'php:oom'
            : sprintf('php:%s:%s:%d', $cleanMessage, $file, $line);

        return Event::create(
            signature: Event::signature($sigInput),
            kind: 'php_error',
            source: 'php',
            level: 'fatal',
            message: $cleanMessage,
            now: $now,
            file: $file,
            line: $line,
            trace: $trace,
            // Never trigger fastFlush() during an OOM shutdown: only 32 KB was
            // freed, enough to append to disk, not to run wp_remote_post().
            urgent: ! $isOom,
            alreadyLogged: true,
        );
    }

    /**
     * Separate an error's first line from PHP's "Stack trace:" block and return
     * compact, argument-free frames ("relative/file.php:42 Class->method()").
     *
     * @return array{0: string, 1: list<string>}
     */
    public static function splitTrace(string $raw): array
    {
        $parts = preg_split('/\R+Stack trace:\R+/i', $raw, 2);
        $headline = trim($parts[0] ?? $raw);
        $headline = (string) preg_replace('/\s+in\s+\S+\s+on\s+line\s+\d+$/i', '', $headline);
        $headline = (string) preg_replace('/\R.*/s', '', $headline);

        if (! isset($parts[1])) {
            return [$headline, []];
        }

        $frames = [];
        foreach (preg_split('/\R+/', $parts[1]) ?: [] as $row) {
            $row = trim($row);
            if ($row === '' || str_starts_with($row, 'thrown in ')) {
                continue;
            }
            // Strip leading "#0 " and function arguments inside "(...)" so
            // visitor data / secrets passed to functions never leave the site.
            $row = (string) preg_replace('/^#\d+\s+/', '', $row);
            $row = (string) preg_replace_callback(
                '/^([^\s(]+)\((\d+)\):\s*(.*)$/',
                static fn (array $m): string => self::relativePath($m[1]).':'.$m[2].' '.self::stripArgs($m[3]),
                $row
            );
            $frames[] = Log::clean($row, 160);
            if (count($frames) >= self::MAX_TRACE_FRAMES) {
                break;
            }
        }

        return [$headline, $frames];
    }

    /**
     * Format a Throwable's trace without arguments or absolute host paths.
     *
     * @return list<string>
     */
    public static function formatThrowableTrace(\Throwable $e): array
    {
        $frames = [];
        foreach ($e->getTrace() as $frame) {
            $file = isset($frame['file']) ? self::relativePath($frame['file']) : '[internal]';
            $line = isset($frame['line']) ? ':'.$frame['line'] : '';
            $call = ($frame['class'] ?? '').($frame['type'] ?? '').$frame['function'];
            $entry = trim($file.$line.($call !== '' ? ' '.$call.'()' : ''));
            if ($entry !== '') {
                $frames[] = Log::clean($entry, 160);
            }
            if (count($frames) >= self::MAX_TRACE_FRAMES) {
                break;
            }
        }

        return $frames;
    }

    /**
     * Turn an absolute server path into a release-independent relative path.
     */
    public static function relativePath(string $path): string
    {
        $path = str_replace('\\', '/', trim($path));

        // Strip Bedrock/Kinsta deployment prefixes first so the same file has
        // one path across releases and hosts.
        $path = (string) preg_replace('#^/www/[^/]+/public/(?:releases/[^/]+/)?#', '', $path);
        $path = (string) preg_replace('#^.*/releases/[^/]+/#', '', $path);

        foreach (['WP_CONTENT_DIR', 'ABSPATH'] as $const) {
            if (defined($const)) {
                $prefix = rtrim(str_replace('\\', '/', (string) constant($const)), '/').'/';
                if ($prefix !== '/' && str_starts_with($path, $prefix)) {
                    $label = $const === 'WP_CONTENT_DIR' ? 'app/' : '';

                    return $label.substr($path, strlen($prefix));
                }
            }
        }

        return ltrim($path, '/');
    }

    /**
     * Whether the current process is an interactive/ad-hoc WP-CLI eval or shell
     * invocation (wp eval, wp eval-file, wp shell). Scheduled CLI commands such
     * as `wp cron` and `wp action-scheduler` still report fatals.
     *
     * @param  ?list<mixed>  $argv
     */
    public static function isAdHocCliCommand(?array $argv = null, ?bool $isWpCli = null): bool
    {
        $cli = $isWpCli ?? (defined('WP_CLI') && WP_CLI);
        if (! $cli) {
            return false;
        }

        $args = $argv ?? (is_array($_SERVER['argv'] ?? null) ? array_values($_SERVER['argv']) : []);
        foreach (array_slice($args, 1) as $arg) {
            if (! is_string($arg) || $arg === '' || str_starts_with($arg, '-')) {
                continue;
            }

            return in_array(strtolower($arg), self::AD_HOC_CLI_COMMANDS, true);
        }

        return false;
    }

    /**
     * Whether a PHP fatal originated in an ad-hoc WP-CLI eval/eval-file/shell
     * invocation rather than production site traffic or scheduled jobs.
     *
     * @param  array{type: int, message: string, file: string, line: int}  $error
     * @param  ?list<mixed>  $argv
     */
    public static function isAdHocCliError(array $error, ?array $argv = null, ?bool $isWpCli = null): bool
    {
        if (self::isAdHocCliCommand($argv, $isWpCli)) {
            return true;
        }

        $file = str_replace('\\', '/', $error['file']);
        if (preg_match("#wp-cli/(?:eval|shell)-command/.*eval\(\)'d code#i", $file) === 1) {
            return true;
        }

        return preg_match('#wp-cli/(?:eval|shell)-command/#i', str_replace('\\', '/', $error['message'])) === 1;
    }

    private static function stripArgs(string $call): string
    {
        return (string) preg_replace('/\([^)]*\)/', '()', $call);
    }
}
