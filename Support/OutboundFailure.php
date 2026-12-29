<?php

namespace Modules\MetaWhatsApp\Support;

use App\Thread;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;

/**
 * What a send that failed leaves behind (T04).
 *
 * The module already noted the refusals it decides itself: an inactive
 * channel, an erased contact, a contact with no phone number, an attachment
 * that no longer resolves. Every refusal that came back from Meta, or from
 * the module's own limits, wrote a row and a log line and nothing else. The
 * agent had written a reply and pressed send, FreeScout showed the thread the
 * way it shows a delivered one, and the only trace was a log line on the
 * server.
 *
 * The three outbound jobs each carried their own copy of the row writing,
 * differing only in the synthetic wamid and the attachment. That is the
 * shape that produced #28 and #29, so the copy lives here now and the jobs
 * pass what is theirs. A guard in Tests/RegressionGuardsTest.php fails if a
 * job writes one of these rows again on its own.
 *
 * The note goes through OutboundGuard::noteRefusal() and not through a copy
 * of it: that is where the marker and the one-note-per-reply rule live, and
 * a reply carrying three files would otherwise leave three identical notes.
 * The reporter's own patch wrote the note directly and asked for a single
 * note in the same breath.
 */
class OutboundFailure
{
    /**
     * The error code a job records when the channel's stored credentials
     * cannot be decrypted (#87). Within the 20 characters the column keeps.
     * Retrying cannot fix it, so the job records it and stops at once.
     */
    const CODE_CREDENTIALS_UNREADABLE = 'credentials_broken';

    /**
     * The error code the template job records when it started more than
     * PendingTemplate::CEILING seconds after the agent pressed send (#86).
     * By then another template may have gone out, so it sends nothing and
     * is not retried.
     */
    const CODE_WAITED_TOO_LONG = 'waited_too_long';

    /**
     * The error code a template job records when the conversation's mailbox
     * account is not the one the job was prepared with (#103), from
     * OutboundGuard::refuseIfAccountChanged(). Within the 20 characters.
     */
    const CODE_ACCOUNT_MISMATCH = 'account_mismatch';

    /**
     * The server-side line for that failure, in one copy for the three jobs.
     * Ids only: nothing of the ciphertext or the exception is logged.
     */
    public static function logCredentialsUnreadable(int $accountId, int $threadId): void
    {
        \Illuminate\Support\Facades\Log::error(
            '[MetaWhatsApp] Nothing sent: the channel credentials cannot be decrypted with the current APP_KEY. '
            . CredentialsUnreadable::HINT,
            ['account_id' => $accountId, 'thread_id' => $threadId]
        );
    }

