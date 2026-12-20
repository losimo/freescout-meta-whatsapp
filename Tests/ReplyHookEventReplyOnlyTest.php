<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Attachment;
use App\Conversation;
use App\Customer;
use App\Jobs\TriggerAction;
use App\Thread;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppMedia;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppMessage;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Support\ChannelTeardown;
use Modules\MetaWhatsApp\Support\OutboundGuard;

/**
 * Issue #89: the reply hook sends the reply of the event, and only that one.
 *
 * The core hands `chat_conversation.send_reply` every customer and message
 * thread of the conversation, newest first, minus the ones newer than the
 * event's own reply (app/Listeners/SendReplyToCustomer.php:41-61, read on
 * 1.8.252, 1.8.253 and core master). The hook used to dispatch any published
 * reply in that list without an outbound row, so every way a reply can end
 * up without a row (a channel deleted and created again, a refusal that
 * writes no row, an import, a conversation moved in from another channel)
 * turned the next reply into a resend of the agent's history.
 *
 * Every test here goes through the real path, because a test that calls the
 * hook with a hand-built list proves nothing about the list the core builds:
 * the agent replies over HTTP to the core's own endpoint, the core's
 * listener runs and queues App\Jobs\TriggerAction, the job goes through
 * serialize() and unserialize() as a real queue would put it, and handle()
 * fires the hook. What is counted afterwards is which of our send jobs were
 * queued and for which thread.
 */
class ReplyHookEventReplyOnlyTest extends TestCase
{
    use DatabaseTransactions;

    const PHONE       = '+34611222333';
    const OTHER_PHONE = '+34622333444';

    /** A channel number no installed module uses. */
    const FOREIGN_CHANNEL = 120;

    /** @var int */
    private $minutesAgo = 60;

    // -----------------------------------------------------------------
    // Fixtures
    // -----------------------------------------------------------------

    private function agent(): User
    {
        return factory(User::class)->create(['role' => User::ROLE_ADMIN]);
    }

    private function customer(array $phones): Customer
    {
        $customer = new Customer();
        $customer->first_name = 'Reply hook';
        $customer->save();
        // CustomerChannel::create() and not addChannel(): before 1.8.253 the
        // latter replaced the customer's row, so a second number never stuck.
        foreach ($phones as $phone) {
            \App\CustomerChannel::create($customer->id, WhatsAppAccount::CHANNEL, $phone);
        }

        return $customer;
    }

    private function conversation(WhatsAppAccount $account, Customer $customer, ?int $channel = WhatsAppAccount::CHANNEL): Conversation
    {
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
        $conversation->channel        = $channel;
        $conversation->updateFolder();
        $conversation->save();

        return $conversation;
    }

    /** An earlier agent reply, older than anything the test writes next. */
    private function earlierReply(Conversation $conversation, string $body, bool $imported = false): Thread
    {
        $thread = new Thread();
        $thread->conversation_id    = $conversation->id;
        $thread->user_id            = 1;
        $thread->type               = Thread::TYPE_MESSAGE;
        $thread->status             = $conversation->status;
        $thread->state              = Thread::STATE_PUBLISHED;
        $thread->body               = '<p>' . $body . '</p>';
        $thread->source_via         = Thread::PERSON_USER;
        $thread->source_type        = Thread::SOURCE_TYPE_WEB;
        $thread->customer_id        = $conversation->customer_id;
        $thread->created_by_user_id = 1;
        $thread->imported           = $imported;
        $thread->save();

        $this->age($thread);

        return $thread;
    }

    /** A customer message, with the inbound row of ours that goes with it. */
    private function customerWrites(WhatsAppAccount $account, Conversation $conversation, string $phone): Thread
    {
        $thread = new Thread();
        $thread->conversation_id = $conversation->id;
        $thread->type            = Thread::TYPE_CUSTOMER;
        $thread->status          = $conversation->status;
        $thread->state           = Thread::STATE_PUBLISHED;
        $thread->body            = 'a question';
        $thread->source_via      = Thread::PERSON_CUSTOMER;
        $thread->source_type     = Thread::SOURCE_TYPE_API;
        $thread->customer_id     = $conversation->customer_id;
        $thread->created_by_customer_id = $conversation->customer_id;
        $thread->save();

        $this->age($thread);

        WhatsAppMessage::create([
            'wamid'           => 'wamid.in.' . uniqid(),
            'account_id'      => $account->id,
            'conversation_id' => $conversation->id,
            'thread_id'       => $thread->id,
            'contact_phone'   => $phone,
            'direction'       => WhatsAppMessage::DIRECTION_INBOUND,
            'status'          => WhatsAppMessage::STATUS_RECEIVED,
        ]);

        return $thread;
    }

    /** The row a reply leaves once it has gone out. */
    private function sentRow(WhatsAppAccount $account, Thread $thread, ?int $attachmentId = null): void
    {
        WhatsAppMessage::create([
            'wamid'           => 'wamid.out.' . uniqid(),
            'account_id'      => $account->id,
            'conversation_id' => $thread->conversation_id,
            'thread_id'       => $thread->id,
            'attachment_id'   => $attachmentId,
            'contact_phone'   => self::PHONE,
            'direction'       => WhatsAppMessage::DIRECTION_OUTBOUND,
            'category'        => WhatsAppMessage::CATEGORY_SERVICE,
            'status'          => WhatsAppMessage::STATUS_SENT,
        ]);
    }

    /**
     * A file without a thread stands for one the agent has just uploaded in
     * the editor, so it carries the uploader: from FreeScout 1.8.255 the core
     * binds a thread-less file to a reply only when the replying user uploaded
     * it (ConversationsController, GHSA-ghx7-crh4-qqgr), as its own upload
     * route always records.
     */
    private function fileOn(?Thread $thread, string $name = 'photo.jpg', ?int $uploaderId = null): Attachment
    {
        $attachment = Attachment::create(
            $name,
            'image/jpeg',
            Attachment::typeNameToInt('image'),
            'fake-bytes',
            '',
            false,
            $thread ? $thread->id : null,
            $uploaderId
        );

        if ($thread) {
            $thread->has_attachments = true;
            $thread->save();
        }

        return $attachment;
    }

