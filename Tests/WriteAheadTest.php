<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Conversation;
use App\Customer;
use App\Thread;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Jobs\ProcessInboundWebhook;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppMessage;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Services\WhatsAppApiClient;
use Modules\MetaWhatsApp\Support\OutboundRecord;
use Modules\MetaWhatsApp\Support\ServiceUsage;

/**
 * Issue #77: the outbound row is written before the send, and a send nobody
 * can confirm is never repeated on its own.
 *
 * Through the text job, which shares every step with the other two through
 * OutboundRecord and OutboundFailure; the template and media jobs are held to
 * the same calls by Tests/RegressionGuardsTest.php.
 */
class WriteAheadTest extends TestCase
{
    use DatabaseTransactions;

    const PHONE = '+34611222333';

    private function reply(WhatsAppAccount $account): Thread
    {
        $customer = new Customer();
        $customer->first_name = 'Write ahead';
        $customer->save();
        $customer->addChannel(WhatsAppAccount::CHANNEL, self::PHONE);

        $conversation = new Conversation();
        $conversation->type           = Conversation::TYPE_CHAT;
        $conversation->state          = Conversation::STATE_PUBLISHED;
        $conversation->subject        = 'PHPUnit';
        $conversation->mailbox_id     = $account->mailbox_id;
        $conversation->customer_id    = $customer->id;
        $conversation->customer_email = '';
        $conversation->status         = Conversation::STATUS_ACTIVE;
        $conversation->source_via     = Conversation::PERSON_CUSTOMER;
        $conversation->source_type    = Conversation::SOURCE_TYPE_API;
        $conversation->preview        = 'x';
        $conversation->save();

        $thread = new Thread();
        $thread->conversation_id    = $conversation->id;
        $thread->user_id            = 1;
        $thread->type               = Thread::TYPE_MESSAGE;
        $thread->status             = $conversation->status;
        $thread->state              = Thread::STATE_PUBLISHED;
        $thread->body               = '<p>a reply</p>';
        $thread->source_via         = Thread::PERSON_USER;
        $thread->source_type        = Thread::SOURCE_TYPE_WEB;
        $thread->customer_id        = $customer->id;
        $thread->created_by_user_id = 1;
        $thread->save();

        return $thread;
    }

    /** Runs the text job with a client whose sendText answers $result, and returns how often it was called. */
    private function runWith(WhatsAppAccount $account, Thread $thread, ?array $result): \stdClass
    {
        $calls = new \stdClass();
        $calls->sends = 0;
        $calls->callbackData = null;

        $client = \Mockery::mock(WhatsAppApiClient::class);
        $client->shouldReceive('sendText')->andReturnUsing(function ($to, $text, $callbackData = null) use ($calls, $result) {
            $calls->sends++;
            $calls->callbackData = $callbackData;

            return $result;
        });
        $client->shouldReceive('markAsRead')->andReturn(['ok' => true, 'http_status' => 200]);

        $job = \Mockery::mock(SendWhatsAppMessage::class, [$account->id, $thread->id, self::PHONE])->makePartial();
        $job->shouldAllowMockingProtectedMethods();
        $job->shouldReceive('apiClient')->andReturn($client);

        try {
            $job->handle();
        } catch (\RuntimeException $e) {
            $calls->threw = $e;
        }

        return $calls;
    }

    /** A `sending` row old enough that no run can still be in flight with it. */
    private function staleRow(WhatsAppAccount $account, Thread $thread, ?int $attachmentId = null): WhatsAppMessage
    {
        $row = OutboundRecord::begin($account->id, $thread, self::PHONE, WhatsAppMessage::CATEGORY_SERVICE, $attachmentId);
        WhatsAppMessage::where('id', $row->id)->update(['created_at' => now()->subMinutes(5)]);

        return $row->fresh();
    }

