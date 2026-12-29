<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Attachment;
use App\Conversation;
use App\Customer;
use App\Jobs\TriggerAction;
use App\Thread;
use App\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Modules\MetaWhatsApp\Jobs\ProcessInboundWebhook;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppMedia;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppMessage;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Support\ConversationCleanup;
use Modules\MetaWhatsApp\Support\OutboundRecord;
use Modules\MetaWhatsApp\Support\ReplyRecipient;
use Modules\MetaWhatsApp\Support\ServiceUsage;

/**
 * Issue #104: what stays of ours when the core deletes a conversation for
 * good.
 *
 * The core deletes the attachments, the threads and the conversation, and
 * knows nothing of meta_whatsapp_messages. The rows left behind kept the ids
 * of threads that no longer exist, and a database can hand out an id again:
 * the next reply that got one was taken for a reply already sent, and never
 * left. They also kept the customer's number.
 *
 * Every deletion here is the core's own, deleteForever() or
 * deleteConversationsForever(), and never a call to the module's class: what
 * is being tested includes that the module hears about it.
 */
class ConversationDeletedForeverTest extends TestCase
{
    use DatabaseTransactions;

    const PHONE       = '+34611222333';
    const OTHER_PHONE = '+34622333444';
    const BSUID       = 'ES.deletedforever1';

    /** What Meta's id looks like: it carries the phone number (T02). */
    const META_WAMID = 'wamid.HBgLMzQ2MTEyMjIzMzMVAgARGBI5QTdBRkY0';

