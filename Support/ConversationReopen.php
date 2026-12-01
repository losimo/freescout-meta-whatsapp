<?php

namespace Modules\MetaWhatsApp\Support;

use App\Conversation;
use App\Events\ConversationStatusChanged;
use Illuminate\Support\Facades\Log;

/**
 * When a failed delivery brings a conversation back into view (issue #19).
 *
 * The note the module writes is often the only trace of a reply that never
 * left, and it arrives when the agent has already moved on. On a closed
 * conversation that note would sit where nobody looks, so the conversation
 * goes back to active.
 *
 * Extracted from ProcessInboundWebhook, where it was protected and therefore
 * unreachable from the outbound jobs (issue T04). Copying it into them is the
 * pattern that produced #28 and #29, where each outbound job carried its own
 * copy of the account check and fixing one left the others untouched. A guard
 * in Tests/RegressionGuardsTest.php fails if a job grows its own copy again.
 */
class ConversationReopen
{
    /**
     * Brings a conversation back to active after a delivery failure.
     *
     * Uses the core's setStatus(), which moves the conversation to the right
     * folder; writing ->status directly would leave it in Closed. Moving it
     * recounts nothing, though: the sidebar reads the counts stored on each
     * folder, and the core recounts them through ConversationStatusChanged,
     * as ConversationsController does after a status change. That event
     * carries no user, unlike the conversation.status_changed action, which
     * the module stopped firing in 3.0.0 so that no agent is named as the
     * one who reopened it (#80). The assigned agent is not touched: reactivating
     * puts the conversation back in view, and reassigning it would be
     * deciding for the team.
     */
    public static function afterFailure(Conversation $conversation): void
    {
        // A conversation marked as spam or deleted must not be resurrected by
        // a delivery failure, and one that is already active has nothing to
        // do.
        //
        // Through CoreCompat rather than isActive()/isSpam(): since 1.8.234
        // another module can add statuses by hook, and the core's hasStatus()
        // resolves them to the standard status they imitate. With isActive()
        // a custom status behaving as active would not match and we would
        // reopen a conversation that was already open.
        if (CoreCompat::conversationHasStatus($conversation, [
            Conversation::STATUS_ACTIVE,
            Conversation::STATUS_SPAM,
        ])) {
            return;
        }

        if ((int) $conversation->state === Conversation::STATE_DELETED) {
            return;
        }

        $conversation->setStatus(Conversation::STATUS_ACTIVE);
        $conversation->save();

        // The recount runs code that is not ours: the core's listener, a
        // save per folder, and anything another module hangs on the event.
        // A throw here used to reach the job's AgentNotifications::around(),
        // which discards the note's notification, and skip the correction
        // of the note's status label. The note and the reopen are what
        // matter; a stale count is reported and left for the next recount.
        try {
            event(new ConversationStatusChanged($conversation));
        } catch (\Throwable $e) {
            Log::error('[MetaWhatsApp] The folder counters could not be recounted after a reopen', [
                'conversation_id' => $conversation->id,
                'error'           => Logger::describe($e),
            ]);
        }
    }
}
