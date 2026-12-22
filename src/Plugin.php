<?php

namespace GeneroWP\Monitoring;

use GeneroWP\Monitoring\Checks\AcornErrors;
use GeneroWP\Monitoring\Checks\Check;
use GeneroWP\Monitoring\Checks\CspOutput;
use GeneroWP\Monitoring\Checks\EntryErrorNotes;
use GeneroWP\Monitoring\Checks\FeedsNotRun;
use GeneroWP\Monitoring\Checks\FormHttpFailures;
use GeneroWP\Monitoring\Checks\FormRefusals;
use GeneroWP\Monitoring\Checks\FormSilence;
use GeneroWP\Monitoring\Checks\Heartbeat;
use GeneroWP\Monitoring\Checks\Jobs;
use GeneroWP\Monitoring\Checks\JsErrors;
use GeneroWP\Monitoring\Checks\MailFailures;
use GeneroWP\Monitoring\Checks\PhpErrors;
use GeneroWP\Monitoring\Checks\RateLimiter;
use GeneroWP\Monitoring\Checks\RedirectLoops;
use GeneroWP\Monitoring\Checks\Reports;
use GeneroWP\Monitoring\Checks\Scheduled;
use GeneroWP\Monitoring\Checks\SpamEntries;
use GeneroWP\Monitoring\Transports\ErrorLogTransport;
use GeneroWP\Monitoring\Transports\HttpTransport;
use GeneroWP\Monitoring\Transports\Transport;

final class Plugin
{
    private static ?Schedule $schedule = null;

    /** @var ?list<Transport> */
    private static ?array $transports = null;

    /** @var ?list<Transport> */
    private static ?array $defaultTransports = null;

    private static bool $emitting = false;

    /**
     * @return list<Check|Scheduled>
     */
    public static function checks(): array
    {
        return [
            new PhpErrors,
            new AcornErrors,
            new SpamEntries,
            new EntryErrorNotes,
            new FormHttpFailures,
            new FormRefusals,
            new MailFailures,
            new RedirectLoops,
            new FeedsNotRun,
            new FormSilence,
            new JsErrors,
            new CspOutput,
            new Reports,
            new RateLimiter,
            new Jobs,
            new Heartbeat,
        ];
    }

    /**
     * @return list<Transport>
     */
    public static function defaultTransports(): array
    {
        if (self::$defaultTransports === null) {
            self::$defaultTransports = [
                new ErrorLogTransport,
                new HttpTransport,
            ];
        }

        return self::$defaultTransports;
    }

    public static function boot(): void
    {
        if (self::$schedule) {
            return;
        }

        foreach (self::defaultTransports() as $transport) {
            $transport->register();
        }

        $scheduled = [];
        foreach (self::checks() as $check) {
            if ($check instanceof Check) {
                $check->register();
            }
            if ($check instanceof Scheduled) {
                $scheduled[] = $check;
            }
        }

        (new TestSubmissions)->register();
        (new ScriptMarker)->register();

        self::$schedule = new Schedule($scheduled);
        self::$schedule->register();
    }

    /**
     * Active transports, filterable via `gds/monitoring/transports`.
     *
     * @return list<Transport>
     */
    public static function transports(): array
    {
        if (self::$transports !== null) {
            return self::$transports;
        }

        /**
         * Filter the monitoring transports (ErrorLogTransport, HttpTransport,
         * or any custom Transport implementation).
         */
        $filtered = apply_filters('gds/monitoring/transports', self::defaultTransports());
        $transports = [];
        if (is_iterable($filtered)) {
            foreach ($filtered as $t) {
                if ($t instanceof Transport) {
                    $transports[] = $t;
                }
            }
        }

        // Only cache once plugins and themes have had a chance to hook
        // `gds/monitoring/transports` (mu-plugins load before themes/plugins).
        if (function_exists('did_action') && did_action('after_setup_theme') > 0) {
            self::$transports = $transports;
        }

        return $transports;
    }

    /**
     * Override active transports (primarily for tests).
     *
     * @param  ?list<Transport>  $transports
     */
    public static function setTransports(?array $transports): void
    {
        self::$transports = $transports;
    }

    /**
     * True when at least one active transport consumes events that PHP or Acorn
     * already wrote to error_log (i.e. HttpTransport when configured, or any
     * custom Transport). Lets PhpErrors and AcornErrors stay zero-cost on sites
     * running error_log-only.
     */
    public static function capturesLoggedErrors(): bool
    {
        foreach (self::transports() as $transport) {
            if ($transport instanceof ErrorLogTransport) {
                continue;
            }
            if ($transport instanceof HttpTransport) {
                if (Config::isConfigured()) {
                    return true;
                }

                continue;
            }

            return true;
        }

        return false;
    }

    /**
     * Emit an Event to every active transport. Guarded against re-entrancy and
     * transport exceptions so monitoring can never break a visitor request.
     */
    public static function emit(Event $event, int $now = 0): void
    {
        if (self::$emitting) {
            return;
        }

        self::$emitting = true;
        try {
            /**
             * Observe or suppress an Event before it reaches any transport.
             */
            if (! apply_filters('gds/monitoring/event', true, $event)) {
                return;
            }

            foreach (self::transports() as $transport) {
                try {
                    $transport->send($event, $now);
                } catch (\Throwable) {
                    // Never allow a failing transport to crash the site or abort other transports.
                }
            }
        } finally {
            self::$emitting = false;
        }
    }

    public static function schedule(): Schedule
    {
        self::boot();

        return self::$schedule;
    }
}
