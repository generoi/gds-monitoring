<?php

namespace GeneroWP\Monitoring\Checks;

use GeneroWP\Monitoring\Event;
use GeneroWP\Monitoring\Log;

/**
 * Scripts in the site's own HTML that its Content Security Policy blocks: a
 * plugin echoing a <script> without the policy's nonce, or an onclick. Compares the page
 * with the policy sent with it, as the page is rendered. An extension's or an
 * injected script is never in there, so one page is enough to report, unlike
 * the blocks browsers send (JsErrors).
 *
 * What's printed on `wp`, before the template, is copied in a buffer closed
 * right after it, and the page from WordPress's own template buffer (6.9+). No
 * buffer of ours is open in between: PHP holds a whole readfile() in memory in
 * one, and FacetWP takes the page out of the topmost. A theme adding its nonces
 * in a buffer over the whole page has to open that on `wp`; one opened earlier
 * has its scripts reported, and with a later one only `wp` is checked.
 *
 * Every form submission is checked, other page views once a minute per site.
 *
 * Left out: pages rendered for people who edit the site, whose plugins print
 * more; <noscript> and <template>, which don't run; and a script file from a
 * host the policy doesn't list, which the browser's report names.
 */
final class CspOutput implements Check
{
    /** When each script was reported, by hash. Kept per site. */
    public const OPTION = 'gds_monitoring_csp_output';

    /** Scripts reported per 12 h and kind of policy at most, so names that vary can't fill the option. */
    public const MAX_REPORTED = 20;

    /** Set while another page view was checked within the minute. */
    public const CHECKED = 'gds_monitoring_csp_checked';

    /** Scripts named in one line. */
    private const NAMED = 3;

    private const MAX_BYTES = 2 * MB_IN_BYTES;

    /** The type attributes a browser runs, or holds to the policy as if it did. */
    private const TYPES = '#^(?:|module|importmap|speculationrules|(?:text|application)/(?:x-)?(?:java|ecma)script|text/(?:jscript|livescript|javascript1\.[0-5]))$#';

    /** Not any attribute in on…: "once" and "online" aren't handlers. */
    private const HANDLERS = '/^on(?:abort|afterprint|animation(?:cancel|end|iteration|start)|auxclick|before(?:input|match|print|toggle|unload)|blur|cancel|canplay(?:through)?|change|click|close|command|contextmenu|copy|cuechange|cut|dblclick|drag(?:end|enter|leave|over|start)?|drop|durationchange|emptied|ended|error|focus(?:in|out)?|formdata|hashchange|input|invalid|key(?:down|press|up)|languagechange|load(?:eddata|edmetadata|start)?|message|mouse(?:down|enter|leave|move|out|over|up|wheel)|offline|online|page(?:hide|show)|paste|pause|play(?:ing)?|pointer(?:cancel|down|enter|leave|move|out|over|up)|popstate|progress|ratechange|reset|resize|scroll(?:end)?|search|seek(?:ed|ing)|select(?:ionchange|start)?|slotchange|stalled|storage|submit|suspend|timeupdate|toggle|touch(?:cancel|end|move|start)|transition(?:cancel|end|run|start)|unload|volumechange|waiting|wheel)$/';

    private string $html = '';

    private bool $started = false;

    /** How many buffers were open after `wp`. */
    private int $level = 0;

    public function register(): void
    {
        add_action('wp', [$this, 'start'], PHP_INT_MIN);
    }

    public function start(): void
    {
        if ($this->started || is_admin() || ! self::isHtml(headers_list()) || self::policies(headers_list()) === []) {
            return;
        }

        $this->started = true;
        if (current_user_can('edit_posts') || ! self::due()) {
            return;
        }

        ob_start([$this, 'buffer']);
        add_action('wp', [$this, 'stop'], PHP_INT_MAX);
        // Right after WordPress flushes its buffers at 1.
        add_action('shutdown', [$this, 'finish'], 2);
    }

