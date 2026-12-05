<?php

namespace Modules\MetaWhatsApp\Tests;

use App\ActivityLog;
use App\Conversation;
use App\Customer;
use App\CustomerChannel;
use App\Thread;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Jobs\ProcessInboundWebhook;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Support\CoreCompat;
use Modules\MetaWhatsApp\Support\IdentityChangeAudit;

/**
 * An agent's "Change customer" on a WhatsApp conversation (#76), through the
 * core's real Conversation::changeCustomer(), which fires the event.
 *
 * Reading 1, settled with MarkoD: the number that wrote is the fact and the
 * card is what the agent corrected. Steps 1 to 4: the identifier follows the
 * conversation, the core's column keeps the number, the new card lists it,
 * and a note and an audit record say so. Steps 5 and 6 stay open, so the
 * previous card keeps its phone list and its other conversations.
 */
class CustomerChangeTest extends TestCase
{
    use DatabaseTransactions;

    protected function runJob(WhatsAppAccount $account, array $payload)
    {
        (new ProcessInboundWebhook($account->id, $payload))->handle();
    }

    /** The agent who makes the change: the module follows an agent's correction only. */
    protected function agent(): \App\User
    {
        return $this->makeAdminUser();
    }

    protected function card(string $name): Customer
    {
        $customer = new Customer();
        $customer->first_name = $name;
        $customer->save();

        return $customer;
    }

    protected function ownerOf(int $channel, string $id): ?int
    {
        $row = CustomerChannel::where('channel', $channel)->where('channel_id', $id)->first();

        return $row ? (int) $row->customer_id : null;
    }

    protected function notes(Conversation $conversation): array
    {
        return Thread::where('conversation_id', $conversation->id)
            ->where('type', Thread::TYPE_NOTE)
            ->pluck('body')
            ->all();
    }

    protected function movedNote(): string
    {
        return __('metawhatsapp::metawhatsapp.contact_moved_to_customer');
    }

