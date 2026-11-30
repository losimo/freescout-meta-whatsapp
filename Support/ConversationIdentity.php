<?php

namespace Modules\MetaWhatsApp\Support;

use App\Conversation;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;

/**
 * The number a conversation is being held with, in the core's own column.
 *
 * `conversations.channel_id` arrived in FreeScout 1.8.253 as the answer to a
 * question this module asked upstream (freescout #5848, out of issue #61):
 * with two WhatsApp numbers on one customer record, which of them does a
 * reply go to. `Customer::getChannelId($channel, $conversation)` reads it, so
 * from that release on it is what the core hands to anybody asking which
 * identifier a conversation belongs to.
 *
 * **Phone numbers only, never a business-scoped ID.** The rule is MarkoD's,
 * on issue #61, and reading the core gives it a second reason he did not
 * have: `getChannelId()` ignores the channel it was asked for as soon as the
 * conversation carries a value (`app/Customer.php:1724-1731`, read on
 * 1.8.253). So whatever sits here is handed out as the identifier of whichever
 * channel the caller asked about, and a WhatsApp ID stored here would be
 * given to somebody asking for a phone number. A conversation held with a
 * business-scoped ID alone keeps `null`; its identifier stays on this
 * module's own message rows, which are per conversation and per account, and
 * that is where the reply path reads it.
 *
 * The rule does not rest on the column's width, and it is worth saying so
 * because the width is about to change. On 1.8.253 this column is
 * `varchar(64)`, which a business-scoped ID of up to 135 characters could not
 * fit anyway; in answer to our own request upstream
 * (freescout-helpdesk/freescout#5860) the next release makes it `text` and
 * widens `customer_channel.channel_id` to `varchar(191)`. Neither changes
 * anything here: what keeps a business-scoped ID out of this column is who
 * reads it, not how much of it would fit. The only values written here are
 * E.164 phone numbers of at most 16 characters.
 *
 * **One place, because the column does not exist everywhere.** This module
 * supports cores from 1.8.234, where writing it is a fatal query. Every read
 * and write goes through here, so the gate is asked in one place and a guard
 * can hold the rule.
 */
class ConversationIdentity
{
    /**
     * Records the number this conversation is held with, for the caller to
     * save along with everything else it is already changing.
     *
     * It follows the last inbound number on purpose, rather than being
     * written once and left. A reply from this module goes to the number of
     * the conversation's last incoming message, so a column saying anything
     * else would have the core hand out an identifier the module itself would
     * not reply to. The candidate walk in the inbound job makes that rare,
     * since it skips a conversation holding messages from a different number,
     * but a conversation with no rows of this module's own, which an agent or
     * a future core path can create, has nothing for it to skip on.
     *
     * A conversation this module did not stamp with its channel is left
     * alone. Versions before v3.0.0 created conversations without it, the
     * candidate walk still reuses those, and writing a number into one would
     * put it where neither rewrite() nor clear() below can find it again:
     * both filter on the channel so they never touch another chat module's
     * conversations. An unstamped conversation keeps the core's own fallback,
     * which is what every conversation had before this column existed.
     */
    public static function stamp(Conversation $conversation, ?string $phone): bool
    {
        if ($phone === null || $phone === '' || !CoreCompat::conversationsHaveChannelId()) {
            return false;
        }

        if ((int) $conversation->channel !== WhatsAppAccount::CHANNEL) {
            return false;
        }

        if ((string) $conversation->channel_id === $phone) {
            return false;
        }

        $conversation->channel_id = $phone;

        return true;
    }

    /**
     * Follows a number change onto the conversations held with the old one.
     *
     * Installation-wide and selected by the column itself, not by the
     * conversations the module knows hold the number. Both halves are
     * MarkoD's reasoning on #61 and both matter: `customer_channel` is
     * instance-wide, so a conversation in another mailbox would otherwise go
     * on answering to the number its owner gave up, and a conversation whose
     * column was set but which holds no rows of this module's own would be
     * missed by a selector read from those rows.
     *
     * @return int conversations changed
     */
    public static function rewrite(string $old, string $new): int
    {
        if (!CoreCompat::conversationsHaveChannelId()) {
            return 0;
        }

        return self::writeHeldWith([$old], $new);
    }

    /**
     * Takes the number out, for the right-of-erasure screen.
     *
     * Without this the screen would report an identity gone while the core
     * went on handing that number out as the one a reply goes to, which is
     * the sixth place the number lives and the first one that is not ours.
     *
     * @return int conversations changed
     */
    public static function clear(array $identifiers): int
    {
        if (empty($identifiers) || !CoreCompat::conversationsHaveChannelId()) {
            return 0;
        }

        return self::writeHeldWith($identifiers, null);
    }

    /**
     * Writes a value onto the conversations held with these identifiers, by
     * primary key.
     *
     * The ids are read first, and not for readability. Neither `channel` nor
     * `channel_id` is indexed, because the core's migration adds the column
     * without one, so `UPDATE conversations SET channel_id = ? WHERE channel
     * = ? AND channel_id IN (...)` examines every row in the table, and
     * InnoDB locks every row an UPDATE examines. Both callers run inside a
     * transaction that is doing other work, one of them from a web request a
     * person is waiting on, so on an installation with a large conversations
     * table that lock would be held over the whole of it while agents are
     * replying. A plain SELECT takes no such locks, and the UPDATE that
     * follows touches only the rows that really change. Measured on 1.8.253:
     * EXPLAIN on that statement answers possible_keys NULL. Found by the
     * review of this change.
     *
     * @return int conversations changed
     */
    protected static function writeHeldWith(array $identifiers, ?string $value): int
    {
        $changed = 0;

        // In chunks, so one erasure of a number with a long history cannot
        // build a statement of unbounded length.
        foreach (array_chunk(self::heldWith($identifiers)->pluck('id')->all(), 500) as $chunk) {
            $changed += (int) Conversation::whereIn('id', $chunk)->update(['channel_id' => $value]);
        }

        return $changed;
    }

