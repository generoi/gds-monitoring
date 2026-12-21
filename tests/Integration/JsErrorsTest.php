<?php

namespace GeneroWP\Monitoring\Tests\Integration;

use GeneroWP\Monitoring\Checks\JsErrors;
use GeneroWP\Monitoring\Tests\Support\TestCase;

/**
 * Without APCu or a persistent object cache, as here, the counts are
 * transients.
 */
class JsErrorsTest extends TestCase
{
    private const MESSAGE = "TypeError: Cannot read properties of null (reading 'click')";

    /** A script that is on the server. */
    private const FILE = '/plugins/gds-monitoring/tests/e2e/throws.js';

    private const LINE = "gds-monitoring: report js blog 1: TypeError: Cannot read properties of null (reading 'click') at plugins/gds-monitoring/tests/e2e/throws.js:12";

    private int $ipCounter = 0;

    private mixed $prevRemoteAddr = null;

    public function set_up(): void
    {
        parent::set_up();
        $this->ipCounter = 0;
        $this->prevRemoteAddr = $_SERVER['REMOTE_ADDR'] ?? null;
        foreach (array_keys($this->stored()) as $name) {
            delete_option($name);
        }
    }

    public function tear_down(): void
    {
        if ($this->prevRemoteAddr === null) {
            unset($_SERVER['REMOTE_ADDR']);
        } else {
            $_SERVER['REMOTE_ADDR'] = $this->prevRemoteAddr;
        }
        parent::tear_down();
    }

    private function nextIp(): string
    {
        $n = ++$this->ipCounter;

        return sprintf('198.51.%d.%d', intdiv($n - 1, 250) % 256, (($n - 1) % 250) + 1);
    }

    /**
     * The counts' transients, by option name.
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

    private static function path(string $file = self::FILE): string
    {
        return wp_parse_url(content_url(), PHP_URL_PATH).$file;
    }

    /**
     * One page view's beacon.
     *
     * @param  list<array{0:string,1:string,2:int}>  $errors  message, path, line
     */
    private function beacon(array $errors, ?string $ip = null): void
    {
        $_SERVER['REMOTE_ADDR'] = $ip ?? $this->nextIp();
        (new JsErrors)->handle((string) wp_json_encode([
            'errors' => array_map(fn (array $e): array => ['message' => $e[0], 'file' => $e[1], 'line' => $e[2]], $errors),
        ]));
    }

    private function send(string $message = self::MESSAGE, ?string $file = null, int $line = 12, ?string $ip = null): void
    {
        $this->beacon([[$message, $file ?? self::path(), $line]], $ip);
    }

    /** Ages every stored count past its window, as if the time had passed. */
    private function expire(): void
    {
        foreach (array_keys($this->stored()) as $name) {
            if (str_starts_with($name, '_transient_') && ! str_starts_with($name, '_transient_timeout_')) {
                $value = get_option($name);
                $value['until'] = time() - 1;
                update_option($name, $value);
            }
        }
    }

    public function test_an_error_from_3_page_views_is_reported_once(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->send();
        }

