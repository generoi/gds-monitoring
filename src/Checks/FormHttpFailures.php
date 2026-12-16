<?php

namespace GeneroWP\Monitoring\Checks;

use GeneroWP\Monitoring\Log;

/**
 * Outbound HTTP transport failures (WP_Error, e.g. cURL timeouts) and 5xx
 * responses made synchronously during Gravity Forms' gform_after_submission
 * action. Plugins that sync submissions directly on gform_after_submission
 * rather than through a GFFeedAddOn (e.g. Liana with GrowthStack, custom CRM
 * hooks) often catch and swallow errors without writing an entry note.
 *
 * Scoped strictly to gform_after_submission so background WordPress, license,
 * and cron requests never create noise. Non-blocking / fire-and-forget async
 * dispatches (blocking === false or timeout < 1s), loopback/same-host calls,
 * and 4xx responses (often expected lookup misses) are ignored. Throttled to
 * once per (form, host) in 12 h.
 */
final class FormHttpFailures implements Check
{
    /** @var list<array{form: int, entry: int}> */
    private array $submissions = [];

    public function register(): void
    {
        add_action('gform_after_submission', [$this, 'startSubmission'], PHP_INT_MIN, 2);
        add_action('gform_after_submission', [$this, 'endSubmission'], PHP_INT_MAX, 2);
    }

    /**
     * @param  array<string,mixed>  $entry
     * @param  array<string,mixed>  $form
     */
    public function startSubmission(array $entry, array $form): void
    {
        if ($this->submissions === []) {
            add_action('http_api_debug', [$this, 'httpResponse'], 10, 5);
        }

        $this->submissions[] = [
            'form' => (int) ($form['id'] ?? 0),
            'entry' => (int) ($entry['id'] ?? 0),
        ];
    }

    /**
     * @param  array<string,mixed>  $entry
     * @param  array<string,mixed>  $form
     */
    public function endSubmission(array $entry, array $form): void
    {
        array_pop($this->submissions);

        if ($this->submissions === []) {
            remove_action('http_api_debug', [$this, 'httpResponse'], 10);
        }
    }

    /**
     * @param  array<string,mixed>|\WP_Error  $response
     * @param  array<string,mixed>  $args
     */
    public function httpResponse($response, string $context, string $class, array $args, string $url): void
    {
        if ($context !== 'response' || $this->submissions === []) {
            return;
        }

        if (($args['blocking'] ?? true) === false) {
            return;
        }

        if (isset($args['timeout']) && is_numeric($args['timeout']) && (float) $args['timeout'] < 1.0) {
            return;
        }

        $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
        if ($host === '' || $this->isLocalHost($host)) {
            return;
        }

        $current = $this->submissions[array_key_last($this->submissions)];
        $formId = $current['form'];
        $entryId = $current['entry'];
        $throttle = 'http-'.$formId.'-'.$host;

        if (is_wp_error($response)) {
            Reports::write('gform', sprintf(
                'http error form %d entry %d (%s): %s',
                $formId,
                $entryId,
                $host,
                Log::clean($response->get_error_message())
            ), $throttle);

            return;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code >= 500) {
            Reports::write('gform', sprintf(
                'http %d form %d entry %d (%s)',
                $code,
                $formId,
                $entryId,
                $host
            ), $throttle);
        }
    }

    private function isLocalHost(string $host): bool
    {
        if (in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true)) {
            return true;
        }

        $siteHost = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));

        return $siteHost !== '' && $host === $siteHost;
    }
}
