<?php

namespace Modules\MetaWhatsApp\Tests;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Services\WhatsAppApiClient;

/**
 * #84: besides the page cap, the template list stops at an overall time
 * budget, so a slow Meta cannot outlast the agent's own request. The clock is
 * a protected method a test subclass moves by hand; nothing waits and nothing
 * leaves the process.
 */
class TemplateListTimeBudgetTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * Serves endless pages, each fresh cursor, and moves the fake clock by
     * $secondsPerPage on every request.
     */
    protected function clockedClient(WhatsAppAccount $account, $secondsPerPage, \stdClass $state)
    {
        $state->now      = 1000.0;
        $state->requests = 0;

        return new class($account, $secondsPerPage, $state) extends WhatsAppApiClient {
            private $step;
            private $state;
            public function __construct($account, $step, $state)
            {
                parent::__construct($account);
                $this->step  = $step;
                $this->state = $state;
            }
            protected function now(): float
            {
                return $this->state->now;
            }
            protected function curlGet(string $url, array $headers): array
            {
                $i = $this->state->requests++;
                $this->state->now += $this->step;
                $page = [
                    'data'   => [['name' => 't' . $i, 'language' => 'en', 'status' => 'APPROVED', 'category' => 'UTILITY',
                        'components' => [['type' => 'BODY', 'text' => 'Hello']]]],
                    'paging' => ['cursors' => ['after' => 'CUR' . $i], 'next' => 'https://graph.example/next'],
                ];
                return [
                    'ok' => true, 'body' => json_encode($page),
                    'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false,
                ];
            }
        };
    }

    public function test_the_time_budget_stops_paging_and_reports_an_incomplete_list()
    {
        $account = $this->createTestAccount();
        $state   = new \stdClass();
        // 4 s per page: after 4 pages 16 s are spent, over the 15 s budget.
        $client = $this->clockedClient($account, 4.0, $state);

        $result = $client->listTemplates();

        $this->assertTrue($result['ok']);
        $this->assertSame('ceiling', $result['incomplete']);
        $this->assertSame(4, $result['pages_read']);
        $this->assertSame(4, $state->requests, 'no page may start once the budget is spent');
        $this->assertCount(4, $result['templates']);
    }

    public function test_a_fast_multi_page_read_is_not_cut_by_the_time_budget()
    {
        $account = $this->createTestAccount();
        $state   = new \stdClass();
        $client  = $this->clockedClient($account, 0.1, $state);

        $result = $client->listTemplates();

        // Only the page cap stops it, as before.
        $this->assertSame(WhatsAppApiClient::TEMPLATE_PAGE_LIMIT, $result['pages_read']);
        $this->assertSame('ceiling', $result['incomplete']);
        $this->assertSame(WhatsAppApiClient::TEMPLATE_PAGE_LIMIT, $state->requests);
    }

    public function test_the_time_budget_is_fifteen_seconds()
    {
        $this->assertSame(15, WhatsAppApiClient::TEMPLATE_TIME_BUDGET);
    }
}
