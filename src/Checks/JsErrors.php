<?php

namespace GeneroWP\Monitoring\Checks;

use GeneroWP\Monitoring\Log;

/**
 * Errors thrown in visitors' browsers by the site's own scripts: a deploy that
 * broke the theme's bundle, a plugin update whose script throws. A small
 * inline script sends a page view's errors in one beacon as the page is left;
 * an error sent from THRESHOLD distinct client IPs within a day is reported,
 * then not again for 12 h.
 *
 * Only errors in a same-origin .js file that is on the server count. Left
 * out: browsers older than the site's build target (missing Object.groupBy:
 * before Safari 17.4, Chrome 117, Firefox 119), browser extensions, scripts from
 * other domains (their errors read only "Script error."), inline scripts
 * (GTM's custom HTML tags among them), and a visitor's dropped connection
 * rejecting a fetch().
 *
 * A same-origin script or stylesheet that failed to load counts when the file
 * isn't on the server: a cached page naming a bundle the last deploy removed.
 * One that is there failed on the visitor's connection, and is left out.
 *
 * A request to another origin that the site's Content Security Policy blocked
 * is reported as `report csp`, by directive and origin: a vendor's pixel or
 * endpoint added in GTM that the policy doesn't list fails silently otherwise.
 *
 * The beacon is answered as this plugin loads, before other plugins and the
 * theme, so a broken script on a busy site costs little more than WordPress's
 * core per page view. Nothing is stored in the visitor's browser and nothing
 * about the visitor is kept.
 */
final class JsErrors implements Check, Scheduled
{
    /** The query parameter the beacon is posted with, to the site's home. */
    public const PARAM = 'gds-monitoring-js-error';

    /** The message the script sends for a file that failed to load. */
    public const MISSING = 'failed to load';

    public const THRESHOLD = 3;

    /** Errors one page view sends at most, separately for JS errors and CSP blocks. */
    public const PER_PAGE = 5;

    /** A body longer than this is cut, and then isn't JSON. */
    public const MAX_BODY = 8192;

    /** Errors first seen in an hour that get counted; more are ignored. */
    public const MAX_NEW = 100;

    /** Lines in 12 h; one more says the rest weren't reported. */
    public const MAX_LINES = 10;

    /** Transients' prefix, when there's neither APCu nor an object cache. */
    public const TRANSIENT = 'gds_monitoring_js_';

    public const GROUP = 'gds_monitoring_js';

    /** CSP fetch and navigation directives accepted in violation beacons. */
    private const CSP_DIRECTIVES = [
        'default-src',
        'script-src',
        'script-src-elem',
        'script-src-attr',
        'style-src',
        'style-src-elem',
        'style-src-attr',
        'img-src',
        'connect-src',
        'font-src',
        'frame-src',
        'media-src',
        'object-src',
        'worker-src',
        'child-src',
        'form-action',
        'manifest-src',
        'frame-ancestors',
        'base-uri',
        'navigate-to',
        'prefetch-src',
    ];

    /** Directives where scheme-based blocks (blob:, data:) indicate real site issues rather than extension noise. */
    private const CSP_SCHEME_DIRECTIVES = [
        'media-src',
        'worker-src',
        'child-src',
        'frame-src',
        'img-src',
        'font-src',
        'connect-src',
        'object-src',
        'manifest-src',
    ];

    /**
     * Datacenter crawler CIDRs whose headless link-inspection bots spoof
     * standard mobile Chrome/Safari User-Agents and rotate across multiple IPs
     * (bypassing both the UA filter and per-IP deduplication).
     *
     * Meta Platforms, Inc. (AS32934): `whois -h whois.radb.net -- '-i origin AS32934'`.
     */
    private const IGNORED_CIDRS = [
        '31.13.24.0/21',
        '31.13.64.0/18',
        '45.64.40.0/22',
        '57.141.0.0/19',
        '57.141.32.0/22',
        '57.144.0.0/14',
        '66.220.144.0/20',
        '69.63.176.0/20',
        '69.171.224.0/19',
        '74.119.76.0/22',
        '102.132.96.0/20',
        '103.4.96.0/22',
        '129.134.0.0/16',
        '147.75.208.0/20',
        '157.240.0.0/16',
        '163.70.128.0/17',
        '163.77.128.0/17',
        '173.252.64.0/18',
        '179.60.192.0/22',
        '185.60.216.0/22',
        '185.89.216.0/22',
        '204.15.20.0/22',
        '2401:db00::/32',
        '2620:0:1c00::/40',
        '2803:6080::/29',
        '2a03:2880::/31',
        '2a03:2887:ff2c::/47',
        '2a03:83e0::/30',
        '2a10:f781:10:cee0::/64',
    ];

