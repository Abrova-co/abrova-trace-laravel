<?php

namespace AbrovaTrace\Laravel\Tests\Unit;

use AbrovaTrace\Laravel\AbrovaTrace;
use AbrovaTrace\Laravel\Http\HttpClient;
use AbrovaTrace\Laravel\Tests\TestCase;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Route;

/** traces_sample_rate 0: no transactions; each request is timed as one span, as before. */
class TracingOffTest extends TestCase
{
    private array $sent = [];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('abrovatrace.traces_sample_rate', 0);
        $app['config']->set('abrovatrace.performance.batch_size', 1);
    }

    protected function defineRoutes($router): void
    {
        Route::middleware('api')->get('/api/ping', fn () => 'pong');
    }

    public function test_tracing_off_keeps_the_old_timing(): void
    {
        $trace = $this->app->make(AbrovaTrace::class);
        $mock = new MockHandler(array_fill(0, 10, new Response(201, [], '{}')));
        $http = new HttpClient($trace->getConfig(), function ($r, $o) use ($mock) {
            $this->sent[] = $r->getUri()->getPath();
            return $mock($r, $o);
        });
        foreach (['http' => $http] as $name => $value) {
            $p = new \ReflectionProperty($trace, $name);
            $p->setValue($trace, $value);
        }
        $apm = new \ReflectionProperty($trace, 'apm');
        $client = $apm->getValue($trace);
        if ($client) {
            $h = new \ReflectionProperty($client, 'http');
            $h->setValue($client, $http);
        }

        $this->get('/api/ping')->assertOk();
        $this->assertNotContains('/api/performance/transactions', $this->sent);
        $this->assertContains('/api/performance/spans/batch', $this->sent);
    }
}
