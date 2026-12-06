<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Conversation;
use App\Customer;
use App\Thread;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppMedia;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppMessage;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppTemplate;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Services\WhatsAppApiClient;
use Modules\MetaWhatsApp\Support\OutboundRecord;

/**
 * #77, the throw right after Meta's 2xx: Meta accepted the message and
 * OutboundRecord::sent() failed to record it. The row stays `sending`.
 *
 * Thrown on, the worker retried within seconds, found a row younger than
 * OutboundRecord::IN_FLIGHT_SECONDS and stayed silent: the agent was never
 * told, and the exception carried the database's message, phone and Meta's
 * id included, to laravel.log. Now the job logs a line with ids only and
 * puts itself back on the queue for later than that window, so the retry
 * finds the row old enough and tells the agent once.
 *
 * Driven through Laravel's own Worker::process(), with a queued job that
 * stands in for the database queue's: what the worker does with a release
 * on the last attempt is the worker's code, not a guess about it.
 */
class SentThrowsTest extends TestCase
{
    use DatabaseTransactions;

    const PHONE = '+34611222333';

    /** What Meta's id looks like: it carries the phone number (T02). */
    const META_WAMID = 'wamid.HBgLMzQ2MTEyMjIzMzMVAgARGBI5QTdBRkY0';

