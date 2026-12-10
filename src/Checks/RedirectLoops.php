<?php

namespace GeneroWP\Monitoring\Checks;

use GeneroWP\Monitoring\Log;

/**
 * Catches WordPress-originated redirect loops and the HTTPS/HTTP option drift
 * that triggers them:
 *
 * - On frontend GET/HEAD requests (`x_redirect_by`, priority 1 — before any
 *   hardening plugin strips the header), reports a redirect to the exact same
 *   URL or an HTTPS -> HTTP downgrade on the same host (which loops in any
 *   browser with HSTS). POST redirects (PRG) are left alone.
 * - Hourly, on sites known to serve HTTPS, reports a plain `http://` `home`
 *   or `siteurl` option (which WP-CLI reads raw, bypassing `set_url_scheme()`)
 *   and any `http://` URLs cached in Polylang's `pll_languages_list` transient.
 */
final class RedirectLoops implements Check, Scheduled
{
    /** Set once per site when an ordinary request arrives over HTTPS. */
    public const HTTPS_SEEN = 'gds_monitoring_https_seen';

    /** Polylang's cached language list transient. */
    public const PLL_TRANSIENT = 'pll_languages_list';

    public function register(): void
    {
        add_action('init', [$this, 'recordHttps'], 20);
        add_filter('x_redirect_by', [$this, 'inspect'], 1, 3);
    }

    public function recordHttps(): void
    {
        if (wp_doing_cron() || (defined('WP_CLI') && WP_CLI) || ! is_ssl()) {
            return;
        }

        if (! get_option(self::HTTPS_SEEN)) {
            update_option(self::HTTPS_SEEN, 1, true);
        }
    }

