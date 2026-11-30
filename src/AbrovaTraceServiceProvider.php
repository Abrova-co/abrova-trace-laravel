<?php

namespace AbrovaTrace\Laravel;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use AbrovaTrace\Laravel\Config\AbrovaTraceConfig;
use AbrovaTrace\Laravel\Http\Middleware\AbrovaTraceMiddleware;
use AbrovaTrace\Laravel\Listeners\QueryListener;
use AbrovaTrace\Laravel\Tracing\Tracer;
use AbrovaTrace\Laravel\Tracing\TracingListeners;

class AbrovaTraceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/abrovatrace.php', 'abrovatrace');

        $this->app->singleton(AbrovaTrace::class, function ($app) {
            $settings = (array) $app['config']->get('abrovatrace', []);
            try {
                return new AbrovaTrace(new AbrovaTraceConfig($settings));
            } catch (\InvalidArgumentException $e) {
                // A wrong key must never break the app it watches: tracking turns itself off and says why.
                error_log('[AbrovaTrace] Turned off: ' . $e->getMessage());
                return new AbrovaTrace(new AbrovaTraceConfig(['enabled' => false] + $settings));
            }
        });

        $this->app->alias(AbrovaTrace::class, 'abrovatrace');

        // One per request: Octane gets a fresh tracer every time.
        $this->app->scoped(Tracer::class, fn ($app) => new Tracer($app['config']->get('abrovatrace', [])));
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/../config/abrovatrace.php' => config_path('abrovatrace.php'),
        ], 'abrovatrace-config');

        $cfg = $this->app['config'];

        if (! $cfg->get('abrovatrace.enabled', true)) {
            return;
        }

        $key = $cfg->get('abrovatrace.api_key', '');
        $secret = $cfg->get('abrovatrace.server_secret', '');
        if (empty($key) || empty($secret)) {
            return;
        }

        if ($cfg->get('abrovatrace.middleware.enabled', true)) {
            // Through the HTTP kernel when it can: the kernel copies its own groups onto the router and would
            // drop a middleware added only to the router.
            $kernel = $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
            foreach (['web', 'api'] as $group) {
                if (method_exists($kernel, 'appendMiddlewareToGroup')) {
                    try {
                        $kernel->appendMiddlewareToGroup($group, AbrovaTraceMiddleware::class);
                        continue;
                    } catch (\Throwable) {
                    }
                }
                $this->app['router']->pushMiddlewareToGroup($group, AbrovaTraceMiddleware::class);
            }
        }

        if ($cfg->get('abrovatrace.exception_handler.enabled', true)) {
            $this->setupExceptionHandler();
        }

        if ($cfg->get('abrovatrace.performance.track_db_queries', true)) {
            Event::listen(QueryExecuted::class, QueryListener::class);
        }

        // A worker starts each job clean. A job run inside a request (sync) keeps the request's context.
        Event::listen(JobProcessing::class, function (JobProcessing $event): void {
            if ($event->connectionName !== 'sync' && $this->app->resolved(AbrovaTrace::class)) {
                $trace = $this->app->make(AbrovaTrace::class);
                $trace->flush();
                $trace->resetContext();
            }
        });
        // Between two jobs the worker sends the logs and spans the last one left.
        Event::listen(Looping::class, function (): void {
            if ($this->app->resolved(AbrovaTrace::class)) {
                $this->app->make(AbrovaTrace::class)->flush();
            }
        });

        if ((float) $cfg->get('abrovatrace.traces_sample_rate', 0) > 0) {
            TracingListeners::register($this->app, (array) $cfg->get('abrovatrace.tracing', []));
            $this->propagateTraces((array) ($cfg->get('abrovatrace.trace_propagation_targets') ?? ['.*']));
        }

        register_shutdown_function(function () {
            try {
                if ($this->app->resolved(AbrovaTrace::class)) {
                    $this->app->make(AbrovaTrace::class)->flush();
                }
            } catch (\Throwable) {
            }
        });
    }

    /** Outbound requests made with Laravel's HTTP client carry `traceparent`, for the hosts allowed. */
    private function propagateTraces(array $targets): void
    {
        $factory = \Illuminate\Http\Client\Factory::class;
        if ($targets === [] || ! method_exists($factory, 'globalRequestMiddleware')) {
            return;
        }
        $this->app->make($factory)->globalRequestMiddleware(function ($request) use ($targets) {
            try {
                $tracer = $this->app->make(Tracer::class);
                $header = $tracer->isActive() ? $tracer->traceparent() : null;
                $url = (string) $request->getUri();
                foreach ($targets as $target) {
                    if ($header !== null && @preg_match('~' . str_replace('~', '\\~', $target) . '~', $url) === 1) {
                        return $request->withHeader('traceparent', $header);
                    }
                }
            } catch (\Throwable) {
            }
            return $request;
        });
    }

    private function setupExceptionHandler(): void
    {
        $this->app->resolving(
            \Illuminate\Contracts\Debug\ExceptionHandler::class,
            function ($handler) {
                if (! method_exists($handler, 'reportable')) {
                    return;
                }

                // Returns nothing on purpose: returning false would stop
                // Laravel from writing the exception to the application's log.
                $handler->reportable(function (\Throwable $e): void {
                    try {
                        if ($this->app->resolved(AbrovaTrace::class)) {
                            $this->app->make(AbrovaTrace::class)->captureException($e);
                        }
                    } catch (\Throwable) {
                    }
                });
            }
        );
    }
}
