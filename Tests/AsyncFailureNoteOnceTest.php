<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Conversation;
use App\Customer;
use App\Events\ConversationStatusChanged;
use App\Notifications\WebsiteNotification;
use App\Subscription;
use App\Thread;
use App\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Modules\MetaWhatsApp\Jobs\ProcessInboundWebhook;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Support\ErrorRecord;

/**
 * Issue #116. The mark that says a delivery failure has been noted used to be
 * read at the start and written after the note, so two workers with the same
 * failure (Meta redelivers webhooks) could both find it empty and write two
 * notes, and a run that died in between left a note with no mark, which the
 * retry wrote again.
 *
 * The mark, the error record and the note now stand or fall together, and the
 * mark is taken first, by an update that only one run can win.
 *
 * DeliveryFailureOrderTest holds the order inside (#102).
 */
class AsyncFailureNoteOnceTest extends TestCase
{
    use DatabaseTransactions;

    const WAMID = 'wamid.failure-once';
    const PHONE = '+34611222333';

    /** Not about one recipient, so it goes to the error record too. */
    const CODE_CHANNEL = '190';

    /** About one recipient: only the note says it, when there is one. */
    const CODE_RECIPIENT = '131026';

    /** Records left by other tests are not this test's: it counts past them. */
    private $lastRecordBefore = 0;

    protected function setUp(): void
    {
        parent::setUp();
        ErrorRecord::setEnabled(true);
        $this->lastRecordBefore = (int) \Spatie\Activitylog\Models\Activity::max('id');
        // Static and shared by the whole PHP process.
        Subscription::$occurred_events = [];
        Queue::fake();
        Notification::fake();
    }

    protected function tearDown(): void
    {
        Subscription::$occurred_events = [];
        parent::tearDown();
    }

    // -----------------------------------------------------------------
    // Two workers with the same failure
    // -----------------------------------------------------------------

    public function test_two_workers_with_the_same_failure_leave_one_note()
    {
        [$account, $agent, $conversation] = $this->sentReply();
        $this->anotherWorkerFinishesAfterOurRead($account, self::CODE_CHANNEL);
        \Log::spy();

        $this->deliver($account, self::CODE_CHANNEL);

        $this->assertSame(1, $this->notes($conversation), 'each worker wrote its own note');
        $this->assertSame(1, $this->records(), 'each worker wrote its own error record');
        $this->assertSame(1, $this->failureLines(), 'each worker logged the failure');
        $this->assertSame(1, $this->notificationsTo($agent), 'the agent was told twice');
    }

    public function test_two_workers_with_a_failure_that_has_no_conversation_record_it_once()
    {
        [$account] = $this->sentReply();
        WhatsAppMessage::where('wamid', self::WAMID)->update(['conversation_id' => null]);
        $this->anotherWorkerFinishesAfterOurRead($account, self::CODE_RECIPIENT);

        $this->deliver($account, self::CODE_RECIPIENT);

        $this->assertSame(1, $this->records(), 'the administrator got the same failure twice');
        $this->assertNotNull($this->mark());
    }

    // -----------------------------------------------------------------
    // A run that fails half way
    // -----------------------------------------------------------------

    public function test_a_note_that_cannot_be_written_leaves_the_failure_for_the_retry()
    {
        [$account, , $conversation] = $this->sentReply();
        $failed = false;
        \Event::listen('eloquent.creating: ' . Thread::class, function ($thread) use (&$failed) {
            if (!$failed && $thread->type == Thread::TYPE_NOTE) {
                $failed = true;

                throw new \RuntimeException('the note could not be written');
            }
        });

        $this->assertDeliveryThrows($account, 'the note could not be written');

        $this->assertNull($this->mark(), 'the failure is marked as noted and the agent has no note');
        $this->assertSame(0, $this->notes($conversation));

        $this->deliver($account, self::CODE_CHANNEL);

        $this->assertNotNull($this->mark());
        $this->assertSame(1, $this->notes($conversation), 'the retry did not leave one note');
        $this->assertSame(1, $this->records(), 'the retry wrote the error record again');
    }

