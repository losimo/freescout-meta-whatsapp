<?php

namespace Modules\MetaWhatsApp\Support;

use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;

/**
 * The blue tick on the customer's last message, once the agent's reply has
 * left (issue #23).
 *
 * Shared because it was written twice, one copy in the text job and one in
 * the media job, with the same query in both. That is the shape of the bug
 * that got reported four times (#18, #25, #28, #29): three jobs each holding
 * their own copy of one decision. The copies had already started to drift
 * from the window clock's idea of the last inbound message, which is what
 * this class and WhatsAppMessage::lastInbound() exist to stop.
 *
 * Meta's errors are ignored on purpose, and the client's own docblock says
 * why: a failure here costs the customer a tick and nothing else, and the
 * reply has already gone out by the time this runs.
 */
class ReadReceipt
{
    /**
     * Marked through the account that RECEIVED the message, not the one that
     * sent the reply (#103). After a conversation moves mailbox the reply
     * leaves through the new account, and Meta refuses to mark another
     * account's message as read, so the tick silently stopped.
     *
     * $clientFor builds a client for a given account; the jobs pass their own
     * apiClient() seam. When the receiving account is gone, switched off or
     * has unreadable credentials nothing is marked and nothing is thrown: the
     * reply has already left and counts as sent.
     *
     * @param callable $clientFor function (WhatsAppAccount): WhatsAppApiClient
     */
    public static function markLastInbound(callable $clientFor, int $conversationId): void
    {
        // Runs after OutboundRecord::sent(): nothing thrown here may fail or
        // retry the job, or the reply that already left would be sent again.
        try {
            $last = WhatsAppMessage::lastInbound($conversationId);

            if (!$last || !$last->wamid) {
                return;
            }

            $receiving = WhatsAppAccount::find($last->account_id);

            if (!$receiving || !$receiving->is_active || !$receiving->credentialsAreReadable()) {
                return;
            }

            $clientFor($receiving)->markAsRead($last->wamid);
        } catch (\Throwable $e) {
            return;
        }
    }
}
