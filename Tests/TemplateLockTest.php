<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Conversation;
use App\Thread;
use App\User;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Modules\MetaWhatsApp\Jobs\ProcessInboundWebhook;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppTemplate;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Support\TemplateParameters;
use Modules\MetaWhatsApp\Support\TemplateShapeToken;

/**
 * #91. Both template send actions take a row lock on the conversation
 * around the pending check and the audit-thread insert, so two POSTs for one
 * conversation can never both queue a template.
 *
 * This class does NOT use DatabaseTransactions. The lock only works when it
 * is the first statement of a real transaction (REPEATABLE READ takes the
 * snapshot at the first plain read), and the two-connection test needs its
 * fixtures committed so the second connection can see and lock them. Every
 * test commits what it creates and tearDown() deletes it again, touching
 * only rows linked to this test's fixtures and newer than the test's start.
 */
class TemplateLockTest extends TestCase
{
    const LOCK_CONNECTION = 'metawhatsapp_lock_b';

    /** Highest ids before the test, so cleanup never touches older rows. */
    private $before = [];

    private $accounts = [];
    private $users    = [];

    /** The second connection's open transaction, if a test left one. */
    private $lockConnection = null;

    /** The number the last expiredConversation() customer wrote from. */
    private $lastFrom = null;

    /** Thread::creating/created listener switch, see failInsertWith(). */
    private $insertFailure = null;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['threads', 'conversations', 'customers', 'mailboxes', 'users', 'polycast_events'] as $table) {
            $this->before[$table] = (int) DB::table($table)->max('id');
        }
    }

    protected function tearDown(): void
    {
        if ($this->lockConnection) {
            try {
                $this->lockConnection->rollBack();
            } catch (\Throwable $e) {
                // Already committed or closed.
            }
            DB::disconnect(self::LOCK_CONNECTION);
        }
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        if (DB::getDriverName() === 'mysql') {
            DB::statement('SET SESSION innodb_lock_wait_timeout = DEFAULT');
        }

        $this->deleteFixtures();

        parent::tearDown();
    }

    private function deleteFixtures(): void
    {
        $accountIds = array_map(function ($a) { return $a->id; }, $this->accounts);
        $mailboxIds = array_map(function ($a) { return $a->mailbox_id; }, $this->accounts);

        $conversationIds = DB::table('conversations')
            ->whereIn('mailbox_id', $mailboxIds ?: [0])
            ->where('id', '>', $this->before['conversations'])
            ->pluck('id')->all();
        $customerIds = DB::table('conversations')
            ->whereIn('id', $conversationIds ?: [0])
            ->pluck('customer_id')->filter()->unique()
            ->filter(function ($id) { return $id > $this->before['customers']; })
            ->all();
        $threadIds = DB::table('threads')->whereIn('conversation_id', $conversationIds ?: [0])->pluck('id')->all();

        DB::table('meta_whatsapp_messages')->whereIn('account_id', $accountIds ?: [0])->delete();
        DB::table('threads')->whereIn('conversation_id', $conversationIds ?: [0])->delete();
        DB::table('conversation_folder')->whereIn('conversation_id', $conversationIds ?: [0])->delete();
        DB::table('followers')->whereIn('conversation_id', $conversationIds ?: [0])->delete();
        DB::table('conversations')->whereIn('id', $conversationIds ?: [0])->delete();

        DB::table('customer_channel')->whereIn('customer_id', $customerIds ?: [0])->delete();
        DB::table('emails')->whereIn('customer_id', $customerIds ?: [0])->delete();
        DB::table('customers')->whereIn('id', $customerIds ?: [0])->delete();

        // The pushes this test made (polycast writes them synchronously).
        $events = DB::table('polycast_events')->where('id', '>', $this->before['polycast_events'])->get(['id', 'payload']);
        foreach ($events as $event) {
            foreach (array_merge($threadIds, $conversationIds) as $id) {
                if (preg_match('/"(thread_id|conversation_id)":' . (int) $id . '\b/', $event->payload)) {
                    DB::table('polycast_events')->where('id', $event->id)->delete();
                    break;
                }
            }
        }

        DB::table('meta_whatsapp_accounts')->whereIn('id', $accountIds ?: [0])->delete();
        DB::table('folders')->whereIn('mailbox_id', $mailboxIds ?: [0])->delete();
        DB::table('mailbox_user')->whereIn('mailbox_id', $mailboxIds ?: [0])->delete();
        DB::table('mailboxes')->whereIn('id', $mailboxIds ?: [0])->where('id', '>', $this->before['mailboxes'])->delete();

        $userIds = array_filter(array_map(function ($u) { return $u->id; }, $this->users), function ($id) {
            return $id > $this->before['users'];
        });
        DB::table('folders')->whereIn('user_id', $userIds ?: [0])->delete();
        DB::table('mailbox_user')->whereIn('user_id', $userIds ?: [0])->delete();
        DB::table('subscriptions')->whereIn('user_id', $userIds ?: [0])->delete();
        DB::table('users')->whereIn('id', $userIds ?: [0])->delete();
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    /** A module conversation whose window has closed, with one static template, committed. */
    private function expiredConversation(): array
    {
        $account = $this->createTestAccount();
        $this->accounts[] = $account;
        $account->templates = [[
            'id' => 'recover_conversation', 'language' => 'es_ES',
            'display_name' => 'recover_conversation', 'recovery_text' => null,
        ]];
        $account->save();

        // A number no real customer of this database has, so the inbound
        // message creates the customer this test deletes afterwards.
        $from  = '3469' . mt_rand(1000000, 9999999);
        $this->lastFrom = $from;
        $wamid = 'wamid.lock-' . uniqid();
        (new ProcessInboundWebhook($account->id, $this->inboundPayload($account, $wamid, $from, 'hola')))->handle();
        $msg = WhatsAppMessage::where('wamid', $wamid)->first();
        WhatsAppMessage::where('id', $msg->id)->update(['created_at' => now()->subDay(), 'meta_sent_at' => now()->subDay()]);

        $user = $this->makeAdminUser();
        $this->users[] = $user;

        return [$account, Conversation::find($msg->conversation_id), $user];
    }

    private function postBanner(Conversation $conversation, User $user)
    {
        return $this->actingAs($user)
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->from($this->url('/conversation/' . $conversation->id . '?folder_id=' . $conversation->folder_id))
            ->post($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-template'));
    }

    private function postPicker(WhatsAppAccount $account, Conversation $conversation, User $user)
    {
        $token = TemplateShapeToken::issue(
            $account->id,
            $conversation->id,
            'thanks_plain',
            'ca',
            TemplateParameters::shape(TemplateParameters::describe([['type' => 'BODY', 'text' => 'Thanks']], null))
        );

        return $this->actingAs($user)
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->from($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/templates'))
            ->post($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-dynamic-template'), ['template_token' => $token]);
    }

    private function send(string $action, WhatsAppAccount $account, Conversation $conversation, User $user)
    {
        return $action === 'banner'
            ? $this->postBanner($conversation, $user)
            : $this->postPicker($account, $conversation, $user);
    }

    public static function actions(): array
    {
        return ['banner' => ['banner'], 'picker' => ['picker']];
    }

    private function auditThreads(Conversation $conversation): int
    {
        return Thread::where('conversation_id', $conversation->id)->where('body', 'like', '[WhatsApp template]%')->count();
    }

    /**
     * A queue fake that records the transaction level each template job was
     * queued at.
     */
    private function levelRecordingQueue()
    {
        $fake = new class(app()) extends QueueFake {
            public $levels = [];

            public function push($job, $data = '', $queue = null)
            {
                if ($job instanceof SendWhatsAppTemplate) {
                    $this->levels[] = DB::transactionLevel();
                }

                return parent::push($job, $data, $queue);
            }
        };
        Queue::swap($fake);

        return $fake;
    }

    /** The insert of the audit thread fails with $message, as MySQL would report it. */
    private function failInsertWith(string $message, string $when = 'creating'): void
    {
        $this->insertFailure = $message;
        $fail = function (Thread $thread) {
            if ($this->insertFailure !== null && strpos((string) $thread->body, '[WhatsApp template]') === 0) {
                throw new QueryException(
                    'insert into `threads` (...) values (...)',
                    [],
                    new \PDOException($this->insertFailure)
                );
            }
        };
        $when === 'creating' ? Thread::creating($fail) : Thread::created($fail);
    }

    private function assertRefusedWith(string $action, $response, string $key): void
    {
        $message = __('metawhatsapp::metawhatsapp.' . $key);
        $response->assertStatus(302);
        $response->assertSessionHasErrors(['send_template' => $message]);
        if ($action === 'banner') {
            // The conversation page does not print the error bag.
            $response->assertSessionHas('flash_error_floating', $message);
        }
    }

    // ------------------------------------------------------------------
    // The lock and what runs inside it
    // ------------------------------------------------------------------

    /**
     * Inside the transaction the first statement is the select ... for
     * update on the conversation, then the pending check, then the insert.
     * With REPEATABLE READ, any plain read before the lock would give the
     * waiting request a snapshot from before the first one committed.
     *
     * @dataProvider actions
     */
    public function test_the_lock_is_the_first_statement_of_the_transaction(string $action)
    {
        [$account, $conversation, $user] = $this->expiredConversation();
        Queue::fake();

        $log = [];
        DB::listen(function ($query) use (&$log) {
            $log[] = ['query', $query->sql];
        });
        Event::listen(TransactionBeginning::class, function () use (&$log) {
            $log[] = ['begin', DB::transactionLevel()];
        });
        Event::listen(TransactionCommitted::class, function () use (&$log) {
            $log[] = ['commit', DB::transactionLevel()];
        });

        $this->send($action, $account, $conversation, $user)->assertStatus(302);

        $begins = array_keys(array_filter($log, function ($e) { return $e[0] === 'begin'; }));
        $this->assertCount(1, $begins, 'one transaction around the lock, check and insert');
        $begin = $begins[0];
        $this->assertSame(1, $log[$begin][1], 'a transaction was already open, so this one is only a savepoint');

        $this->assertSame('query', $log[$begin + 1][0]);
        $this->assertMatchesRegularExpression('/^select .* from `conversations` where .*for update$/i', $log[$begin + 1][1], 'the first statement is not the lock');

        $inside = [];
        for ($i = $begin + 1; $i < count($log) && $log[$i][0] !== 'commit'; $i++) {
            $inside[] = $log[$i][1];
        }
        $this->assertLessThan(count($log), $i, 'the transaction never committed');

        $check  = null;
        $insert = null;
        foreach ($inside as $n => $sql) {
            if ($check === null && preg_match('/from `threads` where .*`body` like/i', $sql)) {
                $check = $n;
            }
            if ($insert === null && preg_match('/^insert into `threads`/i', $sql)) {
                $insert = $n;
            }
        }
        $this->assertNotNull($check, 'the pending check is not inside the transaction');
        $this->assertNotNull($insert, 'the audit thread is not inserted inside the transaction');
        $this->assertLessThan($insert, $check, 'the pending check does not come before the insert');
    }

    /**
     * The push to other pages and the job come after the commit: the push
     * would lengthen the lock, and a job queued inside could run before the
     * thread it points at is visible.
     *
     * @dataProvider actions
     */
    public function test_no_push_and_no_job_before_the_commit(string $action)
    {
        [$account, $conversation, $user] = $this->expiredConversation();
        $queue = $this->levelRecordingQueue();

        $pushLevels = [];
        Event::listen(\App\Events\RealtimeConvNewThread::class, function () use (&$pushLevels) {
            $pushLevels[] = DB::transactionLevel();
        });

        $this->send($action, $account, $conversation, $user)->assertStatus(302);

        $this->assertSame([0], $pushLevels, 'the audit thread is pushed once, after the commit');
        $this->assertSame([0], $queue->levels, 'the template job is queued once, after the commit');
        $this->assertSame(1, $this->auditThreads($conversation));
    }

    /**
     * A second POST refused inside the transaction leaves nothing behind: no
     * second thread, no push and no job. The banner shows it floating.
     *
     * @dataProvider actions
     */
    public function test_a_refusal_inside_the_lock_leaves_no_thread_no_push_and_no_job(string $action)
    {
        [$account, $conversation, $user] = $this->expiredConversation();
        // Faked before the first send: this class commits, and a real job
        // would reach the live queue worker.
        Queue::fake();
        $this->send($action, $account, $conversation, $user)->assertStatus(302);
        $this->flushSession();

        $pushes = 0;
        Event::listen(\App\Events\RealtimeConvNewThread::class, function () use (&$pushes) {
            $pushes++;
        });

        $response = $this->send($action, $account, $conversation, $user);

        $this->assertRefusedWith($action, $response, 'template_already_sent');
        $this->assertSame(1, $this->auditThreads($conversation));
        $this->assertSame(0, $pushes);
        // The first send's job only: the refused one queued nothing.
        Queue::assertPushed(SendWhatsAppTemplate::class, 1);
    }

    public static function lockFailures(): array
    {
        $deadlock = 'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction';
        $timeout  = 'SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction';

        return [
            'banner, deadlock on the insert'          => ['banner', $deadlock, 'creating'],
            'banner, lock wait timeout on the insert' => ['banner', $timeout, 'creating'],
            'picker, deadlock on the insert'          => ['picker', $deadlock, 'creating'],
            'picker, lock wait timeout on the insert' => ['picker', $timeout, 'creating'],
            'banner, deadlock after the insert'       => ['banner', $deadlock, 'created'],
            'picker, deadlock after the insert'       => ['picker', $deadlock, 'created'],
        ];
    }

    /**
     * A deadlock or a lock wait timeout is refused with "please try again",
     * not a 500, and leaves no thread and no job. "After the insert" fails
     * once the row is written, so the rollback is what removes it.
     *
     * @dataProvider lockFailures
     */
    public function test_a_deadlock_is_refused_with_try_again(string $action, string $message, string $when)
    {
        [$account, $conversation, $user] = $this->expiredConversation();
        Queue::fake();
        $this->failInsertWith($message, $when);
        $pushes = 0;
        Event::listen(\App\Events\RealtimeConvNewThread::class, function () use (&$pushes) {
            $pushes++;
        });

        $response = $this->send($action, $account, $conversation, $user);

        $this->assertRefusedWith($action, $response, 'template_try_again');
        $this->assertSame(0, $this->auditThreads($conversation));
        $this->assertSame(0, $pushes);
        $this->assertSame(0, DB::transactionLevel());
        Queue::assertNotPushed(SendWhatsAppTemplate::class);
    }

    /** Any other database error goes out as before. */
    public function test_another_database_error_is_not_turned_into_try_again()
    {
        [$account, $conversation, $user] = $this->expiredConversation();
        Queue::fake();
        $this->failInsertWith("SQLSTATE[42S22]: Column not found: 1054 Unknown column 'x' in 'field list'");

        $response = $this->postBanner($conversation, $user);

        $response->assertStatus(500);
        $this->assertSame(0, $this->auditThreads($conversation));
        $this->assertSame(0, DB::transactionLevel());
        Queue::assertNotPushed(SendWhatsAppTemplate::class);
    }

    // ------------------------------------------------------------------
    // The lock itself, on two connections
    // ------------------------------------------------------------------

    /**
     * Connection B plays the other agent: it locks the conversation row and
     * inserts its audit thread, and holds the transaction. The POST on the
     * default connection times out on the conversation row and is refused
     * with "please try again", creating nothing. Once B commits, the same
     * POST is refused as pending. One audit thread at the end, and no job
     * from here.
     *
     * This proves only the timeout path: a lock wait timeout gives
     * template_try_again and leaves nothing behind. It does NOT prove our
     * lock. Without it the POST still times out, on the conversation save
     * that ThreadObserver::created() does, and ends the same way. The test
     * that proves the lock is
     * test_a_post_that_waits_for_the_other_commit_is_refused_as_pending().
     */
    public function test_a_post_waiting_on_the_lock_never_queues_a_second_template()
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('needs MySQL or MariaDB: it sets innodb_lock_wait_timeout');
        }

        [$account, $conversation, $user] = $this->expiredConversation();
        Queue::fake();

        config(['database.connections.' . self::LOCK_CONNECTION => config('database.connections.' . config('database.default'))]);
        $b = DB::connection(self::LOCK_CONNECTION);
        $this->lockConnection = $b;

        $b->beginTransaction();
        $b->select('select id from conversations where id = ? for update', [$conversation->id]);
        $b->table('threads')->insert([
            'conversation_id'    => $conversation->id,
            'user_id'            => $conversation->user_id,
            'type'               => Thread::TYPE_MESSAGE,
            'status'             => $conversation->status,
            'state'              => Thread::STATE_PUBLISHED,
            'body'               => '[WhatsApp template] sent by the other agent',
            'source_via'         => Thread::PERSON_USER,
            'source_type'        => Thread::SOURCE_TYPE_WEB,
            'customer_id'        => $conversation->customer_id,
            'created_by_user_id' => $user->id,
            'created_at'         => now(),
            'updated_at'         => now(),
        ]);

        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');

        $waited = $this->postBanner($conversation, $user);

        $this->assertRefusedWith('banner', $waited, 'template_try_again');
        $this->assertSame(0, $this->auditThreads($conversation), 'the waiting POST wrote a thread');
        Queue::assertNotPushed(SendWhatsAppTemplate::class);

        $b->commit();
        $this->flushSession();

        $again = $this->postBanner($conversation, $user);

        $this->assertRefusedWith('banner', $again, 'template_already_sent');
        $this->assertSame(1, $this->auditThreads($conversation));
        Queue::assertNotPushed(SendWhatsAppTemplate::class);
    }

    /**
     * The race itself. A second process plays the other agent: it locks the
     * conversation row, inserts its audit thread and commits two seconds
     * later. The POST here starts while that transaction is open, waits on
     * the lock, and once the other commits finds its thread pending.
     *
     * Without the lock the POST would pass the pending check (the other
     * thread is not committed yet), insert a second thread and queue a
     * second template: this test fails that way when the lock is removed.
     */
    public function test_a_post_that_waits_for_the_other_commit_is_refused_as_pending()
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('needs MySQL or MariaDB: the other agent is a second process on a raw PDO connection');
        }

        [$account, $conversation, $user] = $this->expiredConversation();
        Queue::fake();

        $config = config('database.connections.' . config('database.default'));
        $script = '$c = json_decode(getenv("METAWHATSAPP_LOCK_TEST"), true);'
            . '$pdo = new PDO("mysql:host=" . $c["host"] . ";port=" . $c["port"] . ";dbname=" . $c["database"], $c["username"], $c["password"]);'
            . '$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);'
            . '$pdo->beginTransaction();'
            . '$pdo->prepare("select id from " . $c["prefix"] . "conversations where id = ? for update")->execute([$c["conversation_id"]]);'
            . '$pdo->prepare("insert into " . $c["prefix"] . "threads (conversation_id, type, status, state, body, source_via, source_type, created_by_user_id, created_at, updated_at) values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")'
            . '->execute([$c["conversation_id"], ' . Thread::TYPE_MESSAGE . ', ' . (int) $conversation->status . ', ' . Thread::STATE_PUBLISHED . ', "[WhatsApp template] sent by the other agent", ' . Thread::PERSON_USER . ', ' . Thread::SOURCE_TYPE_WEB . ', $c["user_id"], $c["now"], $c["now"]]);'
            . 'echo "locked\n"; fflush(STDOUT);'
            . 'sleep(2);'
            . '$pdo->commit();'
            . 'echo "committed\n";';
        $env = array_merge(getenv(), ['METAWHATSAPP_LOCK_TEST' => json_encode([
            'host'            => $config['host'],
            'port'            => $config['port'] ?? 3306,
            'database'        => $config['database'],
            'username'        => $config['username'],
            'password'        => $config['password'],
            'prefix'          => $config['prefix'] ?? '',
            'conversation_id' => $conversation->id,
            'user_id'         => $user->id,
            // The app's clock, not the database server's: they may be in
            // different time zones, and the pending check compares against
            // the app's.
            'now'             => now()->toDateTimeString(),
        ])]);

        $other = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        $this->assertIsResource($other);
        $line = fgets($pipes[1]);
        if ($line !== "locked\n") {
            // Read only on failure: reading stderr waits for the process to end.
            $this->fail('the other agent never took the lock: ' . stream_get_contents($pipes[2]));
        }

        $started  = microtime(true);
        $response = $this->postBanner($conversation, $user);
        $waited   = microtime(true) - $started;

        $rest = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($other);

        $this->assertSame("committed\n", $rest, 'the other agent did not commit');
        $this->assertGreaterThan(1.0, $waited, 'the POST did not wait for the other agent\'s lock');
        $this->assertRefusedWith('banner', $response, 'template_already_sent');
        $this->assertSame(1, $this->auditThreads($conversation));
        Queue::assertNotPushed(SendWhatsAppTemplate::class);
    }

    /**
     * MarkoD's CustomerChange case (#91). A customer change writes the
     * conversation row inside its own transaction: CustomerChange::follow()
     * runs ConversationIdentity::hold(), which updates conversations.channel_id.
     * Connection B runs that same update and holds it uncommitted. The POST
     * waits on the row, times out and is refused with "please try again",
     * leaving no thread and no job. Once B commits, the same POST goes
     * through: a customer change leaves no false "pending" behind.
     *
     * B runs hold()'s update as raw SQL rather than CustomerChange::follow()
     * itself: follow() runs on this process's default connection and commits
     * before it returns, so it cannot hold a transaction open while the POST
     * runs here. What makes the POST wait is the row lock the update takes,
     * and the update is the statement hold() issues (Support/ConversationIdentity.php).
     */
    public function test_a_customer_change_holding_the_row_gives_try_again_and_then_the_send_goes_through()
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('needs MySQL or MariaDB: it sets innodb_lock_wait_timeout');
        }
        if (!\Modules\MetaWhatsApp\Support\CoreCompat::conversationsHaveChannelId()) {
            $this->markTestSkipped('this core has no conversations.channel_id, so a customer change does not write the conversation row');
        }

        [$account, $conversation, $user] = $this->expiredConversation();
        Queue::fake();

        // Not held yet (a conversation from before the core had the column),
        // so the customer change has a value to write: the customer's number,
        // as hold() would.
        DB::table('conversations')->where('id', $conversation->id)->update(['channel_id' => null]);

        config(['database.connections.' . self::LOCK_CONNECTION => config('database.connections.' . config('database.default'))]);
        $b = DB::connection(self::LOCK_CONNECTION);
        $this->lockConnection = $b;

        $b->beginTransaction();
        $updated = $b->update('update conversations set channel_id = ? where id = ?', [$this->lastFrom, $conversation->id]);
        $this->assertSame(1, $updated, 'the customer change did not write the conversation row');

        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');

        $waited = $this->postBanner($conversation, $user);

        $this->assertRefusedWith('banner', $waited, 'template_try_again');
        $this->assertSame(0, $this->auditThreads($conversation));
        Queue::assertNotPushed(SendWhatsAppTemplate::class);

        $b->commit();
        $this->flushSession();

        $again = $this->postBanner($conversation, $user);

        $again->assertStatus(302);
        $this->assertFalse(session()->has('errors'), 'the send after the customer change was refused');
        $again->assertSessionHas('flash_success_floating', __('metawhatsapp::metawhatsapp.template_sent'));
        $this->assertSame(1, $this->auditThreads($conversation));
        Queue::assertPushed(SendWhatsAppTemplate::class, 1);
    }

    // ------------------------------------------------------------------
    // A dispatch that fails after the commit
    // ------------------------------------------------------------------

    /**
     * A queue whose push of the template job fails the way the database
     * queue does when its insert fails: a QueryException whose bindings are
     * the job's payload, the customer's number in it.
     */
    private function failingQueue(string $phone, ?callable $meanwhile = null)
    {
        $fake = new class(app()) extends QueueFake {
            public $phone;
            public $meanwhile;
            public $attempts = 0;

            public function push($job, $data = '', $queue = null)
            {
                if ($job instanceof SendWhatsAppTemplate) {
                    $this->attempts++;
                    if ($this->meanwhile) {
                        ($this->meanwhile)();
                    }
                    $pdo = new \PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
                    $pdo->errorInfo = ['HY000', 2006, 'MySQL server has gone away'];

                    throw new QueryException('insert into `jobs` (`queue`, `payload`) values (?, ?)', ['default', '{"phone":"' . $this->phone . '"}'], $pdo);
                }

                return parent::push($job, $data, $queue);
            }
        };
        $fake->phone     = $phone;
        $fake->meanwhile = $meanwhile;
        Queue::swap($fake);

        return $fake;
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

    private function linesAt(\ArrayObject $lines, string $level): array
    {
        return array_values(array_filter($lines->getArrayCopy(), function ($line) use ($level) {
            return strpos($line, $level . ' ') === 0;
        }));
    }

    /** Every column ThreadObserver::created() writes on the conversation row for the audit thread. */
    private function conversationSummary(Conversation $conversation): array
    {
        $row = DB::table('conversations')->where('id', $conversation->id)->first();

        return [
            'threads_count'   => (int) $row->threads_count,
            'preview'         => $row->preview,
            'last_reply_at'   => (string) $row->last_reply_at,
            'last_reply_from' => (int) $row->last_reply_from,
            'user_updated_at' => (string) $row->user_updated_at,
            'read_by_user'    => (int) $row->read_by_user,
        ];
    }

    /**
     * Moves the conversation's history an hour or more back, so that a value
     * the observer writes for the template ("now") and the one it had before
     * fall in different seconds, and an unread conversation whose agent last
     * acted two hours ago.
     */
    private function backdate(Conversation $conversation, string $lastReplyAt): void
    {
        DB::table('threads')->where('conversation_id', $conversation->id)->update(['created_at' => now()->subHour()]);
        DB::table('conversations')->where('id', $conversation->id)->update([
            'last_reply_at'   => $lastReplyAt,
            'user_updated_at' => now()->subHours(2)->toDateTimeString(),
            'read_by_user'    => 1,
        ]);
    }

    /** After the failure the agent's retry goes through: nothing blocks it. */
    private function assertASecondSendIsAccepted(string $action, WhatsAppAccount $account, Conversation $conversation, User $user): void
    {
        Queue::fake();
        $this->flushSession();

        $again = $this->send($action, $account, $conversation, $user);

        $again->assertStatus(302);
        $this->assertFalse(session()->has('errors'), 'the retry after the failed queue was refused');
        $again->assertSessionHas('flash_success_floating', __('metawhatsapp::metawhatsapp.template_sent'));
        $this->assertSame(1, $this->auditThreads($conversation));
        Queue::assertPushed(SendWhatsAppTemplate::class, 1);
    }

    private function assertCarriesNoNumber(string $where, string $text): void
    {
        $this->assertStringNotContainsString((string) $this->lastFrom, $text, $where . ' carries the phone number');
        $this->assertStringNotContainsString(substr((string) $this->lastFrom, 2), $text, $where . ' carries the phone number');
    }

    /**
     * The refusal for a template that could not be queued names the queue,
     * not another person, and exists in the languages the module writes
     * itself (without it the assertions below would compare the key with
     * itself).
     */
    public function test_the_queue_refusal_text_exists_and_is_not_the_lock_one()
    {
        foreach (['en', 'ca', 'es', 'sk'] as $locale) {
            $text = __('metawhatsapp::metawhatsapp.template_queue_failed', [], $locale);
            $this->assertNotSame('metawhatsapp::metawhatsapp.template_queue_failed', $text, 'missing in ' . $locale);
            $this->assertNotSame(__('metawhatsapp::metawhatsapp.template_try_again', [], $locale), $text);
        }
    }

    /**
     * The job cannot be queued once the audit thread is committed. Before,
     * the thread stayed without a job: PendingTemplate counted it as pending
     * for ten minutes and the banner then called it unconfirmed, for a
     * template that was never going to be sent. Now nothing stays: no
     * thread, no job, the conversation row as it was, no push to open pages,
     * and the agent is asked to try again. One error line, ids only.
     *
     * @dataProvider actions
     */
    public function test_a_dispatch_that_throws_leaves_no_thread_and_no_job(string $action)
    {
        [$account, $conversation, $user] = $this->expiredConversation();
        $this->backdate($conversation, now()->subHour()->toDateTimeString());
        $queue  = $this->failingQueue((string) $this->lastFrom);
        $before = $this->conversationSummary($conversation);
        $pushes = 0;
        Event::listen(\App\Events\RealtimeConvNewThread::class, function () use (&$pushes) {
            $pushes++;
        });
        $lines = $this->recordLogs();

        $response = $this->send($action, $account, $conversation, $user);

        // The fake throws before it records anything, so "nothing pushed"
        // is proved by this attempt and by the retry below queuing one job.
        $this->assertSame(1, $queue->attempts, 'the template job was never queued');
        $this->assertRefusedWith($action, $response, 'template_queue_failed');
        if ($action === 'picker') {
            $response->assertRedirect($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/templates'));
        }
        $this->assertFalse(session()->has('flash_success_floating'), 'the agent was told the template was sent');
        $this->assertSame(0, $this->auditThreads($conversation), 'the audit thread stayed without its job');
        $this->assertSame(0, $pushes, 'open pages were told about a template that was not queued');
        $this->assertSame($before, $this->conversationSummary($conversation), 'the conversation row is not what it was before the template');

        $errors = $this->linesAt($lines, 'error');
        $this->assertCount(1, $errors, 'expected one error line: ' . implode("\n", $lines->getArrayCopy()));
        $this->assertStringContainsString('"conversation_id":' . $conversation->id, $errors[0]);
        $this->assertStringContainsString('QueryException', $errors[0]);
        $this->assertCarriesNoNumber('the log', implode("\n", $lines->getArrayCopy()));

        $this->assertASecondSendIsAccepted($action, $account, $conversation, $user);
    }

    /**
     * With the core's "waiting since = first unanswered customer message"
     * setting, the observer left last_reply_at alone for the template (the
     * last reply was the customer's), so it is not the newest customer
     * message's time. It must come back exactly as it was, not recomputed.
     *
     * @dataProvider actions
     */
    public function test_a_failed_dispatch_keeps_the_first_unanswered_time(string $action)
    {
        config(['app.waiting_since_as_first_unanswered_customer_message' => true]);
        [$account, $conversation, $user] = $this->expiredConversation();
        // The customer first wrote two hours ago, the message on record is an hour old.
        $this->backdate($conversation, now()->subHours(2)->toDateTimeString());
        $this->failingQueue((string) $this->lastFrom);
        $before = $this->conversationSummary($conversation);

        $response = $this->send($action, $account, $conversation, $user);

        $this->assertRefusedWith($action, $response, 'template_queue_failed');
        $this->assertSame(0, $this->auditThreads($conversation));
        $this->assertSame($before, $this->conversationSummary($conversation), 'waiting since moved');
    }

    /**
     * The customer writes between the commit and the failed push. Their
     * thread's observer already wrote the conversation row, so the values
     * read before the template are stale and are not written back: only the
     * template's count is taken back, and the customer's message stays the
     * last reply and the preview.
     *
     * @dataProvider actions
     */
    public function test_a_customer_message_that_lands_before_the_failure_is_kept(string $action)
    {
        [$account, $conversation, $user] = $this->expiredConversation();
        $this->backdate($conversation, now()->subHour()->toDateTimeString());
        $before = $this->conversationSummary($conversation);
        $this->failingQueue((string) $this->lastFrom, function () use ($conversation) {
            $thread = new Thread();
            $thread->conversation_id = $conversation->id;
            $thread->type            = Thread::TYPE_CUSTOMER;
            $thread->status          = $conversation->status;
            $thread->state           = Thread::STATE_PUBLISHED;
            $thread->body            = 'are you there?';
            $thread->source_via      = Thread::PERSON_CUSTOMER;
            $thread->source_type     = Thread::SOURCE_TYPE_API;
            $thread->customer_id     = $conversation->customer_id;
            $thread->save();
        });

        $response = $this->send($action, $account, $conversation, $user);

        $this->assertRefusedWith($action, $response, 'template_queue_failed');
        $this->assertSame(0, $this->auditThreads($conversation));
        $after = $this->conversationSummary($conversation);
        $this->assertSame($before['threads_count'] + 1, $after['threads_count'], 'the count is not the customer\'s message more than before');
        $this->assertSame('are you there?', $after['preview']);
        $this->assertSame(Conversation::PERSON_CUSTOMER, $after['last_reply_from']);
        $this->assertNotSame($before['last_reply_at'], $after['last_reply_at'], 'the customer\'s message was undone with the template');
    }

    /**
     * If the audit thread cannot be deleted either, that is logged too, ids
     * only, and the agent still gets "try again" rather than an error page.
     *
     * @dataProvider actions
     */
    public function test_a_thread_that_cannot_be_deleted_after_a_failed_dispatch_is_logged_without_the_number(string $action)
    {
        [$account, $conversation, $user] = $this->expiredConversation();
        $this->failingQueue((string) $this->lastFrom);
        $phone = (string) $this->lastFrom;
        Thread::deleting(function (Thread $thread) use ($phone) {
            $pdo = new \PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded');
            $pdo->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded'];

            throw new QueryException('delete from `threads` where `id` = ? and `body` like ?', [$thread->id, '%' . $phone . '%'], $pdo);
        });
        $lines = $this->recordLogs();

        try {
            $response = $this->send($action, $account, $conversation, $user);
        } finally {
            Thread::flushEventListeners();
        }

        $this->assertRefusedWith($action, $response, 'template_queue_failed');
        Queue::assertNotPushed(SendWhatsAppTemplate::class);

        $errors = $this->linesAt($lines, 'error');
        $this->assertCount(2, $errors, 'expected the dispatch and the delete: ' . implode("\n", $lines->getArrayCopy()));
        $thread = Thread::where('conversation_id', $conversation->id)->where('body', 'like', '[WhatsApp template]%')->first();
        $this->assertNotNull($thread);
        $this->assertStringContainsString('"thread_id":' . $thread->id, $errors[1]);
        $this->assertCarriesNoNumber('the log', implode("\n", $lines->getArrayCopy()));
    }
}