    /** Whether to check this request: always a form's, which only its sender sees. */
    public static function due(): bool
    {
        return self::isPost() || ! get_transient(self::CHECKED);
    }

    public function stop(): void
    {
        $ours = self::class.'::buffer';
        if ((ob_get_status()['name'] ?? '') === $ours) {
            ob_end_flush();
        } elseif (in_array($ours, ob_list_handlers(), true)) {
            // Under a buffer the theme opened on `wp`: gets the page from that,
            // with the nonces it adds.
            return;
        }

        $this->level = ob_get_level();
        // Before WordPress decides at 1000 whether to open its buffer.
        add_action('wp_before_include_template', [$this, 'startPage'], 999);
    }

    public function startPage(): void
    {
        // Another buffer since: it may add the nonces after WordPress's is done.
        if (ob_get_level() <= $this->level) {
            add_action('wp_finalized_template_enhancement_output_buffer', [$this, 'keep'], PHP_INT_MAX);
        }
    }

    /** Passes the output on untouched, and keeps what isn't discarded. */
    public function buffer(string $output, int $phase): string
    {
        if (! ($phase & PHP_OUTPUT_HANDLER_CLEAN)) {
            $this->keep($output);
        }

        return $output;
    }

    /** Only keeps it: nothing in a buffer's callback may open a buffer, as a hook on logging could. */
    public function keep(string $output): void
    {
        $this->html .= substr($output, 0, self::MAX_BYTES - strlen($this->html));
    }

    public function finish(): void
    {
        try {
            // A download sent by a template has set its own type by now.
            if ($this->html !== '' && self::isHtml(headers_list())) {
                // Not when it started: a redirect has no page to check.
                if (! self::isPost()) {
                    set_transient(self::CHECKED, 1, MINUTE_IN_SECONDS);
                }
                $this->inspect($this->html, headers_list());
            }
        } catch (\Throwable) {
            // Never let monitoring break a visitor's request.
        } finally {
            $this->html = '';
        }
    }

    /**
     * Reports what the policies in $headers block in $html, in one line per
     * page and kind of policy.
     *
     * @param  list<string>  $headers  as headers_list() gives them
     */
    public function inspect(string $html, array $headers): void
    {
        $seen = [];
        foreach (['csp' => false, 'csp-report-only' => true] as $source => $reportOnly) {
            $blocked = [];
            foreach (self::policies($headers) as [$isReportOnly, $sources, $handlerSources]) {
                if ($isReportOnly === $reportOnly) {
                    $blocked += self::blocked($html, $sources, $handlerSources);
                }
            }
            // Blocked already: that a report-only policy would too says nothing more.
            $blocked = array_diff_key($blocked, $seen);
            $seen += $blocked;

            $new = $this->unreported($source, array_keys($blocked));
            if ($new === []) {
                continue;
            }

            $names = implode(', ', array_slice($new, 0, self::NAMED));
            if (count($new) > self::NAMED) {
                $names .= sprintf(' and %d more', count($new) - self::NAMED);
            }
            $early = ! in_array(false, array_intersect_key($blocked, array_flip($new)), true);

            Reports::write($source, sprintf('own script blocked on %s%s: %s', self::request(), $early ? ', before the doctype' : '', $names), false);
        }
    }

    /**
     * The scripts and inline event handlers in the HTML that a policy's
     * sources for them block, each with
     * whether it's printed before the doctype: echoed by a hook rather than
     * by the template.
     *
     * @param  list<string>  $sources
     * @param  list<string>  $handlerSources
     * @return array<string,bool>
     */
    public static function blocked(string $html, array $sources, array $handlerSources): array
    {
        $doctype = (int) stripos($html, '<!doctype');

        return self::scan(substr($html, $doctype), $sources, $handlerSources, false)
            + ($doctype > 0 ? self::scan(substr($html, 0, $doctype), $sources, $handlerSources, true) : []);
    }

