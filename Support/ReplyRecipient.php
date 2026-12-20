<?php

namespace Modules\MetaWhatsApp\Support;

use App\Conversation;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;

/**
 * Where an agent's reply goes (#76, #75).
 *
 * The reply hook asks this and nothing else, so the rule lives in one place
 * (a guard in RegressionGuardsTest keeps it so). The number that wrote is the
 * fact and the customer card is what the agent corrected, as settled with
 * MarkoD on #76. In order:
 *
 * 1. the number of the conversation's last inbound message;
 * 2. only when the conversation has no inbound message at all, the number
 *    the conversation is held with (ConversationIdentity::heldNumber(), the
 *    core's conversations.channel_id, null on cores without that column);
 * ID only (3.9.0, #75): when the conversation has inbound messages and the
 *    last one carries a business-scoped ID (BSUID) and no number, that ID,
 *    whatever account sends: Meta lets any number of the portfolio write to
 *    it. It is taken from that message (contact_user_id) and never from the
 *    card, whose channel 104 row this class does not read. No step after
 *    this one can tie a number to the person who wrote (B1), so it comes
 *    before steps 3 and 4. A last row with neither a number nor an ID
 *    (emptied by the erasure screen), or with an ID that is only spaces, is
 *    refused at the same point with NO_PHONE;
 * 3. only when the conversation has no inbound message and step 2 found
 *    no number: if the customer was changed between the agent pressing send
 *    and the hook running, nothing, because no step left can name a number
 *    without guessing;
 * 4. the WhatsApp rows of the conversation's current customer: one is the
 *    number, several or none are refused.
 *
 * The result's `to` is a phone number or a BSUID with BSUID_MARK in front.
 * The module tells a phone from an ID by where it was stored, never by how
 * it looks (PersonalDataErasure, the US.34611222333 incident), and this
 * class is the only one that knows the value came from contact_user_id, so
 * it marks it. recipientOf() is the only reader of the mark, and a guard in
 * RegressionGuardsTest keeps the mark's text inside this file. The mark
 * never reaches a column, a payload, a note or a log line: whoever needs the
 * value asks recipientOf() for the bare one. The queued jobs carry `to` in
 * their $toPhone property, whose name is part of the queue format.
 *
 * B1: step 2 is skipped when the conversation has inbound rows and the last
 * one carries no number (a BSUID only). The inbound path does not compare
 * the held number with the sender when the message has no number, so the
 * held number may belong to another person on the same card.
 *
 * S1: a conversation with no stamp and no rows whose customer changed during
 * the undo delay has no held number and only the new customer's card, which
 * says nothing about who the agent was writing to. It is refused with its
 * own note instead of going to the new card's number or the old one's.
 *
 * It does not call ConversationIdentity::isOurs(): whether the reply may go
 * out over WhatsApp at all is the hook's question, answered before this.
 *
 * A template send (the banner and the picker) asks forTemplate(), the same
 * order without step 3: it is sent in the request, so there is no queued
 * copy, and the conversation is read as it is now.
 *
 * ID_ONLY and TEMPLATE_ID_ONLY are no longer returned since 3.9.0. The
 * constants and their language keys stay until 4.0.0 (#79).
 */
class ReplyRecipient
{
    const SEVERAL_NUMBERS  = 'metawhatsapp::metawhatsapp.not_sent_several_numbers';
    const NO_PHONE         = 'metawhatsapp::metawhatsapp.not_sent_no_phone';
    const CUSTOMER_CHANGED = 'metawhatsapp::metawhatsapp.not_sent_customer_changed';
    const ID_ONLY          = 'metawhatsapp::metawhatsapp.not_sent_id_only';

    const TEMPLATE_SEVERAL_NUMBERS = 'metawhatsapp::metawhatsapp.template_several_numbers';
    const TEMPLATE_NO_PHONE        = 'metawhatsapp::metawhatsapp.template_no_phone';
    const TEMPLATE_ID_ONLY         = 'metawhatsapp::metawhatsapp.template_id_only';

    /** What recipientOf() says a `to` is. */
    const TYPE_PHONE = 'phone';
    const TYPE_BSUID = 'bsuid';
    /** A marked value with nothing after the mark: no recipient at all. */
    const TYPE_NONE  = 'none';

    /**
     * Put in front of a BSUID in `to`. Its text appears nowhere else in the
     * module's code (RegressionGuardsTest).
     */
    private const BSUID_MARK = 'bsuid:';

