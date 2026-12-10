<?php

namespace GeneroWP\Monitoring\Tests\Integration;

use GeneroWP\Monitoring\Buffer;
use GeneroWP\Monitoring\Checks\Heartbeat;
use GeneroWP\Monitoring\Checks\Reports;
use GeneroWP\Monitoring\Config;
use GeneroWP\Monitoring\Push;
use GeneroWP\Monitoring\Tests\Support\TestCase;

class PushTest extends TestCase
{
    private string $bufferPath = '';

    public function set_up(): void
    {
        parent::set_up();
        $this->bufferPath = (string) wp_tempnam('gds-mon-buf');
        @unlink($this->bufferPath);
        Push::setBuffer(new Buffer($this->bufferPath));
    }

    public function tear_down(): void
    {
        remove_all_filters('gds/monitoring/endpoint');
        remove_all_filters('gds/monitoring/token');
        remove_all_filters('gds/monitoring/event');
        remove_all_filters('pre_http_request');
        Push::buffer()->clear();
        Push::setBuffer(null);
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
        $buffer = Push::buffer();
        $e1 = Push::event([
            'signature' => 'sig-a',
            'kind' => 'php_error',
            'source' => 'php',
            'level' => 'fatal',
            'message' => 'Boom',
        ], 1_700_000_000);
        $e2 = Push::event([
            'signature' => 'sig-a',
            'kind' => 'php_error',
            'source' => 'php',
            'level' => 'fatal',
            'message' => 'Boom',
        ], 1_700_000_120);

        $this->assertTrue($buffer->record($e1, 1_700_000_000));
        $this->assertFalse($buffer->record($e2, 1_700_000_120));

        $drained = $buffer->drain(1_700_000_120);
        $this->assertCount(1, $drained);
        $this->assertSame(2, $drained[0]['count']);
        $this->assertSame('2023-11-14T22:13:20Z', $drained[0]['first_seen']);
        $this->assertSame('2023-11-14T22:15:20Z', $drained[0]['last_seen']);
        $this->assertSame([], $buffer->peek(1_700_000_120));
    }

    public function test_flush_posts_bearer_payload_and_clears_buffer(): void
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

        $this->assertTrue(Push::flush(now: 1_700_000_010));
        $this->assertNotNull($captured);
        $this->assertSame('https://tools.example.com/api/monitoring/ingest', $captured['url']);
        $this->assertSame('Bearer site-write-token', $captured['args']['headers']['Authorization']);

        $body = json_decode((string) $captured['args']['body'], true);
        $this->assertSame(1, $body['schema_version']);
        $this->assertCount(2, $body['events']);
        $this->assertSame('report', $body['events'][0]['kind']);
        $this->assertSame('plm', $body['events'][0]['source']);
        $this->assertSame('heartbeat', $body['events'][1]['kind']);
        $this->assertSame([], Push::buffer()->peek(1_700_000_010));
    }

    public function test_failed_flush_requeues_events(): void
    {
        add_filter('gds/monitoring/endpoint', fn () => 'https://tools.example.com/api/monitoring/ingest');
        add_filter('gds/monitoring/token', fn () => 'site-write-token');

        add_filter('pre_http_request', fn () => ['response' => ['code' => 503, 'message' => 'Unavailable'], 'body' => '']);

        Reports::write('wp_mail', 'SMTP down', false, 1_700_000_000);

        $this->assertFalse(Push::flush(now: 1_700_000_010));
        $pending = Push::buffer()->peek(1_700_000_010);
        $this->assertCount(1, $pending);
        $this->assertSame('SMTP down', $pending[0]['message']);
    }
}
