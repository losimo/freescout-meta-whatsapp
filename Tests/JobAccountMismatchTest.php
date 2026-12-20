<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Attachment;
use App\Conversation;
use App\Customer;
use App\Mailbox;
use App\Thread;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppMedia;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppMessage;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppTemplate;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Services\WhatsAppApiClient;

/**
 * #103, point 1, and the 3.9.0 review conditions (option A): a queued send
 * goes out only from the account of the mailbox the conversation is in when
 * the job runs.
 *
 * A job carries the account it was prepared with, and the conversation can
 * move while it waits in the queue (the core's undo delay, a stopped worker,
 * a retry from failed_jobs). A job queued by 3.8.0 can also carry another
 * account from the start: the 3.8.0 template send took the account of any
 * message row of the conversation. In both cases the job and the mailbox
 * disagree, and the job is refused with one note instead of sending from a
 * channel the conversation no longer belongs to. A mailbox with no account
 * at all is a disagreement too.
 *
 * The 3.8.0 payloads below are the bytes serialize() gave for these classes
 * at b7e0ba3 (v3.8.0), copied in rather than rebuilt from the classes, so a
 * property added later cannot make the test build a different payload.
 */
class JobAccountMismatchTest extends TestCase
{
    use DatabaseTransactions;

    const PHONE = '+34611222333';

    const NOTE_KEY = 'not_sent_account_mismatch';

    /** @var resource|null */
    private $server;

    /** @var string|null */
    private $requestLog;

