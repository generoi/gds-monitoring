<?php

namespace GeneroWP\Monitoring\Tests\Integration;

use GeneroWP\Monitoring\ScriptMarker;
use GeneroWP\Monitoring\Tests\Support\TestCase;

class ScriptMarkerTest extends TestCase
{
    public function test_script_is_still_printed_after_earlier_render_such_as_wp_head(): void
    {
        $marker = new ScriptMarker;

        $first = $marker->form('<form id="gform_1"></form>');
        $second = $marker->form('<form id="gform_1"></form>');

        $this->assertStringContainsString('window.gdsMonitoringJs', $first);
        $this->assertStringContainsString('window.gdsMonitoringJs', $second);
    }

    public function test_script_listens_for_keyboard_submit_keys(): void
    {
        $html = (new ScriptMarker)->form('<form id="gform_1"></form>');

        $this->assertStringContainsString("addEventListener('keydown'", $html);
        $this->assertStringContainsString("event.key === 'Enter'", $html);
        $this->assertStringContainsString('navigator.webdriver', $html);
    }
}