    /**
     * Records a failed send: the row, then the note.
     *
     * Reopening the conversation goes with the note, inside
     * OutboundGuard::noteRefusal(), and after it is written: the note is the
     * only part the agent can see, so a core hook misbehaving during the
     * status change must not be what costs the trace.
     *
     * @param int|null $attachmentId       set by the media job, which fails per file
     * @param bool     $textWentSeparately the reply's text travelled as its
     *                                     own message, so this failure costs
     *                                     the file and not the whole reply
     * @param array    $meta               Meta's 'title' and 'details' for a
     *                                     refusal, which the note carries
     *                                     because the agent cannot read the
     *                                     server log (#67)
     */
    public static function record(
        int $accountId,
        Thread $thread,
        string $errorCode,
        ?string $toPhone,
        ?int $attachmentId = null,
        bool $textWentSeparately = false,
        array $meta = []
    ): void {
        // firstOrCreate and not create: the synthetic wamid is UNIQUE and
        // this can be reached twice for the same send, for instance on a
        // worker retry. With create the second one died on a duplicate key.
        //
        // The recipient as OutboundRecord::begin() stores it (#75): a phone in
        // contact_phone, a BSUID unmarked in contact_user_id.
        $values = ReplyRecipient::columnsOf($toPhone) + [
            'account_id'      => $accountId,
            'conversation_id' => $thread->conversation_id,
            'thread_id'       => $thread->id,
            'direction'       => WhatsAppMessage::DIRECTION_OUTBOUND,
            'status'          => WhatsAppMessage::STATUS_FAILED,
            'error_code'      => substr($errorCode, 0, 20),
        ];

        if ($attachmentId) {
            $values['attachment_id'] = $attachmentId;
        }

        // The row written before the send (#77) is settled rather than joined
        // by a second one: one reply, or one file of it, has one row, and the
        // readers in OutboundRecord count rows.
        $pending = OutboundRecord::pending($thread->id, $attachmentId);
        if ($pending) {
            // Erased while in flight: the identity stays off the row, the
            // phone and the BSUID both (#75). The erasure has already nulled
            // them on this row, and leaving the keys out keeps them null.
            if (OutboundRecord::wasErased($pending)) {
                unset($values['contact_phone'], $values['contact_user_id']);
            }
            $pending->fill($values);
            $pending->wamid = self::syntheticWamid($thread, $attachmentId);
            // The update binds contact_phone, and the database's message
            // spells it out: thrown on as the insert below is, without the
            // number and with no previous exception.
            try {
                $pending->save();
            } catch (QueryException $e) {
                throw new DatabaseErrorWithoutValues('[MetaWhatsApp] Could not settle the pending row as failed: ' . Logger::describe($e));
            }
        } else {
            $wamid = self::syntheticWamid($thread, $attachmentId);

            // Erased while in flight, with no row written before the send to
            // say so: the callers ask OutboundGuard::stillHoldsPhone() before
            // they get here, and an erasure can still land in between. A new
            // row would write the identity back where the erasure screen has
            // just reported it gone, so it is written without it (#75). The
            // same question the callers asked, phone or BSUID alike.
            if ($toPhone !== null && !OutboundGuard::stillHoldsPhone($toPhone)) {
                $values['contact_phone']   = null;
                $values['contact_user_id'] = null;
            }

            // Two runs of one reply can both fail before begin() and both
            // miss on the lookup inside firstOrCreate; the second insert hits
            // the unique wamid. That run recorded it and writes the note, so
            // this one stops quietly. Any other error is thrown on without
            // the database's message, which spells out the phone. The insert
            // runs in its own transaction, a savepoint when the caller has
            // one open, as in OutboundRecord::begin(): on PostgreSQL a failed
            // statement aborts the transaction around it.
            try {
                DB::transaction(function () use ($wamid, $values) {
                    WhatsAppMessage::firstOrCreate(['wamid' => $wamid], $values);
                });
            } catch (QueryException $e) {
                if (!OutboundRecord::isDuplicateKey($e)) {
                    // No previous exception: the worker's log line would
                    // print its message, bindings and all.
                    throw new DatabaseErrorWithoutValues('[MetaWhatsApp] Could not write the failed row: ' . Logger::describe($e));
                }

                Log::debug('[MetaWhatsApp] Another run already recorded this failed send: no second note', [
                    'account_id'    => $accountId,
                    'thread_id'     => $thread->id,
                    'attachment_id' => $attachmentId,
                ]);

                return;
            }
        }

        // The note also reopens the conversation, inside noteRefusal(): an
        // agent who replies and closes in one action is already elsewhere,
        // and a note in a closed conversation sits where nobody looks (#19).
        // It used to be done here, which left every refusal noted from
        // outside this class without it.
        $aboutOneFile = $attachmentId !== null && $textWentSeparately;

        [$key, $replace] = self::noteFor($errorCode, $aboutOneFile, $meta);

        // Nothing here has to ask whether an earlier note should be
        // overridden: noteRefusal() de-duplicates per reply and per reason,
        // so a note about one file does not silence the one that says the
        // whole reply was lost, and neither can write the same sentence
        // twice. The override that used to be passed from here did exactly
        // that on the commonest path of all, an inactive channel, where the
        // guard and the job report the same reason.
        OutboundGuard::noteRefusal($thread, 'metawhatsapp::metawhatsapp.' . $key, $replace);
    }

