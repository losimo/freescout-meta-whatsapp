<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Conversation;
use App\Customer;
use App\Thread;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppMedia;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppMessage;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppTemplate;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Services\WhatsAppApiClient;
use Modules\MetaWhatsApp\Support\OutboundRecord;

/**
 * Issue #98: a reply is sent once, whatever run reaches begin() second.
 *
 * The row's wamid used to be the only reservation, and learning Meta's id
 * freed it: a second run that reached begin() after the first had been
 * accepted inserted a second row and sent the message again. send_key holds
 * the reservation for the life of the row, and the duplicate key it raises
 * is the quiet answer "another run owns this send", with the phone nowhere
 * in the logs or in what the job throws.
 */
class SendKeyTest extends TestCase
{
    use DatabaseTransactions;

    const PHONE = '+34611222333';

    /** What Meta's id looks like: it carries the phone number (T02). */
    const META_WAMID = 'wamid.HBgLMzQ2MTEyMjIzMzMVAgARGBI5QTdBRkY0';

    const ACCEPTED = ['ok' => true, 'wamid' => self::META_WAMID, 'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false, 'ambiguous' => false];

    const MIGRATION = '2026_12_06_000001_add_send_key_to_meta_whatsapp_messages_table';

    private function reply(WhatsAppAccount $account): Thread
    {
        $customer = new Customer();
        $customer->first_name = 'Send key';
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

        // The customer wrote first, so the window is open. This row is
        // inbound and has no send_key.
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

    private function outboundRows(Thread $thread)
    {
        return WhatsAppMessage::where('thread_id', $thread->id)->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)->get();
    }

    /** The other run: it wrote its row and Meta accepted it, so the wamid is Meta's now. */
    private function otherRunSent(WhatsAppAccount $account, Thread $thread, ?int $attachmentId = null): void
    {
        $row = OutboundRecord::begin($account->id, $thread, self::PHONE, WhatsAppMessage::CATEGORY_SERVICE, $attachmentId);
        OutboundRecord::sent($row, self::META_WAMID . ($attachmentId ? 'A' : ''));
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

    /** The message of the exception and of every exception it wraps. */
    private function chain(?\Throwable $e): string
    {
        $text = '';
        for (; $e; $e = $e->getPrevious()) {
            $text .= get_class($e) . ': ' . $e->getMessage() . "\n";
        }

        return $text;
    }

    private function assertCarriesNoNumber(string $where, string $text): void
    {
        $this->assertStringNotContainsString(self::PHONE, $text, $where . ' carries the phone number');
        $this->assertStringNotContainsString('611222333', $text, $where . ' carries the phone number');
        $this->assertStringNotContainsString(self::META_WAMID, $text, $where . ' carries Meta\'s id');
    }

    public function test_a_second_begin_after_the_first_was_accepted_returns_null_and_writes_nothing()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);

        $this->otherRunSent($account, $thread);

        $this->assertNull(OutboundRecord::begin($account->id, $thread, self::PHONE, WhatsAppMessage::CATEGORY_SERVICE));
        $this->assertCount(1, $this->outboundRows($thread));
    }

