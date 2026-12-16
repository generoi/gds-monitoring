<?php

namespace GeneroWP\Monitoring\Checks;

use GeneroWP\Monitoring\Log;
use GeneroWP\Monitoring\ScriptMarker;

/**
 * A visitor refused by Gravity Forms, which leaves no entry to see:
 *
 * - a submission with fields failing the state check, as from a page cached
 *   before the form was edited or past the state token's life, unless no
 *   script ran on the page (a bot posting its HTML, see ScriptMarker);
 * - a multi-file upload refused for an expired nonce ("Your session has
 *   expired"), the file sent before the form is;
 * - a multi-file upload the server failed (too large for post_max_size, no
 *   temp folder, a file that couldn't be written);
 * - a form rendered or validated with an unregistered field type (the plugin
 *   owning that field is deactivated or unhooked itself, falling back to bare
 *   GF_Field);
 * - a burst of captcha/anti-spam field validation failures (altcha, captcha,
 *   turnstile, hcaptcha) from distinct real-browser visitors within an hour
 *   (e.g. a cached challenge endpoint or broken key).
 */
final class FormRefusals implements Check
{
    /**
     * Upload errors that are the visitor's or a bot's: a file type or size
     * the field refuses, a malformed request, a form that needs a login.
     */
    private const NOT_LOGGED = [104, 400, 401];

    /** Gravity Forms field types used by captcha / anti-spam plugins. */
    private const CAPTCHA_TYPES = ['altcha', 'captcha', 'turnstile', 'hcaptcha'];

    /** Distinct client IPs failing a form's captcha within CAPTCHA_WINDOW before reporting. */
    public const CAPTCHA_THRESHOLD = 3;

    public const CAPTCHA_WINDOW = HOUR_IN_SECONDS;

    private string $reply = '';

    public function register(): void
    {
        add_filter('gform_pre_render', [$this, 'preRender'], 10, 1);
        add_filter('gform_validation', [$this, 'validated'], 999);
        // Before Gravity Forms answers the upload on wp (10).
        add_action('wp', [$this, 'startUpload'], 0);
    }

    /**
     * @param  mixed  $form
     * @return mixed
     */
    public function preRender($form)
    {
        if (is_array($form) && ! is_admin()) {
            $this->reportUnregisteredFields($form);
        }

        return $form;
    }

    /**
     * @param  array<string,mixed>  $result
     * @return array<string,mixed>
     */
    public function validated(array $result): array
    {
        $form = is_array($result['form'] ?? null) ? $result['form'] : [];
        $this->reportUnregisteredFields($form);

        $failed = [];
        $captchaTypes = [];
        foreach ($form['fields'] ?? [] as $field) {
            if (! is_object($field) || empty($field->failed_validation)) {
                continue;
            }
            if ($this->failedState($field)) {
                $failed[] = (int) $field->id;
            }
            $type = is_string($field->type ?? null) ? strtolower($field->type) : '';
            if (in_array($type, self::CAPTCHA_TYPES, true)) {
                $captchaTypes[$type] = true;
            }
        }

        $formId = (int) ($form['id'] ?? 0);
        if (($failed || $captchaTypes) && $this->scriptRan($formId)) {
            if ($failed) {
                Reports::write('gform', sprintf(
                    'state invalid form %d fields %s',
                    $formId,
                    implode(',', $failed)
                ), false);
            }
            if ($formId > 0) {
                foreach (array_keys($captchaTypes) as $type) {
                    $this->recordCaptchaRefusal($formId, $type);
                }
            }
        }

        return $result;
    }

    /**
     * A field whose type is not registered with GF_Fields falls back to bare
     * GF_Field (never rendering its input, while still failing isRequired on
     * submit). Always a broken or unhooked integration, never visitor error.
     *
     * @param  array<string,mixed>  $form
     */
    public function reportUnregisteredFields(array $form): void
    {
        if (! class_exists('GF_Field') || ! class_exists('GF_Fields')) {
            return;
        }

        $formId = (int) ($form['id'] ?? 0);
        if ($formId <= 0) {
            return;
        }

        $missing = [];
        foreach ($form['fields'] ?? [] as $field) {
            if (! $field instanceof \GF_Field || $field::class !== \GF_Field::class) {
                continue;
            }
            $type = ! empty($field->inputType) && is_string($field->inputType)
                ? $field->inputType
                : (is_string($field->type ?? null) ? $field->type : '');
            if ($type !== '' && ! \GF_Fields::exists($type)) {
                $missing[$type] = true;
            }
        }

        if (! $missing) {
            return;
        }

        $types = array_keys($missing);
        sort($types);

        Reports::write('gform', sprintf(
            'unregistered field form %d: %s',
            $formId,
            Log::clean(implode(',', $types))
        ), 'unregistered-field-'.$formId);
    }

    /**
     * Records one real-browser captcha failure for (form, type), deduplicated
     * per client IP hash over CAPTCHA_WINDOW. Reports once CAPTCHA_THRESHOLD
     * distinct visitors fail within the window, then throttles for 12 h.
     */
    public function recordCaptchaRefusal(int $formId, string $type, ?int $now = null): void
    {
        $now ??= time();
        $cutoff = $now - self::CAPTCHA_WINDOW;
        $transient = self::captchaTransient($formId, $type);

        $raw = get_transient($transient);
        $seen = [];
        if (is_array($raw)) {
            foreach ($raw as $k => $ts) {
                if (is_string($k) && is_int($ts) && $ts >= $cutoff) {
                    $seen[$k] = $ts;
                }
            }
        }

        $ip = self::clientIp();
        $visitor = $ip !== null
            ? substr(hash('sha256', $formId.'|'.$type.'|'.$ip), 0, 16)
            : 'anon-'.wp_generate_password(12, false);
        $seen[$visitor] = $now;

        if (count($seen) >= self::CAPTCHA_THRESHOLD) {
            delete_transient($transient);
            Reports::write('gform', sprintf(
                'captcha refused form %d (%s): %d visitors in %d min',
                $formId,
                $type,
                count($seen),
                intdiv(self::CAPTCHA_WINDOW, MINUTE_IN_SECONDS)
            ), 'captcha-'.$formId.'-'.$type, $now);

            return;
        }

        set_transient($transient, $seen, self::CAPTCHA_WINDOW);
    }

