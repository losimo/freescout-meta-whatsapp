<?php

namespace Modules\MetaWhatsApp\Support;

use Modules\MetaWhatsApp\Models\WhatsAppAccount;

/**
 * An auditable trace of every identity change that concerns a contact of ours
 * (issue #60).
 *
 * Not of every announcement, and the difference was pointed out in review:
 * when the payload carries no usable pair of identifiers, or when the
 * identifier Meta says is gone belongs to nobody we know, there is no person
 * to name and nothing changed, so no row is written. Those two leave a log
 * line only. Anything that touches a customer of ours leaves a row, applied or
 * refused. The one exception is an announcement for an identifier no channel
 * row holds any more (ProcessInboundWebhook::moveIdentityWithoutChannelRow,
 * 3.2.0): our message rows and the conversation move, but without the row
 * nothing names the customer, so there is nobody to attach a record to.
 *
 * The conversation note was the only trace, and it is not always possible to
 * write one: the contact may have no live conversation, theirs may have been
 * deleted or marked as spam, or the move may be refused before a note would
 * be reached. In all of those cases the only record was a log line that did
 * not even name the person.
 *
 * It is also what the reporter needs for a different reason. They work in
 * healthcare and verify every change of a customer's phone number by hand;
 * WhatsApp's own mechanism verifies the person and the new number, so a record
 * they can audit is enough for them.
 *
 * **Where it is written, and why there.** FreeScout's own activity log, which
 * means the screen under Manage » Logs (SecureController::logs). That screen
 * renders any log name present in the table, links the causer as the customer
 * when it is not a user, and makes a column out of each property written.
 * `APP_ALERT_LOGS` can mail it. It is the core's own API, so this is not a
 * module inventing a place to keep records.
 *
 * **What is not in it by default: the numbers.** Neither the old one nor the
 * new one. The module's erasure screen does not reach the activity log, so a
 * number written here outlives an erasure request made later, which is the
 * same reason the conversation note names neither.
 *
 * **One switch can change that, for the whole installation.** *Keep customer
 * identifiers in audit records*, off by default: with it on, the record also
 * holds the identifier WhatsApp replaced. The reporter verifies every change
 * of a customer's number by hand, so for that installation the value being
 * verified against is the whole point of the row; for an installation that
 * never thinks about it, the quieter behaviour stays.
 *
 * **Why it is one installation-wide decision and not one per channel.** It
 * was built per channel first, because that is what the issue asked for, and
 * MarkoD argued it back on the same issue with the better case. A per-channel
 * switch cannot be described truthfully: `moveIdentity()` returns without
 * writing a record when the old identifier's row is already gone, so with two
 * channels and the switch on for one of them, whether the identifier is kept
 * depends on which of our numbers Meta announces the change on, and in which
 * order. Meta documents nothing about how it fans a system message out. Two
 * reasons of our own point the same way: what the administrator weighs is
 * always the same question, so answering it once is what a reader of
 * `docs/personal-data.md` can follow, and the rows live in one
 * installation-wide log that one installation-wide alert address receives, so
 * a per-channel switch would suggest a separation between controllers that
 * does not exist.
 *
 * **What it does not reach**, because a general name only works with a
 * boundary: not FreeScout's own log files, where the house rule is that no
 * raw identifier is written at all; not the module's detailed log, which is
 * its own decision with its own window and retention and keeps whole payloads
 * by design; and not the module's error or event records, which carry codes
 * and titles and are the rows most likely to be mailed out.
 *
 * **What it costs, in three facts, all of them in the field's help text and
 * in `docs/personal-data.md`**, because a switch that hides what it costs is
 * worse than no switch:
 *
 * - this module's right-of-erasure screen does not reach the activity log, so
 *   an identifier kept here survives an erasure request made later;
 * - FreeScout never deletes those rows by itself. Its scheduler cleans the
 *   send log, the notifications table and the temporary files, and nothing
 *   else (`app/Console/Kernel.php`, read on 1.8.253), so they go only when an
 *   administrator clears the whole log under Manage » Logs;
 * - and the record can leave the installation by e-mail. With this log ticked
 *   under Settings » Alerts, `LogsMonitor` puts each row's properties
 *   verbatim into the alert mail (`app/Console/Commands/LogsMonitor.php:117`,
 *   measured on 1.8.253), where no erasure can recall it.
 *
 * The last two are MarkoD's, from the same comment.
 *
 * This docblock used to add that the old number is genuinely gone once the
 * move overwrites it, so recording it here would be the only copy. That was
 * wrong, and it is the kind of claim worth correcting where it was made: what
 * the move rewrites is this module's rows, the channel links and the entry on
 * the customer's phone list. The number stays in the customer's name, in the
 * `from` of every inbound thread, in the conversation subject when the
 * template includes it, and inside Meta's message ids. The screen under
 * Manage » Logs even prints it, because it names the causer and a contact the
 * module created is named after their number. `docs/personal-data.md` has the
 * inventory. Whether an audit needs the number in the row itself was a
 * controller's decision about their own retention, so it was asked on the
 * issue rather than guessed at here, and the answer is the switch above.
 *
 * **Why the text is English and not translated.** The row is written by a
 * queue worker, which has no reader and therefore no locale; storing a
 * translated sentence would freeze whichever locale that worker happened to
 * run in. The core's own log names on that screen (`out_emails`,
 * `send_errors`) are untranslated identifiers for the same reason.
 */