    protected function setUp(): void
    {
        parent::setUp();
        // The suite runs this way in production too: FreeScout reports
        // everything, so a deprecation in unserialize() would fail the job.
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

    // -----------------------------------------------------------------
    // Fixtures
    // -----------------------------------------------------------------

    private function conversationIn(int $mailboxId, string $body = '<p>reply</p>'): Thread
    {
        $customer = new Customer();
        $customer->first_name = self::PHONE;
        $customer->save();
        // A real reply only exists for a customer with a route; without it
        // the erasure guard refuses first and nothing here is measured.
        $customer->addChannel(WhatsAppAccount::CHANNEL, self::PHONE);

        $conversation = new Conversation();
        $conversation->type           = Conversation::TYPE_CHAT;
        $conversation->state          = Conversation::STATE_PUBLISHED;
        $conversation->subject        = 'PHPUnit';
        $conversation->mailbox_id     = $mailboxId;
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
        $thread->body               = $body;
        $thread->source_via         = Thread::PERSON_USER;
        $thread->source_type        = Thread::SOURCE_TYPE_WEB;
        $thread->customer_id        = $customer->id;
        $thread->created_by_user_id = 1;
        $thread->save();

        return $thread;
    }

    /** The conversation moves while the job waits: the core's "Move". */
    private function moveTo(Thread $thread, int $mailboxId): void
    {
        $conversation = Conversation::find($thread->conversation_id);
        $conversation->mailbox_id = $mailboxId;
        $conversation->save();
    }

    private function mailboxWithoutAccount(): Mailbox
    {
        $mailbox = new Mailbox();
        $mailbox->name       = 'PHPUnit e-mail';
        $mailbox->email      = 'plain-' . mt_rand(100000, 999999) . '@example.com';
        $mailbox->out_method = Mailbox::OUT_METHOD_PHP_MAIL;
        $mailbox->in_server  = '';
        $mailbox->out_server = '';
        $mailbox->save();

        return $mailbox;
    }

    private function attachmentOn(Thread $thread): Attachment
    {
        return Attachment::create('photo.jpg', 'image/jpeg', Attachment::typeNameToInt('image'), 'fake', '', false, $thread->id);
    }

    private function messageJobThatMustNotSend(int $accountId, int $threadId): SendWhatsAppMessage
    {
        $job = \Mockery::mock(SendWhatsAppMessage::class, [$accountId, $threadId, self::PHONE])->makePartial();
        $job->shouldAllowMockingProtectedMethods();
        $job->shouldNotReceive('apiClient');

        return $job;
    }

    private function mediaJobThatMustNotSend(int $accountId, int $threadId, int $attachmentId): SendWhatsAppMedia
    {
        $job = \Mockery::mock(SendWhatsAppMedia::class, [$accountId, $threadId, self::PHONE, $attachmentId, 'caption'])->makePartial();
        $job->shouldAllowMockingProtectedMethods();
        $job->shouldNotReceive('apiClient');

        return $job;
    }

    /** Every template the client is asked to send, through the job's app() seam. */
    private function recordTemplateSends(): \ArrayObject
    {
        $sent = new \ArrayObject();
        $this->app->bind(WhatsAppApiClient::class, function ($app, $params) use ($sent) {
            return new class($params['account'], $sent) extends WhatsAppApiClient {
                private $sent;

                public function __construct($account, $sent)
                {
                    parent::__construct($account);
                    $this->sent = $sent;
                }

                public function sendTemplate(string $to, string $name, string $lang, array $bodyParams = [], ?string $callbackData = null, ?array $components = null): array
                {
                    $this->sent->append(['account_id' => $this->account->id, 'to' => $to, 'name' => $name]);

                    return [
                        'ok' => true, 'wamid' => 'wamid.template-' . count($this->sent), 'http_status' => 200,
                        'error_code' => null, 'error_message' => null, 'transient' => false,
                    ];
                }
            };
        });

        return $sent;
    }

    /**
     * A throwaway Graph API that accepts every message and writes down each
     * request it gets, for the jobs that build their client with `new` and so
     * cannot be handed a fake once they have been unserialized.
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

    /** @return string[] one line per message the throwaway Graph API received */
    private function graphRequests(): array
    {
        $lines = array_filter(explode("\n", (string) file_get_contents($this->requestLog)));

        return array_values(array_filter($lines, function ($line) {
            return strpos($line, '/messages') !== false;
        }));
    }

    /** The bytes serialize() gave for SendWhatsAppMessage at v3.8.0 (b7e0ba3). */
    private function messageJobAsSerializedBy380(int $accountId, int $threadId): string
    {
        return 'O:45:"Modules\\MetaWhatsApp\\Jobs\\SendWhatsAppMessage":11:{'
            . 's:5:"tries";i:3;'
            . "s:12:\"\0*\0accountId\";i:" . $accountId . ';'
            . "s:11:\"\0*\0threadId\";i:" . $threadId . ';'
            . "s:10:\"\0*\0toPhone\";s:12:\"+34611222333\";"
            . "s:6:\"\0*\0job\";N;"
            . 's:10:"connection";N;s:5:"queue";N;s:15:"chainConnection";N;s:10:"chainQueue";N;s:5:"delay";N;s:7:"chained";a:0:{}}';
    }

    /** The bytes serialize() gave for a picker SendWhatsAppTemplate at v3.8.0 (b7e0ba3). */
    private function templateJobAsSerializedBy380(int $accountId, int $threadId): string
    {
        return 'O:46:"Modules\\MetaWhatsApp\\Jobs\\SendWhatsAppTemplate":14:{'
            . 's:5:"tries";i:3;'
            . "s:12:\"\0*\0accountId\";i:" . $accountId . ';'
            . "s:11:\"\0*\0threadId\";i:" . $threadId . ';'
            . "s:10:\"\0*\0toPhone\";s:12:\"+34611222333\";"
            . "s:13:\"\0*\0templateId\";N;"
            . "s:19:\"\0*\0templateLanguage\";N;"
            . "s:12:\"\0*\0variables\";a:1:{s:22:\"__metawhatsapp_send_v1\";a:3:{s:4:\"name\";s:5:\"hello\";s:8:\"language\";s:2:\"en\";s:10:\"components\";a:0:{}}}"
            . "s:6:\"\0*\0job\";N;"
            . 's:10:"connection";N;s:5:"queue";N;s:15:"chainConnection";N;s:10:"chainQueue";N;s:5:"delay";N;s:7:"chained";a:0:{}}';
    }

    /** What a worker gets back from the queue, with every notice reported. */
    private function unserializeLikeAWorker(string $payload)
    {
        $job = unserialize($payload);
        $this->assertIsObject($job, 'the 3.8.0 payload did not unserialize');

        return $job;
    }

    // -----------------------------------------------------------------
    // Assertions
    // -----------------------------------------------------------------

    private function notesOf(Thread $thread)
    {
        return Thread::where('conversation_id', $thread->conversation_id)
            ->where('type', Thread::TYPE_NOTE)
            ->get();
    }

    private function assertOneMismatchNote(Thread $thread): void
    {
        $notes = $this->notesOf($thread);

        $this->assertCount(1, $notes, 'one refusal, one note');
        $this->assertStringContainsString(
            '"mwa_refused_reason":"metawhatsapp::metawhatsapp.' . self::NOTE_KEY . '"',
            (string) $notes->first()->getOriginal('meta'),
            'the note is not the account-mismatch one'
        );
        $this->assertStringContainsString(
            __('metawhatsapp::metawhatsapp.' . self::NOTE_KEY),
            $notes->first()->body
        );
    }

    private function assertNoRowClaimsASend(Thread $thread): void
    {
        $this->assertSame(
            0,
            WhatsAppMessage::where('thread_id', $thread->id)
                ->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)
                ->where('status', '!=', WhatsAppMessage::STATUS_FAILED)
                ->count(),
            'a row that is not failed says the send happened or is under way'
        );
    }

    // -----------------------------------------------------------------
    // Moved to another channel's mailbox while the job waited
    // -----------------------------------------------------------------

