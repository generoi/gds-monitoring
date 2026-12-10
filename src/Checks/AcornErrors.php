<?php

namespace GeneroWP\Monitoring\Checks;

use GeneroWP\Monitoring\Buffer;
use GeneroWP\Monitoring\Log;
use GeneroWP\Monitoring\Push;

/**
 * Optional bridge for Sage/Acorn sites: Acorn catches exceptions inside Blade
 * views and controllers and writes them to Laravel's logger (production.ERROR)
 * rather than letting PHP terminate with a fatal.
 *
 * Hooks after Acorn boots (after_setup_theme, priority 5) and attaches to
 * Laravel's log listener when present. Sites without Acorn skip it cleanly,
 * and fatal errors during Acorn's own boot are still caught by PhpErrors.
 *
 * @phpstan-import-type Event from Buffer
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
        if (! function_exists('Roots\\app')) {
            return;
        }

        try {
            $logger = \Roots\app('log');
            if (is_object($logger) && method_exists($logger, 'listen')) {
                $logger->listen(function (object $event): void {
                    $this->handle($event);
                });
            }
        } catch (\Throwable) {
            // Acorn isn't booted or has no logger bound; PhpErrors still covers fatals.
        }
    }

    /**
     * Handle a Laravel MessageLogged-shaped event object.
     */
    public function handle(object $event, int $now = 0): void
    {
        $built = $this->buildEvent($event, $now);
        if ($built !== null) {
            Push::record($built, urgent: true, now: $now);
        }
    }

    /**
     * @return ?Event
     */
    public function buildEvent(object $event, int $now = 0): ?array
    {
        $level = isset($event->level) && is_string($event->level) ? strtolower($event->level) : '';
        if (! in_array($level, self::LEVELS, true)) {
            return null;
        }

        $message = isset($event->message) && is_string($event->message) ? $event->message : '';
        $context = isset($event->context) && is_array($event->context) ? $event->context : [];

        $file = '';
        $line = 0;
        $trace = [];

        if (isset($context['exception']) && $context['exception'] instanceof \Throwable) {
            $e = $context['exception'];
            $file = PhpErrors::relativePath($e->getFile());
            $line = $e->getLine();
            $trace = PhpErrors::formatThrowableTrace($e);
            if ($message === '') {
                $message = $e::class.': '.$e->getMessage();
            }
        }

        $cleanMessage = Log::clean($message, 240);
        if ($cleanMessage === '') {
            return null;
        }

        $sigInput = sprintf('acorn:%s:%s:%s:%d', $level, $cleanMessage, $file, $line);

        return Push::event([
            'signature' => Push::signature($sigInput),
            'kind' => 'acorn_error',
            'source' => 'acorn',
            'level' => $level,
            'message' => $cleanMessage,
            'file' => $file,
            'line' => $line,
            'trace' => $trace,
        ], $now);
    }
}