    /** Pushes created_at back, so the core orders the thread before anything written later. */
    private function age(Thread $thread): void
    {
        Thread::where('id', $thread->id)->update(['created_at' => now()->subMinutes($this->minutesAgo--)]);
    }

    /** A second channel on the mailbox the first one used. */
    private function accountOnMailbox(int $mailboxId): WhatsAppAccount
    {
        $account = new WhatsAppAccount();
        $account->name                 = 'PHPUnit WhatsApp again';
        $account->phone_number         = '+34600999888';
        $account->phone_number_id      = 'test' . mt_rand(100000000, 999999999);
        $account->waba_id              = 'test-waba';
        $account->verify_token         = bin2hex(random_bytes(32));
        $account->mailbox_id           = $mailboxId;
        $account->auto_created_mailbox = true;
        $account->access_token         = encrypt(self::TEST_ACCESS_TOKEN);
        $account->app_secret           = encrypt(self::TEST_APP_SECRET);
        $account->is_active            = true;
        $account->save();

        return $account;
    }

    // -----------------------------------------------------------------
    // The real path
    // -----------------------------------------------------------------

    /**
     * The agent replies through the core's own endpoint, the core's listener
     * queues TriggerAction, and the job runs the way a worker would run it.
     *
     * @return array [the reply the agent just wrote, [[job class, thread id], ...] queued by our hook]
     */
    private function replyOverHttp(User $agent, Conversation $conversation, string $body, array $attachments = [], ?string $workerLocale = null, ?callable $beforeWorker = null): array
    {
        $triggersBefore = $this->hashes(Queue::pushed(TriggerAction::class));

        $payload = [
            'action'          => 'send_reply',
            'conversation_id' => $conversation->id,
            'mailbox_id'      => $conversation->mailbox_id,
            'body'            => '<p>' . $body . '</p>',
            'status'          => Conversation::STATUS_ACTIVE,
        ];
        if ($attachments) {
            $ids = array_map(function (Attachment $attachment) {
                return \Helper::encrypt($attachment->id);
            }, $attachments);
            $payload['attachments_all'] = $ids;
            $payload['attachments']     = $ids;
        }

        $response = $this->actingAs($agent)
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post($this->url('/conversation/ajax'), $payload);

        $json = json_decode($response->getContent(), true);
        $this->assertSame(
            'success',
            $json['status'] ?? null,
            'the core did not take the reply: ' . substr($response->getContent(), 0, 300)
        );

        $reply = Thread::where('conversation_id', $conversation->id)
            ->where('type', Thread::TYPE_MESSAGE)
            ->orderByDesc('id')
            ->first();
        $this->assertSame('<p>' . $body . '</p>', $reply->body, 'the newest reply is not the one just written');

        $triggers = Queue::pushed(TriggerAction::class, function ($job) use ($triggersBefore) {
            return $job->action === 'chat_conversation.send_reply'
                && !in_array(spl_object_hash($job), $triggersBefore, true);
        })->values();
        $this->assertCount(1, $triggers, 'the core did not queue the reply hook exactly once for this reply');

        $sendsBefore = $this->hashes($this->sendJobs());

        // What a real queue stores and what a worker gets back.
        $job = unserialize(serialize(clone $triggers[0]));
        if ($workerLocale !== null) {
            app()->setLocale($workerLocale);
        }
        // What happens between the agent pressing send and the worker
        // running the hook, during the undo delay.
        if ($beforeWorker !== null) {
            $beforeWorker();
        }
        $job->handle();

        $queued = [];
        foreach ($this->sendJobs() as $sent) {
            if (in_array(spl_object_hash($sent), $sendsBefore, true)) {
                continue;
            }
            $queued[] = [get_class($sent), $this->threadIdOf($sent)];
        }

        return [$reply, $queued];
    }

    private function sendJobs(): array
    {
        return Queue::pushed(SendWhatsAppMessage::class)
            ->merge(Queue::pushed(SendWhatsAppMedia::class))
            ->all();
    }

    private function hashes($jobs): array
    {
        $hashes = [];
        foreach ($jobs as $job) {
            $hashes[] = spl_object_hash($job);
        }

        return $hashes;
    }

    private function threadIdOf($job): int
    {
        $property = new \ReflectionProperty($job, 'threadId');
        $property->setAccessible(true);

        return (int) $property->getValue($job);
    }

    /** Thread ids the hook queued anything for, whatever the job. */
    private function threadsIn(array $queued): array
    {
        return array_values(array_unique(array_map(function ($entry) {
            return $entry[1];
        }, $queued)));
    }

    private function refusalNotes(Conversation $conversation)
    {
        return Thread::where('conversation_id', $conversation->id)
            ->where('type', Thread::TYPE_NOTE)
            ->where('body', 'like', OutboundGuard::NOTE_MARKER . '%')
            ->get();
    }

    // -----------------------------------------------------------------
    // One test per path in the spec's table
    // -----------------------------------------------------------------

    /** Path 1. An earlier reply that has no row stays where it is. */
    public function test_an_earlier_reply_without_a_row_is_not_sent_with_the_new_one()
    {
        Queue::fake();
        $account      = $this->createTestAccount();
        $customer     = $this->customer([self::PHONE]);
        $conversation = $this->conversation($account, $customer);
        $this->customerWrites($account, $conversation, self::PHONE);
        $earlier = $this->earlierReply($conversation, 'an earlier reply that never got a row');

        [$reply, $queued] = $this->replyOverHttp($this->agent(), $conversation, 'the new reply');

        $this->assertSame([[SendWhatsAppMessage::class, $reply->id]], $queued, 'thread ' . $earlier->id . ' went out with the new reply');
    }

