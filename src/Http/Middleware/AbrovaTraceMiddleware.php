<?php

namespace AbrovaTrace\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use AbrovaTrace\Laravel\Models\Breadcrumb;
use AbrovaTrace\Laravel\Performance\PerformanceSpan;
use AbrovaTrace\Laravel\AbrovaTrace;
use AbrovaTrace\Laravel\Tracing\Tracer;
use Symfony\Component\HttpFoundation\Response;

class AbrovaTraceMiddleware
{
    private AbrovaTrace $sdk;

    public function __construct(AbrovaTrace $sdk)
    {
        $this->sdk = $sdk;
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->sdk->isEnabled() || $this->skipPath($request->path())) {
            return $next($request);
        }

        $t0 = microtime(true);

        $this->sdk->holdSends();
        $this->sdk->setRequestContext(self::describeRequest($request));
        $routeSpan = $this->startTransaction($request, $t0);

        $this->sdk->addBreadcrumb(
            Breadcrumb::http($request->method(), $request->path())
        );

        if (config('abrovatrace.middleware.track_user', true)) {
            try {
                $user = $request->user();
                if ($user) {
                    $this->sdk->setUser([
                        'id' => $user->getKey(),
                        'email' => $user->email ?? null,
                        'name' => $user->name ?? null,
                    ]);
                }
            } catch (\Throwable) {
            }
        }

        try {
            $response = $next($request);
        } catch (\Throwable $e) {
            if ($routeSpan) {
                $routeSpan->status = 'internal_error';
                app(Tracer::class)->finishChild($routeSpan);
            }
            $ms = (microtime(true) - $t0) * 1000;
            $this->sdk->addBreadcrumb(
                Breadcrumb::http($request->method(), $request->path(), 500, $ms)
            );
            $this->sdk->captureException($e, [
                'extra' => [
                    'request' => [
                        'method' => $request->method(),
                        'url' => $request->fullUrl(),
                        'ip' => $request->ip(),
                    ],
                ],
            ]);
            throw $e;
        }

        $ms = (microtime(true) - $t0) * 1000;
        if ($routeSpan) {
            // Laravel turns an exception into a 500 response before it reaches here.
            $routeSpan->status = Tracer::statusFor($response->getStatusCode());
            app(Tracer::class)->finishChild($routeSpan);
        }

        $this->sdk->addBreadcrumb(
            Breadcrumb::http(
                $request->method(),
                $request->path(),
                $response->getStatusCode(),
                $ms
            )
        );

        // With tracing on, the transaction replaces this one-span-per-request timing.
        if (! self::tracingOn() && config('abrovatrace.performance.enabled', true)) {
            $this->sdk->reportPerformanceSpan(
                PerformanceSpan::fromHttpRequest([
                    'method' => $request->method(),
                    'url' => $request->fullUrl(),
                    'statusCode' => $response->getStatusCode(),
                    'durationMs' => $ms,
                    'startTime' => now()->subMilliseconds((int) $ms),
                ])
            );
        }

        return $response;
    }

    /**
     * After the response is sent: the user never waits for the transaction to be delivered, and nothing of this
     * request stays for the next one the same process serves.
     */
    public function terminate(Request $request, Response $response): void
    {
        try {
            $payload = self::tracingOn() ? app(Tracer::class)->finish($response->getStatusCode()) : null;
            if ($payload !== null) {
                $this->sdk->sendTransaction($payload);
            }
        } catch (\Throwable) {
        } finally {
            $this->sdk->flush();
            $this->sdk->resetContext();
        }
    }

    private static function tracingOn(): bool
    {
        return (float) config('abrovatrace.traces_sample_rate', 0) > 0;
    }

    /**
     * Starts the request's transaction when this request is sampled, and returns
     * the span of the app's own code (route middleware and controller).
     * The transaction starts when PHP received the request, so the time before
     * this middleware (booting, global middleware) shows as its own span.
     */
    private function startTransaction(Request $request, float $now): ?\AbrovaTrace\Laravel\Tracing\Span
    {
        if (! self::tracingOn()) {
            return null;
        }
        try {
            $tracer = app(Tracer::class);
            $received = (float) $request->server('REQUEST_TIME_FLOAT', 0);
            $start = $received > 0 && $now - $received < 60 ? $received : $now;
            if (! $tracer->start($request->header('traceparent'), $start)) {
                return null;
            }
            $route = $request->route();
            $uri = $route instanceof \Illuminate\Routing\Route ? '/' . ltrim($route->uri(), '/') : '/' . ltrim($request->path(), '/');
            $tracer->name($request->method() . ' ' . $uri, $route instanceof \Illuminate\Routing\Route ? 'route' : 'url');
            $tracer->setData('http.request.method', $request->method());
            if ($now - $start > 0.0005) {
                $tracer->addFinished('middleware.handle', 'Boot and global middleware', $start, $now);
            }
            $action = $route instanceof \Illuminate\Routing\Route ? $route->getActionName() : null;
            return $tracer->startChild('http.route', $action, $now);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The request_context attached to errors and messages raised during this
     * request. `path` starts with "/", `route` is the matched route's URI
     * template ("/users/{user}") and `route_name` its name, when there is one.
     * `user_agent` is the client's; the event's own user_agent stays the SDK's.
     * No bodies, no query values, no headers.
     */
    public static function describeRequest(Request $request): array
    {
        $ctx = [
            'method' => $request->method(),
            'url' => $request->fullUrl(),
            'path' => '/' . ltrim($request->path(), '/'),
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ];

        try {
            $route = $request->route();
            if ($route instanceof \Illuminate\Routing\Route) {
                $ctx['route'] = '/' . ltrim($route->uri(), '/');
                $name = $route->getName();
                // Laravel names unnamed routes "generated::…" when routes are cached.
                if (is_string($name) && $name !== '' && ! str_starts_with($name, 'generated::')) {
                    $ctx['route_name'] = $name;
                }
            }
        } catch (\Throwable) {
        }

        return $ctx;
    }

    private function skipPath(string $path): bool
    {
        $patterns = config('abrovatrace.middleware.ignored_paths', []);
        foreach ($patterns as $pat) {
            if (fnmatch($pat, $path)) {
                return true;
            }
        }
        return false;
    }
}
