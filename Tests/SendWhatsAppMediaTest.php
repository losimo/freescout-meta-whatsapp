<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Conversation;
use App\Customer;
use App\Thread;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppMedia;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Services\WhatsAppApiClient;

/**
 * Guards del job outbound de multimèdia: mateix esperit que
 * SendWhatsAppMessageTest — els camins de xarxa es verifiquen aquí amb
 * el seam apiClient() mockejat, mai contra graph.facebook.com real.
 */
class SendWhatsAppMediaTest extends TestCase
{
    use DatabaseTransactions;

    protected function makeConversationWithThreadAndAttachment(WhatsAppAccount $account, int $threadType, int $threadState, string $mime = 'image/jpeg'): array
    {
        $customer = new Customer();
        $customer->first_name = '+34611222333';
        $customer->save();
        // Real conversations only reach a reply because the customer
        // already has a contact route; without this, OutboundGuard's
        // erasure guard (hasContactRoute()) would refuse every send below.
        $customer->addChannel(WhatsAppAccount::CHANNEL, '+34611222333');

        $conversation = new Conversation();
        $conversation->type           = Conversation::TYPE_CHAT;
        $conversation->state          = Conversation::STATE_PUBLISHED;
        $conversation->subject        = 'PHPUnit';
        $conversation->mailbox_id     = $account->mailbox_id;
        $conversation->customer_id    = $customer->id;
        $conversation->customer_email = '';
        $conversation->status         = Conversation::STATUS_ACTIVE;
        $conversation->source_via     = Conversation::PERSON_CUSTOMER;
        $conversation->source_type    = Conversation::SOURCE_TYPE_API;
        $conversation->preview        = 'x';
        $conversation->save();

        $thread = new Thread();
        $thread->conversation_id    = $conversation->id;
        $thread->user_id            = 1;
        $thread->type               = $threadType;
        $thread->status             = $conversation->status;
        $thread->state              = $threadState;
        $thread->body               = '<p>resposta de prova</p>';
        $thread->source_via         = Thread::PERSON_USER;
        $thread->source_type        = Thread::SOURCE_TYPE_WEB;
        $thread->customer_id        = $customer->id;
        $thread->created_by_user_id = 1;
        $thread->save();

        $attachment = \App\Attachment::create('photo.jpg', $mime, \App\Attachment::typeNameToInt('image'), 'fake-bytes', '', false, $thread->id);

        return [$thread, $attachment];
    }

    protected function markWindowOpen(WhatsAppAccount $account, $thread)
    {
        WhatsAppMessage::create([
            'wamid'           => 'wamid.inbound-' . uniqid(),
            'account_id'      => $account->id,
            'conversation_id' => $thread->conversation_id,
            'contact_phone'   => '+34611222333',
            'direction'       => WhatsAppMessage::DIRECTION_INBOUND,
            'status'          => WhatsAppMessage::STATUS_RECEIVED,
        ]);
    }

    /**
     * Same as the text job, and for the same reason: with the channel off,
     * the attachments of this reply stay pending rather than being recorded
     * as failed, because the dispatcher skips an attachment that already has
     * a row of its own. The note is the trace issue #29 asked for.
     */
    public function test_compte_inactiu_no_envia_i_deixa_els_adjunts_pendents()
    {
        $account = $this->createTestAccount(['is_active' => false]);
        [$thread, $attachment] = $this->makeConversationWithThreadAndAttachment($account, Thread::TYPE_MESSAGE, Thread::STATE_PUBLISHED);

        (new SendWhatsAppMedia($account->id, $thread->id, '+34611222333', $attachment->id))->handle();

        $this->assertEquals(
            0,
            WhatsAppMessage::where('thread_id', $thread->id)
                ->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)
                ->count(),
            'a row here is what would stop these attachments going out once the channel is back'
        );

