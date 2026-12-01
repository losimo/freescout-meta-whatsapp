<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Customer;
use App\CustomerChannel;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Jobs\ProcessInboundWebhook;
use Illuminate\Database\QueryException;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Support\CoreCompat;

/**
 * What a customer merge does to the module's identifiers (found by MarkoD on
 * #61, and again by the external review of 3.2.0).
 *
 * FreeScout's Customer::mergeWith() moves conversations, emails and the phone
 * list to the surviving record, but not the absorbed record's customer_channel
 * rows, and then deletes the absorbed record, whose observer deletes every one
 * of those rows. A phone number comes back on the next message through the
 * phone list. A business-scoped ID has no such route, so the next message that
 * carries only that ID created a new placeholder: the very duplicate the agent
 * had just merged away.
 *
 * These go through the core's real mergeWith(), not a hand-fired hook, so they
 * also catch the day the core changes the order of what it does there.
 */
class CustomerMergeTest extends TestCase
{
    use DatabaseTransactions;

    protected function runJob(WhatsAppAccount $account, array $payload)
    {
        (new ProcessInboundWebhook($account->id, $payload))->handle();
    }

    /**
     * The flag the core keeps on a customer: the pair up to 1.8.253, the
     * channel alone on a core that has dropped customers.channel_id (#78).
     */
    protected function assertFlag(int $channel, string $id, Customer $customer, string $message = '')
    {
        $this->assertSame($channel, (int) $customer->channel, $message);
        if (CoreCompat::customersHaveChannelId()) {
            $this->assertSame($id, (string) $customer->channel_id, $message);
        }
    }

    /** Sets a customer's flag by query, writing only the columns this core has. */
    protected function setFlag(Customer $customer, ?int $channel, ?string $id)
    {
        $flag = ['channel' => $channel];
        if (CoreCompat::customersHaveChannelId()) {
            $flag['channel_id'] = $id;
        }
        Customer::where('id', $customer->id)->update($flag);
    }

    protected function bsuidOnly(WhatsAppAccount $account, string $wamid, string $bsuid): array
    {
        return $this->inboundPayload($account, $wamid, $bsuid, 'hola', [[
            'user_id' => $bsuid,
        ]]);
    }

    /**
     * Whether this core's mergeWith() moves the absorbed customer's channel
     * rows itself, as FreeScout master does from 7406d8e (#5863, expected in
     * 1.8.254). Asked of the core's behaviour rather than its version number,
     * because master still reports 1.8.253. Two customers with one row of a
     * channel the module does not own, merged, and the row looked for.
     */
    protected function coreMovesChannelRows(): bool
    {
        $absorbed = new Customer();
        $absorbed->first_name = 'Probe absorbed';
        $absorbed->save();
        CustomerChannel::create($absorbed->id, 98, 'probe-' . uniqid());

        $survivor = new Customer();
        $survivor->first_name = 'Probe survivor';
        $survivor->save();

        $survivor->mergeWith($absorbed);

        return CustomerChannel::where('customer_id', $survivor->id)->where('channel', 98)->exists();
    }

    protected function ownerOf(int $channel, string $id): ?int
    {
        $row = CustomerChannel::where('channel', $channel)->where('channel_id', $id)->first();

        return $row ? (int) $row->customer_id : null;
    }

    public function test_a_business_scoped_id_still_resolves_to_the_survivor_after_a_merge()
    {
        $account = $this->createTestAccount();

        // A placeholder, created by a message that carried only the ID.
        $this->runJob($account, $this->bsuidOnly($account, 'wamid.merge-bsuid-1', 'US.MERGE1'));
        $placeholderId = $this->ownerOf(WhatsAppAccount::CHANNEL_BSUID, 'US.MERGE1');
        $this->assertNotNull($placeholderId);

        // The real record the agent recognises as the same person.
        $this->runJob($account, $this->inboundPayload($account, 'wamid.merge-bsuid-2', '34611200001', 'hola'));
        $survivor = Customer::find($this->ownerOf(WhatsAppAccount::CHANNEL, '+34611200001'));
        $this->assertNotNull($survivor);

        $survivor->mergeWith(Customer::find($placeholderId));

        $this->assertSame(
            (int) $survivor->id,
            $this->ownerOf(WhatsAppAccount::CHANNEL_BSUID, 'US.MERGE1'),
            'the merge took the business-scoped ID with the absorbed record'
        );

        $customersBefore = Customer::count();
        $this->runJob($account, $this->bsuidOnly($account, 'wamid.merge-bsuid-3', 'US.MERGE1'));

        $this->assertSame($customersBefore, Customer::count(), 'the next ID-only message created a duplicate');
        $this->assertSame((int) $survivor->id, $this->ownerOf(WhatsAppAccount::CHANNEL_BSUID, 'US.MERGE1'));
    }

