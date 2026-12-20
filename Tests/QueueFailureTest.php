<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Attachment;
use App\Conversation;
use App\Customer;
use App\Thread;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Modules\MetaWhatsApp\Jobs\ProcessInboundWebhook;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppMedia;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppMessage;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Providers\MetaWhatsAppServiceProvider;

/**
 * A job that cannot be queued says so without the customer's number.
 *
 * The default queue is the database one, and a failed insert into `jobs` is
 * a QueryException whose message is the statement with its bindings spliced
 * in: the serialized job, toPhone and all, or for the webhook the whole Meta
 * payload. FreeScout's exception handler writes that message to
 * laravel-*.log. Each place that queues a job throws on instead a
 * RuntimeException that names what could not be queued and carries the
 * exception's class and code only, with no previous exception (whose
 * message the handler would print too).
 *
 * The template sends are covered in TemplateLockTest: they do not throw, the
 * agent is refused.
 */
class QueueFailureTest extends TestCase
{
    use DatabaseTransactions;

    const PHONE = '+34611222333';

    const WAMID = 'wamid.HBgLMzQ2MTEyMjIzMzMVAgARGBI5QTdBRkY0';

    const TEXT = 'my private question';

    /**
     * A queue whose push of $class fails the way the database queue does
     * when its insert fails: a QueryException whose bindings are the job's
     * payload. $payload is what the bindings carry.
     */
    private function failingQueue(string $class, string $payload): void
    {
        $fake = new class(app()) extends QueueFake {
            public $class;
            public $payload;

            public function push($job, $data = '', $queue = null)
            {
                if ($job instanceof $this->class) {
                    $pdo = new \PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
                    $pdo->errorInfo = ['HY000', 2006, 'MySQL server has gone away'];

                    throw new QueryException('insert into `jobs` (`queue`, `payload`) values (?, ?)', ['default', $this->payload], $pdo);
                }

                return parent::push($job, $data, $queue);
            }
        };
        $fake->class   = $class;
        $fake->payload = $payload;
        Queue::swap($fake);
    }

    /**
     * Every log call, flattened to one string each, and the exceptions passed
     * in a log call's context (which is how the exception handler reports).
     */
    private function recordLogs(): \ArrayObject
    {
        $record = new \ArrayObject(['lines' => [], 'exceptions' => []]);
        Log::swap(new class($record) {
            private $record;

            public function __construct(\ArrayObject $record)
            {
                $this->record = $record;
            }

            public function __call($method, $arguments)
            {
                $lines   = $this->record['lines'];
                $lines[] = $method . ' ' . json_encode($arguments);
                $this->record['lines'] = $lines;

                $context = $arguments[1] ?? [];
                if (is_array($context) && ($context['exception'] ?? null) instanceof \Throwable) {
                    $exceptions   = $this->record['exceptions'];
                    $exceptions[] = $context['exception'];
                    $this->record['exceptions'] = $exceptions;
                }
            }
        });

        return $record;
    }

    private function assertCarriesNothingPersonal(string $where, string $text): void
    {
        $this->assertStringNotContainsString(self::PHONE, $text, $where . ' carries the phone number');
        $this->assertStringNotContainsString('611222333', $text, $where . ' carries the phone number');
        $this->assertStringNotContainsString(self::WAMID, $text, $where . ' carries Meta\'s id');
        $this->assertStringNotContainsString(self::TEXT, $text, $where . ' carries the customer\'s text');
    }

    private function assertThrownWithoutTheNumber(?\Throwable $thrown, string $what): void
    {
        $this->assertNotNull($thrown, 'a job that could not be queued was reported as queued');
        $this->assertInstanceOf(\RuntimeException::class, $thrown);
        $this->assertNotInstanceOf(QueryException::class, $thrown);
        $this->assertStringStartsWith('[MetaWhatsApp] Could not queue ' . $what . ': ', $thrown->getMessage());
        $this->assertStringContainsString(QueryException::class, $thrown->getMessage(), 'the class of the failure is lost');
        $this->assertNull($thrown->getPrevious(), 'the previous exception would carry the bindings into the log');
        $this->assertCarriesNothingPersonal('the exception', $thrown->getMessage());
        // The handler's log line prints the trace too.
        $this->assertCarriesNothingPersonal('the trace', $thrown->getTraceAsString());
    }

    private function assertLogsCarryNothingPersonal(\ArrayObject $record): void
    {
        $this->assertCarriesNothingPersonal('the log', implode("\n", $record['lines']));
        foreach ($record['exceptions'] as $exception) {
            for ($e = $exception; $e; $e = $e->getPrevious()) {
                $this->assertCarriesNothingPersonal('a reported exception', $e->getMessage());
            }
        }
    }

    // ------------------------------------------------------------------
    // The webhook
    // ------------------------------------------------------------------