    /**
     * @param  list<string>  $sources
     * @param  list<string>  $handlerSources
     * @return array<string,bool>
     */
    private static function scan(string $html, array $sources, array $handlerSources, bool $early): array
    {
        $keywords = array_map('strtolower', $sources);
        $strictDynamic = in_array("'strict-dynamic'", $keywords, true);
        $checkScripts = ! self::allowsInline($sources);
        $checkHandlers = ! self::allowsInline($handlerSources);
        if (! $checkScripts && ! $checkHandlers) {
            return [];
        }

        $blocked = [];
        $inert = 0;
        $tags = new \WP_HTML_Tag_Processor($html);
        while ($tags->next_tag(['tag_closers' => 'visit'])) {
            $tag = $tags->get_tag();
            if ($tag === 'NOSCRIPT' || $tag === 'TEMPLATE') {
                $inert = max(0, $inert + ($tags->is_tag_closer() ? -1 : 1));
            }
            if ($inert > 0 || $tags->is_tag_closer()) {
                continue;
            }
            if ($checkHandlers) {
                foreach ($tags->get_attribute_names_with_prefix('on') ?? [] as $attribute) {
                    $code = $tags->get_attribute($attribute);
                    if (is_string($code) && trim($code) !== '' && preg_match(self::HANDLERS, $attribute) && ! (in_array("'unsafe-hashes'", array_map('strtolower', $handlerSources), true) && self::hashed($code, $handlerSources))) {
                        $blocked[$attribute.' '.Log::clean(self::name($code), 60)] = $early;
                    }
                }
            }
            if ($tag !== 'SCRIPT' || ! $checkScripts) {
                continue;
            }

            $type = $tags->get_attribute('type');
            $type = is_string($type) ? strtolower(trim($type)) : '';
            if (! preg_match(self::TYPES, $type) || ($tags->get_attribute('nomodule') !== null && $type !== 'module')) {
                continue;
            }

            $nonce = $tags->get_attribute('nonce');
            if (is_string($nonce) && $nonce !== '' && in_array("'nonce-{$nonce}'", $sources, true)) {
                continue;
            }

            $src = $tags->get_attribute('src');
            if ($src !== null) {
                // Without 'strict-dynamic' the policy's hosts decide.
                if ($strictDynamic && is_string($src) && $src !== '' && ! self::hasIntegrity($tags->get_attribute('integrity'), $sources)) {
                    $blocked[self::file($src)] = $early;
                }

                continue;
            }

            $code = str_replace(["\r\n", "\r"], "\n", $tags->get_modifiable_text());
            if (trim($code) === '' || self::hashed($code, $sources) || ($type === 'speculationrules' && in_array("'inline-speculation-rules'", $keywords, true))) {
                continue;
            }

            $id = $tags->get_attribute('id');
            $blocked[Log::clean(is_string($id) && $id !== '' && ! self::submitted($id) ? '#'.$id : self::name($code), 60)] = $early;
        }

        return $blocked;
    }

    /**
     * Whether any inline code runs: a nonce, a hash or 'strict-dynamic' makes
     * browsers ignore 'unsafe-inline'.
     *
     * @param  list<string>  $sources
     */
    private static function allowsInline(array $sources): bool
    {
        $keywords = array_map('strtolower', $sources);

        return in_array("'unsafe-inline'", $keywords, true)
            && ! preg_grep("/^'(?:strict-dynamic'|nonce-|sha(?:256|384|512)-)/", $keywords);
    }

