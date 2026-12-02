<?php

namespace GeneroWP\Monitoring\Checks;

use GeneroWP\Monitoring\Log;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Errors thrown in visitors' browsers by the site's own scripts: a deploy that
 * broke the theme's bundle, a plugin update whose script throws. A small
 * inline script sends each distinct error once per page view; one sent from
 * THRESHOLD page views within a day is reported, then not again for 12 h.
 *
 * Only errors in a same-origin .js file count. Left out: browser extensions,
 * scripts from other domains (their errors read only "Script error."), inline
 * scripts (GTM's custom HTML tags among them), and a visitor's dropped
 * connection rejecting a fetch().
 *
 * A same-origin script or stylesheet that failed to load counts when the file
 * isn't on the server: a cached page naming a bundle the last deploy removed.
 * One that is there failed on the visitor's connection, and is left out.
 *
 * The route is under gds/, which the sites' disable-rest-api.php leaves open
 * to visitors. No cookie is set and nothing about the visitor is kept.
 */
final class JsErrors implements Check
{
    /**
     * Each error's count is a transient of its own, so page views sending
     * different errors at once don't write over each other's; it expires a
     * day after it was last written.
     */
    public const TRANSIENT = 'gds_monitoring_js_';

    /** The message the script sends for a file that failed to load. */
    public const MISSING = 'failed to load';

    public const THRESHOLD = 5;

    public function register(): void
    {
        add_action('wp_head', [$this, 'print'], 1);
        add_action('rest_api_init', [$this, 'route']);
    }

    public function route(): void
    {
        register_rest_route('gds/monitoring', '/js-error', [
            'methods' => 'POST',
            'callback' => [$this, 'receive'],
            'permission_callback' => '__return_true',
            'args' => [
                'message' => ['type' => 'string', 'required' => true],
                'file' => ['type' => 'string', 'required' => true],
                'line' => ['type' => 'integer', 'default' => 0],
            ],
        ]);
    }

    public function receive(WP_REST_Request $request): WP_REST_Response
    {
        $this->seen((string) $request['message'], (string) $request['file'], (int) $request['line'], time());

        return new WP_REST_Response(null, 204);
    }

    /**
     * One page view sent this error. Once an error is reported, page views
     * sending it in the next 12 h write nothing, so a broken bundle on a busy
     * site doesn't turn into a database write per visitor.
     *
     * @param  string  $file  the script's path on the site, as /app/themes/x/app.js
     */
    public function seen(string $message, string $file, int $line, int $now): void
    {
        if ($message === self::MISSING) {
            if (! preg_match('#^/[^?\#]*\.(?:js|css)$#', $file) || self::onServer($file) !== false) {
                return;
            }
            $message = 'missing file';
        } elseif (! preg_match('#^/[^?\#]*\.js$#', $file) || trim($message) === '') {
            return;
        }

        $key = self::TRANSIENT.md5($message.'|'.$file.'|'.$line);
        $error = get_transient($key);
        $error = is_array($error) ? $error : null;

        if ($error && $now - $error['reported'] < Reports::THROTTLE) {
            return;
        }
        if (! $error || $now - $error['first'] >= DAY_IN_SECONDS) {
            $error = ['first' => $now, 'count' => 0, 'reported' => $error['reported'] ?? 0];
        }

        if (++$error['count'] >= self::THRESHOLD) {
            $error = ['first' => $now, 'count' => 0, 'reported' => $now];
            $short = (string) preg_replace('#^.*?/(?:app|wp-content)/#', '', $file);
            Reports::write('js', Log::clean($message, 60).' at '.Log::clean($short.($line ? ':'.$line : ''), 60), false);
        }

        set_transient($key, $error, DAY_IN_SECONDS);
    }

    /**
     * Whether a URL path is a file on the server, under the content folder
     * (web/app on Bedrock) or WordPress's own (wp-includes, wp-admin); null
     * when it's under neither, so it can't be told.
     */
    public static function onServer(string $path): ?bool
    {
        if (str_contains($path, '..')) {
            return null;
        }
        $roots = [
            untrailingslashit((string) wp_parse_url(content_url(), PHP_URL_PATH)).'/' => WP_CONTENT_DIR,
            untrailingslashit((string) wp_parse_url(site_url(), PHP_URL_PATH)).'/' => untrailingslashit(ABSPATH),
        ];
        foreach ($roots as $prefix => $dir) {
            if (str_starts_with($path, $prefix)) {
                return is_file($dir.'/'.substr($path, strlen($prefix)));
            }
        }

        return null;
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
     * in the capture phase hears it. At most 5 errors per page view, each once.
     */
    private function script(): string
    {
        $url = wp_json_encode(rest_url('gds/monitoring/js-error'));
        $missing = wp_json_encode(self::MISSING);

        return <<<JS
            (function () {
                if (!navigator.sendBeacon || window.gdsMonitoringErrors) return;
                window.gdsMonitoringErrors = true;
                var origin = location.origin, sent = {}, count = 0;
                var noise = /Failed to fetch|NetworkError|Load failed|AbortError|ResizeObserver loop/i;
                var send = function (message, file, line) {
                    message = String(message || '').replace(/^Uncaught /, '').slice(0, 300);
                    if (!message || noise.test(message) || !file || file.indexOf(origin + '/') !== 0) return;
                    var path = file.slice(origin.length).split(/[?#]/)[0];
                    var key = message + path + line;
                    if (!(message === {$missing} ? /\.(?:js|css)$/ : /\.js$/).test(path) || sent[key] || count >= 5) return;
                    sent[key] = true;
                    count++;
                    navigator.sendBeacon({$url}, new Blob([JSON.stringify({ message: message, file: path, line: line || 0 })], { type: 'application/json' }));
                };
                window.addEventListener('error', function (event) {
                    var el = event.target;
                    if (el && el.tagName === 'SCRIPT') send({$missing}, el.src, 0);
                    else if (el && el.tagName === 'LINK' && /stylesheet/i.test(el.rel)) send({$missing}, el.href, 0);
                    else if (el === window) send(event.message, event.filename, event.lineno);
                }, true);
                window.addEventListener('unhandledrejection', function (event) {
                    var reason = event.reason, at = reason && reason.stack ? String(reason.stack).match(/(https?:\/\/[^\s()]+?):(\d+):\d+/) : null;
                    if (at) send((reason.name ? reason.name + ': ' : '') + (reason.message || ''), at[1], +at[2]);
                });
            })();
            JS;
    }
}
