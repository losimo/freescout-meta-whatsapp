<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Conversation;
use App\CustomerChannel;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Jobs\ProcessInboundWebhook;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Support\CoreCompat;
use Modules\MetaWhatsApp\Support\ErrorRecord;

/**
 * How wide customer_channel.channel_id is on this core, and what happens to
 * a customer known only by a WhatsApp ID that does not fit (#75).
 *
 * 64 characters up to FreeScout 1.8.253 and 191 after it. Meta documents a
 * business-scoped ID as a country code, a period and up to 128 characters,
 * with ENT in between for a parent one, so the narrow column cannot hold
 * every one and the wide one can. These run on both sides: the narrow one on
 * 1.8.252 and 1.8.253, the wide one on a container with the core's master.
 */
class ChannelIdWidthTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        ErrorRecord::setEnabled(true);
    }

    protected function runJob(WhatsAppAccount $account, array $payload)
    {
        (new ProcessInboundWebhook($account->id, $payload))->handle();
    }

    /**
     * The measurement against what the column really keeps. FreeScout runs
     * MySQL outside strict mode, so a value too long is cut without a word:
     * writing one exactly as wide as measured must come back whole, and one
     * character more must not.
     */
    public function test_the_measured_width_is_what_the_column_really_keeps()
    {
        $max      = CoreCompat::customerChannelIdMax();
        $customer = new \App\Customer();
        $customer->first_name = 'Width';
        $customer->save();

        $fits = str_repeat('7', $max);
        \DB::table('customer_channel')->insert(['customer_id' => $customer->id, 'channel' => 99, 'channel_id' => $fits]);
        $this->assertSame($fits, \DB::table('customer_channel')->where('customer_id', $customer->id)->value('channel_id'),
            'a value as wide as the measurement did not come back whole');

        \DB::table('customer_channel')->where('customer_id', $customer->id)->delete();

        $longer = str_repeat('8', $max + 1);
        try {
            \DB::table('customer_channel')->insert(['customer_id' => $customer->id, 'channel' => 99, 'channel_id' => $longer]);
            $stored = \DB::table('customer_channel')->where('customer_id', $customer->id)->value('channel_id');
            $this->assertNotSame($longer, $stored, 'the column kept more than the measurement says, so the module refuses IDs it could store');
        } catch (QueryException $e) {
            $this->assertTrue(true, 'a strict database refused it, which also says the measurement is the edge');
        }
    }

    /** On a widened core, the longest BSUID Meta documents is learned like any other. */
    public function test_a_widened_core_files_the_longest_documented_business_scoped_id()
    {
        if (CoreCompat::customerChannelIdMax() < 135) {
            $this->markTestSkipped('this core keeps ' . CoreCompat::customerChannelIdMax() . ' characters, too few for it');
        }

        $account = $this->createTestAccount();
        $bsuid   = 'US.ENT.' . str_repeat('A', 128);

        $this->runJob($account, $this->inboundPayload($account, 'wamid.wide-1', $bsuid, 'hola', [['user_id' => $bsuid]]));

        $row = CustomerChannel::where('channel', WhatsAppAccount::CHANNEL_BSUID)->where('channel_id', $bsuid)->first();
        $this->assertNotNull($row, 'a BSUID the core can hold was not learned');
        $this->assertNotNull(WhatsAppMessage::where('wamid', 'wamid.wide-1')->value('conversation_id'), 'the message was not filed');
    }

    /**
     * On a narrow core, a customer known only by an ID that does not fit:
     * the message is lost, and the administrator is told once, with nothing
     * that names who wrote (MarkoD and the #60 boundary, on #75).
     */
    public function test_a_message_that_cannot_be_filed_reaches_the_administrator_once_and_names_nobody()
    {
        $account = $this->createTestAccount();
        $bsuid   = $this->bsuidTooLongForTheCore('');
        $payload = $this->inboundPayload($account, 'wamid.narrow-1', $bsuid, 'hola', [['user_id' => $bsuid]]);

        \Log::spy();
        $this->runJob($account, $payload);
        $this->runJob($account, $payload);

        \Log::shouldHaveReceived('error')->withArgs(function ($message) {
            return strpos($message, 'Message lost') !== false && strpos($message, 'Update FreeScout') !== false;
        })->once();

        $records = \Spatie\Activitylog\Models\Activity::where('log_name', ErrorRecord::LOG_NAME)->get();
        $this->assertCount(1, $records, 'a redelivery recorded the loss again, or it was not recorded');
        $this->assertStringContainsString('lost', $records[0]->description);
        $this->assertStringContainsString('update FreeScout', $records[0]->description);

        $json = json_encode($records[0]->properties) . $records[0]->description;
        $this->assertStringNotContainsString(substr($bsuid, 0, 20), $json, 'the record names who wrote');
        $this->assertSame(0, Conversation::where('mailbox_id', $account->mailbox_id)->count());
    }
}
