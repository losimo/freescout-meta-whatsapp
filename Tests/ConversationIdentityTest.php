<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Conversation;
use App\Customer;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Jobs\ProcessInboundWebhook;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Support\ConversationIdentity;
use Modules\MetaWhatsApp\Support\CoreCompat;
use Modules\MetaWhatsApp\Support\PersonalDataErasure;

/**
 * The second half of issue #61: the core's own `conversations.channel_id`,
 * which from FreeScout 1.8.253 says which number a conversation is held with
 * and is what `Customer::getChannelId()` hands out.
 *
 * **Both sides of the gate are tested, but not both in one run.** The column
 * does not exist below 1.8.253 and cannot be made to disappear on a core that
 * has it, so the tests that need it skip themselves when it is missing. The
 * other side is measured by running this suite on the second container of the
 * development stack, which is pinned to 1.8.252: there every one of these
 * skips, and the rest of the suite passing is the proof that nothing in the
 * module writes a column that is not there.
 *
 * The first test needs neither side and runs on both.
 */
class ConversationIdentityTest extends TestCase
{
    use DatabaseTransactions;

    protected function runJob(WhatsAppAccount $account, array $payload)
    {
        (new ProcessInboundWebhook($account->id, $payload))->handle();
    }

    protected function requireColumn(): void
    {
        if (!CoreCompat::conversationsHaveChannelId()) {
            $this->markTestSkipped(
                'this core has no conversations.channel_id column, which is the other'
                . ' side of this gate and what the 1.8.252 container measures'
            );
        }
    }

    /**
     * A message carrying a business-scoped id and nothing else, which is the
     * shape of every conversation that has to keep the column empty.
     */
    protected function bsuidPayload(WhatsAppAccount $account, string $wamid, string $bsuid, string $text = 'hola'): array
    {
        return $this->inboundPayload($account, $wamid, $bsuid, $text, [[
            'user_id' => $bsuid,
        ]]);
    }

    /**
     * The gate against the database rather than against the version number.
     *
     * Asked the way the module asks it, by trying the write on no rows at
     * all: a statement that names a column the table does not have is refused
     * when it is parsed, long before any row is matched, so this measures
     * exactly what the gate exists to prevent instead of asking the same
     * catalogue twice and agreeing with itself.
     */
    public function test_the_column_gate_matches_what_this_core_can_really_store()
    {
        $writable = true;

        try {
            Conversation::whereRaw('1 = 0')->update(['channel_id' => null]);
        } catch (QueryException $e) {
            $writable = false;
        }

        $this->assertSame(
            $writable,
            CoreCompat::conversationsHaveChannelId(),
            'the gate and the database disagree about conversations.channel_id, so either'
                . ' the module is about to write a column that is not there or it is'
                . ' leaving one empty that is'
        );
    }

    public function test_a_new_conversation_records_the_number_it_is_held_with()
    {
        $this->requireColumn();

        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.ci1', '34611222333', 'hola'));

        $conversation = Conversation::where('mailbox_id', $account->mailbox_id)->firstOrFail();

        $this->assertSame(
            '+34611222333',
            (string) $conversation->channel_id,
            'the core now asks the conversation which number it is held with, and this one'
                . ' cannot answer'
        );
    }

    /**
     * MarkoD's rule on #61, and the core gives it a second reason:
     * getChannelId() ignores the channel it was asked for as soon as the
     * conversation carries a value, so a business-scoped id stored here would
     * be handed to somebody asking for a phone number.
     */
    public function test_a_conversation_held_with_a_business_scoped_id_records_no_number()
    {
        $this->requireColumn();

        $account = $this->createTestAccount();
        $bsuid   = 'US.1234567890123456789';

        $this->runJob($account, $this->bsuidPayload($account, 'wamid.ci2', $bsuid));

        $conversation = Conversation::where('mailbox_id', $account->mailbox_id)->firstOrFail();

        $this->assertNull(
            $conversation->channel_id,
            'a business-scoped id was written into the column the core hands out as a phone'
                . ' number'
        );
    }

    /**
     * The case the rule above leaves open: the number is not known when the
     * conversation starts and arrives later, on the message that carries
     * both identifiers and merges the placeholder.
     */
    public function test_the_number_is_written_in_when_it_becomes_known()
    {
        $this->requireColumn();

        $account = $this->createTestAccount();
        $bsuid   = 'US.9876543210987654321';

        $this->runJob($account, $this->bsuidPayload($account, 'wamid.ci3a', $bsuid));

        $conversation = Conversation::where('mailbox_id', $account->mailbox_id)->firstOrFail();
        $this->assertNull($conversation->channel_id);

        $this->runJob($account, $this->inboundPayload($account, 'wamid.ci3b', '34611222444', 'hola', [[
            'wa_id'   => '34611222444',
            'user_id' => $bsuid,
        ]]));

        $this->assertSame(
            1,
            Conversation::where('mailbox_id', $account->mailbox_id)->count(),
            'the merge should have reused the conversation, so this test is not measuring'
                . ' what it says it is'
        );

        $this->assertSame(
            '+34611222444',
            (string) $conversation->fresh()->channel_id,
            'the number became known and the conversation still answers that it is held'
                . ' with nothing'
        );
    }