    /**
     * Path 2, MarkoD's dangerous one. ChannelTeardown deletes every row of
     * the channel and keeps the mailbox, so after a new channel on that
     * mailbox every earlier reply looks unsent.
     */
    public function test_a_channel_deleted_and_created_again_sends_none_of_the_old_replies()
    {
        Queue::fake();
        $account      = $this->createTestAccount();
        $customer     = $this->customer([self::PHONE]);
        $conversation = $this->conversation($account, $customer);
        $this->customerWrites($account, $conversation, self::PHONE);
        $first  = $this->earlierReply($conversation, 'first answer');
        $second = $this->earlierReply($conversation, 'second answer');
        $this->sentRow($account, $first);
        $this->sentRow($account, $second);

        ChannelTeardown::forAccount($account, false);
        $this->assertSame(0, WhatsAppMessage::where('conversation_id', $conversation->id)->count(), 'the teardown kept rows, so this tests nothing');
        $this->accountOnMailbox($conversation->mailbox_id);

        [$reply, $queued] = $this->replyOverHttp($this->agent(), $conversation, 'a reply after the channel was recreated');

        $this->assertSame([[SendWhatsAppMessage::class, $reply->id]], $queued, 'the old conversation history went out again');
    }

    /**
     * Path 2 on an older conversation, the case that chose the hook's rule.
     * The module stamps its channel on new conversations only since commit
     * 1747e3e (2026-08-19), so an older one has none, and after a teardown it
     * has no rows either. CustomerChange's isOurs() would call it not ours
     * and the agent's new reply would be lost with no note. The hook's own
     * rule keeps it ours: the new reply goes out, and only the new one.
     */
    public function test_an_older_conversation_without_a_channel_still_sends_after_the_channel_is_recreated()
    {
        Queue::fake();
        $account      = $this->createTestAccount();
        $customer     = $this->customer([self::PHONE]);
        $conversation = $this->conversation($account, $customer, null);
        $this->customerWrites($account, $conversation, self::PHONE);
        $first = $this->earlierReply($conversation, 'an answer from before the stamp');
        $this->sentRow($account, $first);

        ChannelTeardown::forAccount($account, false);
        $this->assertSame(0, WhatsAppMessage::where('conversation_id', $conversation->id)->count(), 'the teardown kept rows, so this tests nothing');
        $this->assertNull(\App\Conversation::find($conversation->id)->channel, 'the conversation has a channel, so this tests nothing');
        $this->accountOnMailbox($conversation->mailbox_id);

        [$reply, $queued] = $this->replyOverHttp($this->agent(), $conversation, 'a reply in an older conversation');

        $this->assertSame([[SendWhatsAppMessage::class, $reply->id]], $queued, 'the reply in an older conversation without a channel was lost, or the history went out again');
    }

    // -----------------------------------------------------------------
    // The channel the hook picks (3.5.0 review: DeepSeek and Opus)
    // -----------------------------------------------------------------

    /**
     * A WhatsApp conversation whose mailbox no longer has a channel: the
     * hook used to return before anything else, so the reply was neither
     * sent nor noted and looked delivered. It now says so.
     */
    public function test_a_reply_after_the_channel_was_deleted_leaves_a_note()
    {
        Queue::fake();
        $account      = $this->createTestAccount();
        $customer     = $this->customer([self::PHONE]);
        $conversation = $this->conversation($account, $customer);
        $this->customerWrites($account, $conversation, self::PHONE);
        ChannelTeardown::forAccount($account, false);
        $this->assertNull(WhatsAppAccount::where('mailbox_id', $conversation->mailbox_id)->first(), 'the mailbox still has a channel, so this tests nothing');

        [$reply, $queued] = $this->replyOverHttp($this->agent(), $conversation, 'written after the channel was deleted');

        $this->assertSame([], $queued);
        $notes = $this->refusalNotes($conversation);
        $this->assertCount(1, $notes, 'the reply was lost with no note');
        $this->assertSame(
            'metawhatsapp::metawhatsapp.not_sent_channel_deleted',
            $notes[0]->getMeta(OutboundGuard::META_REFUSED_REASON)
        );
        $this->assertSame((string) $reply->id, (string) $notes[0]->getMeta(OutboundGuard::META_REFUSED_THREAD));
    }

    /**
     * A conversation made before 19 August 2026 carries no stamp. In a
     * mailbox whose channel was deleted, a customer with a WhatsApp number
     * makes it clearly ours, so the reply is not lost in silence (3.5.0
     * second review). Adapted from "is left alone" with the maintainer's
     * approval.
     */
    public function test_an_unstamped_conversation_with_a_whatsapp_customer_in_a_mailbox_without_a_channel_leaves_a_note()
    {
        Queue::fake();
        $account      = $this->createTestAccount();
        $customer     = $this->customer([self::PHONE]);
        $conversation = $this->conversation($account, $customer, null);
        ChannelTeardown::forAccount($account, false);
        $this->assertTrue(
            \App\CustomerChannel::where('customer_id', $customer->id)->where('channel', WhatsAppAccount::CHANNEL)->exists(),
            'the teardown took the customer\'s number, so this tests nothing'
        );

        [$reply, $queued] = $this->replyOverHttp($this->agent(), $conversation, 'an older chat in a mailbox with no channel');

        $this->assertSame([], $queued);
        $notes = $this->refusalNotes($conversation);
        $this->assertCount(1, $notes, 'the reply was lost with no note');
        $this->assertSame((string) $reply->id, (string) $notes[0]->getMeta(OutboundGuard::META_REFUSED_THREAD));
    }

