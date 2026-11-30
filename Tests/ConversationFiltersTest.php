<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Conversation;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Jobs\ProcessInboundWebhook;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;

/**
 * The core's `conversation.created_by_customer` and
 * `conversation.customer_replied` filters, applied to a WhatsApp message as
 * FetchEmails applies them to an e-mail (#56): a module that adjusts
 * conversations through them reaches WhatsApp ones too. Through the real job.
 */
class ConversationFiltersTest extends TestCase
{
    use DatabaseTransactions;

    protected function runJob(WhatsAppAccount $account, array $payload)
    {
        (new ProcessInboundWebhook($account->id, $payload))->handle();
    }

    public function test_a_new_conversation_passes_through_the_created_filter_before_the_event()
    {
        $seenByTheAction = null;
        \Eventy::addFilter('conversation.created_by_customer', function ($conversation) {
            $conversation->subject = 'Set by another module';

            return $conversation;
        }, 20, 3);
        \Eventy::addAction('conversation.created_by_customer', function ($conversation) use (&$seenByTheAction) {
            $seenByTheAction = $conversation->subject;
        }, 20, 3);

        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.filter-1', '34611770001', 'hola'));

        $conversation = Conversation::where('mailbox_id', $account->mailbox_id)->firstOrFail();
        $this->assertSame('Set by another module', $conversation->subject, 'the filter\'s change was not saved');
        $this->assertSame('Set by another module', $seenByTheAction, 'the event fired before the filter');
    }

    public function test_a_reply_passes_through_the_replied_filter()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.filter-2', '34611770002', 'hola'));

        \Eventy::addFilter('conversation.customer_replied', function ($conversation) {
            $conversation->subject = 'Replied, says another module';

            return $conversation;
        }, 20, 3);

        $this->runJob($account, $this->inboundPayload($account, 'wamid.filter-3', '34611770002', 'again'));

        $this->assertSame('Replied, says another module', Conversation::where('mailbox_id', $account->mailbox_id)->firstOrFail()->subject);
    }

    /** A filter that returns nothing does not take the conversation with it. */
    public function test_a_filter_that_returns_nothing_leaves_the_conversation_alone()
    {
        \Eventy::addFilter('conversation.created_by_customer', function ($conversation) {
            return null;
        }, 20, 3);

        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.filter-4', '34611770004', 'hola'));

        $this->assertSame(1, Conversation::where('mailbox_id', $account->mailbox_id)->count());
    }
}
