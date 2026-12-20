<?php

namespace Modules\MetaWhatsApp\Support;

use App\Customer;
use App\CustomerChannel;
use Illuminate\Support\Facades\Log;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;

/**
 * Finding the person a WhatsApp number already belongs to, and naming them.
 *
 * Issue #59: the module used to look only for a customer that already carried
 * the WhatsApp channel, so a customer imported into FreeScout with the same
 * phone number was never found and arrived a second time, named after their
 * own number.
 *
 * The comparison here is deliberately exact on the digits, and the only
 * notation it forgives is the ITU international prefix. Two stricter
 * implementations were read before settling on that: Odoo's falls back to a
 * prefix match on the national number, Chatwoot refuses alternative formats
 * except in three countries where the transformation is known, and writes the
 * reason in its own source: the alternative may be another valid number. We
 * went with the strict reading, because a false match attaches a conversation
 * to the wrong person and never looks like a failure. FreeScout also gives us
 * nothing to resolve a national number against: customers carry a country
 * field but the core has no dialling-code table, and there is no phone
 * library in its vendor directory.
 */
class CustomerMatcher
{
    /**
     * The digit strings a number may have been stored as. Meta always sends
     * E.164 without the '+', and FreeScout stores a pre-computed digits-only
     * key next to every phone (Customer::formatPhones), so the exact digits
     * cover '+34...', '34 650 ...' and any other separators. The second
     * candidate is the same number written with the international prefix,
     * which is how a lot of address books hold it.
     *
     * @return string[]
     */
    public static function searchCandidates(string $phone): array
    {
        $digits = preg_replace('/\D/', '', $phone);

        if (strpos($digits, '00') === 0) {
            $digits = substr($digits, 2);
        }

        // Same floor the inbound path uses for a usable phone number: below it
        // the value is not a number we can attribute to anybody.
        if (strlen($digits) < 6) {
            return [];
        }

        return [$digits, '00' . $digits];
    }

    /**
     * Ids of the customers holding this number, oldest first, and only the
     * ids: all but the first are there to be named in a note, so there is no
     * reason to hydrate them.
     *
     * FreeScout does not require a phone number to be unique, so more than
     * one answer is a real possibility rather than a corrupt database.
     *
     * @return int[]
     */
    public static function matchingIds(string $phone): array
    {
        $ids = [];

        foreach (self::searchCandidates($phone) as $candidate) {
            foreach (Customer::byPhone($candidate)->pluck('id') as $id) {
                $ids[(int) $id] = true;
            }
        }

        $ids = array_keys($ids);
        sort($ids);

        return $ids;
    }

    /**
     * Whether two written forms are the same number, by the same rule
     * matchingIds() uses to decide who a message belongs to.
     *
     * Shared on purpose rather than written twice: a number that resolves to
     * a person on the way in and not on the way out is how a dead number
     * stays on a record and collects somebody else's messages later.
     */
    public static function sameNumber(string $a, string $b): bool
    {
        $left  = self::searchCandidates($a);
        $right = self::searchCandidates($b);

        if (empty($left) || empty($right)) {
            return false;
        }

        return !empty(array_intersect($left, $right));
    }