    const ACCEPTED = ['ok' => true, 'wamid' => self::META_WAMID, 'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false, 'ambiguous' => false];

    const LINKS_AND_IDENTITY = ['conversation_id', 'thread_id', 'attachment_id', 'send_key', 'contact_phone', 'contact_user_id'];

    // -----------------------------------------------------------------
    // Fixtures
    // -----------------------------------------------------------------

    private function customer(array $phones = [self::PHONE]): Customer
    {
        $customer = new Customer();
        $customer->first_name = 'Deleted forever';
        $customer->save();
        foreach ($phones as $phone) {
            \App\CustomerChannel::create($customer->id, WhatsAppAccount::CHANNEL, $phone);
        }

        return $customer;
    }

    private function conversation(WhatsAppAccount $account, Customer $customer, array $overrides = []): Conversation
    {
        $conversation = new Conversation();
        $conversation->type           = $overrides['type'] ?? Conversation::TYPE_CHAT;
        $conversation->state          = Conversation::STATE_PUBLISHED;
        $conversation->subject        = 'PHPUnit';
        $conversation->mailbox_id     = $account->mailbox_id;
        $conversation->customer_id    = $customer->id;
        $conversation->customer_email = '';
        $conversation->status         = Conversation::STATUS_ACTIVE;
        $conversation->source_via     = Conversation::PERSON_CUSTOMER;
        $conversation->source_type    = Conversation::SOURCE_TYPE_API;
        $conversation->preview        = 'x';
        $conversation->channel        = array_key_exists('channel', $overrides) ? $overrides['channel'] : WhatsAppAccount::CHANNEL;
        if (isset($overrides['id'])) {
            $conversation->id = $overrides['id'];
        }
        $conversation->updateFolder();
        $conversation->save();

        return $conversation;
    }

    private function thread(Conversation $conversation, int $type): Thread
    {
        $fromCustomer = $type === Thread::TYPE_CUSTOMER;

        $thread = new Thread();
        $thread->conversation_id = $conversation->id;
        $thread->user_id         = $fromCustomer ? null : 1;
        $thread->type            = $type;
        $thread->status          = $conversation->status;
        $thread->state           = Thread::STATE_PUBLISHED;
        $thread->body            = '<p>a message</p>';
        $thread->source_via      = $fromCustomer ? Thread::PERSON_CUSTOMER : Thread::PERSON_USER;
        $thread->source_type     = $fromCustomer ? Thread::SOURCE_TYPE_API : Thread::SOURCE_TYPE_WEB;
        $thread->customer_id     = $conversation->customer_id;
        if ($fromCustomer) {
            $thread->created_by_customer_id = $conversation->customer_id;
        } else {
            $thread->created_by_user_id = 1;
        }
        $thread->save();

        // Older than any reply a test writes next, so the core orders it first.
        Thread::where('id', $thread->id)->update(['created_at' => now()->subMinutes(30)]);

        return $thread;
    }

    private function inboundRow(WhatsAppAccount $account, Conversation $conversation, array $overrides = []): WhatsAppMessage
    {
        return WhatsAppMessage::create($overrides + [
            'wamid'           => 'wamid.in.' . uniqid(),
            'account_id'      => $account->id,
            'conversation_id' => $conversation->id,
            'thread_id'       => $this->thread($conversation, Thread::TYPE_CUSTOMER)->id,
            'contact_phone'   => self::PHONE,
            'contact_user_id' => self::BSUID,
            'direction'       => WhatsAppMessage::DIRECTION_INBOUND,
            'status'          => WhatsAppMessage::STATUS_RECEIVED,
        ]);
    }

    /** The row of a reply, or of one of its files, Meta accepted: written as the jobs write it. */
    private function sentRow(WhatsAppAccount $account, Thread $thread, ?int $attachmentId = null): WhatsAppMessage
    {
        $row = OutboundRecord::begin($account->id, $thread, self::PHONE, WhatsAppMessage::CATEGORY_SERVICE, $attachmentId);
        $this->assertNotNull($row, 'the fixture could not write the outbound row');
        OutboundRecord::sent($row, 'wamid.out.' . uniqid());

        return $row->fresh();
    }

    private function fileOn(?Thread $thread, ?int $uploaderId = null): Attachment
    {
        $attachment = Attachment::create('photo.jpg', 'image/jpeg', Attachment::typeNameToInt('image'), 'fake-bytes', '', false, $thread ? $thread->id : null, $uploaderId);
        if ($thread) {
            $thread->has_attachments = true;
            $thread->save();
        }

        return $attachment;
    }

    /** The next row of the model takes this id, as a database that reuses ids would give it. */
    private function nextIdOf(string $model, int $id, ?callable $only = null): void
    {
        $used = false;
        $model::creating(function ($row) use ($id, $only, &$used) {
            if (!$used && (!$only || $only($row))) {
                $used    = true;
                $row->id = $id;
            }
        });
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

    private function moduleErrors(\ArrayObject $lines): array
    {
        return array_values(array_filter($lines->getArrayCopy(), function ($line) {
            return strpos($line, 'error ') === 0 && strpos($line, '[MetaWhatsApp]') !== false;
        }));
    }

    /**
     * Which of the module's two blocks the core's conversation page gets.
     * By their ids and not by the whole output: other modules print there too.
     */
    private function clockAndBanner(Conversation $conversation): array
    {
        ob_start();
        try {
            \Eventy::action('conversation.after_subject', $conversation, $conversation->mailbox);
            \Eventy::action('conversation.after_subject_block', $conversation, $conversation->mailbox);
        } finally {
            $html = ob_get_clean();
        }

        return array_values(array_filter(['metawhatsapp-window-clock-wrapper', 'metawhatsapp-window-banner'], function ($id) use ($html) {
            return strpos($html, 'id="' . $id . '"') !== false;
        }));
    }

    /**
     * The agent replies through the core's own endpoint, the core queues
     * TriggerAction, and the job runs as a worker would run it: the path of
     * ReplyHookEventReplyOnlyTest.
     *
     * @return array [the reply, the send jobs our hook queued for it]
     */
    private function replyOverHttp(Conversation $conversation, string $body, ?Attachment $attachment = null, ?User $agent = null): array
    {
        $payload = [
            'action'          => 'send_reply',
            'conversation_id' => $conversation->id,
            'mailbox_id'      => $conversation->mailbox_id,
            'body'            => '<p>' . $body . '</p>',
            'status'          => Conversation::STATUS_ACTIVE,
        ];
        if ($attachment) {
            $payload['attachments_all'] = $payload['attachments'] = [\Helper::encrypt($attachment->id)];
        }

        $response = $this->actingAs($agent ?: $this->makeAdminUser())
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post($this->url('/conversation/ajax'), $payload);
        $json = json_decode($response->getContent(), true);
        $this->assertSame('success', $json['status'] ?? null, 'the core did not take the reply: ' . substr($response->getContent(), 0, 300));

        $reply = Thread::where('conversation_id', $conversation->id)->where('type', Thread::TYPE_MESSAGE)->where('body', '<p>' . $body . '</p>')->first();
        $this->assertNotNull($reply, 'the reply was not saved');

        $triggers = Queue::pushed(TriggerAction::class, function ($job) {
            return $job->action === 'chat_conversation.send_reply';
        });
        $this->assertCount(1, $triggers, 'the core did not queue the reply hook exactly once');
        unserialize(serialize(clone $triggers->first()))->handle();

        return [$reply, Queue::pushed(SendWhatsAppMessage::class)->merge(Queue::pushed(SendWhatsAppMedia::class))->values()->all()];
    }

    private function property($job, string $name)
    {
        $property = new \ReflectionProperty($job, $name);
        $property->setAccessible(true);

        return $property->getValue($job);
    }

    private function assertRetired(int $rowId, string $which): void
    {
        $row = WhatsAppMessage::find($rowId);
        $this->assertNotNull($row, $which . ' was deleted: the monthly figure and the deduplication need the row');

        $left = array_filter($row->getAttributes(), function ($value, $column) {
            return in_array($column, self::LINKS_AND_IDENTITY, true) && $value !== null;
        }, ARRAY_FILTER_USE_BOTH);
        $this->assertSame([], $left, $which . ' kept a link to the deleted conversation or the customer\'s identity');
        $this->assertStringStartsWith(WhatsAppMessage::ERASED_PREFIX, $row->wamid, $which . ' kept a readable message id');
    }

    // -----------------------------------------------------------------
    // What is left
    // -----------------------------------------------------------------

    public function test_a_conversation_deleted_for_good_leaves_no_row_with_its_threads_or_identity()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->conversation($account, $this->customer());

        $inbound = $this->inboundRow($account, $conversation);
        $sent    = $this->sentRow($account, $this->thread($conversation, Thread::TYPE_MESSAGE));

        $withFile = $this->thread($conversation, Thread::TYPE_MESSAGE);
        $file     = $this->sentRow($account, $withFile, $this->fileOn($withFile)->id);

        $refused = $this->thread($conversation, Thread::TYPE_MESSAGE);
        $failed  = WhatsAppMessage::create([
            'wamid'           => 'failed-thread-' . $refused->id,
            'account_id'      => $account->id,
            'conversation_id' => $conversation->id,
            'thread_id'       => $refused->id,
            'contact_phone'   => self::PHONE,
            'direction'       => WhatsAppMessage::DIRECTION_OUTBOUND,
            'status'          => WhatsAppMessage::STATUS_FAILED,
        ]);

        $conversation->deleteForever();

        $this->assertNull(Conversation::find($conversation->id), 'the core did not delete the conversation');
        $this->assertRetired($inbound->id, 'the inbound row');
        $this->assertRetired($sent->id, 'the sent row');
        $this->assertRetired($file->id, 'the file\'s row');
        $this->assertRetired($failed->id, 'the failed row');
    }

    public function test_a_row_that_never_had_a_conversation_is_left_alone()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->conversation($account, $this->customer());
        $this->inboundRow($account, $conversation);
        $unfiled = $this->inboundRow($account, $conversation, ['conversation_id' => null, 'thread_id' => null, 'contact_phone' => null]);

        $conversation->deleteForever();

        $this->assertSame(self::BSUID, $unfiled->fresh()->contact_user_id, 'a row of no conversation lost its identity');
        $this->assertSame($unfiled->wamid, $unfiled->fresh()->wamid);
    }