    /**
     * Without our stamp and without a WhatsApp number on the customer, the
     * mailbox cannot tell us the conversation is ours, so nothing is said.
     */
    public function test_an_unstamped_conversation_without_a_whatsapp_customer_in_a_mailbox_without_a_channel_is_left_alone()
    {
        Queue::fake();
        $account      = $this->createTestAccount();
        $customer     = $this->customer([]);
        $conversation = $this->conversation($account, $customer, null);
        ChannelTeardown::forAccount($account, false);

        [, $queued] = $this->replyOverHttp($this->agent(), $conversation, 'a chat of another kind in a mailbox with no channel');

        $this->assertSame([], $queued);
        $this->assertCount(0, $this->refusalNotes($conversation));
    }

    /**
     * The channel is the one of the mailbox the conversation is in when the
     * worker runs, not the one in the queued snapshot: a conversation moved
     * to another WhatsApp mailbox during the undo delay used to go out on
     * the old mailbox's number.
     */
    public function test_a_conversation_moved_during_the_undo_delay_goes_out_on_its_new_channel()
    {
        Queue::fake();
        $first        = $this->createTestAccount();
        $customer     = $this->customer([self::PHONE]);
        $conversation = $this->conversation($first, $customer);
        $this->customerWrites($first, $conversation, self::PHONE);

        $other   = factory(\App\Mailbox::class)->create();
        $second  = $this->accountOnMailbox($other->id);

        [$reply, $queued] = $this->replyOverHttp($this->agent(), $conversation, 'moved before the worker ran', [], null, function () use ($conversation, $other) {
            Conversation::where('id', $conversation->id)->update(['mailbox_id' => $other->id]);
        });

        $this->assertSame([[SendWhatsAppMessage::class, $reply->id]], $queued);
        $job = Queue::pushed(SendWhatsAppMessage::class)->last();
        $property = new \ReflectionProperty($job, 'accountId');
        $property->setAccessible(true);
        $this->assertSame($second->id, (int) $property->getValue($job), 'the reply went out on the channel of the mailbox it left');
    }

    /** Path 3. A reply refused for want of a number does not go out once there is one. */
    public function test_a_reply_refused_with_no_phone_is_not_sent_once_the_customer_has_one()
    {
        Queue::fake();
        $account      = $this->createTestAccount();
        $customer     = $this->customer([]);
        $conversation = $this->conversation($account, $customer);
        $agent        = $this->agent();

        [$refused, $queued] = $this->replyOverHttp($agent, $conversation, 'written while there was no number');
        $this->assertSame([], $queued);
        $this->assertCount(1, $this->refusalNotes($conversation), 'the refusal left no note, so this tests nothing');

        \App\CustomerChannel::create($customer->id, WhatsAppAccount::CHANNEL, self::PHONE);
        $this->age($refused);

        [$reply, $queued] = $this->replyOverHttp($agent, $conversation, 'written once the number was on file');

        $this->assertSame([[SendWhatsAppMessage::class, $reply->id]], $queued, 'the refused reply ' . $refused->id . ' went out with the new one');
    }

    /** Path 4. The same for a customer with two numbers, until the customer writes in. */
    public function test_a_reply_refused_with_several_numbers_is_not_sent_once_the_customer_writes()
    {
        Queue::fake();
        $account      = $this->createTestAccount();
        $customer     = $this->customer([self::PHONE, self::OTHER_PHONE]);
        $conversation = $this->conversation($account, $customer);
        $agent        = $this->agent();

        [$refused, $queued] = $this->replyOverHttp($agent, $conversation, 'written with two numbers on file');
        $this->assertSame([], $queued);
        $this->assertCount(1, $this->refusalNotes($conversation), 'the refusal left no note, so this tests nothing');
        $this->age($refused);

        $this->customerWrites($account, $conversation, self::PHONE);

        [$reply, $queued] = $this->replyOverHttp($agent, $conversation, 'written after the customer wrote in');

        $this->assertSame([[SendWhatsAppMessage::class, $reply->id]], $queued, 'the refused reply ' . $refused->id . ' went out with the new one');
    }

    /** Path 5. A reply refused with the channel off does not go out once it is back. */
    public function test_a_reply_refused_with_the_channel_off_is_not_sent_once_it_is_back()
    {
        Queue::fake();
        $account      = $this->createTestAccount(['is_active' => false]);
        $customer     = $this->customer([self::PHONE]);
        $conversation = $this->conversation($account, $customer);
        $this->customerWrites($account, $conversation, self::PHONE);
        $agent = $this->agent();

        [$refused, $queued] = $this->replyOverHttp($agent, $conversation, 'written with the channel off');
        $this->assertSame([], $queued);
        $this->assertCount(1, $this->refusalNotes($conversation), 'the refusal left no note, so this tests nothing');
        $this->age($refused);

        $account->is_active = true;
        $account->save();

        [$reply, $queued] = $this->replyOverHttp($agent, $conversation, 'written once the channel was back');

        $this->assertSame([[SendWhatsAppMessage::class, $reply->id]], $queued, 'the refused reply ' . $refused->id . ' went out by itself');
    }

    /**
     * Path 6. A chat conversation of another module moved into a WhatsApp
     * mailbox is not ours: nothing of it goes out over WhatsApp, the new
     * reply included, and nothing is noted either.
     */
    public function test_a_conversation_of_another_channel_sends_nothing_over_whatsapp()
    {
        Queue::fake();
        $account      = $this->createTestAccount();
        $customer     = $this->customer([self::PHONE]);
        $conversation = $this->conversation($account, $customer, self::FOREIGN_CHANNEL);
        $this->earlierReply($conversation, 'answered on the other channel');

        [, $queued] = $this->replyOverHttp($this->agent(), $conversation, 'answered after the move');

        $this->assertSame([], $queued, 'a conversation of another chat channel was sent over WhatsApp');
        $this->assertCount(0, $this->refusalNotes($conversation), 'the module wrote on a conversation that is not its own');
    }

