<?php

namespace AbrovaTrace\Laravel\Tests\Unit;

use AbrovaTrace\Laravel\AbrovaTrace;
use AbrovaTrace\Laravel\Http\HttpClient;
use AbrovaTrace\Laravel\Tests\TestCase;
use AbrovaTrace\Laravel\Tracing\Tracer;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

class TracingTest extends TestCase
{
    private array $sent = [];
    private float $rate = 1.0;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('abrovatrace.traces_sample_rate', $this->rate);
        $app['config']->set('database.default', 'testing');
        $app['config']->set('cache.default', 'array');
    }

    protected function defineRoutes($router): void
    {
        Route::middleware('api')->get('/api/orders/{tenant}', function (string $tenant) {
            $orders = DB::select('select * from orders where tenant = ?', [$tenant]);
            foreach ($orders as $order) {
                DB::select('select * from customers where id = ?', [$order->customer_id]);
            }
            Cache::get('settings:' . $tenant);
            Cache::put('settings:' . $tenant, 'x', 60);
            Cache::get('settings:' . $tenant);
            Http::get('https://payments.example.test/v1/status?token=secret');
            return response()->json(['orders' => count($orders)]);
        });
        Route::middleware('api')->get('/api/fail', fn () => throw new \RuntimeException('boom'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement('create table customers (id integer primary key, name text)');
        DB::statement('create table orders (id integer primary key, tenant text, customer_id integer)');
        for ($i = 1; $i <= 8; $i++) {
            DB::insert('insert into customers (id, name) values (?, ?)', [$i, "c$i"]);
            DB::insert('insert into orders (tenant, customer_id) values (?, ?)', ['acme', $i]);
        }
        Http::fake(['*' => Http::response(['ok' => true], 200)]);

        $trace = $this->app->make(AbrovaTrace::class);
        $mock = new MockHandler(array_fill(0, 50, new Response(201, [], '{"status":"created"}')));
        $http = new HttpClient($trace->getConfig(), function ($request, $options) use ($mock) {
            $this->sent[] = $request;
            return $mock($request, $options);
        });
        $prop = new \ReflectionProperty($trace, 'http');
        $prop->setValue($trace, $http);
    }

    /** @return array<int, array> bodies sent to a path */
    private function sentTo(string $path): array
    {
        $out = [];
        foreach ($this->sent as $r) {
            if ($r->getUri()->getPath() === $path) {
                $out[] = json_decode((string) $r->getBody(), true);
            }
        }
        return $out;
    }

    private function transaction(): array
    {
        $bodies = $this->sentTo('/api/performance/transactions');
        $this->assertCount(1, $bodies, 'one transaction batch sent');
        return $bodies[0]['transactions'][0];
    }

    public function test_a_request_is_sent_as_one_transaction_in_sentry_shape(): void
    {
        $this->get('/api/orders/acme')->assertOk();
        $tx = $this->transaction();

        $this->assertSame('transaction', $tx['type']);
        $this->assertSame('GET /api/orders/{tenant}', $tx['transaction']);
        $this->assertSame('route', $tx['transaction_info']['source']);
        $this->assertSame('http.server', $tx['contexts']['trace']['op']);
        $this->assertSame('ok', $tx['contexts']['trace']['status']);
        $this->assertSame(200, $tx['contexts']['trace']['data']['http.response.status_code']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $tx['contexts']['trace']['trace_id']);
        $this->assertSame('abrova-trace-laravel', $tx['sdk']['name']);
        $this->assertLessThanOrEqual($tx['timestamp'], $tx['start_timestamp']);
        // No per-request span on the old route as well.
        $this->assertSame([], $this->sentTo('/api/performance/spans/batch'));

        if ($file = getenv('ABROVA_TX_DUMP')) {
            file_put_contents($file, json_encode(['transactions' => [$tx]], JSON_PRETTY_PRINT));
        }
    }

    public function test_queries_cache_and_outbound_http_are_spans_of_the_controller(): void
    {
        $this->get('/api/orders/acme')->assertOk();
        $tx = $this->transaction();
        $byOp = [];
        foreach ($tx['spans'] as $s) {
            $byOp[$s['op']][] = $s;
        }
        $route = $byOp['http.route'][0];
        $this->assertStringContainsString('Closure', $route['description']);

        $this->assertCount(9, $byOp['db.sql.query']);
        foreach ($byOp['db.sql.query'] as $q) {
            $this->assertSame($route['span_id'], $q['parent_span_id']);
            $this->assertStringNotContainsString('acme', $q['description'], 'values are never sent');
            $this->assertSame('sqlite', $q['data']['db.system']);
        }
        // The second run of the same query carries where it came from.
        $repeated = array_values(array_filter($byOp['db.sql.query'], fn ($q) => isset($q['data']['code.filepath'])));
        $this->assertNotEmpty($repeated);
        $this->assertStringContainsString('TracingTest.php', $repeated[0]['data']['code.filepath']);

        // Only this route's own keys: Laravel 10's api group also reads the cache for its rate limiter.
        $own = array_values(array_filter($byOp['cache.get'], fn ($s) => str_starts_with($s['description'], 'settings:')));
        $hits = array_map(fn ($s) => $s['data']['cache.hit'], $own);
        $this->assertSame([false, true], $hits);
        $this->assertSame('settings:acme', $byOp['cache.put'][0]['description']);

        $http = $byOp['http.client'][0];
        $this->assertSame('GET https://payments.example.test/v1/status', $http['description'], 'no query string');
        $this->assertSame(200, $http['data']['http.response.status_code']);
    }

    public function test_outbound_requests_carry_traceparent_and_an_incoming_one_is_continued(): void
    {
        $incoming = '00-' . str_repeat('a', 32) . '-' . str_repeat('b', 16) . '-01';
        $this->get('/api/orders/acme', ['traceparent' => $incoming])->assertOk();
        $tx = $this->transaction();
        $this->assertSame(str_repeat('a', 32), $tx['contexts']['trace']['trace_id']);
        $this->assertSame(str_repeat('b', 16), $tx['contexts']['trace']['parent_span_id']);

        $sent = Http::recorded()[0][0];
        $this->assertMatchesRegularExpression('/^00-a{32}-[0-9a-f]{16}-01$/', $sent->header('traceparent')[0]);
    }

    public function test_an_incoming_not_sampled_trace_sends_nothing(): void
    {
        $this->get('/api/orders/acme', ['traceparent' => '00-' . str_repeat('a', 32) . '-' . str_repeat('b', 16) . '-00'])->assertOk();
        $this->assertSame([], $this->sentTo('/api/performance/transactions'));
    }

    public function test_a_failing_request_is_an_internal_error(): void
    {
        $this->get('/api/fail')->assertStatus(500);
        $tx = $this->transaction();
        $this->assertSame('internal_error', $tx['contexts']['trace']['status']);
        $route = array_values(array_filter($tx['spans'], fn ($s) => $s['op'] === 'http.route'))[0];
        $this->assertSame('internal_error', $route['status']);
    }

    public function test_helpers(): void
    {
        $this->assertSame('not_found', Tracer::statusFor(404));
        $this->assertSame('resource_exhausted', Tracer::statusFor(429));
        $this->assertSame([], Tracer::parseTraceparent('garbage'));
        $this->assertSame([], Tracer::parseTraceparent('00-' . str_repeat('0', 32) . '-' . str_repeat('b', 16) . '-01'));
        $this->assertFalse(Tracer::sample(0));
        $this->assertTrue(Tracer::sample(1));
    }
}