    public function register(): void
    {
        add_action('wp_head', [$this, 'print'], 1);

        if (self::requested()) {
            if (! did_action('muplugins_loaded')) {
                add_action('muplugins_loaded', [$this, 'respond'], PHP_INT_MAX);
            } elseif (! did_action('plugins_loaded')) {
                add_action('plugins_loaded', [$this, 'respond'], PHP_INT_MAX);
            } else {
                $this->respond();
            }
        }
    }

    public function respond(): void
    {
        $this->handle((string) file_get_contents('php://input', false, null, 0, self::MAX_BODY));
        status_header(204);
        header('Cache-Control: no-store');
        exit;
    }

    public function perSite(): bool
    {
        return true;
    }

    /**
     * Removes expired transient rows left behind when falling back to wp_options.
     */
    public function run(int $now): void
    {
        if (self::apcu() || wp_using_ext_object_cache()) {
            return;
        }

        global $wpdb;

        $timeoutPrefix = '_transient_timeout_'.self::TRANSIENT;
        $expired = $wpdb->get_col($wpdb->prepare(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) <= %d LIMIT 500",
            $wpdb->esc_like($timeoutPrefix).'%',
            $now
        ));
        if (! $expired) {
            return;
        }

        $names = [];
        foreach ($expired as $timeoutName) {
            $timeoutName = (string) $timeoutName;
            $names[] = $timeoutName;
            $names[] = '_transient_'.substr($timeoutName, strlen('_transient_timeout_'));
        }