    public function test_the_identifier_follows_the_conversation_to_the_card_the_agent_chose()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.cc1', '34611760001', 'hola', [[
            'wa_id' => '34611760001', 'user_id' => 'US.7600000001',
        ]]));
        $conversation = Conversation::where('mailbox_id', $account->mailbox_id)->firstOrFail();
        $previous     = Customer::find($conversation->customer_id);
        $chosen       = $this->card('The right card');
        if (CoreCompat::conversationsHaveChannelId()) {
            // Emptied first, as 3.2.0 left it after a change of customer, so
            // the assertion below sees this change write it.
            Conversation::where('id', $conversation->id)->update(['channel_id' => null]);
            $conversation = $conversation->fresh();
        }

        $conversation->changeCustomer('', $chosen, $this->agent());

        // Step 1: both rows, the number and the BSUID seen with it.
        $this->assertSame((int) $chosen->id, $this->ownerOf(WhatsAppAccount::CHANNEL, '+34611760001'));
        $this->assertSame((int) $chosen->id, $this->ownerOf(WhatsAppAccount::CHANNEL_BSUID, 'US.7600000001'));
        // Step 2: the number that wrote, where 3.2.0 cleared it.
        if (CoreCompat::conversationsHaveChannelId()) {
            $this->assertSame('+34611760001', (string) $conversation->fresh()->channel_id);
        }
        // Step 3: the new card lists it.
        $this->assertContains('+34611760001', array_column($chosen->fresh()->getPhones(), 'value'));
        // Steps 5 and 6 are not taken: the previous card keeps its number.
        $this->assertContains('+34611760001', array_column($previous->fresh()->getPhones(), 'value'));
        // Step 4: a note naming no number, and an audit record per channel.
        $note = implode("\n", $this->notes($conversation));
        $this->assertStringContainsString($this->movedNote(), $note);
        $this->assertStringNotContainsString('34611760001', $note);
        $audit = ActivityLog::where('log_name', IdentityChangeAudit::LOG_NAME)->get();
        $this->assertCount(2, $audit);
        $this->assertSame(IdentityChangeAudit::OUTCOME_CUSTOMER_CHANGED, $audit[0]->properties['outcome']);
        $this->assertStringNotContainsString('34611760001', json_encode($audit->pluck('properties')));

        // And the next message from the number lands on the chosen card.
        $this->runJob($account, $this->inboundPayload($account, 'wamid.cc1b', '34611760001', 'again'));
        $this->assertSame((int) $chosen->id, (int) Conversation::where('mailbox_id', $account->mailbox_id)->orderByDesc('id')->first()->customer_id);
    }

    public function test_changing_back_moves_it_back_and_a_repeat_changes_nothing()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.cc2', '34611760002', 'hola'));
        $conversation = Conversation::where('mailbox_id', $account->mailbox_id)->firstOrFail();
        $first        = Customer::find($conversation->customer_id);
        $other        = $this->card('Other');

        $conversation->changeCustomer('', $other, $this->agent());
        $conversation->fresh()->changeCustomer('', $first, $this->agent());

        $this->assertSame((int) $first->id, $this->ownerOf(WhatsAppAccount::CHANNEL, '+34611760002'));

        // The core's e-mail move fires the event once per conversation; one
        // that finds the row already in place moves nothing and audits
        // nothing, though its conversation still gets the note.
        $before = ActivityLog::where('log_name', IdentityChangeAudit::LOG_NAME)->count();
        \Modules\MetaWhatsApp\Support\CustomerChange::follow($conversation->fresh(), $other->id);
        $this->assertSame($before, ActivityLog::where('log_name', IdentityChangeAudit::LOG_NAME)->count(), 'a change that moved nothing wrote an audit record');
    }

    /** A conversation known only by a business-scoped ID moves that row alone, and the column stays empty. */
    public function test_a_conversation_known_only_by_a_business_scoped_id_moves_that_row()
    {
        $account = $this->createTestAccount();
        $bsuid   = 'US.7600000003';
        $this->runJob($account, $this->inboundPayload($account, 'wamid.cc3', $bsuid, 'hola', [['user_id' => $bsuid]]));
        $conversation = Conversation::where('mailbox_id', $account->mailbox_id)->firstOrFail();
        $chosen       = $this->card('Chosen');

        $conversation->changeCustomer('', $chosen, $this->agent());

        $this->assertSame((int) $chosen->id, $this->ownerOf(WhatsAppAccount::CHANNEL_BSUID, $bsuid));
        if (CoreCompat::conversationsHaveChannelId()) {
            $this->assertNull($conversation->fresh()->channel_id, 'a business-scoped ID must never sit in the core\'s column');
        }
        $this->assertSame([], $chosen->fresh()->getPhones(), 'a business-scoped ID was written as a phone number');
    }

    /** Another chat module's conversation is not ours to touch. */
    public function test_a_conversation_on_another_channel_is_left_alone()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.cc4', '34611760004', 'hola'));
        $conversation = Conversation::where('mailbox_id', $account->mailbox_id)->firstOrFail();
        $holder       = (int) $conversation->customer_id;
        Conversation::where('id', $conversation->id)->update(['channel' => 99]);

        Conversation::find($conversation->id)->changeCustomer('', $this->card('Elsewhere'), $this->agent());

        $this->assertSame($holder, $this->ownerOf(WhatsAppAccount::CHANNEL, '+34611760004'));
    }

    /** The agent's action must not fail because of us. */
    public function test_a_failure_here_does_not_break_the_agents_change()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.cc5', '34611760005', 'hola'));
        $conversation = Conversation::where('mailbox_id', $account->mailbox_id)->firstOrFail();
        $agent   = $this->agent();
        $default = config('database.default');
        \Log::spy();
        $result = null;
        try {
            // The event fired by hand with the connection gone, so that our
            // listener fails on its first query.
            config(['database.default' => 'metawhatsapp_missing_connection']);
            event(new \App\Events\ConversationCustomerChanged($conversation, $conversation->customer_id, '', $agent, null));
            $result = true;
        } finally {
            config(['database.default' => $default]);
        }

        $this->assertTrue($result, 'the exception reached the agent');
        \Log::shouldHaveReceived('error')->withArgs(function ($message) {
            return strpos($message, 'could not follow the conversation') !== false;
        })->atLeast()->once();
    }

    // ------------------------------------------- the code review of #76

    /** An ID seen with the number in another conversation may be a previous owner's. */
    public function test_only_this_conversations_business_scoped_ids_move()
    {
        $account = $this->createTestAccount();
        // A previous owner of the number, in a conversation of their own.
        $this->runJob($account, $this->inboundPayload($account, 'wamid.cc-old', '34611760006', 'hola', [[
            'wa_id' => '34611760006', 'user_id' => 'US.7600000060',
        ]]));
        $previousOwner = (int) Conversation::where('mailbox_id', $account->mailbox_id)->firstOrFail()->customer_id;
        $conversation  = Conversation::where('mailbox_id', $account->mailbox_id)->firstOrFail();
        // Split the old ID off into a conversation of its own, as a recycled
        // number would leave it.
        $old = $conversation->replicate();
        $old->save();
        \Modules\MetaWhatsApp\Models\WhatsAppMessage::where('wamid', 'wamid.cc-old')->update(['conversation_id' => $old->id]);
        $this->runJob($account, $this->inboundPayload($account, 'wamid.cc-new', '34611760006', 'hola', [[
            'wa_id' => '34611760006', 'user_id' => 'US.7600000061',
        ]]));
        \Modules\MetaWhatsApp\Models\WhatsAppMessage::where('wamid', 'wamid.cc-new')->update(['conversation_id' => $conversation->id]);

        $conversation->fresh()->changeCustomer('', $this->card('New owner'), $this->agent());

        $this->assertSame($previousOwner, $this->ownerOf(WhatsAppAccount::CHANNEL_BSUID, 'US.7600000060'), 'a previous owner\'s ID was taken');
    }

    /** Half a flag on the chosen card, where the column exists, counts as none. */
    public function test_a_chosen_card_with_half_a_flag_gets_a_whole_one()
    {
        if (!CoreCompat::customersHaveChannelId()) {
            $this->markTestSkipped('this core has no customers.channel_id, so there is no half a flag');
        }

        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.cc7', '34611760007', 'hola'));
        $conversation = Conversation::where('mailbox_id', $account->mailbox_id)->firstOrFail();
        $previous     = Customer::find($conversation->customer_id);
        $chosen       = $this->card('Half');
        Customer::where('id', $chosen->id)->update(['channel' => WhatsAppAccount::CHANNEL, 'channel_id' => null]);

        $conversation->changeCustomer('', $chosen->fresh(), $this->agent());

        $this->assertSame('+34611760007', (string) $chosen->fresh()->channel_id);
        // And the previous card no longer names the number in its flag.
        $this->assertNotSame('+34611760007', (string) $previous->fresh()->channel_id);
    }

    /** A conversation from before v3.0.0 carries no channel, and is ours by its rows. */
    public function test_a_conversation_older_than_the_channel_stamp_is_followed()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.cc8', '34611760008', 'hola'));
        $conversation = Conversation::where('mailbox_id', $account->mailbox_id)->firstOrFail();
        Conversation::where('id', $conversation->id)->update(['channel' => null]);
        $chosen = $this->card('Chosen');

        Conversation::find($conversation->id)->changeCustomer('', $chosen, $this->agent());

        $this->assertSame((int) $chosen->id, $this->ownerOf(WhatsAppAccount::CHANNEL, '+34611760008'));
    }

    /** The second conversation of a batch move gets its note too. */
    public function test_every_conversation_of_a_batch_move_is_told()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.cc9', '34611760009', 'hola'));
        $first  = Conversation::where('mailbox_id', $account->mailbox_id)->firstOrFail();
        $second = $first->replicate();
        $second->save();
        \Modules\MetaWhatsApp\Models\WhatsAppMessage::create([
            'wamid' => 'wamid.cc9b', 'account_id' => $account->id, 'conversation_id' => $second->id,
            'contact_phone' => '+34611760009', 'direction' => 'inbound', 'status' => 'received',
        ]);
        $chosen = $this->card('Chosen');

        $first->changeCustomer('', $chosen, $this->agent());
        $second->fresh()->changeCustomer('', $chosen, $this->agent());

        $this->assertStringContainsString($this->movedNote(), implode("\n", $this->notes($second)), 'the second conversation was moved without a word');
    }

    /** A recycled number in the same conversation: only the person who wrote last moves (DeepSeek on lot 4). */
    public function test_a_previous_owners_id_in_the_same_conversation_stays()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.cc10a', '34611760010', 'hola', [[
            'wa_id' => '34611760010', 'user_id' => 'US.7600000100',
        ]]));
        $conversation = Conversation::where('mailbox_id', $account->mailbox_id)->firstOrFail();
        $previousOwner = (int) $conversation->customer_id;
        \Modules\MetaWhatsApp\Models\WhatsAppMessage::create([
            'wamid' => 'wamid.cc10b', 'account_id' => $account->id, 'conversation_id' => $conversation->id,
            'contact_phone' => '+34611760010', 'contact_user_id' => 'US.7600000101',
            'direction' => 'inbound', 'status' => 'received', 'meta_sent_at' => now()->addMinute(),
        ]);
        $chosen = $this->card('The new owner');

        $conversation->fresh()->changeCustomer('', $chosen, $this->agent());

        $this->assertSame($previousOwner, $this->ownerOf(WhatsAppAccount::CHANNEL_BSUID, 'US.7600000100'), 'the previous owner\'s ID was taken');
    }

    /** The core fires the same event when an e-mail arrives from a new address; that is no agent's correction. */
    public function test_a_change_no_agent_made_moves_nothing()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.cc11', '34611760011', 'hola'));
        $conversation = Conversation::where('mailbox_id', $account->mailbox_id)->firstOrFail();
        $holder       = (int) $conversation->customer_id;
        $colleague    = $this->card('A colleague who replied by e-mail');

        $conversation->changeCustomer('', $colleague, null);

        $this->assertSame($holder, $this->ownerOf(WhatsAppAccount::CHANNEL, '+34611760011'), 'an incoming e-mail took the WhatsApp number');
    }

    /**
     * The last inbound message came by business-scoped ID alone, after an
     * earlier one with a number: the reply path no longer takes that number
     * from the conversation's column, because nothing in the last message
     * shows who holds it now (the reply can still reach it through the current
     * card's single row), so the customer change must not move it either
     * (MarkoD on #76). Only the ID moves, and the core's column stops naming
     * the number.
     */
    public function test_a_last_message_by_id_alone_moves_the_id_and_not_the_earlier_number()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.cc12a', '34611760012', 'hola'));
        $conversation = Conversation::where('mailbox_id', $account->mailbox_id)->firstOrFail();
        $previous     = Customer::find($conversation->customer_id);
        if (CoreCompat::conversationsHaveChannelId()) {
            $this->assertSame('+34611760012', (string) $conversation->channel_id, 'the fixture did not hold the number');
        }
        $bsuid = 'US.7600000120';
        CustomerChannel::create($previous->id, WhatsAppAccount::CHANNEL_BSUID, $bsuid);
        \Modules\MetaWhatsApp\Models\WhatsAppMessage::create([
            'wamid' => 'wamid.cc12b', 'account_id' => $account->id, 'conversation_id' => $conversation->id,
            'contact_phone' => null, 'contact_user_id' => $bsuid,
            'direction' => 'inbound', 'status' => 'received', 'meta_sent_at' => now()->addMinute(),
        ]);
        $chosen = $this->card('Chosen');

        Conversation::find($conversation->id)->changeCustomer('', $chosen, $this->agent());

        $this->assertSame((int) $chosen->id, $this->ownerOf(WhatsAppAccount::CHANNEL_BSUID, $bsuid), 'the ID that wrote last did not move');
        $this->assertSame((int) $previous->id, $this->ownerOf(WhatsAppAccount::CHANNEL, '+34611760012'), 'the earlier number moved, which this rule does not take from the column');
        $this->assertNotContains('+34611760012', array_column($chosen->fresh()->getPhones(), 'value'), 'the earlier number was added to the chosen card');
        if (CoreCompat::conversationsHaveChannelId()) {
            $this->assertNull($conversation->fresh()->channel_id, 'the core\'s column still names a number this rule does not take from it');
        }
    }

    /** No inbound row at all: the held number is the only record, and it moves (step 3 of the order). */
    public function test_a_conversation_without_inbound_rows_moves_its_held_number()
    {
        if (!CoreCompat::conversationsHaveChannelId()) {
            $this->markTestSkipped('this core has no conversations.channel_id');
        }
        $account  = $this->createTestAccount();
        $previous = $this->card('Previous');
        CustomerChannel::create($previous->id, WhatsAppAccount::CHANNEL, '+34611760013');
        $conversation = new Conversation();
        $conversation->type           = Conversation::TYPE_CHAT;
        $conversation->state          = Conversation::STATE_PUBLISHED;
        $conversation->subject        = 'PHPUnit';
        $conversation->mailbox_id     = $account->mailbox_id;
        $conversation->customer_id    = $previous->id;
        $conversation->customer_email = '';
        $conversation->status         = Conversation::STATUS_ACTIVE;
        $conversation->source_via     = Conversation::PERSON_USER;
        $conversation->source_type    = Conversation::SOURCE_TYPE_API;
        $conversation->preview        = 'x';
        $conversation->channel        = WhatsAppAccount::CHANNEL;
        $conversation->channel_id     = '+34611760013';
        $conversation->updateFolder();
        $conversation->save();
        $chosen = $this->card('Chosen');

        Conversation::find($conversation->id)->changeCustomer('', $chosen, $this->agent());

        $this->assertSame((int) $chosen->id, $this->ownerOf(WhatsAppAccount::CHANNEL, '+34611760013'), 'the held number did not move');
        $this->assertContains('+34611760013', array_column($chosen->fresh()->getPhones(), 'value'));
        $this->assertSame('+34611760013', (string) $conversation->fresh()->channel_id);
    }
}