    /** Path 7. Imported agent replies have no row, and stay unsent. */
    public function test_imported_replies_are_not_sent_with_a_new_one()
    {
        Queue::fake();
        $account      = $this->createTestAccount();
        $customer     = $this->customer([self::PHONE]);
        $conversation = $this->conversation($account, $customer);
        $this->customerWrites($account, $conversation, self::PHONE);
        $this->earlierReply($conversation, 'imported one', true);
        $this->earlierReply($conversation, 'imported two', true);

        [$reply, $queued] = $this->replyOverHttp($this->agent(), $conversation, 'the first real reply');

        $this->assertSame([[SendWhatsAppMessage::class, $reply->id]], $queued, 'imported replies went out with the new one');
    }

    // -----------------------------------------------------------------
    // The general regression
    // -----------------------------------------------------------------

    /**
     * Earlier replies with and without rows, one of them with a file, and a
     * new reply carrying a file of its own: what is queued is the new reply
     * and nothing else, one job per message it makes.
     */
    public function test_only_the_new_reply_is_queued_whatever_the_earlier_ones_hold()
    {
        Queue::fake();
        $account      = $this->createTestAccount();
        $customer     = $this->customer([self::PHONE]);
        $conversation = $this->conversation($account, $customer);
        $this->customerWrites($account, $conversation, self::PHONE);

        $sent = $this->earlierReply($conversation, 'sent and recorded');
        $this->sentRow($account, $sent);
        $this->earlierReply($conversation, 'never recorded');
        $withFile = $this->earlierReply($conversation, 'a file that never went out');
        $this->fileOn($withFile, 'old.jpg');
        $sentFile = $this->earlierReply($conversation, 'a file that did');
        $this->sentRow($account, $sentFile, $this->fileOn($sentFile, 'sent.jpg')->id);

        $agent   = $this->agent();
        $newFile = $this->fileOn(null, 'new.jpg', $agent->id);

        [$reply, $queued] = $this->replyOverHttp($agent, $conversation, 'the new reply with its file', [$newFile]);

        $this->assertNotEmpty($reply->attachments()->get()->all(), 'the core did not attach the file to the new reply, so this tests less than it says');
        // The text is short, so it rides as the caption of the file: one message.
        $this->assertSame([[SendWhatsAppMedia::class, $reply->id]], $queued);
        $this->assertSame([$reply->id], $this->threadsIn($queued), 'a job carries the id of an earlier thread');
    }

    // -----------------------------------------------------------------
    // The note of the switched-off channel
    // -----------------------------------------------------------------

    public static function inactiveNoteLocales(): array
    {
        return [
            'en' => ['en', 'sent again', ['not discarded', 'twice']],
            'ca' => ['ca', 'tornar a enviar', ['no es descarta', 'dues vegades']],
            'es' => ['es', 'enviar el mensaje de nuevo', ['no se descarta', 'dos veces']],
            'sk' => ['sk', 'odoslať znova', ['nezahodí', 'dvakrát']],
        ];
    }