    private function rows(Thread $thread)
    {
        return WhatsAppMessage::where('thread_id', $thread->id)->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)->get();
    }

    private function unconfirmedNotes(Thread $thread): int
    {
        return Thread::where('conversation_id', $thread->conversation_id)
            ->where('type', Thread::TYPE_NOTE)
            ->where('body', 'like', '%' . e(mb_substr(__('metawhatsapp::metawhatsapp.not_sent_unconfirmed'), 0, 40)) . '%')
            ->count();
    }

    public function test_an_accepted_send_leaves_one_sent_row_with_metas_id()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);

        $calls = $this->runWith($account, $thread, ['ok' => true, 'wamid' => 'wamid.accepted', 'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false, 'ambiguous' => false]);

        $this->assertSame(1, $calls->sends);
        $this->assertSame(OutboundRecord::pendingWamid($thread->id), $calls->callbackData, 'the send did not carry the row\'s identifier');
        $rows = $this->rows($thread);
        $this->assertCount(1, $rows);
        $this->assertSame('wamid.accepted', $rows[0]->wamid);
        $this->assertSame(WhatsAppMessage::STATUS_SENT, $rows[0]->status);
    }

    /**
     * The case #69 and #74 were about, and the one no catch can reach: the
     * worker died after Meta accepted the message and before anything was
     * written. Here the row from before the call is what the retry finds.
     */
    public function test_a_retry_that_finds_the_row_still_sending_does_not_send_and_tells_the_agent()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);
        $this->staleRow($account, $thread);

        $calls = $this->runWith($account, $thread, ['ok' => true, 'wamid' => 'wamid.twice', 'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false, 'ambiguous' => false]);

        $this->assertSame(0, $calls->sends, 'a reply whose send was never seen to finish was sent again');
        $this->assertSame(1, $this->unconfirmedNotes($thread), 'the agent was not told the reply could not be confirmed');

        // And only once, however many runs find it.
        $this->runWith($account, $thread, null);
        $this->assertSame(1, $this->unconfirmedNotes($thread));
    }

    public function test_an_ambiguous_send_is_kept_as_sending_and_not_retried()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);

        $calls = $this->runWith($account, $thread, ['ok' => false, 'wamid' => null, 'http_status' => 0, 'error_code' => null, 'error_message' => 'cURL: Operation timed out', 'transient' => false, 'ambiguous' => true]);

        $this->assertFalse(isset($calls->threw), 'an ambiguous send was handed to the worker for a retry');
        $rows = $this->rows($thread);
        $this->assertCount(1, $rows);
        $this->assertSame(WhatsAppMessage::STATUS_SENDING, $rows[0]->status);
        $this->assertSame(1, $this->unconfirmedNotes($thread));
    }

    public function test_a_send_that_never_left_is_retried_and_leaves_no_row()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);

        $calls = $this->runWith($account, $thread, ['ok' => false, 'wamid' => null, 'http_status' => 0, 'error_code' => null, 'error_message' => 'cURL: Connection refused', 'transient' => true, 'ambiguous' => false]);

        $this->assertTrue(isset($calls->threw), 'a send that never left was not retried');
        $this->assertCount(0, $this->rows($thread), 'the row from before the call would stop the retry');
        $this->assertSame(0, $this->unconfirmedNotes($thread));
    }

    public function test_a_refusal_settles_the_row_instead_of_adding_one()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);

        $this->runWith($account, $thread, ['ok' => false, 'wamid' => null, 'http_status' => 400, 'error_code' => '131026', 'error_message' => 'Receiver incapable', 'transient' => false, 'ambiguous' => false]);

        $rows = $this->rows($thread);
        $this->assertCount(1, $rows, 'one reply ended with two rows');
        $this->assertSame(WhatsAppMessage::STATUS_FAILED, $rows[0]->status);
        $this->assertSame('131026', $rows[0]->error_code);
    }

    private function statusFor(WhatsAppAccount $account, string $wamid, string $status, ?string $callbackData, array $errors = null): void
    {
        $entry = ['id' => $wamid, 'status' => $status, 'timestamp' => (string) time(), 'recipient_id' => ltrim(self::PHONE, '+')];
        if ($callbackData !== null) {
            $entry['biz_opaque_callback_data'] = $callbackData;
        }
        if ($errors !== null) {
            $entry['errors'] = $errors;
        }

        (new ProcessInboundWebhook($account->id, [
            'object' => 'whatsapp_business_account',
            'entry'  => [[
                'id'      => $account->waba_id,
                'changes' => [[
                    'value' => [
                        'messaging_product' => 'whatsapp',
                        'metadata'          => [
                            'display_phone_number' => ltrim($account->phone_number, '+'),
                            'phone_number_id'      => $account->phone_number_id,
                        ],
                        'statuses' => [$entry],
                    ],
                    'field' => 'messages',
                ]],
            ]],
        ]))->handle();
    }

    /** Meta delivered it after all, and its status names the row. */
    public function test_a_status_carrying_the_rows_identifier_settles_it()
    {
        \Log::spy();
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);
        $row     = OutboundRecord::begin($account->id, $thread, self::PHONE, WhatsAppMessage::CATEGORY_SERVICE);
        WhatsAppMessage::where('id', $row->id)->update(['created_at' => now()->subMinutes(5)]);

        $this->statusFor($account, 'wamid.late', 'delivered', $row->wamid);

        $row = $row->fresh();
        $this->assertSame('wamid.late', $row->wamid, 'the row did not learn Meta\'s id');
        $this->assertSame(WhatsAppMessage::STATUS_DELIVERED, $row->status);
        \Log::shouldNotHaveReceived('debug', ['[MetaWhatsApp] Status for unknown wamid', \Mockery::any()]);
    }

    /**
     * Meta's reference does not say which statuses carry the field, and its
     * failed example has none. Without it there is nothing to match on, and
     * guessing would settle the wrong reply: the row stays as it is.
     */
    public function test_a_status_without_the_identifier_leaves_the_row_sending()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);
        $row     = OutboundRecord::begin($account->id, $thread, self::PHONE, WhatsAppMessage::CATEGORY_SERVICE);

        $this->statusFor($account, 'wamid.unknown', 'failed', null, [['code' => 131026, 'title' => 'Receiver incapable']]);

        $this->assertSame(WhatsAppMessage::STATUS_SENDING, $row->fresh()->status);
        $this->assertSame($row->wamid, $row->fresh()->wamid);
    }

    /** A doubtful send is not a cost until Meta says it went out. */
    public function test_a_sending_row_is_not_counted_as_billable()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);
        OutboundRecord::begin($account->id, $thread, self::PHONE, WhatsAppMessage::CATEGORY_SERVICE);

        $this->assertSame(0, ServiceUsage::sentThisMonth($account));
    }

    /**
     * InboundStatusRank lets any update through while the row is in a status
     * it does not rank, which is what lets a `sending` row become sent,
     * delivered, read or failed. Documented as deliberate in its docblock;
     * pinned here so it is not "fixed" away (#77).
     */
    public function test_a_sending_row_accepts_every_status_meta_sends()
    {
        foreach ([WhatsAppMessage::STATUS_SENT, WhatsAppMessage::STATUS_DELIVERED, WhatsAppMessage::STATUS_READ, WhatsAppMessage::STATUS_FAILED] as $incoming) {
            $this->assertTrue(
                \Modules\MetaWhatsApp\Support\InboundStatusRank::outranks($incoming, WhatsAppMessage::STATUS_SENDING),
                'a sending row would refuse ' . $incoming
            );
        }
    }

    /**
     * The health panel shows the channel's last outbound row whatever its
     * status, and printed the raw value: a send nobody confirmed would have
     * read as the untranslated word.
     */
    public function test_the_health_panel_names_a_send_nobody_confirmed()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);
        OutboundRecord::begin($account->id, $thread, self::PHONE, WhatsAppMessage::CATEGORY_SERVICE);

        $html = $this->actingAs($this->makeAdminUser())
            ->get($this->url('/meta-whatsapp/settings/' . $account->id . '/edit'))
            ->assertStatus(200)
            ->getContent();

        $this->assertStringContainsString(e(__('metawhatsapp::metawhatsapp.health_status_sending')), $html);
    }

    /**
     * #77 follow-up. The other statuses printed as stored, so a Catalan or
     * Spanish screen read a translated "not confirmed yet" for one send and
     * an English "delivered" for the next.
     */
    public function test_the_health_panel_labels_every_status_in_the_viewers_language()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);

        // FreeScout reads the interface language from the session, where the
        // login puts the user's own (Localize middleware).
        $admin = $this->makeAdminUser();

        foreach ([
            WhatsAppMessage::STATUS_SENT      => 'enviat',
            WhatsAppMessage::STATUS_DELIVERED => 'lliurat',
            WhatsAppMessage::STATUS_READ      => 'llegit',
            WhatsAppMessage::STATUS_FAILED    => 'ha fallat',
        ] as $status => $label) {
            WhatsAppMessage::create([
                'wamid'           => 'wamid.health-' . uniqid(),
                'account_id'      => $account->id,
                'conversation_id' => $thread->conversation_id,
                'thread_id'       => $thread->id,
                'contact_phone'   => self::PHONE,
                'direction'       => WhatsAppMessage::DIRECTION_OUTBOUND,
                'status'          => $status,
            ]);

            $html = $this->actingAs($admin)
                ->withSession(['user_locale' => 'ca'])
                ->get($this->url('/meta-whatsapp/settings/' . $account->id . '/edit'))
                ->assertStatus(200)
                ->getContent();

            $this->assertStringContainsString(e('Últim estat de lliurament: ' . $label), $html, $status);
        }
    }

    /**
     * Meta's status can arrive before the job has saved the answer to its own
     * send: the status claims the row and moves it on, and the job is still
     * holding the copy it wrote as `sending`. Deciding on that copy would put
     * the row back to `sent`, or take a failure off it (external review of
     * #77).
     */
    public function test_an_answer_that_arrives_after_the_status_does_not_move_the_row_back()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);

        foreach ([WhatsAppMessage::STATUS_DELIVERED, WhatsAppMessage::STATUS_FAILED] as $already) {
            WhatsAppMessage::where('thread_id', $thread->id)->delete();
            $row = OutboundRecord::begin($account->id, $thread, self::PHONE, WhatsAppMessage::CATEGORY_SERVICE);
            WhatsAppMessage::where('id', $row->id)->update(['wamid' => 'wamid.raced', 'status' => $already]);

            OutboundRecord::sent($row, 'wamid.raced');

            $this->assertSame($already, $row->fresh()->status, 'the answer to the send moved a ' . $already . ' row back to sent');
        }
    }

    /** The same race on the doubtful path: a send Meta has confirmed is not reported as unconfirmed. */
    public function test_no_unconfirmed_note_for_a_send_the_status_already_confirmed()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);
        $row     = OutboundRecord::begin($account->id, $thread, self::PHONE, WhatsAppMessage::CATEGORY_SERVICE);
        WhatsAppMessage::where('id', $row->id)->update(['wamid' => 'wamid.confirmed', 'status' => WhatsAppMessage::STATUS_DELIVERED]);

        OutboundRecord::unconfirmed($row, $thread, 'cURL: Operation timed out');

        $this->assertSame(0, $this->unconfirmedNotes($thread), 'the agent was told to check a reply the customer had received');
    }

    /**
     * The template job looked at the channel before the row, and a template
     * leaves a failed row when the channel is off: a retry after a killed
     * worker settled a send Meta may have delivered as "channel inactive,
     * nothing was sent", and Meta's later status found no row to claim (code
     * review of #77). The row is looked at first now, in all three jobs.
     */
    public function test_a_retry_on_a_switched_off_channel_leaves_a_doubtful_send_as_it_is()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);
        $row     = $this->staleRow($account, $thread);
        $account->is_active = false;
        $account->save();

        (new \Modules\MetaWhatsApp\Jobs\SendWhatsAppTemplate($account->id, $thread->id, self::PHONE))->handle();

        $this->assertCount(1, $this->rows($thread));
        $this->assertSame(WhatsAppMessage::STATUS_SENDING, $row->fresh()->status, 'a send nobody confirmed was settled as failed');
        $this->assertSame(1, $this->unconfirmedNotes($thread));
    }

    /**
     * A `sending` row this young can still be a send in progress in another
     * run, so finding it is not yet a reason to tell the agent anything.
     */
    public function test_a_row_still_in_flight_is_not_reported()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);
        OutboundRecord::begin($account->id, $thread, self::PHONE, WhatsAppMessage::CATEGORY_SERVICE);

        $calls = $this->runWith($account, $thread, null);

        $this->assertSame(0, $calls->sends);
        $this->assertSame(0, $this->unconfirmedNotes($thread), 'a send still in flight was reported as unconfirmed');
    }

    /**
     * The reply hook, for a reply with no files now: its only row may carry
     * an attachment_id, the text having ridden as that file's caption. Any
     * row means the reply was dealt with (code review of #77).
     */
    public function test_the_reply_hook_does_not_send_the_text_again_after_its_file_is_gone()
    {
        \Illuminate\Support\Facades\Queue::fake();
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);
        WhatsAppMessage::create([
            'wamid' => 'wamid.caption-rode', 'account_id' => $account->id, 'conversation_id' => $thread->conversation_id,
            'thread_id' => $thread->id, 'attachment_id' => 424242, 'contact_phone' => self::PHONE,
            'direction' => WhatsAppMessage::DIRECTION_OUTBOUND, 'status' => WhatsAppMessage::STATUS_SENT,
        ]);
        $conversation = Conversation::find($thread->conversation_id);

        \Eventy::action('chat_conversation.send_reply', $conversation, collect([$thread]), $conversation->customer);

        \Illuminate\Support\Facades\Queue::assertNotPushed(SendWhatsAppMessage::class);
    }

    /** The channel deleted while a send was in flight: Meta's answer has nothing to settle, and must not throw. */
    public function test_an_answer_for_a_row_that_is_gone_is_ignored()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);
        $row     = OutboundRecord::begin($account->id, $thread, self::PHONE, WhatsAppMessage::CATEGORY_SERVICE);
        WhatsAppMessage::where('id', $row->id)->delete();

        OutboundRecord::sent($row, 'wamid.orphan');

        $this->assertSame(0, WhatsAppMessage::where('wamid', 'wamid.orphan')->count());
    }

    /**
     * An erasure that runs while a send is in flight cleans the row; settling
     * the send afterwards must not write the phone back, neither through
     * Meta's id, which carries it, nor through the failure path (code review
     * of #77).
     */
    public function test_settling_a_row_erased_in_flight_writes_no_identifier_back()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);

        $row = OutboundRecord::begin($account->id, $thread, self::PHONE, WhatsAppMessage::CATEGORY_SERVICE);
        WhatsAppMessage::where('id', $row->id)->update(['wamid' => WhatsAppMessage::erasedWamid($row->wamid), 'contact_phone' => null]);
        OutboundRecord::sent($row, 'wamid.carries-the-phone');
        $this->assertSame(WhatsAppMessage::erasedWamid('wamid.carries-the-phone'), $row->fresh()->wamid, 'Meta\'s id went back onto an erased row');

        WhatsAppMessage::where('thread_id', $thread->id)->delete();
        $row = OutboundRecord::begin($account->id, $thread, self::PHONE, WhatsAppMessage::CATEGORY_SERVICE);
        WhatsAppMessage::where('id', $row->id)->update(['wamid' => WhatsAppMessage::erasedWamid($row->wamid), 'contact_phone' => null]);
        \Modules\MetaWhatsApp\Support\OutboundFailure::record($account->id, $thread, '131026', self::PHONE);
        $this->assertNull($row->fresh()->contact_phone, 'the failure path wrote the phone back onto an erased row');
    }

    /**
     * An erasure during the send rewrites the identifier Meta will echo back.
     * Its fingerprint is the same every time, so the status still finds the
     * row, and the row learns Meta's id only as a fingerprint (external review
     * of #77).
     */
    public function test_a_status_still_finds_a_row_erased_during_the_send()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);
        $row     = OutboundRecord::begin($account->id, $thread, self::PHONE, WhatsAppMessage::CATEGORY_SERVICE);
        $echoed  = $row->wamid;
        WhatsAppMessage::where('id', $row->id)->update([
            'wamid' => WhatsAppMessage::erasedWamid($row->wamid), 'contact_phone' => null, 'created_at' => now()->subMinutes(5),
        ]);

        $this->statusFor($account, 'wamid.after-erasure', 'delivered', $echoed);

        $row = $row->fresh();
        $this->assertSame(WhatsAppMessage::STATUS_DELIVERED, $row->status, 'Meta\'s confirmation was dropped and the row stayed sending');
        $this->assertSame(WhatsAppMessage::erasedWamid('wamid.after-erasure'), $row->wamid, 'Meta\'s id went onto an erased row');
        $this->assertNull($row->contact_phone);
    }
}