class IdentityChangeAudit
{
    /** Appears as its own entry in the log picker under Manage » Logs. */
    const LOG_NAME = 'metawhatsapp_identity';

    /**
     * Whether the module may keep a customer's identifiers in the audit
     * records it writes. One installation-wide decision, for the reasons in
     * the docblock above.
     */
    const OPTION_KEEP_IDENTIFIERS = 'metawhatsapp.audit_keep_identifiers';

    const DESCRIPTION = 'WhatsApp identity change';

    /** The identifier moved onto its replacement. */
    const OUTCOME_APPLIED = 'applied';

    /**
     * Refused: the new identifier already belongs to a different customer.
     * The one that needs a person rather than a log file, because only a
     * manual merge resolves it.
     */
    const OUTCOME_ANOTHER_CUSTOMER = 'refused: the new identifier belongs to another customer';

    /**
     * An agent changed the conversation's customer and its identifier went
     * with it (#76). Not a change of identifier: the same one, another card.
     */
    const OUTCOME_CUSTOMER_CHANGED = 'moved: an agent changed the conversation\'s customer';

    /** Refused: the new identifier does not fit customer_channel.channel_id. */
    const OUTCOME_TOO_LONG = 'refused: the new identifier is longer than the core allows';

    /**
     * One row, with no identifier in it.
     *
     * A retry of the same job writes the row again, and that is accepted
     * rather than solved (review, 2026-11-24). Identity changes are handled
     * before the per-wamid idempotence guard on purpose, so there is nothing
     * on this path to recognise a second pass; for an applied move the second
     * pass finds nothing left to move and writes nothing, but a refused one
     * is refused again and recorded again. Each row is a true record of a
     * processing attempt, the retry only happens when something else in the
     * same delivery failed, and the alternative is a deduplication window.
     * This project has just spent four review rounds learning what those
     * cost: see the refusal notes in lot 3.
     *
     * @param int         $channel    WhatsAppAccount::CHANNEL or ::CHANNEL_BSUID
     * @param int|null    $customerId null only when there is nobody to name,
     *                                in which case no row is written at all:
     *                                an announcement about somebody who is
     *                                not a contact of ours is not an audit
     *                                event
     * @param string|null $previous   the identifier WhatsApp replaced, which
     *                                reaches the row only where the
     *                                installation has asked for it.
     *                                Passed by the applied path alone: on a
     *                                refusal nothing was replaced and the
     *                                identifier is still the live one
     */
    public static function record(
        WhatsAppAccount $account,
        int $channel,
        ?int $customerId,
        string $outcome,
        ?string $previous = null
    ): void {
        if (!$customerId) {
            return;
        }

        $customer = \App\Customer::find($customerId);

        if (!$customer) {
            return;
        }

        $properties = [
            'identifier' => self::identifierName($channel),
            'outcome'    => $outcome,
            'channel'    => $account->name,
        ];

        // The installation asked for the value it verifies against, and
        // nothing else changes: the row is the same row, with one more column
        // on the screen under Manage » Logs.
        if ($previous !== null && self::keepsIdentifiers()) {
            $properties['previous'] = $previous;
        }

        try {
            activity()
                ->causedBy($customer)
                ->withProperties($properties)
                ->useLog(self::LOG_NAME)
                ->log(self::DESCRIPTION);
        } catch (\Exception $e) {
            // The audit row is a record of something that already happened, so
            // failing to write it must not undo it. It is logged and the move
            // stands.
            \Illuminate\Support\Facades\Log::warning('[MetaWhatsApp] Could not write the identity change audit row', [
                'account_id' => $account->id,
                'error'      => \Modules\MetaWhatsApp\Support\Logger::describe($e),
            ]);
        }
    }

    /**
     * May the module keep a customer's identifiers in the audit records it
     * writes? Off unless the installation has said so.
     */
    public static function keepsIdentifiers(): bool
    {
        return (bool) self::option(self::OPTION_KEEP_IDENTIFIERS, '');
    }

    /** From the module's settings screen, and nowhere else. */
    public static function setKeepsIdentifiers(bool $keep): void
    {
        \Option::set(self::OPTION_KEEP_IDENTIFIERS, $keep ? '1' : '');
    }

    /**
     * Read without Option's static cache, for the reason AccountEventLog
     * gives at length: Option::set() never touches that cache, and this flag
     * is read from ProcessInboundWebhook, which runs inside a long-lived
     * queue:work. A worker started while the switch was off would see it off
     * for as long as it lived, which here would mean an administrator turning
     * it on and getting nothing, and, worse on the way back, turning it off
     * and having identifiers go on being written.
     *
     * Do not "optimise" this into a cached read.
     */
    protected static function option(string $name, $default)
    {
        return \Option::get($name, $default, true, false);
    }

    /** Which of the two identifiers changed, in words an administrator reads. */
    protected static function identifierName(int $channel): string
    {
        return $channel === WhatsAppAccount::CHANNEL
            ? 'phone number'
            : 'business-scoped user id';
    }
}
