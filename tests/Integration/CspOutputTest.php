<?php

namespace GeneroWP\Monitoring\Tests\Integration;

use GeneroWP\Monitoring\Checks\CspOutput;
use GeneroWP\Monitoring\Tests\Support\TestCase;

class CspOutputTest extends TestCase
{
    private const NONCE = "Content-Security-Policy: script-src 'self' 'unsafe-inline' 'nonce-abc'; img-src *";

    private const STRICT = "Content-Security-Policy: script-src 'nonce-abc' 'strict-dynamic'";

    /** As the Gravity Forms Google Analytics add-on echoes them on `wp`. */
    private const ADD_ON = <<<'HTML'
        <script>
            window.parent[ 'ga_feed_count' ] = window.parent[ 'ga_feed_count' ] ? window.parent[ 'ga_feed_count' ] + 1 : 1;
        </script>
        <script>
            window.addEventListener( "googleanalytics/script_loaded", function() {
                window.parent.GF_Google_Analytics.send_unique_to_gtm( '120', '3', {"name":"Ada O'Hara \"x\" secret.call(","email":"ada@example.org"}, 'gravityFormSubmission' );
            } );
        </script>
        HTML;

    /** @var array<string,mixed> */
    private array $server = [];

    public function set_up(): void
    {
        parent::set_up();
        $this->server = $_SERVER;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/contact/?email=ada@example.org';
        delete_option(CspOutput::OPTION);
    }

    public function tear_down(): void
    {
        $_SERVER = $this->server;
        $_POST = [];
        parent::tear_down();
    }

    private function page(string $body, string $before = ''): string
    {
        return $before.'<!DOCTYPE html><html><head><title>Contact</title></head><body>'.$body.'</body></html>';
    }

    /**
     * @param  list<string>  $headers
     * @return list<string>
     */
    private function inspect(string $html, array $headers = [self::NONCE]): array
    {
        $this->lines = [];
        (new CspOutput)->inspect($html, $headers);

        return $this->lines;
    }

    public function test_a_form_add_ons_scripts_are_reported_once_without_what_was_typed(): void
    {
        $post = self::factory()->post->create();
        $this->go_to('/?p='.$post);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $form = (int) \GFAPI::add_form(['title' => 'Contact', 'fields' => []]);
        $_POST['gform_submit'] = (string) $form;
        $html = $this->page('', self::ADD_ON);

        $this->assertSame(
            ["gds-monitoring: report csp blog 1: own script blocked on POST post {$post} form {$form}, before the doctype: window.parent, GF_Google_Analytics.send_unique_to_gtm()"],
            $this->inspect($html)
        );
        $this->assertSame([], $this->inspect($html));
    }

    public function test_a_report_only_policy_is_reported_apart(): void
    {
        $header = str_replace('Policy:', 'Policy-Report-Only:', self::NONCE);
        $html = $this->page('<script>gtag("event")</script>');

        $this->assertSame(['gds-monitoring: report csp-report-only blog 1: own script blocked on a listing: gtag()'], $this->inspect($html, [$header]));
        // Enforced since: reported anew, and not as report-only too.
        $this->assertSame(['gds-monitoring: report csp blog 1: own script blocked on a listing: gtag()'], $this->inspect($html, [self::NONCE, $header]));
    }

    public function test_many_scripts_are_one_line_and_the_total_is_capped(): void
    {
        $scripts = '';
        for ($i = 0; $i < CspOutput::MAX_REPORTED + 5; $i++) {
            $scripts .= '<script id="s'.chr(97 + $i).'">1</script>';
        }

        $this->assertSame([
            'gds-monitoring: report csp-report-only blog 1: more than 20 own scripts blocked in 12 h: the rest are not reported',
            'gds-monitoring: report csp-report-only blog 1: own script blocked on a listing: #sa, #sb, #sc and 17 more',
        ], $this->inspect($this->page($scripts), [str_replace('Policy:', 'Policy-Report-Only:', self::NONCE)]));
        $this->assertSame([], $this->inspect($this->page($scripts), [str_replace('Policy:', 'Policy-Report-Only:', self::NONCE)]));
        // The enforced policy has an allowance of its own.
        $this->assertCount(1, $this->inspect($this->page('<script>fbq("init")</script>')));
    }

    public function test_an_id_that_varies_by_number_is_one_script(): void
    {
        $this->assertCount(1, $this->inspect($this->page('<script id="slider-12">1</script>')));
        $this->assertSame([], $this->inspect($this->page('<script id="slider-13">1</script>')));
    }

    /**
     * @dataProvider typed
     */
    public function test_what_a_visitor_typed_is_never_a_name(string $script, string $name = 'unnamed'): void
    {
        $this->assertSame(['gds-monitoring: report csp blog 1: own script blocked on a listing: '.$name], $this->inspect($this->page($script), [self::STRICT]));
    }