    /**
     * Is this conversation held with a number other than the one that has
     * just arrived?
     *
     * For the inbound job's walk over a customer's conversations, which since
     * issue #59 has to decide which of a person's two numbers a conversation
     * belongs to. Its own test for that reads this module's message rows, so
     * it is blind to a conversation that has none of them, which is exactly
     * the conversation this column was adopted for: one created by an agent,
     * or by a core path, carrying the number and nothing else. Filing a
     * message from the second number there would hand that conversation to
     * whoever wrote last, which is the trap the walk exists to prevent.
     *
     * Found by the review of this change, and it answers with `false`
     * wherever there is nothing to compare: an empty column, a message with
     * no usable number, or a core that does not have the column at all.
     */
    public static function heldWithAnotherNumber(Conversation $conversation, ?string $phone): bool
    {
        if ($phone === null || $phone === '' || !CoreCompat::conversationsHaveChannelId()) {
            return false;
        }

        $held = (string) $conversation->channel_id;

        if ($held === '') {
            return false;
        }

        // The module's own rule for two written forms of one number, shared
        // rather than written again here: a number that resolves to a person
        // on the way in and not on the way out is how a conversation ends up
        // answering to somebody else.
        return !CustomerMatcher::sameNumber($held, $phone);
    }

    /**
     * Forgets which number a conversation is held with, because it is no
     * longer that person's conversation.
     *
     * FreeScout's "change customer" writes the new customer and nothing else
     * (`Conversation::changeCustomer()`, read on 1.8.253), so the identifier
     * stays behind pointing at the previous customer's number, and
     * `getChannelId()` hands it out as the one a reply goes to. A number that
     * resolves to one person on a conversation that now belongs to another is
     * the worst shape this column can take, and it is the shape an ordinary
     * correction by an agent produces.
     *
     * Emptying it rather than guessing a replacement: the core then falls
     * back to the new customer's own channel row, which is what every
     * conversation did before this column existed. That is not always the
     * right number: when the new customer holds several, the core returns the
     * one added last, which may not be the one this conversation was held
     * with. Our own reply path refuses to guess in that same case. Whether
     * the column should keep a number the new customer also holds, or
     * whether this method should exist at all, depends on what an agent
     * means by changing the customer, which is the open question in #76.
     *
     * The module's own reply path does not read the column: it answers the
     * conversation's last inbound number, and after a change of customer that
     * is still the previous person's. The two disagree on purpose until #76
     * is answered; this is written down so the next reader does not take the
     * disagreement for an oversight.
     */
    public static function forget(Conversation $conversation): bool
    {
        if (!CoreCompat::conversationsHaveChannelId()) {
            return false;
        }

        if ((int) $conversation->channel !== WhatsAppAccount::CHANNEL) {
            return false;
        }

        if ((string) $conversation->channel_id === '') {
            return false;
        }

        // By id rather than through save(), because this runs inside the
        // core's own event: saving the model here would write back whatever
        // else the caller had changed on it, and there is no reason for this
        // to touch anything but the one column.
        Conversation::where('id', $conversation->id)->update(['channel_id' => null]);

        // And the copy in memory, so the rest of the request does not go on
        // reading a value the database no longer has.
        $conversation->channel_id = null;

        return true;
    }

    /** How many conversations are held with one of these identifiers. */
    public static function countHeldWith(array $identifiers): int
    {
        if (empty($identifiers) || !CoreCompat::conversationsHaveChannelId()) {
            return 0;
        }

        return self::heldWith($identifiers)->count();
    }

    /**
     * Which of these identifiers this column really holds.
     *
     * For the erasure search, which must not answer "nothing is held" about a
     * number that is still in a row somewhere, and which lists only
     * identifiers it has actually found rather than the variants it searched
     * for.
     *
     * @return string[]
     */
    public static function identifiersHeld(array $identifiers): array
    {
        if (empty($identifiers) || !CoreCompat::conversationsHaveChannelId()) {
            return [];
        }

        $held = [];
        foreach (self::heldWith($identifiers)->distinct()->pluck('channel_id') as $value) {
            if (!empty($value)) {
                $held[] = (string) $value;
            }
        }

        return $held;
    }

    /**
     * The ids of the conversations this column says are held with one of
     * these identifiers, for a caller that has to reach them before a
     * rewrite: the note about a number change belongs in each of them, and
     * a conversation created by an agent can hold the number here and have
     * no message row of ours to find it by.
     *
     * @return int[]
     */
    public static function conversationIdsHeldWith(array $identifiers): array
    {
        if (empty($identifiers) || !CoreCompat::conversationsHaveChannelId()) {
            return [];
        }

        return self::heldWith($identifiers)->pluck('id')->map(function ($id) {
            return (int) $id;
        })->all();
    }

    /**
     * The one query behind all of the above: conversations on this module's
     * channel holding one of these identifiers.
     *
     * The channel filter is not decoration. Another chat module can hold its
     * own identifiers in the same column, and a phone number is a plausible
     * identifier for several of them, so an erasure that matched on the value
     * alone would clear the routing of a conversation this module has nothing
     * to do with.
     */
    protected static function heldWith(array $identifiers)
    {
        return Conversation::where('channel', WhatsAppAccount::CHANNEL)
            ->whereIn('channel_id', $identifiers);
    }
}
