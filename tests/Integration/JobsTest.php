<?php

namespace GeneroWP\Monitoring\Tests\Integration;

use GeneroWP\Monitoring\Checks\Jobs;
use GeneroWP\Monitoring\Plugin;
use GeneroWP\Monitoring\Tests\Support\TestCase;

class JobsTest extends TestCase
{
    public function tear_down(): void
    {
        global $wpdb;

        delete_option(Jobs::OPTION);
        $names = $wpdb->get_col($wpdb->prepare(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
            $wpdb->esc_like(Jobs::OPTION_PREFIX).'%'
        ));
        foreach ($names as $name) {
            delete_option($name);
        }
        parent::tear_down();
    }

    /**
     * @return list<string>
     */
    private function jobLines(): array
    {
        return array_values(array_filter($this->lines, fn (string $line): bool => str_contains($line, 'report job')));
    }

    public function test_a_job_past_its_max_age_is_reported_twice_a_day(): void
    {
        $now = time();
        do_action('gds/monitoring/completed', 'plm recipes', 26 * HOUR_IN_SECONDS);
        do_action('gds/monitoring/completed', 'weekly export', 8 * DAY_IN_SECONDS);

        for ($hour = 1; $hour <= 40; $hour++) {
            Plugin::schedule()->run($now + $hour * HOUR_IN_SECONDS);
        }

        $this->assertSame([
            'gds-monitoring: report job blog 1: overdue plm recipes: last completed 27 h ago',
            'gds-monitoring: report job blog 1: overdue plm recipes: last completed 39 h ago',
        ], $this->jobLines());
    }

    public function test_a_job_that_never_completed_is_not_reported(): void
    {
        Plugin::schedule()->run(time() + 100 * HOUR_IN_SECONDS);

        $this->assertSame([], $this->jobLines());
    }

    public function test_different_jobs_store_in_independent_options(): void
    {
        $now = time();
        $staleAt = $now - 30 * HOUR_IN_SECONDS;

        do_action('gds/monitoring/completed', 'm3 routes push', 26 * HOUR_IN_SECONDS);
        update_option(Jobs::optionName('m3 routes push'), [
            'job' => 'm3 routes push',
            'at' => $staleAt,
            'max_age' => 26 * HOUR_IN_SECONDS,
        ], false);

        // Completing another job writes only its own option and leaves the first untouched.
        do_action('gds/monitoring/completed', 'm3 customer routes push', 26 * HOUR_IN_SECONDS);

        $this->assertNotSame(Jobs::optionName('m3 routes push'), Jobs::optionName('m3 customer routes push'));
        $this->assertFalse(get_option(Jobs::OPTION, false));

        $routes = get_option(Jobs::optionName('m3 routes push'));
        $customerRoutes = get_option(Jobs::optionName('m3 customer routes push'));
        $this->assertIsArray($routes);
        $this->assertIsArray($customerRoutes);
        $this->assertSame($staleAt, $routes['at']);
        $this->assertSame('m3 customer routes push', $customerRoutes['job']);
        $this->assertGreaterThanOrEqual($now, $customerRoutes['at']);

        Plugin::schedule()->run($now);

        $this->assertSame([
            'gds-monitoring: report job blog 1: overdue m3 routes push: last completed 30 h ago',
        ], $this->jobLines());
    }

    public function test_legacy_shared_option_is_migrated_without_overwriting_newer_completions(): void
    {
        $now = time();
        update_option(Jobs::OPTION, [
            'm3 routes push' => ['at' => $now - 30 * HOUR_IN_SECONDS, 'max_age' => 26 * HOUR_IN_SECONDS],
            'weekly export' => ['at' => $now - 10 * DAY_IN_SECONDS, 'max_age' => 8 * DAY_IN_SECONDS],
        ], false);

        // m3 routes push completes under the new per-job option before the legacy option is migrated.
        do_action('gds/monitoring/completed', 'm3 routes push', 26 * HOUR_IN_SECONDS);

        Plugin::schedule()->run($now);

        $this->assertFalse(get_option(Jobs::OPTION, false));
        $migrated = get_option(Jobs::optionName('weekly export'));
        $this->assertIsArray($migrated);
        $this->assertSame('weekly export', $migrated['job']);
        $this->assertSame($now - 10 * DAY_IN_SECONDS, $migrated['at']);
        $this->assertSame([
            'gds-monitoring: report job blog 1: overdue weekly export: last completed 240 h ago',
        ], $this->jobLines());
    }
}
