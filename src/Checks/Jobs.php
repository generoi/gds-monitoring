<?php

namespace GeneroWP\Monitoring\Checks;

/**
 * A recurring job another plugin runs (an import, a sync, an export) tells
 * this each time it completes, with how long it may go without:
 *
 *     do_action('gds/monitoring/completed', 'plm recipes', 26 * HOUR_IN_SECONDS);
 *
 * Hourly, a job that hasn't completed within that time is logged. A job is
 * only watched once it has completed here, so one that never ran on a site
 * is never reported.
 */
final class Jobs implements Check, Scheduled
{
    public const HOOK = 'gds/monitoring/completed';

    /** Legacy shared per-site option: [job => ['at' => timestamp, 'max_age' => seconds]]. */
    public const OPTION = 'gds_monitoring_jobs';

    /** Per-job option prefix: each stores ['job' => name, 'at' => timestamp, 'max_age' => seconds]. */
    public const OPTION_PREFIX = 'gds_monitoring_job_';

    public function register(): void
    {
        add_action(self::HOOK, [$this, 'completed'], 10, 2);
    }

    public static function optionName(string $job): string
    {
        return self::OPTION_PREFIX.md5($job);
    }

    public function completed(string $job, int $maxAge): void
    {
        update_option(self::optionName($job), [
            'job' => $job,
            'at' => time(),
            'max_age' => $maxAge,
        ], false);
    }

    public function perSite(): bool
    {
        return true;
    }

    public function run(int $now): void
    {
        global $wpdb;

        $this->migrateLegacy($now);

        $values = $wpdb->get_col($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE %s",
            $wpdb->esc_like(self::OPTION_PREFIX).'%'
        ));

        foreach ($values as $value) {
            $last = maybe_unserialize($value);
            if (! is_array($last) || ! isset($last['job']) || ! is_string($last['job'])) {
                continue;
            }

            $job = $last['job'];
            $age = $now - (int) ($last['at'] ?? $now);
            if ($age > (int) ($last['max_age'] ?? PHP_INT_MAX)) {
                Reports::write('job', sprintf('overdue %s: last completed %d h ago', $job, intdiv($age, HOUR_IN_SECONDS)), 'job-'.$job, $now);
            }
        }
    }

    /**
     * Move entries from the legacy shared option into per-job options without
     * overwriting any job that has already recorded a newer completion.
     */
    private function migrateLegacy(int $now): void
    {
        $legacy = get_option(self::OPTION, false);
        if (! is_array($legacy)) {
            return;
        }

        foreach ($legacy as $job => $last) {
            if (! is_string($job) || ! is_array($last)) {
                continue;
            }

            add_option(self::optionName($job), [
                'job' => $job,
                'at' => (int) ($last['at'] ?? $now),
                'max_age' => (int) ($last['max_age'] ?? PHP_INT_MAX),
            ], '', false);
        }

        delete_option(self::OPTION);
    }
}
