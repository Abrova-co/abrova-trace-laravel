<?php

namespace AbrovaTrace\Laravel\Tests\Unit;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Debug\ExceptionHandler;
use AbrovaTrace\Laravel\AbrovaTrace;
use AbrovaTrace\Laravel\Http\HttpClient;
use AbrovaTrace\Laravel\Http\Middleware\AbrovaTraceMiddleware;
use AbrovaTrace\Laravel\Models\AbrovaTraceError;
use AbrovaTrace\Laravel\Tests\TestCase;

/**
 * Every error report says what it is (`kind`): exceptions are errors, and the
 * app can report one as a warning. Without a level, the report is the same as
 * before plus `kind: "error"`.
 */
class IssueKindTest extends TestCase
{
    /** @var array<int, \Psr\Http\Message\RequestInterface> */
    private array $sent = [];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
        $app['config']->set('abrovatrace.api_url', 'https://trace.example.test');
        $app['config']->set('abrovatrace.performance.enabled', false);
    }

    protected function defineRoutes($router): void
    {
        $router->middleware(['web', AbrovaTraceMiddleware::class])->get('/boom', function () {
            throw new \RuntimeException('boom in a controller');
        });
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication(null);
    }

    private function sdk(): AbrovaTrace
    {
        $trace = $this->app->make(AbrovaTrace::class);

        $mock = new MockHandler(array_fill(0, 50, new Response(201, [], '{"status":"created"}')));
        $handler = function ($request, $options) use ($mock) {
            $this->sent[] = $request;
            return $mock($request, $options);
        };
        $prop = new \ReflectionProperty($trace, 'http');
        $prop->setValue($trace, new HttpClient($trace->getConfig(), $handler));

        return $trace;
    }

    /** @return array<int, array> */
    private function sentTo(string $path): array
    {
        $bodies = [];
        foreach ($this->sent as $request) {
            if ($request->getUri()->getPath() === $path) {
                $bodies[] = json_decode((string) $request->getBody(), true);
            }
        }
        return $bodies;
    }

    // Automatic paths: Laravel's exception handler is an error, never a crash.

    public function test_laravels_exception_handler_reports_kind_error_without_a_level(): void
    {
        $this->sdk();
        $this->app->make(ExceptionHandler::class)->report(new \RuntimeException('from the handler'));

        $errors = $this->sentTo('/api/errors');
        $this->assertCount(1, $errors);
        $this->assertSame('error', $errors[0]['kind']);
        $this->assertArrayNotHasKey('level', $errors[0]);
    }

    public function test_a_failing_route_reports_kind_error(): void
    {
        $this->sdk();
        $this->get('/boom')->assertStatus(500);

        $errors = $this->sentTo('/api/errors');
        $this->assertCount(1, $errors);
        $this->assertSame('error', $errors[0]['kind']);
        $this->assertArrayNotHasKey('level', $errors[0]);
    }

    // Manual capture.

    public function test_capture_exception_by_default_is_kind_error_and_sends_no_level(): void
    {
        $trace = $this->sdk();
        $trace->captureException(new \RuntimeException('caught'));
        $trace->captureException(new \RuntimeException('caught with extra'), ['extra' => ['order_id' => 7]]);

        $errors = $this->sentTo('/api/errors');
        $this->assertCount(2, $errors);
        foreach ($errors as $body) {
            $this->assertSame('error', $body['kind']);
            $this->assertArrayNotHasKey('level', $body);
        }
        $this->assertSame(7, $errors[1]['extra']['order_id']);
    }

    public function test_the_payload_is_unchanged_apart_from_kind(): void
    {
        $trace = $this->sdk();
        $trace->captureException(new \RuntimeException('same as before'));

        $body = $this->sentTo('/api/errors')[0];
        $this->assertSame(
            ['message', 'stack_trace', 'platform', 'kind', 'environment', 'timestamp', 'breadcrumbs', 'extra', 'user_agent', 'url', 'event_id'],
            array_keys($body)
        );
        $this->assertSame('same as before', $body['message']);
        $this->assertSame('laravel', $body['platform']);
    }

    public function test_level_warning_gives_kind_and_level_warning(): void
    {
        $trace = $this->sdk();
        $trace->captureException(new \RuntimeException('a warning'), ['level' => 'warning']);
        $trace->captureException(new \RuntimeException('a warn'), ['level' => 'warn']);
        $trace->captureException(new \RuntimeException('upper case'), ['level' => 'WARNING']);

        $errors = $this->sentTo('/api/errors');
        $this->assertCount(3, $errors);
        foreach ($errors as $body) {
            $this->assertSame('warning', $body['kind']);
            $this->assertSame('warning', $body['level']);
        }
    }

    public function test_level_error_gives_kind_and_level_error(): void
    {
        $trace = $this->sdk();
        $trace->captureException(new \RuntimeException('an error'), ['level' => 'error']);

        $body = $this->sentTo('/api/errors')[0];
        $this->assertSame('error', $body['kind']);
        $this->assertSame('error', $body['level']);
    }

    public function test_an_unknown_level_is_ignored(): void
    {
        $trace = $this->sdk();
        $trace->captureException(new \RuntimeException('odd level'), ['level' => 'shout']);
        $trace->captureException(new \RuntimeException('not a string'), ['level' => 3]);

        foreach ($this->sentTo('/api/errors') as $body) {
            $this->assertSame('error', $body['kind']);
            $this->assertArrayNotHasKey('level', $body);
        }
    }

    public function test_before_send_sees_level_and_kind_and_can_change_them(): void
    {
        $seen = [];
        $this->app['config']->set('abrovatrace.before_send', function ($event) use (&$seen) {
            $seen[] = $event->level;
            if ($event->message === 'make it a warning') {
                $event->level = 'warning';
            }
            return $event;
        });
        $this->app->forgetInstance(AbrovaTrace::class);
        $trace = $this->sdk();

        $trace->captureException(new \RuntimeException('plain'));
        $trace->captureException(new \RuntimeException('make it a warning'));

        $this->assertSame([null, null], $seen);
        $errors = $this->sentTo('/api/errors');
        $this->assertSame('error', $errors[0]['kind']);
        $this->assertSame('warning', $errors[1]['kind']);
        $this->assertSame('warning', $errors[1]['level']);
    }

    public function test_messages_carry_no_kind(): void
    {
        $trace = $this->sdk();
        $trace->captureMessage('hello', ['level' => 'warning']);

        $body = $this->sentTo('/api/messages')[0];
        $this->assertArrayNotHasKey('kind', $body);
        $this->assertSame('warning', $body['level']);
    }

    // The kind matches how Abrova Trace reads a report without one, also for
    // marks an app puts in `extra` itself.

    /** @return array<string, array{0: array, 1: ?string, 2: string}> extra, level, kind */
    public static function marks(): array
    {
        return [
            'nothing' => [[], null, 'error'],
            'anr' => [['error_type' => 'anr'], null, 'freeze'],
            'exit reason anr' => [['error_type' => 'native_crash', 'exit_reason' => 'anr'], null, 'freeze'],
            'unresponsive' => [['crashType' => 'unresponsive'], null, 'freeze'],
            'uncaught_exception' => [['error_type' => 'uncaught_exception'], null, 'crash'],
            'uncaughtException' => [['error_type' => 'uncaughtException'], null, 'crash'],
            'native_crash' => [['error_type' => 'native_crash'], null, 'crash'],
            'abnormal_termination' => [['crashType' => 'abnormal_termination'], null, 'crash'],
            'error boundary' => [['errorBoundary' => true], null, 'crash'],
            'other error_type' => [['error_type' => 'QueryException'], null, 'error'],
            'extra level warning' => [['level' => 'warning'], null, 'warning'],
            'extra level warn' => [['level' => 'warn'], null, 'warning'],
            'level warning' => [[], 'warning', 'warning'],
            'level error beats extra' => [['level' => 'warning'], 'error', 'error'],
            'crash beats warning' => [['error_type' => 'uncaught_exception'], 'warning', 'crash'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('marks')]
    public function test_kind_follows_the_marks_of_the_report(array $extra, ?string $level, string $kind): void
    {
        $err = AbrovaTraceError::fromThrowable(new \RuntimeException('x'), ['extra' => $extra]);
        $err->level = $level;

        $this->assertSame($kind, $err->toArray()['kind']);
    }

    public function test_a_kind_set_on_the_report_wins_and_a_wrong_one_is_ignored(): void
    {
        $err = AbrovaTraceError::fromThrowable(new \RuntimeException('x'));
        $err->kind = 'crash';
        $this->assertSame('crash', $err->toArray()['kind']);

        $err->kind = 'disaster';
        $this->assertSame('error', $err->toArray()['kind']);
    }
}