    /**
     * The note's row is written and then undone: a listener of another module
     * throws on thread.created, which the core fires inside the save.
     */
    public function test_a_note_that_is_rolled_back_tells_nobody()
    {
        [$account, $agent, $conversation] = $this->sentReply();
        $told = [];
        \Eventy::addAction('conversation.note_added', function ($conv, $note) use (&$told) {
            $told[] = (int) $note->id;
        }, 20, 2);
        $failed = false;
        \Eventy::addAction('thread.created', function ($thread) use (&$failed) {
            if (!$failed && $thread->type == Thread::TYPE_NOTE) {
                $failed = true;

                throw new \RuntimeException('another module threw');
            }
        });

        $this->assertDeliveryThrows($account, 'another module threw');

        $this->assertSame(0, $this->notes($conversation), 'the note outlived the run that failed');
        $this->assertNull($this->mark());
        $this->assertSame(0, $this->records(), 'the error record outlived the run that failed');
        $this->assertSame(0, $this->notificationsTo($agent));
        $this->assertSame([], $told);
        $this->assertSame([], Subscription::$occurred_events);
        $this->assertSame(Conversation::STATUS_CLOSED, (int) $conversation->fresh()->status);

        $this->deliver($account, self::CODE_CHANNEL);

        $this->assertSame(1, $this->notes($conversation));
        $this->assertSame(1, $this->records());
        $this->assertSame(1, $this->notificationsTo($agent));
        $this->assertCount(1, $told);
        $this->assertSame(Conversation::STATUS_ACTIVE, (int) $conversation->fresh()->status);
    }

    // -----------------------------------------------------------------
    // What runs inside the transaction and what waits for it
    // -----------------------------------------------------------------

    public function test_the_agent_is_told_after_the_commit()
    {
        [$account] = $this->sentReply();
        $outside = DB::transactionLevel();
        $levels  = [];
        \Eventy::addAction('thread.created', function ($thread) use (&$levels) {
            if ($thread->type == Thread::TYPE_NOTE) {
                $levels['note written'] = DB::transactionLevel();
            }
        });
        \Eventy::addAction('conversation.note_added', function () use (&$levels) {
            $levels['agent told'] = DB::transactionLevel();
        }, 20, 2);
        \Event::listen(ConversationStatusChanged::class, function () use (&$levels) {
            $levels['reopened'] = DB::transactionLevel();
        });

        $this->deliver($account, self::CODE_CHANNEL);

        $this->assertSame(
            ['note written' => $outside + 1, 'reopened' => $outside, 'agent told' => $outside],
            $levels,
            'the note must be written in a transaction, and the rest must wait for its commit'
        );
    }

