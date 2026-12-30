<?php

namespace GeneroWP\Monitoring\Tests\Integration;

use GeneroWP\Monitoring\Buffer;
use GeneroWP\Monitoring\Checks\Heartbeat;
use GeneroWP\Monitoring\Checks\PhpErrors;
use GeneroWP\Monitoring\Checks\Reports;
use GeneroWP\Monitoring\Config;
use GeneroWP\Monitoring\Event;
use GeneroWP\Monitoring\Plugin;
use GeneroWP\Monitoring\Tests\Support\TestCase;
use GeneroWP\Monitoring\Transports\ErrorLogTransport;
use GeneroWP\Monitoring\Transports\HttpTransport;
use GeneroWP\Monitoring\Transports\Transport;

class TransportTest extends TestCase
{
    private string $bufferPath = '';

    private ?HttpTransport $http = null;

    public function set_up(): void
    {
        parent::set_up();
        $this->bufferPath = (string) wp_tempnam('gds-mon-buf');
        @unlink($this->bufferPath);
        $this->http = new HttpTransport(new Buffer($this->bufferPath));
        Plugin::setTransports([new ErrorLogTransport, $this->http]);
    }

    public function tear_down(): void
    {
        remove_all_filters('gds/monitoring/endpoint');
        remove_all_filters('gds/monitoring/token');
        remove_all_filters('gds/monitoring/write_error_log');
        remove_all_filters('gds/monitoring/event');
        remove_all_filters('gds/monitoring/transports');
        remove_all_filters('pre_http_request');
        $this->http?->buffer()->clear();
        Plugin::setTransports(null);
        parent::tear_down();
    }

    public function test_config_requires_https_or_localhost_and_token(): void
    {
        $this->assertFalse(Config::isConfigured());

        add_filter('gds/monitoring/endpoint', fn () => 'http://tools.example.com/api/monitoring/ingest');
        add_filter('gds/monitoring/token', fn () => 'tok_123');
        $this->assertFalse(Config::isConfigured());

        remove_all_filters('gds/monitoring/endpoint');
        add_filter('gds/monitoring/endpoint', fn () => 'https://tools.example.com/api/monitoring/ingest');
        $this->assertTrue(Config::isConfigured());

        remove_all_filters('gds/monitoring/endpoint');
        add_filter('gds/monitoring/endpoint', fn () => 'http://127.0.0.1:3001/api/monitoring/ingest');
        $this->assertTrue(Config::isConfigured());
    }

    public function test_buffer_deduplicates_events_and_tracks_window(): void
    {
        $buffer = $this->http->buffer();
        $e1 = Event::create('sig-a', 'php_error', 'php', 'fatal', 'Boom', 1_700_000_000);
        $e2 = Event::create('sig-a', 'php_error', 'php', 'fatal', 'Boom', 1_700_000_120);

        $this->assertTrue($buffer->record($e1, 1_700_000_000));
        $this->assertTrue($buffer->record($e2, 1_700_000_120));

        $drained = $buffer->drain(1_700_000_120);
        $this->assertCount(1, $drained);
        $this->assertSame(2, $drained[0]->count);
        $this->assertSame('2023-11-14T22:13:20Z', $drained[0]->firstSeen);
        $this->assertSame('2023-11-14T22:15:20Z', $drained[0]->lastSeen);
        $this->assertSame([], $buffer->peek(1_700_000_120));
        $this->assertFileDoesNotExist($buffer->file());
    }

    public function test_buffer_stops_appending_at_storm_cap(): void
    {
        $buffer = $this->http->buffer();
        file_put_contents($buffer->file(), str_repeat(' ', Buffer::MAX_BYTES));

        $event = Event::create('sig-storm', 'php_error', 'php', 'fatal', 'Storm', 1_700_000_000);
        $this->assertFalse($buffer->record($event, 1_700_000_000));
    }

    public function test_captures_logged_errors_is_false_when_unconfigured(): void
    {
        $this->assertFalse(Plugin::capturesLoggedErrors());

        add_filter('gds/monitoring/endpoint', fn () => 'https://tools.example.com/api/monitoring/ingest');
        add_filter('gds/monitoring/token', fn () => 'site-write-token');
        $this->assertTrue(Plugin::capturesLoggedErrors());
    }