    public function test_a_number_change_moves_the_core_column_too()
    {
        $this->requireColumn();

        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.ci4', '34611222333', 'hola'));

        $conversation = Conversation::where('mailbox_id', $account->mailbox_id)->firstOrFail();
        $this->assertSame('+34611222333', (string) $conversation->channel_id);

        $this->runJob($account, $this->numberChangePayload($account, 'wamid.ci4b', '+34611222333', '+34655444555'));

        $this->assertSame(
            '+34655444555',
            (string) $conversation->fresh()->channel_id,
            'the conversation still answers to the number its owner has given up, which is'
                . ' the trap #60 closed in our own rows reopened in the core\'s column'
        );
    }

    /**
     * Why the rewrite is selected by the column and not by the conversations
     * the module can see from its own message rows (MarkoD, #61). A
     * conversation created by an agent, or by a future core path, holds the
     * number in the column and has no rows of ours at all.
     */
    public function test_a_conversation_with_no_rows_of_our_own_follows_the_number()
    {
        $this->requireColumn();

        $account  = $this->createTestAccount();
        $customer = new Customer();
        $customer->first_name = 'Pau';
        $customer->last_name  = 'Ferrer';
        $customer->save();
        $customer->addChannel(WhatsAppAccount::CHANNEL, '+34611222333');

        $byHand = new Conversation();
        $byHand->type           = Conversation::TYPE_CHAT;
        $byHand->channel        = WhatsAppAccount::CHANNEL;
        $byHand->channel_id     = '+34611222333';
        $byHand->state          = Conversation::STATE_PUBLISHED;
        $byHand->status         = Conversation::STATUS_ACTIVE;
        $byHand->subject        = 'PHPUnit, by hand';
        $byHand->mailbox_id     = $account->mailbox_id;
        $byHand->customer_id    = $customer->id;
        $byHand->customer_email = '';
        $byHand->source_via     = Conversation::PERSON_CUSTOMER;
        $byHand->source_type    = Conversation::SOURCE_TYPE_API;
        $byHand->preview        = 'x';
        $byHand->save();

        $this->runJob($account, $this->numberChangePayload($account, 'wamid.ci5', '+34611222333', '+34655444555'));

        $this->assertSame(
            '+34655444555',
            (string) $byHand->fresh()->channel_id,
            'a conversation holding the number only in the core\'s column was left behind,'
                . ' so the selector is reading our message rows instead of the column'
        );
    }

    /**
     * The other half of what the column is good for, found by the review: the
     * walk that decides which conversation a message belongs to can now ask
     * it. Without this, a message from the customer's second number lands in
     * a conversation the core says is held with the first, and both the
     * reading and the routing of that conversation change owner, which is the
     * #59 trap the walk exists to prevent.
     */
    public function test_a_message_is_not_filed_in_a_conversation_held_with_another_number()
    {
        $this->requireColumn();

        $account  = $this->createTestAccount();
        $customer = new Customer();
        $customer->first_name = 'Pau';
        $customer->last_name  = 'Ferrer';
        $customer->save();
        $customer->setPhones([
            ['value' => '+34611222333', 'type' => Customer::PHONE_TYPE_MOBILE],
            ['value' => '+34655444555', 'type' => Customer::PHONE_TYPE_WORK],
        ]);
        $customer->save();

        // No rows of this module's own, which is what makes the walk's other
        // test unable to answer: an agent's conversation, or one a future
        // core path created.
        $held = new Conversation();
        $held->type           = Conversation::TYPE_CHAT;
        $held->channel        = WhatsAppAccount::CHANNEL;
        $held->channel_id     = '+34611222333';
        $held->state          = Conversation::STATE_PUBLISHED;
        $held->status         = Conversation::STATUS_ACTIVE;
        $held->subject        = 'PHPUnit, held with the first number';
        $held->mailbox_id     = $account->mailbox_id;
        $held->customer_id    = $customer->id;
        $held->customer_email = '';
        $held->source_via     = Conversation::PERSON_CUSTOMER;
        $held->source_type    = Conversation::SOURCE_TYPE_API;
        $held->preview        = 'x';
        $held->save();

        $this->runJob($account, $this->inboundPayload($account, 'wamid.ci7', '34655444555', 'hola'));

        $this->assertSame(
            '+34611222333',
            (string) $held->fresh()->channel_id,
            'the message from the second number took over a conversation the core says is'
                . ' held with the first'
        );

        $this->assertSame(
            2,
            Conversation::where('mailbox_id', $account->mailbox_id)->count(),
            'the second number should have got a conversation of its own'
        );
    }