        $this->assertEquals(
            0,
            WhatsAppMessage::where('attachment_id', $attachment->id)
                ->where('status', WhatsAppMessage::STATUS_SENT)
                ->count()
        );
    }

    /**
     * Una resposta amb tres adjunts encua tres jobs. La nota ha de sortir
     * una vegada, no tres.
     */
    public function test_una_sola_nota_encara_que_hi_hagi_diversos_adjunts()
    {
        $account = $this->createTestAccount(['is_active' => false]);
        [$thread, $attachment] = $this->makeConversationWithThreadAndAttachment($account, Thread::TYPE_MESSAGE, Thread::STATE_PUBLISHED);

        (new SendWhatsAppMedia($account->id, $thread->id, '+34611222333', $attachment->id))->handle();
        (new SendWhatsAppMedia($account->id, $thread->id, '+34611222333', $attachment->id))->handle();

        $this->assertEquals(
            1,
            Thread::where('conversation_id', $thread->conversation_id)
                ->where('type', Thread::TYPE_NOTE)
                ->where('body', 'like', '[WhatsApp not sent]%')
                ->count()
        );
    }

    public function test_idempotencia_per_adjunt_curtcircuita_abans_del_http()
    {
        $account = $this->createTestAccount();
        [$thread, $attachment] = $this->makeConversationWithThreadAndAttachment($account, Thread::TYPE_MESSAGE, Thread::STATE_PUBLISHED);

        WhatsAppMessage::create([
            'wamid'           => 'wamid.ja-enviat-media',
            'account_id'      => $account->id,
            'conversation_id' => $thread->conversation_id,
            'thread_id'       => $thread->id,
            'attachment_id'   => $attachment->id,
            'contact_phone'   => '+34611222333',
            'direction'       => WhatsAppMessage::DIRECTION_OUTBOUND,
            'status'          => WhatsAppMessage::STATUS_SENT,
        ]);

        (new SendWhatsAppMedia($account->id, $thread->id, '+34611222333', $attachment->id))->handle();

        $this->assertEquals(1, WhatsAppMessage::where('attachment_id', $attachment->id)->count());
    }

    public function test_finestra_tancada_bloqueja_enviament_i_registra_fallada()
    {
        $account = $this->createTestAccount();
        [$thread, $attachment] = $this->makeConversationWithThreadAndAttachment($account, Thread::TYPE_MESSAGE, Thread::STATE_PUBLISHED);

        // Sense cap inbound: windowExpired() torna true.
        (new SendWhatsAppMedia($account->id, $thread->id, '+34611222333', $attachment->id))->handle();

        $failed = WhatsAppMessage::where('attachment_id', $attachment->id)
            ->where('status', WhatsAppMessage::STATUS_FAILED)
            ->first();
        $this->assertNotNull($failed);
        $this->assertEquals('window_expired', $failed->error_code);
    }

    public function test_fitxer_massa_gran_bloqueja_enviament_i_registra_fallada()
    {
        $account = $this->createTestAccount();
        [$thread, $attachment] = $this->makeConversationWithThreadAndAttachment($account, Thread::TYPE_MESSAGE, Thread::STATE_PUBLISHED);
        $this->markWindowOpen($account, $thread);

        $attachment->size = 6 * 1024 * 1024; // supera el límit de 5MB per a imatge
        $attachment->save();

        (new SendWhatsAppMedia($account->id, $thread->id, '+34611222333', $attachment->id))->handle();

        $failed = WhatsAppMessage::where('attachment_id', $attachment->id)
            ->where('status', WhatsAppMessage::STATUS_FAILED)
            ->first();
        $this->assertNotNull($failed);
        $this->assertEquals('size_exceeded', $failed->error_code);
    }

    public function test_pujada_i_enviament_correctes_creen_fila_sent()
    {
        $account = $this->createTestAccount();
        [$thread, $attachment] = $this->makeConversationWithThreadAndAttachment($account, Thread::TYPE_MESSAGE, Thread::STATE_PUBLISHED);
        $this->markWindowOpen($account, $thread);

        $fakeClient = \Mockery::mock(WhatsAppApiClient::class);
        $fakeClient->shouldReceive('uploadMedia')
            ->once()
            ->andReturn(['ok' => true, 'media_id' => 'meta-media-1', 'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false]);
        $fakeClient->shouldReceive('sendMedia')
            ->once()
            ->with('+34611222333', 'image', 'meta-media-1', 'hola', null, \Mockery::pattern('/^sending-thread-\d+-att-\d+$/'))
            ->andReturn(['ok' => true, 'wamid' => 'wamid.sent-media-1', 'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false]);
        $fakeClient->shouldReceive('markAsRead')
            ->once()
            ->andReturn(['ok' => true, 'http_status' => 200]);

        $job = \Mockery::mock(SendWhatsAppMedia::class, [$account->id, $thread->id, '+34611222333', $attachment->id, 'hola'])->makePartial();
        $job->shouldAllowMockingProtectedMethods();
        $job->shouldReceive('apiClient')->andReturn($fakeClient);
        $job->handle();

        $sent = WhatsAppMessage::where('attachment_id', $attachment->id)->first();
        $this->assertEquals(WhatsAppMessage::STATUS_SENT, $sent->status);
        $this->assertEquals('wamid.sent-media-1', $sent->wamid);
    }

    /**
     * An attachment leaves as a free-form message inside the customer
     * window, so Meta bills it as a service message like any reply.
     */
    public function test_an_outbound_attachment_is_recorded_as_a_service_message()
    {
        $account = $this->createTestAccount();
        [$thread, $attachment] = $this->makeConversationWithThreadAndAttachment($account, Thread::TYPE_MESSAGE, Thread::STATE_PUBLISHED);
        $this->markWindowOpen($account, $thread);

        $fakeClient = \Mockery::mock(WhatsAppApiClient::class);
        $fakeClient->shouldReceive('uploadMedia')
            ->andReturn(['ok' => true, 'media_id' => 'meta-media-cat', 'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false]);
        $fakeClient->shouldReceive('sendMedia')
            ->andReturn(['ok' => true, 'wamid' => 'wamid.media-category', 'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false]);
        $fakeClient->shouldReceive('markAsRead')->andReturn(['ok' => true, 'http_status' => 200]);

        $job = \Mockery::mock(SendWhatsAppMedia::class, [$account->id, $thread->id, '+34611222333', $attachment->id, 'hola'])->makePartial();
        $job->shouldAllowMockingProtectedMethods();
        $job->shouldReceive('apiClient')->andReturn($fakeClient);
        $job->handle();

        $this->assertEquals(
            WhatsAppMessage::CATEGORY_SERVICE,
            WhatsAppMessage::where('wamid', 'wamid.media-category')->value('category')
        );
    }

    public function test_marca_com_a_llegit_lultim_missatge_entrant_despres_denviar_media()
    {
        $account = $this->createTestAccount();
        [$thread, $attachment] = $this->makeConversationWithThreadAndAttachment($account, Thread::TYPE_MESSAGE, Thread::STATE_PUBLISHED);
        $this->markWindowOpen($account, $thread);

        // Missatge entrant més recent que el de markWindowOpen(): és
        // aquest, no el que obre la finestra, el que s'ha de marcar llegit.
        WhatsAppMessage::create([
            'wamid'           => 'wamid.entrant-mes-recent',
            'account_id'      => $account->id,
            'conversation_id' => $thread->conversation_id,
            'contact_phone'   => '+34611222333',
            'direction'       => WhatsAppMessage::DIRECTION_INBOUND,
            'status'          => WhatsAppMessage::STATUS_RECEIVED,
        ]);

        $fakeClient = \Mockery::mock(WhatsAppApiClient::class);
        $fakeClient->shouldReceive('uploadMedia')
            ->once()
            ->andReturn(['ok' => true, 'media_id' => 'meta-media-1', 'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false]);
        $fakeClient->shouldReceive('sendMedia')
            ->once()
            ->andReturn(['ok' => true, 'wamid' => 'wamid.sent-media-1', 'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false]);
        $fakeClient->shouldReceive('markAsRead')
            ->once()
            ->with('wamid.entrant-mes-recent')
            ->andReturn(['ok' => true, 'http_status' => 200]);

        $job = \Mockery::mock(SendWhatsAppMedia::class, [$account->id, $thread->id, '+34611222333', $attachment->id])->makePartial();
        $job->shouldAllowMockingProtectedMethods();
        $job->shouldReceive('apiClient')->andReturn($fakeClient);
        $job->handle();
    }

    /**
     * Issue #25: el registre de fallides del job de multimèdia no tenia cap
     * cobertura. Ha de dir "media", no "message", i ha de portar
     * l'attachment_id, que és l'únic que identifica quin adjunt ha fallat
     * quan una resposta en porta uns quants.
     */
    public function test_una_fallida_de_multimedia_es_registra_amb_lattachment_id()
    {
        \Log::spy();
        $account = $this->createTestAccount();
        [$thread, $attachment] = $this->makeConversationWithThreadAndAttachment($account, Thread::TYPE_MESSAGE, Thread::STATE_PUBLISHED);
        $this->markWindowOpen($account, $thread);

        $fakeClient = \Mockery::mock(WhatsAppApiClient::class);
        $fakeClient->shouldReceive('uploadMedia')->once()->andReturn([
            'ok' => true, 'media_id' => 'meta-media-9', 'http_status' => 200,
            'error_code' => null, 'error_message' => null, 'transient' => false,
        ]);
        $fakeClient->shouldReceive('sendMedia')->once()->andReturn([
            'ok' => false, 'wamid' => null, 'http_status' => 400,
            'error_code' => '131047', 'error_message' => 'Re-engagement message', 'transient' => false,
        ]);

        $job = \Mockery::mock(SendWhatsAppMedia::class, [$account->id, $thread->id, '+34611222333', $attachment->id])->makePartial();
        $job->shouldAllowMockingProtectedMethods();
        $job->shouldReceive('apiClient')->andReturn($fakeClient);
        $job->handle();

        \Log::shouldHaveReceived('error')->withArgs(function ($message, $context = []) use ($attachment) {
            return $message === '[MetaWhatsApp] Outside the 24h window (131047): media not delivered'
                && ($context['source'] ?? null) === 'sync'
                && ($context['attachment_id'] ?? null) === $attachment->id;
        })->once();
    }

    /**
     * Since T09 the category is decided by the exact subtype and not by the
     * prefix, so the name of this test no longer describes what it checks.
     * It stays because every line in it is still true, and the subtype rules
     * themselves live in MediaSubtypeAllowlistTest.
     */
    public function test_mediaCategory_mapa_prefixos_de_mime_correctament()
    {
        $this->assertEquals('image', SendWhatsAppMedia::mediaCategory('image/jpeg'));
        $this->assertEquals('video', SendWhatsAppMedia::mediaCategory('video/mp4'));
        $this->assertEquals('audio', SendWhatsAppMedia::mediaCategory('audio/ogg'));
        $this->assertEquals('document', SendWhatsAppMedia::mediaCategory('application/pdf'));
        $this->assertEquals('document', SendWhatsAppMedia::mediaCategory('text/plain'));
    }

    /**
     * Un adjunt que ja no es resol deixava el fitxer sense enviar i sense cap
     * rastre: el thread es queda a la conversa amb l'aspecte de lliurat. Mateixa
     * classe que la #28/#29, per un camí que aleshores no vam mirar.
     */
    public function test_missing_attachment_leaves_a_note_on_the_conversation()
    {
        $account = $this->createTestAccount();
        [$thread, $attachment] = $this->makeConversationWithThreadAndAttachment(
            $account, Thread::TYPE_MESSAGE, Thread::STATE_PUBLISHED
        );
        $this->markWindowOpen($account, $thread);

        $missingAttachmentId = $attachment->id;
        $attachment->delete();

        (new SendWhatsAppMedia($account->id, $thread->id, $missingAttachmentId, '+34611222333'))->handle();

        $note = Thread::where('conversation_id', $thread->conversation_id)
            ->where('type', Thread::TYPE_NOTE)
            ->first();

        $this->assertNotNull($note, 'no s\'ha deixat cap nota per un adjunt que no es troba');
        $this->assertStringContainsString(
            \Modules\MetaWhatsApp\Support\OutboundGuard::NOTE_MARKER,
            $note->body
        );
    }
}
