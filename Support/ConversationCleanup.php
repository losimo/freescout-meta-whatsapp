<?php

namespace Modules\MetaWhatsApp\Support;

use App\Thread;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;

/**
 * What becomes of the module's rows when the core deletes conversations for
 * good (#104).
 *
 * The core deletes the attachments, the threads and the conversation and
 * knows nothing of meta_whatsapp_messages. A database can hand out a deleted
 * id again, and then the row left behind speaks for the wrong thread: a new
 * reply was taken for one already sent and never left. The row also kept the
 * customer's number after the conversation was gone.
 *
 * The rows are retired and not deleted: the monthly figure counts them, and
 * the message id, as a fingerprint, is what stops a redelivered webhook from
 * creating the customer again.
 *
 * It runs before the deletion because the core offers nothing after it, and
 * the core deletes with no transaction (Conversation::
 * deleteConversationsForever(), read on 1.8.256). If the core breaks half
 * way, the conversation stays where it was with its rows already retired:
 * deleting it again finishes the job. The rows are not restored, since the
 * person asked for the conversation to be gone for good.
 */
class ConversationCleanup
{
    /** Below the core's own Helper::IN_LIMIT, and what one transaction covers. */
    const CHUNK = 500;

    /**
     * Never throws: a module must not stop the core from emptying the trash.
     * A chunk that fails is logged and the next one goes on.
     *
     * @param mixed $conversationIds what conversations.before_delete_forever carries: the ids, all of them
     */
    public static function beforeDeletion($conversationIds): void
    {
        $all = array_values(array_unique(array_map('intval', (array) $conversationIds)));

        foreach (array_chunk($all, self::CHUNK) as $chunk) {
            try {
                DB::transaction(function () use ($chunk) {
                    self::retireByThread($chunk);
                    self::releaseByConversation($chunk);
                });
            } catch (\Throwable $e) {
                Log::error('[MetaWhatsApp] The rows of conversations being deleted could not be cleaned: the deletion goes on', [
                    'conversations' => count($chunk),
                    'error'         => Logger::describe($e),
                ]);
            }
        }
    }

    /**
     * The rows of the threads about to go, whatever conversation the row
     * names: after a merge the thread moves and the row does not.
     */
    private static function retireByThread(array $conversationIds): void
    {
        $threadIds = Thread::whereIn('conversation_id', $conversationIds)->pluck('id')->all();

        foreach (array_chunk($threadIds, self::CHUNK) as $ids) {
            WhatsAppMessage::whereIn('thread_id', $ids)->chunkById(self::CHUNK, function ($rows) {
                $rows->each(function (WhatsAppMessage $row) {
                    self::retire($row);
                });
            });
        }
    }

    /**
     * The rows that still name one of the conversations. One whose thread
     * lives on in a conversation that stays, because of an earlier merge,
     * only stops naming the one that goes; the rest have nothing left to
     * belong to. A thread of a later chunk of the same deletion counts as
     * living here, and its row is retired by its thread when that chunk comes.
     */
    private static function releaseByConversation(array $conversationIds): void
    {
        WhatsAppMessage::whereIn('conversation_id', $conversationIds)->chunkById(self::CHUNK, function ($rows) {
            $alive = Thread::whereIn('id', $rows->pluck('thread_id')->filter()->all())->pluck('id', 'id');

            foreach ($rows as $row) {
                if ($row->thread_id && $alive->has($row->thread_id)) {
                    $row->conversation_id = null;
                    $row->save();
                } else {
                    self::retire($row);
                }
            }
        });
    }

    private static function retire(WhatsAppMessage $row): void
    {
        // Before the columns it reads are emptied.
        $row->wamid = self::isOwnId($row)
            ? WhatsAppMessage::retiredWamid((int) $row->id)
            : WhatsAppMessage::erasedWamid((string) $row->wamid);

        $row->conversation_id = null;
        $row->thread_id       = null;
        $row->attachment_id   = null;
        $row->send_key        = null;
        $row->contact_phone   = null;
        $row->contact_user_id = null;
        $row->save();
    }

    /**
     * Whether the row's id is one of the module's and not Meta's, in clear or
     * as the fingerprint the erasure screen leaves. The module builds them
     * from the thread's id, so a reused thread builds the same one again: its
     * plain fingerprint would block the new row, or be claimed by the status
     * of the new send (OutboundRecord::claimForStatus()).
     */
    private static function isOwnId(WhatsAppMessage $row): bool
    {
        if (preg_match('/^(sending|failed)-thread-/', (string) $row->wamid)) {
            return true;
        }

        if (!$row->thread_id) {
            return false;
        }

        $threadId     = (int) $row->thread_id;
        $attachmentId = $row->attachment_id ? (int) $row->attachment_id : null;

        return in_array($row->wamid, [
            WhatsAppMessage::erasedWamid(OutboundRecord::pendingWamid($threadId, $attachmentId)),
            WhatsAppMessage::erasedWamid(OutboundFailure::failedWamid($threadId, $attachmentId)),
        ], true);
    }
}