    public function test_a_reply_whose_conversation_moved_to_another_channel_is_refused_with_one_note()
    {
        $old = $this->createTestAccount();
        $new = $this->createTestAccount(['phone_number' => '+34600111222']);
        $thread = $this->conversationIn($old->mailbox_id);
        $this->moveTo($thread, $new->mailbox_id);

        $this->messageJobThatMustNotSend($old->id, $thread->id)->handle();

        $this->assertOneMismatchNote($thread);
        $this->assertSame(0, WhatsAppMessage::where('thread_id', $thread->id)->count(), 'a reply refused here keeps no row');
    }

    public function test_the_files_of_a_reply_whose_conversation_moved_are_refused_with_one_note()
    {
        $old = $this->createTestAccount();
        $new = $this->createTestAccount(['phone_number' => '+34600111222']);
        $thread = $this->conversationIn($old->mailbox_id);
        $first  = $this->attachmentOn($thread);
        $second = $this->attachmentOn($thread);
        $this->moveTo($thread, $new->mailbox_id);

        $this->mediaJobThatMustNotSend($old->id, $thread->id, $first->id)->handle();
        $this->mediaJobThatMustNotSend($old->id, $thread->id, $second->id)->handle();

        $this->assertOneMismatchNote($thread);
        $this->assertSame(0, WhatsAppMessage::where('thread_id', $thread->id)->count(), 'a file refused here keeps no row');
    }

    /**
     * The template keeps a failed row, as its other refusals do: it is the
     * trace a button press leaves, and without it PendingTemplate would read
     * the template as unanswered and block the agent's new one for ten
     * minutes, the opposite of "send it again".
     */
    public function test_a_template_whose_conversation_moved_to_another_channel_is_refused_with_one_note()
    {
        $old = $this->createTestAccount();
        $new = $this->createTestAccount(['phone_number' => '+34600111222']);
        $thread = $this->conversationIn($old->mailbox_id, '[WhatsApp template] hello');
        $this->moveTo($thread, $new->mailbox_id);
        $sent = $this->recordTemplateSends();

        (new SendWhatsAppTemplate($old->id, $thread->id, self::PHONE, null, null, null, ['name' => 'hello', 'language' => 'en', 'components' => []]))->handle();

        $this->assertCount(0, $sent, 'the template went out from the channel the conversation left');
        $this->assertOneMismatchNote($thread);
        $this->assertNoRowClaimsASend($thread);
        $this->assertSame(
            ['failed'],
            WhatsAppMessage::where('thread_id', $thread->id)->pluck('status')->all()
        );
        $this->assertNull(
            \Modules\MetaWhatsApp\Support\PendingTemplate::find($thread->conversation_id),
            'the refused template still blocks the next one'
        );
    }

    // -----------------------------------------------------------------
    // Moved to a mailbox without any account
    // -----------------------------------------------------------------

    public function test_a_reply_moved_to_a_mailbox_without_a_channel_is_refused_with_the_same_note()
    {
        $old = $this->createTestAccount();
        $thread = $this->conversationIn($old->mailbox_id);
        $this->moveTo($thread, $this->mailboxWithoutAccount()->id);

        $this->messageJobThatMustNotSend($old->id, $thread->id)->handle();

        $this->assertOneMismatchNote($thread);
        $this->assertSame(0, WhatsAppMessage::where('thread_id', $thread->id)->count());
    }

    public function test_a_file_moved_to_a_mailbox_without_a_channel_is_refused_with_the_same_note()
    {
        $old = $this->createTestAccount();
        $thread = $this->conversationIn($old->mailbox_id);
        $attachment = $this->attachmentOn($thread);
        $this->moveTo($thread, $this->mailboxWithoutAccount()->id);

        $this->mediaJobThatMustNotSend($old->id, $thread->id, $attachment->id)->handle();

        $this->assertOneMismatchNote($thread);
        $this->assertSame(0, WhatsAppMessage::where('thread_id', $thread->id)->count());
    }

    public function test_a_template_moved_to_a_mailbox_without_a_channel_is_refused_with_the_same_note()
    {
        $old = $this->createTestAccount();
        $thread = $this->conversationIn($old->mailbox_id, '[WhatsApp template] hello');
        $this->moveTo($thread, $this->mailboxWithoutAccount()->id);
        $sent = $this->recordTemplateSends();

        (new SendWhatsAppTemplate($old->id, $thread->id, self::PHONE, null, null, null, ['name' => 'hello', 'language' => 'en', 'components' => []]))->handle();

        $this->assertCount(0, $sent);
        $this->assertOneMismatchNote($thread);
        $this->assertNoRowClaimsASend($thread);
    }

    // -----------------------------------------------------------------
    // Which note wins when the job's own account cannot send
    // -----------------------------------------------------------------