    const ACCEPTED = ['ok' => true, 'wamid' => self::META_WAMID, 'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false, 'ambiguous' => false];

    /** @var \stdClass */
    private $state;

    protected function setUp(): void
    {
        parent::setUp();

        $this->state = new \stdClass();
        $this->state->armed    = false;
        $this->state->sends    = 0;
        $this->state->receipts = 0;

        // sent() fails the way the database fails: the first write to the
        // row after Meta's answer throws a QueryException whose bindings
        // carry the phone and Meta's id, as Laravel's would.
        $state = $this->state;
        DB::listen(function (QueryExecuted $query) use ($state) {
            if (!$state->armed || stripos($query->sql, 'update') !== 0 || strpos($query->sql, 'meta_whatsapp_messages') === false) {
                return;
            }
            $state->armed = false;

            $pdo = new \PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
            $pdo->errorInfo = ['HY000', 2006, 'MySQL server has gone away'];

            throw new QueryException('update meta_whatsapp_messages set wamid = ?, contact_phone = ? where id = ?', [SentThrowsTest::META_WAMID, SentThrowsTest::PHONE, 1], $pdo);
        });
    }

    public static function jobs(): array
    {
        return [
            'text'     => ['text'],
            'file'     => ['file'],
            'template' => ['template'],
        ];
    }

    private function reply(WhatsAppAccount $account): Thread
    {
        $customer = new Customer();
        $customer->first_name = 'Sent throws';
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

        // The customer wrote first: the window is open, and there is a
        // message for the read receipt to mark.
        WhatsAppMessage::create([
            'wamid'           => 'wamid.inbound-' . uniqid(),
            'account_id'      => $account->id,
            'conversation_id' => $conversation->id,
            'contact_phone'   => self::PHONE,
            'direction'       => WhatsAppMessage::DIRECTION_INBOUND,
            'status'          => WhatsAppMessage::STATUS_RECEIVED,
        ]);

        return $thread;
    }

    /**
     * A fresh instance of the job, as the worker unserializes one for every
     * attempt, with a client whose send is accepted and arms the failure of
     * the write that follows when $throw is true.
     */
    private function makeJob(string $kind, WhatsAppAccount $account, Thread $thread, ?int $attachmentId, bool $throw)
    {
        $state  = $this->state;
        $accept = function () use ($state, $throw) {
            $state->sends++;
            $state->armed = $throw;

            return self::ACCEPTED;
        };

        $client = \Mockery::mock(WhatsAppApiClient::class);
        $client->shouldReceive('sendText')->andReturnUsing($accept);
        $client->shouldReceive('sendMedia')->andReturnUsing($accept);
        $client->shouldReceive('sendTemplate')->andReturnUsing($accept);
        $client->shouldReceive('uploadMedia')->andReturn(['ok' => true, 'media_id' => 'meta-media-1', 'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false]);
        $client->shouldReceive('markAsRead')->andReturnUsing(function () use ($state) {
            $state->receipts++;

            return ['ok' => true, 'http_status' => 200];
        });

        if ($kind === 'text') {
            $job = \Mockery::mock(SendWhatsAppMessage::class, [$account->id, $thread->id, self::PHONE])->makePartial();
            $seam = 'apiClient';
        } elseif ($kind === 'file') {
            $job = \Mockery::mock(SendWhatsAppMedia::class, [$account->id, $thread->id, self::PHONE, $attachmentId, 'hola'])->makePartial();
            $seam = 'apiClient';
        } else {
            $job = \Mockery::mock(SendWhatsAppTemplate::class, [$account->id, $thread->id, self::PHONE, 'hello_world', 'en_US', []])->makePartial();
            $seam = 'makeClient';
        }
        $job->shouldAllowMockingProtectedMethods();
        $job->shouldReceive($seam)->andReturn($client);

        return $job;
    }

    /** @return array [account, thread, attachment id or null] */
    private function scene(string $kind): array
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);
        $attachmentId = null;
        if ($kind === 'file') {
            $attachment   = \App\Attachment::create('photo.jpg', 'image/jpeg', \App\Attachment::typeNameToInt('image'), 'fake-bytes', '', false, $thread->id);
            $attachmentId = (int) $attachment->id;
        }

        return [$account, $thread, $attachmentId];
    }

    /** One attempt through the real worker. Returns what process() threw, if anything. */
    private function attempt(FakeQueuedJob $queued): ?\Throwable
    {
        try {
            app('queue.worker')->process('database', $queued, new WorkerOptions(0, 128, 60, 3, 0));
        } catch (\Throwable $e) {
            return $e;
        }

        return null;
    }

    /**
     * The worker picks the released job up again once its delay is over.
     * The delay passes by ageing the reply's rows by exactly what release()
     * was given (the clock cannot be frozen here: the core's Carbon is too
     * old for PHP 8.2's setTestNow()).
     */
    private function reserveAgain(FakeQueuedJob $queued, $command, Thread $thread): void
    {
        foreach (WhatsAppMessage::where('thread_id', $thread->id)->get() as $row) {
            WhatsAppMessage::where('id', $row->id)->update(['created_at' => $row->created_at->copy()->subSeconds((int) $queued->releasedWith)]);
        }
        $queued->reserveAgain($command);
    }

    private function row(Thread $thread, ?int $attachmentId): WhatsAppMessage
    {
        $query = WhatsAppMessage::where('thread_id', $thread->id)->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND);
        $attachmentId ? $query->where('attachment_id', $attachmentId) : $query->whereNull('attachment_id');

        $rows = $query->get();
        $this->assertCount(1, $rows);

        return $rows[0];
    }

    private function unconfirmedNotes(Thread $thread): int
    {
        return Thread::where('conversation_id', $thread->conversation_id)
            ->where('type', Thread::TYPE_NOTE)
            ->where('body', 'like', '%' . e(mb_substr(__('metawhatsapp::metawhatsapp.not_sent_unconfirmed'), 0, 40)) . '%')
            ->count();
    }

    /** Every log call, with its arguments, flattened to one string each. */
    private function recordLogs(): \ArrayObject
    {
        $lines = new \ArrayObject();
        Log::swap(new class($lines) {
            private $lines;

            public function __construct(\ArrayObject $lines)
            {
                $this->lines = $lines;
            }

            public function __call($method, $arguments)
            {
                $this->lines[] = $method . ' ' . json_encode($arguments);
            }
        });

        return $lines;
    }

    private function assertCarriesNoNumber(string $where, string $text): void
    {
        $this->assertStringNotContainsString(self::PHONE, $text, $where . ' carries the phone number');
        $this->assertStringNotContainsString('611222333', $text, $where . ' carries the phone number');
        $this->assertStringNotContainsString(self::META_WAMID, $text, $where . ' carries Meta\'s id');
    }

