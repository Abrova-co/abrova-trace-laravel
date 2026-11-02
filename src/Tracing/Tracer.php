<?php

namespace AbrovaTrace\Laravel\Tracing;

/**
 * API tracing, the Sentry way: one transaction per sampled request, with the
 * spans that ran inside it (queries, Redis, cache, outbound HTTP).
 *
 * One Tracer per request (bound `scoped`, so Octane gets a fresh one each time).
 * Sampling is decided once, at the start: an incoming `traceparent` that says
 * "sampled" or "not sampled" wins, otherwise `traces_sample_rate`. A request
 * that is not sampled records nothing and sends nothing.
 */
class Tracer
{
    public const MAX_SPANS = 1000;

    private ?string $traceId = null;
    private ?string $rootSpanId = null;
    private ?string $parentOfRoot = null;
    private ?string $currentParent = null;
    private ?float $start = null;
    private bool $sampled = false;
    private string $name = '';
    private string $source = 'route';
    private array $data = [];
    /** @var Span[] */
    private array $spans = [];
    private int $dropped = 0;
    /** @var array<string,int> how often each SQL ran, for the origin of repeated queries */
    private array $seenSql = [];
    /** @var array<string,float> cache keys being read or written, with their start time */
    private array $pendingCache = [];
    /** @var array<string,array{float,string}> outbound requests in flight */
    private array $pendingHttp = [];

    public function __construct(private array $config = [])
    {
    }

    /** Starts the transaction of a request. Returns whether it is sampled. */
    public function start(?string $traceparent, ?float $startedAt = null): bool
    {
        $incoming = self::parseTraceparent($traceparent);
        $this->traceId = $incoming['trace_id'] ?? self::newId(32);
        $this->parentOfRoot = $incoming['span_id'] ?? null;
        $this->rootSpanId = self::newId(16);
        $this->currentParent = $this->rootSpanId;
        $this->start = $startedAt ?? microtime(true);
        $this->spans = [];
        $this->dropped = 0;
        $this->seenSql = [];
        $this->sampled = $incoming['sampled'] ?? self::sample((float) ($this->config['traces_sample_rate'] ?? 0));
        return $this->sampled;
    }

    public function isActive(): bool
    {
        return $this->sampled && $this->start !== null;
    }

    public function name(string $name, string $source = 'route'): void
    {
        $this->name = $name;
        $this->source = $source;
    }

    public function setData(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
    }

    /** Spans opened while this one runs belong to it. */
    public function startChild(string $op, ?string $description, ?float $at = null): ?Span
    {
        if (! $this->isActive()) {
            return null;
        }
        $span = new Span(self::newId(16), $this->rootSpanId, $op, $description, $at ?? microtime(true));
        if (! $this->keep($span)) {
            return null;
        }
        $this->currentParent = $span->spanId;
        return $span;
    }

    public function finishChild(?Span $span, ?float $at = null): void
    {
        if ($span === null) {
            return;
        }
        $span->finish($at);
        $this->currentParent = $span->parentSpanId ?? $this->rootSpanId;
    }

    /** A span whose time is already known (Laravel reports queries when they have finished). */
    public function addFinished(string $op, ?string $description, float $start, float $end, array $data = [], string $status = 'ok'): void
    {
        if (! $this->isActive()) {
            return;
        }
        $this->keep(new Span(self::newId(16), $this->currentParent, $op, $description, $start, $end, $status, $data));
    }

    public function query(string $sql, float $ms, array $data): void
    {
        if (! $this->isActive()) {
            return;
        }
        $end = microtime(true);
        $count = ($this->seenSql[$sql] ?? 0) + 1;
        $this->seenSql[$sql] = $count;
        $threshold = (float) ($this->config['tracing']['sql_origin_threshold_ms'] ?? 100);
        if (($this->config['tracing']['sql_origin'] ?? true) && ($ms >= $threshold || $count === 2)) {
            $data += self::origin();
        }
        $this->addFinished('db.sql.query', $sql, $end - $ms / 1000, $end, $data);
    }

    public function cacheStart(string $kind, string $key): void
    {
        $this->pendingCache[$kind . "\0" . $key] = microtime(true);
    }

    public function cacheEnd(string $kind, string $op, string $key, array $data): void
    {
        $end = microtime(true);
        $start = $this->pendingCache[$kind . "\0" . $key] ?? $end;
        unset($this->pendingCache[$kind . "\0" . $key]);
        $this->addFinished($op, $key, $start, $end, $data + ['cache.key' => $key]);
    }

    public function httpStart(string $id, string $description): void
    {
        $this->pendingHttp[$id] = [microtime(true), $description];
    }