    /**
     * The job's account is switched off and the conversation moved too. The
     * account check runs first and its note is the one written: the agent
     * learns the channel is stopped, and no second note follows.
     */
    public function test_an_inactive_job_account_keeps_its_own_note_and_writes_no_second_one()
    {
        $old = $this->createTestAccount(['is_active' => false]);
        $new = $this->createTestAccount(['phone_number' => '+34600111222']);
        $thread = $this->conversationIn($old->mailbox_id);
        $this->moveTo($thread, $new->mailbox_id);

        $this->messageJobThatMustNotSend($old->id, $thread->id)->handle();

        $notes = $this->notesOf($thread);
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('not_sent_channel_inactive', (string) $notes->first()->getOriginal('meta'));
    }

    public function test_a_deleted_job_account_keeps_its_own_note_and_writes_no_second_one()
    {
        $old = $this->createTestAccount();
        $new = $this->createTestAccount(['phone_number' => '+34600111222']);
        $thread = $this->conversationIn($old->mailbox_id);
        $this->moveTo($thread, $new->mailbox_id);
        $oldId = $old->id;
        $old->delete();

        $this->messageJobThatMustNotSend($oldId, $thread->id)->handle();

        $notes = $this->notesOf($thread);
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('not_sent_channel_gone', (string) $notes->first()->getOriginal('meta'));
    }

    // -----------------------------------------------------------------
    // A job queued by 3.8.0, unserialized and run by 3.9.0
    // -----------------------------------------------------------------

    public function test_a_380_reply_job_with_the_mailboxs_account_sends_as_before()
    {
        $account = $this->createTestAccount();
        $thread  = $this->conversationIn($account->mailbox_id);
        $this->serveGraph();

        $job = $this->unserializeLikeAWorker($this->messageJobAsSerializedBy380($account->id, $thread->id));
        $job->handle();

        $requests = $this->graphRequests();
        $this->assertCount(1, $requests, 'the 3.8.0 reply was not sent exactly once');
        $this->assertStringContainsString('/' . $account->phone_number_id . '/messages', $requests[0]);
        $this->assertStringContainsString('"to":"' . self::PHONE . '"', $requests[0]);
        $this->assertSame(
            [WhatsAppMessage::STATUS_SENT],
            WhatsAppMessage::where('thread_id', $thread->id)->pluck('status')->all()
        );
        $this->assertCount(0, $this->notesOf($thread));
    }

    public function test_a_380_reply_job_with_another_account_is_refused_with_the_note()
    {
        $old = $this->createTestAccount();
        $new = $this->createTestAccount(['phone_number' => '+34600111222']);
        $thread = $this->conversationIn($new->mailbox_id);
        $this->serveGraph();

        $job = $this->unserializeLikeAWorker($this->messageJobAsSerializedBy380($old->id, $thread->id));
        $job->handle();

        $this->assertCount(0, $this->graphRequests(), 'the 3.8.0 reply went out from another channel');
        $this->assertOneMismatchNote($thread);
        $this->assertSame(0, WhatsAppMessage::where('thread_id', $thread->id)->count());
    }

    public function test_a_380_template_job_with_the_mailboxs_account_sends_as_before()
    {
        $account = $this->createTestAccount();
        $thread  = $this->conversationIn($account->mailbox_id, '[WhatsApp template] hello');
        $sent    = $this->recordTemplateSends();

        $job = $this->unserializeLikeAWorker($this->templateJobAsSerializedBy380($account->id, $thread->id));
        $job->handle();

        $this->assertSame(
            [['account_id' => $account->id, 'to' => self::PHONE, 'name' => 'hello']],
            $sent->getArrayCopy()
        );
        $this->assertSame(
            [WhatsAppMessage::STATUS_SENT],
            WhatsAppMessage::where('thread_id', $thread->id)->pluck('status')->all()
        );
        $this->assertCount(0, $this->notesOf($thread));
    }

    /**
     * The case the spec names: a 3.8.0 template took the account of any row
     * of the conversation, so it can reach the queue already holding an
     * account that is not the mailbox's.
     */
    public function test_a_380_template_job_with_another_account_is_refused_with_the_note()
    {
        $old = $this->createTestAccount();
        $new = $this->createTestAccount(['phone_number' => '+34600111222']);
        $thread = $this->conversationIn($new->mailbox_id, '[WhatsApp template] hello');
        $sent   = $this->recordTemplateSends();

        $job = $this->unserializeLikeAWorker($this->templateJobAsSerializedBy380($old->id, $thread->id));
        $job->handle();

        $this->assertCount(0, $sent, 'the 3.8.0 template went out from another channel');
        $this->assertOneMismatchNote($thread);
        $this->assertNoRowClaimsASend($thread);
    }
}
