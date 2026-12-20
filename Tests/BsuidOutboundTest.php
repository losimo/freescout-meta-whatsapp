<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Conversation;
use App\Customer;
use App\Thread;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppMedia;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppMessage;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppTemplate;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Services\WhatsAppApiClient;
use Modules\MetaWhatsApp\Support\ErrorRecord;
use Modules\MetaWhatsApp\Support\OutboundFailure;
use Modules\MetaWhatsApp\Support\OutboundGuard;
use Modules\MetaWhatsApp\Support\PersonalDataErasure;

/**
 * #75, 3.9.0. What goes to Meta and what is stored when the recipient is a
 * business-scoped ID (BSUID).
 *
 * The jobs carry the BSUID in `$toPhone` with ReplyRecipient's mark in
 * front. Meta gets it, unmarked, in `recipient` and never in `to`
 * (business-scoped-user-ids.md:601-610: both may go and `to` wins; one alone
 * is allowed). The rows keep it, unmarked, in `contact_user_id` with
 * `contact_phone` null, which is where the erasure screen looks for it
 * (PersonalDataErasure, `contact_user_id`). The erasure guard asks about the
 * BSUID the job carries: a live one is sent, an erased one is refused with
 * the erasure note. And the mark itself never leaves the job: not in a note,
 * a log line, a row, an error record or an exception message.
 */
class BsuidOutboundTest extends TestCase
{
    use DatabaseTransactions;

    const PHONE = '+34611222999';

    /** Meta's example, docs/referencia/meta-whatsapp-docs-2026-11-22/business-scoped-user-ids.md:37. */
    const BSUID = 'US.13491208655302741918';

    /** A parent BSUID, `ENT` after the country code, business-scoped-user-ids.md:51. */
    const PARENT_BSUID = 'US.ENT.11815799212886844830';

    const MARK = 'bsuid:';

    /** @var resource|null */
    private $server;

    /** @var string|null */
    private $requestLog;

    /** @var \stdClass|null what the template job's client writes down */
    private $templateSeen;

    protected function setUp(): void
    {
        parent::setUp();
        // FreeScout reports everything; the queue's unserialize runs that way.
        error_reporting(-1);
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        if ($this->requestLog !== null && file_exists($this->requestLog)) {
            unlink($this->requestLog);
        }
        parent::tearDown();
    }

    /**
     * The longest BSUID Meta's page allows: two letters and a period, `ENT.`
     * for a parent, then up to 128 alphanumeric characters
     * (business-scoped-user-ids.md:37 and :51). 135 characters.
     */
    private function longestBsuid(): string
    {
        return 'US.ENT.' . str_repeat('A1', 64);
    }

    // -----------------------------------------------------------------
    // Fixtures
    // -----------------------------------------------------------------

    /**
     * A conversation whose customer wrote with a BSUID and no number, with a
     * reply waiting to go out. The channel row (104) is left out for an ID
     * longer than this core's customer_channel.channel_id: the inbound row
     * alone already holds it.
     */
    private function bsuidConversation(WhatsAppAccount $account, string $bsuid = self::BSUID): Thread
    {
        $customer = new Customer();
        $customer->first_name = 'BSUID outbound';
        $customer->save();
        if (strlen($bsuid) <= \Modules\MetaWhatsApp\Support\CoreCompat::customerChannelIdMax()) {
            \App\CustomerChannel::create($customer->id, WhatsAppAccount::CHANNEL_BSUID, $bsuid);
        }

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
        $conversation->channel        = WhatsAppAccount::CHANNEL;
        $conversation->updateFolder();
        $conversation->save();

        // Inside the window: the customer wrote a minute ago.
        WhatsAppMessage::create([
            'wamid'           => 'wamid.bsuid-outbound-in.' . uniqid('', true),
            'account_id'      => $account->id,
            'conversation_id' => $conversation->id,
            'contact_phone'   => null,
            'contact_user_id' => $bsuid,
            'direction'       => WhatsAppMessage::DIRECTION_INBOUND,
            'status'          => WhatsAppMessage::STATUS_RECEIVED,
        ]);

        $thread = new Thread();
        $thread->conversation_id    = $conversation->id;
        $thread->user_id            = 1;
        $thread->type               = Thread::TYPE_MESSAGE;
        $thread->status             = $conversation->status;
        $thread->state              = Thread::STATE_PUBLISHED;
        $thread->body               = '<p>reply to an ID</p>';
        $thread->source_via         = Thread::PERSON_USER;
        $thread->source_type        = Thread::SOURCE_TYPE_WEB;
        $thread->customer_id        = $customer->id;
        $thread->created_by_user_id = 1;
        $thread->save();

        return $thread;
    }