    /**
     * Puts the replacement number in the place the old one held on a customer
     * record, and returns whether the record changed.
     *
     * **Why a webhook edits a record it does not own.** The rest of the
     * module never touches somebody else's data on Meta's word, and this is
     * the one exception, because here Meta is the only authority there is:
     * the person told WhatsApp this number is no longer theirs. Leaving it
     * does two kinds of damage. An agent reads a record and calls a number
     * nobody answers, and, when the operator gives that number to somebody
     * else, `Customer::byPhone()` still finds this record, so the new owner's
     * first message lands in a stranger's file under a stranger's name. That
     * is the mirror image of the promise issue #60 was opened for.
     *
     * Only the number that changed moves. Every other number on the record
     * is somebody's work, and nothing here says anything about those.
     *
     * **And a record that does not carry the old number still gets the new
     * one.** Reported on #60: the method used to return false there and the
     * caller did not even save, so the record kept a list without the number
     * every reply now goes to, while the channel row and all of this module's
     * rows pointed at it. It is reachable through an administrator who edited
     * the list after the module filed the record, and through a core merge
     * that combined two records. Adding a number an administrator never put
     * there is a step further than replacing one they did, and it is the
     * lesser of the two harms: the alternative is a profile that cannot reach
     * the person this module is already writing to.
     */
    public static function movePhone(Customer $customer, string $old, string $new): bool
    {
        $phones = $customer->getPhones();

        if (empty($phones)) {
            $customer->setPhones([
                ['value' => $new, 'type' => Customer::PHONE_TYPE_MOBILE],
            ]);

            return true;
        }

        if (self::rewritePhones($customer, $old, $new)) {
            return true;
        }

        // Nothing matched the old number. Before adding the new one, make sure
        // it is not already there: an administrator who knew about the change
        // may have written it in by hand while the channel row still held the
        // old one, and a second copy of a number is not an improvement. The
        // core's own filter does not cover this, for the reason measured in
        // rewritePhones() below: it collapses two bare numeric spellings and
        // keeps a spelling with separators, which is the one a person types.
        if (self::holdsNumber($customer, $new)) {
            return false;
        }

        // Mobile, like the record this module creates itself: it is a WhatsApp
        // number, and no existing entry says otherwise, because none of them
        // is the identity that changed.
        $phones[] = ['value' => $new, 'type' => Customer::PHONE_TYPE_MOBILE];
        $customer->setPhones($phones);

        return true;
    }

    /**
     * Gives one identifier to the customer an agent chose (#76, step 1).
     *
     * The row changes owner and keeps its (channel, channel_id) pair, so the
     * unique index cannot refuse it, the same move adoptChannelRows() makes
     * on a merge. An identifier with no row yet is linked through
     * linkChannel(), the one way in. Whoever held it before loses it: the
     * core resolves a number to one customer anyway, and after this it is
     * the one the agent chose last rather than the lowest id (MarkoD on #76).
     *
     * @return bool whether anything changed
     */
    public static function giveChannel(Customer $customer, int $channel, string $id): bool
    {
        if (strlen($id) > CoreCompat::customerChannelIdMax()) {
            return false;
        }

        $row = CustomerChannel::where('channel', $channel)->where('channel_id', $id)->first();

        if (!$row) {
            self::linkChannel($customer, $channel, $id);

            return self::holdsChannel($customer, $channel, $id);
        }

        if ((int) $row->customer_id === (int) $customer->id) {
            return false;
        }

        $previousHolder = (int) $row->customer_id;

        CustomerChannel::where('id', $row->id)->update(['customer_id' => $customer->id]);

        self::unflagIdentifier($previousHolder, $id);

        // The flag getChannels() reads, set the way adoptChannelRows() sets
        // it when a customer receives rows without one. Half a flag, a
        // channel with no identifier, counts as none where the column exists,
        // because getChannels() up to 1.8.253 needs both (code review of #76).
        $withId = CoreCompat::customersHaveChannelId();
        if (!$customer->channel || ($withId && (string) $customer->channel_id === '')) {
            $flag = ['channel' => $channel];
            if (CoreCompat::customersHaveChannelId()) {
                $flag['channel_id'] = $id;
            }
            Customer::where('id', $customer->id)->update($flag);
            foreach ($flag as $column => $value) {
                $customer->$column = $value;
            }
        }

        return true;
    }

    /**
     * The customer an identifier was just taken from no longer names it in
     * its flag, where the flag can hold one (up to FreeScout 1.8.253): it
     * points at the oldest row the customer still has, or at nothing. Left,
     * the record would go on naming a number that now resolves to somebody
     * else (code review of #76).
     */
    protected static function unflagIdentifier(int $customerId, string $id): void
    {
        if (!CoreCompat::customersHaveChannelId()) {
            return;
        }

        $holder = Customer::find($customerId);
        if (!$holder || (string) $holder->channel_id !== $id) {
            return;
        }

        // $row and not another name: the guard on conversations.channel_id
        // knows this one as a customer_channel row.
        $row = CustomerChannel::where('customer_id', $customerId)->orderBy('id')->first();

        Customer::where('id', $customerId)->update([
            'channel'    => $row ? (int) $row->channel : null,
            'channel_id' => $row ? $row->channel_id : null,
        ]);
    }

