<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Conversation;
use App\Thread;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Modules\MetaWhatsApp\Jobs\ProcessInboundWebhook;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppTemplate;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Services\WhatsAppApiClient;
use Modules\MetaWhatsApp\Support\TemplateParameters;
use Modules\MetaWhatsApp\Support\TemplateShapeToken;

/**
 * #86, the server side (MarkoD's follow-up on 3.3.1).
 *
 * A template that was just sent is pending for 60 seconds unless every row
 * the job wrote for it is `failed`. While it is pending the server refuses a
 * second one, as it always did, and now the banner and the picker say so
 * too: buttons disabled, who sent it and when. Other agents' pages are told
 * about the audit thread the way the core tells them about any other thread.
 */
class PendingTemplateTest extends TestCase
{
    use DatabaseTransactions;

    protected function makeUser(array $attributes = []): User
    {
        return factory(User::class)->create(array_merge(['role' => User::ROLE_ADMIN], $attributes));
    }

    /** A module conversation whose window has closed, with one static template configured. */
    protected function expiredConversation(WhatsAppAccount $account, string $wamid): Conversation
    {
        $account->templates = [[
            'id' => 'recover_conversation', 'language' => 'es_ES',
            'display_name' => 'recover_conversation', 'recovery_text' => null,
        ]];
        $account->save();

        (new ProcessInboundWebhook($account->id, $this->inboundPayload($account, $wamid, '34611222333', 'hola')))->handle();
        $msg = WhatsAppMessage::where('wamid', $wamid)->first();
        WhatsAppMessage::where('id', $msg->id)->update(['created_at' => now()->subDay(), 'meta_sent_at' => now()->subDay()]);

        return Conversation::find($msg->conversation_id);
    }

    protected function postStatic(Conversation $conversation, User $user)
    {
        $this->flushSession();

        return $this->actingAs($user)
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-template'));
    }

    protected function postDynamic(WhatsAppAccount $account, Conversation $conversation, User $user)
    {
        $this->flushSession();
        $token = TemplateShapeToken::issue(
            $account->id,
            $conversation->id,
            'thanks_plain',
            'ca',
            TemplateParameters::shape(TemplateParameters::describe([['type' => 'BODY', 'text' => 'Thanks']], null))
        );

        return $this->actingAs($user)
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-dynamic-template'), ['template_token' => $token]);
    }

    protected function auditThreads(Conversation $conversation)
    {
        return Thread::where('conversation_id', $conversation->id)
            ->where('type', Thread::TYPE_MESSAGE)
            ->orderBy('id')
            ->get()
            ->filter(function ($thread) {
                return strpos($thread->body, '[WhatsApp template] ') === 0;
            })
            ->values();
    }

    /** A row the template job would have written for the audit thread. */
    protected function jobRow(Thread $thread, WhatsAppAccount $account, string $status): void
    {
        WhatsAppMessage::create([
            'wamid'           => 'wamid.pending-' . uniqid('', true),
            'account_id'      => $account->id,
            'conversation_id' => $thread->conversation_id,
            'thread_id'       => $thread->id,
            'contact_phone'   => '+34611222333',
            'direction'       => WhatsAppMessage::DIRECTION_OUTBOUND,
            'status'          => $status,
        ]);
    }