    public function test_http_transport_posts_bearer_payload_and_clears_buffer(): void
    {
        add_filter('gds/monitoring/endpoint', fn () => 'https://tools.example.com/api/monitoring/ingest');
        add_filter('gds/monitoring/token', fn () => 'site-write-token');

        $captured = null;
        add_filter('pre_http_request', function ($pre, array $args, string $url) use (&$captured) {
            $captured = ['url' => $url, 'args' => $args];

            return ['response' => ['code' => 202, 'message' => 'Accepted'], 'body' => '{"ok":true}'];
        }, 10, 3);

        Reports::write('plm', 'Sync timed out', false, 1_700_000_000);
        (new Heartbeat)->run(1_700_000_000);

        // Both transports received the events: error_log lines AND HTTP batch.
        $this->assertCount(2, $this->lines);

        $this->assertTrue($this->http->flush(now: 1_700_000_010));
        $this->assertNotNull($captured);
        $this->assertSame('https://tools.example.com/api/monitoring/ingest', $captured['url']);
        $this->assertSame('Bearer site-write-token', $captured['args']['headers']['Authorization']);

        $body = json_decode((string) $captured['args']['body'], true);
        $this->assertSame(1, $body['schema_version']);
        $this->assertCount(2, $body['events']);
        $this->assertSame('report', $body['events'][0]['kind']);
        $this->assertSame('plm', $body['events'][0]['source']);
        $this->assertSame('heartbeat', $body['events'][1]['kind']);
        $this->assertSame([], $this->http->buffer()->peek(1_700_000_010));
    }

    public function test_failed_http_flush_requeues_events(): void
    {
        add_filter('gds/monitoring/endpoint', fn () => 'https://tools.example.com/api/monitoring/ingest');
        add_filter('gds/monitoring/token', fn () => 'site-write-token');

        add_filter('pre_http_request', fn () => ['response' => ['code' => 503, 'message' => 'Unavailable'], 'body' => '']);

        Reports::write('wp_mail', 'SMTP down', false, 1_700_000_000);

        $this->assertFalse($this->http->flush(now: 1_700_000_010));
        $pending = $this->http->buffer()->peek(1_700_000_010);
        $this->assertCount(1, $pending);
        $this->assertSame('SMTP down', $pending[0]->message);
    }

    public function test_permanent_4xx_http_failure_does_not_requeue_forever(): void
    {
        add_filter('gds/monitoring/endpoint', fn () => 'https://tools.example.com/api/monitoring/ingest');
        add_filter('gds/monitoring/token', fn () => 'revoked-token');

        add_filter('pre_http_request', fn () => ['response' => ['code' => 401, 'message' => 'Unauthorized'], 'body' => '']);

        Reports::write('wp_mail', 'Rejected batch', false, 1_700_000_000);

        $this->assertFalse($this->http->flush(now: 1_700_000_010));
        $this->assertSame([], $this->http->buffer()->peek(1_700_000_010));
    }

    public function test_emit_isolates_throwing_and_reentrant_transports(): void
    {
        $received = [];
        $broken = new class implements Transport
        {
            public function register(): void {}

            public function send(Event $event, int $now = 0): void
            {
                throw new \RuntimeException('transport boom');
            }
        };
        $reentrant = new class($received) implements Transport
        {
            /** @param list<Event> $received */
            public function __construct(private array &$received) {}

            public function register(): void {}

            public function send(Event $event, int $now = 0): void
            {
                $this->received[] = $event;
                // Re-entrant emit must be ignored, not recurse infinitely.
                Plugin::emit($event, $now);
            }
        };

        Plugin::setTransports([$broken, $reentrant]);
        Reports::write('plm', 'Still delivered', false, 1_700_000_000);

        $this->assertCount(1, $received);
        $this->assertSame('Still delivered', $received[0]->message);
    }

    public function test_error_log_transport_skips_already_logged_events_and_respects_toggle(): void
    {
        add_filter('gds/monitoring/endpoint', fn () => 'https://tools.example.com/api/monitoring/ingest');
        add_filter('gds/monitoring/token', fn () => 'site-write-token');

        $fatal = (new PhpErrors)->buildEvent([
            'type' => E_ERROR,
            'message' => 'Call to undefined function nope()',
            'file' => '/www/site_1/public/web/app/themes/gds/app/Test.php',
            'line' => 9,
        ], 1_700_000_000);

        $this->assertNotNull($fatal);
        Plugin::emit($fatal, 1_700_000_000);

        // Already logged by PHP itself: ErrorLogTransport skips it, HttpTransport buffers it.
        $this->assertSame([], $this->lines);
        $this->assertCount(1, $this->http->buffer()->peek(1_700_000_000));

        // Disabling error_log stops Reports from writing lines while HTTP still buffers.
        add_filter('gds/monitoring/write_error_log', '__return_false');
        Reports::write('plm', 'Silent in error_log', false, 1_700_000_005);

        $this->assertSame([], $this->lines);
        $this->assertCount(2, $this->http->buffer()->peek(1_700_000_005));
    }

    public function test_custom_transport_can_be_plugged_in(): void
    {
        $received = [];
        $spy = new class($received) implements Transport
        {
            /** @param list<Event> $received */
            public function __construct(private array &$received) {}

            public function register(): void {}

            public function send(Event $event, int $now = 0): void
            {
                $this->received[] = $event;
            }
        };

        Plugin::setTransports([$spy]);
        Reports::write('plm', 'Delivered to spy', false, 1_700_000_000);

        $this->assertSame([], $this->lines);
        $this->assertCount(1, $received);
        $this->assertSame('plm', $received[0]->source);
        $this->assertSame('Delivered to spy', $received[0]->message);
    }

