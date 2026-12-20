<?php

namespace Modules\MetaWhatsApp\Support;

use App\Conversation;
use App\CustomerChannel;
use App\Thread;
use Illuminate\Support\Facades\Log;
use Modules\MetaWhatsApp\Support\ConversationReopen;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Support\ConversationNote;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;

/**
 * Single answer to "can this account send right now, and if not, what do
 * we leave behind" (issues #28 and #29).
 *
 * Each outbound job used to carry its own copy of the account check, and
 * each copy returned silently with a warning. Fixing one left the others
 * untouched, which is how the same defect was reported three times over:
 * templates in #28, then everything else in #29. The check lives here so
 * a job cannot drift away from its siblings, exactly as DeliveryFailure
 * did for error handling in #25.
 *
 * Refusing is not silent. The agent has already written a reply and, as
 * far as FreeScout is concerned, sent it: the thread exists and looks
 * delivered. Without a note in the conversation the only trace would be
 * a log line nobody reads at the moment it matters.
 */
class OutboundGuard
{
    const SUBJECT_MESSAGE  = 'message';
    const SUBJECT_MEDIA    = 'media';
    const SUBJECT_TEMPLATE = 'template';

    /** Marker used to keep one note per thread, not one per attachment. */
    const NOTE_MARKER = '[WhatsApp not sent]';

    /**
     * Key under threads.meta holding the id of the reply a note is about.
     *
     * Issue #51. The de-duplication used to be "any refusal note in this
     * conversation in the last five minutes", a stand-in for "the three
     * attachments of one reply" that also swallowed the second of two
     * different replies failing minutes apart.
     */
    const META_REFUSED_THREAD = 'mwa_refused_thread';

    /**
     * Key under threads.meta holding which refusal a note reports.
     *
     * The de-duplication is per reply and per reason, which is one rule in
     * place of the three attempts that came before it: a five minute window,
     * then one note per reply, then one note per reply with an override for
     * the worse news. The override wrote a second identical note on the
     * commonest path of all, an inactive channel, because the guard and the
     * job both report it with the same key.
     *
     * Per reply and per reason gives all of it at once: three attachments
     * failing the same way leave one note, a file-only refusal does not
     * silence the one that says the whole reply was lost, and nothing can
     * write the same sentence twice.
     */
    const META_REFUSED_REASON = 'mwa_refused_reason';

    /**
     * Returns the account when it is able to send, or null after logging
     * the refusal and leaving a visible note on the conversation.
     */
    public static function accountForSending(int $accountId, int $threadId, string $subject): ?WhatsAppAccount
    {
        $account = WhatsAppAccount::find($accountId);

        if ($account && $account->is_active) {
            return $account;
        }

        Log::error('[MetaWhatsApp] Nothing sent: the WhatsApp channel is missing or inactive', [
            'account_id' => $accountId,
            'thread_id'  => $threadId,
            'subject'    => $subject,
        ]);

        // Missing and inactive are not the same thing and the note used
        // to say they were: an agent whose channel had been deleted was
        // told to wait for an administrator to restore the connection,
        // which nobody was going to do. The log line above had the
        // distinction all along.
        $thread = Thread::find($threadId);
        if ($thread) {
            self::noteRefusal($thread, self::refusalNoteKey($account, $subject));
        }

        return null;
    }