        $placeholders = implode(', ', array_fill(0, count($names), '%s'));
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name IN ({$placeholders})",
            $names
        ));
        foreach ($names as $name) {
            wp_cache_delete($name, 'options');
        }
    }

    private static function requested(): bool
    {
        return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_GET[self::PARAM]); // phpcs:ignore WordPress.Security.NonceVerification
    }

    /**
     * Ignore beacons from search crawlers/spiders and headless scanners
     * (non-standard renderers), cross-origin requests, and plain-HTTP requests
     * on an HTTPS site (where an HTTPS CSP is mismatched).
     */
    private static function ignoredRequest(): bool
    {
        $ua = is_string($_SERVER['HTTP_USER_AGENT'] ?? null) ? $_SERVER['HTTP_USER_AGENT'] : '';
        if ($ua !== '' && preg_match('/bot|crawl|spider|slurp|lighthouse|headlesschrome|phantomjs|playwright|puppeteer/i', $ua)) {
            return true;
        }

        $ip = self::clientIp();
        if ($ip !== null && self::ignoredIp($ip)) {
            return true;
        }

        $fetchSite = is_string($_SERVER['HTTP_SEC_FETCH_SITE'] ?? null) ? strtolower(trim($_SERVER['HTTP_SEC_FETCH_SITE'])) : '';
        if ($fetchSite !== '' && $fetchSite !== 'same-origin') {
            return true;
        }

        $origin = is_string($_SERVER['HTTP_ORIGIN'] ?? null) ? strtolower(trim($_SERVER['HTTP_ORIGIN'])) : '';
        if ($origin !== '') {
            $home = wp_parse_url(home_url());
            if (! is_array($home) || ! isset($home['scheme'], $home['host'])) {
                return true;
            }
            $port = $home['port'] ?? null;
            $defaultPort = ($home['scheme'] === 'https' && $port === 443) || ($home['scheme'] === 'http' && $port === 80);
            $expected = strtolower($home['scheme'].'://'.$home['host'].($port !== null && ! $defaultPort ? ':'.$port : ''));
            if ($origin !== $expected) {
                return true;
            }
        }

        if (str_starts_with(home_url(), 'https://')) {
            $referer = is_string($_SERVER['HTTP_REFERER'] ?? null) ? $_SERVER['HTTP_REFERER'] : '';
            if (! is_ssl() || str_starts_with($referer, 'http://')) {
                return true;
            }
        }

        return false;
    }

    private static function ignoredIp(string $ip): bool
    {
        foreach (self::IGNORED_CIDRS as $cidr) {
            if (self::ipInCidr($ip, $cidr)) {
                return true;
            }
        }

        return false;
    }

    private static function ipInCidr(string $ip, string $cidr): bool
    {
        $parts = explode('/', $cidr, 2);
        if (count($parts) !== 2) {
            return false;
        }

        $ipBin = @inet_pton($ip);
        $netBin = @inet_pton($parts[0]);
        if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
            return false;
        }

        $bits = (int) $parts[1];
        if ($bits < 0 || $bits > strlen($ipBin) * 8) {
            return false;
        }

        $bytes = intdiv($bits, 8);
        $rem = $bits % 8;
        if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
            return false;
        }
        if ($rem > 0) {
            $mask = (0xFF << (8 - $rem)) & 0xFF;
            if ((ord($ipBin[$bytes]) & $mask) !== (ord($netBin[$bytes]) & $mask)) {
                return false;
            }
        }

        return true;
    }

    /**
     * One page view's beacon: {"errors": [{"message", "file", "line"} or
     * {"directive", "blocked", "reportOnly"?}, …]}. Anything else is ignored.
     */
    public function handle(string $body): void
    {
        if (self::ignoredRequest()) {
            return;
        }

        $data = json_decode($body, true);
        $errors = is_array($data) && is_array($data['errors'] ?? null) ? array_slice($data['errors'], 0, self::PER_PAGE * 4) : [];
        $seen = [];
        $jsCount = 0;
        $cspCount = 0;
        foreach ($errors as $error) {
            if (is_array($error) && is_string($error['directive'] ?? null) && is_string($error['blocked'] ?? null)) {
                if ($cspCount >= self::PER_PAGE) {
                    continue;
                }
                $directive = substr($error['directive'], 0, 40);
                $blocked = substr($error['blocked'], 0, 120);
                $reportOnly = ($error['reportOnly'] ?? false) === true;
                if (! isset($seen[$key = $directive.'|'.$blocked.'|'.(int) $reportOnly])) {
                    $seen[$key] = true;
                    $cspCount++;
                    $this->blocked($directive, $blocked, $reportOnly);
                }

                continue;
            }
            if ($jsCount >= self::PER_PAGE || ! is_array($error) || ! is_string($error['message'] ?? null) || ! is_string($error['file'] ?? null)) {
                continue;
            }
            $message = mb_substr($error['message'], 0, 300);
            $file = substr($error['file'], 0, 500);
            $line = is_int($error['line'] ?? null) ? max(0, $error['line']) : 0;
            // A page view counts once per error, however often it's listed.
            if (! isset($seen[$key = $message.'|'.$file.'|'.$line])) {
                $seen[$key] = true;
                $jsCount++;
                $this->seen($message, $file, $line);
            }
        }
    }

    /**
     * One page view sent this error. Once it's reported, page views sending
     * it in the next 12 h only read; a new error is counted only while fewer
     * than MAX_NEW have been first seen this hour, so made-up ones can't fill
     * the store.
     *
     * @param  string  $file  the script's path on the site, as /app/themes/x/app.js
     */
    public function seen(string $message, string $file, int $line): void
    {
        $file = rawurldecode($file);
        if ($message === self::MISSING) {
            if (! preg_match('#^/[^?\#]*\.(?:js|css)$#', $file) || self::onServer($file) !== false) {
                return;
            }
            $message = 'missing file';
        } elseif (trim($message) === '' || ! preg_match('#^/[^?\#]*\.js$#', $file) || self::onServer($file) !== true) {
            return;
        }

        $short = (string) preg_replace('#^.*?/(?:app|wp-content)/#', '', $file);
        $this->count('js', Log::clean($message, 60).' at '.Log::clean($short.($line ? ':'.$line : ''), 60));
    }

    /**
     * One page view had a request blocked by the site's Content Security
     * Policy: a vendor added in GTM whose pixel or endpoint the policy doesn't
     * list, or a media/worker/resource blocked on a blob: or data: URL. Only
     * another origin (scheme and host) or an allowed scheme on resource
     * directives: not inline code or eval (an extension's look the same) and
     * not a path, which says nothing more and could carry anything. A
     * report-only policy's is logged as `csp-report-only`: nothing was blocked
     * yet, but it will be once the policy enforces.
     *
     * @param  string  $directive  the one that blocked it, as connect-src
     * @param  string  $blocked  the blocked origin or scheme, as https://px.example or blob:
     */
    public function blocked(string $directive, string $blocked, bool $reportOnly = false): void
    {
        if (! in_array($directive, self::CSP_DIRECTIVES, true)) {
            return;
        }

        $blocked = strtolower($blocked);
        $isOrigin = preg_match('#^https?://[a-z0-9.-]{1,100}(?::\d{1,5})?$#', $blocked) === 1;
        $isScheme = in_array($blocked, ['blob:', 'data:'], true) && in_array($directive, self::CSP_SCHEME_DIRECTIVES, true);
        if (! $isOrigin && ! $isScheme) {
            return;
        }

        $this->count($reportOnly ? 'csp-report-only' : 'csp', $directive.' blocked '.$blocked, self::ignoredBlocked($directive, $blocked));
    }

    /**
     * Whether a blocked CSP origin is known browser/third-party noise rather
     * than a site defect.
     */
    private static function ignoredBlocked(string $directive, string $blocked): bool
    {
        // Google Ads pings the visitor's country TLD (google.com.ua, google.co.uk, …)
        // for conversion pixels; sites can't list all ~190 ccTLDs in CSP.
        $googleCcTld = in_array($directive, ['img-src', 'connect-src'], true)
            && preg_match('#^https?://(?:www\.)?google\.(?:[a-z]{2}|co\.[a-z]{2}|com\.[a-z]{2})(?::\d{1,5})?$#i', $blocked) === 1;
        if ($googleCcTld) {
            return true;
        }

        // Yandex Browser injects assets from yastatic.net and its subdomains into visited pages.
        if (preg_match('#^https?://(?:[a-z0-9-]+\.)*yastatic\.net(?::\d{1,5})?$#i', $blocked) === 1) {
            return true;
        }

        // Browser built-in Google Translate injects translate*.googleapis.com requests.
        if (preg_match('#^https?://translate(?:-pa)?\.googleapis\.com(?::\d{1,5})?$#i', $blocked) === 1) {
            return true;
        }

        // Perplexity browser/extension injects assets (e.g. fonts) from perplexity.ai and its subdomains into visited pages.
        return preg_match('#^https?://(?:[a-z0-9-]+\.)*perplexity\.ai(?::\d{1,5})?$#i', $blocked) === 1;
    }

    /**
     * Validated client IP from REMOTE_ADDR (where Kinsta/nginx puts the visitor's
     * address and headers can't forge it), filterable for custom reverse proxies.
     * Returns null when unavailable or disabled by filter (no per-IP dedup).
     */
    private static function clientIp(): ?string
    {
        $raw = is_string($_SERVER['REMOTE_ADDR'] ?? null) ? trim($_SERVER['REMOTE_ADDR']) : '';
        $ip = $raw !== '' && filter_var($raw, FILTER_VALIDATE_IP) !== false ? $raw : null;

        /**
         * Filter the client IP used to deduplicate JS/CSP beacons per visitor.
         * Return null to disable per-IP deduplication.
         */
        $filtered = apply_filters('gds/monitoring/js_client_ip', $ip);

        return is_string($filtered) && filter_var($filtered, FILTER_VALIDATE_IP) !== false ? $filtered : null;
    }

    /**
     * Counts one page view of what $text names (at most once per client IP per
     * day, using a one-way hash so no visitor IP is stored); at THRESHOLD in a
     * day it's reported, then not again for 12 h.
     */
    private function count(string $source, string $text, bool $ignored = false): void
    {
        if (apply_filters('gds/monitoring/js_ignore', $ignored, $source, $text)) {
            return;
        }
        $hash = md5($source.'|'.$text);
        if (self::get('r:'.$hash) !== false) {
            return;
        }

        $ip = self::clientIp();
        $ipKey = $ip !== null ? 'ip:'.substr(hash('sha256', $hash.'|'.$ip), 0, 16) : null;
        if ($ipKey !== null && self::get($ipKey) !== false) {
            return;
        }

        $newKey = 'new:'.gmdate('YmdH');
        $isNew = self::get('c:'.$hash) === false;
        if ($isNew && (self::countOf($newKey) >= self::MAX_NEW || self::incr($newKey, HOUR_IN_SECONDS) > self::MAX_NEW)) {
            return;
        }

        if ($ipKey !== null && ! self::add($ipKey, DAY_IN_SECONDS)) {
            return;
        }

        // Only the beacon that adds the reported mark writes the line, however
        // many reach the threshold at once.
        if (self::incr('c:'.$hash, DAY_IN_SECONDS) < self::THRESHOLD || ! self::add('r:'.$hash, Reports::THROTTLE)) {
            return;
        }
        self::delete('c:'.$hash);

        $lines = self::incr('lines', Reports::THROTTLE);
        if ($lines <= self::MAX_LINES) {
            Reports::write($source, $text, false);
        } elseif ($lines === self::MAX_LINES + 1) {
            Reports::write('js', sprintf('more than %d errors in 12 h: the rest are not reported', self::MAX_LINES), false);
        }
    }

    /**
     * Whether a URL path is a file on the server, under the content folder
     * (web/app on Bedrock), wp-includes or wp-admin; null when it's under none
     * of them, or names a parent folder, so it can't be told.
     */
    public static function onServer(string $path): ?bool
    {
        if (str_contains($path, "\0") || preg_match('#(?:^|/)\.\.(?:/|$)#', $path)) {
            return null;
        }
        $roots = [];
        foreach ([
            content_url() => WP_CONTENT_DIR,
            includes_url() => ABSPATH.'wp-includes',
            site_url('wp-admin/') => ABSPATH.'wp-admin',
        ] as $url => $dir) {
            $prefix = trim((string) wp_parse_url($url, PHP_URL_PATH), '/');
            if ($prefix !== '') {
                $roots['/'.$prefix.'/'] = $dir;
            }
        }
        uksort($roots, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        foreach ($roots as $prefix => $dir) {
            if (str_starts_with($path, $prefix)) {
                return is_file($dir.'/'.substr($path, strlen($prefix)));
            }
        }

        return null;
    }

    /**
     * The counts live in APCu when it's on (atomic, no database), else in a
     * persistent object cache such as Redis (atomic where its drop-in's
     * increment is), else in transients, where a burst can lose a count.
     */
    private static function apcu(): bool
    {
        return function_exists('apcu_enabled') && apcu_enabled();
    }

    /** APCu is shared by every site on the server, a network's too. */
    private static function apcuKey(string $key): string
    {
        return 'gds_monitoring_js:'.md5(home_url()).':'.$key;
    }

    private static function get(string $key): mixed
    {
        if (self::apcu()) {
            $value = apcu_fetch(self::apcuKey($key), $found);

            return $found ? $value : false;
        }
        if (wp_using_ext_object_cache()) {
            return wp_cache_get($key, self::GROUP);
        }
        $value = get_transient(self::TRANSIENT.$key);

        return is_array($value) && $value['until'] <= time() ? false : $value;
    }

    private static function countOf(string $key): int
    {
        $value = self::get($key);
        if (is_array($value)) {
            return (int) ($value['n'] ?? 0);
        }

        return is_numeric($value) ? (int) $value : 0;
    }

    /** Adds the key unless it's there: whether this call added it. */
    private static function add(string $key, int $ttl): bool
    {
        if (self::apcu()) {
            return apcu_add(self::apcuKey($key), 1, $ttl);
        }
        if (wp_using_ext_object_cache()) {
            return wp_cache_add($key, 1, self::GROUP, $ttl);
        }
        if (self::get($key) !== false) {
            return false;
        }

        return set_transient(self::TRANSIENT.$key, ['n' => 1, 'until' => time() + $ttl], $ttl);
    }

    private static function delete(string $key): void
    {
        if (self::apcu()) {
            apcu_delete(self::apcuKey($key));

            return;
        }
        if (wp_using_ext_object_cache()) {
            wp_cache_delete($key, self::GROUP);

            return;
        }
        delete_transient(self::TRANSIENT.$key);
    }

    /**
     * Counts one more, in a window of $ttl from the first: the new count, 0
     * when the store failed.
     */
    private static function incr(string $key, int $ttl): int
    {
        if (self::apcu()) {
            apcu_add(self::apcuKey($key), 0, $ttl);

            return (int) apcu_inc(self::apcuKey($key));
        }
        if (wp_using_ext_object_cache()) {
            wp_cache_add($key, 0, self::GROUP, $ttl);

            return (int) wp_cache_incr($key, 1, self::GROUP);
        }
        $value = self::get($key);
        $value = is_array($value) ? ['n' => $value['n'] + 1, 'until' => $value['until']] : ['n' => 1, 'until' => time() + $ttl];
        set_transient(self::TRANSIENT.$key, $value, max(1, $value['until'] - time()));

        return $value['n'];
    }

    public function print(): void
    {
        wp_print_inline_script_tag($this->script());
    }

    /**
     * First in the head, so it hears errors from every script after it. An
     * error thrown by a script file carries its URL; a rejected promise only
     * in its stack, whose first URL is where it was thrown. A file that fails
     * to load fires its error on its element, without bubbling, so a listener
     * in the capture phase hears it. A request the CSP blocked counts by its
     * directive and origin, a report-only policy's marked as such; inline code
     * and eval aren't sent, nor what an extension's own script asked for (its
     * file isn't http).
     *
     * The page view's errors (at most PER_PAGE JS errors and PER_PAGE CSP
     * blocks, each once) go in one beacon when the page is hidden or left. As
     * text/plain to the site's own origin, so no browser asks first (CORS
     * preflight).
     */
    private function script(): string
    {
        $url = wp_json_encode(wp_parse_url(home_url('/'), PHP_URL_PATH).'?'.self::PARAM);
        $missing = wp_json_encode(self::MISSING);
        $max = self::PER_PAGE;
        $schemeDirs = wp_json_encode(self::CSP_SCHEME_DIRECTIVES);

        return <<<JS
            (function () {
                if (navigator.webdriver || !Object.groupBy || !navigator.sendBeacon || !window.JSON || window.gdsMonitoringErrors) return;
                window.gdsMonitoringErrors = true;
                var d = document, origin = location.origin, queue = [], seen = {}, jsCount = 0, cspCount = 0;
                var noise = /Failed to fetch|NetworkError|Load failed|AbortError|ResizeObserver loop/i;
                var cspNoise = /^https?:\/\/(?:www\.gstatic\.com\/_\/translate_http\/|(?:translate(?:-pa)?\.googleapis\.com|(?:[a-z0-9-]+\.)*perplexity\.ai)(?::\d{1,5})?(?:[\/?#]|$))/i;
                var cspSchemeDirs = {$schemeDirs};
                var cspAllowed = function (policy, dir, uri) {
                    if (!policy || !dir) return false;
                    var map = {}, parts = String(policy).split(';'), i, t, name, vals, u;
                    for (i = 0; i < parts.length; i++) {
                        t = parts[i].trim().split(/\s+/);
                        name = (t.shift() || '').toLowerCase();
                        if (name && !(name in map)) map[name] = t;
                    }
                    var chain = [dir.toLowerCase()];
                    if (chain[0] === 'script-src-elem' || chain[0] === 'script-src-attr') chain.push('script-src');
                    else if (chain[0] === 'style-src-elem' || chain[0] === 'style-src-attr') chain.push('style-src');
                    else if (chain[0] === 'worker-src') chain.push('child-src', 'script-src');
                    if (chain[0] !== 'frame-ancestors' && chain[0] !== 'form-action' && chain[0] !== 'base-uri') chain.push('default-src');
                    for (i = 0; i < chain.length; i++) {
                        if (chain[i] in map) { vals = map[chain[i]]; break; }
                    }
                    if (!vals || vals.indexOf("'strict-dynamic'") !== -1) return false;
                    var sm = /^(blob|data)(?::|$)/i.exec(uri);
                    if (sm) {
                        var target = sm[1].toLowerCase() + ':';
                        for (i = 0; i < vals.length; i++) {
                            if (vals[i].toLowerCase() === target) return true;
                        }
                        return false;
                    }
                    try { u = new URL(uri); } catch (e) { return false; }
                    var scheme = u.protocol.toLowerCase(), host = u.hostname.toLowerCase(), port = u.port || (scheme === 'https:' ? '443' : '80');
                    for (i = 0; i < vals.length; i++) {
                        var m = /^(?:(https?:)\/\/)?(\*\.)?([a-z0-9.-]+)(?::(\d+|\*))?$/i.exec(vals[i]);
                        if (!m || (m[1] && m[1].toLowerCase() !== scheme) || (m[4] && m[4] !== '*' && m[4] !== port)) continue;
                        var h = m[3].toLowerCase();
                        if (m[2] ? host.endsWith('.' + h) : host === h) return true;
                    }
                    return false;
                };
                var add = function (message, file, line) {
                    message = String(message || '').replace(/^Uncaught /, '').slice(0, 300);
                    if (!message || noise.test(message) || !file || file.indexOf(origin + '/') !== 0) return;
                    var path = file.slice(origin.length).split(/[?#]/)[0].slice(0, 500);
                    var key = message + '|' + path + '|' + line;
                    if (!(message === {$missing} ? /\.(?:js|css)$/ : /\.js$/).test(path) || seen[key] || jsCount >= {$max}) return;
                    seen[key] = true;
                    jsCount++;
                    queue.push({ message: message, file: path, line: line || 0 });
                };
                var flush = function () {
                    if (!queue.length) return;
                    navigator.sendBeacon({$url}, new Blob([JSON.stringify({ errors: queue })], { type: 'text/plain' }));
                    queue = [];
                };
                d.addEventListener('visibilitychange', function () {
                    if (d.visibilityState === 'hidden') flush();
                });
                window.addEventListener('pagehide', flush);
                window.addEventListener('error', function (event) {
                    var el = event.target;
                    if (el && el.tagName === 'SCRIPT') add({$missing}, el.src, 0);
                    else if (el && el.tagName === 'LINK' && /stylesheet/i.test(el.rel)) add({$missing}, el.href, 0);
                    else if (el === window) add(event.message, event.filename, event.lineno);
                }, true);
                d.addEventListener('securitypolicyviolation', function (event) {
                    var uri = event.blockedURI || '', dir = (event.effectiveDirective || '').toLowerCase(), reportOnly = event.disposition === 'report', m, blocked, key;
                    if ((m = /^https?:\/\/[^\/?#]+/.exec(uri))) {
                        if (m[0] === origin || cspNoise.test(uri)) return;
                        blocked = m[0];
                    } else if ((m = /^(blob|data)(?::|$)/i.exec(uri)) && cspSchemeDirs.indexOf(dir) !== -1) {
                        blocked = m[1].toLowerCase() + ':';
                    } else {
                        return;
                    }
                    if (cspAllowed(event.originalPolicy, dir, uri) || !/^(https?:|$)/.test(event.sourceFile || '')) return;
                    key = dir + '|' + blocked + '|' + reportOnly;
                    if (seen[key] || cspCount >= {$max}) return;
                    seen[key] = true;
                    cspCount++;
                    queue.push(reportOnly ? { directive: dir, blocked: blocked, reportOnly: true } : { directive: dir, blocked: blocked });
                });
                window.addEventListener('unhandledrejection', function (event) {
                    var reason = event.reason, at = reason && reason.stack ? String(reason.stack).match(/(https?:\/\/[^\s()]+?):(\d+):\d+/) : null;
                    if (at) add((reason.name ? reason.name + ': ' : '') + (reason.message || ''), at[1], +at[2]);
                });
            })();
            JS;
    }
}