    private function attachmentOn(Thread $thread): \App\Attachment
    {
        return \App\Attachment::create('photo.jpg', 'image/jpeg', \App\Attachment::typeNameToInt('image'), 'fake-bytes', '', false, $thread->id);
    }

    /**
     * A real client whose only fake parts are the network calls: the payload
     * is built by the code under test and written down here. `result` is
     * what Meta answers; `onSend` runs while the request is "in flight".
     */
    private function capturingClient(WhatsAppAccount $account, \stdClass $seen): WhatsAppApiClient
    {
        return new class ($account, $seen) extends WhatsAppApiClient {
            private $seen;

            public function __construct($account, $seen)
            {
                parent::__construct($account);
                $this->seen = $seen;
            }

            protected function postMessagePayload(array $payload, ?string $callbackData = null): array
            {
                $this->seen->payloads[] = $payload;
                if (isset($this->seen->onSend)) {
                    call_user_func($this->seen->onSend);
                }

                return $this->seen->result ?? [
                    'ok' => true, 'wamid' => 'wamid.bsuid-sent.' . count($this->seen->payloads), 'http_status' => 200,
                    'error_code' => null, 'error_message' => null, 'transient' => false,
                ];
            }

            public function uploadMedia(string $path, string $mimeType, string $filename): array
            {
                return ['ok' => true, 'media_id' => 'meta-media-bsuid', 'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false];
            }

            public function markAsRead(string $wamid): array
            {
                return ['ok' => true, 'http_status' => 200];
            }
        };
    }

    private function seen(?array $result = null): \stdClass
    {
        $seen = new \stdClass();
        $seen->payloads = [];
        if ($result !== null) {
            $seen->result = $result;
        }

        return $seen;
    }

    private function refusal(string $code = '131049'): array
    {
        return [
            'ok' => false, 'wamid' => null, 'http_status' => 400,
            'error_code' => $code, 'error_message' => 'Refused by Meta', 'error_title' => 'Refused by Meta', 'transient' => false,
        ];
    }

    private function transientFailure(): array
    {
        return [
            'ok' => false, 'wamid' => null, 'http_status' => 0,
            'error_code' => null, 'error_message' => 'cURL: connection refused', 'transient' => true,
        ];
    }

    private function textJob(WhatsAppAccount $account, Thread $thread, string $to, \stdClass $seen): SendWhatsAppMessage
    {
        $job = \Mockery::mock(SendWhatsAppMessage::class, [$account->id, $thread->id, $to])->makePartial();
        $job->shouldAllowMockingProtectedMethods();
        $job->shouldReceive('apiClient')->andReturn($this->capturingClient($account, $seen));

        return $job;
    }

    private function mediaJob(WhatsAppAccount $account, Thread $thread, string $to, int $attachmentId, \stdClass $seen): SendWhatsAppMedia
    {
        $job = \Mockery::mock(SendWhatsAppMedia::class, [$account->id, $thread->id, $to, $attachmentId, 'a caption'])->makePartial();
        $job->shouldAllowMockingProtectedMethods();
        $job->shouldReceive('apiClient')->andReturn($this->capturingClient($account, $seen));

        return $job;
    }

    /**
     * The template job builds its client through the container. Bound once:
     * binding again an abstract already resolved makes the container
     * resolve it again on the spot, without the account.
     */
    private function templateJob(WhatsAppAccount $account, Thread $thread, string $to, \stdClass $seen): SendWhatsAppTemplate
    {
        if ($this->templateSeen === null) {
            $this->app->bind(WhatsAppApiClient::class, function ($app, $params) {
                return $this->capturingClient($params['account'], $this->templateSeen);
            });
        }
        $this->templateSeen = $seen;

        return new SendWhatsAppTemplate($account->id, $thread->id, $to, null, null, null, [
            'name' => 'hello', 'language' => 'en', 'components' => [],
        ]);
    }

    private function notesOf(Thread $thread): array
    {
        return Thread::where('conversation_id', $thread->conversation_id)
            ->where('type', Thread::TYPE_NOTE)
            ->pluck('body')
            ->all();
    }

    private function rowsOf(Thread $thread)
    {
        return WhatsAppMessage::where('thread_id', $thread->id)->get();
    }

    private function assertRecipientIs(string $bsuid, array $payload, string $what): void
    {
        $this->assertSame($bsuid, $payload['recipient'] ?? null, $what . ': the BSUID is not in `recipient`');
        $this->assertArrayNotHasKey('to', $payload, $what . ': `to` was sent next to `recipient`, and Meta would take `to`');
        $this->assertSame('individual', $payload['recipient_type'] ?? null, $what . ': recipient_type changed');
    }

    // -----------------------------------------------------------------
    // The payload: `to` for a phone, `recipient` for a BSUID, never both
    // -----------------------------------------------------------------

    public function test_each_send_puts_a_phone_in_to_and_a_bsuid_in_recipient_never_both()
    {
        $account = $this->createTestAccount();
        $seen    = $this->seen();
        $client  = $this->capturingClient($account, $seen);

        $sends = [
            'text'     => function (string $to) use ($client) { return $client->sendText($to, 'hello'); },
            'template' => function (string $to) use ($client) { return $client->sendTemplate($to, 'hello', 'en', ['x']); },
            'media'    => function (string $to) use ($client) { return $client->sendMedia($to, 'image', 'media-1', 'caption'); },
        ];

        foreach ($sends as $kind => $send) {
            $send(self::PHONE);
            $payload = end($seen->payloads);
            $this->assertSame(self::PHONE, $payload['to'] ?? null, $kind . ': a phone is not in `to`');
            $this->assertArrayNotHasKey('recipient', $payload, $kind . ': a phone went out as `recipient` as well');
            $this->assertSame('individual', $payload['recipient_type']);

            foreach ([self::BSUID, self::PARENT_BSUID, $this->longestBsuid()] as $bsuid) {
                $send(self::MARK . $bsuid);
                $this->assertRecipientIs($bsuid, end($seen->payloads), $kind . ' to ' . strlen($bsuid) . ' characters');
            }
        }

        $this->assertSame(135, strlen($this->longestBsuid()));
        $this->assertStringNotContainsString(self::MARK, json_encode($seen->payloads), 'the mark reached Meta');
    }

    /**
     * The mark with nothing after it is no recipient: nothing is built, never
     * `recipient: ""`, and the exception names no recipient.
     */
    public function test_an_empty_mark_never_builds_a_payload()
    {
        $account = $this->createTestAccount();
        $seen    = $this->seen();
        $client  = $this->capturingClient($account, $seen);

        $sends = [
            function () use ($client) { return $client->sendText(self::MARK, 'hello'); },
            function () use ($client) { return $client->sendTemplate(self::MARK . '  ', 'hello', 'en'); },
            function () use ($client) { return $client->sendMedia(self::MARK, 'image', 'media-1'); },
        ];
        foreach ($sends as $i => $send) {
            try {
                $send();
                $this->fail('send ' . $i . ' to an empty mark did not refuse');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringNotContainsString(self::MARK, strtolower($e->getMessage()));
            }
        }

        $this->assertSame([], $seen->payloads, 'a payload was built for no recipient');
    }

    // -----------------------------------------------------------------
    // The three jobs, sent to a live BSUID
    // -----------------------------------------------------------------

    public function test_a_reply_to_a_bsuid_is_sent_with_recipient_and_stored_as_the_id()
    {
        $account = $this->createTestAccount();
        $thread  = $this->bsuidConversation($account);
        $seen    = $this->seen();

        $this->textJob($account, $thread, self::MARK . self::BSUID, $seen)->handle();

        $this->assertCount(1, $seen->payloads, 'the reply to a live BSUID was not sent (the erasure guard refused it?)');
        $this->assertRecipientIs(self::BSUID, $seen->payloads[0], 'text');
        $row = $this->rowsOf($thread)->first();
        $this->assertSame(WhatsAppMessage::STATUS_SENT, $row->status);
        $this->assertSame(self::BSUID, $row->contact_user_id);
        $this->assertNull($row->contact_phone);
        $this->assertSame([], $this->notesOf($thread));
    }

    public function test_a_file_to_a_bsuid_is_sent_with_recipient_and_stored_as_the_id()
    {
        $account    = $this->createTestAccount();
        $thread     = $this->bsuidConversation($account, $this->longestBsuid());
        $attachment = $this->attachmentOn($thread);
        $seen       = $this->seen();

        $this->mediaJob($account, $thread, self::MARK . $this->longestBsuid(), $attachment->id, $seen)->handle();

        $this->assertCount(1, $seen->payloads, 'the file to a live BSUID was not sent');
        $this->assertRecipientIs($this->longestBsuid(), $seen->payloads[0], 'media');
        $row = WhatsAppMessage::where('attachment_id', $attachment->id)->first();
        $this->assertSame(WhatsAppMessage::STATUS_SENT, $row->status);
        $this->assertSame($this->longestBsuid(), $row->contact_user_id, 'the 135-character ID was cut on the way to the row');
        $this->assertNull($row->contact_phone);
    }

    public function test_a_template_to_a_bsuid_is_sent_with_recipient_and_stored_as_the_id()
    {
        $account = $this->createTestAccount();
        $thread  = $this->bsuidConversation($account, self::PARENT_BSUID);
        $seen    = $this->seen();

        $this->templateJob($account, $thread, self::MARK . self::PARENT_BSUID, $seen)->handle();

        $this->assertCount(1, $seen->payloads, 'the template to a live BSUID was not sent');
        $this->assertRecipientIs(self::PARENT_BSUID, $seen->payloads[0], 'template');
        $row = $this->rowsOf($thread)->first();
        $this->assertSame(WhatsAppMessage::STATUS_SENT, $row->status);
        $this->assertSame(self::PARENT_BSUID, $row->contact_user_id);
        $this->assertNull($row->contact_phone);
    }

    /** The phone path is unchanged: `to`, and the phone in contact_phone. */
    public function test_a_reply_to_a_phone_still_goes_in_to_and_is_stored_as_the_phone()
    {
        $account = $this->createTestAccount();
        $thread  = $this->bsuidConversation($account);
        WhatsAppMessage::create([
            'wamid' => 'wamid.bsuid-outbound-phone', 'account_id' => $account->id,
            'conversation_id' => $thread->conversation_id, 'contact_phone' => self::PHONE,
            'direction' => WhatsAppMessage::DIRECTION_INBOUND, 'status' => WhatsAppMessage::STATUS_RECEIVED,
        ]);
        $seen = $this->seen();

        $this->textJob($account, $thread, self::PHONE, $seen)->handle();

        $this->assertSame(self::PHONE, $seen->payloads[0]['to'] ?? null);
        $this->assertArrayNotHasKey('recipient', $seen->payloads[0]);
        $row = $this->rowsOf($thread)->first();
        $this->assertSame(self::PHONE, $row->contact_phone);
        $this->assertNull($row->contact_user_id);
    }

    // -----------------------------------------------------------------
    // Failure rows
    // -----------------------------------------------------------------

    public function test_a_refused_send_to_a_bsuid_stores_the_id_on_the_failed_row()
    {
        $account = $this->createTestAccount();
        $thread  = $this->bsuidConversation($account);

        $this->textJob($account, $thread, self::MARK . self::BSUID, $this->seen($this->refusal()))->handle();

        $rows = $this->rowsOf($thread);
        $this->assertCount(1, $rows);
        $this->assertSame(WhatsAppMessage::STATUS_FAILED, $rows[0]->status);
        $this->assertSame(self::BSUID, $rows[0]->contact_user_id);
        $this->assertNull($rows[0]->contact_phone);
        $this->assertCount(1, $this->notesOf($thread), 'the refusal left no note');
    }

    /** A failure written without a pending row: the firstOrCreate branch. */
    public function test_a_failure_recorded_before_any_send_stores_the_id()
    {
        $account = $this->createTestAccount();
        $thread  = $this->bsuidConversation($account);

        OutboundFailure::record($account->id, $thread, 'account_inactive', self::MARK . self::BSUID);

        $row = $this->rowsOf($thread)->first();
        $this->assertSame(self::BSUID, $row->contact_user_id);
        $this->assertNull($row->contact_phone);
    }

    // -----------------------------------------------------------------
    // Erasure
    // -----------------------------------------------------------------

    public function test_the_erasure_guard_holds_a_live_bsuid_and_drops_an_erased_one()
    {
        $account = $this->createTestAccount();
        $this->bsuidConversation($account);

        $this->assertTrue(OutboundGuard::stillHoldsPhone(self::MARK . self::BSUID), 'a live BSUID is refused as erased');
        $this->assertFalse(OutboundGuard::stillHoldsPhone(self::MARK), 'an empty mark is held');
        $this->assertFalse(OutboundGuard::stillHoldsPhone(self::MARK . 'US.00000000000000000001'), 'a BSUID nobody holds is held');
        $this->assertFalse(OutboundGuard::stillHoldsPhone(self::BSUID), 'an unmarked BSUID was taken for a phone that is held');

        PersonalDataErasure::erase(self::BSUID);

        $this->assertFalse(OutboundGuard::stillHoldsPhone(self::MARK . self::BSUID), 'an erased BSUID is still held');
    }

    /** By the customer channel (104) alone, with no row of ours holding it. */
    public function test_the_erasure_guard_holds_a_bsuid_known_only_by_its_channel_row()
    {
        $customer = new Customer();
        $customer->first_name = 'Channel only';
        $customer->save();
        \App\CustomerChannel::create($customer->id, WhatsAppAccount::CHANNEL_BSUID, self::BSUID);

        $this->assertTrue(OutboundGuard::stillHoldsPhone(self::MARK . self::BSUID));
    }

    public function test_each_job_to_a_bsuid_erased_while_it_waited_sends_nothing_and_leaves_the_erasure_note()
    {
        $account    = $this->createTestAccount();
        $text       = $this->bsuidConversation($account);
        $media      = $this->bsuidConversation($account);
        $attachment = $this->attachmentOn($media);
        $template   = $this->bsuidConversation($account);
        $seen       = $this->seen();

        PersonalDataErasure::erase(self::BSUID);

        $this->textJob($account, $text, self::MARK . self::BSUID, $seen)->handle();
        $this->mediaJob($account, $media, self::MARK . self::BSUID, $attachment->id, $seen)->handle();
        $this->templateJob($account, $template, self::MARK . self::BSUID, $seen)->handle();

        $this->assertSame([], $seen->payloads, 'a job sent to an erased BSUID');
        $erased = __('metawhatsapp::metawhatsapp.not_sent_contact_erased');
        foreach (['text' => $text, 'media' => $media, 'template' => $template] as $kind => $thread) {
            $notes = $this->notesOf($thread);
            $this->assertCount(1, $notes, $kind . ': not exactly one note');
            $this->assertStringContainsString($erased, $notes[0], $kind . ': the note is not the erasure note');
            $this->assertCount(0, $this->rowsOf($thread), $kind . ': a row was written for an erased contact');
        }
        $this->assertSame(0, WhatsAppMessage::where('contact_user_id', self::BSUID)->count(), 'the erased BSUID was written back');
    }

    /** Erased while the request was in flight, then refused by Meta: the pending branch. */
    public function test_a_bsuid_erased_in_flight_then_refused_is_not_written_back()
    {
        $account = $this->createTestAccount();
        $thread  = $this->bsuidConversation($account);
        $seen    = $this->seen($this->refusal());
        $seen->onSend = function () {
            PersonalDataErasure::erase(self::BSUID);
        };

        $this->textJob($account, $thread, self::MARK . self::BSUID, $seen)->handle();

        $this->assertCount(1, $seen->payloads, 'the send did not start, so the race was not tested');
        $rows = $this->rowsOf($thread);
        $this->assertCount(1, $rows);
        $this->assertSame(WhatsAppMessage::STATUS_FAILED, $rows[0]->status);
        $this->assertNull($rows[0]->contact_user_id, 'the failure wrote the erased BSUID back');
        $this->assertNull($rows[0]->contact_phone);
        $this->assertSame(0, WhatsAppMessage::where('contact_user_id', self::BSUID)->count());
    }

    /** Erased between the job's guard and a failure with no pending row: the firstOrCreate branch. */
    public function test_a_failure_for_an_erased_bsuid_without_a_pending_row_is_not_written_back()
    {
        $account = $this->createTestAccount();
        $thread  = $this->bsuidConversation($account);
        PersonalDataErasure::erase(self::BSUID);

        OutboundFailure::record($account->id, $thread, 'account_mismatch', self::MARK . self::BSUID);

        $row = $this->rowsOf($thread)->first();
        $this->assertNotNull($row, 'no failed row: the branch was not reached');
        $this->assertNull($row->contact_user_id, 'the failure wrote the erased BSUID back');
        $this->assertSame(0, WhatsAppMessage::where('contact_user_id', self::BSUID)->count());
    }

    /** The phone twin of the test above: the same branch nulls a phone too. */
    public function test_a_failure_for_an_erased_phone_without_a_pending_row_is_not_written_back()
    {
        $account = $this->createTestAccount();
        $thread  = $this->bsuidConversation($account);
        WhatsAppMessage::create([
            'wamid' => 'wamid.bsuid-outbound-phone-erased', 'account_id' => $account->id,
            'conversation_id' => $thread->conversation_id, 'contact_phone' => self::PHONE,
            'direction' => WhatsAppMessage::DIRECTION_INBOUND, 'status' => WhatsAppMessage::STATUS_RECEIVED,
        ]);
        PersonalDataErasure::erase(self::PHONE);

        OutboundFailure::record($account->id, $thread, 'account_mismatch', self::PHONE);

        $row = $this->rowsOf($thread)->first();
        $this->assertNotNull($row, 'no failed row: the branch was not reached');
        $this->assertSame(WhatsAppMessage::STATUS_FAILED, $row->status);
        $this->assertNull($row->contact_phone, 'the failure wrote the erased phone back');
        $this->assertSame(0, WhatsAppMessage::where('contact_phone', self::PHONE)->count());
    }

    // -----------------------------------------------------------------
    // Status webhooks
    // -----------------------------------------------------------------

    /**
     * A failed status: no `contacts` block and, for a send to a BSUID, no
     * `recipient_id` (business-scoped-user-ids.md:30 and :937; the shape is
     * the failed example at :1047-1075 without `recipient_id`, and whether
     * `recipient_user_id` comes is not relied on).
     */
    private function failedStatus(WhatsAppAccount $account, string $wamid): string
    {
        return json_encode([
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
                        'statuses' => [[
                            'id'        => $wamid,
                            'status'    => 'failed',
                            'timestamp' => (string) time(),
                            'errors'    => [[
                                'code'       => 131049,
                                'title'      => 'This message was not delivered to maintain healthy ecosystem engagement.',
                                'message'    => 'This message was not delivered to maintain healthy ecosystem engagement.',
                                'error_data' => ['details' => 'In order to maintain a healthy ecosystem engagement, the message failed to be delivered.'],
                            ]],
                        ]],
                    ],
                    'field' => 'messages',
                ]],
            ]],
        ]);
    }

    private function postWebhook(string $body): void
    {
        config(['queue.default' => 'sync']);
        $response = $this->call('POST', $this->url('/meta-whatsapp/webhook'), [], [], [], $this->signedHeaders($body), $body);
        $this->assertSame(200, $response->getStatusCode(), 'the webhook did not accept the status');
    }

    public function test_a_failed_status_for_a_bsuid_send_without_recipient_id_is_matched_by_wamid_and_noted()
    {
        $account = $this->createTestAccount();
        $thread  = $this->bsuidConversation($account);
        $this->textJob($account, $thread, self::MARK . self::BSUID, $this->seen())->handle();
        $row = $this->rowsOf($thread)->first();
        $this->assertSame(WhatsAppMessage::STATUS_SENT, $row->status);

        $this->postWebhook($this->failedStatus($account, $row->wamid));

        $row = WhatsAppMessage::find($row->id);
        $this->assertSame(WhatsAppMessage::STATUS_FAILED, $row->status, 'the status was not matched by its wamid');
        $this->assertNotNull($row->failure_noted_at);
        $this->assertCount(1, $this->notesOf($thread), 'the failure left no note');
        $this->assertStringContainsString('131049', $this->notesOf($thread)[0]);
        $this->assertSame(self::BSUID, $row->contact_user_id);
    }

    public function test_a_failed_status_with_an_unknown_wamid_is_logged_as_before_and_touches_nothing()
    {
        $account = $this->createTestAccount();
        $thread  = $this->bsuidConversation($account);
        $this->textJob($account, $thread, self::MARK . self::BSUID, $this->seen())->handle();
        \Log::spy();

        $this->postWebhook($this->failedStatus($account, 'wamid.nobody-knows-this-one'));

        \Log::shouldHaveReceived('error')->withArgs(function ($message) {
            return $message === '[MetaWhatsApp] Failed status for an unknown wamid, with no conversation to show it on';
        })->once();
        $this->assertSame(WhatsAppMessage::STATUS_SENT, $this->rowsOf($thread)->first()->status);
        $this->assertSame([], $this->notesOf($thread));
    }

    // -----------------------------------------------------------------
    // A job queued in the 3.8.0 format, carrying a BSUID
    // -----------------------------------------------------------------

    /**
     * A throwaway Graph API that accepts every message and writes down each
     * request, for a job that builds its client with `new` once unserialized.
     * The same server as JobAccountMismatchTest's.
     */
    private function serveGraph(): void
    {
        $this->requestLog = tempnam(sys_get_temp_dir(), 'mwa-graph-');
        $port = 20000 + random_int(0, 9999);
        $script = '$s = stream_socket_server("tcp://127.0.0.1:' . $port . '"); '
            . 'while ($c = @stream_socket_accept($s, 30)) { '
            . 'stream_set_timeout($c, 2); '
            . '$r = ""; while (strpos($r, "\r\n\r\n") === false && !feof($c)) { $d = fread($c, 8192); if ($d === "" || $d === false) { break; } $r .= $d; } '
            . 'if ($r === "") { fclose($c); continue; } '
            . '$p = strpos($r, "\r\n\r\n"); $head = substr($r, 0, $p); $body = substr($r, $p + 4); '
            . '$len = preg_match("/Content-Length:\s*(\d+)/i", $head, $m) ? (int) $m[1] : 0; '
            . 'while (strlen($body) < $len && !feof($c)) { $d = fread($c, 8192); if ($d === "" || $d === false) { break; } $body .= $d; } '
            . 'file_put_contents(' . var_export($this->requestLog, true) . ', strtok($head, "\r\n") . " " . $body . "\n", FILE_APPEND); '
            . '$out = "{\"messaging_product\":\"whatsapp\",\"messages\":[{\"id\":\"wamid.local-ok\"}]}"; '
            . 'fwrite($c, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($out) . "\r\nConnection: close\r\n\r\n" . $out); '
            . 'fclose($c); }';

        $this->server = proc_open([PHP_BINARY, '-r', $script], [], $pipes);

        for ($i = 0; $i < 50; $i++) {
            $probe = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 0.1);
            if ($probe) {
                fclose($probe);
                config(['metawhatsapp.api_base' => 'http://127.0.0.1:' . $port, 'app.proxy' => '']);

                return;
            }
            usleep(100000);
        }
        $this->fail('the local server never came up');
    }

    /**
     * SendWhatsAppMessage as serialize() wrote it at v3.8.0 (b7e0ba3), the
     * layout JobAccountMismatchTest copies, with a marked BSUID in `toPhone`.
     */
    private function messageJobInThe380Layout(int $accountId, int $threadId, string $to): string
    {
        return 'O:45:"Modules\\MetaWhatsApp\\Jobs\\SendWhatsAppMessage":11:{'
            . 's:5:"tries";i:3;'
            . "s:12:\"\0*\0accountId\";i:" . $accountId . ';'
            . "s:11:\"\0*\0threadId\";i:" . $threadId . ';'
            . "s:10:\"\0*\0toPhone\";s:" . strlen($to) . ':"' . $to . '";'
            . "s:6:\"\0*\0job\";N;"
            . 's:10:"connection";N;s:5:"queue";N;s:15:"chainConnection";N;s:10:"chainQueue";N;s:5:"delay";N;s:7:"chained";a:0:{}}';
    }

    public function test_a_bsuid_job_in_the_queue_across_the_update_is_sent_with_recipient()
    {
        $account = $this->createTestAccount();
        $thread  = $this->bsuidConversation($account);
        $this->serveGraph();

        $job = unserialize($this->messageJobInThe380Layout($account->id, $thread->id, self::MARK . self::BSUID));
        $this->assertInstanceOf(SendWhatsAppMessage::class, $job, 'the queued payload did not unserialize');
        $job->handle();

        $lines = array_values(array_filter(explode("\n", (string) file_get_contents($this->requestLog)), function ($line) {
            // The read receipt goes to the same endpoint after the send.
            return strpos($line, '/messages') !== false && strpos($line, '"status":"read"') === false;
        }));
        $this->assertCount(1, $lines, 'the queued reply was not sent exactly once');
        $this->assertStringContainsString('"recipient":"' . self::BSUID . '"', $lines[0]);
        $this->assertStringNotContainsString('"to":', $lines[0]);
        $this->assertStringNotContainsString(self::MARK, $lines[0]);
        $this->assertSame(self::BSUID, $this->rowsOf($thread)->first()->contact_user_id);
    }

    // -----------------------------------------------------------------
    // The mark never leaves the job
    // -----------------------------------------------------------------

    /**
     * The three jobs, each through success, refusal and failure, with a
     * BSUID; then everything they could have written is read back: the
     * notes, every log call, every row of meta_whatsapp_messages, the error
     * record, and the exceptions they threw. The mark is in none of them,
     * and the BSUID itself is in no log line and no error record, where a
     * phone does not appear either.
     */
    public function test_the_mark_reaches_no_note_log_row_error_record_or_exception()
    {
        ErrorRecord::setEnabled(true);
        \Log::spy();
        $account    = $this->createTestAccount();
        $exceptions = [];
        $to         = self::MARK . self::BSUID;

        $outcomes = [
            'success' => null,
            'refusal' => $this->refusal('131042'),
            'failure' => $this->transientFailure(),
        ];

        foreach ($outcomes as $outcome => $result) {
            $text       = $this->bsuidConversation($account);
            $media      = $this->bsuidConversation($account);
            $attachment = $this->attachmentOn($media);
            $template   = $this->bsuidConversation($account);

            $jobs = [
                $this->textJob($account, $text, $to, $this->seen($result)),
                $this->mediaJob($account, $media, $to, $attachment->id, $this->seen($result)),
                $this->templateJob($account, $template, $to, $this->seen($result)),
            ];
            foreach ($jobs as $job) {
                try {
                    $job->handle();
                } catch (\Throwable $e) {
                    $exceptions[] = get_class($e) . ': ' . $e->getMessage();
                    // What the worker does once the retries are over.
                    $job->failed($e);
                }
            }
        }

        // The jobs' own refusal: the contact erased while they waited.
        $text       = $this->bsuidConversation($account, self::PARENT_BSUID);
        $media      = $this->bsuidConversation($account, self::PARENT_BSUID);
        $attachment = $this->attachmentOn($media);
        $template   = $this->bsuidConversation($account, self::PARENT_BSUID);
        PersonalDataErasure::erase(self::PARENT_BSUID);
        $to = self::MARK . self::PARENT_BSUID;
        foreach ([
            $this->textJob($account, $text, $to, $this->seen()),
            $this->mediaJob($account, $media, $to, $attachment->id, $this->seen()),
            $this->templateJob($account, $template, $to, $this->seen()),
        ] as $job) {
            $job->handle();
            $job->failed(new \RuntimeException('retries over'));
        }

        $this->assertNotEmpty($exceptions, 'no job failed, so the exception messages were not checked');

        $notes = Thread::where('type', Thread::TYPE_NOTE)
            ->whereIn('conversation_id', WhatsAppMessage::where('account_id', $account->id)->pluck('conversation_id'))
            ->pluck('body')->all();
        $this->assertGreaterThanOrEqual(6, count($notes), 'too few notes were written, so the notes were not checked');

        $logged = json_encode($this->loggedCalls());

        $rows    = json_encode(DB::table('meta_whatsapp_messages')->where('account_id', $account->id)->get());
        $records = json_encode(DB::table(config('activitylog.table_name'))->where('log_name', ErrorRecord::LOG_NAME)->get());

        $this->assertStringContainsString('131042', $records, 'the refusal left no error record, so the records were not checked');

        foreach ([
            'a note'           => json_encode($notes),
            'a log line'       => $logged,
            'a row'            => $rows,
            'an error record'  => $records,
            'an exception'     => json_encode($exceptions),
        ] as $where => $haystack) {
            $this->assertStringNotContainsString(self::MARK, strtolower($haystack), 'the mark reached ' . $where);
        }
        foreach (['a log line' => $logged, 'an error record' => $records, 'a note' => json_encode($notes)] as $where => $haystack) {
            $this->assertStringNotContainsString(self::BSUID, $haystack, 'the BSUID is in ' . $where . ' in the clear');
            $this->assertStringNotContainsString(self::PARENT_BSUID, $haystack, 'the parent BSUID is in ' . $where . ' in the clear');
        }
        $this->assertStringContainsString(self::BSUID, $rows, 'no row holds the BSUID, so the rows were not checked');
    }

    /** Every call the Log spy received, method and arguments. */
    private function loggedCalls(): array
    {
        $calls = [];
        $spy   = \Log::getFacadeRoot();
        foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug', 'log'] as $level) {
            try {
                $spy->shouldHaveReceived($level)->withArgs(function (...$args) use (&$calls, $level) {
                    $calls[] = [$level, $args];

                    return true;
                });
            } catch (\Mockery\Exception\InvalidCountException $e) {
                // Never called at this level.
            }
        }
        $this->assertNotEmpty($calls, 'the Log spy saw nothing, so the log lines were not checked');

        return $calls;
    }
}
