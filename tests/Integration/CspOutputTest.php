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
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['gform_submit'] = '4';
        $html = $this->page('', self::ADD_ON);

        $this->assertSame(
            ['gds-monitoring: report csp blog 1: own script blocked on POST /contact/ form 4, before the doctype: window.parent, GF_Google_Analytics.send_unique_to_gtm()'],
            $this->inspect($html)
        );
        $this->assertSame([], $this->inspect($html));
    }

    public function test_a_report_only_policy_is_reported_apart(): void
    {
        $header = str_replace('Policy:', 'Policy-Report-Only:', self::NONCE);
        $html = $this->page('<script>gtag("event")</script>');

        $this->assertSame(['gds-monitoring: report csp-report-only blog 1: own script blocked on /contact/: gtag()'], $this->inspect($html, [$header]));
        // Enforced since: reported anew, and not as report-only too.
        $this->assertSame(['gds-monitoring: report csp blog 1: own script blocked on /contact/: gtag()'], $this->inspect($html, [self::NONCE, $header]));
    }

    public function test_many_scripts_are_one_line_and_the_total_is_capped(): void
    {
        $scripts = '';
        for ($i = 0; $i < CspOutput::MAX_REPORTED + 5; $i++) {
            $scripts .= '<script id="s'.chr(97 + $i).'">1</script>';
        }

        $this->assertSame(['gds-monitoring: report csp blog 1: own script blocked on /contact/: #sa, #sb, #sc and 17 more'], $this->inspect($this->page($scripts)));
        $this->assertCount(CspOutput::MAX_REPORTED, get_option(CspOutput::OPTION));
        $this->assertSame([], $this->inspect($this->page($scripts)));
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
        $this->assertSame(['gds-monitoring: report csp blog 1: own script blocked on /contact/: '.$name], $this->inspect($this->page($body), [$header]));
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
            'after a noscript' => ['<noscript><img src="x"></noscript><script>fbq("init")</script>', self::NONCE, 'fbq()'],
            'unterminated string' => ["<script>x = 'secret.call(\n</script>", self::NONCE, 'x'],
        ];
    }

    public function test_the_buffer_passes_output_on_and_lets_it_be_discarded(): void
    {
        $check = new CspOutput;
        ob_start();
        ob_start([$check, 'buffer'], 4096);
        echo 'discarded';
        ob_clean();
        echo str_repeat('x', 5000);
        echo 'end';
        ob_end_flush();

        $this->assertSame(str_repeat('x', 5000).'end', ob_get_clean());
    }
}
