<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Conversation;
use App\Customer;
use App\Thread;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Modules\MetaWhatsApp\Jobs\ProcessInboundWebhook;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppTemplate;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Services\WhatsAppApiClient;
use Modules\MetaWhatsApp\Support\TemplateParameters;
use Modules\MetaWhatsApp\Support\TemplateShapeToken;

/**
 * Picker dinàmic de plantilles (issue #2, punt 2 complet): fetch en viu del
 * catàleg APPROVED de Meta + variables, kapsowhatsapp-style. Complementa el
 * mecanisme estàtic ja cobert a TemplateRecoveryTest.php.
 */
class DynamicTemplatesTest extends TestCase
{
    use DatabaseTransactions;

    protected function runJob(WhatsAppAccount $account, array $payload)
    {
        (new ProcessInboundWebhook($account->id, $payload))->handle();
    }

    protected function makeAdminUser(): User
    {
        return factory(User::class)->create(['role' => User::ROLE_ADMIN]);
    }

    protected function jobProperty($job, string $name)
    {
        $prop = (new \ReflectionObject($job))->getProperty($name);
        $prop->setAccessible(true);
        return $prop->getValue($job);
    }

    // ------------------------------------------------------------------
    // WhatsAppApiClient::listTemplates()
    // ------------------------------------------------------------------

    public function test_list_templates_filtra_nomes_approved_i_compta_variables()
    {
        $account = $this->createTestAccount();
        $client  = new class($account) extends WhatsAppApiClient {
            protected function curlGet(string $url, array $headers): array
            {
                return [
                    'ok' => true, 'body' => json_encode(['data' => [
                        ['name' => 'pending_one', 'language' => 'en', 'status' => 'PENDING', 'category' => 'UTILITY', 'components' => []],
                        ['name' => 'rejected_one', 'language' => 'en', 'status' => 'REJECTED', 'category' => 'UTILITY', 'components' => []],
                        ['name' => 'recover_conversation', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => [
                            ['type' => 'BODY', 'text' => 'Hi {{1}}, you have a new message about {{2}}.'],
                        ]],
                        ['name' => 'no_variables', 'language' => 'ca', 'status' => 'APPROVED', 'category' => 'MARKETING', 'components' => [
                            ['type' => 'BODY', 'text' => 'Tens un missatge nou.'],
                        ]],
                    ]]),
                    'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false,
                ];
            }
        };

        $result = $client->listTemplates();

        $this->assertTrue($result['ok']);
        $this->assertCount(2, $result['templates']);
        $this->assertEquals('recover_conversation', $result['templates'][0]['name']);
        $this->assertEquals(2, $result['templates'][0]['variable_count']);
        $this->assertEquals('no_variables', $result['templates'][1]['name']);
        $this->assertEquals(0, $result['templates'][1]['variable_count']);
    }

    public function test_list_templates_amb_error_de_meta_retorna_ok_false_i_llista_buida()
    {
        $account = $this->createTestAccount();
        $client  = new class($account) extends WhatsAppApiClient {
            protected function curlGet(string $url, array $headers): array
            {
                return [
                    'ok' => false, 'body' => null,
                    'http_status' => 401, 'error_code' => '190', 'error_message' => 'Token caducat', 'transient' => false,
                ];
            }
        };

        $result = $client->listTemplates();

        $this->assertFalse($result['ok']);
        $this->assertEquals([], $result['templates']);
        $this->assertEquals('Token caducat', $result['error_message']);
    }

    // ------------------------------------------------------------------
    // WhatsAppApiClient::listTemplates() paging (#84)
    // ------------------------------------------------------------------

    /**
     * A client whose curlGet() serves the queued pages in order and records
     * every URL and header list it was asked for. Nothing leaves the process.
     * A page is either a Meta page body or a failed curlGet() result.
     */
    protected function pagedClient(WhatsAppAccount $account, array $pages, \stdClass $seen, $repeatLast = false)
    {
        $seen->urls    = [];
        $seen->headers = [];

        return new class($account, $pages, $seen, $repeatLast) extends WhatsAppApiClient {
            private $pages;
            private $seen;
            private $repeatLast;
            public function __construct($account, $pages, $seen, $repeatLast)
            {
                parent::__construct($account);
                $this->pages      = $pages;
                $this->seen       = $seen;
                $this->repeatLast = $repeatLast;
            }
            protected function curlGet(string $url, array $headers): array
            {
                $this->seen->urls[]    = $url;
                $this->seen->headers[] = $headers;
                $i = count($this->seen->urls) - 1;
                if ($i >= count($this->pages)) {
                    $i = $this->repeatLast ? count($this->pages) - 1 : $i;
                }
                $page = $this->pages[$i];
                if (isset($page['ok']) && $page['ok'] === false) {
                    return $page;
                }
                return [
                    'ok' => true, 'body' => json_encode($page),
                    'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false,
                ];
            }
        };
    }

    protected function approvedRow(string $name, string $text = 'Hello')
    {
        return ['name' => $name, 'language' => 'en', 'status' => 'APPROVED', 'category' => 'UTILITY',
            'components' => [['type' => 'BODY', 'text' => $text]]];
    }

    protected function pageWith(array $rows, ?string $after, ?string $next = 'https://graph.example/next')
    {
        $paging = ['cursors' => ['before' => 'B']];
        if ($after !== null) {
            $paging['cursors']['after'] = $after;
        }
        if ($next !== null) {
            $paging['next'] = $next;
        }
        return ['data' => $rows, 'paging' => $paging];
    }

    public function test_list_templates_follows_the_after_cursor()
    {
        $account = $this->createTestAccount();
        $seen    = new \stdClass();
        $client  = $this->pagedClient($account, [
            $this->pageWith([$this->approvedRow('one')], 'CURSOR1'),
            $this->pageWith([$this->approvedRow('two')], null, null),
        ], $seen);

        $result = $client->listTemplates();

        $this->assertTrue($result['ok']);
        $this->assertSame(2, $result['pages_read']);
        $this->assertNull($result['incomplete']);
        $this->assertSame(['one', 'two'], array_column($result['templates'], 'name'));
        $this->assertCount(2, $seen->urls);
        $this->assertContains('status=approved', explode('&', $seen->urls[0]));
        $this->assertContains('limit=100', explode('&', $seen->urls[0]));
        $this->assertNotFalse(strpos($seen->urls[0], '?fields=name,language,status,category,components,parameter_format&'));
        $this->assertFalse(strpos($seen->urls[0], 'after='));
        $this->assertContains('status=approved', explode('&', $seen->urls[1]));
        $this->assertContains('after=CURSOR1', explode('&', $seen->urls[1]));
    }

    public function test_list_templates_never_requests_a_url_from_the_response()
    {
        $account = $this->createTestAccount();
        $seen    = new \stdClass();
        $client  = $this->pagedClient($account, [
            $this->pageWith([$this->approvedRow('one')], 'C1', 'https://evil.example/steal?x=1'),
            $this->pageWith([$this->approvedRow('two')], 'C2/+=', 'https://evil.example/steal?x=2'),
            $this->pageWith([], null, null),
        ], $seen);

        $client->listTemplates();

        $this->assertCount(3, $seen->urls);
        $base = config('metawhatsapp.api_base');
        foreach ($seen->urls as $url) {
            $this->assertSame(0, strpos($url, $base));
            $this->assertFalse(strpos($url, 'evil.example'));
        }
        $this->assertContains('after=' . rawurlencode('C2/+='), explode('&', $seen->urls[2]));
    }

    public function test_list_templates_stops_at_the_page_ceiling()
    {
        $account = $this->createTestAccount();
        $seen    = new \stdClass();
        // A fake that never stops: every page has a fresh cursor and a next.
        $pages = [];
        for ($i = 0; $i < 30; $i++) {
            $pages[] = $this->pageWith([$this->approvedRow('t' . $i)], 'CUR' . $i);
        }
        $client = $this->pagedClient($account, $pages, $seen);

        $result = $client->listTemplates();

        $this->assertCount(10, $seen->urls);
        $this->assertSame(10, $result['pages_read']);
        $this->assertSame('ceiling', $result['incomplete']);
        $this->assertTrue($result['ok']);
        $this->assertCount(10, $result['templates']);
    }

    public function test_list_templates_stops_when_the_cursor_repeats()
    {
        $account = $this->createTestAccount();
        $seen    = new \stdClass();
        $client  = $this->pagedClient($account, [
            $this->pageWith([$this->approvedRow('one')], 'SAME'),
            $this->pageWith([$this->approvedRow('two')], 'SAME'),
        ], $seen, true);

        $result = $client->listTemplates();

        $this->assertCount(2, $seen->urls);
        $this->assertSame(2, $result['pages_read']);
        $this->assertTrue($result['ok']);
        $this->assertSame('error', $result['incomplete']);
    }

    public function test_list_templates_stops_when_next_has_no_cursor()
    {
        $account = $this->createTestAccount();

        // next present but the cursor is missing, empty, or not a string:
        // a broken answer, so the list says it may be incomplete.
        foreach ([null, '', 12345, ['x']] as $cursor) {
            $seen   = new \stdClass();
            $page   = $this->pageWith([$this->approvedRow('one')], null);
            if ($cursor !== null) {
                $page['paging']['cursors']['after'] = $cursor;
            }
            $client = $this->pagedClient($account, [$page, $this->pageWith([$this->approvedRow('two')], null, null)], $seen);

            $result = $client->listTemplates();

            $this->assertCount(1, $seen->urls, json_encode($cursor));
            $this->assertSame(1, $result['pages_read']);
            $this->assertSame('error', $result['incomplete'], json_encode($cursor));
            $this->assertTrue($result['ok']);
        }
    }

    public function test_list_templates_without_next_is_complete_even_with_a_cursor()
    {
        $account = $this->createTestAccount();
        $seen    = new \stdClass();
        $client  = $this->pagedClient($account, [$this->pageWith([$this->approvedRow('one')], 'LAST', null)], $seen);

        $result = $client->listTemplates();

        $this->assertCount(1, $seen->urls);
        $this->assertNull($result['incomplete']);
    }

    public function test_list_templates_interrupted_paging_logs_a_reason_without_secrets()
    {
        $account = $this->createTestAccount();
        $token   = $account->readAccessToken();
        $seen    = new \stdClass();
        $client  = $this->pagedClient($account, [
            $this->pageWith([$this->approvedRow('one')], 'REPEATED'),
            $this->pageWith([$this->approvedRow('two')], 'REPEATED'),
        ], $seen);

        $logged = [];
        \Log::shouldReceive('warning')->once()->andReturnUsing(function () use (&$logged) {
            $logged = func_get_args();
        });
        \Log::shouldReceive('debug', 'info', 'error', 'notice')->zeroOrMoreTimes();

        $client->listTemplates();

        $flat = json_encode($logged);
        $this->assertNotFalse(strpos($flat, 'cursor_repeated'));
        $this->assertNotFalse(strpos($flat, '"pages_read":2'));
        $this->assertNotFalse(strpos($flat, '"account_id":' . $account->id));
        $this->assertFalse(strpos($flat, $token));
        $this->assertFalse(strpos($flat, 'REPEATED'));
        $this->assertFalse(strpos($flat, 'http'));
    }

