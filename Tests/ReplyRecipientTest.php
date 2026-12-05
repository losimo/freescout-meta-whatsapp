<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Conversation;
use App\Customer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Support\ReplyRecipient;

/**
 * ReplyRecipient::choose() called directly, for the one state the real path
 * cannot reach (#76, spec S1): a queued copy of the conversation with no
 * customer.
 *
 * On FreeScout 1.8.253, 1.8.254 and core master, send_reply never queues the
 * hook for a conversation without a customer. ConversationsController gives
 * the conversation one before the reply is saved, and
 * app/Listeners/SendReplyToCustomer.php reads $conversation->customer
 * without a null check before it queues `chat_conversation.send_reply` (the
 * only place in the core that fires it). So these tests cannot go through
 * ReplyHookEventReplyOnlyTest's HTTP path.
 *
 * The guard exists anyway because the hook is a public action: another
 * module, or a later core, may fire it with a conversation that had no
 * customer. A customer attached between then and the worker is not the one
 * the agent wrote to, so the reply is refused instead of going to that
 * customer's number.
 */
class ReplyRecipientTest extends TestCase
{
    use DatabaseTransactions;

    const PHONE = '+34611222555';

    private function customer(array $phones): Customer
    {
        $customer = new Customer();
        $customer->first_name = 'Reply recipient';
        $customer->save();
        foreach ($phones as $phone) {
            \App\CustomerChannel::create($customer->id, WhatsAppAccount::CHANNEL, $phone);
        }

        return $customer;
    }

    /** No inbound row, no stamp, so no held number. */
    private function conversation(WhatsAppAccount $account, ?Customer $customer): Conversation
    {
        $conversation = new Conversation();
        $conversation->type           = Conversation::TYPE_CHAT;
        $conversation->state          = Conversation::STATE_PUBLISHED;
        $conversation->subject        = 'PHPUnit';
        $conversation->mailbox_id     = $account->mailbox_id;
        $conversation->customer_id    = $customer ? $customer->id : null;
        $conversation->customer_email = '';
        $conversation->status         = Conversation::STATUS_ACTIVE;
        $conversation->source_via     = Conversation::PERSON_CUSTOMER;
        $conversation->source_type    = Conversation::SOURCE_TYPE_API;
        $conversation->preview        = 'x';
        $conversation->channel        = null;
        $conversation->updateFolder();
        $conversation->save();

        return $conversation;
    }

    public function test_a_customer_attached_to_a_queued_copy_without_one_counts_as_a_change()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->conversation($account, $this->customer([self::PHONE]));

        $this->assertSame(
            ['phone' => null, 'refusal' => 'metawhatsapp::metawhatsapp.not_sent_customer_changed'],
            ReplyRecipient::choose(Conversation::find($conversation->id), null)
        );
    }

    public function test_no_customer_on_either_side_is_refused_for_want_of_a_number()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->conversation($account, null);

        $this->assertSame(
            ['phone' => null, 'refusal' => 'metawhatsapp::metawhatsapp.not_sent_no_phone'],
            ReplyRecipient::choose(Conversation::find($conversation->id), null)
        );
    }
}
