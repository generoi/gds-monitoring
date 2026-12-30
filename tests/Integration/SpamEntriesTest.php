<?php

namespace GeneroWP\Monitoring\Tests\Integration;

use GeneroWP\Monitoring\Checks\SpamEntries;
use GeneroWP\Monitoring\ScriptMarker;
use GeneroWP\Monitoring\Tests\Support\TestCase;

class SpamEntriesTest extends TestCase
{
    /**
     * Submits through Gravity Forms with a spam filter that flags the
     * submission for reason, as the honeypot or reCAPTCHA does.
     */
    private function submitAsSpam(string $filter, string $reason, ?int $formId = null): int
    {
        $formId ??= $this->form();
        $spam = function (bool $isSpam, array $form) use ($filter, $reason): bool {
            if ($filter !== '') {
                \GFCommon::set_spam_filter((int) $form['id'], $filter, $reason);
            }

            return true;
        };
        add_filter('gform_entry_is_spam', $spam, 1000, 2);
        $result = \GFAPI::submit_form($formId, ['input_1' => 'Jane']);
        remove_filter('gform_entry_is_spam', $spam, 1000);
        unset(\GFFormDisplay::$submission[$formId]);

        $this->assertIsArray($result);
        $this->assertTrue($result['is_valid'], print_r($result, true));
        $this->assertSame('spam', \GFAPI::get_entry((int) $result['entry_id'])['status']);

        return $formId;
    }

    public function test_a_real_person_caught_on_a_stale_page_is_logged(): void
    {
        $formId = $this->submitAsSpam('Honeypot Spam Filter', 'The form failed state validation before it was successfully submitted. This typically indicates bot activity or manual tampering.');

        $this->assertCount(1, $this->lines);
        $this->assertMatchesRegularExpression(
            "/^gds-monitoring: report gform blog 1: spam form {$formId} entry \d+ \(Honeypot Spam Filter\): The form failed state validation before it was successfully submitted\. This typically indicates bot $/",
            $this->lines[0]
        );
    }

    public function test_spam_posted_to_a_url_that_404s_is_skipped(): void
    {
        $GLOBALS['wp_query']->set_404();
        $this->submitAsSpam('Honeypot Spam Filter', 'The form failed state validation before it was successfully submitted. This typically indicates bot activity or manual tampering.');
        $GLOBALS['wp_query']->init();

        $this->assertSame([], $this->lines);
    }

    /**
     * @return array<string,array{string,string}>
     */
    public static function bots(): array
    {
        return [
            'honeypot filled' => ['Honeypot Spam Filter', 'The honeypot input is not empty.'],
            'URL in field' => ['Honeypot Spam Filter', 'A link or URL was found in field: Name (#6 - name).'],
            'no version_hash' => ['Honeypot Spam Filter', 'The version_hash was not included in the submission.'],
            'source URL mismatch' => ['Honeypot Spam Filter', 'The source URL does not match the expected URL.'],
            'speed check' => ['Honeypot Spam Filter', '1 of 3 submissions met the speed check threshold (500 ms). Min required: 2. All speeds (ms): 120, 90, 800.'],
            'reCAPTCHA low score' => ['reCAPTCHA', 'Score of 0.1 is less than or equal to the threshold of 0.5.'],
            'ALTCHA rate limit' => ['ALTCHA', 'The submission rate limit for this IP address was exceeded.'],
        ];
    }

    /**
     * @dataProvider bots
     */
    public function test_reasons_only_bots_give_are_skipped(string $filter, string $reason): void
    {
        $this->submitAsSpam($filter, $reason);

        $this->assertSame([], $this->lines);
    }

    /**
     * @return array<string,array{string}>
     */
    public static function scriptReasons(): array
    {
        return [
            'no version_hash' => ['The version_hash was not included in the submission.'],
            'no submission speeds' => ['The gform_submission_speeds input is empty or invalid.'],
            'source URL mismatch' => ['The source URL does not match the expected URL.'],
        ];
    }

