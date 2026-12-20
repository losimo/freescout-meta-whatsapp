<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Conversation;
use App\Customer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Support\ReplyRecipient;

/**
 * #75, 3.9.0. A reply or a template goes to the business-scoped ID (BSUID)
 * when the last inbound message carries that and no number, and the ID is
 * the message's, never the card's. The resolver marks it in `to`, and
 * ReplyRecipient::recipientOf() is the only reader of the mark.
 *
 * Here the resolver and recipientOf() are called directly. The same states
 * go through the doors in ReplyHookEventReplyOnlyTest (the real reply hook)
 * and TemplateRecipientTest (the banner render, the banner POST and the
 * picker POST).
 */
class BsuidRecipientTest extends TestCase
{
    use DatabaseTransactions;

    const PHONE       = '+34611222777';
    const OTHER_PHONE = '+34622333777';

    /** Meta's own example, docs/referencia/.../business-scoped-user-ids.md:37. */
    const BSUID        = 'US.13491208655302741918';
    /** A parent BSUID, business-scoped-user-ids.md:51. */
    const PARENT_BSUID = 'US.ENT.11815799212886844830';

    /** @var int */
    private $minutesAgo = 600;

    private function customer(array $phones = [], array $bsuids = []): Customer
    {
        $customer = new Customer();
        $customer->first_name = 'BSUID recipient';
        $customer->save();
        foreach ($phones as $phone) {
            \App\CustomerChannel::create($customer->id, WhatsAppAccount::CHANNEL, $phone);
        }
        foreach ($bsuids as $bsuid) {
            \App\CustomerChannel::create($customer->id, WhatsAppAccount::CHANNEL_BSUID, $bsuid);
        }

        return $customer;
    }

    private function conversation(WhatsAppAccount $account, Customer $customer): Conversation
    {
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
        $conversation->channel        = WhatsAppAccount::CHANNEL;
        $conversation->updateFolder();
        $conversation->save();

        return Conversation::find($conversation->id);
    }

    /** An inbound row, each one newer than the one before. */
    private function inbound(WhatsAppAccount $account, Conversation $conversation, ?string $phone, ?string $bsuid): void
    {
        $at = now()->subMinutes($this->minutesAgo--);
        WhatsAppMessage::create([
            'wamid'           => 'wamid.bsuid-recipient.' . uniqid('', true),
            'account_id'      => $account->id,
            'conversation_id' => $conversation->id,
            'contact_phone'   => $phone,
            'contact_user_id' => $bsuid,
            'direction'       => WhatsAppMessage::DIRECTION_INBOUND,
            'status'          => WhatsAppMessage::STATUS_RECEIVED,
            'meta_sent_at'    => $at,
        ]);
    }

    private function choose(Conversation $conversation): array
    {
        $current = Conversation::find($conversation->id);

        return ReplyRecipient::choose($current, $current->customer_id !== null ? (int) $current->customer_id : null);
    }

    // -----------------------------------------------------------------
    // recipientOf()
    // -----------------------------------------------------------------

    public function test_recipient_of_a_phone_is_the_phone_unchanged()
    {
        $this->assertSame(['type' => 'phone', 'value' => self::PHONE], ReplyRecipient::recipientOf(self::PHONE));
        $this->assertSame(['type' => 'phone', 'value' => '34611222777'], ReplyRecipient::recipientOf('34611222777'));
    }

    /**
     * A value is a BSUID by where it came from, never by how it looks
     * (PersonalDataErasure, the US.34611222333 incident): without the mark,
     * a value shaped like a BSUID is still a phone.
     */
    public function test_an_unmarked_value_shaped_like_a_bsuid_is_a_phone()
    {
        $this->assertSame(['type' => 'phone', 'value' => self::BSUID], ReplyRecipient::recipientOf(self::BSUID));
        $this->assertSame('phone', ReplyRecipient::recipientOf('BSUID:' . self::BSUID)['type'], 'the mark is matched in another case');
        $this->assertSame('phone', ReplyRecipient::recipientOf(' bsuid:' . self::BSUID)['type'], 'the mark is matched away from the start');
    }

    public function test_recipient_of_a_marked_bsuid_is_the_bare_bsuid()
    {
        $this->assertSame(['type' => 'bsuid', 'value' => self::BSUID], ReplyRecipient::recipientOf('bsuid:' . self::BSUID));
    }

    public function test_a_parent_bsuid_keeps_its_ent_part()
    {
        $this->assertSame(['type' => 'bsuid', 'value' => self::PARENT_BSUID], ReplyRecipient::recipientOf('bsuid:' . self::PARENT_BSUID));
    }

    /** Country code, ENT., and 128 characters: the longest Meta's format allows, 135 in all. */
    public function test_a_135_character_bsuid_is_never_cut()
    {
        $bsuid = 'US.ENT.' . str_repeat('a1B2', 32);
        $this->assertSame(135, strlen($bsuid));

        $this->assertSame(['type' => 'bsuid', 'value' => $bsuid], ReplyRecipient::recipientOf('bsuid:' . $bsuid));
    }

