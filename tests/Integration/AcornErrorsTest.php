<?php

namespace GeneroWP\Monitoring\Tests\Integration;

use GeneroWP\Monitoring\Checks\AcornErrors;
use GeneroWP\Monitoring\Event;
use GeneroWP\Monitoring\Plugin;
use GeneroWP\Monitoring\Tests\Support\TestCase;
use GeneroWP\Monitoring\Transports\Transport;

// In a site Acorn's own is there, and calls the global app() that exists once Acorn has booted.
require_once dirname(__DIR__).'/Support/'.(function_exists('Roots\\app') ? 'app.php' : 'roots-app.php');

class AcornErrorsTest extends TestCase
{
    /** @var array<string, \Closure> */
    private array $listeners = [];

    public function set_up(): void
    {
        parent::set_up();
        Plugin::setTransports([new class implements Transport
        {
            public function register(): void {}

            public function send(Event $event, int $now = 0): void {}
        }]);

        $this->listeners = [];
        $GLOBALS['roots_app'] = ['events' => new class($this->listeners)
        {
            /** @param array<string, \Closure> $listeners */
            public function __construct(private array &$listeners) {}

            public function listen(string $event, \Closure $listener): void
            {
                $this->listeners[$event] = $listener;
            }
        }];
    }

    public function tear_down(): void
    {
        Plugin::setTransports(null);
        unset($GLOBALS['roots_app']);
        parent::tear_down();
    }

    public function test_an_exception_acorn_logs_is_reported(): void
    {
        (new AcornErrors)->attach();
        $this->log('Blade render failed', ['exception' => new \RuntimeException('Blade render failed')]);

        $this->assertCount(1, $this->events);
        $this->assertSame('acorn_error', $this->events[0]->kind);
    }

    public function test_a_plain_logged_error_is_not_reported(): void
    {
        (new AcornErrors)->attach();
        $this->log('HTTP request failed', ['url' => 'https://api.example.com/']);

        $this->assertSame([], $this->events);
    }

    /** @param array<string, mixed> $context */
    private function log(string $message, array $context): void
    {
        $this->assertArrayHasKey('Illuminate\\Log\\Events\\MessageLogged', $this->listeners);
        $this->listeners['Illuminate\\Log\\Events\\MessageLogged']((object) [
            'level' => 'error',
            'message' => $message,
            'context' => $context,
        ]);
    }
}
