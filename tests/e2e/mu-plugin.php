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

// With setup.php's "csp", a site whose theme adds its policy's nonce to
// WordPress's inline scripts and, in a buffer opened on `wp`, to the rest, and an add-on that echoes a script of its
// own just before that, as Gravity Forms' Google Analytics add-on does. With
// "csp-bare", the theme has no such buffer and a plugin prints an onclick and a
// script in the footer.
add_action('send_headers', function (): void {
    if (get_option('gds_monitoring_e2e_csp')) {
        header("Content-Security-Policy: script-src 'self' 'nonce-e2e'; script-src-attr ".(get_option('gds_monitoring_e2e_csp') === 'csp' ? "'unsafe-inline'" : "'none'").'; worker-src blob:');
    }
});
add_filter('wp_inline_script_attributes', fn (array $attributes): array => get_option('gds_monitoring_e2e_csp') ? $attributes + ['nonce' => 'e2e'] : $attributes);
add_action('wp', function (): void {
    if (get_option('gds_monitoring_e2e_csp') && isset($_POST['gform_submit'])) {
        echo '<script>window.parent.GDS_E2E.track("'.esc_js(wp_unslash($_POST['input_1'] ?? '')).'");</script>';
    }
}, 9);
add_action('wp', function (): void {
    if (get_option('gds_monitoring_e2e_csp') === 'csp') {
        ob_start(fn (string $html): string => (string) preg_replace('/<script(?=[\s>])(?![^>]*\snonce=)/', '<script nonce="e2e"', $html));
    }
}, 10);

add_action('wp_footer', function (): void {
    if (get_option('gds_monitoring_e2e_csp') === 'csp-bare') {
        echo '<button onclick="GDS_E2E.open()">Open</button><script>GDS_E2E.init();</script>';
    }
});

// With ?gds_e2e_redirect, a redirect.
add_action('template_redirect', function (): void {
    if (isset($_GET['gds_e2e_redirect'])) {
        wp_safe_redirect(home_url('/'));
        exit;
    }
});

// On a gds_e2e_refresh, the page in JSON, collected as FacetWP does it.
add_action('init', function (): void {
    if (! isset($_POST['gds_e2e_refresh'])) {
        return;
    }
    add_filter('wp_should_output_buffer_template_for_enhancement', '__return_false', 1);
    add_action('shutdown', function (): void {
        wp_send_json(['template' => ob_get_clean()]);
    }, 0);
    ob_start();
});

// With ?gds_e2e_download=<hook>, a file larger than the memory limit, sent on
// that hook as a plugin that doesn't clear the output buffers does.
$download = function (): void {
    if (($_GET['gds_e2e_download'] ?? '') !== current_action()) {
        return;
    }
    ini_set('memory_limit', '64M');
    $file = tmpfile();
    ftruncate($file, 80 * MB_IN_BYTES);
    header('Content-Type: application/octet-stream');
    fpassthru($file);
    exit;
};
add_action('plugins_loaded', $download);
// Gravity Forms keeps a buffer of its own open, which would hold the file too.
add_action('parse_request', function (): void {
    while (isset($_GET['gds_e2e_download']) && ob_get_level() > 0) {
        ob_end_clean();
    }
});
add_action('template_redirect', $download);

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
