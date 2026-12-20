<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Conversation;
use App\Customer;
use App\Thread;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Jobs\ProcessInboundWebhook;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Support\AccountEventLog;
use Modules\MetaWhatsApp\Support\ErrorRecord;

/**
 * Issue #102. A failed status from Meta used to write its error code to the
 * message row first, before the failure line, the error record and the
 * agent's note. When that one write failed on every attempt, the agent was
 * never told: the exception left the job before the note, and every retry
 * stopped at the same place.
 *
 * Now the code is stored last, through its own update query, and a database
 * error there is logged once and goes no further: the stored code only feeds
 * the health panel and the next comparison, which is worth far less than
 * the note. The row itself is left untouched, so the later save of
 * failure_noted_at does not carry error_code again and fail a second time.
 */
class DeliveryFailureOrderTest extends TestCase
{
    use DatabaseTransactions;

    private const WAMID = 'wamid.HBgLMzQ2MTEyMjIzMzMVAgARGBI1MDJGRkE5';

    private const PHONE = '+34611222333';

    /** Records left by other tests are not this test's: it counts past them. */
    private $lastRecordBefore = 0;

    protected function setUp(): void
    {
        parent::setUp();
        ErrorRecord::setEnabled(true);
        \Option::set(AccountEventLog::OPTION_ENABLED, '');
        $this->lastRecordBefore = (int) \Spatie\Activitylog\Models\Activity::max('id');
    }

    public function test_a_failure_whose_code_cannot_be_stored_still_reaches_the_agent_once()
    {
        $account = $this->createTestAccount();
        [$conversation, $thread] = $this->sentReply($account);

        $this->failEveryErrorCodeUpdate();

        \Log::spy();
        $errors = [];

        (new ProcessInboundWebhook($account->id, $this->failedStatus($account, '190')))->handle();

        \Log::shouldHaveReceived('error')->withArgs(function ($message, $context = []) use (&$errors) {
            $errors[] = [$message, $context];

            return true;
        });

        $this->assertCount(1, $this->records(), 'the error record was not written');
        $this->assertSame('190', $this->records()[0]->properties['code']);
        $this->assertSame($conversation->number, $this->records()[0]->properties['conversation']);

        $failureLines = array_filter($errors, function ($line) {
            return strpos($line[0], 'Access token rejected by Meta (190)') !== false;
        });
        $this->assertCount(1, $failureLines, 'the failure line was not written once');

        $persistence = array_values(array_filter($errors, function ($line) {
            return strpos($line[0], 'could not store the error code') !== false;
        }));
        $this->assertCount(1, $persistence, 'the failed write of the code was not logged exactly once');
        $this->assertStringContainsString('QueryException', (string) ($persistence[0][1]['error'] ?? ''));

        foreach ($errors as [$message, $context]) {
            $line = $message . ' ' . json_encode($context);
            $this->assertStringNotContainsString(self::WAMID, $line, 'a log line carries the raw message ID');
            $this->assertStringNotContainsString(ltrim(self::PHONE, '+'), $line, 'a log line carries the phone number');
        }

        $this->assertSame(1, $this->failureNotes($conversation), 'the agent was not told');
        $this->assertNotNull(
            WhatsAppMessage::where('wamid', self::WAMID)->value('failure_noted_at'),
            'failure_noted_at was not stored, so a redelivery would write the note again'
        );

        // Meta redelivers webhooks: the second one finds the failure noted.
        (new ProcessInboundWebhook($account->id, $this->failedStatus($account, '190')))->handle();

        $this->assertSame(1, $this->failureNotes($conversation), 'a redelivered webhook wrote a second note');
        $this->assertCount(1, $this->records(), 'a redelivered webhook wrote a second error record');
    }

    /**
     * Every UPDATE naming error_code throws the way MySQL would, with the
     * row's identifiers in its bindings; every other write goes through.
     * The listener runs after the statement, which is the same for this
     * test: what it measures is what the code does with the exception.
     */
    private function failEveryErrorCodeUpdate(): void
    {
        \Event::listen(QueryExecuted::class, function (QueryExecuted $query) {
            if (stripos($query->sql, 'update') !== 0 || strpos($query->sql, 'error_code') === false) {
                return;
            }

            $pdo = new \PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded');
            $pdo->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded'];

            throw new QueryException($query->sql, array_merge($query->bindings, [self::WAMID, self::PHONE]), $pdo);
        });
    }

    private function sentReply(WhatsAppAccount $account): array
    {
        $customer = new Customer();
        $customer->first_name = 'Order test';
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
        $thread->body               = '<p>hola</p>';
        $thread->source_via         = Thread::PERSON_USER;
        $thread->source_type        = Thread::SOURCE_TYPE_WEB;
        $thread->customer_id        = $customer->id;
        $thread->created_by_user_id = 1;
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

        return [$conversation->fresh(), $thread];
    }

    private function failedStatus(WhatsAppAccount $account, string $code): array
    {
        return [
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
                            'id'           => self::WAMID,
                            'status'       => 'failed',
                            'timestamp'    => (string) time(),
                            'recipient_id' => ltrim(self::PHONE, '+'),
                            'errors'       => [[
                                'code'       => (int) $code,
                                'title'      => 'Title ' . $code,
                                'error_data' => ['details' => 'Details ' . $code],
                            ]],
                        ]],
                    ],
                    'field' => 'messages',
                ]],
            ]],
        ];
    }

    private function records()
    {
        return \Spatie\Activitylog\Models\Activity::where('log_name', ErrorRecord::LOG_NAME)
            ->where('id', '>', $this->lastRecordBefore)
            ->orderBy('id')
            ->get();
    }

    private function failureNotes(Conversation $conversation): int
    {
        return Thread::where('conversation_id', $conversation->id)
            ->where('type', Thread::TYPE_NOTE)
            ->where('body', 'like', '%[WhatsApp delivery failed]%')
            ->count();
    }
}