    public function test_the_erasure_takes_the_number_out_of_the_column()
    {
        $this->requireColumn();

        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.ci6', '34611222333', 'hola'));

        $conversation = Conversation::where('mailbox_id', $account->mailbox_id)->firstOrFail();
        $this->assertSame('+34611222333', (string) $conversation->channel_id);

        $receipt = PersonalDataErasure::erase('+34611222333');

        $this->assertNull(
            $conversation->fresh()->channel_id,
            'the receipt says the identity is gone while the core goes on handing that'
                . ' number out as the one a reply goes to'
        );

        $this->assertSame(1, $receipt['conversations']);
    }

    /**
     * The column is the one place on the erasure screen's list that is
     * neither ours nor on the customer's record, so it is also a place an
     * identifier can survive on its own: the conversation outlives its
     * channel being deleted, which takes our message rows with it.
     *
     * A false "nothing is held" is the worst answer this screen can give,
     * because it ends the search and the administrator reports back in good
     * faith.
     */
    public function test_a_number_held_only_by_the_core_column_is_still_found()
    {
        $this->requireColumn();

        $account  = $this->createTestAccount();
        $customer = new Customer();
        $customer->first_name = 'Anna';
        $customer->last_name  = 'Prova';
        $customer->save();

        $byHand = new Conversation();
        $byHand->type           = Conversation::TYPE_CHAT;
        $byHand->channel        = WhatsAppAccount::CHANNEL;
        $byHand->channel_id     = '+34600111222';
        $byHand->state          = Conversation::STATE_PUBLISHED;
        $byHand->status         = Conversation::STATUS_ACTIVE;
        $byHand->subject        = 'PHPUnit, nothing else left';
        $byHand->mailbox_id     = $account->mailbox_id;
        $byHand->customer_id    = $customer->id;
        $byHand->customer_email = '';
        $byHand->source_via     = Conversation::PERSON_CUSTOMER;
        $byHand->source_type    = Conversation::SOURCE_TYPE_API;
        $byHand->preview        = 'x';
        $byHand->save();

        $this->assertSame(
            ['+34600111222'],
            PersonalDataErasure::resolveIdentifiers('+34600111222'),
            'the screen would have answered that nothing is held about a number the core'
                . ' still routes replies by'
        );

        $summary = PersonalDataErasure::summary('+34600111222');
        $this->assertSame(1, $summary['conversations']);
    }

    /**
     * An agent correcting the customer of a conversation (#76, reading 1):
     * the number that wrote is still the one it is held with, so the column
     * keeps it and the core agrees with this module's reply path. It used to
     * be cleared, which handed other modules the new customer's latest number
     * while our replies went to the number that wrote.
     */
    public function test_changing_the_customer_keeps_the_number_that_wrote()
    {
        $this->requireColumn();

        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.ci8', '34611222333', 'hola'));

        $conversation = Conversation::where('mailbox_id', $account->mailbox_id)->firstOrFail();
        $this->assertSame('+34611222333', (string) $conversation->channel_id);

        $other = new Customer();
        $other->first_name = 'Somebody';
        $other->last_name  = 'Else';
        $other->save();

        $conversation->changeCustomer('', $other, $this->agent());

        $this->assertSame(
            '+34611222333',
            (string) $conversation->fresh()->channel_id,
            'the column no longer says the number our replies go to'
        );
    }

    /** A number change as Meta announces it, with the old identifier in `from`. */
    protected function numberChangePayload(WhatsAppAccount $account, string $wamid, string $old, string $new): array
    {
        return [
            'object' => 'whatsapp_business_account',
            'entry'  => [[
                'id'      => $account->waba_id,
                'changes' => [[
                    'value' => [
                        'messaging_product' => 'whatsapp',
                        'metadata'          => [
                            'display_phone_number' => ltrim($account->phone_number, '+'),
                            'phone_number_id'      => $account->phone_number_id,
                        ],
                        'messages' => [[
                            'from'      => $old,
                            'id'        => $wamid,
                            'timestamp' => (string) time(),
                            'type'      => 'system',
                            'system'    => [
                                'body'  => 'User Pau Ferrer changed from ' . $old . ' to ' . $new,
                                'wa_id' => $new,
                                'type'  => 'user_changed_number',
                            ],
                        ]],
                    ],
                    'field' => 'messages',
                ]],
            ]],
        ];
    }

