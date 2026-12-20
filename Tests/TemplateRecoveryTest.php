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

class TemplateRecoveryTest extends TestCase
{
    use DatabaseTransactions;

    protected function runJob(WhatsAppAccount $account, array $payload)
    {
        (new ProcessInboundWebhook($account->id, $payload))->handle();
    }

    /**
     * Thread d'agent (tipus missatge, publicat) llest per encuar un
     * enviament outbound, sense cap fila WhatsAppMessage prèvia.
     * Còpia del helper equivalent de SendWhatsAppMessageTest.
     */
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

    /**
     * Fa un bind al contenidor de WhatsAppApiClient que substitueix només el
     * transport (postMessagePayload, extret a Task 3) per una captura del
     * payload real construït per sendTemplate()/sendText(). No es mockeja
     * la lògica de negoci del client, només la crida HTTP.
     */
    protected function bindTemplateClientStub(array $response): \stdClass
    {
        $capture = new \stdClass();
        $capture->payload = null;

        $this->app->bind(WhatsAppApiClient::class, function ($app, $params) use ($capture, $response) {
            return new class($params['account'], $capture, $response) extends WhatsAppApiClient {
                private $capture;
                private $response;

                public function __construct($account, $capture, $response)
                {
                    parent::__construct($account);
                    $this->capture  = $capture;
                    $this->response = $response;
                }

                protected function postMessagePayload(array $payload, ?string $callbackData = null): array
                {
                    $this->capture->payload = $payload;
                    return $this->response;
                }
            };
        });

        return $capture;
    }

    /**
     * Usuari admin de prova per a les proves HTTP del controlador
     * (necessari perquè la policy viewCached() del core doni pas sempre).
     */
    protected function makeAdminUser(): User
    {
        return factory(User::class)->create(['role' => User::ROLE_ADMIN]);
    }

    /**
     * Llegeix una propietat protegida d'un job encuat (Queue::fake() no
     * exposa accessors públics per a accountId/threadId/toPhone).
     */
    protected function jobProperty($job, string $name)
    {
        $prop = (new \ReflectionObject($job))->getProperty($name);
        $prop->setAccessible(true);
        return $prop->getValue($job);
    }

    public function test_el_compte_persisteix_la_configuracio_de_plantilla()
    {
        $account = $this->createTestAccount();
        $account->templates                  = [[
            'id' => 'recover_conversation', 'language' => 'es_ES',
            'display_name' => 'recover_conversation', 'recovery_text' => null,
        ]];
        $account->template_threshold_minutes = 120;
        $account->save();

        $fresh = WhatsAppAccount::find($account->id);
        $this->assertEquals('recover_conversation', $fresh->getTemplateList()[0]['id']);
        $this->assertEquals('es_ES', $fresh->getTemplateList()[0]['language']);
        $this->assertEquals(120, $fresh->template_threshold_minutes);
    }

    public function test_el_llindar_per_defecte_es_1435()
    {
        $account = $this->createTestAccount();
        $this->assertEquals(1435, WhatsAppAccount::find($account->id)->template_threshold_minutes);
    }

    public function test_finestra_expirada_sense_cap_inbound()
    {
        $account = $this->createTestAccount();
        $this->assertTrue(WhatsAppMessage::windowExpired(999999, $account));
    }