    /**
     * Refuses, with one note, a send whose account is not the account of the
     * mailbox the conversation is in now. Returns true when the caller must
     * stop (#103, point 1; option A of the 3.9.0 review).
     *
     * A job carries the account it was prepared with, and handle() runs
     * later: after the core's undo delay, after a stopped worker resumes, or
     * months later from failed_jobs. The conversation can be moved to another
     * mailbox in between, and a job queued by 3.8.0 can hold another account
     * from the start, because the 3.8.0 template send took the account of any
     * message row of the conversation. Every other sender asks
     * ConversationAccount::sending(), so a job that sent from its own account
     * regardless would reach the customer from a channel the conversation no
     * longer belongs to. A mailbox with no account now (an e-mail one, or one
     * whose channel was deleted) does not coincide either and is refused the
     * same way.
     *
     * It is asked after accountForSending() has returned an active account,
     * so a missing or inactive job account keeps that method's note and this
     * never runs: one note per refusal. Old and new jobs alike, with no
     * property added to any of them.
     *
     * What is left behind follows refusalLeavesARow(): a reply or a file
     * leaves the note alone, a template also leaves its failed row, which is
     * what lets PendingTemplate see the template as finished so the agent can
     * send it again at once. The callers ask after the erasure check, so the
     * phone written into that row is one we still hold. Nothing is thrown,
     * so the worker does not retry it and failed() never adds a note.
     */
    public static function refuseIfAccountChanged(WhatsAppAccount $account, Thread $thread, string $subject, string $toPhone): bool
    {
        $conversation = Conversation::find($thread->conversation_id);
        if (!$conversation) {
            return false;
        }

        $current = ConversationAccount::sending($conversation);
        if ($current && (int) $current->id === (int) $account->id) {
            return false;
        }

        Log::error('[MetaWhatsApp] Nothing sent: the conversation\'s mailbox is not on the account this send was prepared with', [
            'account_id'         => $account->id,
            'mailbox_account_id' => $current ? $current->id : null,
            'thread_id'          => $thread->id,
            'subject'            => $subject,
        ]);

        if (self::refusalLeavesARow($account->id, $subject)) {
            OutboundFailure::record($account->id, $thread, OutboundFailure::CODE_ACCOUNT_MISMATCH, $toPhone);
        } else {
            self::noteRefusal($thread, 'metawhatsapp::metawhatsapp.not_sent_account_mismatch');
        }

        return true;
    }

    /**
     * Which sentence this refusal gets.
     *
     * Missing and inactive are not the same thing. A channel that is gone
     * will never send anything again; one that is switched off can, once an
     * administrator restores it, but nothing sends a refused reply or
     * template by itself then. Since #89 the reply hook dispatches only the
     * reply its event is for, so a reply refused here stays unsent like a
     * template does, and the note asks the agent to send it again once the
     * connection is back. The sentence that used to say the reply was kept,
     * `not_sent_channel_inactive_kept`, is no longer written (its key stays
     * until 4.0.0, so no translation is left holding an orphan).
     */
    protected static function refusalNoteKey(?WhatsAppAccount $account, string $subject): string
    {
        if (!$account) {
            return 'metawhatsapp::metawhatsapp.not_sent_channel_gone';
        }

        return 'metawhatsapp::metawhatsapp.not_sent_channel_inactive';
    }

    /**
     * Does a refusal for this subject leave a failed row behind?
     *
     * One place for a decision that three jobs held a copy of.
     *
     * With the channel merely switched off, a reply keeps no row. Until #89
     * that was what let the reply go out once an administrator reconnected,
     * because the reply hook dispatched any earlier reply without a row. The
     * hook now dispatches only the reply its event is for, so nothing will
     * re-send this one, and the row would have nothing to stop. Writing it
     * is not needed and is not done (decision 6 of the 3.5.0 spec): the note
     * is what tells the agent, and it asks for the reply to be sent again.
     * The hook's own refusal writes no row either, so both sides of the
     * dispatch end the same way.
     *
     * Two cases still leave one. A channel that is **gone** will never send
     * this reply, so the row is the record of that. And a **template** is
     * sent by an agent pressing a button, so the row is the only trace it
     * leaves.
     *
     * The third answer is a race and not a case. This question is only ever
     * asked where accountForSending() has already refused, and it refuses
     * only for a channel that is missing or inactive, so a channel that is
     * found **and active** by the time this runs is one an administrator
     * reconnected in between: the switched-off case arriving a second late,
     * which keeps no row like the case it belongs to.
     */
    public static function refusalLeavesARow(int $accountId, string $subject): bool
    {
        if ($subject === self::SUBJECT_TEMPLATE) {
            return true;
        }

        return WhatsAppAccount::find($accountId) === null;
    }