    /**
     * @return array<string,list<string>>
     */
    public function typed(): array
    {
        return [
            'double quote regex' => ['<script>var q=/"/g, entry={"name":"Ada Lovelace(CEO)"};track(entry)</script>', 'q'],
            'single quote regex' => ["<script>var q=/'/g, entry={'name':'Ada Lovelace(CEO)'};track(entry)</script>", 'q'],
            'character class regex' => ['<script>var q=/["\']/g, entry={"name":"Ada Lovelace(CEO)"};track(entry)</script>', 'q'],
            'line break in a string' => ["<script>var n = \"Ada\nLovelace(CEO)\";</script>", 'n'],
            'entities' => ['<script>var n = {&quot;name&quot;:&quot;Ada Lovelace(CEO)&quot;};</script>', 'n'],
            'apostrophe' => ["<script>var n = 'Ada O'Hara(CEO)';</script>", 'n'],
            'balanced apostrophes' => ["<script>var n = 'Ada O'Hara(CEO) 'x';</script>", 'n'],
            'comment closed early' => ['<script>/* Ada */ Lovelace(CEO) */ track()</script>'],
            'template literal' => ['<script>`Ada ${a} Lovelace(CEO)`</script>'],
            'data: file' => ['<script src="data:text/javascript;base64,dCgiQWRhIik="></script>', 'data: script'],
        ];
    }

    /**
     * @dataProvider sent
     */
    public function test_a_name_the_visitor_sent_is_not_used(string $sent, string $script, string $name): void
    {
        $_POST['input_3'] = ['1' => $sent];

        $this->assertSame(['gds-monitoring: report csp blog 1: own script blocked on a listing: '.$name], $this->inspect($this->page($script), [self::STRICT]));
    }

    /**
     * @return array<string,list<string>>
     */
    public function sent(): array
    {
        return [
            // Not track(): sending that too would give the script another name.
            'function' => ["Ada\nLovelace(CEO)", "<script>// Ada\nLovelace(CEO)\ntrack()</script>", 'unnamed'],
            'id' => ['ada-lovelace', '<script id="ada-lovelace">track()</script>', 'track()'],
            'file' => ['Ada Lovelace', '<script src="https://vendor.example/t/Ada%20Lovelace/a.js"></script>', 'https://vendor.example/…'],
        ];
    }

    public function test_a_form_that_does_not_exist_is_not_named(): void
    {
        $_POST['gform_submit'] = '1000000000';

        $this->assertSame(['gds-monitoring: report csp blog 1: own script blocked on a listing: fbq()'], $this->inspect($this->page('<script>fbq("init")</script>')));
    }

    /**
     * @dataProvider allowed
     */
    public function test_a_script_the_policy_allows_is_not_reported(string $body, string $header): void
    {
        $this->assertSame([], $this->inspect($this->page($body), [$header]));
    }

    /**
     * @return array<string,array{string,string}>
     */
    public function allowed(): array
    {
        $hash = base64_encode(hash('sha256', "a()\n", true));

        return [
            'nonce' => ['<script nonce="abc">a()</script>', self::NONCE],
            'event handler allowed apart' => ['<a onclick="a()">x</a>', "Content-Security-Policy: script-src 'nonce-abc'; script-src-attr 'unsafe-inline'"],
            'event handler by hash' => ['<a onclick="a()">x</a>', "Content-Security-Policy: script-src-attr 'unsafe-hashes' 'sha256-".base64_encode(hash('sha256', 'a()', true))."'"],
            'event handlers not run' => ['<noscript><a onclick="a()">x</a></noscript><a onclick="">x</a><a on-click="a()">x</a><a once="a()" online="a()">x</a>', self::NONCE],
            'nonce keyword in capitals' => ['<script nonce="abc">a()</script>', "Content-Security-Policy: script-src 'NONCE-abc'"],
            'nomodule' => ['<script nomodule>a()</script>', self::NONCE],
            'unsafe-inline without a nonce' => ['<script>a()</script>', "Content-Security-Policy: script-src 'self' 'unsafe-inline'"],
            'no directive for scripts' => ['<script>a()</script>', "Content-Security-Policy: img-src 'self'"],
            'another header' => ['<script>a()</script>', 'X-Frame-Options: SAMEORIGIN'],
            'hash' => ["<script>a()\r\n</script>", "Content-Security-Policy: script-src 'nonce-abc' 'sha256-{$hash}'"],
            'data' => ['<script type="application/ld+json">{}</script><script type="text/plain">a()</script>', self::NONCE],
            'empty' => ['<script> </script>', self::NONCE],
            'not run' => ['<noscript><script>a()</script></noscript><template><script>a()</script></template><!-- <script>a()</script> --><textarea><script>a()</script></textarea>', self::NONCE],
            'file, hosts decide' => ['<script src="https://vendor.example/a.js"></script>', self::NONCE],
            'file with a nonce' => ['<script src="/a.js" nonce="abc"></script>', self::STRICT],
        ];
    }

