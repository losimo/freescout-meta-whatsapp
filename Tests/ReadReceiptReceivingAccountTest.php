<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Conversation;
use App\Customer;
use App\Thread;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppMessage;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Services\WhatsAppApiClient;
use Modules\MetaWhatsApp\Support\ReadReceipt;

/**
 * #103 point 2: the blue tick goes through the account that received the
 * message. After a conversation moves mailbox the reply leaves through the new
 * account, and Meta refuses to mark another account's message as read.
 */
class ReadReceiptReceivingAccountTest extends TestCase
{
    use DatabaseTransactions;

    protected function conversationWithInboundOn(WhatsAppAccount $receiving, string $wamid = 'wamid.inbound-on-a'): Thread
    {
        $customer = new Customer();
        $customer->first_name = '+34611222333';
        $customer->save();
        $customer->addChannel(WhatsAppAccount::CHANNEL, '+34611222333');

        $conversation = new Conversation();
        $conversation->type        = Conversation::TYPE_CHAT;
        $conversation->state       = Conversation::STATE_PUBLISHED;
        $conversation->subject     = 'PHPUnit';
        $conversation->mailbox_id  = $receiving->mailbox_id;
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
        $thread->type            = Thread::TYPE_MESSAGE;
        $thread->status          = $conversation->status;
        $thread->state           = Thread::STATE_PUBLISHED;
        $thread->body            = '<p>resposta de prova</p>';
        $thread->source_via      = Thread::PERSON_USER;
        $thread->source_type     = Thread::SOURCE_TYPE_WEB;
        $thread->customer_id     = $customer->id;
        $thread->created_by_user_id = 1;
        $thread->save();

        WhatsAppMessage::create([
            'wamid'           => $wamid,
            'account_id'      => $receiving->id,
            'conversation_id' => $conversation->id,
            'thread_id'       => $thread->id,
            'contact_phone'   => '+34611222333',
            'direction'       => WhatsAppMessage::DIRECTION_INBOUND,
            'status'          => WhatsAppMessage::STATUS_RECEIVED,
        ]);

        return $thread;
    }

    /** A factory that records which account each client was built for. */
    protected function factory(array &$built, $client)
    {
        return function (WhatsAppAccount $account) use (&$built, $client) {
            $built[] = $account->id;

            return $client;
        };
    }

    public function test_the_receipt_goes_through_the_account_that_received_the_message()
    {
        $a = $this->createTestAccount();
        $b = $this->createTestAccount();
        $thread = $this->conversationWithInboundOn($a);

        $client = \Mockery::mock(WhatsAppApiClient::class);
        $client->shouldReceive('markAsRead')->once()->with('wamid.inbound-on-a')->andReturn(['ok' => true]);

        $built = [];
        ReadReceipt::markLastInbound($this->factory($built, $client), $thread->conversation_id);

        $this->assertSame([$a->id], $built);
    }

    public function test_the_text_job_marks_through_a_not_the_sending_account_b()
    {
        $a = $this->createTestAccount();
        $b = $this->createTestAccount();
        $thread = $this->conversationWithInboundOn($a);
        // The conversation moved: it now belongs to B's mailbox.
        Conversation::where('id', $thread->conversation_id)->update(['mailbox_id' => $b->mailbox_id]);

        $sender = \Mockery::mock(WhatsAppApiClient::class);
        $sender->shouldReceive('sendText')->once()->andReturn(['ok' => true, 'wamid' => 'wamid.reply', 'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false]);
        $sender->shouldNotReceive('markAsRead');

        $receiver = \Mockery::mock(WhatsAppApiClient::class);
        $receiver->shouldReceive('markAsRead')->once()->with('wamid.inbound-on-a')->andReturn(['ok' => true]);

        $job = \Mockery::mock(SendWhatsAppMessage::class, [$b->id, $thread->id, '+34611222333'])->makePartial();
        $job->shouldAllowMockingProtectedMethods();
        $job->shouldReceive('apiClient')->andReturnUsing(function (WhatsAppAccount $account) use ($a, $sender, $receiver) {
            return $account->id === $a->id ? $receiver : $sender;
        });
        $job->handle();
    }

    public function test_no_receipt_and_no_exception_when_the_receiving_account_is_deleted()
    {
        $a = $this->createTestAccount();
        $thread = $this->conversationWithInboundOn($a);
        \DB::table('meta_whatsapp_accounts')->where('id', $a->id)->delete();

        $built = [];
        $client = \Mockery::mock(WhatsAppApiClient::class);
        $client->shouldNotReceive('markAsRead');

        ReadReceipt::markLastInbound($this->factory($built, $client), $thread->conversation_id);

        $this->assertSame([], $built);
    }

    public function test_no_receipt_when_the_receiving_account_is_inactive()
    {
        $a = $this->createTestAccount(['is_active' => false]);
        $thread = $this->conversationWithInboundOn($a);

        $built = [];
        $client = \Mockery::mock(WhatsAppApiClient::class);
        $client->shouldNotReceive('markAsRead');

        ReadReceipt::markLastInbound($this->factory($built, $client), $thread->conversation_id);

        $this->assertSame([], $built);
    }

    public function test_no_receipt_when_the_receiving_account_credentials_are_unreadable()
    {
        $a = $this->createTestAccount();
        $thread = $this->conversationWithInboundOn($a);
        \DB::table('meta_whatsapp_accounts')->where('id', $a->id)->update(['access_token' => 'not-encrypted']);

        $built = [];
        $client = \Mockery::mock(WhatsAppApiClient::class);
        $client->shouldNotReceive('markAsRead');

        ReadReceipt::markLastInbound($this->factory($built, $client), $thread->conversation_id);

        $this->assertSame([], $built);
    }

    public function test_a_failure_while_marking_never_fails_the_job_that_already_sent()
    {
        $a = $this->createTestAccount();
        $thread = $this->conversationWithInboundOn($a);

        $sender = \Mockery::mock(WhatsAppApiClient::class);
        $sender->shouldReceive('sendText')->once()->andReturn(['ok' => true, 'wamid' => 'wamid.reply', 'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false]);

        $job = \Mockery::mock(SendWhatsAppMessage::class, [$a->id, $thread->id, '+34611222333'])->makePartial();
        $job->shouldAllowMockingProtectedMethods();
        $calls = 0;
        $job->shouldReceive('apiClient')->andReturnUsing(function () use (&$calls, $sender) {
            if (++$calls > 1) {
                throw new \RuntimeException('cannot build the client');
            }

            return $sender;
        });
        $job->handle();

        $this->assertSame(2, $calls);
        $this->assertSame(1, WhatsAppMessage::where('wamid', 'wamid.reply')->count());
    }
}