    /**
     * Whether we still hold the number this job is about to send to.
     *
     * The three outbound jobs bake the phone into their constructor and
     * are queued with the core's undo delay, so handle() runs later and
     * sometimes much later: a job that lands in failed_jobs can be
     * retried months afterwards. If an administrator answered a
     * right-of-erasure request in between, sending would reach the erased
     * person and write their phone back into our table, falsifying a
     * receipt that had already been handed over.
     *
     * This used to ask about the thread's CONVERSATION instead: whether it
     * still had any route to any customer. The two coincide in normal use,
     * which is why it survived a round of review, but they come apart as
     * soon as the conversation is moved onto a different customer, by the
     * core's "Change customer" or by Customer::mergeWith(). Then the
     * conversation has a perfectly good route, through the new customer's
     * own channel row, while the job is still carrying the erased number
     * and would deliver to it. The job acts on a value, so the guard has
     * to ask about that value.
     *
     * We cannot ask the direct question, "was this number erased?",
     * because answering it would mean keeping a list of erased numbers,
     * and a register of exactly the people who exercised this right is a
     * worse thing to hold than the data it replaces. So the question is
     * the one we can answer honestly from what is still here.
     *
     * The two sources are the same ones handleOutboundReplies() and
     * resolveModuleConversation() read the phone from in the first place,
     * so at the moment a job is queued this is true by construction, and
     * the only thing that makes it false is an erasure.
     *
     * **It covers business-scoped IDs too (#75), and keeps its name** because
     * three jobs and the guards in RegressionGuardsTest call it by it. A job
     * that carries a BSUID (ReplyRecipient's mark, read only by
     * ReplyRecipient::recipientOf()) is asked about the BSUID, unmarked: a
     * row of ours holding it in `contact_user_id`, or a customer channel 104
     * (WhatsAppAccount::CHANNEL_BSUID) with it, the two places the erasure
     * screen clears (PersonalDataErasure). Before this a BSUID was looked for
     * as a phone, never found, and every send to one was refused with the
     * erasure note. A mark with nothing after it holds nobody.
     */
    public static function stillHoldsPhone(string $toPhone): bool
    {
        $recipient = ReplyRecipient::recipientOf($toPhone);
        if ($recipient['value'] === '') {
            return false;
        }

        $bsuid  = $recipient['type'] === ReplyRecipient::TYPE_BSUID;
        $column = $bsuid ? 'contact_user_id' : 'contact_phone';

        if (WhatsAppMessage::where($column, $recipient['value'])->exists()) {
            return true;
        }

        // Deliberately not scoped to the conversation or its customer.
        // Erasure is global: it clears a person everywhere at once, so the
        // question has to be global too. Scoping it is what would start
        // refusing legitimate sends.
        return CustomerChannel::where('channel', $bsuid ? WhatsAppAccount::CHANNEL_BSUID : WhatsAppAccount::CHANNEL)
            ->where('channel_id', $recipient['value'])
            ->exists();
    }

    /**
     * Checks the contact route and, if it is gone, leaves the erasure
     * refusal note. Returns true when the caller must stop.
     *
     * This exists because `accountForSending()` returning null is itself
     * an early-return branch that every job takes before ever reaching
     * `stillHoldsPhone()`. That branch calls `recordFailure()`, which
     * writes the phone straight back into a `failed-thread-N` row: an
     * inactive account and an erasure can land in the same window (a
     * synchronous 190 deactivates the account, and this module has its
     * own UX for exactly that), so without this check a job could refuse
     * to send for one reason while still falsifying the receipt for the
     * other. The caller must consult this before `recordFailure()`, not
     * after, and skip the recording entirely when it returns true.
     */
    public static function refuseIfUnreachable(int $accountId, int $threadId, string $toPhone): bool
    {
        // The channel itself may be gone. Deleting a channel, or the
        // mailbox it is attached to, takes its message rows with it
        // (Support\ChannelTeardown), and a job queued before that still
        // carries the number: without this branch it reached
        // recordFailure() and wrote the phone straight back into a new
        // row, under the id of an account that no longer exists.
        if (!WhatsAppAccount::where('id', $accountId)->exists()) {
            self::noteRefusal(
                Thread::find($threadId),
                'metawhatsapp::metawhatsapp.not_sent_channel_gone'
            );

            return true;
        }

        if (self::stillHoldsPhone($toPhone)) {
            return false;
        }

        self::noteRefusal(
            Thread::find($threadId),
            'metawhatsapp::metawhatsapp.not_sent_contact_erased'
        );

        return true;
    }

