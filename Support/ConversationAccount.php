<?php

namespace Modules\MetaWhatsApp\Support;

use App\Conversation;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;

/**
 * Which account sends for a conversation, and whether the conversation is the
 * module's (#103, point 1).
 *
 * One rule for every sender: the account of the mailbox the conversation is
 * in now. The reply, the banner, the clock, the template picker, the template
 * POST and the window-state endpoint all ask sending(), so a conversation
 * moved to another channel's mailbox is offered and sent templates from that
 * channel, the same one its replies leave from. Before 3.9.0 the banner,
 * the clock and the templates took the account of any message row of the
 * conversation, and could disagree with the reply.
 *
 * mailbox_id is unique on meta_whatsapp_accounts, so there is at most one.
 */
class ConversationAccount
{
    /**
     * The account of the conversation's current mailbox, or null when that
     * mailbox has none (an e-mail mailbox, or a channel that was deleted).
     * An inactive account is returned all the same: whoever sends leaves the
     * channel-inactive note it already leaves, and the banner says the
     * channel is stopped.
     */
    public static function sending(Conversation $conversation): ?WhatsAppAccount
    {
        return self::forMailbox($conversation->mailbox_id);
    }

    /**
     * The account of a mailbox, or null. The rule behind sending(), for a
     * caller that already holds the conversation's current mailbox (the
     * core's conversation hooks hand it over) and remembers the answer.
     */
    public static function forMailbox($mailboxId): ?WhatsAppAccount
    {
        if (!$mailboxId) {
            return null;
        }

        return WhatsAppAccount::where('mailbox_id', $mailboxId)->first();
    }

    /**
     * Whether the conversation has any meta_whatsapp_messages row, of any
     * direction and any account: the rule the window clock has always used to
     * tell the module's conversations. A conversation without rows (an e-mail
     * one moved into a WhatsApp mailbox, or one whose rows went with a deleted
     * channel) gets no clock, no banner and no template, so no template goes
     * to the number on the customer card.
     */
    public static function hasModuleRows(Conversation $conversation): bool
    {
        // account_id is not nullable, so a value means a row. Read as the
        // same single-column query the clock has always made, which
        // PageLookupTest counts (#54).
        return WhatsAppMessage::where('conversation_id', $conversation->id)->value('account_id') !== null;
    }
}
