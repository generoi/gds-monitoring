<?php

namespace GeneroWP\Monitoring\Tests\Integration;

use GeneroWP\Monitoring\Checks\AcornErrors;
use GeneroWP\Monitoring\Checks\PhpErrors;
use GeneroWP\Monitoring\Tests\Support\TestCase;

class PhpErrorsTest extends TestCase
{
    public function test_non_fatal_errors_are_ignored(): void
    {
        $check = new PhpErrors;

        $this->assertNull($check->buildEvent([
            'type' => E_WARNING,
            'message' => 'Undefined array key "foo"',
            'file' => '/www/site_123/public/releases/20261210/web/app/themes/gds/app/View.php',
            'line' => 14,
        ], 1_700_000_000));

        $this->assertNull($check->buildEvent([
            'type' => E_DEPRECATED,
            'message' => 'Creation of dynamic property',
            'file' => '/www/site_123/public/web/wp/wp-includes/post.php',
            'line' => 99,
        ], 1_700_000_000));
    }

    public function test_uncaught_exception_extracts_clean_message_and_arg_free_trace(): void
    {
        $check = new PhpErrors;
        $raw = "Uncaught TypeError: App\\Sync::push(): Argument #1 (\$email) must be of type string for \"jane@example.com\" in /www/site_123/public/releases/202612100800/web/app/themes/gds/app/Sync.php on line 42\n"
            ."Stack trace:\n"
            ."#0 /www/site_123/public/releases/202612100800/web/app/themes/gds/app/Hooks.php(18): App\\Sync->push('jane@example.com', 'secret-token')\n"
            ."#1 /www/site_123/public/releases/202612100800/web/wp/wp-includes/class-wp-hook.php(324): App\\Hooks->run(Array)\n"
            ."#2 {main}\n"
            .'  thrown in /www/site_123/public/releases/202612100800/web/app/themes/gds/app/Sync.php on line 42';

        $event = $check->buildEvent([
            'type' => E_ERROR,
            'message' => $raw,
            'file' => '/www/site_123/public/releases/202612100800/web/app/themes/gds/app/Sync.php',
            'line' => 42,
        ], 1_700_000_000);

        $this->assertNotNull($event);
        $this->assertSame('php_error', $event->kind);
        $this->assertSame('fatal', $event->level);
        $this->assertTrue($event->urgent);
        $this->assertTrue($event->alreadyLogged);
        $this->assertSame('web/app/themes/gds/app/Sync.php', $event->file);
        $this->assertSame(42, $event->line);
        $this->assertStringNotContainsString('jane@example.com', $event->message);
        $this->assertStringContainsString('"<value>"', $event->message);
        $this->assertSame([
            'web/app/themes/gds/app/Hooks.php:18 App\\Sync->push()',
            'web/wp/wp-includes/class-wp-hook.php:324 App\\Hooks->run()',
            '{main}',
        ], $event->trace);
    }

    public function test_oom_collapses_to_one_signature_regardless_of_file_or_line(): void
    {
        $check = new PhpErrors;

        $a = $check->buildEvent([
            'type' => E_ERROR,
            'message' => 'Allowed memory size of 268435456 bytes exhausted (tried to allocate 4096 bytes)',
            'file' => '/www/site_123/public/releases/1/web/wp/wp-includes/meta.php',
            'line' => 111,
        ], 1_700_000_000);

        $b = $check->buildEvent([
            'type' => E_ERROR,
            'message' => 'Allowed memory size of 268435456 bytes exhausted (tried to allocate 65536 bytes)',
            'file' => '/www/site_123/public/releases/2/web/app/plugins/acf/acf.php',
            'line' => 888,
        ], 1_700_000_010);

        $this->assertNotNull($a);
        $this->assertNotNull($b);
        $this->assertSame('Allowed memory size exhausted', $a->message);
        $this->assertSame($a->signature, $b->signature);
        $this->assertFalse($a->urgent);
    }

