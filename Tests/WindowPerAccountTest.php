<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Conversation;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Support\WindowState;

/**
 * #103, point 1: Meta counts the 24-hour window per business number and
 * customer, so both clocks count the last message the sending account
 * received, not the last inbound of any account in the conversation.
 *
 * The recipient keeps its own rule (the last inbound of the whole
 * conversation, #76), which the last test pins so the two do not merge.
 */
class WindowPerAccountTest extends TestCase
{
    use DatabaseTransactions;

    private const CONVERSATION = 777301;

    protected function inbound(WhatsAppAccount $account, int $conversationId, string $wamid, $sentAt, $createdAt = null): WhatsAppMessage
    {
        $row = WhatsAppMessage::create([
            'wamid'           => $wamid,
            'account_id'      => $account->id,
            'conversation_id' => $conversationId,
            'contact_phone'   => '34611222333',
            'direction'       => WhatsAppMessage::DIRECTION_INBOUND,
            'status'          => WhatsAppMessage::STATUS_RECEIVED,
        ]);

        // Through the query builder: created_at is managed by the model and
        // would be overwritten on save.
        WhatsAppMessage::where('id', $row->id)->update([
            'meta_sent_at' => $sentAt,
            'created_at'   => $createdAt ?: $sentAt,
        ]);

        return $row->fresh();
    }

    /** The old account wrote 30 hours ago, the new one an hour ago. */
    protected function twoAccounts(): array
    {
        $old = $this->createTestAccount(['phone_number' => '+34600111001']);
        $new = $this->createTestAccount(['phone_number' => '+34600111002']);

        $this->inbound($old, self::CONVERSATION, 'wamid.per-account-old', now()->subHours(30));
        $this->inbound($new, self::CONVERSATION, 'wamid.per-account-new', now()->subHour());

        return [$old, $new];
    }

    protected function conversation(int $id): Conversation
    {
        $conversation     = new Conversation();
        $conversation->id = $id;

        return $conversation;
    }

    public function test_clock_b_counts_the_sending_accounts_last_inbound()
    {
        [$old, $new] = $this->twoAccounts();

        $this->assertTrue(
            WhatsAppMessage::windowExpired(self::CONVERSATION, $old),
            'the window of an account the customer last wrote to 30 hours ago is held open by another account'
        );
        $this->assertFalse(
            WhatsAppMessage::windowExpired(self::CONVERSATION, $new),
            'the window of the account the customer wrote to an hour ago reads as closed'
        );
    }

    public function test_clock_a_counts_the_sending_accounts_last_inbound()
    {
        [$old, $new] = $this->twoAccounts();

        $this->assertLessThan(
            0,
            WhatsAppMessage::realWindowRemainingMinutes(self::CONVERSATION, $old),
            'Clock A of the old account counts from another account\'s message'
        );

        $remaining = WhatsAppMessage::realWindowRemainingMinutes(self::CONVERSATION, $new);
        $this->assertGreaterThanOrEqual(1378, $remaining);
        $this->assertLessThanOrEqual(1380, $remaining);
    }

    /** And the clock the agent sees asks with the account it is given. */
    public function test_the_rendered_clock_follows_the_sending_account()
    {
        [$old, $new] = $this->twoAccounts();
        $conversation = $this->conversation(self::CONVERSATION);

        $this->assertSame('', WindowState::renderClock($conversation, $old));
        $this->assertNotSame('', WindowState::renderClock($conversation, $new));
    }

    /**
     * A conversation moved to the mailbox of an account the customer never
     * wrote to: the window is closed for that account, which is what MarkoD
     * agreed in point 4 of #103 (templates pass, free text would be 131047).
     */
    public function test_an_account_the_customer_never_wrote_to_sees_the_window_closed()
    {
        $this->twoAccounts();
        $stranger = $this->createTestAccount(['phone_number' => '+34600111003']);

        $this->assertTrue(WhatsAppMessage::windowExpired(self::CONVERSATION, $stranger));
        $this->assertNull(WhatsAppMessage::realWindowRemainingMinutes(self::CONVERSATION, $stranger));
        $this->assertNull(WhatsAppMessage::lastInboundAt(self::CONVERSATION, $stranger->id));
        $this->assertNull(WhatsAppMessage::lastInboundForWindow(self::CONVERSATION, $stranger->id));
        $this->assertSame('', WindowState::renderClock($this->conversation(self::CONVERSATION), $stranger));
    }

    /**
     * The time and the row come from the same rule (mirrors
     * LastInboundRuleTest::test_the_time_and_the_message_come_from_the_same_row):
     * within one account the row written last is not the message sent last,
     * and a newer row of another account must not answer at all.
     */
    public function test_the_window_time_and_row_come_from_the_same_rule()
    {
        $account = $this->createTestAccount(['phone_number' => '+34600111004']);
        $other   = $this->createTestAccount(['phone_number' => '+34600111005']);

        // Sent last, written first.
        $this->inbound($account, self::CONVERSATION, 'wamid.window-sent-last', now()->subHours(2), now()->subHours(2));
        // Sent first, written last (a delivery Meta retried).
        $this->inbound($account, self::CONVERSATION, 'wamid.window-written-last', now()->subHours(5), now()->subMinutes(10));
        // Newer than both, on another account.
        $this->inbound($other, self::CONVERSATION, 'wamid.window-other-account', now()->subMinutes(5));

        $row = WhatsAppMessage::lastInboundForWindow(self::CONVERSATION, $account->id);

        $this->assertNotNull($row);
        $this->assertEquals('wamid.window-sent-last', $row->wamid);
        $this->assertEquals(
            $row->meta_sent_at->toDateTimeString(),
            WhatsAppMessage::lastInboundAt(self::CONVERSATION, $account->id),
            'lastInboundAt() answers with a different row than lastInboundForWindow()'
        );
    }

    /** The recipient still comes from the last inbound of any account (#76). */
    public function test_the_recipients_last_inbound_stays_across_accounts()
    {
        $this->twoAccounts();

        $this->assertEquals(
            'wamid.per-account-new',
            WhatsAppMessage::lastInbound(self::CONVERSATION)->wamid
        );
    }
}