    /**
     * @dataProvider jobs
     */
    public function test_a_throw_after_metas_answer_releases_the_job_past_the_in_flight_window_and_throws_nothing(string $kind)
    {
        list($account, $thread, $attachmentId) = $this->scene($kind);
        $lines  = $this->recordLogs();
        $queued = new FakeQueuedJob($this->makeJob($kind, $account, $thread, $attachmentId, true));

        $thrown = $this->attempt($queued);

        $this->assertNull($thrown, 'the job threw: ' . ($thrown ? get_class($thrown) . ': ' . $thrown->getMessage() : ''));
        $this->assertSame(1, $this->state->sends);
        $this->assertFalse($this->state->armed, 'sent() never reached its write, so nothing was tested');
        $this->assertTrue($queued->isReleased(), 'the job was not put back on the queue: the agent would never be told');
        $this->assertSame(OutboundRecord::IN_FLIGHT_SECONDS + 5, $queued->releasedWith);
        $this->assertFalse($queued->hasFailed());
        $this->assertSame(0, $this->state->receipts, 'the read receipt went out though the send was never recorded');
        $this->assertSame(WhatsAppMessage::STATUS_SENDING, $this->row($thread, $attachmentId)->status);
        $this->assertSame(0, $this->unconfirmedNotes($thread), 'the agent was told before the retry');

        $errors = implode("\n", array_filter($lines->getArrayCopy(), function ($line) {
            return strpos($line, 'error ') === 0;
        }));
        $this->assertStringContainsString((string) $thread->id, $errors, 'no error line names the thread');
        $this->assertCarriesNoNumber('the log', implode("\n", $lines->getArrayCopy()));
    }

    /**
     * @dataProvider jobs
     */
    public function test_the_retry_after_the_released_delay_tells_the_agent_once_and_sends_nothing(string $kind)
    {
        list($account, $thread, $attachmentId) = $this->scene($kind);
        $queued = new FakeQueuedJob($this->makeJob($kind, $account, $thread, $attachmentId, true));
        $this->attempt($queued);

        $this->reserveAgain($queued, $this->makeJob($kind, $account, $thread, $attachmentId, false), $thread);
        $thrown = $this->attempt($queued);

        $this->assertNull($thrown);
        $this->assertSame(1, $this->state->sends, 'the retry sent the message again');
        $this->assertSame(1, $this->unconfirmedNotes($thread), 'the agent was not told exactly once');
        $this->assertFalse($queued->isReleased(), 'the retry put itself back on the queue again');
        $this->assertFalse($queued->hasFailed());
    }

    /**
     * The last attempt has no retry after it. The worker reserves the
     * released job once more, finds it past its tries and calls failed()
     * without running it, and failed() is what tells the agent.
     *
     * @dataProvider jobs
     */
    public function test_on_the_last_attempt_the_agent_still_gets_exactly_one_note(string $kind)
    {
        list($account, $thread, $attachmentId) = $this->scene($kind);
        $queued = new FakeQueuedJob($this->makeJob($kind, $account, $thread, $attachmentId, true), 3);

        $this->assertNull($this->attempt($queued));
        $this->assertTrue($queued->isReleased());
        $this->assertSame(0, $this->unconfirmedNotes($thread));

        $this->reserveAgain($queued, $this->makeJob($kind, $account, $thread, $attachmentId, false), $thread);
        $thrown = $this->attempt($queued);

        $this->assertInstanceOf(\Illuminate\Queue\MaxAttemptsExceededException::class, $thrown, 'the worker ran the job a fourth time');
        $this->assertTrue($queued->hasFailed(), 'failed() never ran');
        $this->assertSame(1, $this->state->sends);
        $this->assertSame(1, $this->unconfirmedNotes($thread), 'the agent was not told exactly once');
    }