    /**
     * Not only after the next message: straight after the merge, so that a
     * number change Meta announces before the person writes again still finds
     * the row it looks the old number up by.
     */
    public function test_a_phone_number_moves_with_the_merge_without_waiting_for_a_message()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.merge-phone-1', '34611200002', 'hola'));
        $this->runJob($account, $this->inboundPayload($account, 'wamid.merge-phone-2', '34622200002', 'hola'));

        $absorbed = Customer::find($this->ownerOf(WhatsAppAccount::CHANNEL, '+34611200002'));
        $survivor = Customer::find($this->ownerOf(WhatsAppAccount::CHANNEL, '+34622200002'));
        $this->assertNotSame((int) $absorbed->id, (int) $survivor->id);

        $survivor->mergeWith($absorbed);

        $this->assertSame((int) $survivor->id, $this->ownerOf(WhatsAppAccount::CHANNEL, '+34611200002'));
        $this->assertSame((int) $survivor->id, $this->ownerOf(WhatsAppAccount::CHANNEL, '+34622200002'));
    }

    /**
     * Another chat module's identifiers are not ours to move, the same rule
     * as the rewrite and the erasure: the core deletes them as it always did.
     */
    public function test_another_channels_rows_are_left_to_the_core()
    {
        if ($this->coreMovesChannelRows()) {
            $this->markTestSkipped('this core moves every channel row on a merge itself (#5863); there is nothing left for the module to leave alone');
        }

        $absorbed = new Customer();
        $absorbed->first_name = 'Absorbed';
        $absorbed->save();
        CustomerChannel::create($absorbed->id, 99, 'someone-elsewhere');

        $survivor = new Customer();
        $survivor->first_name = 'Survivor';
        $survivor->save();

        $survivor->mergeWith($absorbed);

        $this->assertFalse(
            CustomerChannel::where('channel', 99)->where('channel_id', 'someone-elsewhere')->exists(),
            "another channel's row was moved instead of being left to the core"
        );
    }

    /**
     * The core keeps customers.channel / channel_id as a flag other modules
     * read, and the merge skips them. A survivor that had none, for example
     * an e-mail-only record, gets the absorbed record's WhatsApp flag; one
     * that already had a flag keeps its own.
     */
    public function test_the_channel_flag_follows_only_onto_a_survivor_without_one()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.merge-flag-1', '34611200003', 'hola'));
        $absorbed = Customer::find($this->ownerOf(WhatsAppAccount::CHANNEL, '+34611200003'));

        $emailOnly = new Customer();
        $emailOnly->first_name = 'Email only';
        $emailOnly->save();

        $emailOnly->mergeWith($absorbed);
        $emailOnly = $emailOnly->fresh();

        $this->assertFlag(WhatsAppAccount::CHANNEL, '+34611200003', $emailOnly);

        // And one with its own flag keeps it.
        $this->runJob($account, $this->inboundPayload($account, 'wamid.merge-flag-2', '34622200003', 'hola'));
        $this->runJob($account, $this->inboundPayload($account, 'wamid.merge-flag-3', '34633200003', 'hola'));
        $keeper  = Customer::find($this->ownerOf(WhatsAppAccount::CHANNEL, '+34622200003'));
        $another = Customer::find($this->ownerOf(WhatsAppAccount::CHANNEL, '+34633200003'));

        $keeper->mergeWith($another);

        $this->assertFlag(WhatsAppAccount::CHANNEL, '+34622200003', $keeper->fresh());
    }

    /**
     * The absorbed customer's flag can belong to another chat module while it
     * also holds a WhatsApp row. The flag is not ours to copy, but the row
     * moves, and a survivor with no flag at all would then hold our rows with
     * nothing saying so; nothing sets it later, because linkChannel() finds
     * the row already there (whole-release review of 3.2.0).
     */
    public function test_a_survivor_without_a_flag_gets_one_from_the_rows_it_received()
    {
        $absorbed = new Customer();
        $absorbed->first_name = 'Two channels';
        $absorbed->save();
        CustomerChannel::create($absorbed->id, 99, 'their-id');
        CustomerChannel::create($absorbed->id, WhatsAppAccount::CHANNEL, '+34611200005');
        $this->setFlag($absorbed, 99, 'their-id');
        $absorbed = $absorbed->fresh();

        $survivor = new Customer();
        $survivor->first_name = 'No flag';
        $survivor->save();

        $coreMoves = $this->coreMovesChannelRows();

        $survivor->mergeWith($absorbed);
        $survivor = $survivor->fresh();

        $this->assertSame((int) $survivor->id, $this->ownerOf(WhatsAppAccount::CHANNEL, '+34611200005'));

        if ($coreMoves) {
            // The core moved the rows and copied the absorbed customer's own
            // flag, which is all getChannels() needs; the module adds nothing.
            $this->assertSame(99, (int) $survivor->fresh()->channel, 'the core copies the absorbed flag (#5863)');

            return;
        }

        $this->assertFlag(WhatsAppAccount::CHANNEL, '+34611200005', $survivor);
    }

    /**
     * The survivor's own rows count too: a survivor that already held a row
     * of ours with no flag, merged with a customer that brings none, is
     * flagged from its own row (external review of 3.2.0).
     */
    public function test_a_survivor_without_a_flag_gets_one_from_its_own_rows()
    {
        $survivor = new Customer();
        $survivor->first_name = 'Own row, no flag';
        $survivor->save();
        CustomerChannel::create($survivor->id, WhatsAppAccount::CHANNEL, '+34611200006');

        $absorbed = new Customer();
        $absorbed->first_name = 'Brings nothing';
        $absorbed->save();

        $survivor->mergeWith($absorbed);

        $this->assertFlag(WhatsAppAccount::CHANNEL, '+34611200006', $survivor->fresh());
    }

    /**
     * Half a flag, a channel with no identifier, counts as none (code review
     * of 3.2.0). Only where there is a second half: on a core without
     * customers.channel_id the channel is the whole flag.
     */
    public function test_a_survivor_with_half_a_flag_gets_the_absorbed_ones()
    {
        if (!CoreCompat::customersHaveChannelId()) {
            $this->markTestSkipped('this core has dropped customers.channel_id, so there is no half a flag');
        }

        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.merge-half-1', '34611200004', 'hola'));
        $absorbed = Customer::find($this->ownerOf(WhatsAppAccount::CHANNEL, '+34611200004'));

        $half = new Customer();
        $half->first_name = 'Half a flag';
        $half->save();
        Customer::where('id', $half->id)->update(['channel' => WhatsAppAccount::CHANNEL, 'channel_id' => null]);
        $half = $half->fresh();

        $half->mergeWith($absorbed);

        $this->assertSame('+34611200004', (string) $half->fresh()->channel_id);
    }

    /**
     * If moving the rows fails, the core must still finish the merge: an
     * exception out of the listener would stop mergeWith() between moving the
     * conversations and deleting the absorbed record. The failure is forced by
     * pointing the default connection at one that does not exist for the
     * length of the hook, because nothing a real merge passes makes that
     * update fail on a non-strict MySQL; what is under test is the catch, not
     * the cause.
     */
    public function test_a_failure_to_move_the_rows_is_logged_and_does_not_stop_the_merge()
    {
        $survivor = new Customer();
        $survivor->first_name = 'Survivor';
        $survivor->save();
        $absorbed = new Customer();
        $absorbed->first_name = 'Absorbed';
        $absorbed->save();

        $default = config('database.default');
        \Log::spy();
        config(['database.default' => 'metawhatsapp_missing_connection']);
        try {
            \Eventy::action('customer.merged', $survivor, $absorbed);
        } finally {
            config(['database.default' => $default]);
        }

        \Log::shouldHaveReceived('error')->once();
    }

    /**
     * The gate against the database, asked the way the module uses it: a
     * statement that names a column the table does not have is refused when
     * it is parsed, before any row is matched (#78).
     */
    public function test_the_customers_column_gate_matches_what_this_core_can_really_store()
    {
        $writable = true;

        try {
            Customer::whereRaw('1 = 0')->update(['channel_id' => null]);
        } catch (QueryException $e) {
            $writable = false;
        }

        $this->assertSame(
            $writable,
            CoreCompat::customersHaveChannelId(),
            'the gate and the database disagree about customers.channel_id, so either the'
                . ' module is about to name a column that is not there or it is leaving one'
                . ' unread that is'
        );
    }

    /**
     * What #78 reported: on a core without customers.channel_id the rows
     * moved, then setting the flag failed and every merge logged that the
     * identifiers could not be moved. Run on such a core, this is the test
     * that fails; on an older one it holds the same promise.
     */
    public function test_an_ordinary_merge_logs_no_error_and_flags_the_survivor()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.merge-quiet-1', '34611200007', 'hola'));
        $absorbed = Customer::find($this->ownerOf(WhatsAppAccount::CHANNEL, '+34611200007'));

        $survivor = new Customer();
        $survivor->first_name = 'Quiet merge';
        $survivor->save();

        \Log::spy();
        $survivor->mergeWith($absorbed);

        \Log::shouldNotHaveReceived('error');
        $this->assertSame((int) $survivor->id, $this->ownerOf(WhatsAppAccount::CHANNEL, '+34611200007'));
        $this->assertFlag(WhatsAppAccount::CHANNEL, '+34611200007', $survivor->fresh());
    }
}