    public function test_list_templates_survives_schema_breaking_rows()
    {
        $account = $this->createTestAccount();
        $rows = [
            ['status' => 'APPROVED', 'name' => 'n', 'language' => 'en', 'components' => [['type' => 'BODY', 'text' => ['a']]]],
            ['status' => 'APPROVED', 'name' => 'n', 'language' => 'en', 'components' => [['type' => ['BODY'], 'text' => 'x']]],
            ['status' => 'APPROVED', 'name' => 'n', 'language' => 'en', 'components' => [['type' => 'HEADER', 'format' => ['TEXT'], 'text' => 'x']]],
            ['status' => 'APPROVED', 'name' => 'n', 'language' => 'en', 'components' => [['type' => 'HEADER', 'format' => 'TEXT', 'text' => ['x']]]],
            ['status' => 'APPROVED', 'name' => 'n', 'language' => 'en', 'parameter_format' => ['NAMED'], 'components' => [['type' => 'BODY', 'text' => 'x {{1}}']]],
            ['status' => 'APPROVED', 'name' => 'n', 'language' => 'en', 'components' => [['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'url' => ['https://x/{{1}}']]]]]],
            ['status' => 'APPROVED', 'name' => ['n'], 'language' => 'en', 'components' => []],
            ['status' => 'APPROVED', 'name' => 'n', 'language' => ['en'], 'components' => []],
        ];
        foreach ($rows as $i => $row) {
            $seen   = new \stdClass();
            $client = $this->pagedClient($account, [['data' => [$row]]], $seen);

            $result = $client->listTemplates();

            $this->assertTrue($result['ok'], 'row ' . $i);
            if ($i >= 6) {
                $this->assertSame([], $result['templates'], 'row ' . $i . ' is skipped');
                continue;
            }
            $this->assertCount(1, $result['templates'], 'row ' . $i);
            $this->assertNotNull($result['templates'][0]['blocked'], 'row ' . $i . ' fails closed');
            $this->assertSame([], $result['templates'][0]['fields'], 'row ' . $i);
        }
    }

    public function test_list_templates_keeps_what_it_read_when_a_later_page_fails()
    {
        $account = $this->createTestAccount();
        $seen    = new \stdClass();
        $client  = $this->pagedClient($account, [
            $this->pageWith([$this->approvedRow('one')], 'CURSOR1'),
            ['ok' => false, 'body' => null, 'http_status' => 500, 'error_code' => null,
                'error_message' => 'boom', 'transient' => true],
        ], $seen);

        $result = $client->listTemplates();

        $this->assertTrue($result['ok']);
        $this->assertSame('error', $result['incomplete']);
        $this->assertSame(1, $result['pages_read']);
        $this->assertSame(['one'], array_column($result['templates'], 'name'));
    }

    public function test_list_templates_failure_log_has_no_token()
    {
        $account = $this->createTestAccount();
        $token   = $account->readAccessToken();
        $this->assertNotEmpty($token);
        $seen   = new \stdClass();
        $client = $this->pagedClient($account, [
            $this->pageWith([$this->approvedRow('one')], 'SECRETCURSOR'),
            ['ok' => false, 'body' => null, 'http_status' => 502, 'error_code' => null,
                'error_message' => 'boom', 'transient' => true],
        ], $seen);

        $logged = [];
        \Log::shouldReceive('warning')->once()->andReturnUsing(function () use (&$logged) {
            $logged = func_get_args();
        });
        \Log::shouldReceive('debug', 'info', 'error', 'notice')->zeroOrMoreTimes();

        $client->listTemplates();

        $flat = json_encode($logged);
        $this->assertNotEmpty($logged);
        $this->assertFalse(strpos($flat, $token));
        $this->assertFalse(strpos($flat, 'SECRETCURSOR'));
        $this->assertFalse(strpos($flat, 'http:'));
        $this->assertFalse(strpos($flat, 'https:'));
        $this->assertNotFalse(strpos($flat, '"http_status":502'));
        $this->assertNotFalse(strpos($flat, '"pages_read":1'));
        $this->assertNotFalse(strpos($flat, '"account_id":' . $account->id));
    }

    public function test_list_templates_describes_named_templates()
    {
        $account = $this->createTestAccount();
        $seen    = new \stdClass();
        $client  = $this->pagedClient($account, [
            ['data' => [[
                'name' => 'named_one', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'UTILITY',
                'parameter_format' => 'NAMED',
                'components' => [
                    ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Order update'],
                    ['type' => 'BODY', 'text' => 'Hi {{first_name}}, order {{order_id}} is ready.'],
                ],
            ], [
                'name' => 'with_video', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'MARKETING',
                'components' => [
                    ['type' => 'HEADER', 'format' => 'VIDEO'],
                    ['type' => 'BODY', 'text' => 'Watch {{1}}'],
                ],
            ]]],
        ], $seen);

        $result = $client->listTemplates();

        $named = $result['templates'][0];
        $this->assertSame('named', $named['format']);
        $this->assertSame('Order update', $named['header_text']);
        $this->assertSame('Hi {{first_name}}, order {{order_id}} is ready.', $named['body']);
        $this->assertNull($named['blocked']);
        $this->assertCount(2, $named['fields']);
        $this->assertSame(2, $named['variable_count']);

        $video = $result['templates'][1];
        $this->assertNotNull($video['blocked']);
        $this->assertSame([], $video['fields']);
        $this->assertSame(0, $video['variable_count']);
        $this->assertSame('', $video['header_text']);
    }

    // ------------------------------------------------------------------
    // WhatsAppApiClient::sendTemplate() amb variables
    // ------------------------------------------------------------------

    public function test_send_template_sense_variables_no_afegeix_components()
    {
        $account = $this->createTestAccount();
        $capture = new \stdClass();
        $client  = new class($account, $capture) extends WhatsAppApiClient {
            private $capture;
            public function __construct($account, $capture) { parent::__construct($account); $this->capture = $capture; }
            protected function postMessagePayload(array $payload, ?string $callbackData = null): array
            {
                $this->capture->payload = $payload;
                return ['ok' => true, 'wamid' => 'wamid.x', 'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false];
            }
        };

        $client->sendTemplate('+34611222333', 'recover_conversation', 'es_ES');

        $this->assertArrayNotHasKey('components', $capture->payload['template']);
    }

    public function test_send_template_amb_variables_afegeix_components_de_body()
    {
        $account = $this->createTestAccount();
        $capture = new \stdClass();
        $client  = new class($account, $capture) extends WhatsAppApiClient {
            private $capture;
            public function __construct($account, $capture) { parent::__construct($account); $this->capture = $capture; }
            protected function postMessagePayload(array $payload, ?string $callbackData = null): array
            {
                $this->capture->payload = $payload;
                return ['ok' => true, 'wamid' => 'wamid.x', 'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false];
            }
        };

        $client->sendTemplate('+34611222333', 'recover_conversation', 'en', ['Anna', 'the invoice']);

        $components = $capture->payload['template']['components'];
        $this->assertEquals('body', $components[0]['type']);
        $this->assertEquals('Anna', $components[0]['parameters'][0]['text']);
        $this->assertEquals('the invoice', $components[0]['parameters'][1]['text']);
    }

    // ------------------------------------------------------------------
    // Job SendWhatsAppTemplate en mode dinàmic
    // ------------------------------------------------------------------

    protected function makeConversationWithThread(WhatsAppAccount $account, int $threadType, int $threadState): Thread
    {
        $customer = new Customer();
        $customer->first_name = '+34611222333';
        $customer->save();
        // Real conversations only reach a reply because the customer
        // already has a contact route; without this, OutboundGuard's
        // erasure guard (hasContactRoute()) would refuse every send below.
        $customer->addChannel(WhatsAppAccount::CHANNEL, '+34611222333');

        $conversation = new Conversation();
        $conversation->type        = Conversation::TYPE_CHAT;
        $conversation->state       = Conversation::STATE_PUBLISHED;
        $conversation->subject     = 'PHPUnit';
        $conversation->mailbox_id  = $account->mailbox_id;
        $conversation->customer_id = $customer->id;
        $conversation->customer_email = '';
        $conversation->status      = Conversation::STATUS_ACTIVE;
        $conversation->source_via  = Conversation::PERSON_CUSTOMER;
        $conversation->source_type = Conversation::SOURCE_TYPE_API;
        $conversation->preview     = 'x';
        $conversation->save();

        $thread = new Thread();
        $thread->conversation_id = $conversation->id;
        $thread->user_id         = 1;
        $thread->type            = $threadType;
        $thread->status          = $conversation->status;
        $thread->state           = $threadState;
        $thread->body            = '[WhatsApp template] recover_conversation';
        $thread->source_via      = Thread::PERSON_USER;
        $thread->source_type     = Thread::SOURCE_TYPE_WEB;
        $thread->customer_id     = $customer->id;
        $thread->created_by_user_id = 1;
        $thread->save();

        return $thread;
    }

    public function test_job_en_mode_dinamic_no_valida_contra_les_plantilles_estatiques_del_compte()
    {
        // Compte amb una plantilla estàtica diferent de la que s'envia:
        // en mode dinàmic (variables !== null) no s'ha de validar contra
        // account->findTemplate(), a diferència del mode estàtic.
        $account = $this->createTestAccount();
        $account->templates = [
            ['id' => 'recover_conversation', 'language' => 'es_ES', 'display_name' => 'Recover'],
        ];
        $account->save();
        $thread = $this->makeConversationWithThread($account, Thread::TYPE_MESSAGE, Thread::STATE_PUBLISHED);

        $capture = new \stdClass();
        $this->app->bind(WhatsAppApiClient::class, function ($app, $params) use ($capture) {
            return new class($params['account'], $capture) extends WhatsAppApiClient {
                private $capture;
                public function __construct($account, $capture) { parent::__construct($account); $this->capture = $capture; }
                protected function postMessagePayload(array $payload, ?string $callbackData = null): array
                {
                    $this->capture->payload = $payload;
                    return ['ok' => true, 'wamid' => 'wamid.dyn1', 'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false];
                }
            };
        });

        (new SendWhatsAppTemplate($account->id, $thread->id, '+34611222333', 'marketing_promo', 'en', ['Anna']))->handle();

        $this->assertEquals('marketing_promo', $capture->payload['template']['name']);
        $this->assertEquals('en', $capture->payload['template']['language']['code']);
        $this->assertEquals('Anna', $capture->payload['template']['components'][0]['parameters'][0]['text']);

        $msg = WhatsAppMessage::where('thread_id', $thread->id)->first();
        $this->assertEquals(WhatsAppMessage::STATUS_SENT, $msg->status);
    }

    // ------------------------------------------------------------------
    // Controlador
    // ------------------------------------------------------------------

    public function test_get_browse_templates_renderitza_la_llista_en_viu()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.dyn2', '34611222333', 'hola'));
        $msg          = WhatsAppMessage::where('wamid', 'wamid.dyn2')->first();
        $conversation = Conversation::find($msg->conversation_id);

        $this->app->bind(WhatsAppApiClient::class, function ($app, $params) {
            return new class($params['account']) extends WhatsAppApiClient {
                protected function curlGet(string $url, array $headers): array
                {
                    return [
                        'ok' => true, 'body' => json_encode(['data' => [
                            ['name' => 'recover_conversation', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => [
                                ['type' => 'BODY', 'text' => 'Hi {{1}}!'],
                            ]],
                        ]]),
                        'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false,
                    ];
                }
            };
        });

        $admin = $this->makeAdminUser();
        $response = $this->actingAs($admin)
            ->get($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/templates'));

        $response->assertStatus(200);
        $response->assertViewHas('result', function ($result) {
            return $result['ok'] === true && count($result['templates']) === 1;
        });
    }

    public function test_post_send_dynamic_template_encua_job_amb_variables_i_thread_auditoria()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.dyn3', '34611222333', 'hola'));
        $msg          = WhatsAppMessage::where('wamid', 'wamid.dyn3')->first();
        $conversation = Conversation::find($msg->conversation_id);
        // Both columns, because the window clock reads Meta's own time first
        // and falls back to created_at (T10). Ageing created_at alone no
        // longer ages the window, which is the whole point of that fix.
        WhatsAppMessage::where('id', $msg->id)->update(['created_at' => now()->subDay(), 'meta_sent_at' => now()->subDay()]);

        Queue::fake();
        $admin = $this->makeAdminUser();

        $response = $this->actingAs($admin)
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-dynamic-template'), [
                'template_token' => $this->tokenFor($account, $conversation, 'marketing_promo', 'en', [
                    ['type' => 'BODY', 'text' => 'Hi {{1}}, about {{2}}.'],
                ]),
                'values' => ['body' => ['1' => 'Anna', '2' => 'the invoice']],
            ]);

        $response->assertStatus(302);

        $thread = Thread::where('conversation_id', $conversation->id)
            ->where('body', '[WhatsApp template] marketing_promo (Anna, the invoice)')
            ->first();
        $this->assertNotNull($thread);

        Queue::assertPushed(SendWhatsAppTemplate::class, function ($job) use ($account, $thread) {
            return $this->jobProperty($job, 'accountId') === $account->id
                && $this->jobProperty($job, 'threadId') === $thread->id
                && $this->jobProperty($job, 'templateId') === 'marketing_promo'
                && $this->jobProperty($job, 'templateLanguage') === 'en'
                && $this->jobProperty($job, 'variables') === ['Anna', 'the invoice'];
        });
    }

    /**
     * The template name now comes from the signed token, never from the form,
     * so a post without a token is what this refusal covers.
     */
    public function test_post_send_dynamic_template_sense_token_retorna_error()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.dyn4', '34611222333', 'hola'));
        $msg          = WhatsAppMessage::where('wamid', 'wamid.dyn4')->first();
        $conversation = Conversation::find($msg->conversation_id);
        WhatsAppMessage::where('id', $msg->id)->update(['created_at' => now()->subDay(), 'meta_sent_at' => now()->subDay()]);

        Queue::fake();
        $admin = $this->makeAdminUser();

        $response = $this->actingAs($admin)
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-dynamic-template'), [
                'template_language' => 'en',
            ]);

        $response->assertStatus(302);
        $response->assertSessionHasErrors();
        $response->assertSessionHasErrors(['send_template' => __('metawhatsapp::metawhatsapp.template_picker_reload')]);
        Queue::assertNotPushed(SendWhatsAppTemplate::class);
    }

