<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Customer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Support\CustomerMatcher;

/**
 * A conversation belongs to one WhatsApp identity, and since 3.9.0 that
 * includes a business-scoped ID (#75): a reply goes to the last inbound's ID
 * when it has no phone. The walk over a customer's conversations already
 * skipped one holding another phone number, but compared nothing when the
 * message came with an ID only, so a message from person Y on X's customer
 * record joined X's conversation and the agent's answer to X went to Y.
 *
 * Every message enters through the signed webhook, with the queue run inline.
 *
 * Payload shapes, from Meta's archived page
 * (docs/referencia/meta-whatsapp-docs-2026-11-22/business-scoped-user-ids.md):
 * `contacts[].user_id` is the BSUID (:220), `from_user_id` is the BSUID
 * (:227, :252), the BSUID format is `US.` and digits (:284), and
 * `user_changed_user_id` carries `user_id` and `previous_user_id` with no
 * `from` when no phone can be shared (:1272-1327). That `from` is omitted
 * altogether on an ID-only message is the webhook references' warning quoted
 * in ProcessInboundWebhook (the `from_user_id` comment). Two people's IDs on
 * one customer record are set up by hand: that is what a manual merge or an
 * agent adding a number to a contact leaves (assumption, no Meta page covers
 * it).
 */
class ConversationPerBsuidTest extends TestCase
{
    use DatabaseTransactions;

    const BSUID_X = 'US.13491208655302741918';
    const BSUID_Y = 'US.27700000000000000042';
    const PHONE_X = '34611222333';

    protected function deliver(array $payload): void
    {
        \Queue::setDefaultDriver('sync');
        $body     = json_encode($payload);
        $response = $this->call('POST', $this->url('/meta-whatsapp/webhook'), [], [], [], $this->signedHeaders($body), $body);
        $this->assertSame(200, $response->getStatusCode(), 'the webhook did not accept the message');
    }

    /** A message with a phone in `from` and the BSUID in the contact block. */
    protected function phoneAndBsuid(WhatsAppAccount $account, string $wamid, string $phone, string $bsuid): array
    {
        return $this->inboundPayload($account, $wamid, $phone, 'Hola', [[
            'profile' => ['name' => 'Pau'],
            'wa_id'   => $phone,
            'user_id' => $bsuid,
        ]]);
    }

    /** A message with no `from`: the sender is known by `from_user_id` only. */
    protected function idOnly(WhatsAppAccount $account, string $wamid, string $bsuid): array
    {
        $payload = $this->inboundPayload($account, $wamid, 'unused', 'Hola', [[
            'profile' => ['name' => 'Pau'],
            'user_id' => $bsuid,
        ]]);
        $message = &$payload['entry'][0]['changes'][0]['value']['messages'][0];
        unset($message['from']);
        $message['from_user_id'] = $bsuid;
        unset($message);

        return $payload;
    }

    protected function conversationOf(string $wamid): int
    {
        $row = WhatsAppMessage::where('wamid', $wamid)->first();
        $this->assertNotNull($row, 'the message ' . $wamid . ' was not filed');

        return (int) $row->conversation_id;
    }

    protected function customerOf(string $wamid): int
    {
        return (int) \App\Conversation::find($this->conversationOf($wamid))->customer_id;
    }

    public function test_a_message_from_another_id_on_the_same_record_does_not_join_a_phone_conversation()
    {
        $account = $this->createTestAccount();
        $this->deliver($this->phoneAndBsuid($account, 'wamid.pb1x', self::PHONE_X, self::BSUID_X));
        $customer = Customer::find($this->customerOf('wamid.pb1x'));
        CustomerMatcher::linkChannel($customer, WhatsAppAccount::CHANNEL_BSUID, self::BSUID_Y);

        $this->deliver($this->idOnly($account, 'wamid.pb1y', self::BSUID_Y));

        $this->assertSame($customer->id, $this->customerOf('wamid.pb1y'), 'the setup did not put Y on the same record');
        $this->assertNotSame(
            $this->conversationOf('wamid.pb1x'),
            $this->conversationOf('wamid.pb1y'),
            'Y joined X\'s conversation, so the reply to X would go to Y'
        );
    }

