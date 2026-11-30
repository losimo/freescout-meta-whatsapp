<?php

namespace Modules\MetaWhatsApp\Support;

use App\Conversation;
use App\Customer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;

/**
 * What an agent's "Change customer" does to a WhatsApp conversation (#76).
 *
 * Reading 1, settled with MarkoD on #76: the number that wrote is the fact,
 * and the customer card it sat on is what the agent corrected. So the
 * identifier the conversation is held with follows the conversation to the
 * card the agent chose, and the reply keeps going to the number that wrote,
 * which is what the reply path always did.
 *
 * Steps 1 to 4 of MarkoD's list, the ones that take nothing from anyone:
 *
 * 1. The identifier moves to the new customer: the channel-103 row of the
 *    conversation's last inbound number, and the channel-104 rows of the
 *    business-scoped IDs seen with that number on this module's rows. For a
 *    conversation known only by a business-scoped ID, that row alone.
 * 2. `conversations.channel_id` is set to that number, where it used to be
 *    cleared, so the core and this module agree.
 * 3. The number is added to the new customer's phone list if it is not there.
 * 4. A note that names neither number, and an identity audit record.
 *
 * Steps 5 and 6, taking the number off the old card and moving its other
 * conversations, stay open on #76: on an installation that files two people
 * sharing a phone on two cards they would move one person's chats onto the
 * other's. So the old customer keeps their phone list and their
 * conversations.
 *
 * Changing the customer back moves the identifier back. The core's own
 * e-mail move fires the event once per conversation; the first moves the
 * rows and the rest find them in place and do nothing.
 */
class CustomerChange
{
    /**
     * Called from the core's ConversationCustomerChanged event. Inside
     * AgentNotifications::around() like every other entry point that can
     * write a note (#64), though this note notifies nobody.
     */
    public static function follow(Conversation $conversation, $previousCustomerId): void
    {
        AgentNotifications::around(function () use ($conversation, $previousCustomerId) {
            self::apply($conversation, $previousCustomerId);
        }, ['conversation_id' => $conversation->id, 'source' => 'customer change']);
    }

    protected static function apply(Conversation $conversation, $previousCustomerId): void
    {
        // Stamped with our channel, or older than v3.0.0, which did not stamp
        // it, and recognised by our own rows (code review of #76). Another
        // chat module's conversation is neither.
        $ours = (int) $conversation->channel === WhatsAppAccount::CHANNEL
            || (!$conversation->channel && WhatsAppMessage::lastInbound($conversation->id));
        if (!$ours) {
            return;
        }

        $customer = $conversation->customer_id ? Customer::find($conversation->customer_id) : null;

        if (!$customer || (int) $customer->id === (int) $previousCustomerId) {
            return;
        }

        [$phone, $bsuids] = self::identifiersOf($conversation);

        if ($phone === null && !$bsuids) {
            // A conversation that never had a message of ours, or whose
            // contact was erased: nothing says who it is held with.
            return;
        }

        $moved = [];

        DB::transaction(function () use ($conversation, $customer, $phone, $bsuids, &$moved) {
            if ($phone !== null && CustomerMatcher::giveChannel($customer, WhatsAppAccount::CHANNEL, $phone)) {
                $moved[] = WhatsAppAccount::CHANNEL;
            }

            $bsuidMoved = false;
            foreach ($bsuids as $bsuid) {
                $bsuidMoved = CustomerMatcher::giveChannel($customer, WhatsAppAccount::CHANNEL_BSUID, $bsuid) || $bsuidMoved;
            }
            if ($bsuidMoved) {
                $moved[] = WhatsAppAccount::CHANNEL_BSUID;
            }

            ConversationIdentity::hold($conversation, $phone);

            if ($phone !== null && CustomerMatcher::addPhone($customer, $phone)) {
                $customer->save();
            }
        });

        // The identifier has moved and is committed; what follows only tells
        // people. A failure here is said as what it is, and not as the move
        // failing (code review of #76).
        try {
            // Without notifying and without reopening, like the note of a
            // number change: the agent who made the change is the one reading
            // it. On every conversation whose customer changed, also those of
            // a batch move whose rows the first one already moved (code review
            // of #76); the audit record only where something moved.
            ConversationNote::write(
                $conversation,
                '[WhatsApp] ' . __('metawhatsapp::metawhatsapp.contact_moved_to_customer'),
                null,
                [],
                false
            );

            $account = WhatsAppAccount::where('mailbox_id', $conversation->mailbox_id)->first();
            if ($account) {
                foreach ($moved as $channel) {
                    IdentityChangeAudit::record($account, $channel, (int) $customer->id, IdentityChangeAudit::OUTCOME_CUSTOMER_CHANGED);
                }
            }
        } catch (\Throwable $e) {
            Log::error('[MetaWhatsApp] Change of customer: the identifier moved, but the note or the audit record could not be written', [
                'conversation_id' => $conversation->id,
                'error'           => get_class($e),
            ]);
        }

        Log::info('[MetaWhatsApp] Change of customer: the conversation\'s WhatsApp identifier moved with it', [
            'conversation_id' => $conversation->id,
            'customer_id'     => $customer->id,
            'channels'        => $moved,
        ]);
    }

    /**
     * The number the conversation is held with and the business-scoped IDs
     * seen with it, from this module's own rows: the last inbound message
     * decides, the rule the reply path uses. A conversation an agent created
     * has no inbound row, and then the core's column is the only record of
     * its number.
     *
     * @return array [?string phone, string[] business-scoped IDs]
     */
    protected static function identifiersOf(Conversation $conversation): array
    {
        $last = WhatsAppMessage::lastInbound($conversation->id);

        // The core's column when the last message names no number: a
        // conversation an agent created, or one whose contact writes by ID
        // alone now (code review of #76).
        $phone = $last && $last->contact_phone ? (string) $last->contact_phone : null;
        if ($phone === null) {
            $phone = ConversationIdentity::heldNumber($conversation);
        }

        // The business-scoped ID of the last message only: the person who
        // wrote now, which is who the agent chose a card for. Earlier rows of
        // the same conversation can hold a previous owner of a recycled
        // number (DeepSeek on lot 4; code review of #76 for other
        // conversations), and an ID that changed since is rewritten on those
        // rows by the identity-change path anyway.
        $bsuids = $last && $last->contact_user_id ? [(string) $last->contact_user_id] : [];

        return [$phone, $bsuids];
    }
}