    /**
     * Adds a number to a customer's phone list unless it is there already in
     * any spelling (#76, step 3): the duplicate check movePhone() gained in
     * #60. Never takes anything off.
     *
     * @return bool whether the record changed; the caller saves it
     */
    public static function addPhone(Customer $customer, string $phone): bool
    {
        if (self::holdsNumber($customer, $phone)) {
            return false;
        }

        $phones   = $customer->getPhones();
        $phones[] = ['value' => $phone, 'type' => Customer::PHONE_TYPE_MOBILE];
        $customer->setPhones($phones);

        return true;
    }

    /**
     * Takes a number off a customer record, for the right-of-erasure screen.
     *
     * The module writes a number onto a record in two places, when it creates
     * the customer and when a number change moves one, so erasure has to be
     * able to take it off again: a receipt saying the identifiers are gone
     * while `Customer::byPhone()` still finds the person by one of them is a
     * receipt that is not true.
     */
    public static function removePhone(Customer $customer, string $phone): bool
    {
        return self::rewritePhones($customer, $phone, null);
    }

    /**
     * The one pass over a record's phone list, for both callers above: a null
     * replacement drops the entry, a string replaces it.
     *
     * One method and not two near-copies, which is the shape that produced
     * the same bug four times in this module (#18, #25, #28, #29).
     */
    protected static function rewritePhones(Customer $customer, string $old, ?string $new): bool
    {
        // Nothing on this record is the number that changed, so nothing on it
        // changes. Without this the deduplication further down ran on its own
        // and dropped an administrator's second spelling of a number this
        // move was never about: a record holding '+34655444555' as a mobile
        // and '0034655444555' as a work number lost the work entry, and its
        // type with it, on an announcement about some other number of the
        // same person. The deduplication exists for the entry that gets
        // rewritten, so it only belongs in a run that rewrites one. Found by
        // the review of the deduplication itself.
        if (!self::holdsNumber($customer, $old)) {
            return false;
        }

        $kept    = [];
        $changed = false;
        $seenNew = false;

        foreach ($customer->getPhones() as $phone) {
            $value = isset($phone['value']) ? (string) $phone['value'] : '';
            $isOld = $value !== '' && self::sameNumber($value, $old);
            $isNew = $value !== '' && $new !== null && self::sameNumber($value, (string) $new);

            if ($isOld) {
                $changed = true;

                // A null replacement is the erasure screen taking the number
                // off the record.
                if ($new === null) {
                    continue;
                }

                // The replacement is already on the list further up, so this
                // entry has nothing left to become.
                if ($seenNew) {
                    continue;
                }

                // The type is kept: whoever filed it as a mobile or a work
                // number knew which it was, and the number changing does not
                // change that.
                $phone['value'] = $new;
                $seenNew        = true;
                $kept[]         = $phone;

                continue;
            }

            // An entry that is already the replacement, possibly written in
            // another spelling. The core's own setPhones() drops some of
            // those and not others, which is worth writing down because the
            // first version of this comment got it wrong and said "byte for
            // byte". Measured on 1.8.253: its filter is an `in_array()`
            // without strict comparison, so two spellings that PHP reads as
            // numbers collapse ('+34655444555' and '0034655444555' leave one
            // entry), while a spelling with separators survives alongside,
            // because a string with a space or a bracket in it is not a
            // numeric string and is then compared as text. So '+34655444555'
            // and '+34 655 444 555' both stay, and the record shows one
            // number twice. That is the shape an administrator types, and it
            // is what this branch is for. Order is not relied on: whichever
            // of the two comes first is the one that stays.
            if ($isNew) {
                if ($seenNew) {
                    $changed = true;

                    continue;
                }

                $seenNew = true;
            }

            $kept[] = $phone;
        }

        if ($changed) {
            // setPhones() recomputes the numeric key Customer::byPhone()
            // searches on, which is the column that was still finding this
            // person by a number they no longer have.
            $customer->setPhones($kept);
        }

        return $changed;
    }