    public static function captchaTransient(int $formId, string $type): string
    {
        return 'gds_monitoring_captcha_'.$formId.'_'.$type;
    }

    private static function clientIp(): ?string
    {
        $raw = is_string($_SERVER['REMOTE_ADDR'] ?? null) ? trim($_SERVER['REMOTE_ADDR']) : '';
        $ip = $raw !== '' && filter_var($raw, FILTER_VALIDATE_IP) !== false ? $raw : null;

        /**
         * Filter the client IP used to deduplicate captcha refusals per visitor.
         * Return null to disable per-IP deduplication.
         */
        $filtered = apply_filters('gds/monitoring/captcha_client_ip', $ip);

        return is_string($filtered) && filter_var($filtered, FILTER_VALIDATE_IP) !== false ? $filtered : null;
    }

    /**
     * Gravity Forms' upload reply carries its error code and message; the
     * HTTP status doesn't (WordPress drops statuses it has no name for).
     */
    public function startUpload(): void
    {
        $page = is_string($_GET['gf_page'] ?? null) ? $_GET['gf_page'] : ''; // phpcs:ignore WordPress.Security.NonceVerification
        // gf_page first: looking the slug up creates it on a site without one.
        if ($page !== '' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && class_exists('GFCommon')
            && $page === \GFCommon::get_upload_page_slug()) {
            ob_start([$this, 'buffered']);
        }
    }

    /**
     * The upload reply as PHP flushes it, whatever buffers came after ours;
     * passed on unchanged.
     */
    public function buffered(string $output, int $phase): string
    {
        // Output thrown away (ob_clean) was never the reply.
        $this->reply = ($phase & PHP_OUTPUT_HANDLER_CLEAN ? '' : $this->reply.$output);
        if ($phase & PHP_OUTPUT_HANDLER_FINAL) {
            $this->uploadAnswered($this->reply, $_REQUEST); // phpcs:ignore WordPress.Security.NonceVerification
        }

        return $output;
    }

    /**
     * @param  array<string,mixed>  $request
     */
    public function uploadAnswered(string $body, array $request): void
    {
        $reply = json_decode($body, true);
        if (! is_array($reply) || ($reply['status'] ?? '') !== 'error') {
            return;
        }

        $code = is_int($reply['error']['code'] ?? null) || is_string($reply['error']['code'] ?? null)
            ? $reply['error']['code']
            : '';
        $formId = is_scalar($request['form_id'] ?? null) ? absint($request['form_id']) : 0;
        $fieldId = is_scalar($request['field_id'] ?? null) ? absint($request['field_id']) : 0;

        if ($code === 403) {
            // Only a bad nonce gets 403; without one it's not a visitor's page.
            if (! empty($request["_gform_file_upload_nonce_{$formId}_{$fieldId}"]) || ! empty($request["_gform_file_upload_nonce_{$formId}"])) {
                Reports::write('gform', sprintf('upload nonce expired form %d field %d', $formId, $fieldId), false);
            }

            return;
        }
        if (in_array($code, self::NOT_LOGGED, true)) {
            return;
        }

        // Some messages end with the visitor's file name (unslashed from $_REQUEST).
        $names = [];
        foreach (['original_filename', 'name'] as $key) {
            if (! is_string($request[$key] ?? null)) {
                continue;
            }
            $raw = wp_unslash($request[$key]);
            if (strlen(trim($raw)) < 2) {
                continue;
            }
            $names[] = $raw;
            $escaped = esc_html($raw);
            if ($escaped !== $raw) {
                $names[] = $escaped;
            }
        }
        usort($names, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        $rawMessage = is_string($reply['error']['message'] ?? null) ? $reply['error']['message'] : '';
        $message = trim(str_replace($names, '', $rawMessage));

        Reports::write('gform', sprintf('upload failed form %d field %d (%s): %s', $formId, $fieldId, (string) $code, Log::clean($message)), false);
    }

    /**
     * Neither Gravity Forms' version_hash nor our marker: no script ran, and a
     * value the state check refuses was changed by a bot posting the page's
     * HTML. A person whose Gravity Forms script failed still sends the marker,
     * so a stale page or a broken field is logged.
     *
     * version_hash counts only when the page didn't print our script (from
     * before it, or a token refused whole, as from a page open since an update
     * changed how tokens are signed): bots copy its value from the page's
     * HTML. Called once the state check has read the token, so it counts no
     * failure of its own.
     */
    private function scriptRan(int $formId): bool
    {
        if (ScriptMarker::ran()) {
            return true;
        }

        return ! empty($_POST['version_hash']) && ! ScriptMarker::printed($formId); // phpcs:ignore WordPress.Security.NonceVerification
    }

    /**
     * Gravity Forms 2.x and 3.x both mark the field.
     */
    private function failedState(object $field): bool
    {
        return ! empty($field->failed_validation) && method_exists($field, 'get_context_property')
            && (bool) $field->get_context_property('failed_state_validation');
    }
}
