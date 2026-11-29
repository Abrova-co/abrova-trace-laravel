<?php

namespace AbrovaTrace\Laravel\Tests\Unit;

use AbrovaTrace\Laravel\AbrovaTrace;
use AbrovaTrace\Laravel\Models\AbrovaTraceError;
use AbrovaTrace\Laravel\Tests\TestCase;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/** One process that serves many requests (Octane) or runs many jobs (queue:work): nothing of one reaches the next. */
class LongRunningWorkerTest extends TestCase
{
    /** @var list<AbrovaTraceError> */
    public static array $events = [];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        self::$events = [];
        $app['config']->set('abrovatrace.traces_sample_rate', 0);
        $app['config']->set('abrovatrace.before_send', function ($event) {
            self::$events[] = $event;
            return null;
        });
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite', ['driver' => 'sqlite', 'database' => ':memory:']);
        $app['config']->set('queue.default', 'database');
        $app['config']->set('cache.default', 'array');
    }

    protected function defineRoutes($router): void
    {
        $fail = fn (string $n) => throw new \RuntimeException("boom $n");
        Route::middleware('api')->get('/a/{n}', $fail);
        Route::middleware('api')->get('/ok/{n}', fn () => 'ok');
        Route::middleware('api')->get('/set/{n}', function (string $n) use ($fail) {
            app(AbrovaTrace::class)->setUser(['id' => "set-$n"]);
            $fail($n);
        });
        Route::middleware('api')->get('/dispatch', function () {
            app(AbrovaTrace::class)->setUser(['id' => 'web-user']);
            LongRunningJob::dispatchSync('sync-job', null);
            throw new \RuntimeException('after sync job');
        });
    }

    private function user(int $id): User
    {
        return (new User())->forceFill(['id' => $id, 'email' => "u$id@x.test", 'name' => "U$id"]);
    }

    /** @return array{0: mixed, 1: string, 2: list<string>} user id, path and breadcrumb texts of event $i */
    private function event(int $i): array
    {
        $body = self::$events[$i]->toArray();
        return [
            $body['extra']['user_context']['id'] ?? null,
            $body['extra']['request_context']['path'] ?? '',
            array_map(fn ($b) => $b['message'], $body['breadcrumbs'] ?? []),
        ];
    }

    public function test_a_guest_request_does_not_carry_the_user_of_the_one_before(): void
    {
        $this->actingAs($this->user(7))->get('/a/one')->assertStatus(500);
        $this->app['auth']->forgetGuards();
        $this->get('/a/two')->assertStatus(500);

        [$user, $path] = $this->event(0);
        $this->assertSame([7, '/a/one'], [$user, $path]);
        [$user, $path, $crumbs] = $this->event(1);
        $this->assertNull($user);
        $this->assertSame('/a/two', $path);
        $this->assertSame([], array_values(array_filter($crumbs, fn ($c) => str_contains($c, 'a/one'))));
    }

    public function test_a_user_set_by_hand_ends_with_its_request(): void
    {
        $this->get('/set/x')->assertStatus(500);
        $this->get('/a/y')->assertStatus(500);
        $this->assertSame('set-x', $this->event(0)[0]);
        $this->assertNull($this->event(1)[0]);
    }

    public function test_a_successful_request_leaves_nothing_behind(): void
    {
        $this->actingAs($this->user(9))->get('/ok/1')->assertOk();
        $this->app['auth']->forgetGuards();
        app(AbrovaTrace::class)->captureException(new \RuntimeException('outside'));
        [$user, $path, $crumbs] = $this->event(0);
        $this->assertNull($user);
        $this->assertSame('', $path);
        $this->assertSame([], $crumbs);
    }

    public function test_a_job_does_not_carry_the_user_of_the_job_before(): void
    {
        Schema::create('jobs', function ($t) {
            $t->bigIncrements('id');
            $t->string('queue');
            $t->longText('payload');
            $t->unsignedTinyInteger('attempts');
            $t->unsignedInteger('reserved_at')->nullable();
            $t->unsignedInteger('available_at');
            $t->unsignedInteger('created_at');
        });
        $this->app['config']->set('queue.failed.driver', 'null');
        LongRunningJob::dispatch('job one', 'job-user');
        LongRunningJob::dispatch('job two', null);
        $this->artisan('queue:work', ['--once' => true, '--tries' => 1])->run();
        $this->artisan('queue:work', ['--once' => true, '--tries' => 1])->run();

        $this->assertCount(2, self::$events);
        $this->assertSame('job-user', $this->event(0)[0]);
        $this->assertNull($this->event(1)[0]);
        $this->assertNotContains('job one', $this->event(1)[2]);
    }

    public function test_a_job_run_inside_a_request_keeps_the_request_context(): void
    {
        $this->get('/dispatch')->assertStatus(500);
        $last = $this->event(count(self::$events) - 1);
        $this->assertSame(['web-user', '/dispatch'], [$last[0], $last[1]]);
    }
}

class LongRunningJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public function __construct(public string $name, public ?string $user)
    {
    }

    public function handle(AbrovaTrace $trace): void
    {
        $trace->addBreadcrumb(['message' => $this->name]);
        if ($this->user !== null) {
            $trace->setUser(['id' => $this->user]);
        }
        if ($this->name !== 'sync-job') {
            throw new \RuntimeException($this->name);
        }
    }
}