    /**
     * The database that failed in sent() can fail again when the job is put
     * back. DatabaseJob::release() deletes the job and inserts it again, and
     * the insert's error carries the serialized payload, the phone included.
     * The job throws something else, with no previous exception, so the
     * worker's log line never prints that payload.
     *
     * @dataProvider jobs
     */
    public function test_a_release_that_fails_is_thrown_on_without_the_number(string $kind)
    {
        list($account, $thread, $attachmentId) = $this->scene($kind);
        $queued = new FailingReleaseQueuedJob($this->makeJob($kind, $account, $thread, $attachmentId, true));

        $thrown = null;
        try {
            $queued->fire();
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertTrue($queued->releaseTried, 'the job never tried to put itself back, so nothing was tested');
        $this->assertInstanceOf(\RuntimeException::class, $thrown);
        $this->assertNotInstanceOf(QueryException::class, $thrown);
        $this->assertNull($thrown->getPrevious(), 'the previous exception carries the payload to the log');
        $this->assertCarriesNoNumber('the exception', $thrown->getMessage());
        $this->assertSame(1, $this->state->sends);
    }

    /** The control: with nothing thrown, the same harness sees the read receipt and no release. */
    public function test_without_a_throw_the_send_is_recorded_and_the_read_receipt_goes_out()
    {
        list($account, $thread) = $this->scene('text');
        $queued = new FakeQueuedJob($this->makeJob('text', $account, $thread, null, false));

        $this->assertNull($this->attempt($queued));

        $this->assertFalse($queued->isReleased());
        $this->assertSame(1, $this->state->receipts);
        $this->assertSame(WhatsAppMessage::STATUS_SENT, $this->row($thread, null)->status);
        $this->assertSame(0, $this->unconfirmedNotes($thread));
    }
}

/**
 * The database queue's job, for the parts the worker reads: the attempts,
 * the tries from the payload, release, delete and failed. fire() and
 * failed() hand the command over directly, where the real one unserializes
 * it from the payload, because the command here is a mock.
 */
class FakeQueuedJob extends \Illuminate\Queue\Jobs\Job implements \Illuminate\Contracts\Queue\Job
{
    /** @var int|null */
    public $releasedWith;

    private $command;

    private $attempts;

    public function __construct($command, int $attempts = 1)
    {
        $this->command    = $command;
        $this->attempts   = $attempts;
        $this->container  = app();
        $this->queue      = 'default';
        $this->connectionName = 'database';
        $command->setJob($this);
    }

    public function reserveAgain($command): void
    {
        $this->attempts++;
        $this->released     = false;
        $this->deleted      = false;
        $this->releasedWith = null;
        $this->command      = $command;
        $command->setJob($this);
    }

    public function fire()
    {
        $this->command->handle();
        if (!$this->isDeletedOrReleased()) {
            $this->delete();
        }
    }

    public function release($delay = 0)
    {
        parent::release($delay);
        $this->releasedWith = $delay;
    }

    public function failed($e)
    {
        $this->markAsFailed();
        $this->command->failed($e);
    }

    public function attempts()
    {
        return $this->attempts;
    }

    public function getJobId()
    {
        return 'sent-throws-77';
    }

    public function getRawBody()
    {
        return json_encode([
            'displayName' => get_parent_class($this->command) ?: get_class($this->command),
            'job'         => 'Illuminate\Queue\CallQueuedHandler@call',
            'maxTries'    => $this->command->tries,
            'timeout'     => null,
            'timeoutAt'   => null,
            'data'        => [],
        ]);
    }
}

/**
 * A database queue job whose release() fails the way DatabaseJob's insert
 * does when the database is down: the bindings hold the serialized payload.
 */
class FailingReleaseQueuedJob extends FakeQueuedJob
{
    /** @var bool */
    public $releaseTried = false;

    public function release($delay = 0)
    {
        $this->releaseTried = true;

        $pdo = new \PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
        $pdo->errorInfo = ['HY000', 2006, 'MySQL server has gone away'];

        throw new QueryException(
            'insert into jobs (queue, attempts, reserved_at, available_at, created_at, payload) values (?, ?, ?, ?, ?, ?)',
            ['default', 1, null, 0, 0, '{"data":{"command":"O:8:\\"toPhone\\";s:12:\\"' . SentThrowsTest::PHONE . '\\";"}}'],
            $pdo
        );
    }
}
