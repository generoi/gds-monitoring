<?php

namespace GeneroWP\Monitoring\Tests\Integration;

use GeneroWP\Monitoring\Checks\JsErrors;
use GeneroWP\Monitoring\Tests\Support\TestCase;
use WP_REST_Request;

class JsErrorsTest extends TestCase
{
    private const MESSAGE = "TypeError: Cannot read properties of null (reading 'click')";

    private const LINE = "gds-monitoring: report js blog 1: TypeError: Cannot read properties of null (reading 'click') at themes/gds/public/app.js:12";

    public function set_up(): void
    {
        parent::set_up();
        foreach (array_keys($this->stored()) as $name) {
            delete_option($name);
        }
    }

    /**
     * The errors' transients, by option name.
     *
     * @return array<string,string>
     */
    private function stored(): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s",
            '%'.$wpdb->esc_like(JsErrors::TRANSIENT).'%'
        ), OBJECT_K);

        return wp_list_pluck($rows, 'option_value');
    }

    private function send(string $message = self::MESSAGE, string $file = '/app/themes/gds/public/app.js', int $line = 12): int
    {
        $request = new WP_REST_Request('POST', '/gds/monitoring/js-error');
        $request->set_header('content-type', 'application/json');
        $request->set_body((string) wp_json_encode(['message' => $message, 'file' => $file, 'line' => $line]));

        return rest_do_request($request)->get_status();
    }

    public function test_an_error_from_5_page_views_is_reported_once(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->assertSame(204, $this->send());
        }

        $this->assertSame([self::LINE], $this->lines);
    }

    public function test_an_error_from_4_page_views_is_not_reported(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->send();
        }
        $this->send('ReferenceError: jQuery is not defined');

        $this->assertSame([], $this->lines);
    }

    public function test_page_views_more_than_a_day_apart_do_not_add_up(): void
    {
        $check = new JsErrors;
        $now = time();
        for ($i = 0; $i < 4; $i++) {
            $check->seen(self::MESSAGE, '/app/themes/gds/public/app.js', 12, $now);
        }
        $check->seen(self::MESSAGE, '/app/themes/gds/public/app.js', 12, $now + DAY_IN_SECONDS);

        $this->assertSame([], $this->lines);
    }

    public function test_an_error_still_sent_12_hours_later_is_reported_again(): void
    {
        $check = new JsErrors;
        $now = time();
        foreach ([$now, $now + 12 * HOUR_IN_SECONDS] as $at) {
            for ($i = 0; $i < 5; $i++) {
                $check->seen(self::MESSAGE, '/app/themes/gds/public/app.js', 12, $at);
            }
        }

        $this->assertSame([self::LINE, self::LINE], $this->lines);
    }

    public function test_an_error_reported_writes_nothing_while_throttled(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->send();
        }
        $stored = $this->stored();
        $this->send();

        $this->assertSame($stored, $this->stored());
    }

    public function test_a_file_that_is_not_a_script_on_the_site_is_ignored(): void
    {
        foreach (['/about-us/', 'https://cdn.example/app.js', 'chrome-extension://abc/content.js'] as $file) {
            for ($i = 0; $i < 5; $i++) {
                $this->send(self::MESSAGE, $file);
            }
        }

        $this->assertSame([], $this->lines);
        $this->assertSame([], $this->stored());
    }

    public function test_the_message_is_masked(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->send('Error: no account for jane@example.com', '/wp-content/plugins/shop/cart.js');
        }

        $this->assertSame(['gds-monitoring: report js blog 1: Error: no account for <email> at plugins/shop/cart.js:12'], $this->lines);
    }

    public function test_a_file_missing_on_the_server_is_reported(): void
    {
        $content = (string) wp_parse_url(content_url(), PHP_URL_PATH);
        for ($i = 0; $i < 5; $i++) {
            $this->send(JsErrors::MISSING, $content.'/themes/gds/public/app.1a2b3c.css', 0);
        }

        $this->assertSame(['gds-monitoring: report js blog 1: missing file at themes/gds/public/app.1a2b3c.css'], $this->lines);
    }

    public function test_a_file_on_the_server_that_failed_to_load_is_not_reported(): void
    {
        $content = (string) wp_parse_url(content_url(), PHP_URL_PATH);
        foreach (['/plugins/gds-monitoring/tests/e2e/throws.js', '/../wp-config.php.js'] as $file) {
            for ($i = 0; $i < 5; $i++) {
                $this->send(JsErrors::MISSING, $content.$file, 0);
            }
        }

        $this->assertSame([], $this->lines);
    }

    public function test_the_script_is_printed_in_the_head(): void
    {
        $this->assertStringContainsString('gds\/monitoring\/js-error', get_echo('wp_head'));
    }
}