    public function test_same_fatal_across_releases_shares_signature(): void
    {
        $check = new PhpErrors;

        $a = $check->buildEvent([
            'type' => E_ERROR,
            'message' => 'Call to undefined function get_field()',
            'file' => '/www/site_123/public/releases/20261209/web/app/themes/gds/app/Blocks.php',
            'line' => 25,
        ], 1_700_000_000);

        $b = $check->buildEvent([
            'type' => E_ERROR,
            'message' => 'Call to undefined function get_field()',
            'file' => '/www/site_123/public/releases/20261210/web/app/themes/gds/app/Blocks.php',
            'line' => 25,
        ], 1_700_000_010);

        $this->assertNotNull($a);
        $this->assertNotNull($b);
        $this->assertSame($a->signature, $b->signature);
        $this->assertSame('web/app/themes/gds/app/Blocks.php', $a->file);
    }

    public function test_acorn_errors_captures_error_and_higher_with_exception_context(): void
    {
        $check = new AcornErrors;

        $this->assertNull($check->buildEvent((object) [
            'level' => 'warning',
            'message' => 'Cache miss',
            'context' => [],
        ], 1_700_000_000));

        $exception = new \RuntimeException('Blade render failed for jane@example.com');
        $event = $check->buildEvent((object) [
            'level' => 'ERROR',
            'message' => 'Blade render failed for jane@example.com',
            'context' => ['exception' => $exception],
        ], 1_700_000_000);

        $this->assertNotNull($event);
        $this->assertSame('acorn_error', $event->kind);
        $this->assertSame('acorn', $event->source);
        $this->assertSame('error', $event->level);
        $this->assertTrue($event->urgent);
        $this->assertTrue($event->alreadyLogged);
        $this->assertSame('Blade render failed for <email>', $event->message);
        $this->assertNotEmpty($event->file);
        $this->assertNotEmpty($event->trace);
    }

    public function test_ad_hoc_wp_cli_eval_and_shell_fatals_are_ignored(): void
    {
        $check = new PhpErrors;

        // Direct fatal inside wp eval-file eval()'d code (e.g. one-off server script).
        $this->assertNull($check->buildEvent([
            'type' => E_ERROR,
            'message' => 'Uncaught UnexpectedValueException: RecursiveDirectoryIterator::__construct(/home/www/site/uploads/sites/5/redux): Failed to open directory: Permission denied',
            'file' => "/home/www/site/deploy/releases/284/vendor/wp-cli/eval-command/src/EvalFile_Command.php(99) : eval()'d code",
            'line' => 23,
        ], 1_700_000_000));

        // Fatal thrown inside site code when invoked from wp eval-file (appears in trace).
        $this->assertNull($check->buildEvent([
            'type' => E_ERROR,
            'message' => "Uncaught RuntimeException: boom\nStack trace:\n#0 /www/site/vendor/wp-cli/eval-command/src/EvalFile_Command.php(99): eval()\n#1 {main}",
            'file' => '/www/site/web/app/themes/gds/app/Helper.php',
            'line' => 10,
        ], 1_700_000_000));

        // Interactive wp shell REPL fatal.
        $this->assertNull($check->buildEvent([
            'type' => E_ERROR,
            'message' => 'Call to undefined function typo_fn()',
            'file' => "/www/site/vendor/wp-cli/shell-command/src/WP_CLI/Shell/REPL.php(52) : eval()'d code",
            'line' => 1,
        ], 1_700_000_000));
    }

    public function test_ad_hoc_cli_command_detection_skips_eval_but_keeps_cron(): void
    {
        $this->assertTrue(PhpErrors::isAdHocCliCommand(['wp', 'eval', '1/0;'], true));
        $this->assertTrue(PhpErrors::isAdHocCliCommand(['wp', '--allow-root', '--url=https://example.com', 'eval-file', '/tmp/check.php'], true));
        $this->assertTrue(PhpErrors::isAdHocCliCommand(['wp', 'shell'], true));

        // Scheduled CLI commands must still report fatals.
        $this->assertFalse(PhpErrors::isAdHocCliCommand(['wp', 'cron', 'event', 'run', '--due-now'], true));
        $this->assertFalse(PhpErrors::isAdHocCliCommand(['wp', 'action-scheduler', 'run'], true));

        // Non-WP-CLI processes are never treated as ad-hoc CLI commands.
        $this->assertFalse(PhpErrors::isAdHocCliCommand(['wp', 'eval-file', '/tmp/check.php'], false));
    }
}