    /**
     * @param Conversation $current          the conversation as it is now in the database
     * @param int|null     $queuedCustomerId the customer of the copy the queue carried, null when it had none
     *
     * @return array ['to' => ?string, 'refusal' => ?string], exactly one of them set; `to` is a phone or a marked BSUID, read it with recipientOf()
     */
    public static function choose(Conversation $current, ?int $queuedCustomerId): array
    {
        // 1 and 2. The number that wrote last, or the held number only when
        // nothing ever came in (B1). The rule lives in answeringNumber(),
        // which the change of customer reads too.
        $lastInbound = WhatsAppMessage::lastInbound($current->id);
        $phone       = ConversationIdentity::answeringNumber($current, $lastInbound);
        if ($phone !== null) {
            return self::to($phone);
        }

        // ID only (#75, 3.9.0). There is a last inbound message and it gave
        // no number: the person who wrote is known by the ID alone, so the
        // reply goes to that ID, taken from the message and never from the
        // held number or the card, which nothing ties to that person. A row
        // with no ID either was emptied by the erasure screen
        // (PersonalDataErasure): it is refused as having no number and never
        // reaches the card. The ID goes out as stored, never trimmed or cut.
        if ($lastInbound) {
            $bsuid = (string) $lastInbound->contact_user_id;

            return trim($bsuid) !== '' ? self::to(self::BSUID_MARK . $bsuid) : self::refusal(self::NO_PHONE);
        }

        // 3. The card the queued copy named is no longer the conversation's
        // (S1). Null on one side only is a change too: a customer attached
        // after a copy without one is not the person the agent wrote to.
        $currentCustomerId = $current->customer_id !== null ? (int) $current->customer_id : null;
        if ($queuedCustomerId !== $currentCustomerId) {
            return self::refusal(self::CUSTOMER_CHANGED);
        }

        // 4. The current customer's card, read now.
        $numbers = $current->customer_id
            ? \App\CustomerChannel::where('customer_id', $current->customer_id)
                ->where('channel', WhatsAppAccount::CHANNEL)
                ->pluck('channel_id')
            : collect();

        if ($numbers->count() === 1 && (string) $numbers->first() !== '') {
            return self::to((string) $numbers->first());
        }

        return self::refusal($numbers->count() > 1 ? self::SEVERAL_NUMBERS : self::NO_PHONE);
    }

    /**
     * Where a template goes: choose() with the conversation's own current
     * customer, so step 3 never fires (3.7.0 review of #76). The refusal is
     * a template refusal key: TEMPLATE_SEVERAL_NUMBERS when the card has
     * several numbers, TEMPLATE_NO_PHONE for any other reason.
     *
     * @return array ['to' => ?string, 'refusal' => ?string], exactly one of them set
     */
    public static function forTemplate(Conversation $current): array
    {
        $choice = self::choose($current, $current->customer_id !== null ? (int) $current->customer_id : null);
        if ($choice['refusal'] === null) {
            return $choice;
        }

        return self::refusal(
            $choice['refusal'] === self::SEVERAL_NUMBERS ? self::TEMPLATE_SEVERAL_NUMBERS : self::TEMPLATE_NO_PHONE
        );
    }

    /**
     * What a `to` from choose() or forTemplate() is, and its bare value: the
     * only reader of the mark. Everything that writes the recipient into a
     * payload, a column or a comparison asks this, and never looks at the
     * value itself.
     *
     * The value is not validated or trimmed: it came from Meta, and if Meta
     * refuses it the failure has its note like any other. A marked value
     * with nothing but spaces after the mark is TYPE_NONE: no recipient at
     * all. Every caller treats TYPE_NONE as no recipient and refuses the
     * send, never writing `to` or `recipient` from it, so Meta never gets
     * an empty `recipient`. choose() never returns one, but a queued job's
     * payload is not choose()'s to vouch for.
     *
     * @return array ['type' => TYPE_PHONE|TYPE_BSUID|TYPE_NONE, 'value' => string], value '' for TYPE_NONE
     */
    public static function recipientOf(string $to): array
    {
        if (strpos($to, self::BSUID_MARK) !== 0) {
            return ['type' => self::TYPE_PHONE, 'value' => $to];
        }

        $bsuid = (string) substr($to, strlen(self::BSUID_MARK));
        if (trim($bsuid) === '') {
            return ['type' => self::TYPE_NONE, 'value' => ''];
        }

        return ['type' => self::TYPE_BSUID, 'value' => $bsuid];
    }

    /**
     * Where a recipient is stored on a row of meta_whatsapp_messages (#75):
     * a phone in `contact_phone`, a BSUID unmarked in `contact_user_id`, the
     * other one null. `contact_user_id` is where the erasure screen looks for
     * a BSUID (PersonalDataErasure), so a marked value there would never be
     * found, and a BSUID in `contact_phone` would be taken for a number.
     * Null, or a mark with nothing after it, stores neither.
     *
     * @return array ['contact_phone' => ?string, 'contact_user_id' => ?string]
     */
    public static function columnsOf(?string $to): array
    {
        $recipient = $to === null ? ['type' => self::TYPE_NONE, 'value' => ''] : self::recipientOf($to);

        return [
            'contact_phone'   => $recipient['type'] === self::TYPE_PHONE ? $recipient['value'] : null,
            'contact_user_id' => $recipient['type'] === self::TYPE_BSUID ? $recipient['value'] : null,
        ];
    }

    private static function to(string $to): array
    {
        return ['to' => $to, 'refusal' => null];
    }

    private static function refusal(string $key): array
    {
        return ['to' => null, 'refusal' => $key];
    }
}
