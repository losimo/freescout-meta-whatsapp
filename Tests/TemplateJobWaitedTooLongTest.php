<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Conversation;
use App\Customer;
use App\Thread;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppTemplate;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Services\WhatsAppApiClient;
use Modules\MetaWhatsApp\Support\OutboundGuard;
use Modules\MetaWhatsApp\Support\PendingTemplate;

/**
 * #86: after PendingTemplate::CEILING an unanswered template no longer
 * blocks another one, so a second agent may send. If the queue was stopped
 * and then resumes, the first job must not deliver as well: a template job
 * whose audit thread is older than the ceiling sends nothing, records the
 * failure and tells the agent why.
 */
class TemplateJobWaitedTooLongTest extends TestCase
{
    use DatabaseTransactions;

    protected function auditThread(WhatsAppAccount $account, int $secondsAgo): Thread
    {
        $account->templates = [[
            'id' => 'recover_conversation', 'language' => 'es_ES',
            'display_name' => 'recover_conversation', 'recovery_text' => null,
        ]];
        $account->save();

        $customer = new Customer();
        $customer->first_name = '+34611222333';
        $customer->save();
        $customer->addChannel(WhatsAppAccount::CHANNEL, '+34611222333');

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
        $thread->body               = '[WhatsApp template] recover_conversation';
        $thread->source_via         = Thread::PERSON_USER;
        $thread->source_type        = Thread::SOURCE_TYPE_WEB;
        $thread->customer_id        = $customer->id;
        $thread->created_by_user_id = 1;
        $thread->save();

        Thread::where('id', $thread->id)->update(['created_at' => now()->subSeconds($secondsAgo)]);

        return Thread::find($thread->id);
    }

    /** Counts the calls that would reach Meta. */
    protected function bindCountingClient(): \stdClass
    {
        $calls = new \stdClass();
        $calls->count = 0;

        $this->app->bind(WhatsAppApiClient::class, function ($app, $params) use ($calls) {
            return new class($params['account'], $calls) extends WhatsAppApiClient {
                private $calls;

                public function __construct($account, $calls)
                {
                    parent::__construct($account);
                    $this->calls = $calls;
                }

                protected function postMessagePayload(array $payload, ?string $callbackData = null): array
                {
                    $this->calls->count++;

                    return [
                        'ok' => true, 'wamid' => 'wamid.waited-' . uniqid('', true), 'http_status' => 200,
                        'error_code' => null, 'error_message' => null, 'transient' => false,
                    ];
                }
            };
        });

        return $calls;
    }

    protected function notesAbout(Thread $thread)
    {
        return Thread::where('conversation_id', $thread->conversation_id)
            ->where('type', Thread::TYPE_NOTE)
            ->where('meta', 'like', '%"' . OutboundGuard::META_REFUSED_THREAD . '":"' . $thread->id . '"%')
            ->get();
    }

    public function test_a_template_job_whose_thread_is_older_than_the_ceiling_sends_nothing()
    {
        $account = $this->createTestAccount();
        $thread  = $this->auditThread($account, PendingTemplate::CEILING + 1);
        $calls   = $this->bindCountingClient();

        (new SendWhatsAppTemplate($account->id, $thread->id, '+34611222333'))->handle();

        $this->assertSame(0, $calls->count, 'nothing may reach Meta');
        $rows = WhatsAppMessage::where('thread_id', $thread->id)->get();
        $this->assertCount(1, $rows);
        $this->assertSame(WhatsAppMessage::STATUS_FAILED, $rows[0]->status);
        $this->assertSame('waited_too_long', $rows[0]->error_code);
        $this->assertSame('failed-thread-' . $thread->id, $rows[0]->wamid);

        $notes = $this->notesAbout($thread);
        $this->assertCount(1, $notes);
        $this->assertStringContainsString(
            e(__('metawhatsapp::metawhatsapp.not_sent_template_waited_too_long')),
            $notes[0]->body
        );
    }

    public function test_the_note_says_why_and_what_to_do()
    {
        $text = __('metawhatsapp::metawhatsapp.not_sent_template_waited_too_long');

        $this->assertNotSame('metawhatsapp::metawhatsapp.not_sent_template_waited_too_long', $text);
        $this->assertStringContainsString('ten minutes', $text);
        $this->assertStringContainsString('send it again', $text);
    }

    public function test_a_template_job_whose_thread_is_just_inside_the_deadline_sends()
    {
        $account = $this->createTestAccount();
        $thread  = $this->auditThread($account, PendingTemplate::JOB_DEADLINE - 1);
        $calls   = $this->bindCountingClient();

        (new SendWhatsAppTemplate($account->id, $thread->id, '+34611222333'))->handle();

        $this->assertSame(1, $calls->count);
        $this->assertSame(
            WhatsAppMessage::STATUS_SENT,
            WhatsAppMessage::where('thread_id', $thread->id)->value('status')
        );
        $this->assertCount(0, $this->notesAbout($thread));
    }

    /**
     * A job starting in the last minute before CEILING would still be talking
     * to Meta when another agent is let through at CEILING (our review of
     * 3.4.0), so it refuses already.
     */
    public function test_a_template_job_in_the_last_minute_before_the_ceiling_sends_nothing()
    {
        $account = $this->createTestAccount();
        $thread  = $this->auditThread($account, PendingTemplate::JOB_DEADLINE + 1);
        $calls   = $this->bindCountingClient();

        (new SendWhatsAppTemplate($account->id, $thread->id, '+34611222333'))->handle();

        $this->assertSame(0, $calls->count, 'nothing may reach Meta');
        $this->assertSame('waited_too_long', WhatsAppMessage::where('thread_id', $thread->id)->value('error_code'));
        $this->assertLessThan(PendingTemplate::CEILING, PendingTemplate::JOB_DEADLINE + 15);
    }

    public function test_after_the_refusal_the_template_counts_as_definitely_failed()
    {
        $account = $this->createTestAccount();
        $thread  = $this->auditThread($account, PendingTemplate::CEILING + 1);
        // A send nobody can confirm, had the job tried: it would leave the
        // template unresolved instead of failed.
        $this->app->bind(WhatsAppApiClient::class, function ($app, $params) {
            return new class($params['account']) extends WhatsAppApiClient {
                protected function postMessagePayload(array $payload, ?string $callbackData = null): array
                {
                    throw new \RuntimeException('connection reset');
                }
            };
        });

        $this->assertNotNull(PendingTemplate::unconfirmed($thread->conversation_id), 'unresolved before the job ran');

        (new SendWhatsAppTemplate($account->id, $thread->id, '+34611222333'))->handle();

        $this->assertNull(PendingTemplate::find($thread->conversation_id));
        $this->assertNull(PendingTemplate::unconfirmed($thread->conversation_id), 'a definite failure is not "unconfirmed"');
    }

    public function test_a_second_run_of_the_refused_job_writes_no_second_note_and_sends_nothing()
    {
        $account = $this->createTestAccount();
        $thread  = $this->auditThread($account, PendingTemplate::CEILING + 1);
        $calls   = $this->bindCountingClient();

        (new SendWhatsAppTemplate($account->id, $thread->id, '+34611222333'))->handle();
        (new SendWhatsAppTemplate($account->id, $thread->id, '+34611222333'))->handle();

        $this->assertSame(0, $calls->count);
        $this->assertCount(1, WhatsAppMessage::where('thread_id', $thread->id)->get());
        $this->assertCount(1, $this->notesAbout($thread));
    }
}