    /**
     * Through the route, with FreeScout's exception handler: Meta gets a
     * 5xx (so it retries, as before) and what the handler writes to the log
     * holds neither the number nor the message.
     */
    public function test_a_webhook_that_cannot_be_queued_is_reported_without_the_payload()
    {
        $account = $this->createTestAccount();
        $payload = $this->inboundPayload($account, self::WAMID, ltrim(self::PHONE, '+'), self::TEXT);
        $body    = json_encode($payload);
        $this->failingQueue(ProcessInboundWebhook::class, $body);
        $record = $this->recordLogs();

        $response = $this->call('POST', $this->url('/meta-whatsapp/webhook'), [], [], [], $this->signedHeaders($body), $body);

        $response->assertStatus(500);
        $this->assertCount(1, $record['exceptions'], 'the handler did not report the failure');
        $this->assertThrownWithoutTheNumber($record['exceptions'][0], 'an incoming webhook');
        $this->assertLogsCarryNothingPersonal($record);
        $this->assertStringNotContainsString(self::TEXT, $response->getContent());
    }

    // ------------------------------------------------------------------
    // The reply hook
    // ------------------------------------------------------------------

    private function reply(WhatsAppAccount $account, string $body = '<p>a reply</p>'): Thread
    {
        $customer = new Customer();
        $customer->first_name = 'Queue failure';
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
        $thread->body               = $body;
        $thread->source_via         = Thread::PERSON_USER;
        $thread->source_type        = Thread::SOURCE_TYPE_WEB;
        $thread->customer_id        = $customer->id;
        $thread->created_by_user_id = 1;
        $thread->save();

        return $thread;
    }

    private function file(Thread $thread, string $mime, string $type): Attachment
    {
        $attachment = Attachment::create('file.bin', $mime, Attachment::typeNameToInt($type), 'fake-bytes', '', false, $thread->id);
        $thread->has_attachments = true;
        $thread->save();

        return $attachment;
    }

    private function runHook(Thread $thread): ?\Throwable
    {
        $provider = new MetaWhatsAppServiceProvider($this->app);
        $hook     = new \ReflectionMethod($provider, 'handleOutboundReplies');
        $hook->setAccessible(true);

        try {
            $hook->invoke($provider, Conversation::find($thread->conversation_id), [Thread::find($thread->id)]);
        } catch (\Throwable $e) {
            return $e;
        }

        return null;
    }

    private function jobPayload(): string
    {
        return '{"displayName":"x","data":{"command":"O:8:\"toPhone\";s:12:\"' . self::PHONE . '\""}}';
    }

    public function test_a_text_reply_that_cannot_be_queued_is_thrown_without_the_number()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);
        $this->failingQueue(SendWhatsAppMessage::class, $this->jobPayload());
        $record = $this->recordLogs();

        $thrown = $this->runHook($thread);

        $this->assertThrownWithoutTheNumber($thrown, 'a reply');
        $this->assertLogsCarryNothingPersonal($record);
    }

    /** Audio takes no caption, so the text is queued on its own first. */
    public function test_the_text_of_a_reply_with_a_file_that_cannot_be_queued_is_thrown_without_the_number()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);
        $this->file($thread, 'audio/ogg', 'audio');
        $this->failingQueue(SendWhatsAppMessage::class, $this->jobPayload());
        $record = $this->recordLogs();

        $thrown = $this->runHook($thread);

        $this->assertThrownWithoutTheNumber($thrown, 'the text of a reply');
        $this->assertLogsCarryNothingPersonal($record);
    }

    public function test_a_file_that_cannot_be_queued_is_thrown_without_the_number()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);
        $this->file($thread, 'image/jpeg', 'image');
        $this->failingQueue(SendWhatsAppMedia::class, $this->jobPayload());
        $record = $this->recordLogs();

        $thrown = $this->runHook($thread);

        $this->assertThrownWithoutTheNumber($thrown, 'a file of a reply');
        $this->assertLogsCarryNothingPersonal($record);
    }

    // ------------------------------------------------------------------
    // The media job, queueing the text on its own
    // ------------------------------------------------------------------

    public function test_the_text_a_file_job_queues_on_its_own_is_thrown_without_the_number()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);
        $file    = $this->file($thread, 'image/jpeg', 'image');
        WhatsAppMessage::create([
            'wamid'           => 'wamid.inbound-' . uniqid(),
            'account_id'      => $account->id,
            'conversation_id' => $thread->conversation_id,
            'contact_phone'   => self::PHONE,
            'direction'       => WhatsAppMessage::DIRECTION_INBOUND,
            'status'          => WhatsAppMessage::STATUS_RECEIVED,
        ]);
        // Over the limit for an image: the file is refused and the caption
        // is queued as a text of its own.
        $file->size = 6 * 1024 * 1024;
        $file->save();
        $this->failingQueue(SendWhatsAppMessage::class, $this->jobPayload());
        $record = $this->recordLogs();

        $thrown = null;
        try {
            (new SendWhatsAppMedia($account->id, $thread->id, self::PHONE, $file->id, 'a caption'))->handle();
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertThrownWithoutTheNumber($thrown, 'the text of a reply');
        $this->assertLogsCarryNothingPersonal($record);
    }
}
