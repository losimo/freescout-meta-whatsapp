<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Conversation;
use App\Customer;
use App\Thread;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Log;
use Modules\MetaWhatsApp\Jobs\ProcessInboundWebhook;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppMedia;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppMessage;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppTemplate;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Support\DatabaseErrors;

/**
 * No database error leaves the module with the values of its statement.
 *
 * A QueryException's message is the statement with every binding spliced
 * in, and the module reads and writes by phone number, WhatsApp ID and
 * Meta message ID, and stores the customer's text. FreeScout's exception
 * handler writes that message to laravel-*.log, and the queue keeps it in
 * failed_jobs. So whatever leaves one of the module's doors (a job's
 * handle() or failed(), a route, a hook registered by the provider) is a
 * RuntimeException with the error's class and codes and none of its values,
 * and with no previous exception, whose message the handler prints too.
 *
 * Each failure here is a real query of the module's, made to fail after it
 * ran, with the bindings it had plus a Meta message ID and a text: what the
 * worst statement of the module carries.
 */
class DatabaseErrorBoundaryTest extends TestCase
{
    use DatabaseTransactions;

    const PHONE = '+34611222333';

    const WAMID = 'wamid.HBgLMzQ2MTEyMjIzMzMVAgARGBI5QTdBRkY0';

    const TEXT = 'my private question';

    /** A lock wait timeout: not a duplicate, so nothing inside may swallow it. */
    const LOCK_WAIT = ['HY000', 1205, 'Lock wait timeout exceeded; try restarting transaction'];

    /** @var string|false */
    private $argumentsSettingBefore;

    /**
     * The first query that $matches says yes to fails once it has run, as a
     * QueryException with that query's statement and bindings, the three
     * personal values added. The PDOException is shaped as PDO shapes it:
     * the SQLSTATE as its code and the driver's code in errorInfo. $first,
     * when given, runs just before the throw: what the other run, or the
     * database, has done by the time the failure arrives.
     */
    private function failFirstQuery(callable $matches, array $errorInfo = self::LOCK_WAIT, string $driverMessage = null, callable $first = null): \ArrayObject
    {
        $state = new \ArrayObject(['fired' => false]);

        \Event::listen(QueryExecuted::class, function (QueryExecuted $query) use ($matches, $errorInfo, $driverMessage, $first, $state) {
            if ($state['fired'] || !$matches($query)) {
                return;
            }
            $state['fired'] = true;

            if ($first) {
                $first();
            }

            throw new QueryException(
                $query->sql,
                array_merge($query->bindings, [self::PHONE, self::WAMID, self::TEXT]),
                $this->pdoException($errorInfo, $driverMessage)
            );
        });

        return $state;
    }

    private function pdoException(array $errorInfo, string $driverMessage = null): \PDOException
    {
        $pdo = new \PDOException(
            'SQLSTATE[' . $errorInfo[0] . ']: General error: ' . $errorInfo[1] . ' ' . ($driverMessage ?? $errorInfo[2])
        );
        $pdo->errorInfo = $errorInfo;
        $code = new \ReflectionProperty(\Exception::class, 'code');
        $code->setAccessible(true);
        $code->setValue($pdo, $errorInfo[0]);

        return $pdo;
    }

    /** A query with one binding that contains $needle. */
    private function boundTo(string $needle): callable
    {
        return function (QueryExecuted $query) use ($needle) {
            foreach ($query->bindings as $binding) {
                if (is_string($binding) && strpos($binding, $needle) !== false) {
                    return true;
                }
            }

            return false;
        };
    }

