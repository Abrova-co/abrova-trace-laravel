<?php

namespace AbrovaTrace\Laravel\Tests\Unit;

use AbrovaTrace\Laravel\AbrovaTrace;
use AbrovaTrace\Laravel\Tests\TestCase;
use Illuminate\Support\Facades\Route;

/** A wrong key in the settings turns tracking off; the app keeps answering. */
class WrongKeyTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('abrovatrace.api_key', 'ab_srv_not_a_public_key');
        $app['config']->set('abrovatrace.traces_sample_rate', 1.0);
    }

    protected function defineRoutes($router): void
    {
        Route::middleware('api')->get('/api/ping', fn () => 'pong');
    }

    public function test_the_app_keeps_working_and_tracking_is_off(): void
    {
        $this->get('/api/ping')->assertOk()->assertSee('pong');
        $this->assertFalse($this->app->make(AbrovaTrace::class)->isEnabled());
    }
}