    protected function banner(Conversation $conversation, User $viewer): string
    {
        $response = $this->actingAs($viewer)
            ->get($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/window-state'));
        $response->assertStatus(200);

        return json_decode($response->getContent(), true)['banner'];
    }

    protected function picker(Conversation $conversation, User $viewer): string
    {
        $this->app->bind(WhatsAppApiClient::class, function ($app, $params) {
            return new class($params['account']) extends WhatsAppApiClient {
                protected function curlGet(string $url, array $headers): array
                {
                    return [
                        'ok' => true, 'body' => json_encode(['data' => [
                            ['name' => 'thanks_plain', 'language' => 'ca', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => [
                                ['type' => 'BODY', 'text' => 'Thanks'],
                            ]],
                        ]]),
                        'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false,
                    ];
                }
            };
        });

        $response = $this->actingAs($viewer)
            ->get($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/templates'));
        $response->assertStatus(200);

        return $response->getContent();
    }

    /** The opening tag of every submit button in the HTML. */
    protected function buttons(string $html): array
    {
        preg_match_all('/<button type="submit"[^>]*>/', $html, $m);

        return $m[0];
    }

    protected function assertRefusedAsAlreadySent($response): void
    {
        $response->assertStatus(302);
        $response->assertSessionHasErrors(['send_template' => __('metawhatsapp::metawhatsapp.template_already_sent')]);
    }

    // ------------------------------------------------------------------
    // Point 1: other agents' pages receive the audit thread
    // ------------------------------------------------------------------

    protected function listenForNewThreads(): \stdClass
    {
        $seen = new \stdClass();
        $seen->threads = [];
        \Event::listen(\App\Events\RealtimeConvNewThread::class, function ($event) use ($seen) {
            $seen->threads[] = $event->data['thread_id'] ?? null;
        });

        return $seen;
    }

    public function test_a_static_send_pushes_the_audit_thread_to_open_pages()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.pt-push-static');
        Queue::fake();
        $seen = $this->listenForNewThreads();

        $this->postStatic($conversation, $this->makeUser())->assertStatus(302);

        $threads = $this->auditThreads($conversation);
        $this->assertCount(1, $threads);
        $this->assertContains($threads[0]->id, $seen->threads, 'the audit thread was not pushed to other pages');
    }

    public function test_a_dynamic_send_pushes_the_audit_thread_to_open_pages()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.pt-push-dynamic');
        Queue::fake();
        $seen = $this->listenForNewThreads();

        $this->postDynamic($account, $conversation, $this->makeUser())->assertStatus(302);

        $threads = $this->auditThreads($conversation);
        $this->assertCount(1, $threads);
        $this->assertContains($threads[0]->id, $seen->threads, 'the audit thread was not pushed to other pages');
    }

    public function test_a_failing_live_refresh_does_not_undo_the_send()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.pt-push-fails');
        Queue::fake();
        \Event::listen(\App\Events\RealtimeConvNewThread::class, function () {
            throw new \RuntimeException('broadcast is down');
        });

        $response = $this->postStatic($conversation, $this->makeUser());

