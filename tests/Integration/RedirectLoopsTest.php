<?php

namespace GeneroWP\Monitoring\Tests\Integration;

use GeneroWP\Monitoring\Checks\RedirectLoops;
use GeneroWP\Monitoring\Plugin;
use GeneroWP\Monitoring\Tests\Support\TestCase;

class RedirectLoopsTest extends TestCase
{
    /** @var array<string,mixed> */
    private array $originalServer = [];

    /** @var list<array{0:string,1:callable,2:int}> */
    private array $filters = [];

    public function set_up(): void
    {
        parent::set_up();
        $this->originalServer = $_SERVER;
        $this->filters = [];
        delete_option(RedirectLoops::HTTPS_SEEN);
        delete_transient(RedirectLoops::PLL_TRANSIENT);
    }

    public function tear_down(): void
    {
        foreach ($this->filters as [$hook, $callback, $priority]) {
            remove_filter($hook, $callback, $priority);
        }
        $_SERVER = $this->originalServer;
        delete_option(RedirectLoops::HTTPS_SEEN);
        delete_transient(RedirectLoops::PLL_TRANSIENT);
        parent::tear_down();
    }

    /**
     * Overrides home/siteurl after WP core's _config_wp_home/_config_wp_siteurl
     * (which wp-env binds to WP_HOME/WP_SITEURL on single-site installs).
     */
    private function overrideSiteUrls(string $home, string $siteurl): void
    {
        $homeCb = static fn (): string => $home;
        $siteCb = static fn (): string => $siteurl;
        add_filter('option_home', $homeCb, 20);
        add_filter('option_siteurl', $siteCb, 20);
        $this->filters[] = ['option_home', $homeCb, 20];
        $this->filters[] = ['option_siteurl', $siteCb, 20];
    }

    /**
     * @return list<string>
     */
    private function redirectLines(): array
    {
        return array_values(array_filter(
            $this->lines,
            fn (string $line): bool => str_contains($line, 'report redirect')
        ));
    }