    /**
     * Another chat module's conversation, holding a value in the same core
     * column on its own channel.
     */
    protected function otherModulesConversation(WhatsAppAccount $account, string $value): Conversation
    {
        $customer = new Customer();
        $customer->first_name = 'Elsewhere';
        $customer->save();

        $other = new Conversation();
        $other->type           = Conversation::TYPE_CHAT;
        $other->channel        = 99;
        $other->channel_id     = $value;
        $other->state          = Conversation::STATE_PUBLISHED;
        $other->status         = Conversation::STATUS_ACTIVE;
        $other->subject        = 'PHPUnit, another chat module';
        $other->mailbox_id     = $account->mailbox_id;
        $other->customer_id    = $customer->id;
        $other->customer_email = '';
        $other->source_via     = Conversation::PERSON_CUSTOMER;
        $other->source_type    = Conversation::SOURCE_TYPE_API;
        $other->preview        = 'x';
        $other->save();

        return $other;
    }

    /**
     * The three channel checks that keep this module off another chat
     * module's conversations. Each could be removed with the whole suite
     * green (whole-release review of 3.2.0, by mutation), and each protects
     * the same thing: a phone number is a plausible identifier for several
     * chat modules, and this one must never stamp, forget, rewrite or erase
     * a conversation that is not on its channel.
     */
    public function test_stamp_leaves_another_channels_conversation_alone()
    {
        $this->requireColumn();
        $account = $this->createTestAccount();
        $other   = $this->otherModulesConversation($account, 'theirs');

        $this->assertFalse(ConversationIdentity::stamp($other, '+34611222333'));
        $this->assertSame('theirs', (string) $other->channel_id);
    }

    public function test_hold_leaves_another_channels_conversation_alone()
    {
        $this->requireColumn();
        $account = $this->createTestAccount();
        $other   = $this->otherModulesConversation($account, '+34611222333');

        $this->assertFalse(ConversationIdentity::hold($other, '+34655444555'));
        $this->assertSame('+34611222333', (string) $other->fresh()->channel_id);
    }

    public function test_rewrite_and_erasure_leave_another_channels_conversation_alone()
    {
        $this->requireColumn();
        $account = $this->createTestAccount();
        $other   = $this->otherModulesConversation($account, '+34611222333');

        $this->assertSame(0, ConversationIdentity::countHeldWith(['+34611222333']));
        ConversationIdentity::rewrite('+34611222333', '+34655444555');
        ConversationIdentity::clear(['+34611222333']);

        $this->assertSame('+34611222333', (string) $other->fresh()->channel_id);
    }

    /**
     * Two spellings of one number are one number here too, by the same rule
     * the inbound match uses. A strict comparison would read a conversation
     * held with '+34611222333' as held with another number when the reply
     * path asks with '34611222333', and refuse a reply that is fine
     * (whole-release review of 3.2.0, by mutation).
     */
    public function test_another_spelling_of_the_same_number_is_not_another_number()
    {
        $this->requireColumn();
        $conversation = new Conversation();
        $conversation->channel_id = '+34611222333';

        $this->assertFalse(ConversationIdentity::heldWithAnotherNumber($conversation, '34611222333'));
        $this->assertFalse(ConversationIdentity::heldWithAnotherNumber($conversation, '0034611222333'));
        $this->assertTrue(ConversationIdentity::heldWithAnotherNumber($conversation, '+34611222444'));
    }

    /**
     * hold() writes the column by id, so the copy the caller is holding has
     * to follow, or the rest of the request goes on reading a number the
     * database no longer has. A business-scoped ID is never written: null
     * stands for it (the rule at the top of ConversationIdentity).
     */
    public function test_hold_also_updates_the_copy_in_memory()
    {
        $this->requireColumn();
        $account      = $this->createTestAccount();
        $conversation = $this->otherModulesConversation($account, '+34611222555');
        Conversation::where('id', $conversation->id)->update(['channel' => WhatsAppAccount::CHANNEL]);
        $conversation = Conversation::find($conversation->id);

        $this->assertTrue(ConversationIdentity::hold($conversation, '+34611222666'));
        $this->assertSame('+34611222666', Conversation::where('id', $conversation->id)->value('channel_id'));
        $this->assertSame('+34611222666', $conversation->channel_id, 'the caller still holds the old number');

        $this->assertTrue(ConversationIdentity::hold($conversation, null));
        $this->assertNull(Conversation::where('id', $conversation->id)->value('channel_id'));
        $this->assertNull($conversation->channel_id);
    }

    /** The agent who makes a change of customer. */
    protected function agent(): \App\User
    {
        return $this->makeAdminUser();
    }
}