    /** Failed sends have no wamid from Meta, so the key is ours. */
    protected static function syntheticWamid(Thread $thread, ?int $attachmentId): string
    {
        return self::failedWamid((int) $thread->id, $attachmentId);
    }

    /** The id of a failed row that never got one from Meta. ConversationCleanup recognises it by this. */
    public static function failedWamid(int $threadId, ?int $attachmentId): string
    {
        return $attachmentId
            ? 'failed-thread-' . $threadId . '-att-' . $attachmentId
            : 'failed-thread-' . $threadId;
    }

    /**
     * The note's wording for an error code, and what to fill into it.
     *
     * Deliberately not the async_delivery_failed key the reporter's patch
     * reused: its text says "after it was initially accepted for sending",
     * which for a refusal that happened on the spot is simply false.
     *
     * The second argument says whether what was lost is one file or the whole
     * reply, and it is not the same question as "did a file fail". A reply
     * whose text rides the first attachment loses everything when that
     * attachment does, so there the honest note is still "nothing arrived".
     * The file wording is for when the text travelled as its own message,
     * which the caller knows and this class cannot.
     *
     * The first attempt at this derived the flag from the attachment alone,
     * and the review caught it promising the text "may have gone out on its
     * own" in precisely the case where it had not. The test written with it
     * encoded the same mistake.
     *
     * @param bool  $aboutOneFile only a file was lost, the text went on its own
     * @param array $meta         Meta's 'title' and 'details', when it gave them
     *
     * @return array [translation key without namespace, replacements]
     */
    protected static function noteFor(string $errorCode, bool $aboutOneFile = false, array $meta = []): array
    {
        switch ($errorCode) {
            case 'account_inactive':
                return ['not_sent_channel_inactive', []];

            case 'window_expired':
            case DeliveryFailure::CODE_WINDOW_EXPIRED:
                return [$aboutOneFile ? 'not_sent_file_window_expired' : 'not_sent_window_expired', []];

            case 'size_exceeded':
                return ['not_sent_too_large', []];

            case 'template-not-configured':
                return ['not_sent_template_not_configured', []];

            case self::CODE_CREDENTIALS_UNREADABLE:
                return ['not_sent_credentials_unreadable', []];

            case self::CODE_WAITED_TOO_LONG:
                return ['not_sent_template_waited_too_long', []];

            case self::CODE_ACCOUNT_MISMATCH:
                return ['not_sent_account_mismatch', []];

            case 'transient':
                return [$aboutOneFile ? 'not_sent_file_retries_exhausted' : 'not_sent_retries_exhausted', []];
        }

        // Meta can answer that it refused without saying why, so the note
        // must not promise a code it does not have.
        if ($errorCode === '') {
            return [$aboutOneFile ? 'not_sent_file_meta_refused' : 'not_sent_meta_refused', []];
        }

        // Meta's code and title, then what kind of problem it is, Meta's own
        // explanation and what to do about it (#67). The de-duplication in
        // noteRefusal() keys on the translation key, not on these values, so
        // a second refusal of the same reply with other words is still one
        // note.
        $title = trim((string) ($meta['title'] ?? ''));

        return [
            $aboutOneFile ? 'not_sent_file_meta_error' : 'not_sent_meta_error',
            [
                'error'  => $title !== '' ? $errorCode . ' (' . $title . ')' : $errorCode,
                // Translated here, before noteRefusal() sees it, so it is
                // built in the installation's language here too (#90).
                'advice' => NoteLanguage::build(function () use ($errorCode, $meta) {
                    return MetaErrorCodes::noteAdvice($errorCode, $meta['details'] ?? null);
                }),
            ],
        ];
    }
}
