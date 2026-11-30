<?php

namespace Modules\MetaWhatsApp\Support;

use App\Thread;
use Illuminate\Support\Facades\Log;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;

/**
 * Whether a reply, or one file of it, already has its outbound row (#77).
 *
 * This question was written out ten times: in run() and runFailed() of the
 * three send jobs, in the media job's check for the text that did not fit as a
 * caption, and three times in the reply hook that decides whether to dispatch
 * at all. That is the shape that got one bug reported four times (#18, #25,
 * #28, #29), and #77 changes what the row means, from "Meta accepted this" to
 * "we tried this", so every reader has to move together. A guard in
 * Tests/RegressionGuardsTest.php fails if one of them writes the query again.
 *
 * A row in any status counts, a failed one included: the reply was dealt
 * with, and the agent was told if it did not go out. A text and each file are
 * counted apart, because a reply with three files sends up to four messages.
 */
class OutboundRecord
{
    /**
     * How long a `sending` row may still be a send in progress: the send's own
     * 15-second bound, with room for the upload before it and the queue around
     * it.
     */
    const IN_FLIGHT_SECONDS = 60;

    /** The reply's text, sent on its own or as the caption of its first file. */
    public static function textExists(int $threadId): bool
    {
        return WhatsAppMessage::where('thread_id', $threadId)
            ->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)
            ->whereNull('attachment_id')
            ->exists();
    }

    /**
     * Any row for the reply, text or file. The reply hook asks this for a
     * reply that has no files now: its only row may carry an attachment_id,
     * the text having ridden as that file's caption, and a file that stopped
     * resolving must not make the text go out a second time (code review of
     * #77).
     */
    public static function anyExists(int $threadId): bool
    {
        return WhatsAppMessage::where('thread_id', $threadId)
            ->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)
            ->exists();
    }

    /** One file of the reply. */
    public static function attachmentExists(int $threadId, int $attachmentId): bool
    {
        return WhatsAppMessage::where('thread_id', $threadId)
            ->where('attachment_id', $attachmentId)
            ->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)
            ->exists();
    }

    /**
     * The row a send writes before it calls Meta (#77).
     *
     * Before this, the row was written after Meta's 2xx, and anything that
     * threw in between, the insert included, left nothing for the check above
     * to find: the worker sent the message again, up to three times (#69,
     * #74). A row written first is found on any retry, whatever happened after
     * the call, including a worker killed half-way. Its wamid is ours until
     * Meta gives one, and it travels with the send as
     * `biz_opaque_callback_data`, so the status webhook can name the row even
     * when the answer to the send itself never arrived.
     */
    public static function begin(int $accountId, Thread $thread, string $toPhone, string $category, ?int $attachmentId = null): WhatsAppMessage
    {
        return WhatsAppMessage::create([
            'wamid'           => self::pendingWamid($thread->id, $attachmentId),
            'account_id'      => $accountId,
            'conversation_id' => $thread->conversation_id,
            'thread_id'       => $thread->id,
            'attachment_id'   => $attachmentId,
            'contact_phone'   => $toPhone,
            'direction'       => WhatsAppMessage::DIRECTION_OUTBOUND,
            'category'        => $category,
            'status'          => WhatsAppMessage::STATUS_SENDING,
        ]);
    }

    /**
     * Meta accepted it. The status only moves forward, and decided on the
     * database and not on the copy the job holds: Meta's status webhook can
     * have claimed this row through the callback data and moved it to
     * delivered, or failed, while the answer to the send was still on its
     * way, and the job's copy still says `sending` (external review of #77).
     * So `sent` replaces `sending` and nothing else, in one conditional
     * update.
     */
    public static function sent(WhatsAppMessage $row, string $wamid): void
    {
        $stored = WhatsAppMessage::find($row->id);

        // Gone: the channel was deleted while the send was in flight. Nothing
        // to settle, and nothing to throw, since Meta has accepted it and a
        // retry would report it as not sent.
        if (!$stored) {
            return;
        }

        self::learnWamid($row->id, $wamid);
        WhatsAppMessage::where('id', $row->id)
            ->where('status', WhatsAppMessage::STATUS_SENDING)
            ->update(['status' => WhatsAppMessage::STATUS_SENT]);

        // Meta accepted a send, so the error it reported for the channel
        // stops showing on the panel (#62). Dated by the acceptance, which is
        // now: an accepted send proves the channel works at the moment of the
        // answer, whenever it started (code review of #75).
        \Modules\MetaWhatsApp\Models\WhatsAppAccount::clearChannelError((int) $row->account_id, now());

        $fresh = $row->fresh();
        if ($fresh) {
            $row->setRawAttributes($fresh->getAttributes(), true);
        }
    }

    /**
     * Writes Meta's id onto a row, unless the erasure screen has cleaned the
     * row since it was written: Meta's id carries the phone number (T02), so
     * an erased row gets the fingerprint the erasure leaves instead. Decided
     * by the write itself, not by an earlier read, because an erasure can
     * land between the two (external review of #77).
     */
    private static function learnWamid(int $rowId, string $wamid): void
    {
        $written = WhatsAppMessage::where('id', $rowId)
            ->where('wamid', 'not like', WhatsAppMessage::ERASED_PREFIX . '%')
            ->update(['wamid' => $wamid]);

        if ($written === 0) {
            WhatsAppMessage::where('id', $rowId)
                ->where('wamid', 'like', WhatsAppMessage::ERASED_PREFIX . '%')
                ->update(['wamid' => WhatsAppMessage::erasedWamid($wamid)]);
        }
    }

    /**
     * Whether the erasure screen reached this row after it was written: it
     * replaces the wamid with a fingerprint and clears the phone. Whoever
     * settles a row later must not write either back.
     */
    public static function wasErased(WhatsAppMessage $row): bool
    {
        return strpos((string) $row->wamid, WhatsAppMessage::ERASED_PREFIX) === 0;
    }

    /**
     * The request left and no clear answer came back: the body went up and
     * the connection ended, Meta answered 5xx, or it answered 2xx without
     * saying which message. Meta may have delivered it, so it is not sent
     * again on its own; the row stays `sending` and the agent is told to check
     * before sending it again. The status webhook settles the row if Meta
     * delivered it after all.
     */
    public static function unconfirmed(WhatsAppMessage $row, Thread $thread, string $why): void
    {
        // Meta's status may have arrived first and confirmed it, through the
        // callback data: then there is nothing to doubt and nothing to tell
        // the agent (external review of #77).
        if (!WhatsAppMessage::where('id', $row->id)->where('status', WhatsAppMessage::STATUS_SENDING)->exists()) {
            return;
        }

        Log::error('[MetaWhatsApp] Send could not be confirmed: not sent again, the agent was told', [
            'account_id'    => $row->account_id,
            'thread_id'     => $thread->id,
            'attachment_id' => $row->attachment_id,
            'error'         => $why,
        ]);

        OutboundGuard::noteRefusal($thread, 'metawhatsapp::metawhatsapp.not_sent_unconfirmed');
    }

    /**
     * Nothing reached Meta, so the row goes and the retry may send. Without
     * this the retry would find the row and stop, and a send that never left
     * would be reported as one nobody could confirm.
     */
    public static function abandon(WhatsAppMessage $row): void
    {
        $row->delete();
    }

    /**
     * A run that finds the reply's row still `sending` did not see the send
     * finish: a worker killed after the call, or an answer lost. It must not
     * send, and the agent must know, once.
     */
    public static function noteIfUnconfirmed(int $threadId, ?int $attachmentId = null): void
    {
        $row = self::pending($threadId, $attachmentId);
        if (!$row) {
            return;
        }

        // A row this young may still be in flight in another run, the same
        // reply dispatched twice, or a job a second worker picked up again:
        // that run will settle it, or tell the agent itself (code review of
        // #77). A worker killed mid-send is retried after the queue's
        // retry_after, well past this.
        if ($row->created_at && $row->created_at->gt(now()->subSeconds(self::IN_FLIGHT_SECONDS))) {
            return;
        }

        OutboundGuard::noteRefusal(Thread::find($threadId), 'metawhatsapp::metawhatsapp.not_sent_unconfirmed');
    }

    /**
     * The row a status webhook is about when Meta's id for it was never learnt:
     * the answer to the send was lost, and the status carries back the
     * identifier the send went out with as `biz_opaque_callback_data` (#77).
     * The row learns Meta's id here, so every later status finds it directly.
     *
     * Only a row still `sending` of this channel, and only by the exact value:
     * Meta's reference does not promise the field on every status, and its
     * failed example has none, so a status without it leaves the row alone
     * rather than guessing which reply it was.
     */
    public static function claimForStatus(int $accountId, ?string $callbackData, string $wamid): ?WhatsAppMessage
    {
        if ($callbackData === null || strpos($callbackData, 'sending-thread-') !== 0) {
            return null;
        }

        // Also under the fingerprint the erasure screen leaves: an erasure
        // during the send rewrites the identifier Meta echoes back, and the
        // fingerprint of the same value is the same every time (external
        // review of #77).
        $row = WhatsAppMessage::whereIn('wamid', [$callbackData, WhatsAppMessage::erasedWamid($callbackData)])
            ->where('account_id', $accountId)
            ->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)
            ->where('status', WhatsAppMessage::STATUS_SENDING)
            ->first();

        if (!$row) {
            return null;
        }

        self::learnWamid($row->id, $wamid);

        return $row->fresh();
    }

    /** The reply's (or the file's) row while it is still `sending`. */
    public static function pending(int $threadId, ?int $attachmentId = null): ?WhatsAppMessage
    {
        $query = WhatsAppMessage::where('thread_id', $threadId)
            ->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)
            ->where('status', WhatsAppMessage::STATUS_SENDING);

        $attachmentId ? $query->where('attachment_id', $attachmentId) : $query->whereNull('attachment_id');

        return $query->first();
    }

    /** Ours until Meta gives one; also what Meta echoes back in its status webhook. */
    public static function pendingWamid(int $threadId, ?int $attachmentId = null): string
    {
        return $attachmentId
            ? 'sending-thread-' . $threadId . '-att-' . $attachmentId
            : 'sending-thread-' . $threadId;
    }
}