    public function test_is_path_allowed_respects_open_basedir(): void
    {
        $this->assertTrue(Config::isPathAllowed('/tmp/gds-monitoring.ndjson', ''));

        $restriction = implode(PATH_SEPARATOR, [
            '/home/www/ekorosk/deploy',
            '/var/tmp',
        ]);

        $this->assertFalse(Config::isPathAllowed('', $restriction));
        $this->assertFalse(Config::isPathAllowed('/tmp', $restriction));
        $this->assertFalse(Config::isPathAllowed('/tmp/gds-monitoring-abc.ndjson', $restriction));
        $this->assertFalse(Config::isPathAllowed('/var/tmp2/gds-monitoring-abc.ndjson', $restriction));
        $this->assertFalse(Config::isPathAllowed('/var/tmp/../../tmp/gds-monitoring-abc.ndjson', $restriction));

        $this->assertTrue(Config::isPathAllowed('/var/tmp', $restriction));
        $this->assertTrue(Config::isPathAllowed('/var/tmp/', $restriction));
        $this->assertTrue(Config::isPathAllowed('/var/tmp/gds-monitoring-abc.ndjson', $restriction));
        $this->assertTrue(Config::isPathAllowed('/home/www/ekorosk/deploy/web/app/cache', $restriction));
    }

    public function test_buffer_dir_falls_back_to_allowed_writable_candidate(): void
    {
        $allowedDir = rtrim(sys_get_temp_dir(), '/\\').'/gds-mon-allowed-'.bin2hex(random_bytes(4));
        mkdir($allowedDir, 0750, true);

        try {
            $resolved = Config::bufferDir(
                ['/tmp', sys_get_temp_dir(), $allowedDir],
                $allowedDir
            );

            $this->assertSame($allowedDir, $resolved);
        } finally {
            @rmdir($allowedDir);
        }
    }

    public function test_buffer_works_under_real_open_basedir_without_warnings(): void
    {
        if (! is_dir('/var/tmp') || ! is_writable('/var/tmp') || ! function_exists('proc_open')) {
            $this->markTestSkipped('/var/tmp or proc_open is unavailable in this environment.');
        }

        $repoRoot = dirname(__DIR__, 2);
        $openBasedir = implode(PATH_SEPARATOR, [$repoRoot, '/var/tmp']);
        $script = <<<'PHP'
spl_autoload_register(static function (string $class) use ($argv): void {
    require $argv[1] . '/src/' . str_replace(['GeneroWP\\Monitoring\\', '\\'], ['', '/'], $class) . '.php';
});
function apply_filters($tag, $value) { return $value; }
$warnings = [];
set_error_handler(static function (int $errno, string $errstr) use (&$warnings): bool {
    $warnings[] = $errstr;
    return false;
});
$dir = GeneroWP\Monitoring\Config::bufferDir();
$file = $dir . '/gds-mon-openbasedir-' . bin2hex(random_bytes(4)) . '.ndjson';
$event = GeneroWP\Monitoring\Event::create('sig-ob', 'php_error', 'php', 'fatal', 'Boom', 1700000000);
$buf = new GeneroWP\Monitoring\Buffer($file);
$recorded = $buf->record($event, 1700000000);
$drained = $buf->drain(1700000000);
$blocked = new GeneroWP\Monitoring\Buffer('/tmp/gds-mon-blocked-' . bin2hex(random_bytes(4)) . '.ndjson');
$blockedRecord = $blocked->record($event, 1700000000);
$blockedPeek = $blocked->peek(1700000000);
$blockedDrain = $blocked->drain(1700000000);
$blocked->clear();
echo json_encode([
    'dir' => $dir,
    'recorded' => $recorded,
    'drained' => count($drained),
    'blockedRecord' => $blockedRecord,
    'blockedPeek' => count($blockedPeek),
    'blockedDrain' => count($blockedDrain),
    'warnings' => $warnings,
]);
PHP;

        $cmd = [
            PHP_BINARY,
            '-d', 'error_reporting='.E_ALL,
            '-d', 'display_errors=1',
            '-d', 'open_basedir='.$openBasedir,
            '-r', $script,
            '--',
            $repoRoot,
        ];

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open($cmd, $descriptors, $pipes);
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);

        $this->assertSame(0, $exitCode, "Subprocess failed: {$stderr}\n{$stdout}");
        $this->assertSame('', trim($stderr));

        $result = json_decode($stdout, true);
        $this->assertIsArray($result, "Unexpected stdout: {$stdout}");
        $this->assertSame('/var/tmp', $result['dir']);
        $this->assertTrue($result['recorded']);
        $this->assertSame(1, $result['drained']);
        $this->assertFalse($result['blockedRecord']);
        $this->assertSame(0, $result['blockedPeek']);
        $this->assertSame(0, $result['blockedDrain']);
        $this->assertSame([], $result['warnings']);
    }
}