    /**
     * Inspects a redirect right before WordPress sends the Location header.
     * Always returns $xRedirectBy untouched.
     *
     * @param  string|false  $xRedirectBy
     * @return string|false
     */
    public function inspect($xRedirectBy, int $status, string $location)
    {
        if ($location === '' || is_admin() || wp_doing_cron() || wp_doing_ajax()) {
            return $xRedirectBy;
        }

        if ((defined('WP_CLI') && WP_CLI) || (defined('REST_REQUEST') && REST_REQUEST)) {
            return $xRedirectBy;
        }

        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? ''));
        if ($method !== 'GET' && $method !== 'HEAD') {
            return $xRedirectBy;
        }

        $currentScheme = is_ssl() ? 'https' : 'http';
        // Domain-alias multisite setups (e.g. sunrise.php) rewrite HTTP_HOST to
        // the primary site domain and stash the client's host in HTTP_HOST_ORIGINAL.
        $rawHost = trim((string) ($_SERVER['HTTP_HOST_ORIGINAL'] ?? ''));
        if ($rawHost === '') {
            $rawHost = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
        }
        if ($rawHost === '') {
            $rawHost = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        }
        $currentHost = self::normalizeHost($rawHost, $currentScheme);
        if ($currentHost === '') {
            return $xRedirectBy;
        }

        $requestUri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        [$currentPath, $currentQuery] = array_pad(explode('?', $requestUri, 2), 2, '');
        $currentPath = $currentPath === '' ? '/' : $currentPath;

        $resolved = self::resolveLocation($location, $currentScheme, $currentHost);
        if ($resolved === null) {
            return $xRedirectBy;
        }

        $parts = wp_parse_url($resolved);
        if (! is_array($parts) || empty($parts['host'])) {
            return $xRedirectBy;
        }

        $targetScheme = strtolower((string) ($parts['scheme'] ?? $currentScheme));
        if ($targetScheme !== 'http' && $targetScheme !== 'https') {
            return $xRedirectBy;
        }

        $targetRawHost = $parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        $targetHost = self::normalizeHost($targetRawHost, $targetScheme);
        if ($targetHost !== $currentHost) {
            return $xRedirectBy;
        }

        $targetPath = (string) ($parts['path'] ?? '');
        $targetPath = $targetPath === '' ? '/' : $targetPath;
        $targetQuery = (string) ($parts['query'] ?? '');

        $by = is_string($xRedirectBy) && $xRedirectBy !== '' ? Log::clean($xRedirectBy, 40) : 'unknown';
        $safePath = Log::clean($currentPath, 60);

        if ($currentScheme === 'https' && $targetScheme === 'http') {
            $safeTarget = Log::clean('http://'.$targetHost.$targetPath, 80);
            Reports::write(
                'redirect',
                sprintf('%d https downgrade (%s): %s -> %s', $status, $by, $safePath, $safeTarget),
                'redirect-downgrade'
            );

            return $xRedirectBy;
        }

        if ($targetScheme === $currentScheme && $targetPath === $currentPath && $targetQuery === $currentQuery) {
            Reports::write(
                'redirect',
                sprintf('%d self-redirect (%s): %s', $status, $by, $safePath),
                'redirect-self'
            );
        }

        return $xRedirectBy;
    }

    public function perSite(): bool
    {
        return true;
    }

    public function run(int $now): void
    {
        if (! $this->isHttpsSite()) {
            return;
        }

        $home = (string) get_option('home', '');
        $siteurl = (string) get_option('siteurl', '');

        $badOptions = [];
        if (str_starts_with($home, 'http://')) {
            $badOptions[] = 'home';
        }
        if (str_starts_with($siteurl, 'http://')) {
            $badOptions[] = 'siteurl';
        }

        if ($badOptions !== []) {
            $sample = str_starts_with($home, 'http://') ? $home : $siteurl;
            Reports::write(
                'redirect',
                sprintf('http %s option on https site: %s', implode(', ', $badOptions), Log::clean($sample, 80)),
                'redirect-http-option',
                $now
            );
        }

        $languages = get_transient(self::PLL_TRANSIENT);
        if (! is_array($languages)) {
            return;
        }

        $httpUrls = [];
        foreach ($languages as $lang) {
            if (! is_array($lang)) {
                continue;
            }
            foreach (['home_url', 'search_url'] as $field) {
                if (isset($lang[$field]) && is_string($lang[$field]) && str_starts_with($lang[$field], 'http://')) {
                    $httpUrls[] = $lang[$field];
                }
            }
        }

        if ($httpUrls !== []) {
            $httpUrls = array_values(array_unique($httpUrls));
            Reports::write(
                'redirect',
                sprintf('http url in %s (%d): %s', self::PLL_TRANSIENT, count($httpUrls), Log::clean($httpUrls[0], 80)),
                'redirect-pll-http',
                $now
            );
        }
    }

    private function isHttpsSite(): bool
    {
        if (get_option(self::HTTPS_SEEN)) {
            return true;
        }

        // Bedrock defines WP_HOME/WP_SITEURL with https:// even on multisite
        // where WordPress doesn't apply them to per-blog home/siteurl options.
        if (defined('WP_HOME') && str_starts_with((string) constant('WP_HOME'), 'https://')) {
            return true;
        }

        if (defined('WP_SITEURL') && str_starts_with((string) constant('WP_SITEURL'), 'https://')) {
            return true;
        }

        return str_starts_with((string) get_option('home', ''), 'https://')
            || str_starts_with((string) get_option('siteurl', ''), 'https://');
    }

    private static function resolveLocation(string $location, string $scheme, string $host): ?string
    {
        if (str_starts_with($location, '//')) {
            return $scheme.':'.$location;
        }

        if (str_starts_with($location, '/')) {
            return $scheme.'://'.$host.$location;
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $location)) {
            return $location;
        }

        return null;
    }

    private static function normalizeHost(string $host, string $scheme): string
    {
        $host = strtolower(trim($host));
        if ($scheme === 'http' && str_ends_with($host, ':80')) {
            return substr($host, 0, -3);
        }
        if ($scheme === 'https' && str_ends_with($host, ':443')) {
            return substr($host, 0, -4);
        }

        return $host;
    }
}