        $response->assertStatus(302);
        $response->assertSessionHas('flash_success_floating', __('metawhatsapp::metawhatsapp.template_sent'));
        $response->assertSessionMissing('errors');
        $this->assertCount(1, $this->auditThreads($conversation));
        Queue::assertPushed(SendWhatsAppTemplate::class, 1);
    }

    // ------------------------------------------------------------------
    // Points 2 and 4: the banner and the picker show the pending send
    // ------------------------------------------------------------------

    public function test_the_banner_waits_with_the_sender_and_time_while_a_template_is_pending()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.pt-banner');
        Queue::fake();
        $sender = $this->makeUser(['first_name' => 'Anna', 'last_name' => 'Sender', 'timezone' => 'UTC']);
        $viewer = $this->makeUser(['timezone' => 'Asia/Tokyo', 'time_format' => User::TIME_FORMAT_12]);
        $this->postStatic($conversation, $sender)->assertStatus(302);
        $thread = $this->auditThreads($conversation)[0];
        $this->jobRow($thread, $account, WhatsAppMessage::STATUS_SENT);

        $html = $this->banner($conversation, $viewer);

        $time = User::dateFormat($thread->created_at->copy(), 'H:i', $viewer);
        $this->assertStringContainsString(
            e(__('metawhatsapp::metawhatsapp.template_pending_line', ['user' => 'Anna Sender', 'time' => $time])),
            $html
        );
        $buttons = $this->buttons($html);
        $this->assertNotEmpty($buttons);
        foreach ($buttons as $button) {
            $this->assertStringContainsString(' disabled', $button);
        }
        $this->assertStringContainsString(
            'data-metawhatsapp-available-at="' . $thread->created_at->copy()->addSeconds(60)->toIso8601String() . '"',
            $html
        );
    }

    public function test_the_banner_is_enabled_once_the_60_seconds_are_over()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.pt-banner-after');
        Queue::fake();
        $this->postStatic($conversation, $this->makeUser(['first_name' => 'Anna']))->assertStatus(302);
        Thread::where('id', $this->auditThreads($conversation)[0]->id)->update(['created_at' => now()->subSeconds(61)]);
        $this->jobRow($this->auditThreads($conversation)[0], $account, WhatsAppMessage::STATUS_SENT);

        $html = $this->banner($conversation, $this->makeUser());

        $buttons = $this->buttons($html);
        $this->assertNotEmpty($buttons);
        foreach ($buttons as $button) {
            $this->assertStringNotContainsString(' disabled', $button);
        }
        $this->assertStringNotContainsString('data-metawhatsapp-available-at', $html);
        $this->assertStringNotContainsString('Anna', $html);
    }

    public function test_the_picker_waits_with_the_sender_and_time_while_a_template_is_pending()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.pt-picker');
        Queue::fake();
        $sender = $this->makeUser(['first_name' => 'Anna', 'last_name' => 'Sender']);
        $viewer = $this->makeUser(['timezone' => 'America/New_York']);
        $this->postStatic($conversation, $sender)->assertStatus(302);
        $thread = $this->auditThreads($conversation)[0];
        $this->jobRow($thread, $account, WhatsAppMessage::STATUS_SENT);

        $html = $this->picker($conversation, $viewer);

        $time = User::dateFormat($thread->created_at->copy(), 'H:i', $viewer);
        $this->assertStringContainsString(
            e(__('metawhatsapp::metawhatsapp.template_pending_line', ['user' => 'Anna Sender', 'time' => $time])),
            $html
        );
        $buttons = $this->buttons($html);
        $this->assertCount(1, $buttons);
        $this->assertStringContainsString(' disabled', $buttons[0]);
        $this->assertStringContainsString(
            'data-metawhatsapp-available-at="' . $thread->created_at->copy()->addSeconds(60)->toIso8601String() . '"',
            $html
        );
    }

    public function test_the_picker_is_enabled_once_the_60_seconds_are_over()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.pt-picker-after');
        Queue::fake();
        $this->postStatic($conversation, $this->makeUser(['first_name' => 'Anna']))->assertStatus(302);
        Thread::where('id', $this->auditThreads($conversation)[0]->id)->update(['created_at' => now()->subSeconds(61)]);
        $this->jobRow($this->auditThreads($conversation)[0], $account, WhatsAppMessage::STATUS_SENT);

        $html = $this->picker($conversation, $this->makeUser());

        $buttons = $this->buttons($html);
        $this->assertCount(1, $buttons);
        $this->assertStringNotContainsString(' disabled', $buttons[0]);
        $this->assertStringNotContainsString('data-metawhatsapp-available-at', $html);
    }

    public function test_the_senders_name_is_escaped_in_the_banner_and_the_picker()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.pt-escape');
        Queue::fake();
        $sender = $this->makeUser(['first_name' => '<img src=x>', 'last_name' => '<b>Anna</b>']);
        $this->postStatic($conversation, $sender)->assertStatus(302);
        $viewer = $this->makeUser();

        foreach (['banner' => $this->banner($conversation, $viewer), 'picker' => $this->picker($conversation, $viewer)] as $where => $html) {
            $this->assertStringContainsString('&lt;img src=x&gt; &lt;b&gt;Anna&lt;/b&gt;', $html, $where);
            $this->assertStringNotContainsString('<img src=x>', $html, $where);
            $this->assertStringNotContainsString('<b>Anna</b>', $html, $where);
        }
    }

    // ------------------------------------------------------------------
    // Point 3: a definite failure no longer blocks a resend
    // ------------------------------------------------------------------

    public function test_a_resend_is_allowed_right_after_the_only_row_failed()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.pt-failed');
        Queue::fake();
        $user = $this->makeUser();
        $this->postStatic($conversation, $user)->assertStatus(302);
        $this->jobRow($this->auditThreads($conversation)[0], $account, WhatsAppMessage::STATUS_FAILED);

        $second = $this->postStatic($conversation, $user);

        $second->assertStatus(302);
        $second->assertSessionMissing('errors');
        $second->assertSessionHas('flash_success_floating', __('metawhatsapp::metawhatsapp.template_sent'));
        $this->assertCount(2, $this->auditThreads($conversation));
        Queue::assertPushed(SendWhatsAppTemplate::class, 2);
    }

    public function test_the_banner_is_enabled_right_after_the_only_row_failed()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.pt-failed-banner');
        Queue::fake();
        $this->postStatic($conversation, $this->makeUser())->assertStatus(302);
        $this->jobRow($this->auditThreads($conversation)[0], $account, WhatsAppMessage::STATUS_FAILED);

        $html = $this->banner($conversation, $this->makeUser());

        foreach ($this->buttons($html) as $button) {
            $this->assertStringNotContainsString(' disabled', $button);
        }
        $this->assertStringNotContainsString('data-metawhatsapp-available-at', $html);
    }

    public function test_a_resend_is_refused_while_the_job_has_written_no_row()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.pt-norow');
        Queue::fake();
        $user = $this->makeUser();
        $this->postStatic($conversation, $user)->assertStatus(302);

        $this->assertRefusedAsAlreadySent($this->postStatic($conversation, $user));
        $this->assertCount(1, $this->auditThreads($conversation));
        Queue::assertPushed(SendWhatsAppTemplate::class, 1);
    }

    public function test_a_resend_is_refused_while_the_row_is_sending()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.pt-sending');
        Queue::fake();
        $user = $this->makeUser();
        $this->postStatic($conversation, $user)->assertStatus(302);
        $this->jobRow($this->auditThreads($conversation)[0], $account, WhatsAppMessage::STATUS_SENDING);

        $this->assertRefusedAsAlreadySent($this->postStatic($conversation, $user));
        $this->assertCount(1, $this->auditThreads($conversation));
    }

    public function test_a_resend_is_refused_when_one_row_failed_and_another_is_sending()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.pt-mixed');
        Queue::fake();
        $user = $this->makeUser();
        $this->postStatic($conversation, $user)->assertStatus(302);
        $thread = $this->auditThreads($conversation)[0];
        $this->jobRow($thread, $account, WhatsAppMessage::STATUS_FAILED);
        $this->jobRow($thread, $account, WhatsAppMessage::STATUS_SENDING);

        $this->assertRefusedAsAlreadySent($this->postStatic($conversation, $user));
        $this->assertCount(1, $this->auditThreads($conversation));
    }

    /**
     * An older template still in flight keeps blocking even when a newer one
     * has already failed: the rule is "any template of the last 60 seconds
     * that is not definitely failed", the same set the guard refused before.
     */
    public function test_an_older_pending_template_still_blocks_after_a_newer_one_failed()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.pt-older');
        Queue::fake();
        $user = $this->makeUser();
        $this->postStatic($conversation, $user)->assertStatus(302);
        $first = $this->auditThreads($conversation)[0];
        $this->jobRow($first, $account, WhatsAppMessage::STATUS_FAILED);
        $this->postStatic($conversation, $user)->assertSessionMissing('errors');
        $second = $this->auditThreads($conversation)[1];
        // The first one is back in flight (a retry wrote a new row); the
        // second one failed for good.
        WhatsAppMessage::where('thread_id', $first->id)->update(['status' => WhatsAppMessage::STATUS_SENDING]);
        $this->jobRow($second, $account, WhatsAppMessage::STATUS_FAILED);

        $this->assertRefusedAsAlreadySent($this->postStatic($conversation, $user));
        $this->assertCount(2, $this->auditThreads($conversation));
    }
}
