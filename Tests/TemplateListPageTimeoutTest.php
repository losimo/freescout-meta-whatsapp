<?php

namespace Modules\MetaWhatsApp\Tests;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Services\WhatsAppApiClient;

/**
 * #84: each page of the template list runs with the smaller of the configured
 * timeout and what is left of the time budget, so the whole read ends before
 * the web server gives up. Nothing waits and nothing leaves the process: the
 * transport is replaced and the timeouts it would have used are recorded.
 */
class TemplateListPageTimeoutTest extends TestCase
{
    use DatabaseTransactions;

    private $savedTimeout;
    private $savedConnect;

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedTimeout = config('app.curl_timeout');
        $this->savedConnect = config('app.curl_connect_timeout');
    }

    protected function tearDown(): void
    {
        config(['app.curl_timeout' => $this->savedTimeout, 'app.curl_connect_timeout' => $this->savedConnect]);
        parent::tearDown();
    }

    /**
     * Pages of one template each, endless. Records, per request, the timeouts
     * the real curlHandle() would apply, and moves the fake clock by $steps[i].
     */
    protected function recordingClient($account, array $steps, \stdClass $state, $failAt = null)
    {
        $state->now    = 1000.0;
        $state->seen   = [];
        $state->calls  = 0;

        return new class($account, $steps, $state, $failAt) extends WhatsAppApiClient {
            private $steps;
            private $state;
            private $failAt;
            public function __construct($account, $steps, $state, $failAt)
            {
                parent::__construct($account);
                $this->steps  = $steps;
                $this->state  = $state;
                $this->failAt = $failAt;
            }
            protected function now(): float
            {
                return $this->state->now;
            }
            protected function curlGet(string $url, array $headers): array
            {
                $i = $this->state->calls++;
                $this->state->seen[] = $this->pageTimeouts;
                $this->state->now += $this->steps[min($i, count($this->steps) - 1)];
                if ($this->failAt === $i) {
                    return ['ok' => false, 'body' => null, 'http_status' => 0, 'error_code' => null,
                        'error_message' => 'cURL: Operation timed out', 'transient' => true];
                }
                $page = [
                    'data'   => [['name' => 't' . $i, 'language' => 'en', 'status' => 'APPROVED', 'category' => 'UTILITY',
                        'components' => [['type' => 'BODY', 'text' => 'Hello']]]],
                    'paging' => ['cursors' => ['after' => 'CUR' . $i], 'next' => 'https://graph.example/next'],
                ];
                return ['ok' => true, 'body' => json_encode($page), 'http_status' => 200,
                    'error_code' => null, 'error_message' => null, 'transient' => false];
            }
        };
    }

    public function test_the_first_page_gets_the_configured_timeout_when_it_is_below_the_budget()
    {
        config(['app.curl_timeout' => 10, 'app.curl_connect_timeout' => 5]);
        $state  = new \stdClass();
        $client = $this->recordingClient($this->createTestAccount(), [0.1], $state);

        $client->listTemplates();

        $this->assertSame(['timeout' => 10, 'connect' => 5], $state->seen[0]);
    }

    public function test_the_default_timeout_above_the_budget_is_cut_to_the_budget()
    {
        config(['app.curl_timeout' => 40, 'app.curl_connect_timeout' => 30]);
        $state  = new \stdClass();
        $client = $this->recordingClient($this->createTestAccount(), [0.1], $state);

        $client->listTemplates();

        $this->assertSame(['timeout' => 15, 'connect' => 15], $state->seen[0]);
    }

    public function test_after_twelve_seconds_of_the_budget_the_next_page_gets_about_three()
    {
        config(['app.curl_timeout' => 40, 'app.curl_connect_timeout' => 30]);
        $state  = new \stdClass();
        $client = $this->recordingClient($this->createTestAccount(), [12.0, 0.5], $state);

        $client->listTemplates();

        $this->assertSame(['timeout' => 3, 'connect' => 3], $state->seen[1]);
    }

    public function test_a_page_never_gets_less_than_one_second()
    {
        config(['app.curl_timeout' => 40, 'app.curl_connect_timeout' => 30]);
        $state  = new \stdClass();
        $client = $this->recordingClient($this->createTestAccount(), [14.9, 0.1], $state);

        $client->listTemplates();

        $this->assertSame(['timeout' => 1, 'connect' => 1], $state->seen[1]);
    }

    public function test_a_timeout_of_zero_means_no_limit_so_the_budget_applies()
    {
        config(['app.curl_timeout' => 0, 'app.curl_connect_timeout' => 0]);
        $state  = new \stdClass();
        $client = $this->recordingClient($this->createTestAccount(), [0.1], $state);

        $client->listTemplates();

        $this->assertSame(['timeout' => 15, 'connect' => 15], $state->seen[0]);
    }

    public function test_a_later_page_that_times_out_keeps_the_list_so_far_and_is_not_cached()
    {
        config(['app.curl_timeout' => 40]);
        $account = $this->createTestAccount();
        $state   = new \stdClass();
        $client  = $this->recordingClient($account, [1.0], $state, 1);

        $result = $client->listTemplates();

        $this->assertTrue($result['ok']);
        $this->assertSame('error', $result['incomplete']);
        $this->assertSame(1, $result['pages_read']);
        $this->assertCount(1, $result['templates']);
        $this->assertNull($this->pageTimeoutsOf($client), 'the budget timeouts must not leak to other requests');
    }

    public function test_a_first_page_that_times_out_is_an_error_with_no_templates()
    {
        $state  = new \stdClass();
        $client = $this->recordingClient($this->createTestAccount(), [1.0], $state, 0);

        $result = $client->listTemplates();

        $this->assertFalse($result['ok']);
        $this->assertSame([], $result['templates']);
    }

    public function test_other_requests_keep_the_configured_timeouts()
    {
        config(['app.curl_timeout' => 40, 'app.curl_connect_timeout' => 30]);
        $account = $this->createTestAccount();
        $state   = new \stdClass();
        $state->options = null;

        $client = new class($account, $state) extends WhatsAppApiClient {
            private $state;
            public function __construct($account, $state)
            {
                parent::__construct($account);
                $this->state = $state;
            }
            public function openHandle()
            {
                return $this->curlHandle('https://graph.example/x', [CURLOPT_RETURNTRANSFER => true]);
            }
            public function budgetOf()
            {
                return $this->pageTimeouts;
            }
        };

        $this->assertNull($client->budgetOf());
        $client->openHandle();
        $this->assertNull($client->budgetOf(), 'a request outside the template list never sets a budget');
    }

    public function test_the_budget_timeouts_are_cleared_after_the_list_even_when_the_transport_throws()
    {
        $account = $this->createTestAccount();
        $client  = new class($account) extends WhatsAppApiClient {
            protected function curlGet(string $url, array $headers): array
            {
                throw new \RuntimeException('boom');
            }
            public function budgetOf()
            {
                return $this->pageTimeouts;
            }
        };

        try {
            $client->listTemplates();
            $this->fail('the exception should propagate');
        } catch (\RuntimeException $e) {
            $this->assertNull($client->budgetOf());
        }
    }

    private function pageTimeoutsOf(WhatsAppApiClient $client)
    {
        $p = new \ReflectionProperty(WhatsAppApiClient::class, 'pageTimeouts');
        $p->setAccessible(true);
        return $p->getValue($client);
    }
}