    /**
     * Both writes may fail without costing the note (#102). On PostgreSQL a
     * caught error still aborts the transaction it happened in, so each has
     * one of its own. MySQL does not show the failure; the level does.
     */
    public function test_the_writes_that_may_fail_have_a_transaction_of_their_own()
    {
        [$account] = $this->sentReply();
        $outside = DB::transactionLevel();
        $levels  = [];
        \Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$levels) {
            if (stripos($query->sql, 'update') === 0 && strpos($query->sql, 'error_code') !== false) {
                $levels['error code'] = DB::transactionLevel();
            }
            if (stripos($query->sql, 'insert') === 0 && strpos($query->sql, 'activity_log') !== false) {
                $levels['error record'] = DB::transactionLevel();
            }
            if (preg_match('/^insert into [`"]threads[`"]/i', $query->sql)) {
                $levels['note, last'] = DB::transactionLevel();
            }
        });

        $this->deliver($account, self::CODE_CHANNEL);

        $this->assertSame(
            ['error record' => $outside + 2, 'error code' => $outside + 2, 'note, last' => $outside + 1],
            $levels
        );
    }

    /**
     * Two real workers cannot run in here (the test holds the transaction),
     * and a mark that is read and then written passes the tests above while
     * two workers would both take it. So the shape itself is pinned: one
     * UPDATE that asks for an empty mark, whose affected rows decide.
     */
    public function test_the_mark_is_taken_by_one_conditional_update()
    {
        [$account] = $this->sentReply();
        $outside = DB::transactionLevel();
        $first   = null;
        \Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$first, $outside) {
            // Only what runs inside the transaction, from its first statement.
            if ($first === null && DB::transactionLevel() > $outside) {
                $first = $query->sql;
            }
        });

        $this->deliver($account, self::CODE_CHANNEL);

        $this->assertMatchesRegularExpression(
            '/^update .meta_whatsapp_messages. set .*failure_noted_at.* where .id. = \? and .failure_noted_at. is null$/',
            (string) $first,
            'the transaction does not start by taking the mark on the condition that nobody has'
        );
        $this->assertMatchesRegularExpression(
            '/\$won = WhatsAppMessage::where\([^;]*->whereNull\(\'failure_noted_at\'\)\s*->update\([^;]*;\s*return \$won \?/',
            file_get_contents(__DIR__ . '/../Jobs/ProcessInboundWebhook.php'),
            'the rows that update changed no longer decide who writes the note'
        );
    }

    // -----------------------------------------------------------------
    // A database error in one of the two writes that may fail
    // -----------------------------------------------------------------

    /**
     * The errors after which the transaction is gone, or cannot be trusted.
     * The texts are neutral on purpose: Laravel recognises a deadlock by its
     * message and then skips its own rollback, because the server has already
     * done it, which a simulated error has not.
     */
    public static function transactionUndone(): array
    {
        $errors = [
            'MySQL deadlock'                   => ['40001', 1213],
            'PostgreSQL serialization failure' => ['40001', 7],
            'PostgreSQL deadlock'              => ['40P01', 7],
        ];
        $sets = [];
        foreach ($errors as $name => $error) {
            $sets[$name . ', error code']   = [$error, 'error_code'];
            $sets[$name . ', error record'] = [$error, 'activity_logs'];
        }

        return $sets;
    }

    /**
     * Going on would write the note with its mark undone, and the retry
     * would write a second one.
     *
     * @dataProvider transactionUndone
     */
    public function test_an_error_that_undoes_the_transaction_stops_the_attempt(array $error, string $write)
    {
        [$account, , $conversation] = $this->sentReply();
        $this->failOnce($write, $error);

        $thrown = null;
        try {
            $this->deliver($account, self::CODE_CHANNEL);
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'the attempt went on in a transaction that no longer exists');
        $this->assertStringNotContainsString('611222333', $thrown->getMessage());
        $this->assertSame(0, $this->notes($conversation));
        $this->assertNull($this->mark());

        $this->deliver($account, self::CODE_CHANNEL);

        $this->assertSame(1, $this->notes($conversation));
        $this->assertSame(1, $this->records());
    }

    public static function anyOtherError(): array
    {
        return [
            'lock wait timeout, error code'   => [['HY000', 1205], 'error_code'],
            'lock wait timeout, error record' => [['HY000', 1205], 'activity_logs'],
            'value too long, error code'      => [['22001', 1406], 'error_code'],
            'value too long, error record'    => [['22001', 1406], 'activity_logs'],
        ];
    }

    /**
     * #102 stays: neither write is worth the agent's note. The timeout is on
     * this side because MySQL undoes only its statement; with
     * innodb_rollback_on_timeout on it is on the other, which a running
     * server cannot be switched to for a test.
     *
     * @dataProvider anyOtherError
     */
    public function test_any_other_error_there_does_not_cost_the_note(array $error, string $write)
    {
        [$account, , $conversation] = $this->sentReply();
        $this->failOnce($write, $error);

        $this->deliver($account, self::CODE_CHANNEL);

        $this->assertSame(1, $this->notes($conversation));
        $this->assertNotNull($this->mark());
    }

    /** [SQLSTATE, driver code, message], whether the server drops the transaction, notes the first run leaves. */
    public static function lockErrorsAsTheWorkerMeetsThem(): array
    {
        $deadlock = ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'];
        $timeout  = ['HY000', 1205, 'Lock wait timeout exceeded; try restarting transaction'];
        $sets     = [];
        foreach (['error_code', 'activity_logs'] as $write) {
            $sets['deadlock, ' . $write]                              = [$deadlock, false, $write, 0];
            $sets['timeout that undid its statement, ' . $write]      = [$timeout, false, $write, 1];
            $sets['timeout that undid the transaction, ' . $write]    = [$timeout, true, $write, 0];
        }

        return $sets;
    }

    /**
     * The queue commits its reservation before it runs a job, so in
     * production the job starts at transaction level 0, and it has to end
     * there: the worker lives on, and with a level left over its next
     * transactions would be savepoints of one that does not exist.
     *
     * So this test runs without the suite's transaction. Every table is
     * shadowed by a temporary one of this connection, and what the job
     * commits goes nowhere.
     *
     * The errors are simulated, with MySQL's texts, which Laravel reads. In
     * a real deadlock PDO is not told that the transaction is over, so
     * Laravel's rollback finds one, as it does here. With
     * innodb_rollback_on_timeout the statement that asks about the timeout
     * tells it, which the ROLLBACK sent behind Laravel's back stands for.
     *
     * @dataProvider lockErrorsAsTheWorkerMeetsThem
     */
    public function test_the_worker_is_left_at_transaction_level_zero(array $error, bool $dropped, string $write, int $notes)
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('The errors and the temporary tables are MySQL\'s.');
        }
        DB::rollBack();
        $this->assertSame(0, DB::transactionLevel());
        $tables = $this->shadowEveryTable();

        try {
            ErrorRecord::setEnabled(true);
            $this->lastRecordBefore = 0;
            [$account, , $conversation] = $this->sentReply();
            $this->failOnce($write, $error, $dropped);

            try {
                $this->deliver($account, self::CODE_CHANNEL);
                $threw = false;
            } catch (\Throwable $e) {
                $threw = true;
            }

            $this->assertSame(0, DB::transactionLevel(), 'the worker goes on believing a transaction is open');
            $this->assertSame($notes === 0, $threw);
            $this->assertSame($notes, $this->notes($conversation));
            $this->assertSame($notes, $this->mark() ? 1 : 0);

            $this->deliver($account, self::CODE_CHANNEL);

            $this->assertSame(1, $this->notes($conversation));
            $this->assertSame(0, DB::transactionLevel());
        } finally {
            DB::connection()->getPdo()->exec('DROP TEMPORARY TABLE IF EXISTS `' . implode('`, `', $tables) . '`');
        }
    }

    // -----------------------------------------------------------------
    // Every attempt failed
    // -----------------------------------------------------------------

    public function test_a_job_that_gives_up_leaves_the_administrator_one_record()
    {
        [$account, , $conversation] = $this->sentReply();
        $this->everyNoteFails();

        $this->runOutOfAttempts($account, [self::WAMID]);

        $this->assertSame(0, $this->notes($conversation));
        $this->assertSame(1, $this->records(), 'nobody is told: no note, and no error record either');
        $this->assertGivingUpRecord(1, self::CODE_CHANNEL);
    }

    /** An earlier failure of the same delivery was noted and recorded. */
    public function test_a_job_that_gives_up_says_so_although_an_attempt_had_recorded_something()
    {
        [$account, , $conversation] = $this->sentReply();
        $first = WhatsAppMessage::where('wamid', self::WAMID)->first()->replicate();
        $first->wamid           = self::WAMID . '-first';
        $first->conversation_id = null;
        $first->save();
        $this->everyNoteFails();

        $this->runOutOfAttempts($account, [$first->wamid, self::WAMID]);

        $this->assertSame(2, $this->records(), 'one of the failure that was recorded, and one of giving up');
        $this->assertGivingUpRecord(1, self::CODE_CHANNEL);
    }

    public static function malformedErrors(): array
    {
        return [
            'a code that is a list'     => [[['code' => ['190']]]],
            'an error that is a string' => [['190']],
            'errors that are a string'  => ['190'],
            'no errors'                 => [null],
        ];
    }

    /**
     * What broke the attempts must not break the record of giving up.
     *
     * @dataProvider malformedErrors
     */
    public function test_a_malformed_error_does_not_cost_the_record_of_giving_up($errors)
    {
        [$account] = $this->sentReply();
        $status = ['id' => self::WAMID, 'status' => 'failed', 'errors' => $errors];
        $job    = new ProcessInboundWebhook($account->id, ['entry' => [['changes' => [['value' => ['statuses' => [$status]]]]]]]);

        $job->failed(new \RuntimeException('the last attempt failed'));

        $this->assertSame(1, $this->records());
        $record = \Spatie\Activitylog\Models\Activity::where('log_name', ErrorRecord::LOG_NAME)->orderBy('id', 'desc')->first();
        $this->assertSame(1, $record->properties['undelivered']);
        $this->assertNull($record->properties['code']);
    }

    // -----------------------------------------------------------------
    // Fixtures
    // -----------------------------------------------------------------

    private function everyNoteFails(): void
    {
        \Eventy::addAction('thread.created', function ($thread) {
            if ($thread->type == Thread::TYPE_NOTE) {
                throw new \RuntimeException('another module always throws');
            }
        });
    }

    /** What the worker does with a job of three tries that always throws. */
    private function runOutOfAttempts(WhatsAppAccount $account, array $wamids): void
    {
        for ($try = 1; $try <= 3; $try++) {
            $job = $this->job($account, self::CODE_CHANNEL, $wamids);
            try {
                $job->handle();
                $this->fail('The attempt did not fail.');
            } catch (\RuntimeException $e) {
                $last = $e;
            }
        }
        $job->failed($last);
    }

    private function assertGivingUpRecord(int $undelivered, string $code): void
    {
        $record = \Spatie\Activitylog\Models\Activity::where('log_name', ErrorRecord::LOG_NAME)->orderBy('id', 'desc')->first();
        $this->assertSame(ErrorRecord::DESCRIPTIONS[ErrorRecord::SOURCE_GAVE_UP], $record->description);
        $this->assertSame(
            ['source', 'channel', 'undelivered', 'code'],
            array_keys($record->properties->toArray()),
            'a property was added: check that it identifies nobody'
        );
        $this->assertSame($undelivered, $record->properties['undelivered']);
        $this->assertSame($code, $record->properties['code']);
        $this->assertStringNotContainsString('611222333', $record->toJson());
        $this->assertStringNotContainsString(self::WAMID, $record->toJson());
    }

    /**
     * Empty copies of every table, seen by this connection alone; options
     * and modules keep their rows.
     *
     * @return string[]
     */
    private function shadowEveryTable(): array
    {
        $pdo    = DB::connection()->getPdo();
        $tables = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($tables as $table) {
            $pdo->exec("CREATE TEMPORARY TABLE `mwa_shadow` LIKE `$table`");
            if (in_array($table, [DB::getTablePrefix() . 'options', DB::getTablePrefix() . 'modules'], true)) {
                $pdo->exec("INSERT INTO `mwa_shadow` SELECT * FROM `$table`");
            }
            $pdo->exec("ALTER TABLE `mwa_shadow` RENAME `$table`");
        }

        return $tables;
    }

    /**
     * The next write naming $write throws, once, the way the database would.
     * $dropped: the server has undone the whole transaction by then.
     */
    private function failOnce(string $write, array $error, bool $dropped = false): void
    {
        $failed = false;
        \Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$failed, $write, $error, $dropped) {
            if ($failed || !preg_match('/^(insert|update) /i', $query->sql) || strpos($query->sql, $write) === false) {
                return;
            }
            $failed = true;
            if ($dropped) {
                DB::connection()->getPdo()->exec('ROLLBACK');
            }
            $text = $error[2] ?? 'simulated';
            $pdo  = new \PDOException($text);
            $pdo->errorInfo = [$error[0], $error[1], $text];

            throw new \Illuminate\Database\QueryException($query->sql, array_merge($query->bindings, [self::PHONE]), $pdo);
        });
    }

    /**
     * A closed conversation assigned to an agent, with their reply sent.
     *
     * @return array [account, agent, conversation]
     */
    private function sentReply(): array
    {
        $account = $this->createTestAccount();
        $agent   = $this->makeAdminUser();
        Subscription::firstOrCreate([
            'user_id' => $agent->id,
            'medium'  => Subscription::MEDIUM_EMAIL,
            'event'   => Subscription::EVENT_USER_REPLIED_TO_MY,
        ]);

        $customer = new Customer();
        $customer->first_name = 'Failure once';
        $customer->save();
        $customer->addChannel(WhatsAppAccount::CHANNEL, self::PHONE);

        $conversation = new Conversation();
        $conversation->type           = Conversation::TYPE_CHAT;
        $conversation->state          = Conversation::STATE_PUBLISHED;
        $conversation->subject        = 'PHPUnit';
        $conversation->mailbox_id     = $account->mailbox_id;
        $conversation->customer_id    = $customer->id;
        $conversation->customer_email = '';
        $conversation->status         = Conversation::STATUS_CLOSED;
        $conversation->user_id        = $agent->id;
        $conversation->source_via     = Conversation::PERSON_CUSTOMER;
        $conversation->source_type    = Conversation::SOURCE_TYPE_API;
        $conversation->preview        = 'x';
        $conversation->updateFolder();
        $conversation->save();

        $thread = new Thread();
        $thread->conversation_id    = $conversation->id;
        $thread->user_id            = $agent->id;
        $thread->type               = Thread::TYPE_MESSAGE;
        $thread->status             = $conversation->status;
        $thread->state              = Thread::STATE_PUBLISHED;
        $thread->body               = '<p>a reply that will not arrive</p>';
        $thread->source_via         = Thread::PERSON_USER;
        $thread->source_type        = Thread::SOURCE_TYPE_WEB;
        $thread->customer_id        = $customer->id;
        $thread->created_by_user_id = $agent->id;
        // Before the note: Subscription looks at the previous thread, by time.
        $thread->created_at         = now()->subMinute();
        $thread->save();

        WhatsAppMessage::create([
            'wamid'           => self::WAMID,
            'account_id'      => $account->id,
            'conversation_id' => $conversation->id,
            'thread_id'       => $thread->id,
            'contact_phone'   => self::PHONE,
            'direction'       => WhatsAppMessage::DIRECTION_OUTBOUND,
            'status'          => WhatsAppMessage::STATUS_SENT,
        ]);

        return [$account, $agent, $conversation->fresh()];
    }

    /**
     * The race, through the whole job: once our run has read the row and
     * stored its status, another run of the same webhook starts and ends.
     * Ours goes on with a copy that still says nobody has noted the failure.
     */
    private function anotherWorkerFinishesAfterOurRead(WhatsAppAccount $account, string $code): void
    {
        $done = false;
        \Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$done, $account, $code) {
            if ($done || stripos($query->sql, 'update') !== 0
                || strpos($query->sql, 'meta_whatsapp_messages') === false
                || !preg_match('/[`"]status[`"]/', $query->sql)
            ) {
                return;
            }
            $done = true;
            $this->deliver($account, $code);
            $this->assertNotNull($this->mark(), 'the other worker did not finish, so there is no race here');
            // A minute earlier: MySQL answers "no row changed" to an update
            // that writes the same second again, and hides a mark taken twice.
            WhatsAppMessage::where('wamid', self::WAMID)->update(['failure_noted_at' => now()->subMinute()]);
        });
    }

    private function deliver(WhatsAppAccount $account, string $code): void
    {
        $this->job($account, $code, [self::WAMID])->handle();
    }

    private function job(WhatsAppAccount $account, string $code, array $wamids): ProcessInboundWebhook
    {
        return new ProcessInboundWebhook($account->id, [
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
                        'statuses' => array_map(function ($wamid) use ($code) {
                            return [
                                'id'           => $wamid,
                                'status'       => 'failed',
                                'timestamp'    => (string) time(),
                                'recipient_id' => ltrim(self::PHONE, '+'),
                                'errors'       => [['code' => (int) $code, 'title' => 'Title ' . $code]],
                            ];
                        }, $wamids),
                    ],
                    'field' => 'messages',
                ]],
            ]],
        ]);
    }

    private function assertDeliveryThrows(WhatsAppAccount $account, string $message): void
    {
        try {
            $this->deliver($account, self::CODE_CHANNEL);
        } catch (\RuntimeException $e) {
            $this->assertSame($message, $e->getMessage());

            return;
        }

        $this->fail('The run did not fail, so there is nothing to undo here.');
    }

    private function mark()
    {
        return WhatsAppMessage::where('wamid', self::WAMID)->value('failure_noted_at');
    }

    private function notes(Conversation $conversation): int
    {
        return Thread::where('conversation_id', $conversation->id)
            ->where('type', Thread::TYPE_NOTE)
            ->where('body', 'like', '%[WhatsApp delivery failed]%')
            ->count();
    }

    private function records(): int
    {
        return \Spatie\Activitylog\Models\Activity::where('log_name', ErrorRecord::LOG_NAME)
            ->where('id', '>', $this->lastRecordBefore)
            ->count();
    }

    /** Needs \Log::spy() before the delivery. */
    private function failureLines(): int
    {
        $lines = 0;
        \Log::shouldHaveReceived('error')->withArgs(function ($message) use (&$lines) {
            $lines += strpos($message, 'Access token rejected by Meta (190)') !== false ? 1 : 0;

            return true;
        });

        return $lines;
    }

    private function notificationsTo(User $agent): int
    {
        return Notification::sent($agent, WebsiteNotification::class)->count();
    }
}