    // -----------------------------------------------------------------
    // Ids the database hands out again
    // -----------------------------------------------------------------

    public function test_a_reply_on_a_reused_thread_id_is_sent()
    {
        Queue::fake();
        $account  = $this->createTestAccount();
        $customer = $this->customer();
        $old      = $this->conversation($account, $customer);
        $oldReply = $this->thread($old, Thread::TYPE_MESSAGE);
        $this->sentRow($account, $oldReply);
        $old->deleteForever();

        $conversation = $this->conversation($account, $customer);
        $this->inboundRow($account, $conversation);
        $this->nextIdOf(Thread::class, $oldReply->id, function ($thread) {
            return $thread->type == Thread::TYPE_MESSAGE;
        });
        [$reply, $jobs] = $this->replyOverHttp($conversation, 'a new reply');

        $this->assertSame((int) $oldReply->id, (int) $reply->id, 'the id was not reused, so this tests nothing');
        $this->assertCount(1, $jobs, 'the new reply was taken for the deleted one and never queued');

        $client = \Mockery::mock(\Modules\MetaWhatsApp\Services\WhatsAppApiClient::class);
        $client->shouldReceive('sendText')->once()->andReturn(self::ACCEPTED);
        $client->shouldReceive('markAsRead')->andReturn(['ok' => true, 'http_status' => 200]);
        $job = \Mockery::mock(SendWhatsAppMessage::class, [$account->id, $reply->id, $this->property($jobs[0], 'toPhone')])
            ->makePartial()->shouldAllowMockingProtectedMethods();
        $job->shouldReceive('apiClient')->andReturn($client);
        $job->handle();

        $this->assertSame(
            WhatsAppMessage::STATUS_SENT,
            WhatsAppMessage::where('thread_id', $reply->id)->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)->value('status')
        );
    }

    public function test_a_file_on_a_reused_thread_and_attachment_id_is_sent()
    {
        Queue::fake();
        $account  = $this->createTestAccount();
        $customer = $this->customer();
        $old      = $this->conversation($account, $customer);
        $oldReply = $this->thread($old, Thread::TYPE_MESSAGE);
        $oldFile  = $this->fileOn($oldReply);
        $this->sentRow($account, $oldReply, $oldFile->id);
        $old->deleteForever();

        $conversation = $this->conversation($account, $customer);
        $this->inboundRow($account, $conversation);
        $agent = $this->makeAdminUser();
        $this->nextIdOf(Attachment::class, $oldFile->id);
        $file = $this->fileOn(null, $agent->id);
        $this->assertSame((int) $oldFile->id, (int) $file->id, 'the attachment id was not reused, so this tests nothing');
        $this->nextIdOf(Thread::class, $oldReply->id, function ($thread) {
            return $thread->type == Thread::TYPE_MESSAGE;
        });
        [$reply, $jobs] = $this->replyOverHttp($conversation, 'with a file', $file, $agent);

        $this->assertSame((int) $oldReply->id, (int) $reply->id, 'the thread id was not reused, so this tests nothing');
        $files = array_values(array_filter($jobs, function ($job) {
            return $job instanceof SendWhatsAppMedia;
        }));
        $this->assertCount(1, $files, 'the new file was taken for the deleted one and never queued');
        $this->assertSame((int) $file->id, (int) $this->property($files[0], 'attachmentId'));
    }

    /** An e-mail conversation in the channel's mailbox, which can hold both. */
    public function test_an_email_conversation_with_a_reused_id_shows_no_clock_or_banner()
    {
        $account  = $this->createTestAccount();
        $customer = $this->customer();
        $old      = $this->conversation($account, $customer);
        $row      = $this->inboundRow($account, $old);
        // Outside the window, so that the banner would show as well.
        WhatsAppMessage::where('id', $row->id)->update(['created_at' => now()->subDays(3)]);
        $this->assertCount(2, $this->clockAndBanner($old), 'the page of a WhatsApp conversation shows neither, so this tests nothing');
        $old->deleteForever();

        $email = $this->conversation($account, $customer, ['id' => $old->id, 'type' => Conversation::TYPE_EMAIL, 'channel' => null]);

        $this->assertSame((int) $old->id, (int) $email->id, 'the id was not reused, so this tests nothing');
        $this->assertSame([], $this->clockAndBanner($email), 'an e-mail conversation got the deleted WhatsApp one\'s clock or banner');
    }

    // -----------------------------------------------------------------
    // Merged conversations
    // -----------------------------------------------------------------

    public function test_rows_of_threads_that_survived_a_merge_keep_their_data()
    {
        $account  = $this->createTestAccount();
        $customer = $this->customer();
        $kept     = $this->conversation($account, $customer);
        $keptRow  = $this->inboundRow($account, $kept);
        $absorbed = $this->conversation($account, $customer);
        $moved    = $this->inboundRow($account, $absorbed);
        $movedOut = $this->sentRow($account, $this->thread($absorbed, Thread::TYPE_MESSAGE));

        $kept->mergeConversations($absorbed->fresh(), $this->makeAdminUser());
        $this->assertSame((int) $kept->id, (int) Thread::find($moved->thread_id)->conversation_id, 'the core did not move the thread, so this tests nothing');
        $before = ReplyRecipient::choose($kept->fresh(), $customer->id);
        $this->assertNotNull($before['to']);

        $absorbed->fresh()->deleteForever();

        foreach ([$moved, $movedOut] as $row) {
            $fresh = $row->fresh();
            $this->assertNull($fresh->conversation_id, 'the row still names the deleted conversation');
            foreach (['thread_id', 'contact_phone', 'contact_user_id', 'send_key', 'wamid'] as $column) {
                $this->assertSame($row->$column, $fresh->$column, 'a thread that is still there lost its row\'s ' . $column);
            }
        }
        $this->assertSame($before, ReplyRecipient::choose($kept->fresh(), $customer->id), 'the reply of the surviving conversation changed its recipient');

        $kept->fresh()->deleteForever();

        $this->assertRetired($keptRow->id, 'the row of the surviving conversation');
        $this->assertRetired($moved->id, 'the inbound row that came with the merge');
        $this->assertRetired($movedOut->id, 'the sent row that came with the merge');
    }

    public static function keptFirstOrLast(): array
    {
        return [
            'the surviving one first'       => [true, 0],
            'the absorbed one first'        => [false, 0],
            'in two chunks, survivor first' => [true, ConversationCleanup::CHUNK],
            'in two chunks, absorbed first' => [false, ConversationCleanup::CHUNK],
        ];
    }

    /** @dataProvider keptFirstOrLast */
    public function test_a_merged_pair_deleted_together_leaves_nothing(bool $keptFirst, int $between)
    {
        $account  = $this->createTestAccount();
        $customer = $this->customer();
        $kept     = $this->conversation($account, $customer);
        $keptRow  = $this->inboundRow($account, $kept);
        $absorbed = $this->conversation($account, $customer);
        $moved    = $this->inboundRow($account, $absorbed);
        $kept->mergeConversations($absorbed->fresh(), $this->makeAdminUser());

        // Ids of no conversation, only to push the two into different chunks.
        $filler = $between ? range(4000000001, 4000000000 + $between) : [];
        Conversation::deleteConversationsForever($keptFirst
            ? array_merge([$kept->id], $filler, [$absorbed->id])
            : array_merge([$absorbed->id], $filler, [$kept->id]));

        $this->assertRetired($keptRow->id, 'the row of the surviving conversation');
        $this->assertRetired($moved->id, 'the row that came with the merge');
    }

    // -----------------------------------------------------------------
    // What has to survive, and what arrives late
    // -----------------------------------------------------------------

    public function test_the_usage_figure_and_the_deduplication_survive()
    {
        $account = $this->createTestAccount();
        $payload = $this->inboundPayload($account, self::META_WAMID, '34611222333', 'hola');
        (new ProcessInboundWebhook($account->id, $payload))->handle();
        $conversation = Conversation::find(WhatsAppMessage::where('wamid', self::META_WAMID)->value('conversation_id'));
        $this->sentRow($account, $this->thread($conversation, Thread::TYPE_MESSAGE));
        $this->assertSame(1, ServiceUsage::sentThisMonth($account));

        $conversation->deleteForever();

        $this->assertSame(1, ServiceUsage::sentThisMonth($account), 'the deletion changed what Meta bills this month');

        $before = [Customer::count(), Conversation::count(), WhatsAppMessage::count()];
        (new ProcessInboundWebhook($account->id, $payload))->handle();
        $this->assertSame($before, [Customer::count(), Conversation::count(), WhatsAppMessage::count()], 'a redelivery brought the deleted conversation back');
    }

    public function test_an_answer_after_the_deletion_stores_no_readable_id()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->conversation($account, $this->customer());
        $row          = OutboundRecord::begin($account->id, $this->thread($conversation, Thread::TYPE_MESSAGE), self::PHONE, WhatsAppMessage::CATEGORY_SERVICE);

        $conversation->deleteForever();
        OutboundRecord::sent($row, self::META_WAMID);

        $this->assertRetired($row->id, 'the row of a send that was in flight');
        $this->assertSame(WhatsAppMessage::STATUS_SENT, WhatsAppMessage::where('id', $row->id)->value('status'));
    }

    public static function cleanedByTheErasureScreen(): array
    {
        return [
            'as it was sent'                                  => [false, false],
            'already cleaned by the erasure screen'           => [true, false],
            'a file, as it was sent'                          => [false, true],
            'a file, already cleaned by the erasure screen'   => [true, true],
        ];
    }

    /** @dataProvider cleanedByTheErasureScreen */
    public function test_a_status_naming_an_old_send_does_not_claim_a_retired_row(bool $erasedFirst, bool $aFile)
    {
        $account      = $this->createTestAccount();
        $conversation = $this->conversation($account, $this->customer());
        $reply        = $this->thread($conversation, Thread::TYPE_MESSAGE);
        $fileId       = $aFile ? (int) $this->fileOn($reply)->id : null;
        $row          = OutboundRecord::begin($account->id, $reply, self::PHONE, WhatsAppMessage::CATEGORY_SERVICE, $fileId);
        $callback     = $row->wamid;
        if ($erasedFirst) {
            WhatsAppMessage::where('id', $row->id)->update(['wamid' => WhatsAppMessage::erasedWamid($callback), 'contact_phone' => null]);
        }

        $conversation->deleteForever();

        $claimed = OutboundRecord::claimForStatus($account->id, $callback, self::META_WAMID);
        $this->assertNull(
            $claimed ? $claimed->id : null,
            'the status of a send on a reused thread id would settle the deleted conversation\'s row'
        );
    }

    // -----------------------------------------------------------------
    // Failures
    // -----------------------------------------------------------------

    public function test_a_cleanup_that_fails_does_not_stop_the_deletion()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->conversation($account, $this->customer());
        $this->inboundRow($account, $conversation);
        \Event::listen(QueryExecuted::class, function (QueryExecuted $query) {
            if (stripos($query->sql, 'update') === 0 && strpos($query->sql, 'meta_whatsapp_messages') !== false) {
                $pdo = new \PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded');
                $pdo->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded'];
                throw new \Illuminate\Database\QueryException($query->sql, array_merge($query->bindings, [self::PHONE, self::BSUID]), $pdo);
            }
        });
        $logs = $this->recordLogs();

        $conversation->deleteForever();

        $this->assertNull(Conversation::find($conversation->id), 'our failure stopped the core\'s deletion');
        $errors = $this->moduleErrors($logs);
        $this->assertCount(1, $errors, 'the failure was not logged exactly once');
        $this->assertStringNotContainsString('611222333', $errors[0]);
        $this->assertStringNotContainsString(self::BSUID, $errors[0]);
    }

    /**
     * The core deletes with no transaction and fires no hook when it ends, so
     * the cleanup cannot wait for it. This is what a deletion that breaks
     * after it leaves: a conversation that can be deleted again and, if
     * somebody keeps it instead, that never answers the wrong person.
     */
    public function test_a_deletion_that_fails_after_the_cleanup_can_be_finished()
    {
        Queue::fake();
        $account = $this->createTestAccount();
        // Two numbers on the card: only the number held says which one wrote.
        $conversation = $this->conversation($account, $this->customer([self::OTHER_PHONE, self::PHONE]));
        Conversation::where('id', $conversation->id)->update(['channel_id' => self::PHONE]);
        $row    = $this->inboundRow($account, $conversation);
        $broken = false;
        \Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$broken) {
            // The core's first query after the attachments, before the threads.
            if (!$broken && stripos($query->sql, 'select') === 0 && strpos($query->sql, 'conversation_folder') !== false) {
                $broken = true;
                throw new \RuntimeException('the core broke half way');
            }
        });

        try {
            $conversation->deleteForever();
            $this->fail('the deletion did not break, so this tests nothing');
        } catch (\RuntimeException $e) {
            $this->assertSame('the core broke half way', $e->getMessage());
        }

        $conversation = Conversation::find($conversation->id);
        $this->assertNotNull($conversation);
        $this->assertNotNull(Thread::find($row->thread_id), 'the core went past the threads, so this tests another case');
        $this->assertRetired($row->id, 'the row of the half-deleted conversation');
        $this->assertSame([], $this->clockAndBanner($conversation));

        [, $jobs] = $this->replyOverHttp($conversation, 'still here');
        $this->assertCount(1, $jobs);
        $this->assertSame(self::PHONE, $this->property($jobs[0], 'toPhone'), 'the reply left for another number');

        $logs = $this->recordLogs();
        $conversation->deleteForever();
        $this->assertNull(Conversation::find($conversation->id), 'the second deletion did not finish the job');
        $this->assertSame([], $this->moduleErrors($logs));
    }
}
