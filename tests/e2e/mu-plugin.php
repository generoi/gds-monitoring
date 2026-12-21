<?php

/**
 * End-to-end tests only, mapped into wp-env's site by .wp-env.json: keeps
 * gds-monitoring's lines in an option the Playwright tests read, and adds a
 * feed add-on whose every run fails, as a CRM refusing the entry would.
 */
// An option per line: requests writing at once (a page's beacons) would
// write over each other's in a shared one. mt_rand(): a beacon is answered
// before pluggable.php (wp_rand) loads.
add_filter('gds/monitoring/write', function (bool $write, string $line): bool {
    add_option('gds_monitoring_e2e_line_'.hrtime(true).mt_rand(), $line, '', false);

    return $write;
}, 10, 2);

// Playwright visits all originate from localhost; disable per-IP dedup so the
// e2e suite's 6 page views from one browser reach JsErrors::THRESHOLD.
add_filter('gds/monitoring/js_client_ip', '__return_null');

// A page's upload nonce that expires within seconds, as a day-old cached page's.
add_filter('nonce_life', function ($life, $action = '') {
    $short = (int) get_option('gds_monitoring_e2e_upload_nonce_life');

    return $short && str_starts_with((string) $action, 'gform_file_upload_') ? $short : $life;
}, 10, 2);

// With ?gds_e2e_throw, a script file that throws, an inline one, and a
// script that isn't on the server.
add_action('wp_enqueue_scripts', function (): void {
    if (! isset($_GET['gds_e2e_throw'])) {
        return;
    }
    wp_enqueue_script('gds-e2e-gone', plugins_url('gds-monitoring/tests/e2e/gone.js'), [], null, true);
    wp_enqueue_script('gds-e2e-throws', plugins_url('gds-monitoring/tests/e2e/throws.js'), [], null, true);
    wp_add_inline_script('gds-e2e-throws', 'window.addEventListener("load", function () { null.inline(); });');
});

// With ?gds_e2e_csp, an image the policy blocks, one only a report-only
// policy would, and a blob: audio source media-src blocks. .invalid: the
// browser blocks the first before any request, and the second fails to resolve.
add_action('send_headers', function (): void {
    if (isset($_GET['gds_e2e_csp'])) {
        header("Content-Security-Policy: img-src 'self' data: https://allowed.invalid; media-src 'self'");
        header("Content-Security-Policy-Report-Only: img-src 'self' data:");
    }
});
add_action('wp_footer', function (): void {
    if (isset($_GET['gds_e2e_csp'])) {
        echo '<img src="https://blocked.invalid/px.gif" alt=""><img src="https://allowed.invalid/px.gif" alt="">';
        echo '<script>(function(){var a=document.createElement("audio");a.preload="auto";a.src=URL.createObjectURL(new Blob([new Uint8Array(16)],{type:"audio/mpeg"}));document.body.appendChild(a);a.load();})();</script>';
    }
});

// With ?gds_e2e_inline, a nonce policy and a button with the inline onclick
// Gravity Forms prints, which the policy blocks when the test clicks it.
add_action('send_headers', function (): void {
    if (isset($_GET['gds_e2e_inline'])) {
        header("Content-Security-Policy: script-src 'nonce-gdse2e' 'strict-dynamic'");
    }
});
$gdsE2eNonce = fn (array $attributes): array => isset($_GET['gds_e2e_inline']) ? [...$attributes, 'nonce' => 'gdse2e'] : $attributes;
add_filter('wp_script_attributes', $gdsE2eNonce);
add_filter('wp_inline_script_attributes', $gdsE2eNonce);
add_action('wp_footer', function (): void {
    if (isset($_GET['gds_e2e_inline'])) {
        echo "<button type='button' id='gds-e2e-inline' onclick='gform.submission.handleButtonClick(this);'>Send</button>";
    }
});

add_action('gform_loaded', function (): void {
    GFForms::include_feed_addon_framework();

    class GDS_Monitoring_E2E_Failing_Feed extends GFFeedAddOn
    {
        protected $_version = '1.0';

        protected $_min_gravityforms_version = '2.5';

        protected $_slug = 'gdse2efeed';

        protected $_path = 'gds-monitoring-e2e.php';

        protected $_full_path = __FILE__;

        protected $_title = 'E2E failing feed';

        protected $_short_title = 'E2E feed';

        private static ?self $instance = null;

        public static function get_instance(): self
        {
            return self::$instance ??= new self;
        }

        public function process_feed($feed, $entry, $form)
        {
            $this->add_feed_error('the CRM refused it', $feed, $entry, $form);

            return $entry;
        }
    }

    GFAddOn::register(GDS_Monitoring_E2E_Failing_Feed::class);
}, 5);
