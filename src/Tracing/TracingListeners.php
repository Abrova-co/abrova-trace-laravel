<?php

namespace AbrovaTrace\Laravel\Tracing;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;

/**
 * Laravel's own events, turned into spans of the current transaction. Nothing
 * here changes what the app does; a listener that fails is skipped.
 */
class TracingListeners
{
    public static function register(Application $app, array $tracing): void
    {
        $tracer = fn (): Tracer => $app->make(Tracer::class);
        $safe = function (callable $fn) {
            return function (...$args) use ($fn) {
                try {
                    $fn(...$args);
                } catch (\Throwable) {
                }
            };
        };

        if ($tracing['sql_queries'] ?? true) {
            Event::listen(\Illuminate\Database\Events\QueryExecuted::class, $safe(function ($e) use ($tracer) {
                $t = $tracer();
                if (! $t->isActive()) {
                    return;
                }
                $data = ['db.system' => $e->connection->getDriverName()];
                $name = $e->connection->getDatabaseName();
                if (is_string($name) && $name !== '') {
                    $data['db.name'] = $name;
                }
                $t->query($e->sql, (float) $e->time, $data);
            }));
        }

        if (($tracing['redis_commands'] ?? false) && class_exists(\Illuminate\Redis\Events\CommandExecuted::class)) {
            try {
                if ($app->bound('redis')) {
                    $app['redis']->enableEvents();
                }
            } catch (\Throwable) {
            }
            Event::listen(\Illuminate\Redis\Events\CommandExecuted::class, $safe(function ($e) use ($tracer) {
                $t = $tracer();
                if (! $t->isActive()) {
                    return;
                }
                $key = is_string($e->parameters[0] ?? null) ? ' ' . mb_substr($e->parameters[0], 0, 100) : '';
                $end = microtime(true);
                $t->addFinished('db.redis', strtoupper($e->command) . $key, $end - $e->time / 1000, $end, [
                    'db.system' => 'redis',
                    'db.redis.connection' => $e->connectionName,
                ]);
            }));
        }

        if ($tracing['cache'] ?? true) {
            $start = fn (string $kind) => $safe(function ($e) use ($tracer, $kind) {
                $tracer()->isActive() && $tracer()->cacheStart($kind, (string) $e->key);
            });
            foreach ([
                'Illuminate\Cache\Events\RetrievingKey' => 'get',
                'Illuminate\Cache\Events\WritingKey' => 'put',
                'Illuminate\Cache\Events\ForgettingKey' => 'remove',
            ] as $class => $kind) {
                if (class_exists($class)) {
                    Event::listen($class, $start($kind));
                }
            }
            $end = fn (string $kind, string $op, array $data) => $safe(function ($e) use ($tracer, $kind, $op, $data) {
                $tracer()->isActive() && $tracer()->cacheEnd($kind, $op, (string) $e->key, $data);
            });
            Event::listen(\Illuminate\Cache\Events\CacheHit::class, $end('get', 'cache.get', ['cache.hit' => true]));
            Event::listen(\Illuminate\Cache\Events\CacheMissed::class, $end('get', 'cache.get', ['cache.hit' => false]));
            Event::listen(\Illuminate\Cache\Events\KeyWritten::class, $end('put', 'cache.put', []));
            Event::listen(\Illuminate\Cache\Events\KeyForgotten::class, $end('remove', 'cache.remove', []));
        }

        if (($tracing['http_client_requests'] ?? true) && class_exists(\Illuminate\Http\Client\Events\RequestSending::class)) {
            $id = fn ($request) => spl_object_id($request);
            Event::listen(\Illuminate\Http\Client\Events\RequestSending::class, $safe(function ($e) use ($tracer, $id) {
                $t = $tracer();
                if (! $t->isActive()) {
                    return;
                }
                $url = (string) $e->request->url();
                $t->httpStart((string) $id($e->request), $e->request->method() . ' ' . strtok($url, '?'));
            }));
            Event::listen(\Illuminate\Http\Client\Events\ResponseReceived::class, $safe(function ($e) use ($tracer, $id) {
                $code = $e->response->status();
                $tracer()->httpEnd((string) $id($e->request), [
                    'http.request.method' => $e->request->method(),
                    'http.response.status_code' => $code,
                    'server.address' => (string) parse_url((string) $e->request->url(), PHP_URL_HOST),
                ], Tracer::statusFor($code));
            }));
            Event::listen(\Illuminate\Http\Client\Events\ConnectionFailed::class, $safe(function ($e) use ($tracer, $id) {
                $tracer()->httpEnd((string) $id($e->request), [
                    'http.request.method' => $e->request->method(),
                    'server.address' => (string) parse_url((string) $e->request->url(), PHP_URL_HOST),
                ], 'internal_error');
            }));
        }
    }
}
