<?php

namespace AbrovaTrace\Laravel\Http;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use AbrovaTrace\Laravel\Config\AbrovaTraceConfig;

class HttpClient
{
    private Client $guzzle;
    private AbrovaTraceConfig $config;
    private const RETRY_LIMIT = 3;
    /** While someone waits for this process (a web request): one quick second try, then no sends for a while. */
    private const WEB_RETRY_DELAY_MS = 200;
    private const REST_SECONDS = 30;
    private const MAX_HELD = 500;

    private bool $web;
    private bool $holding = false;
    private float $restUntil = 0.0;
    /** @var list<array{0: string, 1: array}> */
    private array $held = [];

    /**
     * @param callable|null $handler Guzzle handler to send requests with;
     *                               tests pass a MockHandler. Defaults to Guzzle's.
     */
    public function __construct(AbrovaTraceConfig $config, ?callable $handler = null)
    {
        $this->config = $config;
        $this->web = PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg';

        $stack = HandlerStack::create($handler);
        $stack->push(Middleware::retry(
            $this->buildRetryDecider(),
            $this->buildRetryDelay()
        ));

        $this->guzzle = new Client([
            'handler' => $stack,
            'base_uri' => $config->apiUrl,
            'timeout' => $config->timeout,
            'connect_timeout' => 3,
            'headers' => [
                'Content-Type' => 'application/json',
                'x-api-key' => $config->apiKey,
                'x-server-secret' => $config->serverSecret,
                'User-Agent' => $config->getUserAgent(),
            ],
        ]);
    }

    /** From here until release() nothing is sent: what would be is kept. For the time a user waits for a response. */
    public function hold(): void
    {
        $this->web = true;
        $this->holding = true;
    }

    /** Sends what was kept, and sends directly again. */
    public function release(): void
    {
        $this->holding = false;
        $held = $this->held;
        $this->held = [];
        foreach ($held as [$uri, $body]) {
            $this->doPost($uri, $body);
        }
    }

    public function sendError(array $payload): array
    {
        return $this->doPost('/api/errors', $payload);
    }

    /**
     * Messages from captureMessage(). They are not errors, so they go to the
     * messages endpoint and never become an issue.
     */
    public function sendMessage(array $payload): array
    {
        return $this->doPost('/api/messages', $payload);
    }

    public function sendLog(array $payload): bool
    {
        return $this->doPost('/api/logs/ingest', $payload)['success'];
    }

    public function sendLogBatch(array $payload): bool
    {
        return $this->doPost('/api/logs/ingest/batch', $payload)['success'];
    }

    public function sendPerformanceSpanBatch(array $spans): bool
    {
        return $this->doPost('/api/performance/spans/batch', ['spans' => $spans])['success'];
    }

    public function sendTransactions(array $transactions): bool
    {
        return $this->doPost('/api/performance/transactions', ['transactions' => $transactions])['success'];
    }

    private function doPost(string $uri, array $body): array
    {
        if ($this->holding && count($this->held) < self::MAX_HELD) {
            $this->held[] = [$uri, $body];

            return ['success' => true, 'statusCode' => 0];
        }
        if (microtime(true) < $this->restUntil) {
            return ['success' => false, 'error' => 'Abrova Trace did not answer a moment ago'];
        }

        try {
            $response = $this->guzzle->post($uri, ['json' => $body]);
            $code = $response->getStatusCode();
            $ok = ($code >= 200 && $code < 300) || $code === 409;

            return ['success' => $ok, 'statusCode' => $code];
        } catch (RequestException $e) {
            $this->restAfter($e);
            if ($this->config->debug) {
                error_log('[AbrovaTrace] HTTP error: ' . $e->getMessage());
            }
            return ['success' => false, 'error' => $e->getMessage()];
        } catch (\Throwable $e) {
            $this->restAfter($e);
            if ($this->config->debug) {
                error_log('[AbrovaTrace] Unexpected error: ' . $e->getMessage());
            }
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /** In a web process: after a failure of the server or the connection, no sends for a while. */
    private function restAfter(\Throwable $e): void
    {
        $status = $e instanceof RequestException && $e->getResponse() ? $e->getResponse()->getStatusCode() : 0;
        if ($this->web && ($status === 0 || $status >= 500)) {
            $this->restUntil = microtime(true) + self::REST_SECONDS;
        }
    }

    private function buildRetryDecider(): callable
    {
        return function (
            int $attempt,
            RequestInterface $req,
            ?ResponseInterface $res = null,
            ?\Throwable $err = null
        ): bool {
            if ($attempt >= ($this->web ? 1 : self::RETRY_LIMIT)) {
                return false;
            }
            if ($err instanceof ConnectException) {
                return ! $this->web;
            }
            if ($res && $res->getStatusCode() >= 500) {
                return true;
            }
            return false;
        };
    }

    private function buildRetryDelay(): callable
    {
        return fn (int $attempt): int => $this->web ? self::WEB_RETRY_DELAY_MS : 1000 * $attempt;
    }
}
