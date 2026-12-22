<?php

namespace AbrovaTrace\Laravel\Models;

use AbrovaTrace\Laravel\Config\AbrovaTraceConfig;

class AbrovaTraceError
{
    public string $message;
    public string $stackTrace;
    public string $platform = 'laravel';
    public string $environment;
    public string $release;
    public string $timestamp;
    public array $extra;
    public string $userAgent;
    public string $url;

    /**
     * Identifies this one event: every attempt to send it carries the same
     * id, so the server counts it once.
     */
    public ?string $eventId = null;

    /**
     * The level the app gave this report: null (the default, no level is
     * sent), 'error' or 'warning'.
     */
    public ?string $level = null;

    /**
     * What this report is: 'crash', 'freeze', 'error' or 'warning'. Null works
     * it out from the report itself when it is sent ('warning' for a warning,
     * 'error' otherwise).
     */
    public ?string $kind = null;

    /** The kinds a report can have. */
    public const KINDS = ['crash', 'freeze', 'error', 'warning'];

    /**
     * Maps a level the app passes onto the ones an error report keeps: 'warn'
     * and 'warning' become 'warning', 'error' stays 'error'. Anything else is
     * null: no level, as before.
     */
    public static function normalizeLevel(mixed $level): ?string
    {
        if (! is_string($level)) {
            return null;
        }

        return match (strtolower(trim($level))) {
            'warning', 'warn' => 'warning',
            'error' => 'error',
            default => null,
        };
    }

    public static function fromThrowable(\Throwable $e, array $opts = []): self
    {
        $instance = new self();
        $instance->message = mb_substr($e->getMessage() ?: get_class($e), 0, 1000);
        $instance->stackTrace = $e->getTraceAsString();
        $instance->environment = $opts['environment'] ?? 'production';
        $instance->release = $opts['release'] ?? '';
        $instance->timestamp = self::now();
        $instance->extra = $opts['extra'] ?? [];
        $instance->userAgent = self::buildUserAgent();
        $instance->url = $opts['url'] ?? self::resolveUrl();

        return $instance;
    }

    public static function fromMessage(string $msg, array $opts = []): self
    {
        $instance = new self();
        $instance->message = mb_substr($msg, 0, 1000);
        $instance->stackTrace = (new \Exception())->getTraceAsString();
        $instance->environment = $opts['environment'] ?? 'production';
        $instance->release = $opts['release'] ?? '';
        $instance->timestamp = self::now();
        $instance->extra = $opts['extra'] ?? [];
        $instance->userAgent = self::buildUserAgent();
        $instance->url = $opts['url'] ?? self::resolveUrl();

        return $instance;
    }

    public function addLaravelContext(): self
    {
        $ctx = [
            'php_version' => PHP_VERSION,
            'platform' => PHP_OS,
            'server_software' => $_SERVER['SERVER_SOFTWARE'] ?? 'cli',
            'memory_peak' => memory_get_peak_usage(true),
            'sapi' => PHP_SAPI,
        ];

        try {
            $ctx['laravel_version'] = app()->version();
        } catch (\Throwable) {
        }

        $this->extra['laravel_context'] = $ctx;
        return $this;
    }

    public function setRequestContext(\Illuminate\Http\Request $request): self
    {
        $this->extra['request'] = [
            'method' => $request->method(),
            'url' => $request->fullUrl(),
            'ip' => $request->ip(),
            'query' => $request->query(),
            'headers' => $this->filterHeaders($request->headers->all()),
            'user_agent' => $request->userAgent(),
        ];
        $this->url = $request->fullUrl();
        // user_agent stays the SDK's ("AbrovaTrace-SDK/x (laravel; …)"): Abrova
        // reads the SDK version from it. The client's is in extra.request.

        return $this;
    }

    public function setExtra(string $key, mixed $value): self
    {
        $this->extra[$key] = $value;
        return $this;
    }

    public function setExtras(array $extras): self
    {
        $this->extra = array_merge($this->extra, $extras);
        return $this;
    }

    public function toArray(): array
    {
        $this->eventId ??= self::newEventId();

        $data = $this->extra;
        $crumbs = $data['breadcrumbs'] ?? null;
        unset($data['breadcrumbs']);

        return array_filter([
            'message' => $this->message,
            'stack_trace' => $this->stackTrace,
            'platform' => $this->platform,
            'level' => $this->level,
            'kind' => $this->resolveKind($data),
            'environment' => $this->environment,
            'release_version' => $this->release !== '' ? $this->release : null,
            'timestamp' => $this->timestamp,
            'breadcrumbs' => $crumbs,
            'extra' => ! empty($data) ? $data : null,
            'user_agent' => $this->userAgent,
            'url' => $this->url,
            'event_id' => $this->eventId,
        ], fn ($val) => $val !== null);
    }

    /**
     * The kind sent with the report. One the app set wins; otherwise it is read
     * from the marks the report carries, the same way Abrova Trace reads a
     * report that has no kind.
     */
    private function resolveKind(array $extra): string
    {
        if ($this->kind !== null && in_array($this->kind, self::KINDS, true)) {
            return $this->kind;
        }

        $type = is_string($extra['error_type'] ?? null) ? $extra['error_type'] : '';
        if ($type === 'anr' || ($extra['exit_reason'] ?? null) === 'anr' || ($extra['crashType'] ?? null) === 'unresponsive') {
            return 'freeze';
        }
        if (in_array($type, ['uncaught_exception', 'uncaughtException', 'async_zone_error', 'isolate_error', 'isolate_error_unexpected_format', 'native_crash'], true)
            || ($extra['crashType'] ?? null) === 'abnormal_termination'
            || ($extra['errorBoundary'] ?? null) === true) {
            return 'crash';
        }

        $level = is_string($this->level) && $this->level !== ''
            ? $this->level
            : (is_string($extra['level'] ?? null) ? $extra['level'] : '');

        return ($level === 'warning' || $level === 'warn') ? 'warning' : 'error';
    }

    /** A random UUID (version 4). */
    private static function newEventId(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private static function now(): string
    {
        try {
            return now()->toISOString();
        } catch (\Throwable) {
            return (new \DateTimeImmutable())->format('c');
        }
    }

    private static function resolveUrl(): string
    {
        try {
            $req = request();
            return $req ? $req->fullUrl() : '';
        } catch (\Throwable) {
            return '';
        }
    }

    private static function buildUserAgent(): string
    {
        return sprintf(
            'AbrovaTrace-SDK/%s (laravel; %s; PHP %s)',
            AbrovaTraceConfig::SDK_VERSION,
            PHP_OS,
            PHP_VERSION
        );
    }

    private function filterHeaders(array $headers): array
    {
        $blocked = ['authorization', 'cookie', 'x-api-key', 'x-server-secret'];
        $out = [];

        foreach ($headers as $name => $vals) {
            $out[$name] = in_array(strtolower($name), $blocked, true)
                ? ['[REDACTED]']
                : $vals;
        }

        return $out;
    }
}