    /** Every log call as one string each, and the exceptions passed in a log call's context (how the handler reports). */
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
        $this->assertStringNotContainsString(self::WAMID, $text, $where . ' carries Meta\'s message ID');
        $this->assertStringNotContainsString(self::TEXT, $text, $where . ' carries the customer\'s text');
    }

    /** What left the door: no values, no previous, and still the codes that say what went wrong. */
    private function assertLeftWithoutTheValues(?\Throwable $thrown, string $sqlState = 'HY000', string $driverCode = '1205'): void
    {
        $this->assertNotNull($thrown, 'the failed query was swallowed');
        $this->assertInstanceOf(\RuntimeException::class, $thrown);
        $this->assertNotInstanceOf(QueryException::class, $thrown, 'the database exception itself went out, bindings and all');
        $this->assertNull($thrown->getPrevious(), 'the previous exception would carry the bindings into the log');
        $this->assertStringContainsString(QueryException::class, $thrown->getMessage(), 'the class of the failure is lost');
        $this->assertStringContainsString($sqlState, $thrown->getMessage(), 'the SQLSTATE is lost');
        $this->assertStringContainsString($driverCode, $thrown->getMessage(), 'the driver\'s error code is lost');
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

    private function reply(WhatsAppAccount $account): Thread
    {
        $customer = new Customer();
        $customer->first_name = 'Database error';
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

    /** The job of $kind, for a reply to self::PHONE, or the webhook job for a message from it. */
    private function job(string $kind, WhatsAppAccount $account)
    {
        if ($kind === 'inbound') {
            return new ProcessInboundWebhook(
                $account->id,
                $this->inboundPayload($account, self::WAMID, ltrim(self::PHONE, '+'), self::TEXT)
            );
        }

        $thread = $this->reply($account);
        switch ($kind) {
            case 'message':
                return new SendWhatsAppMessage($account->id, $thread->id, self::PHONE);
            case 'media':
                return new SendWhatsAppMedia($account->id, $thread->id, self::PHONE, 999999);
            case 'template':
                return new SendWhatsAppTemplate($account->id, $thread->id, self::PHONE, 'hello_world', 'en_US', []);
        }

        throw new \LogicException($kind);
    }

    public static function jobs(): array
    {
        return array_merge(self::outboundJobs(), ['inbound' => ['inbound']]);
    }

    public static function outboundJobs(): array
    {
        return [
            'text reply'  => ['message'],
            'media reply' => ['media'],
            'template'    => ['template'],
        ];
    }

    // ------------------------------------------------------------------
    // Jobs
    // ------------------------------------------------------------------

    /**
     * A query by the customer's number or Meta's message ID inside handle()
     * fails with an error that is not a duplicate key: the worker sees a
     * RuntimeException without the values, and retries it as it would any
     * exception.
     *
     * @dataProvider jobs
     */
    public function test_a_failed_query_leaves_handle_without_the_values(string $kind)
    {
        $account = $this->createTestAccount();
        $job     = $this->job($kind, $account);
        $failure = $this->failFirstQuery($this->boundTo($kind === 'inbound' ? self::WAMID : self::PHONE));
        $record  = $this->recordLogs();

        $thrown = null;
        try {
            $job->handle();
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertTrue($failure['fired'], 'no query by the number or the message ID ran, so nothing was tested');
        $this->assertLeftWithoutTheValues($thrown);
        $this->assertLogsCarryNothingPersonal($record);
    }

    /**
     * failed() is a door of its own: the worker calls it once the retries
     * are over, and the outbound ones look the number up again before they
     * write their note. The webhook job's failed() only logs, which the
     * next test covers.
     *
     * @dataProvider outboundJobs
     */
    public function test_a_failed_query_leaves_failed_without_the_values(string $kind)
    {
        $account = $this->createTestAccount();
        $job     = $this->job($kind, $account);
        $failure = $this->failFirstQuery($this->boundTo(self::PHONE));
        $record  = $this->recordLogs();

        $thrown = null;
        try {
            $job->failed(new \RuntimeException('[MetaWhatsApp] the retries are over'));
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertTrue($failure['fired'], 'failed() ran no query by the number, so nothing was tested');
        $this->assertLeftWithoutTheValues($thrown);
        $this->assertLogsCarryNothingPersonal($record);
    }

    /**
     * What failed() is handed is logged without its values, whatever it is:
     * the worker can hand it an exception that did not come through
     * handle().
     *
     * @dataProvider jobs
     */
    public function test_failed_logs_a_database_error_it_is_handed_without_the_values(string $kind)
    {
        $account = $this->createTestAccount();
        $job     = $this->job($kind, $account);
        $record  = $this->recordLogs();

        try {
            $job->failed(new QueryException(
                'select * from meta_whatsapp_messages where contact_phone = ? and wamid = ? and body = ?',
                [self::PHONE, self::WAMID, self::TEXT],
                $this->pdoException(self::LOCK_WAIT)
            ));
        } catch (\Throwable $e) {
            $this->assertCarriesNothingPersonal('what failed() threw', $e->getMessage());
        }

        $this->assertNotEmpty($record['lines'], 'failed() logged nothing');
        $this->assertLogsCarryNothingPersonal($record);
    }

    /**
     * The control: two webhook runs racing on one delivery still end
     * quietly. The other run records the message just after our run's
     * duplicate check, and our run then collides on the customer both are
     * creating: the message is recorded, so the duplicate is a redelivery. The inner catch sees the duplicate-key QueryException as
     * it always did, because the boundary is only at the door.
     */
    public function test_a_duplicate_key_race_inside_the_webhook_job_still_ends_quietly()
    {
        $account = $this->createTestAccount();
        $job     = $this->job('inbound', $account);
        $this->otherRunRecordsAfterOurCheck($account);
        $failure = $this->failFirstQuery(
            $this->insertInto('customers'),
            ['23000', 1062, ''],
            "Duplicate entry '" . self::PHONE . "' for key 'customer_channel_channel_channel_id_unique'"
        );
        $record = $this->recordLogs();

        $job->handle();

        $this->assertTrue($failure['fired'], 'no customer was inserted, so no race was tested');
        $this->assertSame(1, \Modules\MetaWhatsApp\Models\WhatsAppMessage::where('wamid', self::WAMID)->count(), 'the other run recorded nothing, so this was no race');
        $this->assertLogsCarryNothingPersonal($record);
        foreach ($record['lines'] as $line) {
            $this->assertStringStartsNotWith('error ', $line, 'a duplicate delivery was logged as an error');
        }
    }

    /**
     * PostgreSQL reports a duplicate as SQLSTATE 23505, with its own driver
     * code in errorInfo[1]: the same race, and the same quiet end.
     */
    public function test_a_postgres_duplicate_inside_the_webhook_job_ends_quietly_when_the_message_is_recorded()
    {
        $account = $this->createTestAccount();
        $job     = $this->job('inbound', $account);
        $this->otherRunRecordsAfterOurCheck($account);
        $failure = $this->failFirstQuery(
            $this->insertInto('customers'),
            ['23505', 7, 'duplicate key value violates unique constraint']
        );
        $record = $this->recordLogs();

        $job->handle();

        $this->assertTrue($failure['fired'], 'no customer was inserted, so no race was tested');
        $this->assertSame(1, \Modules\MetaWhatsApp\Models\WhatsAppMessage::where('wamid', self::WAMID)->count(), 'the other run recorded nothing, so this was no race');
        $this->assertLogsCarryNothingPersonal($record);
        foreach ($record['lines'] as $line) {
            $this->assertStringStartsNotWith('error ', $line, 'a duplicate delivery was logged as an error');
        }
    }

    /**
     * A duplicate on another key (here the customer) while nobody has
     * recorded the message is not a redelivery: taking it for one would lose
     * the message without a word. It leaves the job, without the values, so
     * the worker retries it.
     */
    public function test_a_duplicate_of_another_key_inside_the_webhook_job_is_thrown_without_the_values()
    {
        $account = $this->createTestAccount();
        $job     = $this->job('inbound', $account);
        $failure = $this->failFirstQuery(
            $this->insertInto('customers'),
            ['23000', 1062, ''],
            "Duplicate entry '" . self::PHONE . "' for key 'customers_unique'"
        );
        $record = $this->recordLogs();

        $thrown = null;
        try {
            $job->handle();
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertTrue($failure['fired'], 'no customer was inserted, so nothing was tested');
        $this->assertLeftWithoutTheValues($thrown, '23000', '1062');
        $this->assertLogsCarryNothingPersonal($record);
        $this->assertSame(0, \Modules\MetaWhatsApp\Models\WhatsAppMessage::where('wamid', self::WAMID)->count());
    }

    /**
     * The message from a sender known only by an ID too long for this core
     * is recorded outside any transaction. A PostgreSQL duplicate there,
     * with the row recorded, is a redelivery.
     */
    public function test_a_postgres_duplicate_of_a_long_id_message_ends_quietly()
    {
        $account = $this->createTestAccount();
        $job     = $this->longIdJob($account);
        $failure = $this->failFirstQuery(
            $this->insertInto('meta_whatsapp_messages'),
            ['23505', 7, 'duplicate key value violates unique constraint']
        );
        $record = $this->recordLogs();

        $job->handle();

        $this->assertTrue($failure['fired'], 'the message row was never inserted, so no race was tested');
        $this->assertLogsCarryNothingPersonal($record);
        foreach ($record['lines'] as $line) {
            $this->assertStringStartsNotWith('error ', $line, 'a duplicate delivery was logged as an error');
        }
    }

    /** The same path, a duplicate while the message row is not there: thrown, without the values. */
    public function test_a_duplicate_of_a_long_id_message_that_was_not_recorded_is_thrown()
    {
        $account = $this->createTestAccount();
        $job     = $this->longIdJob($account);
        $failure = $this->failFirstQuery(
            $this->insertInto('meta_whatsapp_messages'),
            ['23000', 1062, ''],
            "Duplicate entry for key 'meta_whatsapp_messages_wamid_unique'",
            function () {
                \DB::table('meta_whatsapp_messages')->where('wamid', self::WAMID)->delete();
            }
        );
        $record = $this->recordLogs();

        $thrown = null;
        try {
            $job->handle();
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertTrue($failure['fired'], 'the message row was never inserted, so nothing was tested');
        $this->assertLeftWithoutTheValues($thrown, '23000', '1062');
        $this->assertLogsCarryNothingPersonal($record);
    }

    /** A query that inserts into $table. */
    private function insertInto(string $table): callable
    {
        return function (QueryExecuted $query) use ($table) {
            return stripos($query->sql, 'insert into `' . $table . '`') === 0;
        };
    }

    /**
     * The other run of the same delivery records the message in the window
     * between our run's duplicate check and its insert: right after the
     * check has read nothing, and before the job's transaction opens, so the
     * row outlives the transaction's rollback and the catch can see it.
     *
     * Through the test's own connection and not a second one, on purpose.
     * The test runs inside a transaction that has already read by this wamid,
     * so under InnoDB's REPEATABLE READ a row another connection commits now
     * stays invisible to it until the test ends, which no real worker sees:
     * its check after the failed transaction runs outside any transaction.
     */
    private function otherRunRecordsAfterOurCheck(WhatsAppAccount $account): void
    {
        $done = new \ArrayObject(['done' => false]);

        \Event::listen(QueryExecuted::class, function (QueryExecuted $query) use ($account, $done) {
            if ($done['done']
                || stripos($query->sql, 'select') !== 0
                || strpos($query->sql, 'meta_whatsapp_messages') === false
                || !in_array(self::WAMID, $query->bindings, true)) {
                return;
            }
            $done['done'] = true;

            \DB::table('meta_whatsapp_messages')->insert([
                'wamid'           => self::WAMID,
                'account_id'      => $account->id,
                'conversation_id' => 0,
                'direction'       => 'inbound',
                'status'          => 'received',
                'created_at'      => now(),
                'updated_at'      => now(),
            ]);
        });
    }

    /** The webhook job for a message from a sender known only by an ID longer than this core keeps. */
    private function longIdJob(WhatsAppAccount $account): ProcessInboundWebhook
    {
        $bsuid = $this->bsuidTooLongForTheCore('');

        return new ProcessInboundWebhook(
            $account->id,
            $this->inboundPayload($account, self::WAMID, $bsuid, self::TEXT, [['user_id' => $bsuid]])
        );
    }

    // ------------------------------------------------------------------
    // Routes
    // ------------------------------------------------------------------

    /**
     * The erasure screen searches by the identifier an administrator types.
     * Through the route and FreeScout's own exception handler: a 500, and
     * what the handler reports holds none of the values.
     */
    public function test_a_failed_query_in_an_admin_route_is_reported_without_the_values()
    {
        $admin   = $this->makeAdminUser();
        $failure = $this->failFirstQuery($this->boundTo('611222333'));
        $record  = $this->recordLogs();

        $response = $this->actingAs($admin)
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post($this->url('/meta-whatsapp/erasure/search'), ['identifier' => self::PHONE]);

        $this->assertTrue($failure['fired'], 'the search ran no query by the identifier, so nothing was tested');
        $response->assertStatus(500);
        $this->assertNotEmpty($record['exceptions'], 'the handler did not report the failure');
        foreach ($record['exceptions'] as $reported) {
            $this->assertLeftWithoutTheValues($reported);
        }
        $this->assertLogsCarryNothingPersonal($record);
        $this->assertCarriesNothingPersonal('the error page', $response->getContent());
    }

    /** The webhook route sits outside the web group and needs the same door. */
    public function test_a_failed_query_in_the_webhook_route_is_reported_without_the_values()
    {
        $account = $this->createTestAccount();
        $body    = json_encode($this->inboundPayload($account, self::WAMID, ltrim(self::PHONE, '+'), self::TEXT));
        $failure = $this->failFirstQuery($this->boundTo($account->phone_number_id));
        $record  = $this->recordLogs();

        $response = $this->call('POST', $this->url('/meta-whatsapp/webhook'), [], [], [], $this->signedHeaders($body), $body);

        $this->assertTrue($failure['fired'], 'the webhook looked up no account, so nothing was tested');
        $response->assertStatus(500);
        $this->assertNotEmpty($record['exceptions'], 'the handler did not report the failure');
        foreach ($record['exceptions'] as $reported) {
            $this->assertLeftWithoutTheValues($reported);
        }
        $this->assertLogsCarryNothingPersonal($record);
        $this->assertCarriesNothingPersonal('the response', $response->getContent());
    }

    /**
     * The module's middleware on the core's own web routes (#44) runs its
     * own query in every agent's request to start a conversation; the core's
     * handler reports what leaves it.
     */
    public function test_a_failed_query_in_the_middleware_on_core_routes_is_reported_without_the_values()
    {
        $account = $this->createTestAccount();
        $admin   = $this->makeAdminUser();
        $failure = $this->failFirstQuery(function (QueryExecuted $query) {
            return strpos($query->sql, 'meta_whatsapp_accounts') !== false;
        });
        $record = $this->recordLogs();

        $response = $this->actingAs($admin)->get($this->url('/mailbox/' . $account->mailbox_id . '/new-ticket'));

        $this->assertTrue($failure['fired'], 'the middleware looked up no channel, so nothing was tested');
        $response->assertStatus(500);
        $this->assertNotEmpty($record['exceptions'], 'the handler did not report the failure');
        foreach ($record['exceptions'] as $reported) {
            $this->assertLeftWithoutTheValues($reported);
        }
        $this->assertLogsCarryNothingPersonal($record);
    }

    // ------------------------------------------------------------------
    // Hooks
    // ------------------------------------------------------------------

    /**
     * A hook runs inside the core's own request or job, so what leaves it
     * is reported by the core. The window clock looks up the conversation's
     * message rows.
     */
    public function test_a_failed_query_in_a_hook_leaves_it_without_the_values()
    {
        $account      = $this->createTestAccount();
        $thread       = $this->reply($account);
        $conversation = Conversation::find($thread->conversation_id);
        $failure      = $this->failFirstQuery(function (QueryExecuted $query) {
            return strpos($query->sql, 'meta_whatsapp_messages') !== false;
        });
        $record = $this->recordLogs();

        $thrown = null;
        ob_start();
        try {
            \Eventy::action('conversation.after_subject', $conversation, $account->mailbox);
        } catch (\Throwable $e) {
            $thrown = $e;
        } finally {
            ob_end_clean();
        }

        $this->assertTrue($failure['fired'], 'the hook ran no query, so nothing was tested');
        $this->assertLeftWithoutTheValues($thrown);
        $this->assertLogsCarryNothingPersonal($record);
    }

    /**
     * One catch inside a door does not throw on: deleting a channel catches
     * whatever telling Meta throws, and logs the reason and shows it on
     * screen. A database error there is described, not quoted.
     */
    public function test_a_database_error_while_telling_meta_about_a_deleted_channel_is_described_without_the_values()
    {
        $account = $this->createTestAccount();
        $this->app->bind(\Modules\MetaWhatsApp\Services\WhatsAppApiClient::class, function () {
            throw new QueryException(
                'select * from meta_whatsapp_messages where contact_phone = ? and wamid = ? and body = ?',
                [self::PHONE, self::WAMID, self::TEXT],
                $this->pdoException(self::LOCK_WAIT)
            );
        });
        $record = $this->recordLogs();

        $result = \Modules\MetaWhatsApp\Support\ChannelTeardown::forAccount($account);

        $this->assertFalse($result['unsubscribed']);
        $this->assertStringContainsString('1205', (string) $result['error'], 'the reason no longer says what failed');
        $this->assertCarriesNothingPersonal('the reason shown on screen', (string) $result['error']);
        $this->assertLogsCarryNothingPersonal($record);
    }

    // ------------------------------------------------------------------
    // Fix round 1 of the review
    // ------------------------------------------------------------------

    /**
     * A database error rethrown deep inside a job (OutboundRecord::begin()
     * takes the phone as an argument) reaches the log with the job door's
     * trace, not its own: FreeScout prints the trace with its string
     * arguments, and a phone number is short enough to be printed whole.
     */
    public function test_a_database_error_rethrown_inside_a_job_leaves_it_with_a_trace_that_holds_no_number()
    {
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);
        \Modules\MetaWhatsApp\Models\WhatsAppMessage::creating(function ($row) {
            throw new QueryException(
                'insert into meta_whatsapp_messages (wamid, contact_phone) values (?, ?)',
                [$row->wamid, $row->contact_phone],
                $this->pdoException(self::LOCK_WAIT)
            );
        });

        $thrown = null;
        try {
            (new SendWhatsAppMessage($account->id, $thread->id, self::PHONE))->handle();
        } catch (\Throwable $e) {
            $thrown = $e;
        } finally {
            \Modules\MetaWhatsApp\Models\WhatsAppMessage::flushEventListeners();
        }

        $this->assertInstanceOf(\Modules\MetaWhatsApp\Support\DatabaseErrorWithoutValues::class, $thrown);
        $this->assertNull($thrown->getPrevious());
        $this->assertStringContainsString('Could not write the outbound row', $thrown->getMessage(), 'the rebuilt error lost what failed');
        $this->assertMatchesRegularExpression('#at Support/OutboundRecord\.php:\d+#', $thrown->getMessage(), 'the rebuilt error lost the line it was thrown from');
        $this->assertCarriesNothingPersonal('the trace', $thrown->getTraceAsString());
    }

    /**
     * A hook door inside another door: its replacement is rebuilt at the
     * outer one, so no frame between the two, with the phone as a string
     * argument, reaches the log.
     */
    public function test_a_nested_door_is_rebuilt_at_the_outer_door_without_the_frames_between()
    {
        $account      = $this->createTestAccount();
        $thread       = $this->reply($account);
        $conversation = Conversation::find($thread->conversation_id);
        $this->failFirstQuery(function (QueryExecuted $query) {
            return strpos($query->sql, 'meta_whatsapp_messages') !== false;
        });

        $thrown = null;
        ob_start();
        try {
            \Modules\MetaWhatsApp\Support\DatabaseErrors::run('the outer door', function () use ($conversation, $account) {
                $this->fireTheClockHookFor(self::PHONE, $conversation, $account);
            });
        } catch (\Throwable $e) {
            $thrown = $e;
        } finally {
            ob_end_clean();
        }

        $this->assertInstanceOf(\Modules\MetaWhatsApp\Support\DatabaseErrorWithoutValues::class, $thrown);
        $this->assertNull($thrown->getPrevious());
        $this->assertStringContainsString('conversation.after_subject', $thrown->getMessage(), 'the inner door is no longer named');
        $this->assertStringNotContainsString('fireTheClockHookFor', $thrown->getTraceAsString(), 'the frames between the two doors were kept');
        $this->assertCarriesNothingPersonal('the trace', $thrown->getTraceAsString());
    }

    /** A frame that holds the phone as a string argument, the way the webhook job's resolveCustomer() does. */
    private function fireTheClockHookFor(string $phone, Conversation $conversation, WhatsAppAccount $account): void
    {
        \Eventy::action('conversation.after_subject', $conversation, $account->mailbox);
    }

    /**
     * What a nested door changes, pinned: a duplicate key that crossed a
     * hook door is no longer a QueryException for a catch outside it, so the
     * webhook job's duplicate-wamid catch does not take it for a race and the
     * job is retried instead. Today no module hook fired from inside the job
     * runs a query (the one it fires, ConversationCustomerChanged from the
     * placeholder merge, has no agent and returns first), so this is the rule
     * for the day one does.
     */
    public function test_a_duplicate_key_that_crossed_a_nested_door_is_not_taken_for_a_race()
    {
        $account      = $this->createTestAccount();
        $thread       = $this->reply($account);
        $conversation = Conversation::find($thread->conversation_id);
        $this->failFirstQuery(
            function (QueryExecuted $query) {
                return strpos($query->sql, 'meta_whatsapp_messages') !== false;
            },
            ['23000', 1062, ''],
            "Duplicate entry '" . self::WAMID . "' for key 'meta_whatsapp_messages_wamid_unique'"
        );

        $swallowed = false;
        $thrown    = null;
        ob_start();
        try {
            try {
                \Eventy::action('conversation.after_subject', $conversation, $account->mailbox);
            } catch (QueryException $e) {
                // The shape of ProcessInboundWebhook's catch around its transaction.
                if ((string) ($e->errorInfo[1] ?? '') === '1062') {
                    $swallowed = true;
                }
            }
        } catch (\Throwable $e) {
            $thrown = $e;
        } finally {
            ob_end_clean();
        }

        $this->assertFalse($swallowed, 'a duplicate key from inside a hook was taken for a duplicate delivery');
        $this->assertInstanceOf(\Modules\MetaWhatsApp\Support\DatabaseErrorWithoutValues::class, $thrown);
        $this->assertStringContainsString('1062', $thrown->getMessage());
    }

    /** The reason for a deleted channel is described even when the database error is wrapped. */
    public function test_a_wrapped_database_error_while_telling_meta_about_a_deleted_channel_is_described_without_the_values()
    {
        $account = $this->createTestAccount();
        $this->app->bind(\Modules\MetaWhatsApp\Services\WhatsAppApiClient::class, function () {
            $query = new QueryException(
                'select * from meta_whatsapp_messages where contact_phone = ? and wamid = ? and body = ?',
                [self::PHONE, self::WAMID, self::TEXT],
                $this->pdoException(self::LOCK_WAIT)
            );

            throw new \RuntimeException('Could not build the client: ' . $query->getMessage(), 0, $query);
        });
        $record = $this->recordLogs();

        $result = \Modules\MetaWhatsApp\Support\ChannelTeardown::forAccount($account);

        $this->assertStringContainsString('1205', (string) $result['error'], 'the reason no longer says what failed');
        $this->assertCarriesNothingPersonal('the reason shown on screen', (string) $result['error']);
        $this->assertLogsCarryNothingPersonal($record);
    }

    /** The response keeps the exception it was rendered from: it must be the replacement too. */
    public function test_the_error_response_carries_the_replacement_and_not_the_database_error()
    {
        $admin = $this->makeAdminUser();
        $this->failFirstQuery($this->boundTo('611222333'));
        $this->recordLogs();

        $response = $this->actingAs($admin)
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post($this->url('/meta-whatsapp/erasure/search'), ['identifier' => self::PHONE]);

        $response->assertStatus(500);
        $this->assertLeftWithoutTheValues($response->baseResponse->exception);
    }

    /** After a module request, failed or not, the core's own handler is bound again. */
    public function test_the_core_handler_is_bound_again_after_a_module_request()
    {
        $core  = $this->app->make(\Illuminate\Contracts\Debug\ExceptionHandler::class);
        $admin = $this->makeAdminUser();
        $this->argumentsSettingBefore = ini_get('zend.exception_ignore_args');

        $this->actingAs($admin)->get($this->url('/meta-whatsapp/settings'))->assertStatus(200);
        $this->assertSame($core, $this->app->make(\Illuminate\Contracts\Debug\ExceptionHandler::class));

        $this->failFirstQuery($this->boundTo('611222333'));
        $this->recordLogs();
        $this->actingAs($admin)
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post($this->url('/meta-whatsapp/erasure/search'), ['identifier' => self::PHONE])
            ->assertStatus(500);
        $this->assertSame($core, $this->app->make(\Illuminate\Contracts\Debug\ExceptionHandler::class));
        $this->assertSame($this->argumentsSettingBefore, ini_get('zend.exception_ignore_args'), 'the route door left the trace setting changed');
    }

    /** What is not a database error reaches the core's handler as it was: the login redirect, a 404, a validation redirect. */
    public function test_other_exceptions_pass_through_the_route_door_unchanged()
    {
        $this->get($this->url('/meta-whatsapp/settings'))->assertRedirect(route('login'));

        $this->call('GET', $this->url('/meta-whatsapp/settings'), [], [], [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_X-Requested-With' => 'XMLHttpRequest'])
            ->assertStatus(401);

        $admin    = $this->makeAdminUser();
        $notFound = $this->actingAs($admin)->get($this->url('/meta-whatsapp/settings/999999999/edit'));
        $notFound->assertStatus(404);
        $this->assertInstanceOf(\Illuminate\Database\Eloquent\ModelNotFoundException::class, $notFound->baseResponse->exception);

        $invalid = $this->actingAs($admin)
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->from($this->url('/meta-whatsapp/erasure'))
            ->post($this->url('/meta-whatsapp/erasure/search'), ['identifier' => '']);
        $invalid->assertRedirect($this->url('/meta-whatsapp/erasure'));
        $invalid->assertSessionHasErrors('identifier');
    }

    // ------------------------------------------------------------------
    // Fix round 2 of the review
    // ------------------------------------------------------------------

    /**
     * Inside a door no exception keeps the arguments of its frames, so an
     * exception that is not a database error, thrown under a frame that
     * holds the phone, does not log it either. Only where the setting
     * exists (PHP 7.4 and later).
     */
    public function test_a_non_database_exception_from_inside_a_job_keeps_no_frame_arguments()
    {
        $this->requiresTheArgumentsSetting();
        $account = $this->createTestAccount();
        $thread  = $this->reply($account);
        \Modules\MetaWhatsApp\Models\WhatsAppMessage::creating(function () {
            throw new \RuntimeException('[test] not a database error');
        });
        $before = ini_get('zend.exception_ignore_args');

        $thrown = null;
        try {
            (new SendWhatsAppMessage($account->id, $thread->id, self::PHONE))->handle();
        } catch (\Throwable $e) {
            $thrown = $e;
        } finally {
            \Modules\MetaWhatsApp\Models\WhatsAppMessage::flushEventListeners();
        }

        $this->assertNotNull($thrown);
        $this->assertSame('[test] not a database error', $thrown->getMessage(), 'a non-database exception was changed');
        $this->assertStringContainsString('OutboundRecord::begin', $thrown->getTraceAsString(), 'the frame that holds the phone is not in the trace, so nothing was tested');
        $this->assertCarriesNothingPersonal('the trace', $thrown->getTraceAsString());
        $this->assertSame($before, ini_get('zend.exception_ignore_args'), 'the job door left the setting changed after a throw');
    }

    /** The same inside a hook door: the frame that holds the phone is outside it, and still keeps no arguments. */
    public function test_a_non_database_exception_from_inside_a_hook_keeps_no_frame_arguments()
    {
        $this->requiresTheArgumentsSetting();
        $account      = $this->createTestAccount();
        $thread       = $this->reply($account);
        $conversation = Conversation::find($thread->conversation_id);
        \Event::listen(QueryExecuted::class, function (QueryExecuted $query) {
            if (strpos($query->sql, 'meta_whatsapp_messages') !== false) {
                throw new \TypeError('[test] not a database error');
            }
        });
        $before = ini_get('zend.exception_ignore_args');

        $thrown = null;
        ob_start();
        try {
            $this->fireTheClockHookFor(ltrim(self::PHONE, '+'), $conversation, $account);
        } catch (\Throwable $e) {
            $thrown = $e;
        } finally {
            ob_end_clean();
        }

        $this->assertInstanceOf(\TypeError::class, $thrown);
        $this->assertStringContainsString('fireTheClockHookFor', $thrown->getTraceAsString(), 'the frame that holds the phone is not in the trace, so nothing was tested');
        $this->assertCarriesNothingPersonal('the trace', $thrown->getTraceAsString());
        $this->assertSame($before, ini_get('zend.exception_ignore_args'), 'the hook door left the setting changed after a throw');
    }

    /** The setting is put back as it was, after a return, after a throw, and through nested doors. */
    public function test_each_door_puts_the_arguments_setting_back()
    {
        $this->requiresTheArgumentsSetting();
        $before = ini_get('zend.exception_ignore_args');
        $inside = [];

        DatabaseErrors::run('outer', function () use (&$inside) {
            $inside[] = ini_get('zend.exception_ignore_args');
            DatabaseErrors::run('inner', function () use (&$inside) {
                $inside[] = ini_get('zend.exception_ignore_args');
            });
            $inside[] = ini_get('zend.exception_ignore_args');
            try {
                DatabaseErrors::run('inner that throws', function () {
                    throw new \RuntimeException('[test]');
                });
            } catch (\RuntimeException $e) {
                $inside[] = ini_get('zend.exception_ignore_args');
            }
        });

        $this->assertSame(['1', '1', '1', '1'], $inside, 'a door did not hide the arguments, or a nested one let them back too early');
        $this->assertSame($before, ini_get('zend.exception_ignore_args'));

        try {
            DatabaseErrors::run('throws', function () {
                throw new \RuntimeException('[test]');
            });
        } catch (\RuntimeException $e) {
        }
        $this->assertSame($before, ini_get('zend.exception_ignore_args'), 'a door that threw left the setting changed');
    }

    /**
     * The queue worker stops on a lost database connection by reading the
     * message (DetectsLostConnections). The replacement still says so,
     * without any of the values.
     */
    public function test_a_lost_connection_leaving_a_job_is_still_one_for_the_worker()
    {
        $account = $this->createTestAccount();
        $job     = $this->job('message', $account);
        $this->failFirstQuery($this->boundTo(self::PHONE), ['HY000', 2006, 'MySQL server has gone away']);
        $this->recordLogs();

        $thrown = null;
        try {
            $job->handle();
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $detector = new class {
            use \Illuminate\Database\DetectsLostConnections;

            public function lost(\Exception $e): bool
            {
                return $this->causedByLostConnection($e);
            }
        };
        $this->assertInstanceOf(\Modules\MetaWhatsApp\Support\DatabaseErrorWithoutValues::class, $thrown);
        $this->assertTrue($detector->lost($thrown), 'the worker no longer sees a lost connection, so it keeps running on a dead one');
        $this->assertCarriesNothingPersonal('the exception', $thrown->getMessage());
        $this->assertFalse(
            $detector->lost(DatabaseErrors::withoutValues(new QueryException('select 1', [], $this->pdoException(self::LOCK_WAIT)), 'x')),
            'every database error now reads as a lost connection'
        );
    }

    private function requiresTheArgumentsSetting(): void
    {
        if (ini_get('zend.exception_ignore_args') === false) {
            $this->markTestSkipped('zend.exception_ignore_args exists from PHP 7.4');
        }
    }

    /** The control for filters: through the door they still hand their value back. */
    public function test_a_filter_still_returns_its_value()
    {
        $channels = \Eventy::filter('channels.list', ['other' => 'Other']);

        $this->assertSame('Other', $channels['other']);
        $this->assertSame(WhatsAppAccount::CHANNEL_NAME, $channels[WhatsAppAccount::CHANNEL]);
    }
}