    public function test_a_second_begin_for_a_file_after_the_first_was_accepted_returns_null()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);

        $this->otherRunSent($account, $thread, 777);

        $this->assertNull(OutboundRecord::begin($account->id, $thread, self::PHONE, WhatsAppMessage::CATEGORY_SERVICE, 777));
        $this->assertCount(1, $this->outboundRows($thread));
    }

    /**
     * The race itself, through the text job: the other run writes its row
     * and is accepted after this one checked for a row and before it wrote
     * its own. Building the client is the step in between.
     */
    public function test_the_text_job_that_loses_the_race_sends_nothing_throws_nothing_and_logs_no_number()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);
        $lines   = $this->recordLogs();

        $sends  = 0;
        $client = \Mockery::mock(WhatsAppApiClient::class);
        $client->shouldReceive('sendText')->andReturnUsing(function () use (&$sends) {
            $sends++;

            return self::ACCEPTED;
        });
        $client->shouldReceive('markAsRead')->andReturn(['ok' => true, 'http_status' => 200]);

        $job = \Mockery::mock(SendWhatsAppMessage::class, [$account->id, $thread->id, self::PHONE])->makePartial();
        $job->shouldAllowMockingProtectedMethods();
        $job->shouldReceive('apiClient')->andReturnUsing(function () use ($account, $thread, $client) {
            $this->otherRunSent($account, $thread);

            return $client;
        });

        $thrown = null;
        try {
            $job->handle();
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertNull($thrown, 'the job threw: ' . $this->chain($thrown));
        $this->assertSame(0, $sends, 'the losing run sent the reply again');
        $this->assertCount(1, $this->outboundRows($thread));
        $this->assertSame(self::META_WAMID, $this->outboundRows($thread)[0]->wamid, 'the other run never ran: the race did not happen');
        $this->assertCarriesNoNumber('the log', implode("\n", $lines->getArrayCopy()));
    }

    /** The same race through the file job, where the upload is the step in between. */
    public function test_the_media_job_that_loses_the_race_sends_nothing_throws_nothing_and_logs_no_number()
    {
        $account    = $this->createTestAccount();
        $thread     = $this->reply($account);
        $attachment = \App\Attachment::create('photo.jpg', 'image/jpeg', \App\Attachment::typeNameToInt('image'), 'fake-bytes', '', false, $thread->id);
        $lines      = $this->recordLogs();

        $sends  = 0;
        $client = \Mockery::mock(WhatsAppApiClient::class);
        $client->shouldReceive('uploadMedia')->andReturnUsing(function () use ($account, $thread, $attachment) {
            $this->otherRunSent($account, $thread, (int) $attachment->id);

            return ['ok' => true, 'media_id' => 'meta-media-1', 'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false];
        });
        $client->shouldReceive('sendMedia')->andReturnUsing(function () use (&$sends) {
            $sends++;

            return self::ACCEPTED;
        });
        $client->shouldReceive('markAsRead')->andReturn(['ok' => true, 'http_status' => 200]);

        $job = \Mockery::mock(SendWhatsAppMedia::class, [$account->id, $thread->id, self::PHONE, $attachment->id, 'hola'])->makePartial();
        $job->shouldAllowMockingProtectedMethods();
        $job->shouldReceive('apiClient')->andReturn($client);

        $thrown = null;
        try {
            $job->handle();
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertNull($thrown, 'the job threw: ' . $this->chain($thrown));
        $this->assertSame(0, $sends, 'the losing run sent the file again');
        $rows = WhatsAppMessage::where('attachment_id', $attachment->id)->get();
        $this->assertCount(1, $rows);
        $this->assertSame(self::META_WAMID . 'A', $rows[0]->wamid, 'the other run never ran: the race did not happen');
        $this->assertCarriesNoNumber('the log', implode("\n", $lines->getArrayCopy()));
    }

    /** The same race through the template job, where building the client is the step in between. */
    public function test_the_template_job_that_loses_the_race_sends_nothing_throws_nothing_and_logs_no_number()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);
        $lines   = $this->recordLogs();

        $sends  = 0;
        $client = \Mockery::mock(WhatsAppApiClient::class);
        $client->shouldReceive('sendTemplate')->andReturnUsing(function () use (&$sends) {
            $sends++;

            return self::ACCEPTED;
        });
        $client->shouldReceive('markAsRead')->andReturn(['ok' => true, 'http_status' => 200]);

        $job = \Mockery::mock(SendWhatsAppTemplate::class, [$account->id, $thread->id, self::PHONE, 'hello_world', 'en_US', []])->makePartial();
        $job->shouldAllowMockingProtectedMethods();
        $job->shouldReceive('makeClient')->andReturnUsing(function () use ($account, $thread, $client) {
            $this->otherRunSent($account, $thread);

            return $client;
        });

        $thrown = null;
        try {
            $job->handle();
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertNull($thrown, 'the job threw: ' . $this->chain($thrown));
        $this->assertSame(0, $sends, 'the losing run sent the template again');
        $this->assertCount(1, $this->outboundRows($thread));
        $this->assertSame(self::META_WAMID, $this->outboundRows($thread)[0]->wamid, 'the other run never ran: the race did not happen');
        $this->assertCarriesNoNumber('the log', implode("\n", $lines->getArrayCopy()));
    }

    private function linesAt(\ArrayObject $lines, string $level): string
    {
        return implode("\n", array_filter($lines->getArrayCopy(), function ($line) use ($level) {
            return strpos($line, $level . ' ') === 0;
        }));
    }

    /** A duplicate key is another run of this send: a debug line, no error, no note. */
    public function test_a_duplicate_key_is_quiet_and_writes_no_note()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);
        $this->otherRunSent($account, $thread);
        $lines   = $this->recordLogs();

        $this->assertNull(OutboundRecord::begin($account->id, $thread, self::PHONE, WhatsAppMessage::CATEGORY_SERVICE));

        $this->assertSame('', $this->linesAt($lines, 'error'), 'a run of the same send was logged as an error');
        $this->assertStringContainsString('Another run already owns this send', $this->linesAt($lines, 'debug'));
        $this->assertSame(0, Thread::where('conversation_id', $thread->conversation_id)->where('type', Thread::TYPE_NOTE)->count(), 'the agent got a note about a send that went out');
    }

    /**
     * Any other failure of the insert still fails the run, so the worker
     * retries it, but what it throws says what kind of failure it was and
     * not what was being written: Laravel's message spells out every bound
     * value, the phone among them, and the core's handler writes it whole to
     * laravel.log.
     */
    public function test_another_insert_error_is_rethrown_without_the_number()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);
        $lines   = $this->recordLogs();

        WhatsAppMessage::creating(function (WhatsAppMessage $row) {
            $pdo = new \PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded');
            $pdo->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded'];

            throw new QueryException('insert into meta_whatsapp_messages (wamid, contact_phone) values (?, ?)', [$row->wamid, $row->contact_phone], $pdo);
        });

        $thrown = null;
        try {
            OutboundRecord::begin($account->id, $thread, self::PHONE, WhatsAppMessage::CATEGORY_SERVICE);
        } catch (\Throwable $e) {
            $thrown = $e;
        } finally {
            WhatsAppMessage::flushEventListeners();
        }

        $this->assertNotNull($thrown, 'a failure that is not a duplicate key was swallowed');
        $this->assertInstanceOf(\RuntimeException::class, $thrown);
        $this->assertNotInstanceOf(\PDOException::class, $thrown, 'the database exception itself went out, bindings and all');
        $this->assertCarriesNoNumber('what begin() threw', $this->chain($thrown));
        $this->assertCarriesNoNumber('the log', implode("\n", $lines->getArrayCopy()));
    }

    /**
     * Two hook runs of one reply that see different files (undo, then send
     * again). The first saw no file and queued the text on its own; its job
     * wrote the text's row. The second sees a file: the text has its row,
     * so the file goes without it as caption, or the customer gets the
     * words twice, as a message and as a caption.
     */
    public function test_a_later_hook_run_that_sees_a_file_does_not_send_the_text_again_as_its_caption()
    {
        \Illuminate\Support\Facades\Queue::fake();
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);
        $conversation = Conversation::find($thread->conversation_id);

        $provider = new \Modules\MetaWhatsApp\Providers\MetaWhatsAppServiceProvider($this->app);
        $hook     = new \ReflectionMethod($provider, 'handleOutboundReplies');
        $hook->setAccessible(true);

        $hook->invoke($provider, $conversation, [$thread]);
        \Illuminate\Support\Facades\Queue::assertPushed(SendWhatsAppMessage::class, 1);
        $this->otherRunSent($account, $thread);

        \App\Attachment::create('photo.jpg', 'image/jpeg', \App\Attachment::typeNameToInt('image'), 'fake-bytes', '', false, $thread->id);
        $hook->invoke($provider, $conversation, [Thread::find($thread->id)]);

        \Illuminate\Support\Facades\Queue::assertPushed(SendWhatsAppMessage::class, 1);
        \Illuminate\Support\Facades\Queue::assertPushed(SendWhatsAppMedia::class, 1);
        \Illuminate\Support\Facades\Queue::assertPushed(SendWhatsAppMedia::class, function ($job) {
            $caption = (new \ReflectionClass($job))->getProperty('caption');
            $caption->setAccessible(true);

            return $caption->getValue($job) === null;
        });
    }

    /**
     * OutboundFailure::record() has the same race on its synthetic wamid:
     * two runs of one reply both fail before begin() (the channel switched
     * off, say), both find no row, and the second insert hits the unique
     * key. The other run recorded it and writes the note; this one stops
     * quietly, and the database's message, phone and all, goes nowhere.
     */
    public function test_a_failure_recorded_by_another_run_meanwhile_is_quiet_and_writes_no_second_note()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);
        $lines   = $this->recordLogs();

        $state = new \stdClass();
        $state->raced = false;
        WhatsAppMessage::creating(function (WhatsAppMessage $row) use ($state, $account, $thread) {
            if ($state->raced) {
                return;
            }
            $state->raced = true;
            // The other run's insert lands between this run's lookup and its insert.
            DB::table('meta_whatsapp_messages')->insert([
                'wamid'           => $row->wamid,
                'account_id'      => $account->id,
                'conversation_id' => $thread->conversation_id,
                'thread_id'       => $thread->id,
                'contact_phone'   => SendKeyTest::PHONE,
                'direction'       => WhatsAppMessage::DIRECTION_OUTBOUND,
                'status'          => WhatsAppMessage::STATUS_FAILED,
                'error_code'      => 'account_inactive',
                'created_at'      => now(),
                'updated_at'      => now(),
            ]);
        });

        $thrown = null;
        try {
            \Modules\MetaWhatsApp\Support\OutboundFailure::record($account->id, $thread, 'account_inactive', self::PHONE);
        } catch (\Throwable $e) {
            $thrown = $e;
        } finally {
            WhatsAppMessage::flushEventListeners();
        }

        $this->assertTrue($state->raced, 'the insert never ran, so nothing was tested');
        $this->assertNull($thrown, 'the run that lost the race threw: ' . $this->chain($thrown));
        // The other run's row went with the savepoint here, being written on
        // this connection; in production it is another connection's and
        // stays. What matters is that this run saw the duplicate key.
        $this->assertStringContainsString('Another run already recorded this failed send', $this->linesAt($lines, 'debug'));
        $this->assertSame('', $this->linesAt($lines, 'error'));
        $this->assertSame(0, Thread::where('conversation_id', $thread->conversation_id)->where('type', Thread::TYPE_NOTE)->count(), 'the run that lost the race wrote a note of its own');
        $this->assertCarriesNoNumber('the log', implode("\n", $lines->getArrayCopy()));
    }

    /** Any other failure of that insert is thrown on without the number. */
    public function test_another_failure_record_insert_error_is_rethrown_without_the_number()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);
        $lines   = $this->recordLogs();

        WhatsAppMessage::creating(function (WhatsAppMessage $row) {
            $pdo = new \PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded');
            $pdo->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded'];

            throw new QueryException('insert into meta_whatsapp_messages (wamid, contact_phone) values (?, ?)', [$row->wamid, $row->contact_phone], $pdo);
        });

        $thrown = null;
        try {
            \Modules\MetaWhatsApp\Support\OutboundFailure::record($account->id, $thread, 'account_inactive', self::PHONE);
        } catch (\Throwable $e) {
            $thrown = $e;
        } finally {
            WhatsAppMessage::flushEventListeners();
        }

        $this->assertNotNull($thrown, 'a failure that is not a duplicate key was swallowed');
        $this->assertInstanceOf(\RuntimeException::class, $thrown);
        $this->assertNotInstanceOf(\PDOException::class, $thrown, 'the database exception itself went out, bindings and all');
        $this->assertCarriesNoNumber('what record() threw', $this->chain($thrown));
        $this->assertCarriesNoNumber('the log', implode("\n", $lines->getArrayCopy()));
    }

    /**
     * The row written before the send is settled in place by save(). A
     * failure of that update is thrown on like the insert's: the database's
     * message spells out the bound values, the phone among them.
     */
    public function test_a_pending_row_update_error_is_rethrown_without_the_number()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);
        $this->assertNotNull(OutboundRecord::begin($account->id, $thread, self::PHONE, WhatsAppMessage::CATEGORY_SERVICE));
        $lines   = $this->recordLogs();

        WhatsAppMessage::updating(function (WhatsAppMessage $row) {
            $pdo = new \PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded');
            $pdo->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded'];

            throw new QueryException('update meta_whatsapp_messages set contact_phone = ?, wamid = ? where id = ?', [$row->contact_phone, $row->wamid, $row->id], $pdo);
        });

        $thrown = null;
        try {
            \Modules\MetaWhatsApp\Support\OutboundFailure::record($account->id, $thread, 'account_inactive', self::PHONE);
        } catch (\Throwable $e) {
            $thrown = $e;
        } finally {
            WhatsAppMessage::flushEventListeners();
        }

        $this->assertNotNull($thrown, 'the failed update was swallowed');
        $this->assertInstanceOf(\RuntimeException::class, $thrown);
        $this->assertNotInstanceOf(QueryException::class, $thrown, 'the database exception itself went out, bindings and all');
        $this->assertNull($thrown->getPrevious(), 'the database exception went out as the previous one');
        $this->assertStringContainsString('QueryException', $thrown->getMessage());
        $this->assertCarriesNoNumber('what record() threw', $this->chain($thrown));
        $this->assertCarriesNoNumber('the log', implode("\n", $lines->getArrayCopy()));
    }

    public function test_abandon_lets_the_retry_begin_again()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);

        $row = OutboundRecord::begin($account->id, $thread, self::PHONE, WhatsAppMessage::CATEGORY_SERVICE);
        OutboundRecord::abandon($row);

        $again = OutboundRecord::begin($account->id, $thread, self::PHONE, WhatsAppMessage::CATEGORY_SERVICE);
        $this->assertNotNull($again);
        $this->assertCount(1, $this->outboundRows($thread));
    }

    /** Before Meta answers, too: the second run is refused while the first is in flight. */
    public function test_two_begins_for_the_same_reply_collide()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);

        $this->assertNotNull(OutboundRecord::begin($account->id, $thread, self::PHONE, WhatsAppMessage::CATEGORY_SERVICE));
        $this->assertNull(OutboundRecord::begin($account->id, $thread, self::PHONE, WhatsAppMessage::CATEGORY_SERVICE));
        $this->assertCount(1, $this->outboundRows($thread));
    }

    /**
     * The uniqueness holds only because every send writes a key: a NULL
     * is never equal to another NULL in a unique index.
     */
    public function test_begin_always_writes_the_reservation()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);

        $text = OutboundRecord::begin($account->id, $thread, self::PHONE, WhatsAppMessage::CATEGORY_SERVICE);
        $file = OutboundRecord::begin($account->id, $thread, self::PHONE, WhatsAppMessage::CATEGORY_SERVICE, 42);

        $this->assertSame(OutboundRecord::pendingWamid($thread->id), WhatsAppMessage::find($text->id)->send_key);
        $this->assertSame(OutboundRecord::pendingWamid($thread->id, 42), WhatsAppMessage::find($file->id)->send_key);

        // And it stays once Meta's id replaces the wamid.
        OutboundRecord::sent($text, self::META_WAMID);
        $this->assertSame(OutboundRecord::pendingWamid($thread->id), WhatsAppMessage::find($text->id)->send_key);
    }

    /** Inbound rows, old rows and the failure records have no key, and many of them live side by side. */
    public function test_rows_without_a_key_coexist()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);

        foreach (['a', 'b'] as $suffix) {
            WhatsAppMessage::create([
                'wamid'           => 'wamid.no-key-' . $suffix . uniqid(),
                'account_id'      => $account->id,
                'conversation_id' => $thread->conversation_id,
                'contact_phone'   => self::PHONE,
                'direction'       => WhatsAppMessage::DIRECTION_INBOUND,
                'status'          => WhatsAppMessage::STATUS_RECEIVED,
            ]);
        }

        $this->assertSame(3, WhatsAppMessage::where('conversation_id', $thread->conversation_id)->whereNull('send_key')->count());
    }

    /**
     * The migration adds the column and its unique index, and down() takes
     * both away. DDL commits on MySQL, so this test leaves the transaction
     * the trait opened before it touches the schema, and puts the column
     * back whatever happens.
     */
    public function test_the_migration_adds_and_removes_the_column_and_its_unique_index()
    {
        $file = __DIR__ . '/../Database/Migrations/' . self::MIGRATION . '.php';
        $this->assertFileExists($file);

        DB::connection()->rollBack();

        require_once $file;
        $migration = new \AddSendKeyToMetaWhatsappMessagesTable();

        try {
            $this->assertTrue(Schema::hasColumn('meta_whatsapp_messages', 'send_key'));
            $this->assertTrue($this->sendKeyIsUnique(), 'send_key has no unique index');

            $migration->down();
            $this->assertFalse(Schema::hasColumn('meta_whatsapp_messages', 'send_key'));
            $this->assertFalse($this->sendKeyIsUnique());

            $migration->up();
            $this->assertTrue(Schema::hasColumn('meta_whatsapp_messages', 'send_key'));
            $this->assertTrue($this->sendKeyIsUnique(), 'send_key has no unique index after up()');
        } finally {
            if (!Schema::hasColumn('meta_whatsapp_messages', 'send_key')) {
                $migration->up();
            }
        }
    }

    /**
     * A run that failed between the two changes left the column without
     * its index. Running up() again adds the index.
     */
    public function test_the_migration_adds_the_index_when_the_column_is_already_there()
    {
        $file = __DIR__ . '/../Database/Migrations/' . self::MIGRATION . '.php';
        DB::connection()->rollBack();

        require_once $file;
        $migration = new \AddSendKeyToMetaWhatsappMessagesTable();

        try {
            if ($this->sendKeyIsUnique()) {
                Schema::table('meta_whatsapp_messages', function (\Illuminate\Database\Schema\Blueprint $table) {
                    $table->dropUnique(['send_key']);
                });
            }
            $this->assertTrue(Schema::hasColumn('meta_whatsapp_messages', 'send_key'));
            $this->assertFalse($this->sendKeyIsUnique());

            $migration->up();
            $this->assertTrue($this->sendKeyIsUnique(), 'up() left the column without its unique index');
        } finally {
            $migration->up();
        }
    }

    private function sendKeyIsUnique(): bool
    {
        $table = DB::connection()->getTablePrefix() . 'meta_whatsapp_messages';

        if (DB::connection()->getDriverName() === 'pgsql') {
            return count(DB::select(
                "SELECT 1 FROM pg_indexes WHERE tablename = ? AND indexdef LIKE 'CREATE UNIQUE INDEX%' AND indexdef LIKE '%(send_key)%'",
                [$table]
            )) > 0;
        }

        return count(DB::select("SHOW INDEX FROM `$table` WHERE Column_name = 'send_key' AND Non_unique = 0")) > 0;
    }
}
