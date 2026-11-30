<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Conversation;
use App\Customer;
use App\Thread;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppMessage;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Support\OutboundGuard;

/**
 * Something that throws between the row written before a send and Meta's
 * answer (whole-release review of 3.3.0). The worker's retry comes within
 * seconds, inside the window in which a young `sending` row stays silent,
 * so the reply was lost with nobody told. Through the real text job.
 */
class SendThrowsTest extends TestCase
{
    use DatabaseTransactions;

    protected function reply(WhatsAppAccount $account): array
    {
        $customer = new Customer();
        $customer->first_name = 'Throws';
        $customer->save();
        $customer->addChannel(WhatsAppAccount::CHANNEL, '+34611780001');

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
        $thread->type               = Thread::TYPE_MESSAGE;
        $thread->status             = $conversation->status;
        $thread->state              = Thread::STATE_PUBLISHED;
        $thread->body               = '<p>hola</p>';
        $thread->source_via         = Thread::PERSON_USER;
        $thread->source_type        = Thread::SOURCE_TYPE_WEB;
        $thread->customer_id        = $customer->id;
        $thread->created_by_user_id = 1;
        $thread->save();

        WhatsAppMessage::create([
            'wamid' => 'wamid.inbound-throws-' . uniqid(), 'account_id' => $account->id,
            'conversation_id' => $conversation->id, 'contact_phone' => '+34611780001',
            'direction' => WhatsAppMessage::DIRECTION_INBOUND, 'status' => WhatsAppMessage::STATUS_RECEIVED,
        ]);

        return [$conversation, $thread];
    }

    protected function unconfirmedNote(Conversation $conversation): bool
    {
        return Thread::where('conversation_id', $conversation->id)
            ->where('type', Thread::TYPE_NOTE)
            ->where('body', 'like', OutboundGuard::NOTE_MARKER . '%')
            ->where('body', 'like', '%' . mb_substr(__('metawhatsapp::metawhatsapp.not_sent_unconfirmed'), 0, 40) . '%')
            ->exists();
    }

    public function test_a_send_that_throws_after_the_row_tells_the_agent_and_is_not_repeated()
    {
        $account = $this->createTestAccount();
        [$conversation, $thread] = $this->reply($account);

        $client = \Mockery::mock(\Modules\MetaWhatsApp\Services\WhatsAppApiClient::class);
        $client->shouldReceive('sendText')->once()->andThrow(new \RuntimeException('something unexpected'));
        $job = \Mockery::mock(SendWhatsAppMessage::class, [$account->id, $thread->id, '+34611780001'])->makePartial();
        $job->shouldAllowMockingProtectedMethods();
        $job->shouldReceive('apiClient')->andReturn($client);

        $job->handle();

        $this->assertTrue($this->unconfirmedNote($conversation), 'the reply was lost and nobody was told');
        $this->assertSame(1, WhatsAppMessage::where('thread_id', $thread->id)->where('direction', 'outbound')->count());
    }

    /** A client that cannot be built throws before anything is attempted, so no row is left behind. */
    public function test_a_client_that_cannot_be_built_leaves_no_row()
    {
        $account = $this->createTestAccount();
        [, $thread] = $this->reply($account);

        $job = \Mockery::mock(SendWhatsAppMessage::class, [$account->id, $thread->id, '+34611780001'])->makePartial();
        $job->shouldAllowMockingProtectedMethods();
        $job->shouldReceive('apiClient')->andThrow(new \RuntimeException('credentials cannot be read'));

        try {
            $job->handle();
        } catch (\RuntimeException $e) {
        }

        $this->assertSame(0, WhatsAppMessage::where('thread_id', $thread->id)->where('direction', 'outbound')->where('status', 'sending')->count(),
            'a row was written for a send that was never attempted, so the retry would stay silent');
    }

    /**
     * The row's identifier reaches Meta as biz_opaque_callback_data on every
     * kind of send, through the real client: it is what lets the status
     * webhook name a row whose send never got an answer (#77). A test that
     * overrode the method writing it passed whatever that method did
     * (whole-release review of 3.3.0).
     */
    public function test_every_send_carries_the_rows_identifier_to_meta()
    {
        $account = $this->createTestAccount();
        config(['metawhatsapp.api_base' => 'http://metawhatsapp-callback-test.invalid']);

        $client = new class($account) extends \Modules\MetaWhatsApp\Services\WhatsAppApiClient {
            public $bodies = [];

            protected function curlHandle(string $url, array $options)
            {
                if (isset($options[CURLOPT_POSTFIELDS]) && is_string($options[CURLOPT_POSTFIELDS])) {
                    $this->bodies[] = json_decode($options[CURLOPT_POSTFIELDS], true);
                }

                return parent::curlHandle($url, $options);
            }
        };

        $client->sendText('+34611780001', 'hola', 'sending-thread-1');
        $client->sendTemplate('+34611780001', 'order_update', 'en_US', [], 'sending-thread-2');
        $client->sendMedia('+34611780001', 'image', 'media-1', null, null, 'sending-thread-3-att-4');

        $this->assertSame(
            ['sending-thread-1', 'sending-thread-2', 'sending-thread-3-att-4'],
            array_map(function ($body) { return $body['biz_opaque_callback_data'] ?? null; }, $client->bodies)
        );
    }
}
