<?php

namespace GeneroWP\Monitoring\Tests\Integration;

use GeneroWP\Monitoring\Tests\Support\TestCase;

class ReportsTest extends TestCase
{
    public function test_the_first_report_per_source_in_12_hours_is_logged(): void
    {
        do_action('gds/monitoring/report', 'plm', 'Failed to sync recipe: cURL error 28: timed out');
        do_action('gds/monitoring/report', 'plm', 'Failed to sync recipe: cURL error 6');
        do_action('gds/monitoring/report', 'crm', 'Contact refused for jane@example.com');

        $this->assertSame([
            'gds-monitoring: report plm blog 1: Failed to sync recipe: cURL error 28: timed out',
            'gds-monitoring: report crm blog 1: Contact refused for <email>',
        ], $this->lines);
        $this->assertSame(['warning', 'warning'], array_map(static fn ($e) => $e->level, $this->events));
        $this->assertFalse($this->events[0]->urgent);
    }

    public function test_a_report_marked_critical_is_sent_at_once_at_level_critical(): void
    {
        do_action('gds/monitoring/report', 'frends', 'form 21 entry 5 not delivered: timeout', 'frends entry 5', true);

        $this->assertSame(['gds-monitoring: report frends blog 1: form 21 entry 5 not delivered: timeout'], $this->lines);
        $this->assertSame('critical', $this->events[0]->level);
        $this->assertTrue($this->events[0]->urgent);
    }
}