    private function setRequest(string $method, string $host, string $uri, bool $https = true): void
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['HTTP_HOST'] = $host;
        $_SERVER['REQUEST_URI'] = $uri;
        if ($https) {
            $_SERVER['HTTPS'] = 'on';
        } else {
            unset($_SERVER['HTTPS']);
            $_SERVER['SERVER_PORT'] = '80';
        }
    }

    public function test_https_to_http_downgrade_on_same_host_is_reported_and_throttled(): void
    {
        $this->setRequest('GET', 'snellmanpetfood.com', '/sv/', true);

        $returned = apply_filters('x_redirect_by', 'Polylang Pro', 301, 'http://snellmanpetfood.com/sv/');
        // Second looping hit within 12h is throttled.
        apply_filters('x_redirect_by', 'Polylang Pro', 301, 'http://snellmanpetfood.com/sv/');

        $this->assertSame('Polylang Pro', $returned);
        $this->assertSame([
            'gds-monitoring: report redirect blog 1: 301 https downgrade (Polylang Pro): /sv/ -> http://snellmanpetfood.com/sv/',
        ], $this->redirectLines());
    }

    public function test_exact_self_redirect_is_reported_including_relative_and_fragment_targets(): void
    {
        $this->setRequest('GET', 'snellmanpetfood.com', '/sv/', true);

        apply_filters('x_redirect_by', 'WordPress', 301, '/sv/#section');

        $this->assertSame([
            'gds-monitoring: report redirect blog 1: 301 self-redirect (WordPress): /sv/',
        ], $this->redirectLines());
    }

    public function test_query_strings_are_omitted_from_redirect_reports(): void
    {
        $this->setRequest('GET', 'snellmanpetfood.com', '/sv/?token=secret123', true);

        apply_filters('x_redirect_by', 'Polylang Pro', 302, 'http://snellmanpetfood.com/sv/?token=secret123');

        $this->assertSame([
            'gds-monitoring: report redirect blog 1: 302 https downgrade (Polylang Pro): /sv/ -> http://snellmanpetfood.com/sv/',
        ], $this->redirectLines());
    }

    public function test_normal_redirects_are_not_reported(): void
    {
        // Trailing-slash canonicalization
        $this->setRequest('GET', 'snellmanpetfood.com', '/sv', true);
        apply_filters('x_redirect_by', 'WordPress', 301, 'https://snellmanpetfood.com/sv/');

        // Query-stripping redirect
        $this->setRequest('GET', 'snellmanpetfood.com', '/sv/?add-to-cart=10', true);
        apply_filters('x_redirect_by', 'WordPress', 302, 'https://snellmanpetfood.com/sv/');

        // Cross-host (www -> apex)
        $this->setRequest('GET', 'www.snellmanpetfood.com', '/sv/', true);
        apply_filters('x_redirect_by', 'WordPress', 301, 'https://snellmanpetfood.com/sv/');

        // HTTP -> HTTPS upgrade
        $this->setRequest('GET', 'snellmanpetfood.com', '/sv/', false);
        apply_filters('x_redirect_by', 'WordPress', 301, 'https://snellmanpetfood.com/sv/');

        // External HTTP link
        $this->setRequest('GET', 'snellmanpetfood.com', '/out/', true);
        apply_filters('x_redirect_by', 'Redirection', 302, 'http://partner.example/');

        // POST -> GET (PRG) back to the same URL
        $this->setRequest('POST', 'snellmanpetfood.com', '/sv/mitt-konto/', true);
        apply_filters('x_redirect_by', 'WordPress', 302, 'https://snellmanpetfood.com/sv/mitt-konto/');

        $this->assertSame([], $this->redirectLines());
    }

    public function test_redirect_host_filter_overrides_current_host_for_domain_aliases(): void
    {
        $this->setRequest('GET', 'www.beamex.com', '/fi/tuotteet/?utm_source=monitoring', true);

        $receivedHost = null;
        $hostCb = static function (string $host) use (&$receivedHost): string {
            $receivedHost = $host;

            return 'www.beamex.cn';
        };
        add_filter('gds/monitoring/redirect_host', $hostCb, 10);
        $this->filters[] = ['gds/monitoring/redirect_host', $hostCb, 10];

        // Cross-host canonical redirect from aliased host to rewritten HTTP_HOST is not a self-redirect.
        apply_filters(
            'x_redirect_by',
            'Polylang Domains Canonical',
            301,
            'https://www.beamex.com/fi/tuotteet/?utm_source=monitoring'
        );

        $this->assertSame('www.beamex.com', $receivedHost);
        $this->assertSame([], $this->redirectLines());

        // Redirect back to the filtered original host is still a real self-redirect.
        apply_filters(
            'x_redirect_by',
            'Polylang Domains Canonical',
            301,
            'https://www.beamex.cn/fi/tuotteet/?utm_source=monitoring'
        );

        $this->assertSame([
            'gds-monitoring: report redirect blog 1: 301 self-redirect (Polylang Domains Canonical): /fi/tuotteet/',
        ], $this->redirectLines());
    }

    public function test_hourly_check_is_silent_on_plain_http_sites(): void
    {
        $this->overrideSiteUrls('http://example.org', 'http://example.org');
        set_transient(RedirectLoops::PLL_TRANSIENT, [
            ['slug' => 'sv', 'home_url' => 'http://example.org/sv/'],
        ]);

        Plugin::schedule()->run(time());

        $this->assertSame([], $this->redirectLines());
    }

    public function test_hourly_check_reports_http_options_and_polylang_urls_on_https_site(): void
    {
        $this->setRequest('GET', 'snellmanpetfood.com', '/', true);
        (new RedirectLoops)->recordHttps();
        $this->assertNotEmpty(get_option(RedirectLoops::HTTPS_SEEN));

        $this->overrideSiteUrls('http://snellmanpetfood.com', 'http://snellmanpetfood.com/wp');
        set_transient(RedirectLoops::PLL_TRANSIENT, [
            ['slug' => 'fi', 'home_url' => 'http://snellmanpetfood.com/', 'search_url' => 'http://snellmanpetfood.com/'],
            ['slug' => 'sv', 'home_url' => 'http://snellmanpetfood.com/sv/', 'search_url' => 'http://snellmanpetfood.com/sv/'],
        ]);

        Plugin::schedule()->run(time());

        $this->assertSame([
            'gds-monitoring: report redirect blog 1: http home, siteurl option on https site: http://snellmanpetfood.com',
            'gds-monitoring: report redirect blog 1: http url in pll_languages_list (2): http://snellmanpetfood.com/',
        ], $this->redirectLines());
    }

    public function test_hourly_check_reports_mixed_home_and_siteurl_without_https_seen(): void
    {
        $this->overrideSiteUrls('https://snellmanpetfood.com', 'http://snellmanpetfood.com/wp');

        Plugin::schedule()->run(time());

        $this->assertSame([
            'gds-monitoring: report redirect blog 1: http siteurl option on https site: http://snellmanpetfood.com/wp',
        ], $this->redirectLines());
    }

    public function test_hourly_check_ignores_svg_xmlns_in_polylang_flag_when_urls_are_https(): void
    {
        $this->setRequest('GET', 'snellmanpetfood.com', '/', true);
        (new RedirectLoops)->recordHttps();
        $this->overrideSiteUrls('https://snellmanpetfood.com', 'https://snellmanpetfood.com/wp');
        set_transient(RedirectLoops::PLL_TRANSIENT, [
            [
                'slug' => 'sv',
                'home_url' => 'https://snellmanpetfood.com/sv/',
                'search_url' => 'https://snellmanpetfood.com/sv/',
                'flag' => '<svg xmlns="http://www.w3.org/2000/svg"></svg>',
            ],
        ]);

        Plugin::schedule()->run(time());

        $this->assertSame([], $this->redirectLines());
    }
}