    /**
     * The refused reply will not go out by itself any more, so both paths
     * have to say it was not sent and ask for it to be sent again once the
     * connection is back, and neither may still promise it is kept.
     *
     * @dataProvider inactiveNoteLocales
     */
    public function test_both_paths_ask_for_the_reply_to_be_sent_again(string $locale, string $sendAgain, array $kept)
    {
        Queue::fake();
        // Notes follow the installation's language since #90, not the
        // worker's: the installation is in $locale and the worker is left in
        // another one, so the note in $locale proves both at once. The
        // application is rebuilt for every test, so this config goes with it.
        config(['app.real_locale' => $locale]);
        $workerLocale = $locale === 'es' ? 'ca' : 'es';
        $account  = $this->createTestAccount(['is_active' => false]);
        $customer = $this->customer([self::PHONE]);
        $agent    = $this->agent();

        // The hook, through the core.
        $hookConversation = $this->conversation($account, $customer);
        $this->customerWrites($account, $hookConversation, self::PHONE);
        $this->replyOverHttp($agent, $hookConversation, 'refused by the hook', [], $workerLocale);

        // The job, for a reply the hook let through a moment before the channel went off.
        $jobConversation = $this->conversation($account, $customer);
        $jobReply = $this->earlierReply($jobConversation, 'refused by the job');
        app()->setLocale($workerLocale);
        (new SendWhatsAppMessage($account->id, $jobReply->id, self::PHONE))->handle();

        $expected = __('metawhatsapp::metawhatsapp.not_sent_channel_inactive', [], $locale);
        $this->assertStringContainsString(mb_strtolower($sendAgain), mb_strtolower($expected), 'the sentence does not ask for the reply to be sent again');

        foreach (['hook' => $hookConversation, 'job' => $jobConversation] as $path => $conversation) {
            $notes = $this->refusalNotes($conversation);
            $this->assertCount(1, $notes, $path . ' path: expected one refusal note');
            $note = $notes->first();

            $this->assertSame(
                'metawhatsapp::metawhatsapp.not_sent_channel_inactive',
                $note->getMeta(OutboundGuard::META_REFUSED_REASON),
                $path . ' path: the note is not the one that asks for the reply to be sent again'
            );
            $this->assertStringContainsString($expected, (string) $note->body, $path . ' path, ' . $locale);
            foreach ($kept as $phrase) {
                $this->assertStringNotContainsString($phrase, mb_strtolower((string) $note->body), $path . ' path still says the reply is kept (' . $locale . ')');
            }
            $this->assertSame(0, WhatsAppMessage::where('conversation_id', $conversation->id)
                ->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)->count(), $path . ' path wrote a row (decision 6: none)');
        }
    }

    // -----------------------------------------------------------------
    // Which number a reply goes to (#76)
    // -----------------------------------------------------------------

    const HELD_PHONE  = '+34611770001';
    const THIRD_PHONE = '+34611770003';

    /** Stamps the number the core's column holds the conversation with. */
    private function holdWith(Conversation $conversation, string $phone): void
    {
        Conversation::where('id', $conversation->id)->update(['channel_id' => $phone]);
    }

    /** The numbers our text jobs were queued to, in order. */
    private function queuedPhones(): array
    {
        return Queue::pushed(SendWhatsAppMessage::class)->map(function ($job) {
            $property = new \ReflectionProperty($job, 'toPhone');
            $property->setAccessible(true);

            return (string) $property->getValue($job);
        })->values()->all();
    }

    /** The agent's "Change customer", through the core, so our listener follows it. */
    private function changeCustomer(Conversation $conversation, Customer $to, User $agent): void
    {
        Conversation::find($conversation->id)->changeCustomer('', $to, $agent);
    }

    private function refusalReasons(Conversation $conversation): array
    {
        return $this->refusalNotes($conversation)->map(function (Thread $note) {
            return $note->getMeta(OutboundGuard::META_REFUSED_REASON);
        })->values()->all();
    }

    /**
     * MarkoD's first case on #76: a conversation with no inbound row (a
     * channel deleted and set up again takes them) held with A, whose
     * customer an agent changes to one who already holds B. The new customer
     * then holds A and B, and the reply used to be refused for "several
     * numbers" while the conversation still said A.
     */
    public function test_a_conversation_without_inbound_rows_replies_to_its_held_number_after_a_customer_change()
    {
        if (!\Modules\MetaWhatsApp\Support\CoreCompat::conversationsHaveChannelId()) {
            $this->markTestSkipped('This core has no conversations.channel_id, so no conversation holds a number.');
        }
        Queue::fake();
        $account      = $this->createTestAccount();
        $previous     = $this->customer([self::HELD_PHONE]);
        $next         = $this->customer([self::OTHER_PHONE]);
        $conversation = $this->conversation($account, $previous);
        $this->holdWith($conversation, self::HELD_PHONE);
        $agent = $this->agent();

        $this->changeCustomer($conversation, $next, $agent);
        $this->assertSame(
            2,
            \App\CustomerChannel::where('customer_id', $next->id)->where('channel', WhatsAppAccount::CHANNEL)->count(),
            'the new customer does not hold both numbers, so this tests nothing'
        );

        [$reply, $queued] = $this->replyOverHttp($agent, $conversation, 'after the customer was changed');

        $this->assertSame([[SendWhatsAppMessage::class, $reply->id]], $queued, 'refusal notes: ' . json_encode($this->refusalReasons($conversation)));
        $this->assertSame([self::HELD_PHONE], $this->queuedPhones());
        $this->assertSame([], $this->refusalReasons($conversation));
    }

    /**
     * MarkoD's second case on #76: the customer is changed during the undo
     * delay, so the queued copy still names the previous customer. That
     * customer kept another number, C, once A followed the conversation, and
     * 3.6.0 sent the reply to C with no word to anyone.
     */
    public function test_a_customer_change_before_the_worker_never_sends_to_the_previous_customers_other_number()
    {
        if (!\Modules\MetaWhatsApp\Support\CoreCompat::conversationsHaveChannelId()) {
            $this->markTestSkipped('This core has no conversations.channel_id, so no conversation holds a number.');
        }
        Queue::fake();
        $account      = $this->createTestAccount();
        $previous     = $this->customer([self::HELD_PHONE, self::THIRD_PHONE]);
        $next         = $this->customer([]);
        $conversation = $this->conversation($account, $previous);
        $this->holdWith($conversation, self::HELD_PHONE);
        $agent = $this->agent();

        [$reply, $queued] = $this->replyOverHttp($agent, $conversation, 'customer changed before the worker ran', [], null, function () use ($conversation, $next, $agent, $previous) {
            $this->changeCustomer($conversation, $next, $agent);
            $this->assertSame(
                [self::THIRD_PHONE],
                \App\CustomerChannel::where('customer_id', $previous->id)->where('channel', WhatsAppAccount::CHANNEL)->pluck('channel_id')->all(),
                'the previous customer does not keep only the other number, so this tests nothing'
            );
        });

        $this->assertNotContains(self::THIRD_PHONE, $this->queuedPhones(), 'the reply went to another number of the previous customer');
        $this->assertSame([[SendWhatsAppMessage::class, $reply->id]], $queued, 'refusal notes: ' . json_encode($this->refusalReasons($conversation)));
        $this->assertSame([self::HELD_PHONE], $this->queuedPhones());
    }

    /**
     * Spec B1: the held number is read only when the conversation has no
     * inbound row at all. A last inbound row with a BSUID and no number did
     * not have its number checked on the way in, so the held number may be
     * another person on the same card. Since 3.9.0 (#75) the reply goes to
     * the BSUID itself, before the card is read, and neither the held number
     * nor either number on the card is used.
     */
    public function test_a_bsuid_only_last_inbound_with_two_numbers_replies_to_the_bsuid()
    {
        Queue::fake();
        $account      = $this->createTestAccount();
        $customer     = $this->customer([self::PHONE, self::OTHER_PHONE]);
        $conversation = $this->conversation($account, $customer);
        if (\Modules\MetaWhatsApp\Support\CoreCompat::conversationsHaveChannelId()) {
            $this->holdWith($conversation, self::PHONE);
        }
        $thread = $this->customerWrites($account, $conversation, self::PHONE);
        WhatsAppMessage::where('thread_id', $thread->id)->update([
            'contact_phone'   => null,
            'contact_user_id' => 'ES.BSUID.' . uniqid(),
        ]);

        [$reply, $queued] = $this->replyOverHttp($this->agent(), $conversation, 'last inbound carries only a BSUID');

        $this->assertSame([[SendWhatsAppMessage::class, $reply->id]], $queued, 'refusal notes: ' . json_encode($this->refusalReasons($conversation)));
        $this->assertSame(['bsuid:' . $this->lastInboundBsuid($conversation)], $this->queuedPhones());
        $this->assertSame([], $this->refusalReasons($conversation));
    }

    /** Drops the number from the row the customer's message left, as a BSUID-only message has none. */
    private function lastInboundCarriesTheIdOnly(Thread $thread): void
    {
        WhatsAppMessage::where('thread_id', $thread->id)->update([
            'contact_phone'   => null,
            'contact_user_id' => 'ES.BSUID.' . uniqid(),
        ]);
    }

    /**
     * #75, 3.9.0: a last inbound message with a business-scoped ID only is
     * answered at that ID even when the card has a single number. Until
     * 3.7.0 the reply went to that number, which nothing in the message tied
     * to the person who wrote, and from 3.7.1 to 3.8.0 it was refused.
     */
    public function test_a_bsuid_only_last_inbound_replies_to_the_bsuid_when_the_card_has_one_number()
    {
        Queue::fake();
        $account      = $this->createTestAccount();
        $customer     = $this->customer([self::PHONE]);
        $conversation = $this->conversation($account, $customer);
        $this->lastInboundCarriesTheIdOnly($this->customerWrites($account, $conversation, self::PHONE));

        [$reply, $queued] = $this->replyOverHttp($this->agent(), $conversation, 'ID only, one number on the card');

        $this->assertSame([[SendWhatsAppMessage::class, $reply->id]], $queued, 'refusal notes: ' . json_encode($this->refusalReasons($conversation)));
        $this->assertSame(['bsuid:' . $this->lastInboundBsuid($conversation)], $this->queuedPhones());
        $this->assertSame([], $this->refusalReasons($conversation));
    }

    /**
     * The erasure screen leaves the inbound row with neither a number nor an
     * ID (PersonalDataErasure). The reply is refused as having no number,
     * not for an ID the message no longer carries, and the card is not read
     * either: a number left on it says nothing about who wrote.
     */
    public function test_an_erased_last_inbound_is_refused_as_having_no_number()
    {
        Queue::fake();
        $account      = $this->createTestAccount();
        $customer     = $this->customer([self::PHONE]);
        $conversation = $this->conversation($account, $customer);
        $thread       = $this->customerWrites($account, $conversation, self::PHONE);
        WhatsAppMessage::where('thread_id', $thread->id)->update([
            'contact_phone'   => null,
            'contact_user_id' => null,
        ]);

        [, $queued] = $this->replyOverHttp($this->agent(), $conversation, 'last inbound erased');

        $this->assertSame([], $queued, 'sent to ' . json_encode($this->queuedPhones()));
        $this->assertSame(['metawhatsapp::metawhatsapp.not_sent_no_phone'], $this->refusalReasons($conversation));
    }

    /**
     * MarkoD's case on #76: the agent moved the conversation to a card with
     * one number first. The reply goes to the BSUID of the message, never to
     * the new card's number (#75).
     */
    public function test_a_bsuid_only_last_inbound_replies_to_the_bsuid_after_a_customer_change_to_a_card_with_one_number()
    {
        Queue::fake();
        $account      = $this->createTestAccount();
        $previous     = $this->customer([]);
        $next         = $this->customer([self::OTHER_PHONE]);
        $conversation = $this->conversation($account, $previous);
        $this->lastInboundCarriesTheIdOnly($this->customerWrites($account, $conversation, self::PHONE));
        $agent = $this->agent();
        $this->changeCustomer($conversation, $next, $agent);

        [$reply, $queued] = $this->replyOverHttp($agent, $conversation, 'ID only, then the customer was changed');

        $this->assertSame([[SendWhatsAppMessage::class, $reply->id]], $queued, 'refusal notes: ' . json_encode($this->refusalReasons($conversation)));
        $this->assertSame(['bsuid:' . $this->lastInboundBsuid($conversation)], $this->queuedPhones());
        $this->assertSame([], $this->refusalReasons($conversation));
    }

    /**
     * The customer changed during the undo delay as well: the reply still
     * goes to the BSUID of the message (#75), and the change of customer,
     * which only matters when no message names the recipient, refuses
     * nothing.
     */
    public function test_a_bsuid_only_last_inbound_replies_to_the_bsuid_when_the_customer_changed_before_the_worker()
    {
        Queue::fake();
        $account      = $this->createTestAccount();
        $previous     = $this->customer([]);
        $next         = $this->customer([self::OTHER_PHONE]);
        $conversation = $this->conversation($account, $previous);
        $this->lastInboundCarriesTheIdOnly($this->customerWrites($account, $conversation, self::PHONE));
        $agent = $this->agent();

        [$reply, $queued] = $this->replyOverHttp($agent, $conversation, 'ID only, customer changed before the worker ran', [], null, function () use ($conversation, $next, $agent) {
            $this->changeCustomer($conversation, $next, $agent);
        });

        $this->assertSame([[SendWhatsAppMessage::class, $reply->id]], $queued, 'refusal notes: ' . json_encode($this->refusalReasons($conversation)));
        $this->assertSame(['bsuid:' . $this->lastInboundBsuid($conversation)], $this->queuedPhones());
        $this->assertSame([], $this->refusalReasons($conversation));
    }

    /**
     * Spec S1: an unstamped conversation with no rows whose customer changed
     * before the worker ran. No step names a number without guessing (the
     * queued copy's customer is no longer the conversation's, and the new
     * one's card says nothing about who was written to), so nothing goes
     * out and the agent is told why.
     */
    public function test_an_unstamped_conversation_whose_customer_changed_before_the_worker_is_not_sent()
    {
        Queue::fake();
        $account      = $this->createTestAccount();
        $previous     = $this->customer([self::PHONE]);
        $next         = $this->customer([self::OTHER_PHONE]);
        $conversation = $this->conversation($account, $previous, null);
        $agent        = $this->agent();

        [, $queued] = $this->replyOverHttp($agent, $conversation, 'unstamped, customer changed before the worker ran', [], null, function () use ($conversation, $next, $agent) {
            $this->changeCustomer($conversation, $next, $agent);
        });

        $this->assertSame([], $queued, 'sent to ' . json_encode($this->queuedPhones()));
        $this->assertSame(['metawhatsapp::metawhatsapp.not_sent_customer_changed'], $this->refusalReasons($conversation));
    }

    /** With no inbound row and no held number, a customer with one number gets the reply. */
    public function test_no_held_number_and_one_number_on_the_current_customer_sends_to_it()
    {
        Queue::fake();
        $account      = $this->createTestAccount();
        $customer     = $this->customer([self::PHONE]);
        $conversation = $this->conversation($account, $customer, null);

        [$reply, $queued] = $this->replyOverHttp($this->agent(), $conversation, 'no held number, one on the card');

        $this->assertSame([[SendWhatsAppMessage::class, $reply->id]], $queued);
        $this->assertSame([self::PHONE], $this->queuedPhones());
    }

    // -----------------------------------------------------------------
    // #75, 3.9.0: the BSUID through the real reply hook
    // -----------------------------------------------------------------

    /** The business-scoped ID of the conversation's last inbound row, as stored. */
    private function lastInboundBsuid(Conversation $conversation): string
    {
        $bsuid = (string) WhatsAppMessage::lastInbound($conversation->id)->contact_user_id;
        $this->assertNotSame('', trim($bsuid), 'the last inbound row carries no BSUID, so this tests nothing');

        return $bsuid;
    }

    /** The phone first, as before 3.9.0, when the last inbound message carries both. */
    public function test_a_last_inbound_with_a_number_and_a_bsuid_replies_to_the_number()
    {
        Queue::fake();
        $account      = $this->createTestAccount();
        $customer     = $this->customer([self::OTHER_PHONE]);
        $conversation = $this->conversation($account, $customer);
        $thread       = $this->customerWrites($account, $conversation, self::PHONE);
        WhatsAppMessage::where('thread_id', $thread->id)->update(['contact_user_id' => 'US.BOTH' . mt_rand(100000, 999999)]);

        [$reply, $queued] = $this->replyOverHttp($this->agent(), $conversation, 'number and BSUID');

        $this->assertSame([[SendWhatsAppMessage::class, $reply->id]], $queued, 'refusal notes: ' . json_encode($this->refusalReasons($conversation)));
        $this->assertSame([self::PHONE], $this->queuedPhones());
    }

    /**
     * A customer who first wrote with a number and then with a BSUID only
     * (a username switched on) is answered at the BSUID, not at the number
     * of the earlier message.
     */
    public function test_a_customer_who_wrote_with_a_number_then_with_a_bsuid_only_is_answered_at_the_bsuid()
    {
        Queue::fake();
        $account      = $this->createTestAccount();
        $customer     = $this->customer([self::PHONE]);
        $conversation = $this->conversation($account, $customer);
        $this->customerWrites($account, $conversation, self::PHONE);
        $this->lastInboundCarriesTheIdOnly($this->customerWrites($account, $conversation, self::PHONE));
        $this->assertSame(
            1,
            WhatsAppMessage::where('conversation_id', $conversation->id)->where('contact_phone', self::PHONE)->count(),
            'the earlier message lost its number, so this tests nothing'
        );

        [$reply, $queued] = $this->replyOverHttp($this->agent(), $conversation, 'number first, then BSUID only');

        $this->assertSame([[SendWhatsAppMessage::class, $reply->id]], $queued, 'refusal notes: ' . json_encode($this->refusalReasons($conversation)));
        $this->assertSame(['bsuid:' . $this->lastInboundBsuid($conversation)], $this->queuedPhones());
    }

    /**
     * A file goes to the BSUID too: the same `to` reaches every job the
     * hook queues for the reply.
     */
    public function test_a_reply_with_a_file_goes_to_the_bsuid_in_every_job()
    {
        Queue::fake();
        $account      = $this->createTestAccount();
        $customer     = $this->customer([self::PHONE]);
        $conversation = $this->conversation($account, $customer);
        $this->lastInboundCarriesTheIdOnly($this->customerWrites($account, $conversation, self::PHONE));
        $agent = $this->agent();
        $file  = $this->fileOn(null, 'photo.jpg', $agent->id);

        [, $queued] = $this->replyOverHttp($agent, $conversation, 'a file for a BSUID', [$file]);

        $this->assertNotSame([], $queued, 'refusal notes: ' . json_encode($this->refusalReasons($conversation)));
        $expected = 'bsuid:' . $this->lastInboundBsuid($conversation);
        foreach ($this->sendJobs() as $job) {
            $property = new \ReflectionProperty($job, 'toPhone');
            $property->setAccessible(true);
            $this->assertSame($expected, $property->getValue($job), get_class($job) . ' was queued for another recipient');
        }
    }

    /** An ID of spaces is no ID: refused as having no number, and the card is not read. */
    public function test_a_blank_bsuid_on_the_last_inbound_is_refused_as_having_no_number()
    {
        Queue::fake();
        $account      = $this->createTestAccount();
        $customer     = $this->customer([self::PHONE]);
        $conversation = $this->conversation($account, $customer);
        $thread       = $this->customerWrites($account, $conversation, self::PHONE);
        WhatsAppMessage::where('thread_id', $thread->id)->update([
            'contact_phone'   => null,
            'contact_user_id' => '   ',
        ]);

        [, $queued] = $this->replyOverHttp($this->agent(), $conversation, 'blank BSUID');

        $this->assertSame([], $queued, 'sent to ' . json_encode($this->queuedPhones()));
        $this->assertSame(['metawhatsapp::metawhatsapp.not_sent_no_phone'], $this->refusalReasons($conversation));
    }
}