    public function test_a_message_from_another_person_with_a_phone_does_not_join_an_id_only_conversation()
    {
        $account = $this->createTestAccount();
        $this->deliver($this->idOnly($account, 'wamid.pb2y', self::BSUID_Y));
        $customer = Customer::find($this->customerOf('wamid.pb2y'));
        CustomerMatcher::linkChannel($customer, WhatsAppAccount::CHANNEL, '+' . self::PHONE_X);

        $this->deliver($this->phoneAndBsuid($account, 'wamid.pb2x', self::PHONE_X, self::BSUID_X));

        $this->assertSame($customer->id, $this->customerOf('wamid.pb2x'), 'the setup did not put X on the same record');
        $this->assertNotSame(
            $this->conversationOf('wamid.pb2y'),
            $this->conversationOf('wamid.pb2x'),
            'X joined Y\'s conversation, so the reply to Y would go to X'
        );
    }

    public function test_the_same_person_writing_with_the_id_only_joins_their_phone_conversation()
    {
        $account = $this->createTestAccount();
        $this->deliver($this->phoneAndBsuid($account, 'wamid.pb3a', self::PHONE_X, self::BSUID_X));

        $this->deliver($this->idOnly($account, 'wamid.pb3b', self::BSUID_X));

        $this->assertSame($this->conversationOf('wamid.pb3a'), $this->conversationOf('wamid.pb3b'));
    }

    /** History from before BSUIDs carries no ID, and it is not split. */
    public function test_rows_without_any_id_still_let_an_id_only_message_join()
    {
        $account = $this->createTestAccount();
        $this->deliver($this->inboundPayload($account, 'wamid.pb4a', self::PHONE_X, 'Hola'));
        $this->assertNull(WhatsAppMessage::where('wamid', 'wamid.pb4a')->first()->contact_user_id);
        $customer = Customer::find($this->customerOf('wamid.pb4a'));
        CustomerMatcher::linkChannel($customer, WhatsAppAccount::CHANNEL_BSUID, self::BSUID_X);

        $this->deliver($this->idOnly($account, 'wamid.pb4b', self::BSUID_X));

        $this->assertSame($this->conversationOf('wamid.pb4a'), $this->conversationOf('wamid.pb4b'));
    }

    public function test_after_meta_changes_the_id_the_new_id_still_joins_its_conversation()
    {
        $account = $this->createTestAccount();
        $this->deliver($this->phoneAndBsuid($account, 'wamid.pb5a', self::PHONE_X, self::BSUID_X));

        $system = $this->inboundPayload($account, 'wamid.pb5sys', 'unused', '');
        $message = &$system['entry'][0]['changes'][0]['value']['messages'][0];
        unset($message['from'], $message['text']);
        $message['type']   = 'system';
        $message['system'] = [
            'body'             => 'User changed from ' . self::BSUID_X . ' to ' . self::BSUID_Y,
            'user_id'          => self::BSUID_Y,
            'previous_user_id' => self::BSUID_X,
            'type'             => 'user_changed_user_id',
        ];
        unset($message);
        $this->deliver($system);

        $this->deliver($this->idOnly($account, 'wamid.pb5b', self::BSUID_Y));

        $this->assertSame($this->conversationOf('wamid.pb5a'), $this->conversationOf('wamid.pb5b'));
    }

    /**
     * A number change regenerates the BSUID, and Meta omits the previous one
     * "when the previous BSUID is unavailable" (:1268). The phone then moves
     * and the ID does not, so the person's next message carries the number
     * the conversation holds and an ID it has never seen. The number says it
     * is the same person.
     */
    public function test_a_message_with_the_conversations_own_number_and_a_new_id_still_joins()
    {
        $account = $this->createTestAccount();
        $this->deliver($this->phoneAndBsuid($account, 'wamid.pb6a', self::PHONE_X, self::BSUID_X));

        $this->deliver($this->phoneAndBsuid($account, 'wamid.pb6b', self::PHONE_X, self::BSUID_Y));

        $this->assertSame($this->conversationOf('wamid.pb6a'), $this->conversationOf('wamid.pb6b'));
    }

    /**
     * And the ID-only message that follows, once the record has learned the
     * new ID from that message, still joins: the conversation holds both IDs
     * of one person.
     */
    public function test_an_id_only_message_with_an_id_the_conversation_already_holds_joins()
    {
        $account = $this->createTestAccount();
        $this->deliver($this->phoneAndBsuid($account, 'wamid.pb7a', self::PHONE_X, self::BSUID_X));
        $this->deliver($this->phoneAndBsuid($account, 'wamid.pb7b', self::PHONE_X, self::BSUID_Y));

        $this->deliver($this->idOnly($account, 'wamid.pb7c', self::BSUID_Y));

        $this->assertSame($this->conversationOf('wamid.pb7a'), $this->conversationOf('wamid.pb7c'));
    }
}
