<?php

namespace GeneroWP\Monitoring\Checks;

use GeneroWP\Monitoring\Event;
use GeneroWP\Monitoring\Log;
use GeneroWP\Monitoring\Plugin;

/**
 * Optional bridge for Sage/Acorn sites: Acorn catches exceptions inside Blade
 * views and controllers and writes them to Laravel's logger (production.ERROR)
 * rather than letting PHP terminate with a fatal.
 *
 * Hooks after Acorn boots (after_setup_theme, priority 5) and listens for
 * Laravel's log events. Sites without Acorn skip it cleanly, and fatal errors
 * during Acorn's own boot are still caught by PhpErrors.
 *
 * Only messages logged with their exception count: a plain Log::error() is
 * often routine (a failed request, a refused feed) and these events alert as
 * urgent. A plugin reports such a problem with `gds/monitoring/report`.
 */
final class AcornErrors implements Check
{
    /** @var list<string> */
    public const LEVELS = ['error', 'critical', 'alert', 'emergency'];

    public function register(): void
    {
        add_action('after_setup_theme', [$this, 'attach'], 5);
    }

    public function attach(): void
    {
        if (! Plugin::capturesLoggedErrors() || ! function_exists('Roots\\app')) {
            return;
        }

        try {
            // Every log channel dispatches here. Not through app('log'): its
            // listen() goes through __call(), and would open the log channel.
            $events = \Roots\app('events');
            if (is_object($events) && method_exists($events, 'listen')) {
                $events->listen('Illuminate\\Log\\Events\\MessageLogged', function (object $event): void {
                    $this->handle($event);
                });
            }
        } catch (\Throwable) {
            // Acorn isn't booted; PhpErrors still covers fatals.
        }
    }

    /**
     * Handle a Laravel MessageLogged-shaped event object.
     */
    public function handle(object $event, int $now = 0): void
    {
        $built = $this->buildEvent($event, $now);
        if ($built !== null) {
            Plugin::emit($built, $now);
        }
    }

    public function buildEvent(object $event, int $now = 0): ?Event
    {
        $level = isset($event->level) && is_string($event->level) ? strtolower($event->level) : '';
        if (! in_array($level, self::LEVELS, true)) {
            return null;
        }

        $context = isset($event->context) && is_array($event->context) ? $event->context : [];
        $e = $context['exception'] ?? null;
        if (! $e instanceof \Throwable) {
            return null;
        }

        $message = isset($event->message) && is_string($event->message) ? $event->message : '';
        if ($message === '') {
            $message = $e::class.': '.$e->getMessage();
        }

        $file = PhpErrors::relativePath($e->getFile());
        $line = $e->getLine();
        $trace = PhpErrors::formatThrowableTrace($e);

        $cleanMessage = Log::clean($message, 240);
        if ($cleanMessage === '') {
            return null;
        }

        $sigInput = sprintf('acorn:%s:%s:%s:%d', $level, $cleanMessage, $file, $line);

        return Event::create(
            signature: Event::signature($sigInput),
            kind: 'acorn_error',
            source: 'acorn',
            level: $level,
            message: $cleanMessage,
            now: $now,
            file: $file,
            line: $line,
            trace: $trace,
            urgent: true,
            alreadyLogged: true,
        );
    }
}
