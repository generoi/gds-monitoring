<?php

namespace GeneroWP\Monitoring\Tests\Integration;

use GeneroWP\Monitoring\Tests\Support\TestCase;

class FormHttpFailuresTest extends TestCase
{
    public function test_timeout_during_gform_after_submission_is_logged_and_throttled(): void
    {
        $formId = $this->form();
        $entryId = $this->entry($formId, time());
        $form = \GFAPI::get_form($formId);
        $entry = \GFAPI::get_entry($entryId);

        $callback = static function (): void {
            do_action(
                'http_api_debug',
                new \WP_Error('http_request_failed', 'cURL error 28: Operation timed out after 5002 milliseconds'),
                'response',
                'WpOrg\Requests\Requests',
                ['timeout' => 5, 'blocking' => true],
                'https://rest.lianamailer.com/api/v1/createAndJoinRecipient'
            );
        };

        add_action('gform_after_submission', $callback, 10, 2);
        try {
            do_action('gform_after_submission', $entry, $form);
            do_action('gform_after_submission', $entry, $form);
        } finally {
            remove_action('gform_after_submission', $callback, 10);
        }

        $this->assertSame([
            "gds-monitoring: report gform blog 1: http error form {$formId} entry {$entryId} (rest.lianamailer.com): cURL error 28: Operation timed out after 5002 milliseconds",
        ], $this->lines);
    }

    public function test_5xx_response_during_gform_after_submission_is_logged(): void
    {
        $formId = $this->form();
        $entryId = $this->entry($formId, time());
        $form = \GFAPI::get_form($formId);
        $entry = \GFAPI::get_entry($entryId);

        $callback = static function (): void {
            do_action(
                'http_api_debug',
                ['response' => ['code' => 502, 'message' => 'Bad Gateway'], 'body' => ''],
                'response',
                'WpOrg\Requests\Requests',
                ['timeout' => 10, 'blocking' => true],
                'https://rest.lianamailer.com/api/v1/createAndJoinRecipient'
            );
        };

        add_action('gform_after_submission', $callback, 10, 2);
        try {
            do_action('gform_after_submission', $entry, $form);
        } finally {
            remove_action('gform_after_submission', $callback, 10);
        }

        $this->assertSame([
            "gds-monitoring: report gform blog 1: http 502 form {$formId} entry {$entryId} (rest.lianamailer.com)",
        ], $this->lines);
    }

    public function test_4xx_non_blocking_short_timeout_and_local_requests_are_ignored(): void
    {
        $formId = $this->form();
        $entryId = $this->entry($formId, time());
        $form = \GFAPI::get_form($formId);
        $entry = \GFAPI::get_entry($entryId);

        $callback = static function (): void {
            // 404 lookup miss (expected control flow)
            do_action(
                'http_api_debug',
                ['response' => ['code' => 404, 'message' => 'Not Found'], 'body' => ''],
                'response',
                'WpOrg\Requests\Requests',
                ['timeout' => 5, 'blocking' => true],
                'https://api.example.com/v1/lookup'
            );
            // Non-blocking async dispatch
            do_action(
                'http_api_debug',
                new \WP_Error('http_request_failed', 'cURL error 28: Operation timed out'),
                'response',
                'WpOrg\Requests\Requests',
                ['timeout' => 5, 'blocking' => false],
                'https://api.example.com/v1/async'
            );
            // Fire-and-forget sub-second timeout (e.g. GF async feed processor)
            do_action(
                'http_api_debug',
                new \WP_Error('http_request_failed', 'cURL error 28: Operation timed out'),
                'response',
                'WpOrg\Requests\Requests',
                ['timeout' => 0.01, 'blocking' => true],
                'https://api.example.com/v1/fire-and-forget'
            );
            // Loopback / same-host requests
            do_action(
                'http_api_debug',
                new \WP_Error('http_request_failed', 'cURL error 28: Operation timed out'),
                'response',
                'WpOrg\Requests\Requests',
                ['timeout' => 5, 'blocking' => true],
                'https://localhost/kinsta-clear-cache'
            );
            do_action(
                'http_api_debug',
                new \WP_Error('http_request_failed', 'cURL error 28: Operation timed out'),
                'response',
                'WpOrg\Requests\Requests',
                ['timeout' => 5, 'blocking' => true],
                home_url('/wp-admin/admin-ajax.php?action=wp_gf_feed_processor')
            );
        };

        add_action('gform_after_submission', $callback, 10, 2);
        try {
            do_action('gform_after_submission', $entry, $form);
        } finally {
            remove_action('gform_after_submission', $callback, 10);
        }

        $this->assertSame([], $this->lines);
    }

    public function test_http_errors_outside_gform_after_submission_are_ignored(): void
    {
        do_action(
            'http_api_debug',
            new \WP_Error('http_request_failed', 'cURL error 28: Operation timed out'),
            'response',
            'WpOrg\Requests\Requests',
            ['timeout' => 5, 'blocking' => true],
            'https://gravityapi.com/wp-content/plugins/gravitymanager/api.php'
        );

        $this->assertSame([], $this->lines);
    }
}