    public function httpEnd(string $id, array $data, string $status = 'ok'): void
    {
        if (! isset($this->pendingHttp[$id])) {
            return;
        }
        [$start, $description] = $this->pendingHttp[$id];
        unset($this->pendingHttp[$id]);
        $this->addFinished('http.client', $description, $start, microtime(true), $data, $status);
    }

    /** The `traceparent` header for an outbound request, so the next service continues this trace. */
    public function traceparent(): ?string
    {
        if ($this->traceId === null) {
            return null;
        }
        return sprintf('00-%s-%s-%s', $this->traceId, $this->currentParent ?? $this->rootSpanId, $this->sampled ? '01' : '00');
    }

    /** The finished transaction in Sentry's shape, or null when nothing should be sent. */
    public function finish(int $statusCode, array $context = []): ?array
    {
        if (! $this->isActive() || $this->name === '') {
            return null;
        }
        $end = microtime(true);
        $payload = [
            'event_id' => self::newId(32),
            'type' => 'transaction',
            'transaction' => $this->name,
            'transaction_info' => ['source' => $this->source],
            'start_timestamp' => $this->start,
            'timestamp' => $end,
            'contexts' => [
                'trace' => array_filter([
                    'trace_id' => $this->traceId,
                    'span_id' => $this->rootSpanId,
                    'parent_span_id' => $this->parentOfRoot,
                    'op' => 'http.server',
                    'status' => self::statusFor($statusCode),
                    'data' => $this->data + ['http.response.status_code' => $statusCode],
                ], fn ($v) => $v !== null),
            ],
            'spans' => array_map(fn (Span $s) => $s->toArray(), $this->spans),
        ] + $context;
        $this->start = null;
        return $payload;
    }

    public function droppedSpans(): int
    {
        return $this->dropped;
    }

    private function keep(Span $span): bool
    {
        if (count($this->spans) >= self::MAX_SPANS) {
            $this->dropped++;
            return false;
        }
        $this->spans[] = $span;
        return true;
    }

    /** Sentry's span status for an HTTP status code. */
    public static function statusFor(int $code): string
    {
        return match (true) {
            $code < 400 => 'ok',
            $code === 401 => 'unauthenticated',
            $code === 403 => 'permission_denied',
            $code === 404 => 'not_found',
            $code === 409 => 'already_exists',
            $code === 429 => 'resource_exhausted',
            $code === 499 => 'cancelled',
            $code < 500 => 'invalid_argument',
            $code === 501 => 'unimplemented',
            $code === 503 => 'unavailable',
            $code === 504 => 'deadline_exceeded',
            default => 'internal_error',
        };
    }

    /** W3C trace context: 00-<trace id>-<parent span id>-<flags>. */
    public static function parseTraceparent(?string $header): array
    {
        if (! is_string($header) || ! preg_match('/^00-([0-9a-f]{32})-([0-9a-f]{16})-([0-9a-f]{2})$/', strtolower(trim($header)), $m)) {
            return [];
        }
        if ($m[1] === str_repeat('0', 32) || $m[2] === str_repeat('0', 16)) {
            return [];
        }
        return ['trace_id' => $m[1], 'span_id' => $m[2], 'sampled' => (hexdec($m[3]) & 1) === 1];
    }

    public static function sample(float $rate): bool
    {
        if ($rate <= 0) {
            return false;
        }
        return $rate >= 1 || mt_rand() / mt_getrandmax() < $rate;
    }

    public static function newId(int $hexChars): string
    {
        return bin2hex(random_bytes(intdiv($hexChars, 2)));
    }

    /** Where in the app's own code a query came from: the first frame outside vendor/ and this SDK. */
    public static function origin(): array
    {
        $base = function_exists('base_path') ? rtrim(base_path(), '/') . '/' : '';
        // This SDK's own folder, wherever it is installed (vendor/, a path repository, a symlink).
        $own = dirname(__DIR__) . DIRECTORY_SEPARATOR;
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 40) as $frame) {
            $file = $frame['file'] ?? '';
            if ($file === '' || str_contains($file, '/vendor/') || str_starts_with($file, $own)) {
                continue;
            }
            $out = [
                'code.filepath' => $base !== '' && str_starts_with($file, $base) ? substr($file, strlen($base)) : basename($file),
                'code.lineno' => $frame['line'] ?? null,
            ];
            if (! empty($frame['function'])) {
                $out['code.function'] = (! empty($frame['class']) ? $frame['class'] . '::' : '') . $frame['function'];
            }
            return array_filter($out, fn ($v) => $v !== null);
        }
        return [];
    }
}
