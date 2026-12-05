<?php

namespace Modules\MetaWhatsApp\Support;

use App\Conversation;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;

/**
 * Which number an agent's reply goes to (#76).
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
 * 3. only when steps 1 and 2 found no number: if the customer was changed
 *    between the agent pressing send and the hook running, nothing, because
 *    no step left can name a number without guessing;
 * 4. the WhatsApp rows of the conversation's current customer: one is the
 *    number, several or none are refused.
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
 */
class ReplyRecipient
{
    const SEVERAL_NUMBERS  = 'metawhatsapp::metawhatsapp.not_sent_several_numbers';
    const NO_PHONE         = 'metawhatsapp::metawhatsapp.not_sent_no_phone';
    const CUSTOMER_CHANGED = 'metawhatsapp::metawhatsapp.not_sent_customer_changed';

    const TEMPLATE_SEVERAL_NUMBERS = 'metawhatsapp::metawhatsapp.template_several_numbers';
    const TEMPLATE_NO_PHONE        = 'metawhatsapp::metawhatsapp.template_no_phone';

    /**
     * @param Conversation $current          the conversation as it is now in the database
     * @param int|null     $queuedCustomerId the customer of the copy the queue carried, null when it had none
     *
     * @return array ['phone' => ?string, 'refusal' => ?string], exactly one of them set
     */
    public static function choose(Conversation $current, ?int $queuedCustomerId): array
    {
        // 1 and 2. The number that wrote last, or the held number only when
        // nothing ever came in (B1). The rule lives in answeringNumber(),
        // which the change of customer reads too.
        $phone = ConversationIdentity::answeringNumber($current, WhatsAppMessage::lastInbound($current->id));
        if ($phone !== null) {
            return self::phone($phone);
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
            return self::phone((string) $numbers->first());
        }

        return self::refusal($numbers->count() > 1 ? self::SEVERAL_NUMBERS : self::NO_PHONE);
    }

    /**
     * The number a template goes to: choose() with the conversation's own
     * current customer, so step 3 never fires (3.7.0 review of #76). The
     * refusal is a template refusal key: TEMPLATE_SEVERAL_NUMBERS when the
     * card has several numbers, TEMPLATE_NO_PHONE for any other reason.
     *
     * @return array ['phone' => ?string, 'refusal' => ?string], exactly one of them set
     */
    public static function forTemplate(Conversation $current): array
    {
        $choice = self::choose($current, $current->customer_id !== null ? (int) $current->customer_id : null);
        if ($choice['refusal'] === null) {
            return $choice;
        }

        return self::refusal($choice['refusal'] === self::SEVERAL_NUMBERS ? self::TEMPLATE_SEVERAL_NUMBERS : self::TEMPLATE_NO_PHONE);
    }

    private static function phone(string $phone): array
    {
        return ['phone' => $phone, 'refusal' => null];
    }

    private static function refusal(string $key): array
    {
        return ['phone' => null, 'refusal' => $key];
    }
}