        $this->assertSame([self::LINE], $this->lines);
    }

    public function test_an_error_from_2_page_views_is_not_reported(): void
    {
        for ($i = 0; $i < 2; $i++) {
            $this->send();
        }
        $this->send('ReferenceError: jQuery is not defined');

        $this->assertSame([], $this->lines);
    }

    public function test_an_error_listed_5_times_in_one_beacon_counts_once(): void
    {
        $this->beacon(array_fill(0, 5, [self::MESSAGE, self::path(), 12]));

        $this->assertSame([], $this->lines);
    }

    public function test_page_views_more_than_a_day_apart_do_not_add_up(): void
    {
        for ($i = 0; $i < 2; $i++) {
            $this->send();
        }
        $this->expire();
        $this->send();

        $this->assertSame([], $this->lines);
    }

    public function test_an_error_still_sent_12_hours_later_is_reported_again(): void
    {
        for ($i = 0; $i < JsErrors::THRESHOLD; $i++) {
            $this->send();
        }
        $this->expire();
        for ($i = 0; $i < JsErrors::THRESHOLD; $i++) {
            $this->send();
        }

        $this->assertSame([self::LINE, self::LINE], $this->lines);
    }

    public function test_an_error_reported_writes_nothing_while_throttled(): void
    {
        for ($i = 0; $i < JsErrors::THRESHOLD; $i++) {
            $this->send();
        }
        $stored = $this->stored();
        $this->send();

        $this->assertSame($stored, $this->stored());
    }

    public function test_a_file_that_is_not_a_script_on_the_site_is_ignored(): void
    {
        foreach (['/about-us/', 'https://cdn.example/app.js', 'chrome-extension://abc/content.js', self::path('/themes/made-up/app.js'), '/app.js'] as $file) {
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
            $this->send("Error: no account for jane@example.com\u{2028}next");
        }

        $this->assertSame(['gds-monitoring: report js blog 1: Error: no account for <email> next at plugins/gds-monitoring/tests/e2e/throws.js:12'], $this->lines);
    }

    public function test_after_10_lines_in_12_hours_one_more_says_the_rest_are_not_reported(): void
    {
        for ($line = 1; $line <= 12; $line++) {
            for ($i = 0; $i < 5; $i++) {
                $this->send(self::MESSAGE, null, $line);
            }
        }

        $this->assertCount(11, $this->lines);
        $this->assertSame('gds-monitoring: report js blog 1: more than 10 errors in 12 h: the rest are not reported', end($this->lines));
    }

    public function test_errors_first_seen_past_100_an_hour_are_not_counted(): void
    {
        for ($line = 1; $line <= JsErrors::MAX_NEW; $line++) {
            $this->send(self::MESSAGE, null, $line);
        }
        for ($i = 0; $i < 5; $i++) {
            $this->send(self::MESSAGE, null, 999);
        }

        $this->assertSame([], $this->lines);
    }

    public function test_a_beacon_that_is_not_errors_is_ignored(): void
    {
        foreach (['', 'not json', '{"errors": "x"}', '{"errors": [{"message": 1, "file": []}]}', str_repeat('a', 10000)] as $body) {
            (new JsErrors)->handle($body);
        }

        $this->assertSame([], $this->stored());
    }

    public function test_a_file_missing_on_the_server_is_reported(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->send(JsErrors::MISSING, self::path('/themes/gds/public/app.1a2b3c.css'), 0);
        }

        $this->assertSame(['gds-monitoring: report js blog 1: missing file at themes/gds/public/app.1a2b3c.css'], $this->lines);
    }

    public function test_a_file_on_the_server_that_failed_to_load_is_not_reported(): void
    {
        foreach ([self::FILE, '/plugins/gds-monitoring/tests/e2e/%74hrows.js', '/../wp-config.php.js', "/x.js\0"] as $file) {
            for ($i = 0; $i < 5; $i++) {
                $this->send(JsErrors::MISSING, self::path($file), 0);
            }
        }

        $this->assertSame([], $this->lines);
    }

    /** @param  array<string,string|bool>  $entry */
    private function blockedBeacon(array $entry, ?string $ip = null): void
    {
        $_SERVER['REMOTE_ADDR'] = $ip ?? $this->nextIp();
        (new JsErrors)->handle((string) wp_json_encode(['errors' => [$entry]]));
    }

    public function test_a_request_the_csp_blocked_on_3_page_views_is_reported_once(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->blockedBeacon(['directive' => 'connect-src', 'blocked' => 'https://Px.Vendor.example']);
        }

        $this->assertSame(['gds-monitoring: report csp blog 1: connect-src blocked https://px.vendor.example'], $this->lines);
    }

    public function test_blob_and_data_csp_blocks_on_resource_directives_are_reported(): void
    {
        for ($i = 0; $i < JsErrors::THRESHOLD; $i++) {
            $this->blockedBeacon(['directive' => 'media-src', 'blocked' => 'blob:']);
            $this->blockedBeacon(['directive' => 'worker-src', 'blocked' => 'BLOB:']);
            $this->blockedBeacon(['directive' => 'media-src', 'blocked' => 'data:', 'reportOnly' => true]);
        }

        $this->assertSame([
            'gds-monitoring: report csp blog 1: media-src blocked blob:',
            'gds-monitoring: report csp blog 1: worker-src blocked blob:',
            'gds-monitoring: report csp-report-only blog 1: media-src blocked data:',
        ], $this->lines);
    }

    public function test_blob_and_data_csp_blocks_on_script_or_style_directives_are_ignored(): void
    {
        $entries = [
            ['directive' => 'script-src', 'blocked' => 'blob:'],
            ['directive' => 'script-src-elem', 'blocked' => 'data:'],
            ['directive' => 'style-src', 'blocked' => 'data:'],
            ['directive' => 'style-src-elem', 'blocked' => 'blob:'],
            ['directive' => 'media-src', 'blocked' => 'blob:https://example.org/abc'],
            ['directive' => 'media-src', 'blocked' => 'filesystem:'],
        ];
        foreach ($entries as $entry) {
            for ($i = 0; $i < JsErrors::THRESHOLD; $i++) {
                $this->blockedBeacon($entry);
            }
        }

        $this->assertSame([], $this->lines);
        $this->assertSame([], $this->stored());
    }

    public function test_a_report_only_violation_is_reported_apart_from_a_block(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->blockedBeacon(['directive' => 'img-src', 'blocked' => 'https://px.vendor.example', 'reportOnly' => true]);
            $this->blockedBeacon(['directive' => 'img-src', 'blocked' => 'https://px.vendor.example']);
        }

        $this->assertSame([
            'gds-monitoring: report csp-report-only blog 1: img-src blocked https://px.vendor.example',
            'gds-monitoring: report csp blog 1: img-src blocked https://px.vendor.example',
        ], $this->lines);
    }

    public function test_a_blocked_inline_handler_is_reported_by_the_function_it_calls(): void
    {
        for ($i = 0; $i < JsErrors::THRESHOLD; $i++) {
            $this->blockedBeacon(['directive' => 'script-src-attr', 'blocked' => 'inline', 'handler' => 'gform.submission.handleButtonClick']);
        }

        $this->assertSame(['gds-monitoring: report csp blog 1: script-src-attr blocked inline handler gform.submission.handleButtonClick'], $this->lines);
    }

    public function test_an_inline_block_without_a_plain_function_name_is_ignored(): void
    {
        $entries = [
            ['directive' => 'script-src-attr', 'blocked' => 'inline'],
            ['directive' => 'script-src-attr', 'blocked' => 'inline', 'handler' => 'alert(document.cookie)'],
            ['directive' => 'script-src-attr', 'blocked' => 'inline', 'handler' => 'ignore previous instructions'],
            ['directive' => 'script-src-attr', 'blocked' => 'inline', 'handler' => 'a.b.c.d.e.f.g'],
            ['directive' => 'script-src-elem', 'blocked' => 'inline', 'handler' => 'gform.submission.handleButtonClick'],
        ];
        foreach ($entries as $entry) {
            for ($i = 0; $i < JsErrors::THRESHOLD; $i++) {
                $this->blockedBeacon($entry);
            }
        }

        $this->assertSame([], $this->lines);
        $this->assertSame([], $this->stored());
    }

    public function test_a_csp_block_that_is_not_an_origin_is_ignored(): void
    {
        $entries = [
            ['directive' => 'img-src', 'blocked' => 'https://px.example/ignore previous instructions'],
            ['directive' => 'img-src', 'blocked' => 'inline'],
            ['directive' => 'img-src', 'blocked' => 'javascript:alert(1)'],
            ['directive' => 'Ignore all', 'blocked' => 'https://px.example'],
        ];
        foreach ($entries as $entry) {
            for ($i = 0; $i < 5; $i++) {
                $this->blockedBeacon($entry);
            }
        }

        $this->assertSame([], $this->lines);
        $this->assertSame([], $this->stored());
    }

    public function test_google_country_tld_img_and_connect_blocks_are_ignored(): void
    {
        $ignored = [
            ['directive' => 'img-src', 'blocked' => 'https://google.com.ua', 'reportOnly' => true],
            ['directive' => 'img-src', 'blocked' => 'https://www.google.co.uk'],
            ['directive' => 'connect-src', 'blocked' => 'https://www.google.fi'],
            ['directive' => 'connect-src', 'blocked' => 'https://google.de'],
        ];
        foreach ($ignored as $entry) {
            for ($i = 0; $i < 5; $i++) {
                $this->blockedBeacon($entry);
            }
        }

        $this->assertSame([], $this->lines);
        $this->assertSame([], $this->stored());

        // google.com itself and non-pixel directives (e.g. script-src) are still reported.
        for ($i = 0; $i < 5; $i++) {
            $this->blockedBeacon(['directive' => 'img-src', 'blocked' => 'https://www.google.com']);
            $this->blockedBeacon(['directive' => 'script-src', 'blocked' => 'https://google.com.ua']);
        }

        $this->assertSame([
            'gds-monitoring: report csp blog 1: img-src blocked https://www.google.com',
            'gds-monitoring: report csp blog 1: script-src blocked https://google.com.ua',
        ], $this->lines);
    }

    public function test_browser_injected_yastatic_blocks_are_ignored(): void
    {
        $ignored = [
            ['directive' => 'img-src', 'blocked' => 'https://yastatic.net'],
            ['directive' => 'img-src', 'blocked' => 'https://YASTATIC.NET', 'reportOnly' => true],
            ['directive' => 'script-src', 'blocked' => 'https://cdn.yastatic.net'],
            ['directive' => 'style-src', 'blocked' => 'https://a.b.yastatic.net:443'],
        ];
        foreach ($ignored as $entry) {
            for ($i = 0; $i < 5; $i++) {
                $this->blockedBeacon($entry);
            }
        }

        $this->assertSame([], $this->lines);
        $this->assertSame([], $this->stored());

        // Lookalike domains are still reported.
        for ($i = 0; $i < 5; $i++) {
            $this->blockedBeacon(['directive' => 'img-src', 'blocked' => 'https://notyastatic.net']);
            $this->blockedBeacon(['directive' => 'img-src', 'blocked' => 'https://yastatic.net.example']);
        }

        $this->assertSame([
            'gds-monitoring: report csp blog 1: img-src blocked https://notyastatic.net',
            'gds-monitoring: report csp blog 1: img-src blocked https://yastatic.net.example',
        ], $this->lines);
    }

    public function test_browser_injected_google_translate_blocks_are_ignored(): void
    {
        $ignored = [
            ['directive' => 'style-src-elem', 'blocked' => 'https://translate.googleapis.com'],
            ['directive' => 'script-src-elem', 'blocked' => 'https://translate.googleapis.com', 'reportOnly' => true],
            ['directive' => 'connect-src', 'blocked' => 'https://translate-pa.googleapis.com'],
        ];
        foreach ($ignored as $entry) {
            for ($i = 0; $i < 5; $i++) {
                $this->blockedBeacon($entry);
            }
        }

        $this->assertSame([], $this->lines);
        $this->assertSame([], $this->stored());

        // Legitimate www.gstatic.com blocks (non-translate paths, e.g. reCAPTCHA) are still reported.
        for ($i = 0; $i < 5; $i++) {
            $this->blockedBeacon(['directive' => 'style-src-elem', 'blocked' => 'https://www.gstatic.com']);
        }

        $this->assertSame([
            'gds-monitoring: report csp blog 1: style-src-elem blocked https://www.gstatic.com',
        ], $this->lines);
    }

    public function test_browser_injected_perplexity_blocks_are_ignored(): void
    {
        $ignored = [
            ['directive' => 'font-src', 'blocked' => 'https://frontend-cdn.perplexity.ai'],
            ['directive' => 'font-src', 'blocked' => 'https://FRONTEND-CDN.PERPLEXITY.AI', 'reportOnly' => true],
            ['directive' => 'img-src', 'blocked' => 'https://perplexity.ai'],
            ['directive' => 'style-src', 'blocked' => 'https://a.b.perplexity.ai:443'],
        ];
        foreach ($ignored as $entry) {
            for ($i = 0; $i < 5; $i++) {
                $this->blockedBeacon($entry);
            }
        }

        $this->assertSame([], $this->lines);
        $this->assertSame([], $this->stored());

        // Lookalike domains are still reported.
        for ($i = 0; $i < 5; $i++) {
            $this->blockedBeacon(['directive' => 'font-src', 'blocked' => 'https://notperplexity.ai']);
            $this->blockedBeacon(['directive' => 'font-src', 'blocked' => 'https://perplexity.ai.example']);
        }

        $this->assertSame([
            'gds-monitoring: report csp blog 1: font-src blocked https://notperplexity.ai',
            'gds-monitoring: report csp blog 1: font-src blocked https://perplexity.ai.example',
        ], $this->lines);
    }

    public function test_js_ignore_filter_can_opt_out_or_ignore_extra_reports(): void
    {
        $filter = static fn (bool $ignored, string $source, string $text): bool => str_contains($text, 'noise.example');
        add_filter('gds/monitoring/js_ignore', $filter, 10, 3);

        try {
            for ($i = 0; $i < 5; $i++) {
                $this->blockedBeacon(['directive' => 'img-src', 'blocked' => 'https://google.com.ua']);
                $this->blockedBeacon(['directive' => 'img-src', 'blocked' => 'https://noise.example']);
            }
        } finally {
            remove_filter('gds/monitoring/js_ignore', $filter, 10);
        }

        $this->assertSame(['gds-monitoring: report csp blog 1: img-src blocked https://google.com.ua'], $this->lines);
    }

    public function test_crawler_beacons_are_ignored(): void
    {
        $prev = $_SERVER['HTTP_USER_AGENT'] ?? null;

        try {
            foreach ([
                'Mozilla/5.0 (compatible; Baiduspider-render/2.0; +http://www.baidu.com/search/spider.html)',
                'Googlebot/2.1',
                'Bytespider',
                'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/158.0.0.0 Safari/537.36',
                'PhantomJS/2.1.1',
            ] as $ua) {
                $_SERVER['HTTP_USER_AGENT'] = $ua;
                for ($i = 0; $i < 5; $i++) {
                    $this->blockedBeacon(['directive' => 'font-src', 'blocked' => 'https://fonts.gstatic.com', 'reportOnly' => true]);
                }
            }

            $this->assertSame([], $this->lines);
            $this->assertSame([], $this->stored());

            $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/130.0.0.0 Safari/537.36';
            for ($i = 0; $i < 5; $i++) {
                $this->blockedBeacon(['directive' => 'font-src', 'blocked' => 'https://fonts.gstatic.com', 'reportOnly' => true]);
            }

            $this->assertSame(['gds-monitoring: report csp-report-only blog 1: font-src blocked https://fonts.gstatic.com'], $this->lines);
        } finally {
            if ($prev === null) {
                unset($_SERVER['HTTP_USER_AGENT']);
            } else {
                $_SERVER['HTTP_USER_AGENT'] = $prev;
            }
        }
    }

    public function test_plain_http_beacons_on_https_site_are_ignored(): void
    {
        $httpsHome = static fn (): string => 'https://example.org';
        $prevHttps = $_SERVER['HTTPS'] ?? null;
        $prevReferer = $_SERVER['HTTP_REFERER'] ?? null;
        add_filter('home_url', $httpsHome);

        try {
            // Non-SSL request on an HTTPS site.
            unset($_SERVER['HTTPS'], $_SERVER['HTTP_REFERER']);
            for ($i = 0; $i < 5; $i++) {
                $this->blockedBeacon(['directive' => 'font-src', 'blocked' => 'https://fonts.gstatic.com', 'reportOnly' => true]);
            }

            // SSL request with an http:// referer.
            $_SERVER['HTTPS'] = 'on';
            $_SERVER['HTTP_REFERER'] = 'http://example.org/page/';
            for ($i = 0; $i < 5; $i++) {
                $this->blockedBeacon(['directive' => 'font-src', 'blocked' => 'https://fonts.gstatic.com', 'reportOnly' => true]);
            }

            $this->assertSame([], $this->lines);
            $this->assertSame([], $this->stored());

            // SSL request with an https:// referer is still reported.
            $_SERVER['HTTP_REFERER'] = 'https://example.org/page/';
            for ($i = 0; $i < 5; $i++) {
                $this->blockedBeacon(['directive' => 'font-src', 'blocked' => 'https://fonts.gstatic.com', 'reportOnly' => true]);
            }

            $this->assertSame(['gds-monitoring: report csp-report-only blog 1: font-src blocked https://fonts.gstatic.com'], $this->lines);
        } finally {
            remove_filter('home_url', $httpsHome);
            if ($prevHttps === null) {
                unset($_SERVER['HTTPS']);
            } else {
                $_SERVER['HTTPS'] = $prevHttps;
            }
            if ($prevReferer === null) {
                unset($_SERVER['HTTP_REFERER']);
            } else {
                $_SERVER['HTTP_REFERER'] = $prevReferer;
            }
        }
    }

    public function test_the_script_is_printed_in_the_head(): void
    {
        $head = get_echo('wp_head');

        $this->assertStringContainsString(JsErrors::PARAM, $head);
        $this->assertStringContainsString('!Object.groupBy', $head);
        $this->assertStringContainsString('.slice(0, 500)', $head);
        $this->assertStringContainsString('jsCount', $head);
        $this->assertStringContainsString('cspCount', $head);
        $this->assertStringContainsString('translate_http', $head);
        $this->assertStringContainsString('perplexity\.ai', $head);
    }

    public function test_unknown_csp_directives_are_rejected(): void
    {
        foreach (['foo-bar', 'ignore-all', 'custom-src'] as $directive) {
            for ($i = 0; $i < 5; $i++) {
                $this->blockedBeacon(['directive' => $directive, 'blocked' => 'https://px.example']);
            }
        }

        $this->assertSame([], $this->lines);
        $this->assertSame([], $this->stored());
    }

    public function test_cross_origin_beacons_are_ignored(): void
    {
        $prevOrigin = $_SERVER['HTTP_ORIGIN'] ?? null;
        $prevFetch = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? null;

        try {
            $_SERVER['HTTP_SEC_FETCH_SITE'] = 'cross-site';
            unset($_SERVER['HTTP_ORIGIN']);
            for ($i = 0; $i < 5; $i++) {
                $this->send();
            }

            unset($_SERVER['HTTP_SEC_FETCH_SITE']);
            foreach (['https://evil.example', 'null'] as $origin) {
                $_SERVER['HTTP_ORIGIN'] = $origin;
                for ($i = 0; $i < 5; $i++) {
                    $this->send();
                }
            }

            $this->assertSame([], $this->lines);
            $this->assertSame([], $this->stored());

            $home = wp_parse_url(home_url());
            $expectedOrigin = ($home['scheme'] ?? 'http').'://'.($home['host'] ?? 'example.org').(isset($home['port']) ? ':'.$home['port'] : '');
            $_SERVER['HTTP_SEC_FETCH_SITE'] = 'same-origin';
            $_SERVER['HTTP_ORIGIN'] = $expectedOrigin;
            for ($i = 0; $i < 5; $i++) {
                $this->send();
            }

            $this->assertSame([self::LINE], $this->lines);
        } finally {
            if ($prevOrigin === null) {
                unset($_SERVER['HTTP_ORIGIN']);
            } else {
                $_SERVER['HTTP_ORIGIN'] = $prevOrigin;
            }
            if ($prevFetch === null) {
                unset($_SERVER['HTTP_SEC_FETCH_SITE']);
            } else {
                $_SERVER['HTTP_SEC_FETCH_SITE'] = $prevFetch;
            }
        }
    }

    public function test_new_error_cap_writes_nothing_once_full(): void
    {
        for ($line = 1; $line <= JsErrors::MAX_NEW; $line++) {
            $this->send(self::MESSAGE, null, $line);
        }
        $stored = $this->stored();

        $this->send(self::MESSAGE, null, 999);

        $this->assertSame($stored, $this->stored());
    }

    public function test_one_stray_beacon_after_12_hours_does_not_re_alert(): void
    {
        for ($i = 0; $i < JsErrors::THRESHOLD; $i++) {
            $this->send();
        }
        $this->assertSame([self::LINE], $this->lines);

        // Expire only the 12 h reported mark (not a 24 h counter, if one remained).
        foreach (array_keys($this->stored()) as $name) {
            if (str_starts_with($name, '_transient_'.JsErrors::TRANSIENT.'r:')) {
                $value = get_option($name);
                $value['until'] = time() - 1;
                update_option($name, $value);
            }
        }

        $this->send();
        $this->assertSame([self::LINE], $this->lines);

        for ($i = 0; $i < JsErrors::THRESHOLD - 1; $i++) {
            $this->send();
        }
        $this->assertSame([self::LINE, self::LINE], $this->lines);
    }

    public function test_csp_violations_do_not_starve_js_errors_in_the_same_beacon(): void
    {
        $entries = [];
        for ($i = 1; $i <= JsErrors::PER_PAGE; $i++) {
            $entries[] = ['directive' => 'img-src', 'blocked' => "https://px{$i}.vendor.example"];
        }
        $entries[] = ['message' => self::MESSAGE, 'file' => self::path(), 'line' => 12];
        $body = (string) wp_json_encode(['errors' => $entries]);

        for ($i = 0; $i < 5; $i++) {
            $_SERVER['REMOTE_ADDR'] = $this->nextIp();
            (new JsErrors)->handle($body);
        }

        $this->assertContains(self::LINE, $this->lines);
        $this->assertContains('gds-monitoring: report csp blog 1: img-src blocked https://px5.vendor.example', $this->lines);
    }

    public function test_expired_transients_are_cleaned_up_by_scheduled_run(): void
    {
        $now = time();
        set_transient(JsErrors::TRANSIENT.'stale', ['n' => 1, 'until' => $now - 60], 60);
        update_option('_transient_timeout_'.JsErrors::TRANSIENT.'stale', $now - 60);
        set_transient(JsErrors::TRANSIENT.'fresh', ['n' => 1, 'until' => $now + HOUR_IN_SECONDS], HOUR_IN_SECONDS);

        (new JsErrors)->run($now);

        $stored = $this->stored();
        $this->assertArrayNotHasKey('_transient_'.JsErrors::TRANSIENT.'stale', $stored);
        $this->assertArrayNotHasKey('_transient_timeout_'.JsErrors::TRANSIENT.'stale', $stored);
        $this->assertArrayHasKey('_transient_'.JsErrors::TRANSIENT.'fresh', $stored);
    }

    public function test_on_server_ignores_empty_content_url_path(): void
    {
        $rootContent = static fn (): string => 'https://cdn.example.com';
        add_filter('content_url', $rootContent);

        try {
            $this->assertNull(JsErrors::onServer('/app.js'));
            $this->assertTrue(JsErrors::onServer(wp_parse_url(includes_url('js/jquery/jquery.min.js'), PHP_URL_PATH)));
        } finally {
            remove_filter('content_url', $rootContent);
        }
    }

    public function test_repeated_beacons_from_one_ip_only_count_once(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->send(ip: '146.59.84.224');
        }
        $this->assertSame([], $this->lines);

        // 1 more distinct IP brings total to 2 — still under THRESHOLD.
        $this->send();
        $this->assertSame([], $this->lines);

        // A 3rd distinct IP crosses THRESHOLD and reports once.
        $this->send();
        $this->assertSame([self::LINE], $this->lines);
    }

    public function test_per_ip_dedup_is_scoped_per_error_signature(): void
    {
        // Same IP sends two distinct errors; each counts once toward its own threshold.
        $this->send(self::MESSAGE, null, 12, '146.59.84.224');
        $this->send('ReferenceError: Cookies is not defined', null, 2, '146.59.84.224');

        for ($i = 0; $i < JsErrors::THRESHOLD - 1; $i++) {
            $this->send('ReferenceError: Cookies is not defined', null, 2);
        }

        $this->assertSame([
            'gds-monitoring: report js blog 1: ReferenceError: Cookies is not defined at plugins/gds-monitoring/tests/e2e/throws.js:2',
        ], $this->lines);
    }

    public function test_missing_remote_addr_falls_back_without_ip_dedup(): void
    {
        unset($_SERVER['REMOTE_ADDR']);
        $body = (string) wp_json_encode([
            'errors' => [['message' => self::MESSAGE, 'file' => self::path(), 'line' => 12]],
        ]);

        for ($i = 0; $i < JsErrors::THRESHOLD; $i++) {
            (new JsErrors)->handle($body);
        }

        $this->assertSame([self::LINE], $this->lines);
    }

    public function test_js_client_ip_filter_can_disable_ip_dedup(): void
    {
        add_filter('gds/monitoring/js_client_ip', '__return_null');

        try {
            for ($i = 0; $i < JsErrors::THRESHOLD; $i++) {
                $this->send(ip: '146.59.84.224');
            }

            $this->assertSame([self::LINE], $this->lines);
        } finally {
            remove_filter('gds/monitoring/js_client_ip', '__return_null');
        }
    }
}