    /**
     * Same note, other reasons.
     *
     * An inactive channel was never the only way for a reply to die quietly.
     * A contact with no phone number on file, or an attachment row that no
     * longer resolves, end the same way: the job returns, the thread sits in
     * FreeScout looking delivered, and nothing on screen says otherwise. The
     * reason differs, what the agent needs to know does not, so the note is
     * written in one place rather than copied per caller. That copying is
     * what produced #28 and #29.
     *
     * @param string $translationKey full key, so the caller states its reason
     * @param array  $replace        values for the key's own placeholders
     */
    public static function noteRefusal(?Thread $thread, string $translationKey, array $replace = []): void
    {
        if (!$thread || !$thread->conversation_id) {
            return;
        }

        $conversation = Conversation::find($thread->conversation_id);
        if (!$conversation) {
            return;
        }

        // One note per reply and per reason: a reply carrying three files
        // dispatches three jobs, and three identical notes would be worse
        // than none, while a note about one file must not silence the one
        // that says the whole reply was lost.
        //
        // Keyed on the reply's own id (issue #51), which replaced a five
        // minute window that also suppressed the second of two different
        // replies failing minutes apart. Two consequences worth stating: a
        // second reply gets its own note, and the suppression of a repeated
        // note no longer expires.
        //
        // Both values go in as strings and are matched with their quotes,
        // because the JSON of "mwa_refused_thread":1 is a prefix of
        // "mwa_refused_thread":123 and thread 1's note would have silenced
        // thread 123's. Laravel 5.5 encodes the cast array with a plain
        // json_encode, no spaces, and threads.meta is a text column, so the
        // stored form is exactly what is matched here.
        $alreadyNoted = Thread::where('conversation_id', $thread->conversation_id)
            ->where('type', Thread::TYPE_NOTE)
            ->where('meta', 'like', '%"' . self::META_REFUSED_THREAD . '":"' . $thread->id . '"%')
            ->where('meta', 'like', '%"' . self::META_REFUSED_REASON . '":"' . $translationKey . '"%')
            ->exists();

        if ($alreadyNoted) {
            self::bringBack($conversation);

            return;
        }

        // L'agent de qui parla la nota: la resposta que s'ha refusat és seva.
        $agentId = $thread->created_by_user_id ?: $thread->user_id;

        // The shape of the note, the author and the three fields that
        // encode #43, #55 and the assignee mirror live in ConversationNote.
        // What stays here is this path's policy: the two meta keys that
        // de-duplicate per reply and per reason, and the reopening below.
        $note = ConversationNote::write(
            $conversation,
            // In the installation's language (#90). A replacement that is
            // itself translated (OutboundFailure's advice) is built inside
            // its own NoteLanguage::build() by the caller.
            NoteLanguage::build(function () use ($translationKey, $replace) {
                return self::NOTE_MARKER . ' ' . __($translationKey, $replace);
            }),
            $agentId ?: null,
            [
                self::META_REFUSED_THREAD => (string) $thread->id,
                self::META_REFUSED_REASON => $translationKey,
            ],
            // A refused reply needs an agent to come back, so it notifies
            // (#64). Written after the alreadyNoted return above, which is
            // what keeps three attachments of one reply from notifying three
            // times: the suppressed note registers nothing.
            true
        );

        self::bringBack($conversation);

        // The status the note carries is the one the core prints beside it,
        // and it was read before the reopening, so a note that brought a
        // closed conversation back was labelled closed. Written only when
        // the reopening actually changed something, which is the rare case.
        if ((int) $note->status !== (int) $conversation->status) {
            $note->status = $conversation->status;
            $note->save();
        }
    }

    /**
     * The conversation goes back into view after every refusal, noted or
     * suppressed.
     *
     * Two review rounds shaped this. It used to live in OutboundFailure, so
     * only the job-side refusals reopened and an agent who replied and closed
     * in one action never saw the others. Moving it into the note put it
     * behind the one-note-per-reply guard instead, so a second file failing
     * on a conversation closed in between kept its note and lost its
     * reopening. It now runs on both paths, and after the note rather than
     * before it: writing the trace is the part that must not be lost to a
     * core hook throwing during a status change.
     */
    protected static function bringBack(Conversation $conversation): void
    {
        // Idempotent by design: ConversationReopen returns early on a
        // conversation that is already active, which is the common case.
        ConversationReopen::afterFailure($conversation);
    }
}
