<?php

use GeneroWP\Monitoring\Tests\Support\TestFeedAddOn;

/**
 * Integration only: the checks hook into Gravity Forms' own submission,
 * notes, feeds and entries, none of which mean anything against mocks. The
 * real Gravity Forms is a dev dependency, loaded here beside the plugin.
 */
// bootstrap-site.php points these to a site's own.
$vendor ??= dirname(__DIR__).'/vendor';
$gravityForms ??= $vendor.'/generoi/gravityforms/gravityforms.php';
$autoload = $vendor.'/autoload.php';

// "plugins/gds-monitoring" in wp-env, "mu-plugins/gds-monitoring" in a site.
define('GDS_MONITORING_TESTED_DIR', basename(dirname(__DIR__, 2)).'/'.basename(dirname(__DIR__)));

if (! file_exists($autoload)) {
    exit("Run `composer install` first.\n");
}

require_once $autoload;

$wpPhpunit = getenv('WP_PHPUNIT__DIR') ?: $vendor.'/wp-phpunit/wp-phpunit';

require_once $wpPhpunit.'/includes/functions.php';

tests_add_filter('muplugins_loaded', function () use ($gravityForms): void {
    require $gravityForms;
    require dirname(__DIR__).'/gds-monitoring.php';
});

// A feed add-on of the tests' own, registered as Gravity Forms expects.
tests_add_filter('gform_loaded', function (): void {
    GFForms::include_feed_addon_framework();
    GFAddOn::register(TestFeedAddOn::class);
}, 5);

require $wpPhpunit.'/includes/bootstrap.php';

// Gravity Forms' tables, as its activation creates them.
GFForms::setup(true);

// On for a new install, and sent by a background request that no test makes.
update_option('gform_enable_async_notifications', false);