    public function test_post_send_dynamic_template_amb_finestra_oberta_retorna_error()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.dyn5', '34611222333', 'hola'));
        $msg          = WhatsAppMessage::where('wamid', 'wamid.dyn5')->first();
        $conversation = Conversation::find($msg->conversation_id);
        // Finestra encara oberta (inbound recent).

        Queue::fake();
        $admin = $this->makeAdminUser();

        $response = $this->actingAs($admin)
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-dynamic-template'), [
                'template_token' => $this->tokenFor($account, $conversation, 'marketing_promo', 'en', [
                    ['type' => 'BODY', 'text' => 'Hello.'],
                ]),
            ]);

        $response->assertStatus(302);
        $response->assertSessionHasErrors();
        $response->assertSessionHasErrors(['send_template' => __('metawhatsapp::metawhatsapp.template_window_open')]);
        Queue::assertNotPushed(SendWhatsAppTemplate::class);
    }

    /**
     * T26. The back link was `url()->previous()`, which prefers the Referer,
     * and the Referrer-Policy the core would send is commented out
     * (app/Http/Middleware/ResponseHeaders.php:21). Reaching the picker from
     * anywhere other than the conversation, or returning to it after a
     * refused send, made "back" point at the picker itself, so the link led
     * nowhere and the agent had to use the browser.
     *
     * The conversation is the only place this page can sensibly return to,
     * and the view already holds it, so it is named rather than guessed.
     */
    public function test_the_picker_back_link_points_at_the_conversation()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.dyn6', '34611222333', 'hola'));
        $msg          = WhatsAppMessage::where('wamid', 'wamid.dyn6')->first();
        $conversation = Conversation::find($msg->conversation_id);

        $this->app->bind(WhatsAppApiClient::class, function ($app, $params) {
            return new class($params['account']) extends WhatsAppApiClient {
                protected function curlGet(string $url, array $headers): array
                {
                    return ['ok' => true, 'body' => json_encode(['data' => []]), 'http_status' => 200,
                        'error_code' => null, 'error_message' => null, 'transient' => false];
                }
            };
        });

        $html = $this->actingAs($this->makeAdminUser())
            ->get($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/templates'))
            ->getContent();

        $this->assertStringContainsString(
            'href="' . route('conversations.view', ['id' => $conversation->id]) . '"',
            $html,
            'the back link does not lead to the conversation the picker was opened from'
        );
    }

    /**
     * The other half of T26: after a template is sent, `redirect()->back()`
     * returned to the picker, because the picker is where the form was
     * posted from. The agent had just sent a message and the one thing it
     * made sense to show was the conversation carrying it.
     *
     * Only this redirect changes. The refusals in this controller keep
     * returning to where they were raised, because an error has to be read
     * on the page that caused it.
     */
    public function test_a_sent_template_returns_to_the_conversation()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.dyn7', '34611222333', 'hola'));
        $msg          = WhatsAppMessage::where('wamid', 'wamid.dyn7')->first();
        $conversation = Conversation::find($msg->conversation_id);
        WhatsAppMessage::where('id', $msg->id)->update(['created_at' => now()->subDay(), 'meta_sent_at' => now()->subDay()]);

        Queue::fake();

        $response = $this->actingAs($this->makeAdminUser())
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-dynamic-template'), [
                'template_token' => $this->tokenFor($account, $conversation, 'marketing_promo', 'en', [
                    ['type' => 'BODY', 'text' => 'Hello.'],
                ]),
            ]);

        $response->assertRedirect(route('conversations.view', ['id' => $conversation->id]));
    }

    // ------------------------------------------------------------------
    // Task 4 (3.4.0): prebuilt components through the queue (#83, #85)
    // ------------------------------------------------------------------

    protected function capturingClient(WhatsAppAccount $account, \stdClass $capture): WhatsAppApiClient
    {
        return new class($account, $capture) extends WhatsAppApiClient {
            private $capture;
            public function __construct($account, $capture) { parent::__construct($account); $this->capture = $capture; }
            protected function postMessagePayload(array $payload, ?string $callbackData = null): array
            {
                $this->capture->payload = $payload;
                $this->capture->calls   = ($this->capture->calls ?? 0) + 1;
                return ['ok' => true, 'wamid' => 'wamid.t4', 'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false];
            }
        };
    }

    protected function bindCapturingClient(\stdClass $capture)
    {
        $this->app->bind(WhatsAppApiClient::class, function ($app, $params) use ($capture) {
            return $this->capturingClient($params['account'], $capture);
        });
    }

    public function test_send_template_passes_prebuilt_components_verbatim()
    {
        $account = $this->createTestAccount();
        $capture = new \stdClass();
        $client  = $this->capturingClient($account, $capture);

        $components = [
            ['type' => 'header', 'parameters' => [['type' => 'text', 'parameter_name' => 'who', 'text' => 'Anna']]],
            ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => 'abc']]],
        ];

        // Body params are ignored when components are given: the caller built the lot.
        $client->sendTemplate('+34611222333', 'promo', 'en', ['ignored'], null, $components);
        $this->assertSame($components, $capture->payload['template']['components']);

        // An empty array is still "prebuilt": no components key at all.
        $client->sendTemplate('+34611222333', 'promo', 'en', ['ignored'], null, []);
        $this->assertArrayNotHasKey('components', $capture->payload['template']);
    }

    public function test_job_from_3_3_1_without_send_property_sends_todays_payload()
    {
        $account = $this->createTestAccount();
        $thread  = $this->makeConversationWithThread($account, Thread::TYPE_MESSAGE, Thread::STATE_PUBLISHED);
        $capture = new \stdClass();
        $this->bindCapturingClient($capture);

        $job = new SendWhatsAppTemplate($account->id, $thread->id, '+34611222333', 'marketing_promo', 'en', ['Anna']);
        // A job queued by 3.3.1 (or a legacy-shaped one from 3.4.0) carries no send payload.

        $job->handle();

        $this->assertSame([
            'messaging_product' => 'whatsapp',
            'recipient_type'    => 'individual',
            'to'                => '+34611222333',
            'type'              => 'template',
            'template'          => [
                'name'       => 'marketing_promo',
                'language'   => ['code' => 'en'],
                'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Anna']]]],
            ],
        ], $capture->payload);
    }

    public function test_job_with_send_uses_its_name_language_and_components()
    {
        $account = $this->createTestAccount();
        $thread  = $this->makeConversationWithThread($account, Thread::TYPE_MESSAGE, Thread::STATE_PUBLISHED);
        $capture = new \stdClass();
        $this->bindCapturingClient($capture);

        $components = [['type' => 'body', 'parameters' => [['type' => 'text', 'parameter_name' => 'who', 'text' => 'Anna']]]];
        $send = ['name' => 'named_promo', 'language' => 'ca', 'components' => $components];

        (new SendWhatsAppTemplate($account->id, $thread->id, '+34611222333', null, null, [], $send))->handle();

        $this->assertSame('named_promo', $capture->payload['template']['name']);
        $this->assertSame(['code' => 'ca'], $capture->payload['template']['language']);
        $this->assertSame($components, $capture->payload['template']['components']);
        $msg = WhatsAppMessage::where('thread_id', $thread->id)->first();
        $this->assertEquals(WhatsAppMessage::STATUS_SENT, $msg->status);
    }

    public function test_job_with_a_malformed_send_sends_nothing_and_records_not_configured()
    {
        $account = $this->createTestAccount();
        $capture = new \stdClass();
        $this->bindCapturingClient($capture);

        $bad = [
            ['name' => 'x', 'language' => 'en'],
            ['name' => '', 'language' => 'en', 'components' => []],
            ['name' => 'x', 'language' => '', 'components' => []],
            ['name' => 'x', 'language' => 'en', 'components' => 'nope'],
            ['name' => ['x'], 'language' => 'en', 'components' => []],
        ];
        foreach ($bad as $send) {
            $thread = $this->makeConversationWithThread($account, Thread::TYPE_MESSAGE, Thread::STATE_PUBLISHED);
            (new SendWhatsAppTemplate($account->id, $thread->id, '+34611222333', 'marketing_promo', 'en', ['Anna'], $send))->handle();
            $this->assertSame(0, $capture->calls ?? 0, 'a malformed $send must not reach Meta, even with a name in the old slots');
            $this->assertNull(WhatsAppMessage::where('thread_id', $thread->id)->where('status', WhatsAppMessage::STATUS_SENT)->first());
        }
    }

    /**
     * Regression guard (2026-12-02): the job must not gain a property. A 3.3.1
     * worker unserializing a job with an unknown property raises the PHP 8.2
     * dynamic-property deprecation, which FreeScout's error_reporting(-1)
     * turns into an exception, so the job fails with no note. This list is
     * copied from the class at commit 0451cac (the published v3.3.1), sorted.
     * Anything new travels inside $variables instead.
     */
    public function test_template_job_declares_the_same_properties_as_3_3_1()
    {
        $declared = [];
        foreach ((new \ReflectionClass(SendWhatsAppTemplate::class))->getProperties() as $property) {
            $declared[] = $property->getName();
        }
        sort($declared);

        $this->assertSame([
            'accountId', 'chainConnection', 'chainQueue', 'chained', 'connection', 'delay',
            'job', 'queue', 'templateId', 'templateLanguage', 'threadId', 'toPhone', 'tries', 'variables',
        ], $declared);
    }

    /**
     * The contract Task 5 relies on: whatever else is passed, a job built with
     * $send has templateId and templateLanguage null and the payload inside
     * variables, which is what makes a 3.3.1 worker refuse it.
     */
    public function test_constructor_with_send_forces_the_shape_3_3_1_refuses()
    {
        $send = ['name' => 'named_promo', 'language' => 'ca', 'components' => []];
        $job  = new SendWhatsAppTemplate(1, 2, '+34611222333', 'marketing_promo', 'en', ['Anna'], $send);

        $this->assertNull($this->jobProperty($job, 'templateId'));
        $this->assertNull($this->jobProperty($job, 'templateLanguage'));
        $this->assertSame([SendWhatsAppTemplate::SEND_KEY => $send], $this->jobProperty($job, 'variables'));
    }

    // ------------------------------------------------------------------
    // Task 5 (3.4.0): the controller sends only what the signed shape allows
    // ------------------------------------------------------------------

    /**
     * The token the picker would put in the form for this template: the
     * shape describe() reads from Meta's components, signed for this
     * account and conversation.
     */
    protected function tokenFor(WhatsAppAccount $account, Conversation $conversation, string $name, string $language, array $components, ?string $format = null): string
    {
        return TemplateShapeToken::issue(
            $account->id,
            $conversation->id,
            $name,
            $language,
            TemplateParameters::shape(TemplateParameters::describe($components, $format))
        );
    }

    /** A module conversation whose customer window has closed. */
    protected function expiredConversation(WhatsAppAccount $account, string $wamid, string $from = '34611222333'): Conversation
    {
        $this->runJob($account, $this->inboundPayload($account, $wamid, $from, 'hola'));
        $msg = WhatsAppMessage::where('wamid', $wamid)->first();
        WhatsAppMessage::where('id', $msg->id)->update(['created_at' => now()->subDay(), 'meta_sent_at' => now()->subDay()]);

        return Conversation::find($msg->conversation_id);
    }

    protected function postTemplate(Conversation $conversation, array $form)
    {
        $this->flushSession();

        return $this->actingAs($this->makeAdminUser())
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-dynamic-template'), $form);
    }

    protected function auditThreads(Conversation $conversation): int
    {
        return Thread::where('conversation_id', $conversation->id)->where('body', 'like', '[WhatsApp template]%')->count();
    }

    /** Like assertRefused(), for a message built with :field and :max. */
    protected function assertRefusedWith($response, Conversation $conversation, string $message, string $case = '')
    {
        $response->assertStatus(302);
        $errors = app('session.store')->get('errors');
        $this->assertNotNull($errors, 'no error in the session ' . $case);
        $this->assertSame([$message], $errors->getBag('default')->get('send_template'), 'wrong refusal ' . $case);
        $this->assertSame(0, $this->auditThreads($conversation), 'an audit thread was written ' . $case);
        $this->assertNothingSentToMeta();
    }

    /** No job, no audit thread, and exactly this error on the page. */
    protected function assertRefused($response, Conversation $conversation, string $key, string $case = '')
    {
        $response->assertStatus(302);
        $errors = app('session.store')->get('errors');
        $this->assertNotNull($errors, 'no error in the session ' . $case);
        $this->assertSame(
            [__('metawhatsapp::metawhatsapp.' . $key)],
            $errors->getBag('default')->get('send_template'),
            'wrong refusal ' . $case
        );
        $this->assertSame(0, $this->auditThreads($conversation), 'an audit thread was written ' . $case);
        $this->assertNothingSentToMeta();
    }

    protected function sentPayload($job): array
    {
        $variables = $this->jobProperty($job, 'variables');

        return $variables[SendWhatsAppTemplate::SEND_KEY];
    }

    protected function namedComponents(): array
    {
        return [['type' => 'BODY', 'text' => 'Hi {{first_name}}, your order {{order_id}} is ready.']];
    }

    protected function mixedComponents(): array
    {
        return [
            ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Order {{1}}'],
            ['type' => 'BODY', 'text' => 'Hi {{1}}, it is on its way.'],
            ['type' => 'BUTTONS', 'buttons' => [
                ['type' => 'QUICK_REPLY', 'text' => 'Thanks'],
                ['type' => 'URL', 'text' => 'Track', 'url' => 'https://shop.test/track/{{1}}'],
            ]],
        ];
    }

    public function test_send_dynamic_template_named_reaches_the_job_with_parameter_names()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.t5a');
        Queue::fake();

        $response = $this->postTemplate($conversation, [
            'template_token' => $this->tokenFor($account, $conversation, 'order_ready', 'ca', $this->namedComponents(), 'NAMED'),
            // The order of the form is not the order of the template.
            'values' => ['body' => ['order_id' => ' 4711 ', 'first_name' => 'Anna']],
        ]);

        $response->assertRedirect(route('conversations.view', ['id' => $conversation->id]));
        $thread = Thread::where('conversation_id', $conversation->id)
            ->where('body', '[WhatsApp template] order_ready (Anna, 4711)')->first();
        $this->assertNotNull($thread, 'the audit thread does not carry the name and the trimmed values');

        Queue::assertPushed(SendWhatsAppTemplate::class, 1);
        Queue::assertPushed(SendWhatsAppTemplate::class, function ($job) use ($thread) {
            return $this->jobProperty($job, 'threadId') === $thread->id
                && $this->jobProperty($job, 'templateId') === null
                && $this->jobProperty($job, 'templateLanguage') === null
                && $this->sentPayload($job) === [
                    'name'       => 'order_ready',
                    'language'   => 'ca',
                    'components' => [['type' => 'body', 'parameters' => [
                        ['type' => 'text', 'parameter_name' => 'first_name', 'text' => 'Anna'],
                        ['type' => 'text', 'parameter_name' => 'order_id', 'text' => '4711'],
                    ]]],
                ];
        });
    }

    public function test_send_dynamic_template_positional_header_and_button_components()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.t5b');
        Queue::fake();

        $response = $this->postTemplate($conversation, [
            'template_token' => $this->tokenFor($account, $conversation, 'shipped', 'en', $this->mixedComponents()),
            'values' => [
                'header' => ['1' => 'A-17'],
                'body'   => ['1' => 'Anna'],
                'button' => ['1' => 'a b/c'],
            ],
        ]);

        $response->assertRedirect(route('conversations.view', ['id' => $conversation->id]));
        $this->assertSame(1, $this->auditThreads($conversation));
        Queue::assertPushed(SendWhatsAppTemplate::class, function ($job) {
            return $this->sentPayload($job) === [
                'name'       => 'shipped',
                'language'   => 'en',
                'components' => [
                    ['type' => 'header', 'parameters' => [['type' => 'text', 'text' => 'A-17']]],
                    ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Anna']]],
                    ['type' => 'button', 'sub_type' => 'url', 'index' => '1', 'parameters' => [['type' => 'text', 'text' => 'a%20b%2Fc']]],
                ],
            ];
        });
    }

    public function test_send_dynamic_template_positional_body_only_keeps_todays_job_shape()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.t5c');
        Queue::fake();

        $components = [['type' => 'BODY', 'text' => 'Hi {{1}}, {{2}} {{3}} {{4}} {{5}} {{6}} {{7}} {{8}} {{9}} {{10}}.']];
        $values = [];
        // Sent in reverse, so numeric order (2 before 10) is the server's doing.
        foreach (range(10, 1) as $n) {
            $values[(string) $n] = 'v' . $n;
        }

        $this->postTemplate($conversation, [
            'template_token' => $this->tokenFor($account, $conversation, 'long_positional', 'es', $components),
            'values'         => ['body' => $values],
        ]);

        $expected = ['v1', 'v2', 'v3', 'v4', 'v5', 'v6', 'v7', 'v8', 'v9', 'v10'];
        Queue::assertPushed(SendWhatsAppTemplate::class, function ($job) use ($expected) {
            return $this->jobProperty($job, 'templateId') === 'long_positional'
                && $this->jobProperty($job, 'templateLanguage') === 'es'
                && $this->jobProperty($job, 'variables') === $expected;
        });
        $this->assertSame(1, Thread::where('conversation_id', $conversation->id)
            ->where('body', '[WhatsApp template] long_positional (' . implode(', ', $expected) . ')')->count());

        // No variables at all: today's shape too, with an empty list.
        $other = $this->expiredConversation($account, 'wamid.t5c2', '34611222444');
        $this->postTemplate($other, [
            'template_token' => $this->tokenFor($account, $other, 'plain', 'en', [['type' => 'BODY', 'text' => 'Hello.']]),
        ]);
        Queue::assertPushed(SendWhatsAppTemplate::class, function ($job) {
            return $this->jobProperty($job, 'templateId') === 'plain'
                && $this->jobProperty($job, 'variables') === [];
        });
    }

    public function test_send_dynamic_template_refuses_legacy_variables_form()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.t5d');
        Queue::fake();

        $response = $this->postTemplate($conversation, [
            'template_name'     => 'marketing_promo',
            'template_language' => 'en',
            'variables'         => ['Anna', 'the invoice'],
        ]);

        $this->assertRefused($response, $conversation, 'template_picker_reload');

        foreach (['', 'abc', 'abc.def', str_repeat('a', 5000)] as $bad) {
            $response = $this->postTemplate($conversation, ['template_token' => $bad, 'values' => ['body' => ['1' => 'x']]]);
            $this->assertRefused($response, $conversation, 'template_picker_reload', 'for token ' . substr($bad, 0, 10));
        }
        $response = $this->postTemplate($conversation, ['template_token' => ['x']]);
        $this->assertRefused($response, $conversation, 'template_picker_reload', 'for an array token');
    }

    public function test_send_dynamic_template_refuses_extra_missing_or_renamed_keys()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.t5e');
        Queue::fake();
        $token = $this->tokenFor($account, $conversation, 'order_ready', 'ca', $this->namedComponents(), 'NAMED');
        $mixed = $this->tokenFor($account, $conversation, 'shipped', 'en', $this->mixedComponents());

        $cases = [
            'extra key'      => [$token, ['body' => ['first_name' => 'Anna', 'order_id' => '1', 'coupon' => 'x']]],
            'missing key'    => [$token, ['body' => ['first_name' => 'Anna']]],
            'renamed key'    => [$token, ['body' => ['first_name' => 'Anna', 'order' => '1']]],
            'wrong slot'     => [$token, ['header' => ['first_name' => 'Anna'], 'body' => ['order_id' => '1']]],
            'unknown slot'   => [$token, ['body' => ['first_name' => 'Anna', 'order_id' => '1'], 'footer' => ['1' => 'x']]],
            'no values'      => [$token, null],
            'values string'  => [$token, 'Anna'],
            'slot string'    => [$token, ['body' => 'Anna']],
            'nested value'   => [$token, ['body' => ['first_name' => ['Anna'], 'order_id' => '1']]],
            'numeric value'  => [$token, ['body' => ['first_name' => 'Anna', 'order_id' => 1]]],
            'button by key'  => [$mixed, ['header' => ['1' => 'A'], 'body' => ['1' => 'B'], 'button' => ['0' => 'c']]],
            'button missing' => [$mixed, ['header' => ['1' => 'A'], 'body' => ['1' => 'B']]],
        ];

        foreach ($cases as $what => $case) {
            $form = ['template_token' => $case[0]];
            if ($case[1] !== null) {
                $form['values'] = $case[1];
            }
            if ($what === 'numeric value') {
                // A form post only carries strings; this is the controller's
                // own check, reached by calling the route as JSON.
                $this->flushSession();
                $response = $this->actingAs($this->makeAdminUser())
                    ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
                    ->json('POST', $this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-dynamic-template'), $form);
            } else {
                $response = $this->postTemplate($conversation, $form);
            }
            $this->assertRefused($response, $conversation, 'template_picker_reload', 'for ' . $what);
        }
    }

    public function test_send_dynamic_template_refuses_a_swapped_template_name()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.t5f');
        Queue::fake();

        $token = $this->tokenFor($account, $conversation, 'order_ready', 'ca', $this->namedComponents(), 'NAMED');
        list($payload, $signature) = explode('.', $token, 2);
        $data = json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
        $data['name'] = 'expensive_marketing';
        $swapped = rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '=') . '.' . $signature;

        $response = $this->postTemplate($conversation, [
            'template_token' => $swapped,
            'template_name'  => 'expensive_marketing',
            'values'         => ['body' => ['first_name' => 'Anna', 'order_id' => '1']],
        ]);

        $this->assertRefused($response, $conversation, 'template_picker_reload');
    }

    public function test_send_dynamic_template_refuses_a_token_for_another_conversation()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.t5g');
        $other        = $this->expiredConversation($account, 'wamid.t5g2', '34611222444');
        $this->assertNotEquals($conversation->id, $other->id);
        Queue::fake();

        $response = $this->postTemplate($conversation, [
            'template_token' => $this->tokenFor($account, $other, 'order_ready', 'ca', $this->namedComponents(), 'NAMED'),
            'values'         => ['body' => ['first_name' => 'Anna', 'order_id' => '1']],
        ]);
        $this->assertRefused($response, $conversation, 'template_picker_reload');

        $response = $this->postTemplate($conversation, [
            'template_token' => TemplateShapeToken::issue($account->id + 1, $conversation->id, 'order_ready', 'ca',
                TemplateParameters::shape(TemplateParameters::describe($this->namedComponents(), 'NAMED'))),
            'values'         => ['body' => ['first_name' => 'Anna', 'order_id' => '1']],
        ]);
        $this->assertRefused($response, $conversation, 'template_picker_reload', 'for another account');
    }

    public function test_send_dynamic_template_refuses_a_blocked_shape()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.t5h');
        Queue::fake();

        $response = $this->postTemplate($conversation, [
            'template_token' => $this->tokenFor($account, $conversation, 'with_image', 'en', [
                ['type' => 'HEADER', 'format' => 'IMAGE'],
                ['type' => 'BODY', 'text' => 'Hello.'],
            ]),
        ]);

        $this->assertRefused($response, $conversation, 'template_not_configured');
    }

    public function test_send_dynamic_template_refuses_blank_values()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.t5i');
        Queue::fake();
        $token = $this->tokenFor($account, $conversation, 'order_ready', 'ca', $this->namedComponents(), 'NAMED');

        foreach (['', '   ', "\t"] as $blank) {
            $response = $this->postTemplate($conversation, [
                'template_token' => $token,
                'values'         => ['body' => ['first_name' => 'Anna', 'order_id' => $blank]],
            ]);
            $this->assertRefused($response, $conversation, 'template_value_missing', 'for ' . json_encode($blank));
        }
    }

    public function test_send_dynamic_template_refuses_long_and_control_values()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.t5j');
        Queue::fake();
        $named = $this->tokenFor($account, $conversation, 'order_ready', 'ca', $this->namedComponents(), 'NAMED');
        $mixed = $this->tokenFor($account, $conversation, 'shipped', 'en', $this->mixedComponents());

        // The header text 'Order {{1}}' leaves 60 - 6 = 54 characters for the value.
        $long    = 'The value for {{first_name}} is too long: at most 500 characters.';
        $control = "The value for {{first_name}} has characters that can't be sent, such as tabs, line breaks or more than four spaces in a row.";
        $cases = [
            'body too long'   => [$named, ['body' => ['first_name' => str_repeat('a', 501), 'order_id' => '1']], $long],
            'line break'      => [$named, ['body' => ['first_name' => "An\nna", 'order_id' => '1']], $control],
            'tab inside'      => [$named, ['body' => ['first_name' => "An\tna", 'order_id' => '1']], $control],
            'five spaces'     => [$named, ['body' => ['first_name' => 'An     na', 'order_id' => '1']], $control],
            'line separator'  => [$named, ['body' => ['first_name' => "An\u{2028}na", 'order_id' => '1']], $control],
            'invalid utf-8'   => [$named, ['body' => ['first_name' => "An\xC3na", 'order_id' => '1']], $control],
            'header too long' => [$mixed, ['header' => ['1' => str_repeat('h', 55)], 'body' => ['1' => 'B'], 'button' => ['1' => 'c']],
                'The value for {{1}} is too long: at most 54 characters.'],
        ];

        foreach ($cases as $what => $case) {
            $response = $this->postTemplate($conversation, ['template_token' => $case[0], 'values' => $case[1]]);
            $this->assertRefusedWith($response, $conversation, $case[2], 'for ' . $what);
        }

        // The control: the longest header value the signed shape allows goes through.
        $response = $this->postTemplate($conversation, ['template_token' => $mixed,
            'values' => ['header' => ['1' => str_repeat('h', 54)], 'body' => ['1' => 'B'], 'button' => ['1' => 'c']]]);
        $response->assertRedirect(route('conversations.view', ['id' => $conversation->id]));
        Queue::assertPushed(SendWhatsAppTemplate::class, 1);
    }

    /**
     * The audit note is a thread body, rendered as HTML for every agent who
     * opens the conversation. The purifier stops scripts but keeps an <img>,
     * so a value would load a remote image for each of them. The values are
     * escaped; the idempotency guard still sees the note.
     */
    public function test_template_values_are_escaped_in_the_audit_note()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.t5l');
        Queue::fake();
        $token = $this->tokenFor($account, $conversation, 'order_ready', 'ca', $this->namedComponents(), 'NAMED');
        $form  = [
            'template_token' => $token,
            'values'         => ['body' => ['first_name' => '<img src="https://x.example/p.gif">', 'order_id' => '1']],
        ];

        $this->postTemplate($conversation, $form);

        $body = Thread::where('conversation_id', $conversation->id)->where('body', 'like', '[WhatsApp template]%')->value('body');
        $this->assertNotNull($body);
        $this->assertStringContainsString('&lt;img', $body);
        $this->assertStringNotContainsString('<img', $body);

        // The value still reaches Meta as typed: escaping is for the note only.
        Queue::assertPushed(SendWhatsAppTemplate::class, function ($job) {
            return $this->sentPayload($job)['components'][0]['parameters'][0]['text'] === '<img src="https://x.example/p.gif">';
        });

        // A second send within 60 seconds is still caught by the guard.
        $response = $this->postTemplate($conversation, $form);
        $response->assertSessionHasErrors(['send_template' => __('metawhatsapp::metawhatsapp.template_already_sent')]);
        Queue::assertPushed(SendWhatsAppTemplate::class, 1);
    }

    /**
     * End to end without the network: the form goes through the route, the
     * job the controller queued runs against a client that only records the
     * payload, and that payload is what Meta's named-parameter example asks
     * for (templates_overview.md:96-124 in the 2026-11-22 copy).
     */
    public function test_named_template_payload_meta_receives_through_the_route()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.t5k');
        Queue::fake();

        $this->postTemplate($conversation, [
            'template_token' => $this->tokenFor($account, $conversation, 'order_ready', 'ca', $this->namedComponents(), 'NAMED'),
            'values'         => ['body' => ['first_name' => 'Anna', 'order_id' => '4711']],
        ]);

        $jobs = Queue::pushed(SendWhatsAppTemplate::class);
        $this->assertCount(1, $jobs);

        $capture = new \stdClass();
        $this->bindCapturingClient($capture);
        $jobs->first()->handle();

        $this->assertSame(1, $capture->calls);
        $this->assertSame([
            'messaging_product' => 'whatsapp',
            'recipient_type'    => 'individual',
            'to'                => '+34611222333',
            'type'              => 'template',
            'template'          => [
                'name'       => 'order_ready',
                'language'   => ['code' => 'ca'],
                'components' => [['type' => 'body', 'parameters' => [
                    ['type' => 'text', 'parameter_name' => 'first_name', 'text' => 'Anna'],
                    ['type' => 'text', 'parameter_name' => 'order_id', 'text' => '4711'],
                ]]],
            ],
        ], $capture->payload);
    }

    /**
     * A named template with no parameters (asked for on #83). It goes out
     * with no `components` at all: an empty body component would be a
     * parameter count Meta did not ask for.
     */
    public function test_named_template_without_parameters_sends_no_components()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.t5n');
        Queue::fake();

        $this->postTemplate($conversation, [
            'template_token' => $this->tokenFor($account, $conversation, 'thanks_plain', 'ca',
                [['type' => 'BODY', 'text' => 'Thank you for your order.']], 'NAMED'),
        ]);

        $jobs = Queue::pushed(SendWhatsAppTemplate::class);
        $this->assertCount(1, $jobs);

        $capture = new \stdClass();
        $this->bindCapturingClient($capture);
        $jobs->first()->handle();

        $this->assertSame(1, $capture->calls);
        $this->assertSame([
            'name'     => 'thanks_plain',
            'language' => ['code' => 'ca'],
        ], $capture->payload['template']);
    }

    // ------------------------------------------------------------------
    // Task 6 (3.4.0): the picker shows the fields, the hints, the blocked
    // templates and the incomplete list, and caches the list
    // ------------------------------------------------------------------

    /**
     * Binds a fake client that serves $pages (see pagedClient()) and counts
     * how many times the controller asked for one. Nothing leaves the process.
     */
    protected function bindListing(\stdClass $count, array $pages, $repeatLast = false)
    {
        $count->clients = 0;
        $this->app->bind(WhatsAppApiClient::class, function ($app, $params) use ($count, $pages, $repeatLast) {
            // Binding again over a resolved abstract makes the container
            // "rebound" it with no parameters; that is not a request.
            if (!isset($params['account'])) {
                return new \stdClass();
            }
            $count->clients++;

            return $this->pagedClient($params['account'], $pages, new \stdClass(), $repeatLast);
        });
    }

    protected function listingRow(string $name, array $components, array $extra = [])
    {
        return array_merge(['name' => $name, 'language' => 'en', 'status' => 'APPROVED', 'category' => 'UTILITY',
            'components' => $components], $extra);
    }

    protected function openPicker(Conversation $conversation, string $query = '')
    {
        $response = $this->actingAs($this->makeAdminUser())
            ->get($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/templates' . $query));
        $response->assertStatus(200);

        return $response->getContent();
    }

    protected function pickerConversation(WhatsAppAccount $account, string $wamid = 'wamid.p6a')
    {
        return $this->expiredConversation($account, $wamid);
    }

    public function test_picker_labels_named_fields()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->pickerConversation($account);
        $count        = new \stdClass();
        $this->bindListing($count, [$this->pageWith([
            $this->listingRow('order_ready', $this->namedComponents(), ['parameter_format' => 'NAMED']),
            $this->listingRow('plain_two', [['type' => 'BODY', 'text' => 'Hi {{1}} and {{2}}']]),
        ], null, null)]);

        $html = $this->openPicker($conversation);

        $this->assertStringContainsString('name="values[body][first_name]"', $html);
        $this->assertStringContainsString('name="values[body][order_id]"', $html);
        $this->assertStringContainsString('<label>first_name</label>', $html);
        $this->assertStringContainsString('<label>order_id</label>', $html);
        $this->assertStringContainsString('name="values[body][1]"', $html);
        $this->assertStringContainsString('name="values[body][2]"', $html);
        $this->assertStringContainsString('<label>' . e(__('metawhatsapp::metawhatsapp.template_variable_label', ['n' => 2])) . '</label>', $html);
        $this->assertStringNotContainsString('name="variables[]"', $html);
    }

    public function test_picker_header_and_button_fields_have_their_names()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->pickerConversation($account);
        $count        = new \stdClass();
        $this->bindListing($count, [$this->pageWith([
            $this->listingRow('shipped', $this->mixedComponents()),
        ], null, null)]);

        $html = $this->openPicker($conversation);

        $this->assertStringContainsString('name="values[header][1]"', $html);
        $this->assertStringContainsString('name="values[body][1]"', $html);
        $this->assertStringContainsString('name="values[button][1]"', $html);
        $this->assertStringContainsString('<label>' . e(__('metawhatsapp::metawhatsapp.template_field_header')) . '</label>', $html);
        $this->assertStringContainsString('<label>' . e(__('metawhatsapp::metawhatsapp.template_field_button', ['text' => 'Track'])) . '</label>', $html);
        $this->assertSame(3, preg_match_all('/<input type="text"[^>]*\brequired\b[^>]*maxlength="\d+"/', $html));
        $this->assertStringContainsString('<strong>Order {{1}}</strong>', $html);
        $this->assertStringContainsString('name="template_token"', $html);
    }

    public function test_picker_shows_blocked_templates_without_a_form()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->pickerConversation($account);
        $count        = new \stdClass();
        $this->bindListing($count, [$this->pageWith([
            $this->listingRow('with_image', [
                ['type' => 'HEADER', 'format' => 'IMAGE'],
                ['type' => 'BODY', 'text' => 'IMAGE_BODY_TEXT'],
            ]),
            $this->listingRow('mixed_markers', [['type' => 'BODY', 'text' => 'MIXED_BODY {{1}} {{name}}']]),
            $this->listingRow('has_carousel', [
                ['type' => 'BODY', 'text' => 'CAROUSEL_BODY'],
                ['type' => 'CAROUSEL', 'cards' => []],
            ]),
        ], null, null)]);

        $html = $this->openPicker($conversation);

        foreach (['IMAGE_BODY_TEXT', 'MIXED_BODY', 'CAROUSEL_BODY'] as $body) {
            $this->assertStringContainsString($body, $html);
        }
        $this->assertStringContainsString('<p class="text-muted">' . e(__('metawhatsapp::metawhatsapp.template_blocked_media', [
            'media' => __('metawhatsapp::metawhatsapp.template_media_image'),
        ])) . '</p>', $html);
        $this->assertStringContainsString(e(__('metawhatsapp::metawhatsapp.template_blocked_variables')), $html);
        $this->assertStringContainsString(e(__('metawhatsapp::metawhatsapp.template_blocked_part', ['part' => __('metawhatsapp::metawhatsapp.template_part_carousel')])), $html);
        $this->assertStringNotContainsString('send-dynamic-template', $html);
        $this->assertStringNotContainsString('name="values[', $html);
        $this->assertStringNotContainsString('template_token', $html);
    }

    protected function blockedPartHtml(array $components, $user = null, string $locale = 'en')
    {
        $account      = $this->createTestAccount();
        $conversation = $this->pickerConversation($account);
        $count        = new \stdClass();
        $this->bindListing($count, [$this->pageWith([$this->listingRow('blocked_one', $components)], null, null)]);

        $previous = app()->getLocale();
        app()->setLocale($locale);
        try {
            $response = $this->actingAs($user ?: $this->makeAdminUser())
                ->get($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/templates'));
            $response->assertStatus(200);

            return [$response->getContent(), $account];
        } finally {
            app()->setLocale($previous);
        }
    }

    public function test_a_blocked_part_is_named_in_the_agents_words()
    {
        list($html) = $this->blockedPartHtml([
            ['type' => 'BODY', 'text' => 'CAROUSEL_BODY'],
            ['type' => 'CAROUSEL', 'cards' => []],
        ]);

        $this->assertStringContainsString("This template has a carousel, which can't be sent from here yet.", str_replace('&#039;', "'", $html));
        $this->assertStringNotContainsString('template_part_', $html);
    }

    public function test_an_unknown_part_gets_the_sentence_without_a_name()
    {
        $sentence = "This template has a part that can't be sent from here yet.";

        list($html) = $this->blockedPartHtml([
            ['type' => 'BODY', 'text' => 'X_BODY'],
            ['type' => 'SOMETHING_NEW'],
        ]);
        $this->assertStringContainsString($sentence, str_replace('&#039;', "'", $html));

        list($html) = $this->blockedPartHtml([
            ['type' => 'BODY', 'text' => 'X_BODY'],
            ['type' => ''],
        ]);
        $this->assertStringContainsString($sentence, str_replace('&#039;', "'", $html));
        $this->assertStringNotContainsString('template_blocked_part', $html);
    }

    public function test_the_raw_part_name_is_in_a_title_for_administrators_only()
    {
        $components = [['type' => 'BODY', 'text' => 'X_BODY'], ['type' => 'CAROUSEL', 'cards' => []]];

        list($html) = $this->blockedPartHtml($components);
        $this->assertStringContainsString('title="carousel"', $html);

        $agent = factory(User::class)->create(['role' => User::ROLE_USER]);
        $account = $this->createTestAccount();
        $account->mailbox->users()->attach($agent->id);
        $conversation = $this->pickerConversation($account, 'wamid.p4b');
        $count = new \stdClass();
        $this->bindListing($count, [$this->pageWith([$this->listingRow('blocked_one', $components)], null, null)]);
        $response = $this->actingAs($agent)
            ->get($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/templates'));
        $response->assertStatus(200);
        $this->assertStringContainsString('X_BODY', $response->getContent());
        $this->assertStringNotContainsString('title="carousel"', $response->getContent());
    }

    public function test_a_dutch_agent_sees_the_english_part_name()
    {
        list($html) = $this->blockedPartHtml([
            ['type' => 'BODY', 'text' => 'X_BODY'],
            ['type' => 'CAROUSEL', 'cards' => []],
        ], null, 'nl');

        $this->assertStringContainsString('a carousel', $html);
        $this->assertStringNotContainsString('template_part_', $html);
        $this->assertStringNotContainsString('template_blocked_part', $html);
    }

    public function test_picker_warns_with_pages_read_when_incomplete()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->pickerConversation($account);

        // The reading limit: ten pages, each with a next one.
        $pages = [];
        for ($i = 0; $i < 12; $i++) {
            $pages[] = $this->pageWith([$this->approvedRow('t' . $i)], 'CUR' . $i);
        }
        $count = new \stdClass();
        $this->bindListing($count, $pages);
        $html = $this->openPicker($conversation);
        $this->assertStringContainsString('alert alert-warning', $html);
        $this->assertStringContainsString(e(__('metawhatsapp::metawhatsapp.templates_picker_incomplete_ceiling', ['pages' => 10, 'count' => 10])), $html);

        // Meta stops answering on the third page.
        \Cache::flush();
        $count = new \stdClass();
        $this->bindListing($count, [
            $this->pageWith([$this->approvedRow('a')], 'C1'),
            $this->pageWith([$this->approvedRow('b')], 'C2'),
            ['ok' => false, 'body' => '', 'http_status' => 500, 'error_code' => null, 'error_message' => 'boom', 'transient' => true],
        ]);
        $html = $this->openPicker($conversation);
        $this->assertStringContainsString('alert alert-warning', $html);
        $this->assertStringContainsString(e(__('metawhatsapp::metawhatsapp.templates_picker_incomplete_error', ['pages' => 2, 'count' => 2])), $html);

        // A complete list shows no warning.
        \Cache::flush();
        $this->bindListing($count, [$this->pageWith([$this->approvedRow('a')], null, null)]);
        $this->assertStringNotContainsString('alert alert-warning', $this->openPicker($conversation));
    }

    public function test_picker_caches_for_the_account_and_refresh_bypasses_it()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->pickerConversation($account);
        $count        = new \stdClass();
        $this->bindListing($count, [$this->pageWith([$this->approvedRow('one')], null, null)]);

        $this->openPicker($conversation);
        $this->openPicker($conversation);
        $this->assertSame(1, $count->clients, 'the second open should be served from the cache');

        $html = $this->openPicker($conversation, '?refresh=1');
        $this->assertSame(2, $count->clients, 'refresh=1 should ask Meta again');
        $this->assertStringContainsString('?refresh=1', $html);
        $this->assertStringContainsString(e(__('metawhatsapp::metawhatsapp.templates_picker_refresh')), $html);

        // refresh rewrote the entry, so the next plain open is cached again.
        $this->openPicker($conversation);
        $this->assertSame(2, $count->clients);

        // Other credentials, another entry.
        $account->waba_id = 'another-waba';
        $account->save();
        $this->openPicker($conversation);
        $this->assertSame(3, $count->clients);
    }

    public function test_picker_does_not_cache_incomplete_or_failed_lists()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->pickerConversation($account);

        $count = new \stdClass();
        $this->bindListing($count, [
            $this->pageWith([$this->approvedRow('a')], 'C1'),
            ['ok' => false, 'body' => '', 'http_status' => 500, 'error_code' => null, 'error_message' => 'boom', 'transient' => true],
        ]);
        $this->openPicker($conversation);
        $this->openPicker($conversation);
        $this->assertSame(2, $count->clients, 'an incomplete list must not be cached');

        $count = new \stdClass();
        $this->bindListing($count, [['ok' => false, 'body' => '', 'http_status' => 500, 'error_code' => null, 'error_message' => 'boom', 'transient' => true]]);
        $this->openPicker($conversation);
        $this->openPicker($conversation);
        $this->assertSame(2, $count->clients, 'a failed list must not be cached');
    }

    protected function pickerCacheKey(WhatsAppAccount $account): string
    {
        return 'metawhatsapp:templates:' . $account->id . ':' . sha1($account->waba_id . '|' . $account->readAccessToken());
    }

    public function test_picker_cache_holds_no_secrets_and_no_signed_tokens()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->pickerConversation($account);
        $count        = new \stdClass();
        $this->bindListing($count, [$this->pageWith([
            $this->listingRow('shipped', $this->mixedComponents()),
        ], null, null)]);

        $html = $this->openPicker($conversation);
        $this->assertStringContainsString('name="template_token"', $html, 'the page itself does carry a token');

        $cached = \Cache::get($this->pickerCacheKey($account));
        $this->assertNotNull($cached, 'the list was not cached under the documented key');
        $this->assertTrue($cached['ok']);
        $json = json_encode($cached);

        $key = (string) config('app.key');
        $this->assertNotSame('', $key);
        $secrets = [
            $account->readAccessToken(), sha1($account->readAccessToken()),
            sha1($account->waba_id . '|' . $account->readAccessToken()),
            $key, preg_replace('/^base64:/', '', $key),
            'shape_token', 'template_token',
        ];
        foreach ($secrets as $secret) {
            $this->assertFalse(strpos($json, $secret), 'the cache holds ' . substr($secret, 0, 12));
        }
        // What the owner decided it may hold: the button label.
        $this->assertNotFalse(strpos($json, 'Track'));
    }

    public function test_picker_cached_render_keeps_hints_and_button_labels()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->pickerConversation($account);
        $count        = new \stdClass();
        $components   = [
            ['type' => 'BODY', 'text' => 'Hi {{1}}', 'example' => ['body_text' => [['HINT_NAME']]]],
            ['type' => 'BUTTONS', 'buttons' => [
                ['type' => 'URL', 'text' => 'Track it', 'url' => 'https://shop.test/{{1}}', 'example' => ['HINT_CODE']],
            ]],
        ];
        $this->bindListing($count, [$this->pageWith([$this->listingRow('hints', $components)], null, null)]);

        $this->openPicker($conversation);
        $html = $this->openPicker($conversation);

        $this->assertSame(1, $count->clients, 'the second render was not served from the cache');
        $this->assertStringContainsString('placeholder="HINT_NAME"', $html);
        $this->assertStringContainsString('placeholder="HINT_CODE"', $html);
        $this->assertStringContainsString(e(__('metawhatsapp::metawhatsapp.template_field_button', ['text' => 'Track it'])), $html);
    }

    /**
     * Meta's examples are hints for the screen. They may appear in a
     * placeholder and nowhere else: not in a value, not in the signed token,
     * not in what is finally sent to Meta.
     */
    public function test_meta_examples_never_reach_value_token_or_payload()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->pickerConversation($account);
        $count        = new \stdClass();
        $components   = [
            ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Order {{1}}', 'example' => ['header_text' => ['EXAMPLE_SENTINEL_1']]],
            ['type' => 'BODY', 'text' => 'Hi {{1}}, {{2}}.', 'example' => ['body_text' => [['EXAMPLE_SENTINEL_2', 'EXAMPLE_SENTINEL_3']]]],
            ['type' => 'BUTTONS', 'buttons' => [
                ['type' => 'URL', 'text' => 'Track', 'url' => 'https://shop.test/{{1}}', 'example' => ['EXAMPLE_SENTINEL_4']],
            ]],
        ];
        $named = [
            ['type' => 'BODY', 'text' => 'Hi {{who}}.', 'example' => ['body_text_named_params' => [['param_name' => 'who', 'example' => 'EXAMPLE_SENTINEL_5']]]],
        ];
        $this->bindListing($count, [$this->pageWith([
            $this->listingRow('mixed', $components),
            $this->listingRow('named_one', $named, ['parameter_format' => 'NAMED']),
        ], null, null)]);

        $html = $this->openPicker($conversation);

        $total  = substr_count($html, 'EXAMPLE_SENTINEL_');
        $inside = preg_match_all('/placeholder="[^"]*EXAMPLE_SENTINEL_\d+[^"]*"/', $html);
        $this->assertSame(5, $total, 'every example should be shown as a hint');
        $this->assertSame($total, $inside, 'an example appears outside a placeholder');

        preg_match_all('/\bvalue="([^"]*)"/', $html, $values);
        foreach ($values[1] as $value) {
            $this->assertFalse(strpos($value, 'EXAMPLE_SENTINEL'), 'an example reached a value attribute');
        }

        preg_match_all('/name="template_token" value="([^"]+)"/', $html, $tokens);
        $this->assertCount(2, $tokens[1]);
        foreach ($tokens[1] as $token) {
            list($payload) = explode('.', $token);
            $decoded = base64_decode(strtr($payload, '-_', '+/'), true);
            $this->assertNotFalse($decoded);
            $this->assertNotNull(json_decode($decoded, true));
            $this->assertFalse(strpos($decoded, 'EXAMPLE_SENTINEL'), 'an example reached the signed token');
        }

        Queue::fake();
        $this->postTemplate($conversation, [
            'template_token' => $tokens[1][0],
            'values' => ['header' => ['1' => 'A-17'], 'body' => ['1' => 'Anna', '2' => 'soon'], 'button' => ['0' => 'abc']],
        ]);
        $jobs = Queue::pushed(SendWhatsAppTemplate::class);
        $this->assertCount(1, $jobs);

        $capture = new \stdClass();
        $this->app->bind(WhatsAppApiClient::class, function ($app, $params) use ($capture) {
            // Re-binding over the picker's fake makes the container rebound
            // it with no parameters; that is not a send.
            return isset($params['account']) ? $this->capturingClient($params['account'], $capture) : new \stdClass();
        });
        $jobs->first()->handle();

        $this->assertSame(1, $capture->calls);
        $this->assertFalse(strpos(json_encode($capture->payload), 'EXAMPLE_SENTINEL'), 'an example reached the payload');
        $this->assertNotFalse(strpos(json_encode($capture->payload), 'Anna'));
    }

    // ------------------------------------------------------------------
    // Whole-branch review fixes (3.4.0)
    // ------------------------------------------------------------------

    public function test_picker_renders_a_url_button_without_a_label()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->pickerConversation($account, 'wamid.p7a');
        $count        = new \stdClass();
        $this->bindListing($count, [$this->pageWith([
            $this->listingRow('no_label', [
                ['type' => 'BODY', 'text' => 'Hi'],
                ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'url' => 'https://shop.test/track/{{1}}']]],
            ]),
        ], null, null)]);

        $html = $this->openPicker($conversation);

        $this->assertStringContainsString('name="values[button][0]"', $html);
        $this->assertStringContainsString('<label>' . e(__('metawhatsapp::metawhatsapp.template_field_button', ['text' => ''])) . '</label>', $html);
    }

    public function test_static_send_template_escapes_the_admin_written_label()
    {
        Queue::fake();
        $account            = $this->createTestAccount();
        $account->templates = [[
            'id' => 'recover_en', 'language' => 'en', 'display_name' => 'Continue',
            'recovery_text' => '<img src="https://x/p.gif">',
        ]];
        $account->save();
        $conversation = $this->expiredConversation($account, 'wamid.st1');
        $this->flushSession();

        $this->actingAs($this->makeAdminUser())
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-template'));

        $thread = Thread::where('conversation_id', $conversation->id)->where('body', 'like', '[WhatsApp template]%')->first();
        $this->assertNotNull($thread);
        $this->assertStringContainsString('&lt;img', $thread->body);
        $this->assertStringNotContainsString('<img', $thread->body);
    }

    // ------------------------------------------------------------------
    // #86: the send-once handler is a script, not an inline attribute
    // ------------------------------------------------------------------

    public function test_the_picker_form_marks_itself_for_send_once_and_has_no_inline_handler()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->pickerConversation($account, 'wamid.so1');
        $count        = new \stdClass();
        $this->bindListing($count, [$this->pageWith([$this->approvedRow('one')], null, null)]);

        $html = $this->openPicker($conversation);

        $this->assertStringContainsString('data-metawhatsapp-send-once', $html);
        $this->assertStringNotContainsString('onsubmit', $html);
    }

    public function test_the_banner_forms_mark_themselves_for_send_once_and_have_no_inline_handler()
    {
        $account            = $this->createTestAccount();
        $account->templates = [['id' => 'recover_en', 'language' => 'en', 'display_name' => 'Continue']];
        $account->save();

        $conversation     = new Conversation();
        $conversation->id = 999997;

        $html = \View::make('metawhatsapp::partials/window_banner', [
            'conversation' => $conversation,
            'account'      => $account,
            'phone'        => '+34611222333',
        ])->render();

        $this->assertStringContainsString('/send-template', $html);
        $this->assertStringContainsString('data-metawhatsapp-send-once', $html);
        $this->assertStringNotContainsString('onsubmit', $html);
    }

    /**
     * The layout bundles the scripts into one hashed file, so the page's HTML
     * cannot name them. A listener after ours records what the filter was
     * handed while the page renders.
     */
    protected function scriptsHandedToTheLayout(string $path): array
    {
        $seen = [];
        \Eventy::addFilter('javascripts', function ($scripts) use (&$seen) {
            $seen = $scripts;

            return $scripts;
        }, 1000, 1);

        $this->actingAs($this->makeAdminUser())->get($this->url($path))->assertStatus(200);

        return $seen;
    }

    public function test_send_once_script_is_loaded_on_the_picker_page()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->pickerConversation($account, 'wamid.so3');
        $count        = new \stdClass();
        $this->bindListing($count, [$this->pageWith([$this->approvedRow('one')], null, null)]);

        $scripts = $this->scriptsHandedToTheLayout('/meta-whatsapp/conversation/' . $conversation->id . '/templates');

        $this->assertNotEmpty(preg_grep('#/js/send-once\.js$#', $scripts), 'the picker page does not load send-once.js');
    }

    public function test_send_once_script_is_loaded_on_the_conversation_page()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->pickerConversation($account, 'wamid.so4');

        $scripts = $this->scriptsHandedToTheLayout('/conversation/' . $conversation->id . '?folder_id=' . $conversation->folder_id);

        $this->assertNotEmpty(preg_grep('#/js/send-once\.js$#', $scripts), 'the conversation page does not load send-once.js');
    }

    // ------------------------------------------------------------------
    // #87: unreadable credentials explain themselves instead of a 500
    // ------------------------------------------------------------------

    public function test_picker_explains_unreadable_credentials_without_calling_meta_or_caching()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->pickerConversation($account, 'wamid.cu1');
        $count        = new \stdClass();
        $this->bindListing($count, [$this->pageWith([$this->approvedRow('one')], null, null)]);

        // Valid ciphertext for another key: what is left after APP_KEY changes.
        $account->access_token = base64_encode(json_encode([
            'iv'    => base64_encode(random_bytes(16)),
            'value' => base64_encode(random_bytes(32)),
            'mac'   => str_repeat('a', 64),
        ]));
        $account->save();

        $html = $this->openPicker($conversation);

        $this->assertStringContainsString(e(__('metawhatsapp::metawhatsapp.templates_picker_credentials_unreadable')), $html);
        $this->assertStringContainsString('alert-danger', $html);
        $this->assertSame(0, $count->clients, 'no client may be built, so Meta is not called');
        $this->assertStringNotContainsString('name="template_token"', $html);

        $this->assertSame(
            'The credentials for this channel can\'t be read. Re-enter the token and secret in the channel settings.',
            __('metawhatsapp::metawhatsapp.templates_picker_credentials_unreadable')
        );
    }

    /** MarkoD, #85, 2026-12-03, read with GET message_templates. */
    protected function managerNamedComponents(): array
    {
        return [
            ['type'=>'HEADER','format'=>'TEXT','text'=>'Appointment on {{appointment_date}}','example'=>['header_text_named_params'=>[['param_name'=>'appointment_date','example'=>'12 December 2026']]]],
            ['type'=>'BODY','text'=>'Hello {{patient_name}}, we have received your appointment request. You can check its status using the button below.','example'=>['body_text_named_params'=>[['param_name'=>'patient_name','example'=>'Eva']]]],
            ['type'=>'BUTTONS','buttons'=>[['type'=>'URL','text'=>'Check status','url'=>'https://www.example.com/status/{{1}}','example'=>['https://www.example.com/status/A1B2C3']]]],
        ];
    }

    public function test_manager_named_template_gets_a_form_in_the_picker()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->pickerConversation($account);
        $count        = new \stdClass();
        $this->bindListing($count, [$this->pageWith([
            $this->listingRow('appointment_approval_v1', $this->managerNamedComponents(), ['parameter_format' => 'NAMED']),
        ], null, null)]);

        $html = $this->openPicker($conversation);

        $this->assertStringContainsString('name="values[header][appointment_date]"', $html);
        $this->assertStringContainsString('name="values[body][patient_name]"', $html);
        $this->assertStringContainsString('name="values[button][0]"', $html);
        $this->assertStringContainsString('template_token', $html);
    }

    /**
     * Send A was accepted (HTTP 200). Send E, the header without
     * parameter_name, was refused with "(#100) Invalid parameter", details
     * "Parameter name is missing or empty". Only the text of this template is
     * known here, not the GET row.
     */
    public function test_manager_named_template_send_a_through_the_route()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.m3a');
        Queue::fake();
        $components = [
            ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Appointment on {{appointment_date}}'],
            ['type' => 'BODY', 'text' => 'Hello {{patient_name}}, your request {{request_id}} has been received.'],
            ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Check', 'url' => 'https://www.example.com/status/{{1}}']]],
        ];

        $this->postTemplate($conversation, [
            'template_token' => $this->tokenFor($account, $conversation, 'appointment_approval_v1', 'en', $components, 'NAMED'),
            'values'         => [
                'header' => ['appointment_date' => 'TEST-A date'],
                'body'   => ['patient_name' => 'TEST-A name', 'request_id' => 'TEST-A'],
                'button' => ['0' => 'TEST-A'],
            ],
        ]);

        $jobs = Queue::pushed(SendWhatsAppTemplate::class);
        $this->assertCount(1, $jobs);
        $this->assertSame([
            ['type'=>'header','parameters'=>[['type'=>'text','parameter_name'=>'appointment_date','text'=>'TEST-A date']]],
            ['type'=>'body','parameters'=>[['type'=>'text','parameter_name'=>'patient_name','text'=>'TEST-A name'],['type'=>'text','parameter_name'=>'request_id','text'=>'TEST-A']]],
            ['type'=>'button','sub_type'=>'url','index'=>'0','parameters'=>[['type'=>'text','text'=>'TEST-A']]],
        ], $this->sentPayload($jobs->first())['components']);
    }

    public function test_manager_positional_template_sends_todays_payload()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.m3b');
        Queue::fake();
        $components = [
            ['type'=>'HEADER','format'=>'TEXT','text'=>'Appointment on {{1}}','example'=>['header_text'=>['12 December 2026']]],
            ['type'=>'BODY','text'=>'Hello {{1}}, we have received your appointment request. You can check its status using the button below.','example'=>['body_text'=>[['Eva']]]],
            ['type'=>'BUTTONS','buttons'=>[['type'=>'URL','text'=>'Check status','url'=>'https://www.example.com/status/{{1}}','example'=>['https://www.example.com/status/A1B2C3']]]],
        ];

        $this->postTemplate($conversation, [
            'template_token' => $this->tokenFor($account, $conversation, 'appointment_approval_pos', 'en', $components, 'POSITIONAL'),
            'values'         => ['header' => ['1' => 'D'], 'body' => ['1' => 'N'], 'button' => ['0' => 'C']],
        ]);

        $jobs = Queue::pushed(SendWhatsAppTemplate::class);
        $this->assertCount(1, $jobs);
        $this->assertSame([
            ['type'=>'header','parameters'=>[['type'=>'text','text'=>'D']]],
            ['type'=>'body','parameters'=>[['type'=>'text','text'=>'N']]],
            ['type'=>'button','sub_type'=>'url','index'=>'0','parameters'=>[['type'=>'text','text'=>'C']]],
        ], $this->sentPayload($jobs->first())['components']);
    }

    public function test_manager_mix_without_parameter_format_is_sendable()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.m3c');
        $count        = new \stdClass();
        $this->bindListing($count, [$this->pageWith([
            $this->listingRow('appointment_approval_v1', $this->managerNamedComponents()),
        ], null, null)]);

        $html = $this->openPicker($conversation);
        $this->assertStringContainsString('name="values[header][appointment_date]"', $html);
        $this->assertStringContainsString('name="values[body][patient_name]"', $html);
        $this->assertStringContainsString('name="values[button][0]"', $html);

        Queue::fake();
        $this->postTemplate($conversation, [
            'template_token' => $this->tokenFor($account, $conversation, 'appointment_approval_v1', 'en', $this->managerNamedComponents(), null),
            'values'         => ['header' => ['appointment_date' => 'D'], 'body' => ['patient_name' => 'N'], 'button' => ['0' => 'C']],
        ]);

        $jobs = Queue::pushed(SendWhatsAppTemplate::class);
        $this->assertCount(1, $jobs);
        $c = $this->sentPayload($jobs->first())['components'];
        $this->assertSame('appointment_date', $c[0]['parameters'][0]['parameter_name']);
        $this->assertSame('patient_name', $c[1]['parameters'][0]['parameter_name']);
        $this->assertArrayNotHasKey('parameter_name', $c[2]['parameters'][0]);
    }
}
