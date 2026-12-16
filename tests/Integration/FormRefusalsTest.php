<?php

namespace GeneroWP\Monitoring\Tests\Integration;

use GeneroWP\Monitoring\Checks\FormRefusals;
use GeneroWP\Monitoring\ScriptMarker;
use GeneroWP\Monitoring\Tests\Support\TestCase;

class FormRefusalsTest extends TestCase
{
    /**
     * A field failing the state check needs a real page's state input, which
     * GFAPI::submit_form() skips: that case, and a real expired upload, are
     * in tests/e2e.
     */
    public function test_other_validation_errors_are_not_logged(): void
    {
        $formId = $this->form(['fields' => [
            ['id' => 1, 'type' => 'select', 'label' => 'Size', 'isRequired' => true, 'choices' => [['text' => 'Small', 'value' => 'small']]],
            ['id' => 2, 'type' => 'email', 'label' => 'Email'],
        ]]);

        $result = \GFAPI::submit_form($formId, ['input_2' => 'not an email']);

        $this->assertFalse($result['is_valid']);
        $this->assertSame([], $this->lines);
    }

    /**
     * @param  int|string  $code
     */
    private function reply($code, string $message): string
    {
        return (string) wp_json_encode(['status' => 'error', 'error' => ['code' => $code, 'message' => $message]]);
    }

    public function test_a_refused_upload_with_a_nonce_is_logged(): void
    {
        (new FormRefusals)->uploadAnswered(
            $this->reply(403, 'Your session has expired. Please refresh the page and try again.'),
            ['form_id' => '4', 'field_id' => '7', '_gform_file_upload_nonce_4_7' => 'abc123']
        );

        $this->assertSame(['gds-monitoring: report gform blog 1: upload nonce expired form 4 field 7'], $this->lines);
    }

    public function test_a_server_failure_is_logged_without_the_file_name(): void
    {
        $check = new FormRefusals;
        $request = ['form_id' => '4', 'field_id' => '7', 'original_filename' => 'jane-doe-cv.pdf', 'name' => 'o_1abc.pdf'];

        $check->uploadAnswered($this->reply(500, 'Failed to upload file.'), $request);
        $check->uploadAnswered($this->reply(105, 'Upload unsuccessful jane-doe-cv.pdf'), $request);

        $this->assertSame([
            'gds-monitoring: report gform blog 1: upload failed form 4 field 7 (500): Failed to upload file.',
            'gds-monitoring: report gform blog 1: upload failed form 4 field 7 (105): Upload unsuccessful',
        ], $this->lines);
    }

    public function test_the_visitors_and_bots_upload_errors_are_not_logged(): void
    {
        $check = new FormRefusals;
        $request = ['form_id' => '4', 'field_id' => '7'];

        $check->uploadAnswered((string) wp_json_encode(['status' => 'ok', 'data' => []]), $request);
        $check->uploadAnswered($this->reply(104, 'The uploaded file type is not allowed.'), $request);
        $check->uploadAnswered($this->reply(400, 'Invalid request.'), $request);
        $check->uploadAnswered($this->reply(401, 'You must be logged in to upload files to this form.'), $request);
        $check->uploadAnswered($this->reply(403, 'Your session has expired.'), $request); // no nonce: not a page
        $check->uploadAnswered('not json', $request);

        $this->assertSame([], $this->lines);
    }

    public function test_slashed_filenames_with_quotes_are_stripped_from_upload_errors(): void
    {
        $check = new FormRefusals;
        $request = [
            'form_id' => '4',
            'field_id' => '7',
            'original_filename' => wp_slash("O'Brien's \"CV\".pdf"),
            'name' => wp_slash("o'1abc.pdf"),
        ];

        $check->uploadAnswered($this->reply(105, "Upload unsuccessful O'Brien's \"CV\".pdf"), $request);
        $check->uploadAnswered($this->reply(106, 'Upload unsuccessful '.esc_html("O'Brien's \"CV\".pdf")), $request);

        $this->assertSame([
            'gds-monitoring: report gform blog 1: upload failed form 4 field 7 (105): Upload unsuccessful',
            'gds-monitoring: report gform blog 1: upload failed form 4 field 7 (106): Upload unsuccessful',
        ], $this->lines);
    }

    public function test_array_request_parameters_do_not_trigger_warnings(): void
    {
        $prevGet = $_GET;
        $prevMethod = $_SERVER['REQUEST_METHOD'] ?? null;

        try {
            $_GET['gf_page'] = ['upload'];
            $_SERVER['REQUEST_METHOD'] = 'POST';
            (new FormRefusals)->startUpload();

            (new FormRefusals)->uploadAnswered(
                $this->reply(500, 'Failed to upload file.'),
                ['form_id' => ['4'], 'field_id' => ['7'], 'original_filename' => ['a.pdf'], 'name' => ['b.pdf']]
            );
        } finally {
            $_GET = $prevGet;
            if ($prevMethod === null) {
                unset($_SERVER['REQUEST_METHOD']);
            } else {
                $_SERVER['REQUEST_METHOD'] = $prevMethod;
            }
        }

        $this->assertSame(['gds-monitoring: report gform blog 1: upload failed form 0 field 0 (500): Failed to upload file.'], $this->lines);
    }