    /**
     * Is this number on the record's phone list, in any spelling?
     *
     * By the same rule that decides who a message belongs to, and in one
     * place for the two callers above, which ask it for opposite reasons: one
     * before adding a number, the other before rewriting one.
     */
    protected static function holdsNumber(Customer $customer, string $number): bool
    {
        foreach ($customer->getPhones() as $phone) {
            $value = isset($phone['value']) ? (string) $phone['value'] : '';

            if ($value !== '' && self::sameNumber($value, $number)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Links an identifier to a person on one of this module's channels, phone
     * numbers (103) and WhatsApp IDs (104) alike, including the case of a
     * second identifier for the same person.
     *
     * One method for both channels and not one per channel, because that is
     * what the gap was: the phone side was protected from 3.1.0 and the BSUID
     * side was not, and both write to the same table through the same core
     * call. A person with two WhatsApp numbers has two BSUIDs, so it is the
     * normal case and not an edge (issue #61).
     *
     * From FreeScout 1.8.253 the core keeps several rows by itself, so the
     * call goes straight through. Below that it overwrites the row it finds,
     * measured on 1.8.252: adding a second identifier left a single row
     * holding the second, and the first stopped resolving to anybody, so the
     * row swapped back and forth as the two wrote. The table itself never had
     * that limit, since its unique index is on (channel, channel_id), which
     * forbids the thing that would really hurt, one identifier resolving to
     * two people.
     *
     * The first row always goes through addChannel(), because that is also
     * what sets the flag the core keeps on the customer for getChannels():
     * customers.channel and customers.channel_id up to 1.8.253, and
     * customers.channel alone from the release that drops channel_id (#78).
     */
    public static function linkChannel(Customer $customer, int $channel, string $id)
    {
        if (CoreCompat::addChannelKeepsSeveral()) {
            // The core's null answers two very different things: the row was
            // already there, which is nothing to do, and the identifier
            // belongs to somebody else, which is worth a line in the log. So
            // the first case is answered here before asking, and the null
            // that comes back then means only the second one.
            //
            // Not a wasted query: in the common case, where the identifier is
            // already linked, this replaces the lookup addChannel() would
            // have made and returns without writing anything.
            if (self::holdsChannel($customer, $channel, $id)) {
                return;
            }

            if (!$customer->addChannel($channel, $id)) {
                self::warnNotLinked($customer, $channel);
            }

            return;
        }

        $existing = CustomerChannel::where('customer_id', $customer->id)
            ->where('channel', $channel)
            ->first();

        if (!$existing) {
            $customer->addChannel($channel, $id);

            return;
        }

        if ((string) $existing->channel_id === $id) {
            return;
        }

        // CustomerChannel::create() is the same call addChannel() ends in, and
        // it returns null when the identifier belongs to another customer.
        if (!CustomerChannel::create($customer->id, $channel, $id)) {
            self::warnNotLinked($customer, $channel);
        }
    }

    /**
     * Moves the module's identifiers from a customer being merged away onto
     * the one that survives, before the core deletes them.
     *
     * Customer::mergeWith() moves conversations, emails and the phone list,
     * but not customer_channel rows, and then deletes the absorbed customer,
     * whose observer deletes every row it had (read on 1.8.234, 1.8.252 and
     * 1.8.253; MarkoD on #61). A phone number came back on the next message
     * through the phone list. A business-scoped ID has no such route, so the
     * next message carrying only that ID created a new placeholder: the very
     * duplicate the agent had just merged away. And until the person wrote
     * again, a number change Meta announced found no row to move.
     *
     * Called from the core's `customer.merged` hook, which fires after the
     * survivor is saved and before the absorbed customer is deleted, so the
     * rows are still there to move and the delete then finds none of ours.
     *
     * Only channels 103 and 104, the same rule as the rewrite and the
     * erasure: another chat module's rows are left to the core. Moving a row
     * changes its owner and keeps its (channel, channel_id) pair, so the
     * unique index cannot refuse it. Below 1.8.253 the survivor can end up
     * with two rows on one channel, which linkChannel() already handles.
     *
     * One effect an agent can see, and it is deliberate: a survivor that now
     * holds two numbers gets the reply path's refusal to guess in a
     * conversation with no inbound message (one started from a template,
     * say), where before the merge the reply went to its only number. That
     * is the rule #59 set for any customer with two numbers, and it arrived
     * here anyway on the absorbed number's next message; moving the row only
     * brings it forward. Found by the code review of 3.2.0.
     *
     * The core also skips the customer's channel flag in the merge, and
     * getChannels() reads it: a customer with rows and no flag gets an empty
     * list, so its channels vanish from the profile. A survivor without one
     * (an e-mail-only record, say) gets the absorbed customer's, when it is
     * one of ours; a survivor that has its own keeps it. Up to FreeScout
     * 1.8.253 the flag is the pair customers.channel / channel_id; from the
     * release that drops channel_id it is `channel` alone (#78), and this
     * writes only what the table has. Written by query and not by save(),
     * because the core has already saved the survivor and a second save()
     * would run its observers again for one flag.
     *
     * Moving the rows and setting the flag are two steps that fail apart.
     * Rows that moved stay moved, so a failure to set the flag is logged here
     * as what it is, and only a failure to move the rows reaches the merge
     * listener's message.
     *
     * @return int the number of rows moved
     */
    public static function adoptChannelRows(Customer $survivor, Customer $absorbed): int
    {
        if ((int) $survivor->id === (int) $absorbed->id) {
            return 0;
        }

        $ours = [WhatsAppAccount::CHANNEL, WhatsAppAccount::CHANNEL_BSUID];

        $moved = CustomerChannel::where('customer_id', $absorbed->id)
            ->whereIn('channel', $ours)
            ->update(['customer_id' => $survivor->id]);

        try {
            self::flagSurvivor($survivor, $absorbed, $ours);
        } catch (\Throwable $e) {
            Log::error('[MetaWhatsApp] Customer merge: the WhatsApp identifiers moved, but the customer\'s channel flag could not be set, so its channels may not show on the profile', [
                'survivor_id' => $survivor->id,
                'absorbed_id' => $absorbed->id,
                'moved'       => $moved,
                // The class and the driver's code, not the message: on a
                // core that still has the column, the failed statement
                // carries the identifier it was writing.
                'error'       => get_class($e),
                'error_code'  => (string) $e->getCode(),
            ]);
        }

        return $moved;
    }

    /**
     * The flag half of adoptChannelRows(). With the column, a channel and no
     * identifier is no flag at all, because other modules read the pair, so
     * half of one counts as none; without it, the channel is the whole flag.
     */
    private static function flagSurvivor(Customer $survivor, Customer $absorbed, array $ours): void
    {
        $withId = CoreCompat::customersHaveChannelId();

        if ($survivor->channel && (!$withId || (string) $survivor->channel_id !== '')) {
            return;
        }

        $flag = null;
        if (in_array((int) $absorbed->channel, $ours, true) && (!$withId || (string) $absorbed->channel_id !== '')) {
            $flag = ['channel' => (int) $absorbed->channel, 'channel_id' => (string) $absorbed->channel_id];
        } else {
            // The absorbed customer's flag is not ours to copy (another chat
            // module's, or none), but the survivor may hold rows of ours, the
            // ones that just moved or its own. Left like that it holds them
            // with no flag, and nothing sets one later, because linkChannel()
            // finds the row already there and never reaches addChannel()
            // (whole-release review of 3.2.0; the survivor's own rows by the
            // external review of that fix). The oldest row: the one
            // addChannel() flags, because it flags the first one added.
            $row = CustomerChannel::where('customer_id', $survivor->id)
                ->whereIn('channel', $ours)
                ->orderBy('id')
                ->first();
            if ($row) {
                $flag = ['channel' => (int) $row->channel, 'channel_id' => (string) $row->channel_id];
            }
        }

        if (!$flag) {
            return;
        }

        if (!$withId) {
            unset($flag['channel_id']);
        }

        Customer::where('id', $survivor->id)->update($flag);
        foreach ($flag as $column => $value) {
            $survivor->$column = $value;
        }
    }

    /** Does this customer already hold exactly this identifier on this channel? */
    protected static function holdsChannel(Customer $customer, int $channel, string $id): bool
    {
        return CustomerChannel::where('customer_id', $customer->id)
            ->where('channel', $channel)
            ->where('channel_id', $id)
            ->exists();
    }

    /**
     * One log line, at error, for both branches, because the two of them
     * fail for the same reason: the identifier is held by another customer,
     * and the unique index on (channel, channel_id) is what says so.
     *
     * A line rather than an exception. The message that brought us here
     * still has to be filed, and the next one will try again; what must not
     * happen is the link quietly never being made, which is what this issue
     * was about in the first place. The level is error since #102, so an
     * installation at the default level keeps the line.
     */
    protected static function warnNotLinked(Customer $customer, int $channel): void
    {
        Log::error('[MetaWhatsApp] Could not add a further identifier to a customer', [
            'customer_id' => $customer->id,
            'channel'     => $channel,
        ]);
    }
}