    /**
     * The policies sent, each as whether it's report-only, what it lets
     * scripts load from, and inline event handlers. One without a directive
     * for either is left out.
     *
     * @param  list<string>  $headers
     * @return list<array{bool,list<string>,list<string>}>
     */
    private static function policies(array $headers): array
    {
        $policies = [];
        foreach ($headers as $header) {
            if (! preg_match('/^content-security-policy(-report-only)?:(.*)$/is', $header, $match)) {
                continue;
            }
            foreach (explode(',', $match[2]) as $policy) {
                $directives = [];
                foreach (explode(';', $policy) as $directive) {
                    $parts = preg_split('/\s+/', $directive, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                    // The first of a repeated directive counts.
                    $directives += $parts ? [strtolower($parts[0]) => array_slice($parts, 1)] : [];
                }
                // The keyword of a nonce or hash is in any case, its value isn't.
                $directives = array_map(fn (array $sources): array => array_map(
                    fn (string $source): string => (string) preg_replace_callback("/^'(?:nonce|sha\d+)-/i", fn (array $m): string => strtolower($m[0]), $source),
                    $sources
                ), $directives);
                $fallback = $directives['script-src'] ?? $directives['default-src'] ?? null;
                $scripts = $directives['script-src-elem'] ?? $fallback;
                $handlers = $directives['script-src-attr'] ?? $fallback;
                if ($scripts !== null || $handlers !== null) {
                    // No directive allows everything.
                    $policies[] = [$match[1] !== '', $scripts ?? ["'unsafe-inline'"], $handlers ?? ["'unsafe-inline'"]];
                }
            }
        }

        return $policies;
    }

    /**
     * @param  list<string>  $headers
     */
    private static function isHtml(array $headers): bool
    {
        $type = preg_grep('/^content-type:/i', $headers) ?: [];

        return $type === [] || stripos((string) end($type), 'text/html') !== false;
    }

    /**
     * @param  list<string>  $sources
     */
    private static function hashed(string $code, array $sources): bool
    {
        foreach (['sha256', 'sha384', 'sha512'] as $algorithm) {
            $hash = base64_encode(hash($algorithm, $code, true));
            if (in_array("'{$algorithm}-{$hash}'", $sources, true) || in_array("'{$algorithm}-".strtr($hash, '+/', '-_')."'", $sources, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether every hash of a script file's integrity attribute is in the
     * policy, which lets the file run without a nonce.
     *
     * @param  list<string>  $sources
     */
    private static function hasIntegrity(string|bool|null $integrity, array $sources): bool
    {
        $hashes = is_string($integrity) ? preg_split('/\s+/', $integrity, -1, PREG_SPLIT_NO_EMPTY) : [];

        return $hashes && array_diff(array_map(fn (string $hash): string => "'{$hash}'", $hashes), $sources) === [];
    }

    /**
     * A script file by host and path: its query could carry anything, and a
     * data: URL is the code itself.
     */
    private static function file(string $src): string
    {
        if (preg_match('/^\s*(data|blob):/i', $src, $match)) {
            return strtolower($match[1]).': script';
        }

        $src = (string) preg_replace(['/[?#].*$/s', '~//[^/]*@~'], ['', '//'], $src);
        preg_match('~^((?:https?:)?//[^/]*)?(.*)$~is', $src, $parts);
        foreach (array_filter(explode('/', $parts[2] ?? '')) as $part) {
            if (self::submitted(rawurldecode($part))) {
                $src = $parts[1].'/…';
                break;
            }
        }

        // Log::clean() takes a CDN's package@version for an email address.
        return Log::clean(str_replace('@', ' @', $src), 80);
    }

    /**
     * An inline script by the first function it calls, or else the first name
     * in it. The code can hold what a visitor typed (the Gravity Forms Google
     * Analytics add-on's holds the entry's values), so only names outside
     * strings and comments are used. Where those can't be told apart for sure
     * without parsing JavaScript (a regex, a value breaking out of its
     * quotes), only what comes before the first of them is. A name that is in
     * the request makes it unnamed: with the next one instead, a visitor could
     * give one script many names.
     */
    private static function name(string $code): string
    {
        $stripped = (string) preg_replace_callback(
            '~/\*.*?\*/|//[^\n]*|"(?:\\\\.|[^"\\\\\n])*+"|\'(?:\\\\.|[^\'\\\\\n])*+\'|`(?:\\\\.|[^`\\\\$])*+`~s',
            fn (array $match): string => $match[0][0] === '/' ? ' ' : "\0",
            $code
        );
        $unsure = $stripped === ''
            || preg_match('~["\'`/]|&(?:#|\w+;)~', $stripped)
            || preg_match('/\0\s*(?!(?:in|of|instanceof)\b)[\w$]/', $stripped)
            || preg_match('/(?<![\w$])(?!(?:return|case|typeof|in|of|else|throw|import|from)\b)[\w$]+\s*\0/', $stripped);
        if ($unsure) {
            $stripped = substr($code, 0, strcspn($code, '"\'`/&'));
        }

        $name = '[A-Za-z_$][\w$]*(?:\.[A-Za-z_$][\w$]*)*';
        preg_match_all('/(?<![\w$.])(?:(?:window|self|parent|top)\.)*('.$name.')\s*\(/', $stripped, $calls);
        foreach ($calls[1] as $call) {
            if (! preg_match('/^(?:if|for|while|switch|catch|function|return|typeof|async|await|new|super|import|setTimeout|requestAnimationFrame)$|^(?:document|console|JSON|Object|Array|Math)\.|(?:^|\.)addEventListener$/', $call)) {
                return self::submitted($call) ? 'unnamed' : $call.'()';
            }
        }

        return preg_match('/(?<![\w$.])(?:(?:var|let|const)\s+)?('.$name.')\s*(?:=|\[)/', $stripped, $first) && ! self::submitted($first[1]) ? $first[1] : 'unnamed';
    }

    /** Whether the visitor sent this, in a form or a link. */
    private static function submitted(string $name): bool
    {
        $found = false;
        $sent = [$_GET, $_POST]; // phpcs:ignore WordPress.Security.NonceVerification
        array_walk_recursive($sent, function (mixed $value) use ($name, &$found): void {
            $found = $found || (is_string($value) && stripos($value, $name) !== false);
        });

        return $found;
    }

    /**
     * As "POST post 12 form 4". Not the path: a search or an unsubscribe link
     * holds what the visitor typed, or a token.
     */
    private static function request(): string
    {
        $form = $_POST['gform_submit'] ?? null; // phpcs:ignore WordPress.Security.NonceVerification
        $form = is_string($form) && ctype_digit($form) && class_exists(\GFAPI::class) && \GFAPI::get_form((int) $form) ? ' form '.(int) $form : '';

        return (self::isPost() ? 'POST ' : '').(is_singular() ? 'post '.get_queried_object_id() : 'a listing').$form;
    }

    private static function isPost(): bool
    {
        return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    }

    /**
     * Those of the scripts not reported in the last 12 h, now marked as
     * reported. Names that differ only in numbers or hashes are one script.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    private function unreported(string $source, array $names): array
    {
        if ($names === []) {
            return [];
        }

        $now = time();
        $option = get_option(self::OPTION, []);
        $option = is_array($option) ? $option : [];
        $reported = array_filter((array) ($option[$source] ?? []), fn ($at): bool => $now - (int) $at < Reports::THROTTLE);
        $new = [];
        $full = false;
        foreach ($names as $name) {
            $key = Event::signature($name);
            if (isset($reported[$key])) {
                continue;
            }
            if (count($reported) >= self::MAX_REPORTED) {
                $full = true;
                break;
            }
            $reported[$key] = $now;
            $new[] = $name;
        }
        // One past the limit: said once.
        $full = $full && ! isset($reported['full']);
        if ($full) {
            $reported['full'] = $now;
            Reports::write($source, sprintf('more than %d own scripts blocked in 12 h: the rest are not reported', self::MAX_REPORTED), false);
        }
        if ($new !== [] || $full) {
            update_option(self::OPTION, [$source => $reported] + $option, false);
        }

        return $new;
    }
}