    public function test_finestra_oberta_amb_inbound_recent()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.tr1', '34611222333', 'hola'));
        $msg = WhatsAppMessage::where('wamid', 'wamid.tr1')->first();
        $this->assertFalse(WhatsAppMessage::windowExpired($msg->conversation_id, $account));
    }

    public function test_finestra_expirada_respecta_el_llindar_del_compte()
    {
        $account = $this->createTestAccount();
        $account->template_threshold_minutes = 60;
        $account->save();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.tr2', '34611222333', 'hola'));
        $msg = WhatsAppMessage::where('wamid', 'wamid.tr2')->first();
        // Envelleix el missatge 2 hores: supera el llindar de 60 min.
        // Both columns, because the window clock reads Meta's own time first
        // and falls back to created_at (T10). Ageing created_at alone no
        // longer ages the window, which is the whole point of that fix.
        WhatsAppMessage::where('id', $msg->id)->update(['created_at' => now()->subMinutes(120), 'meta_sent_at' => now()->subMinutes(120)]);
        $this->assertTrue(WhatsAppMessage::windowExpired($msg->conversation_id, $account));
        // Amb el llindar per defecte (1435) encara seria oberta.
        $account->template_threshold_minutes = 1435;
        $account->save();
        $this->assertFalse(WhatsAppMessage::windowExpired($msg->conversation_id, $account->fresh()));
    }

    public function test_el_job_de_plantilla_envia_el_payload_template_i_desa_el_wamid()
    {
        $account = $this->createTestAccount();
        $account->templates = [[
            'id' => 'recover_conversation', 'language' => 'es_ES',
            'display_name' => 'recover_conversation', 'recovery_text' => null,
        ]];
        $account->save();
        $thread = $this->makeConversationWithThread($account, Thread::TYPE_MESSAGE, Thread::STATE_PUBLISHED);

        $capture = $this->bindTemplateClientStub([
            'ok'            => true,
            'wamid'         => 'wamid.tpl1',
            'http_status'   => 200,
            'error_code'    => null,
            'error_message' => null,
            'transient'     => false,
        ]);

        (new SendWhatsAppTemplate($account->id, $thread->id, '+34611222333'))->handle();

        // El payload real construït per sendTemplate(), capturat abans del
        // transport: confirma que el job crida sendTemplate (no sendText).
        $this->assertNotNull($capture->payload);
        $this->assertEquals('template', $capture->payload['type']);
        $this->assertEquals('recover_conversation', $capture->payload['template']['name']);
        $this->assertEquals('es_ES', $capture->payload['template']['language']['code']);
        $this->assertEquals('+34611222333', $capture->payload['to']);

        $msg = WhatsAppMessage::where('thread_id', $thread->id)->first();
        $this->assertNotNull($msg);
        $this->assertEquals('wamid.tpl1', $msg->wamid);
        $this->assertEquals(WhatsAppMessage::STATUS_SENT, $msg->status);
        $this->assertEquals(WhatsAppMessage::DIRECTION_OUTBOUND, $msg->direction);
    }

    public function test_el_job_de_plantilla_sense_config_marca_failed_i_no_crida_meta()
    {
        // Compte sense cap plantilla configurada.
        $account = $this->createTestAccount();
        $thread  = $this->makeConversationWithThread($account, Thread::TYPE_MESSAGE, Thread::STATE_PUBLISHED);

        // Stub que faria fallar el test si el job arribés a cridar el
        // transport: la manca de configuració ha d'avortar abans.
        $this->app->bind(WhatsAppApiClient::class, function ($app, $params) {
            return new class($params['account']) extends WhatsAppApiClient {
                protected function postMessagePayload(array $payload, ?string $callbackData = null): array
                {
                    throw new \RuntimeException('El client no s\'hauria d\'haver cridat sense plantilla configurada.');
                }
            };
        });

        (new SendWhatsAppTemplate($account->id, $thread->id, '+34611222333'))->handle();

        $msg = WhatsAppMessage::where('thread_id', $thread->id)->first();
        $this->assertNotNull($msg);
        $this->assertEquals('failed-thread-' . $thread->id, $msg->wamid);
        $this->assertEquals(WhatsAppMessage::STATUS_FAILED, $msg->status);
        $this->assertEquals(WhatsAppMessage::DIRECTION_OUTBOUND, $msg->direction);
    }

    // ------------------------------------------------------------------
    // Controlador: POST meta-whatsapp/conversation/{id}/send-template
    // ------------------------------------------------------------------

    public function test_post_enviament_de_plantilla_configurat_i_autoritzat_encua_job_i_crea_thread_auditoria()
    {
        $account = $this->createTestAccount();
        $account->templates = [[
            'id' => 'recover_conversation', 'language' => 'es_ES',
            'display_name' => 'recover_conversation', 'recovery_text' => null,
        ]];
        $account->save();

        $this->runJob($account, $this->inboundPayload($account, 'wamid.ctrl1', '34611222333', 'hola'));
        $msg          = WhatsAppMessage::where('wamid', 'wamid.ctrl1')->first();
        $conversation = Conversation::find($msg->conversation_id);
        // Envelleix l'inbound perquè la finestra es consideri caducada: el
        // re-check de finestra al servidor (item 2) rebutjaria l'enviament
        // amb un inbound recent.
        WhatsAppMessage::where('id', $msg->id)->update(['created_at' => now()->subDay(), 'meta_sent_at' => now()->subDay()]);

        Queue::fake();
        $admin = $this->makeAdminUser();

        $response = $this->actingAs($admin)
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-template'));

        $response->assertStatus(302);

        $thread = Thread::where('conversation_id', $conversation->id)
            ->where('body', '[WhatsApp template] recover_conversation')
            ->first();
        $this->assertNotNull($thread, 'Ha de crear el thread d\'auditoria amb el nom de la plantilla.');

        Queue::assertPushed(SendWhatsAppTemplate::class, function ($job) use ($account, $thread) {
            return $this->jobProperty($job, 'accountId') === $account->id
                && $this->jobProperty($job, 'threadId') === $thread->id
                && $this->jobProperty($job, 'toPhone') === '+34611222333';
        });
    }

    public function test_post_sense_plantilla_configurada_retorna_error_i_no_encua()
    {
        // createTestAccount() no configura cap plantilla.
        $account = $this->createTestAccount();

        $this->runJob($account, $this->inboundPayload($account, 'wamid.ctrl2', '34611222333', 'hola'));
        $msg          = WhatsAppMessage::where('wamid', 'wamid.ctrl2')->first();
        $conversation = Conversation::find($msg->conversation_id);

        Queue::fake();
        $admin = $this->makeAdminUser();

        $response = $this->actingAs($admin)
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-template'));

        $response->assertStatus(302);
        $response->assertSessionHasErrors();

        Queue::assertNotPushed(SendWhatsAppTemplate::class);
        $this->assertFalse(
            Thread::where('conversation_id', $conversation->id)
                ->where('body', 'like', '[WhatsApp template]%')
                ->exists()
        );
    }

    public function test_post_conversa_que_no_es_del_modul_retorna_404()
    {
        $account = $this->createTestAccount();
        // Thread/conversa creats sense passar mai per ProcessInboundWebhook:
        // no hi ha cap fila meta_whatsapp_messages, per tant no és "del mòdul".
        $thread = $this->makeConversationWithThread($account, Thread::TYPE_MESSAGE, Thread::STATE_PUBLISHED);

        Queue::fake();
        $admin = $this->makeAdminUser();

        $response = $this->actingAs($admin)
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post($this->url('/meta-whatsapp/conversation/' . $thread->conversation_id . '/send-template'));

        $response->assertStatus(404);
        Queue::assertNotPushed(SendWhatsAppTemplate::class);
    }

    public function test_post_sense_telefon_resoluble_retorna_error_i_no_encua()
    {
        $account = $this->createTestAccount();
        $account->templates = [[
            'id' => 'recover_conversation', 'language' => 'es_ES',
            'display_name' => 'recover_conversation', 'recovery_text' => null,
        ]];
        $account->save();

        // Changed for 3.9.0 (#75): an erased contact's row, with neither
        // contact_phone nor a BSUID; it still makes the conversation the
        // module's. Approved by Albert 2026-12-20.
        $thread = $this->makeConversationWithThread($account, Thread::TYPE_MESSAGE, Thread::STATE_PUBLISHED);
        WhatsAppMessage::create([
            'wamid'           => 'wamid.bsuid1',
            'account_id'      => $account->id,
            'conversation_id' => $thread->conversation_id,
            'contact_user_id' => null,
            'direction'       => WhatsAppMessage::DIRECTION_INBOUND,
            'status'          => WhatsAppMessage::STATUS_RECEIVED,
        ]);
        // Changed for 3.7.0 (#76): the card has no number either; approved by Albert 2026-12-05
        \App\CustomerChannel::where('customer_id', $thread->conversation->customer_id)->where('channel', WhatsAppAccount::CHANNEL)->delete();
        WhatsAppMessage::where('wamid', 'wamid.bsuid1')->update(['created_at' => now()->subDay(), 'meta_sent_at' => now()->subDay()]);
        Thread::where('id', $thread->id)->update(['created_at' => now()->subDay()]);

        Queue::fake();
        $admin = $this->makeAdminUser();

        // El helper makeConversationWithThread ja crea un thread amb body
        // '[WhatsApp template] ...': comparem recomptes, no existència.
        $threadsBefore = Thread::where('conversation_id', $thread->conversation_id)->count();

        $response = $this->actingAs($admin)
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post($this->url('/meta-whatsapp/conversation/' . $thread->conversation_id . '/send-template'));

        $response->assertStatus(302);
        $response->assertSessionHasErrors();

        Queue::assertNotPushed(SendWhatsAppTemplate::class);
        $this->assertEquals(
            $threadsBefore,
            Thread::where('conversation_id', $thread->conversation_id)->count(),
            'No ha de crear cap thread d\'auditoria nou sense telèfon resoluble.'
        );
    }

    /**
     * The stale-banner case, walked through the real HTTP door rather than
     * read about: the recovery banner rendered while the window was still
     * open and the customer's identity intact; an administrator answered a
     * right-of-erasure request before the agent got to click; only then
     * does the POST land. resolveModuleConversation() must find no phone
     * to resolve, the same door sendDynamicTemplate() shares.
     */
    public function test_a_stale_banner_does_not_send_after_an_erasure()
    {
        $account = $this->createTestAccount();
        $account->templates = [[
            'id' => 'recover_conversation', 'language' => 'es_ES',
            'display_name' => 'recover_conversation', 'recovery_text' => null,
        ]];
        $account->save();

        $this->runJob($account, $this->inboundPayload($account, 'wamid.erasure-template', '34611222444', 'hola'));
        $msg          = WhatsAppMessage::where('wamid', 'wamid.erasure-template')->first();
        $conversation = Conversation::find($msg->conversation_id);
        // Age the inbound so the window counts as expired (recovery banner
        // open), same as the rest of this suite.
        WhatsAppMessage::where('id', $msg->id)->update(['created_at' => now()->subDay(), 'meta_sent_at' => now()->subDay()]);

        \Modules\MetaWhatsApp\Support\PersonalDataErasure::erase('+34611222444');

        Queue::fake();
        $admin = $this->makeAdminUser();

        $threadsBefore = Thread::where('conversation_id', $conversation->id)->count();

        $response = $this->actingAs($admin)
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-template'));

        $response->assertStatus(302);
        $response->assertSessionHasErrors();

        Queue::assertNotPushed(SendWhatsAppTemplate::class);
        $this->assertEquals(
            $threadsBefore,
            Thread::where('conversation_id', $conversation->id)->count(),
            'an erased contact should not get a fresh audit thread or a queued send'
        );
    }

    public function test_post_amb_finestra_oberta_retorna_error_i_no_encua()
    {
        // Compte configurat, telèfon resoluble, però l'últim inbound és
        // recent: la finestra és oberta i el POST s'ha de rebutjar amb el
        // missatge template_window_open (re-check de finestra al servidor).
        $account = $this->createTestAccount();
        $account->templates = [[
            'id' => 'recover_conversation', 'language' => 'es_ES',
            'display_name' => 'recover_conversation', 'recovery_text' => null,
        ]];
        $account->save();

        $this->runJob($account, $this->inboundPayload($account, 'wamid.win1', '34611222333', 'hola'));
        $msg          = WhatsAppMessage::where('wamid', 'wamid.win1')->first();
        $conversation = Conversation::find($msg->conversation_id);

        Queue::fake();
        $admin = $this->makeAdminUser();

        $response = $this->actingAs($admin)
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-template'));

        $response->assertStatus(302);
        $response->assertSessionHasErrors();

        Queue::assertNotPushed(SendWhatsAppTemplate::class);
        $this->assertFalse(
            Thread::where('conversation_id', $conversation->id)
                ->where('body', 'like', '[WhatsApp template]%')
                ->exists(),
            'No ha de crear cap thread d\'auditoria si la finestra torna a estar oberta.'
        );
    }

    public function test_post_idempotent_evita_segon_enviament_en_60_segons()
    {
        // Dos POSTs consecutius amb la finestra caducada: el primer ha de
        // crear el thread d'auditoria i encuar el job; el segon (dins dels
        // 60 segons) s'ha de rebutjar sense duplicar-los.
        $account = $this->createTestAccount();
        $account->templates = [[
            'id' => 'recover_conversation', 'language' => 'es_ES',
            'display_name' => 'recover_conversation', 'recovery_text' => null,
        ]];
        $account->save();

        $this->runJob($account, $this->inboundPayload($account, 'wamid.idem1', '34611222333', 'hola'));
        $msg          = WhatsAppMessage::where('wamid', 'wamid.idem1')->first();
        $conversation = Conversation::find($msg->conversation_id);
        // Envelleix l'inbound per superar el llindar per defecte (1435 min).
        WhatsAppMessage::where('id', $msg->id)->update(['created_at' => now()->subDay(), 'meta_sent_at' => now()->subDay()]);

        Queue::fake();
        $admin = $this->makeAdminUser();

        $first = $this->actingAs($admin)
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-template'));
        $first->assertStatus(302);

        $second = $this->actingAs($admin)
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-template'));
        $second->assertStatus(302);
        $second->assertSessionHasErrors();

        $this->assertEquals(
            1,
            Thread::where('conversation_id', $conversation->id)
                ->where('body', 'like', '[WhatsApp template]%')
                ->count(),
            'Només s\'hauria de crear un thread d\'auditoria en 60 segons.'
        );
        Queue::assertPushed(SendWhatsAppTemplate::class, 1);
    }

    // ------------------------------------------------------------------
    // Multi-plantilla (issue #2, punts 2-4)
    // ------------------------------------------------------------------

    public function test_get_template_list_retorna_les_plantilles_json_quan_nhi_ha()
    {
        $account = $this->createTestAccount();
        $account->templates = [
            ['id' => 'recover_en', 'language' => 'en', 'display_name' => 'Continue (English)', 'recovery_text' => 'There is a new message'],
            ['id' => 'recover_ca', 'language' => 'ca', 'display_name' => 'Continua (Català)', 'recovery_text' => 'Tens un missatge nou'],
        ];
        $account->save();

        $list = WhatsAppAccount::find($account->id)->getTemplateList();
        $this->assertCount(2, $list);
        $this->assertEquals('recover_en', $list[0]['id']);
        $this->assertEquals('Continua (Català)', $list[1]['display_name']);
    }

    public function test_get_template_list_cau_al_parell_legacy_quan_templates_es_buit()
    {
        $account = $this->createTestAccount();
        $account->templates = [[
            'id' => 'recover_conversation', 'language' => 'es_ES',
            'display_name' => 'recover_conversation', 'recovery_text' => null,
        ]];
        $account->save();

        $list = WhatsAppAccount::find($account->id)->getTemplateList();
        $this->assertCount(1, $list);
        $this->assertEquals('recover_conversation', $list[0]['id']);
        $this->assertEquals('es_ES', $list[0]['language']);
        $this->assertEquals('recover_conversation', $list[0]['display_name']);
        $this->assertNull($list[0]['recovery_text']);
    }

    public function test_find_template_ignora_files_sense_id_o_sense_idioma()
    {
        $account = $this->createTestAccount();
        $account->templates = [
            ['id' => '', 'language' => 'en', 'display_name' => 'Buit'],
            ['id' => 'recover_en', 'language' => 'en', 'display_name' => 'Continue (English)'],
        ];
        $account->save();

        $fresh = WhatsAppAccount::find($account->id);
        $this->assertCount(1, $fresh->getTemplateList());
        $this->assertNotNull($fresh->findTemplate('recover_en', 'en'));
        $this->assertNull($fresh->findTemplate('recover_ca', 'ca'));
    }

    public function test_el_job_de_plantilla_amb_id_explicit_envia_la_plantilla_correcta()
    {
        $account = $this->createTestAccount();
        $account->templates = [
            ['id' => 'recover_en', 'language' => 'en', 'display_name' => 'Continue (English)'],
            ['id' => 'recover_ca', 'language' => 'ca', 'display_name' => 'Continua (Català)'],
        ];
        $account->save();
        $thread = $this->makeConversationWithThread($account, Thread::TYPE_MESSAGE, Thread::STATE_PUBLISHED);

        $capture = $this->bindTemplateClientStub([
            'ok' => true, 'wamid' => 'wamid.tpl2', 'http_status' => 200,
            'error_code' => null, 'error_message' => null, 'transient' => false,
        ]);

        (new SendWhatsAppTemplate($account->id, $thread->id, '+34611222333', 'recover_ca', 'ca'))->handle();

        $this->assertEquals('recover_ca', $capture->payload['template']['name']);
        $this->assertEquals('ca', $capture->payload['template']['language']['code']);
    }

    public function test_el_job_de_plantilla_amb_id_no_configurat_falla_sense_cridar_meta()
    {
        $account = $this->createTestAccount();
        $account->templates = [
            ['id' => 'recover_en', 'language' => 'en', 'display_name' => 'Continue (English)'],
        ];
        $account->save();
        $thread = $this->makeConversationWithThread($account, Thread::TYPE_MESSAGE, Thread::STATE_PUBLISHED);

        $this->app->bind(WhatsAppApiClient::class, function ($app, $params) {
            return new class($params['account']) extends WhatsAppApiClient {
                protected function postMessagePayload(array $payload, ?string $callbackData = null): array
                {
                    throw new \RuntimeException('El client no s\'hauria d\'haver cridat amb un id de plantilla desconegut.');
                }
            };
        });

        (new SendWhatsAppTemplate($account->id, $thread->id, '+34611222333', 'recover_fr', 'fr'))->handle();

        $msg = WhatsAppMessage::where('thread_id', $thread->id)->first();
        $this->assertEquals(WhatsAppMessage::STATUS_FAILED, $msg->status);
    }

    public function test_post_amb_multiples_plantilles_envia_la_triada_i_cita_el_recovery_text()
    {
        $account = $this->createTestAccount();
        $account->templates = [
            ['id' => 'recover_en', 'language' => 'en', 'display_name' => 'Continue (English)', 'recovery_text' => 'There is a new message waiting for you'],
            ['id' => 'recover_ca', 'language' => 'ca', 'display_name' => 'Continua (Català)', 'recovery_text' => 'Tens un missatge nou'],
        ];
        $account->save();

        $this->runJob($account, $this->inboundPayload($account, 'wamid.multi1', '34611222333', 'hola'));
        $msg          = WhatsAppMessage::where('wamid', 'wamid.multi1')->first();
        $conversation = Conversation::find($msg->conversation_id);
        WhatsAppMessage::where('id', $msg->id)->update(['created_at' => now()->subDay(), 'meta_sent_at' => now()->subDay()]);

        Queue::fake();
        $admin = $this->makeAdminUser();

        $response = $this->actingAs($admin)
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-template'), [
                'template_id'       => 'recover_ca',
                'template_language' => 'ca',
            ]);

        $response->assertStatus(302);

        $thread = Thread::where('conversation_id', $conversation->id)
            ->where('body', '[WhatsApp template] Tens un missatge nou')
            ->first();
        $this->assertNotNull($thread, 'El thread d\'auditoria ha de citar el recovery_text de la plantilla triada.');

        Queue::assertPushed(SendWhatsAppTemplate::class, function ($job) use ($account, $thread) {
            return $this->jobProperty($job, 'accountId') === $account->id
                && $this->jobProperty($job, 'threadId') === $thread->id
                && $this->jobProperty($job, 'templateId') === 'recover_ca'
                && $this->jobProperty($job, 'templateLanguage') === 'ca';
        });
    }

    public function test_post_amb_multiples_plantilles_sense_triar_cap_retorna_error()
    {
        $account = $this->createTestAccount();
        $account->templates = [
            ['id' => 'recover_en', 'language' => 'en', 'display_name' => 'Continue (English)'],
            ['id' => 'recover_ca', 'language' => 'ca', 'display_name' => 'Continua (Català)'],
        ];
        $account->save();

        $this->runJob($account, $this->inboundPayload($account, 'wamid.multi2', '34611222333', 'hola'));
        $msg          = WhatsAppMessage::where('wamid', 'wamid.multi2')->first();
        $conversation = Conversation::find($msg->conversation_id);
        WhatsAppMessage::where('id', $msg->id)->update(['created_at' => now()->subDay(), 'meta_sent_at' => now()->subDay()]);

        Queue::fake();
        $admin = $this->makeAdminUser();

        // Sense template_id/template_language: amb >1 plantilla configurada
        // no hi ha manera segura de triar-ne una implícitament.
        $response = $this->actingAs($admin)
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-template'));

        $response->assertStatus(302);
        $response->assertSessionHasErrors();
        Queue::assertNotPushed(SendWhatsAppTemplate::class);
    }

    public function test_banner_amb_multiples_plantilles_mostra_un_boto_per_cada_una()
    {
        $account = $this->createTestAccount();
        $account->templates = [
            ['id' => 'recover_en', 'language' => 'en', 'display_name' => 'Continue (English)'],
            ['id' => 'recover_ca', 'language' => 'ca', 'display_name' => 'Continua (Català)'],
        ];
        $account->save();

        $conversation = new Conversation();
        $conversation->id = 999998;

        $html = \View::make('metawhatsapp::partials/window_banner', [
            'conversation' => $conversation,
            'account'      => $account,
            'phone'        => '+34611222333',
        ])->render();

        $this->assertStringContainsString('Continue (English)', $html);
        $this->assertStringContainsString('Continua (Català)', $html);
        $this->assertEquals(2, substr_count($html, '/send-template'));
    }

    public function test_formulari_de_creacio_renderitza_les_5_files_de_plantilla_sense_error()
    {
        // Cobertura no existent fins ara per a la ruta de creació (GET
        // /settings/create): l'edició ja es cobreix a ConnectionPanelTest,
        // però la secció multi-plantilla nova s'ha de validar amb $account
        // null (old()/$account->templates ?? [] al mateix bloc Blade).
        $admin = $this->makeAdminUser();

        $response = $this->actingAs($admin)
            ->get($this->url('/meta-whatsapp/settings/create'));

        $response->assertStatus(200);
        // assertSee() no és utilitzable en aquesta combinació de versions
        // FreeScout/PHPUnit (TypeError intern a assertContains); es
        // comprova directament el contingut, com fan els tests del banner.
        $this->assertStringContainsString('templates[0][id]', $response->getContent());
        $this->assertStringContainsString('templates[4][id]', $response->getContent());
    }

    public function test_banner_sense_idioma_no_mostra_boto_i_mostra_no_configurat()
    {
        // Acord banner-controlador: el guard del controlador exigeix nom I
        // idioma; el banner ha de fer el mateix o mostraria un botó que
        // sempre acabaria en template_not_configured (UI sense sortida).
        $account = $this->createTestAccount();
        // Mitja parella: una ranura sense idioma no produeix cap plantilla.
        $account->templates = [[
            'id' => 'recover_conversation', 'language' => null,
            'display_name' => 'recover_conversation', 'recovery_text' => null,
        ]];
        $account->save();

        $conversation = new Conversation();
        $conversation->id = 999999;

        // Com a administrador: és qui rep l'enllaç a la configuració.
        $this->actingAs($this->makeAdminUser());
        $html = \View::make('metawhatsapp::partials/window_banner', [
            'conversation' => $conversation,
            'account'      => $account,
            'phone'        => '+34611222333',
        ])->render();

        $this->assertStringNotContainsString(
            '/send-template',
            $html,
            'Sense idioma no s\'ha de renderitzar el formulari d\'enviament.'
        );
        $this->assertStringContainsString(
            __('metawhatsapp::metawhatsapp.template_not_configured'),
            $html
        );
    }

    /**
     * Un compte inactiu no pot enviar res, però el controlador ja ha creat
     * el fil d'auditoria i ha dit a l'agent que la plantilla estava
     * encuada. Sortir en silenci deixava una conversa que aparenta un
     * enviament que no ha existit.
     *
     * The row stays on this path while the reply paths lost theirs on
     * 25 November 2026, and the asymmetry is deliberate: a reply with no row
     * is dispatched again when the channel comes back, and a template is
     * sent by an agent pressing a button, with nothing that re-sends it. See
     * OutboundGuard::refusalLeavesARow().
     */
    public function test_un_compte_inactiu_registra_la_fallida_en_lloc_de_callar()
    {
        \Log::spy();
        $account = $this->createTestAccount(['is_active' => false]);
        $thread  = $this->makeConversationWithThread($account, Thread::TYPE_MESSAGE, Thread::STATE_PUBLISHED);

        (new SendWhatsAppTemplate($account->id, $thread->id, '+34611222333'))->handle();

        $failed = WhatsAppMessage::where('thread_id', $thread->id)
            ->where('status', WhatsAppMessage::STATUS_FAILED)
            ->first();
        $this->assertNotNull($failed, 'Ha de quedar rastre de la plantilla no enviada.');
        $this->assertEquals('account_inactive', $failed->error_code);

        \Log::shouldHaveReceived('error')->withArgs(function ($message, $context = []) {
            return $message === '[MetaWhatsApp] Nothing sent: the WhatsApp channel is missing or inactive'
                && ($context['subject'] ?? null) === 'template';
        })->once();
    }

    /**
     * Issue #2: la plantilla heretada s'ha plegat dins les ranures i el
     * model ja no hi té cap fallback. Amb una ranura vàlida es fa servir
     * aquella; sense cap, no n'hi ha cap, sense mitges tintes.
     */
    public function test_una_sola_font_de_plantilles_sense_fallback()
    {
        $account = $this->createTestAccount();
        $this->assertSame([], $account->getTemplateList());

        $account->templates = [
            ['id' => 'a', 'language' => 'ca', 'display_name' => 'A', 'recovery_text' => null],
            ['id' => '',  'language' => 'ca', 'display_name' => 'B', 'recovery_text' => null],
            ['id' => 'c', 'language' => '',   'display_name' => 'C', 'recovery_text' => null],
        ];
        $account->save();

        $list = WhatsAppAccount::find($account->id)->getTemplateList();
        $this->assertCount(1, $list, 'Les files a mitges no compten com a plantilla.');
        $this->assertEquals('a', $list[0]['id']);
    }

    /**
     * Les columnes heretades ja no existeixen i no s'han de poder desar
     * per assignació massiva.
     */
    public function test_les_columnes_heretades_ja_no_hi_son()
    {
        $this->assertFalse(
            \Schema::hasColumn('meta_whatsapp_accounts', 'template_name'),
            'template_name havia de desaparèixer amb la migració (issue #2).'
        );
        $this->assertFalse(
            \Schema::hasColumn('meta_whatsapp_accounts', 'template_lang')
        );
    }

    /**
     * Les rutes de configuració del canal són només d'administrador, així
     * que el banner no pot oferir-les-hi a un agent: el portarien a un
     * 403. Un enllaç l'havia introduït jo amb l'avís de canal aturat;
     * l'altre venia de la v1.3.0 i feia el mateix des del principi.
     */
    public function test_el_banner_no_ofereix_a_un_agent_enllacos_que_no_pot_obrir()
    {
        $account = $this->createTestAccount();
        $conversation = new Conversation();
        $conversation->id = 999998;

        $this->actingAs(factory(User::class)->create(['role' => User::ROLE_USER]));

        foreach ([true, false] as $active) {
            $html = \View::make('metawhatsapp::partials/window_banner', [
                'conversation'  => $conversation,
                'account'       => $account,
                'phone'         => '+34611222333',
                'accountActive' => $active,
            ])->render();

            $this->assertStringNotContainsString(
                '/meta-whatsapp/settings/',
                $html,
                'Un agent no pot rebre cap enllaç a la configuració del canal.'
            );
        }
    }

    public function test_un_administrador_si_que_rep_lenllac_a_la_configuracio()
    {
        $account = $this->createTestAccount();
        $conversation = new Conversation();
        $conversation->id = 999997;

        $this->actingAs($this->makeAdminUser());

        $html = \View::make('metawhatsapp::partials/window_banner', [
            'conversation'  => $conversation,
            'account'       => $account,
            'phone'         => '+34611222333',
            'accountActive' => false,
        ])->render();

        $this->assertStringContainsString('/meta-whatsapp/settings/', $html);
    }

    /**
     * Punt 2 de la #2: amb plantilles configurades el selector dinàmic
     * queda per als administradors, i un agent només veu els botons.
     */
    public function test_amb_plantilles_configurades_lagent_no_veu_el_selector()
    {
        $account = $this->createTestAccount();
        $account->templates = [[
            'id' => 'recover_conversation', 'language' => 'es_ES',
            'display_name' => 'Continuar', 'recovery_text' => null,
        ]];
        $account->save();

        $conversation = new Conversation();
        $conversation->id = 999996;

        $this->actingAs(factory(User::class)->create(['role' => User::ROLE_USER]));
        $agentHtml = \View::make('metawhatsapp::partials/window_banner', [
            'conversation' => $conversation, 'account' => $account, 'phone' => '+34611222333',
        ])->render();

        $this->assertStringContainsString('/send-template', $agentHtml, 'Ha de veure els botons.');
        $this->assertStringNotContainsString('/templates', $agentHtml, 'I no el selector.');

        $this->actingAs($this->makeAdminUser());
        $adminHtml = \View::make('metawhatsapp::partials/window_banner', [
            'conversation' => $conversation, 'account' => $account, 'phone' => '+34611222333',
        ])->render();

        $this->assertStringContainsString('/templates', $adminHtml, "L'administrador sí que el conserva.");
    }
}