    /**
     * @dataProvider notAllowed
     */
    public function test_a_script_the_policy_blocks_is_named(string $body, string $header, string $name): void
    {
        $this->assertSame(['gds-monitoring: report csp blog 1: own script blocked on a listing: '.$name], $this->inspect($this->page($body), [$header]));
    }

    /**
     * @return array<string,array{string,string,string}>
     */
    public function notAllowed(): array
    {
        return [
            'another nonce' => ['<script nonce="old">fbq("init")</script>', self::NONCE, 'fbq()'],
            'no unsafe-inline' => ['<script>fbq("init")</script>', "content-security-policy: default-src 'self'", 'fbq()'],
            'script-src-elem over script-src' => ['<script>fbq("init")</script>', "Content-Security-Policy: script-src 'unsafe-inline'; script-src-elem 'self'", 'fbq()'],
            'second policy' => ['<script>fbq("init")</script>', "Content-Security-Policy: script-src 'unsafe-inline', script-src 'self'", 'fbq()'],
            'file under strict-dynamic, without its query' => ['<script src="https://vendor.example/a.js?email=ada@example.org"></script>', self::STRICT, 'https://vendor.example/a.js'],
            'variable' => ['<script>var settings = {"a": "b"}</script>', self::NONCE, 'settings'],
            'file by package and version' => ['<script src="https://unpkg.com/leaflet@1.9.4/a.js"></script>', self::STRICT, 'https://unpkg.com/leaflet @1.9.4/a.js'],
            'file with a password' => ['<script src="https://user:pass@vendor.example/a.js"></script>', self::STRICT, 'https://vendor.example/a.js'],
            'after a comment' => ["<script>/* a */ // b\n fbq('init')</script>", self::NONCE, 'fbq()'],
            'nomodule on a module' => ['<script type="module" nomodule>fbq("init")</script>', self::NONCE, 'fbq()'],
            'event handler' => ['<button onclick="gform.submission.handleButtonClick(this);">Send</button>', self::NONCE, 'onclick gform.submission.handleButtonClick()'],
            'event handler holding a value' => ['<a onclick="track(&quot;Ada Lovelace(CEO)&quot;)">x</a>', self::NONCE, 'onclick track()'],
            'event handler, hash without unsafe-hashes' => ['<a onclick="a()">x</a>', "Content-Security-Policy: script-src-attr 'sha256-".base64_encode(hash('sha256', 'a()', true))."'", 'onclick a()'],
            'after a noscript' => ['<noscript><img src="x"></noscript><script>fbq("init")</script>', self::NONCE, 'fbq()'],
            'unterminated string' => ["<script>x = 'secret.call(\n</script>", self::NONCE, 'x'],
        ];
    }

    public function test_page_views_are_checked_once_a_minute_and_submissions_always(): void
    {
        delete_transient(CspOutput::CHECKED);
        (new CspOutput)->finish();
        $this->assertTrue(CspOutput::due(), 'a request without a page');

        $check = new CspOutput;
        $check->keep($this->page(''));
        $check->finish();
        $this->assertFalse(CspOutput::due());

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->assertTrue(CspOutput::due());
    }

    public function test_no_buffer_is_opened_without_a_policy(): void
    {
        $level = ob_get_level();
        (new CspOutput)->start();

        $this->assertSame($level, ob_get_level());
    }

    public function test_the_buffer_passes_output_on_and_lets_it_be_discarded(): void
    {
        $check = new CspOutput;
        ob_start();
        ob_start([$check, 'buffer']);
        echo 'discarded';
        ob_clean();
        echo str_repeat('x', 5000);
        echo 'end';
        $check->stop();

        $this->assertSame(str_repeat('x', 5000).'end', ob_get_clean());
    }

    public function test_a_buffer_the_theme_left_open_is_not_closed(): void
    {
        $check = new CspOutput;
        ob_start();
        ob_start([$check, 'buffer']);
        ob_start(fn (string $html): string => str_replace('<script', '<script nonce="abc"', $html));
        $level = ob_get_level();
        $check->stop();
        $this->assertSame($level, ob_get_level());

        echo '<script>a()</script>';
        ob_end_flush();
        ob_end_flush();
        $this->assertSame('<script nonce="abc">a()</script>', ob_get_clean());
    }
}