    public function test_unregistered_field_type_is_logged_on_validation_and_throttled(): void
    {
        $formId = $this->form(['fields' => [
            ['id' => 1, 'type' => 'email', 'label' => 'Email'],
            ['id' => 2, 'type' => 'lianamailer', 'label' => 'Consent', 'isRequired' => true],
        ]]);

        \GFAPI::submit_form($formId, ['input_1' => 'jane@example.com']);
        \GFAPI::submit_form($formId, ['input_1' => 'jane@example.com']);

        $this->assertSame([
            "gds-monitoring: report gform blog 1: unregistered field form {$formId}: lianamailer",
        ], $this->lines);
    }

    public function test_unregistered_field_type_is_logged_on_frontend_pre_render(): void
    {
        $formId = $this->form(['fields' => [
            ['id' => 1, 'type' => 'email', 'label' => 'Email'],
            ['id' => 2, 'type' => 'missing_addon_field', 'label' => 'Addon'],
        ]]);

        $form = \GFAPI::get_form($formId);
        apply_filters('gform_pre_render', $form);

        $this->assertSame([
            "gds-monitoring: report gform blog 1: unregistered field form {$formId}: missing_addon_field",
        ], $this->lines);
    }

    public function test_registered_compound_fields_are_not_logged_as_unregistered(): void
    {
        $formId = $this->form(['fields' => [
            ['id' => 1, 'type' => 'product', 'inputType' => 'singleproduct', 'label' => 'Item', 'basePrice' => '10'],
            ['id' => 2, 'type' => 'text', 'label' => 'Name'],
        ]]);

        $form = \GFAPI::get_form($formId);
        apply_filters('gform_pre_render', $form);

        $this->assertSame([], $this->lines);
    }

    public function test_captcha_refusals_report_after_threshold_distinct_real_browsers(): void
    {
        $formId = $this->form();
        $check = new FormRefusals;
        $prevPost = $_POST;
        $prevIp = $_SERVER['REMOTE_ADDR'] ?? null;

        $field = new \stdClass;
        $field->id = 8;
        $field->type = 'altcha';
        $field->failed_validation = true;
        $result = ['is_valid' => false, 'form' => ['id' => $formId, 'fields' => [$field]]];

        try {
            // Bot submission without ScriptMarker is ignored.
            unset($_POST[ScriptMarker::INPUT]);
            $_SERVER['REMOTE_ADDR'] = '203.0.113.10';
            $check->validated($result);

            // Same visitor retrying multiple times counts only once.
            $_POST[ScriptMarker::INPUT] = '1';
            $check->validated($result);
            $check->validated($result);
            $check->validated($result);
            $this->assertSame([], $this->lines);

            // Second distinct IP still below threshold.
            $_SERVER['REMOTE_ADDR'] = '203.0.113.11';
            $check->validated($result);
            $this->assertSame([], $this->lines);

            // Third distinct IP trips the alert.
            $_SERVER['REMOTE_ADDR'] = '203.0.113.12';
            $check->validated($result);
        } finally {
            $_POST = $prevPost;
            if ($prevIp === null) {
                unset($_SERVER['REMOTE_ADDR']);
            } else {
                $_SERVER['REMOTE_ADDR'] = $prevIp;
            }
            delete_transient(FormRefusals::captchaTransient($formId, 'altcha'));
        }

        $this->assertSame([
            "gds-monitoring: report gform blog 1: captcha refused form {$formId} (altcha): 3 visitors in 60 min",
        ], $this->lines);
    }

    public function test_captcha_refusals_outside_the_window_do_not_accumulate(): void
    {
        $formId = $this->form();
        $check = new FormRefusals;
        $prevIp = $_SERVER['REMOTE_ADDR'] ?? null;
        $now = time();

        try {
            $_SERVER['REMOTE_ADDR'] = '203.0.113.20';
            $check->recordCaptchaRefusal($formId, 'captcha', $now - FormRefusals::CAPTCHA_WINDOW - 10);

            $_SERVER['REMOTE_ADDR'] = '203.0.113.21';
            $check->recordCaptchaRefusal($formId, 'captcha', $now - 60);

            $_SERVER['REMOTE_ADDR'] = '203.0.113.22';
            $check->recordCaptchaRefusal($formId, 'captcha', $now);
        } finally {
            if ($prevIp === null) {
                unset($_SERVER['REMOTE_ADDR']);
            } else {
                $_SERVER['REMOTE_ADDR'] = $prevIp;
            }
            delete_transient(FormRefusals::captchaTransient($formId, 'captcha'));
        }

        $this->assertSame([], $this->lines);
    }
}