    /**
     * Our script ran, Gravity Forms' didn't: a person whose page failed to
     * load or run it. Requires SCRIPT_THRESHOLD distinct visitors in an hour.
     *
     * @dataProvider scriptReasons
     */
    public function test_a_person_whose_gravity_forms_script_did_not_run_is_logged(string $reason): void
    {
        $formId = $this->form();
        $prevIp = $_SERVER['REMOTE_ADDR'] ?? null;
        $_POST[ScriptMarker::INPUT] = '1';

        try {
            for ($i = 1; $i <= SpamEntries::SCRIPT_THRESHOLD; $i++) {
                $_SERVER['REMOTE_ADDR'] = '192.0.2.'.$i;
                $this->submitAsSpam('Honeypot Spam Filter', $reason, $formId);
                if ($i < SpamEntries::SCRIPT_THRESHOLD) {
                    $this->assertSame([], $this->lines);
                }
            }
        } finally {
            unset($_POST[ScriptMarker::INPUT]);
            if ($prevIp === null) {
                unset($_SERVER['REMOTE_ADDR']);
            } else {
                $_SERVER['REMOTE_ADDR'] = $prevIp;
            }
            delete_transient(SpamEntries::scriptSpamTransient($formId, $reason));
        }

        $this->assertCount(1, $this->lines);
        $this->assertMatchesRegularExpression('/^gds-monitoring: report gform blog 1: spam form '.$formId.' entry \d+ \(Honeypot Spam Filter\): '.preg_quote($reason, '/').'$/', $this->lines[0]);
    }

    public function test_repeated_script_reason_from_same_ip_is_not_logged(): void
    {
        $formId = $this->form();
        $reason = 'The version_hash was not included in the submission.';
        $prevIp = $_SERVER['REMOTE_ADDR'] ?? null;
        $_POST[ScriptMarker::INPUT] = '1';
        $_SERVER['REMOTE_ADDR'] = '192.0.2.10';

        try {
            for ($i = 0; $i < SpamEntries::SCRIPT_THRESHOLD + 2; $i++) {
                $this->submitAsSpam('Honeypot Spam Filter', $reason, $formId);
            }
        } finally {
            unset($_POST[ScriptMarker::INPUT]);
            if ($prevIp === null) {
                unset($_SERVER['REMOTE_ADDR']);
            } else {
                $_SERVER['REMOTE_ADDR'] = $prevIp;
            }
            delete_transient(SpamEntries::scriptSpamTransient($formId, $reason));
        }

        $this->assertSame([], $this->lines);
    }

    public function test_other_bot_reasons_are_skipped_whatever_ran(): void
    {
        $_POST[ScriptMarker::INPUT] = '1';
        $this->submitAsSpam('Honeypot Spam Filter', 'The honeypot input is not empty.');
        unset($_POST[ScriptMarker::INPUT]);

        $this->assertSame([], $this->lines);
    }

    public function test_altcha_content_filter_is_logged(): void
    {
        $this->submitAsSpam('ALTCHA', 'The content filter matched: keyword.');

        $this->assertStringEndsWith('(ALTCHA): The content filter matched: keyword.', $this->lines[0] ?? '');
    }

    public function test_spam_without_a_reason_says_so(): void
    {
        $this->submitAsSpam('', '');

        $this->assertStringEndsWith('(unknown): no reason recorded', $this->lines[0] ?? '');
    }

    public function test_cleantalk_gives_its_verdict_as_the_reason(): void
    {
        $GLOBALS['ct_gform_is_spam'] = true;
        $GLOBALS['ct_gform_response'] = '*** Forbidden. Please enable JavaScript. <b>Anti-Spam by CleanTalk</b>. ***';
        $this->submitAsSpam('', '');
        unset($GLOBALS['ct_gform_is_spam'], $GLOBALS['ct_gform_response']);

        $this->assertStringEndsWith('(CleanTalk): *** Forbidden. Please enable JavaScript. Anti-Spam by CleanTalk. ***', $this->lines[0] ?? '');
    }

    public function test_cleantalk_sender_blacklisted_is_skipped(): void
    {
        $GLOBALS['ct_gform_is_spam'] = true;
        $GLOBALS['ct_gform_response'] = '*** Forbidden. Sender blacklisted. <b>Anti-Spam by CleanTalk</b>. ***';
        $this->submitAsSpam('', '');
        unset($GLOBALS['ct_gform_is_spam'], $GLOBALS['ct_gform_response']);

        $this->assertSame([], $this->lines);
    }

    public function test_an_entry_that_is_not_spam_is_not_logged(): void
    {
        $result = \GFAPI::submit_form($this->form(), ['input_1' => 'Jane']);

        $this->assertIsArray($result);
        $this->assertSame([], $this->lines);
    }
}
