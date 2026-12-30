<?php

namespace GeneroWP\Monitoring\Checks;

use GeneroWP\Monitoring\Log;
use GeneroWP\Monitoring\ScriptMarker;

/**
 * Gravity Forms entries marked as spam, with the filter and its reason, so a
 * real person caught by a spam filter (a stale page failing state validation)
 * is seen and can be marked not spam. Reasons only bots give are skipped:
 * hundreds a month on some sites. A missing input Gravity Forms' script adds
 * is a bot's only when our own script didn't run either (ScriptMarker), and
 * any entry posted to a URL that 404s is a bot's.
 */
final class SpamEntries implements Check
{
    public function register(): void
    {
        add_action('gform_entry_created', [$this, 'entryCreated'], 10, 2);
    }

    /**
     * @param  array<string,mixed>  $entry
     * @param  array<string,mixed>  $form
     */
    public function entryCreated(array $entry, array $form): void
    {
        if (($entry['status'] ?? '') !== 'spam' || ! class_exists('GFFormDisplay')) {
            return;
        }
        // Posted to a URL that is no page: nobody was shown the form there, so
        // a bot sent it straight to a made-up address, whatever the reason.
        if (is_404()) {
            return;
        }

        $formId = (int) $form['id'];
        $spam = \GFFormDisplay::$submission[$formId]['spam_filter'] ?? [];
        // CleanTalk records no spam filter, only its own verdict.
        $cleantalkReason = ! empty($GLOBALS['ct_gform_is_spam'])
            ? trim((string) preg_replace('/\s+/', ' ', wp_strip_all_tags((string) ($GLOBALS['ct_gform_response'] ?? ''))))
            : '';
        if (! $spam && ! empty($GLOBALS['ct_gform_is_spam'])) {
            $spam = ['filter' => 'CleanTalk', 'reason' => $cleantalkReason];
        }

        // If CleanTalk independently confirmed a bot verdict (e.g. sender
        // blacklisted), skip even when Gravity Forms also flagged a script
        // reason and ScriptMarker ran (stealth headless spam bots).
        if ($cleantalkReason !== '' && $this->matches($this->botReasons(), $cleantalkReason)) {
            return;
        }

        // Matched as written, masked only for the log.
        $reason = (string) ($spam['reason'] ?? '');
        $normalized = trim((string) preg_replace('/\s+/', ' ', $reason));
        // A person whose Gravity Forms script didn't run is caught for the
        // inputs it adds: on a site where it fails to load, every real entry.
        $person = ScriptMarker::ran() && $this->matches($this->scriptReasons(), $normalized);
        if (! $person && $this->matches($this->botReasons(), $normalized)) {
            return;
        }

        Reports::write('gform', sprintf(
            'spam form %d entry %d (%s): %s',
            $formId,
            (int) $entry['id'],
            (string) ($spam['filter'] ?? 'unknown'),
            Log::clean($reason) ?: 'no reason recorded'
        ), false);
    }

    /**
     * The reasons only bots give, as the plugins word them on this site.
     *
     * @return list<string>
     */
    public function botReasons(): array
    {
        return [
            __('The honeypot input is not empty.', 'gravityforms'),
            'A link or URL was found in field: %s (#%d - %s).',
            __('The version_hash was not included in the submission.', 'gravityforms'),
            __('The gform_submission_speeds input is empty or invalid.', 'gravityforms'),
            __('The source URL does not match the expected URL.', 'gravityforms'),
            __('%1$d of %2$d submissions met the speed check threshold (%3$d ms). Min required: %4$d. All speeds (ms): %5$s.', 'gravityforms'),
            __('Suspicious activity detected: multiple submissions from the same IP address and User-Agent, all at the same submission speed.', 'gravityforms'),
            __('Score of %1$s is less than or equal to the threshold of %2$s.', 'gravityformsrecaptcha'),
            __('The submission rate limit for this IP address was exceeded.', 'gravityforms-altcha'),
            '*** Forbidden. Sender blacklisted. Anti-Spam by CleanTalk. ***',
        ];
    }

    /**
     * The bot reasons that mean only that Gravity Forms' script didn't run,
     * which a person's browser can give too: see ScriptMarker.
     *
     * @return list<string>
     */
    private function scriptReasons(): array
    {
        return [
            __('The version_hash was not included in the submission.', 'gravityforms'),
            __('The gform_submission_speeds input is empty or invalid.', 'gravityforms'),
            __('The source URL does not match the expected URL.', 'gravityforms'),
        ];
    }

    /**
     * @param  list<string>  $texts
     */
    private function matches(array $texts, string $reason): bool
    {
        foreach ($texts as $text) {
            // A placeholder (%d, %1$s) matches anything.
            $pattern = preg_replace('/%(\d+\\\\\$)?[ds]/', '.*', preg_quote($text, '/'));
            if (preg_match('/^'.$pattern.'$/', $reason)) {
                return true;
            }
        }

        return false;
    }
}