    /** Never `recipient: ""`: a mark with nothing after it is no recipient at all. */
    public function test_an_empty_or_blank_marked_bsuid_is_no_recipient()
    {
        foreach (['bsuid:', 'bsuid: ', "bsuid:  \t "] as $to) {
            $this->assertSame(['type' => 'none', 'value' => ''], ReplyRecipient::recipientOf($to), json_encode($to));
        }
    }

    // -----------------------------------------------------------------
    // The resolver
    // -----------------------------------------------------------------

    /** The phone first, as before 3.9.0, when the last inbound message carries both. */
    public function test_a_last_inbound_with_a_phone_and_a_bsuid_goes_to_the_phone()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->conversation($account, $this->customer([self::PHONE]));
        $this->inbound($account, $conversation, self::PHONE, self::BSUID);

        $this->assertSame(['to' => self::PHONE, 'refusal' => null], $this->choose($conversation));
        $this->assertSame(['to' => self::PHONE, 'refusal' => null], ReplyRecipient::forTemplate(Conversation::find($conversation->id)));
    }

    /** A customer who wrote with a number and then with a BSUID only is answered at the BSUID. */
    public function test_a_phone_then_a_bsuid_only_goes_to_the_bsuid()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->conversation($account, $this->customer([self::PHONE]));
        $this->inbound($account, $conversation, self::PHONE, null);
        $this->inbound($account, $conversation, null, self::BSUID);

        $choice = $this->choose($conversation);

        $this->assertNull($choice['refusal']);
        $this->assertSame(['type' => 'bsuid', 'value' => self::BSUID], ReplyRecipient::recipientOf($choice['to']));
        $this->assertSame($choice, ReplyRecipient::forTemplate(Conversation::find($conversation->id)));
    }

    /**
     * The BSUID is the message's. The card holds another BSUID (channel
     * 104) and a number; neither is taken, because nothing ties them to the
     * person who wrote last.
     */
    public function test_the_bsuid_comes_from_the_message_never_from_the_card()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->conversation($account, $this->customer([self::PHONE], ['US.CARD000000000000001']));
        $this->inbound($account, $conversation, null, self::PARENT_BSUID);

        $choice = $this->choose($conversation);

        $this->assertSame(['type' => 'bsuid', 'value' => self::PARENT_BSUID], ReplyRecipient::recipientOf((string) $choice['to']));
    }

    /** An erased last row is refused, and the card's channel 104 is not read in its place. */
    public function test_an_erased_last_inbound_never_falls_back_to_the_cards_bsuid()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->conversation($account, $this->customer([], ['US.CARD000000000000002']));
        $this->inbound($account, $conversation, null, null);

        $this->assertSame(['to' => null, 'refusal' => ReplyRecipient::NO_PHONE], $this->choose($conversation));
        $this->assertSame(['to' => null, 'refusal' => ReplyRecipient::TEMPLATE_NO_PHONE], ReplyRecipient::forTemplate(Conversation::find($conversation->id)));
    }

    /** An ID of spaces is no ID: refused as having no number, never `recipient: ""`. */
    public function test_a_blank_bsuid_on_the_last_inbound_is_refused_as_having_no_number()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->conversation($account, $this->customer([self::PHONE]));
        $this->inbound($account, $conversation, null, '   ');

        $this->assertSame(['to' => null, 'refusal' => ReplyRecipient::NO_PHONE], $this->choose($conversation));
        $this->assertSame(['to' => null, 'refusal' => ReplyRecipient::TEMPLATE_NO_PHONE], ReplyRecipient::forTemplate(Conversation::find($conversation->id)));
    }

    /**
     * The recipient is the last inbound message of any account (spec 3,
     * point 6): only the window counts per account. A conversation whose
     * last message came in on another number still goes to that BSUID.
     */
    public function test_the_bsuid_of_a_message_to_another_account_is_still_the_recipient()
    {
        $account = $this->createTestAccount();
        $other   = $this->createTestAccount(['phone_number' => '+34600111999']);
        $conversation = $this->conversation($account, $this->customer([self::PHONE]));
        $this->inbound($account, $conversation, self::PHONE, null);
        $this->inbound($other, $conversation, null, self::BSUID);

        $this->assertSame(
            ['type' => 'bsuid', 'value' => self::BSUID],
            ReplyRecipient::recipientOf((string) $this->choose($conversation)['to'])
        );
    }

    /** Neither resolver returns the ID-only refusals any more (#79 keeps their keys until 4.0.0). */
    public function test_the_id_only_refusals_are_no_longer_returned()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->conversation($account, $this->customer([self::PHONE, self::OTHER_PHONE]));
        $this->inbound($account, $conversation, null, self::BSUID);

        $this->assertNotSame(ReplyRecipient::ID_ONLY, $this->choose($conversation)['refusal']);
        $this->assertNotSame(ReplyRecipient::TEMPLATE_ID_ONLY, ReplyRecipient::forTemplate(Conversation::find($conversation->id))['refusal']);
        $this->assertSame(['to', 'refusal'], array_keys($this->choose($conversation)));
    }
}
