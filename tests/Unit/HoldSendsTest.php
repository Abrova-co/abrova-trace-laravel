<?php

namespace AbrovaTrace\Laravel\Tests\Unit;

use AbrovaTrace\Laravel\Config\AbrovaTraceConfig;
use AbrovaTrace\Laravel\Http\HttpClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/** A web request never waits for Abrova Trace. */
class HoldSendsTest extends TestCase
{
    private function client(MockHandler $mock): HttpClient
    {
        return new HttpClient(new AbrovaTraceConfig(['api_key' => 'ab_live_x', 'server_secret' => 'ab_srv_x']), $mock);
    }

    public function test_nothing_is_sent_while_held_and_everything_in_order_after(): void
    {
        $mock = new MockHandler([new Response(201), new Response(201)]);
        $client = $this->client($mock);
        $client->hold();
        $client->sendError(['message' => 'one']);
        $client->sendMessage(['message' => 'two']);
        $this->assertCount(2, $mock);
        $client->release();
        $this->assertCount(0, $mock);
        $this->assertSame('/api/messages', $mock->getLastRequest()->getUri()->getPath());
    }

    public function test_a_failing_server_costs_one_quick_second_try_then_nothing_for_a_while(): void
    {
        $mock = new MockHandler([new Response(503), new Response(503), new Response(201)]);
        $client = $this->client($mock);
        $client->hold();
        for ($i = 0; $i < 20; $i++) {
            $client->sendError(['message' => "m$i"]);
        }
        $start = microtime(true);
        $client->release();
        $this->assertLessThan(1.0, microtime(true) - $start);
        $this->assertCount(1, $mock);
    }

    public function test_no_connection_is_not_tried_again(): void
    {
        $mock = new MockHandler([new ConnectException('down', new Request('POST', '/')), new Response(201)]);
        $client = $this->client($mock);
        $client->hold();
        $client->sendError(['message' => 'm']);
        $client->release();
        $this->assertCount(1, $mock);
    }

    public function test_a_refused_event_does_not_stop_the_others(): void
    {
        $mock = new MockHandler([new Response(400), new Response(201)]);
        $client = $this->client($mock);
        $client->hold();
        $client->sendError(['message' => 'bad']);
        $client->sendError(['message' => 'good']);
        $client->release();
        $this->assertCount(0, $mock);
    }

    public function test_a_worker_without_a_waiting_user_still_sends_directly(): void
    {
        $mock = new MockHandler([new Response(201)]);
        $this->assertTrue($this->client($mock)->sendError(['message' => 'm'])['success']);
        $this->assertCount(0, $mock);
    }
}
