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
use Modules\MetaWhatsApp\Support\PendingTemplate;

/**
 * #86, MarkoD's point 4: a slow queue must not let two templates out.
 *
 * FreeScout's worker runs from cron, so a template job often starts more
 * than a minute after the agent clicked. A template is therefore pending
 * until Meta answers (a `sent`, `delivered` or `read` row), and only then
 * for the usual 60 seconds, or until PendingTemplate::CEILING passes. After
 * the ceiling an unanswered template no longer blocks, and the banner and
 * the picker say it is still unconfirmed.
 */
class PendingTemplateCeilingTest extends TestCase
{
    use DatabaseTransactions;

    protected function makeUser(array $attributes = []): User
    {
        return factory(User::class)->create(array_merge(['role' => User::ROLE_ADMIN], $attributes));
    }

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

    /** Sends one template as $user and moves its audit thread $seconds into the past. */
    protected function sentAgo(Conversation $conversation, User $user, int $seconds): Thread
    {
        $this->postStatic($conversation, $user)->assertStatus(302);
        $thread = Thread::where('conversation_id', $conversation->id)
            ->where('body', 'like', '[WhatsApp template]%')
            ->orderByDesc('id')
            ->first();
        Thread::where('id', $thread->id)->update(['created_at' => now()->subSeconds($seconds)]);

        return Thread::find($thread->id);
    }

    protected function jobRow(Thread $thread, WhatsAppAccount $account, string $status): void
    {
        WhatsAppMessage::create([
            'wamid'           => 'wamid.ceiling-' . uniqid('', true),
            'account_id'      => $account->id,
            'conversation_id' => $thread->conversation_id,
            'thread_id'       => $thread->id,
            'contact_phone'   => '+34611222333',
            'direction'       => WhatsAppMessage::DIRECTION_OUTBOUND,
            'status'          => $status,
        ]);
    }

    protected function windowState(Conversation $conversation, User $viewer): array
    {
        $response = $this->actingAs($viewer)
            ->get($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/window-state'));
        $response->assertStatus(200);

        return json_decode($response->getContent(), true);
    }

    protected function banner(Conversation $conversation, User $viewer): string
    {
        return $this->windowState($conversation, $viewer)['banner'];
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

    protected function buttons(string $html): array
    {
        preg_match_all('/<button type="submit"[^>]*>/', $html, $m);

        return $m[0];
    }

    protected function assertAllDisabled(string $html, string $where = ''): void
    {
        $buttons = $this->buttons($html);
        $this->assertNotEmpty($buttons, $where);
        foreach ($buttons as $button) {
            $this->assertStringContainsString(' disabled', $button, $where);
        }
    }

    protected function assertAllEnabled(string $html, string $where = ''): void
    {
        $buttons = $this->buttons($html);
        $this->assertNotEmpty($buttons, $where);
        foreach ($buttons as $button) {
            $this->assertStringNotContainsString(' disabled', $button, $where);
        }
    }

    protected function assertRefused($response): void
    {
        $response->assertStatus(302);
        $response->assertSessionHasErrors(['send_template' => __('metawhatsapp::metawhatsapp.template_already_sent')]);
        Queue::assertPushed(SendWhatsAppTemplate::class, 1);
    }

    protected function assertAllowed($response): void
    {
        $response->assertStatus(302);
        $response->assertSessionMissing('errors');
        $response->assertSessionHas('flash_success_floating', __('metawhatsapp::metawhatsapp.template_sent'));
        Queue::assertPushed(SendWhatsAppTemplate::class, 2);
    }

    protected function unconfirmedLine(Thread $thread, User $viewer, string $user): string
    {
        $time = User::dateFormat($thread->created_at->copy(), 'H:i', $viewer);

        return e(__('metawhatsapp::metawhatsapp.template_unconfirmed_line', ['user' => $user, 'time' => $time]));
    }

    // ------------------------------------------------------------------
    // The send guard
    // ------------------------------------------------------------------

    public function test_a_template_with_no_row_still_blocks_at_90_seconds()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.ceil-norow-90');
        Queue::fake();
        $user = $this->makeUser();
        $this->sentAgo($conversation, $user, 90);

        $this->assertRefused($this->postStatic($conversation, $user));
    }

    public function test_a_template_still_sending_blocks_at_90_seconds()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.ceil-sending-90');
        Queue::fake();
        $user = $this->makeUser();
        $this->jobRow($this->sentAgo($conversation, $user, 90), $account, WhatsAppMessage::STATUS_SENDING);

        $this->assertRefused($this->postStatic($conversation, $user));
    }

    public function test_a_template_meta_accepted_no_longer_blocks_at_90_seconds()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.ceil-sent-90');
        Queue::fake();
        $user = $this->makeUser();
        $this->jobRow($this->sentAgo($conversation, $user, 90), $account, WhatsAppMessage::STATUS_SENT);

        $this->assertAllowed($this->postStatic($conversation, $user));
    }

    public function test_a_template_that_definitely_failed_does_not_block_at_10_seconds()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.ceil-failed-10');
        Queue::fake();
        $user   = $this->makeUser();
        $thread = $this->sentAgo($conversation, $user, 10);
        $this->jobRow($thread, $account, WhatsAppMessage::STATUS_FAILED);
        $this->jobRow($thread, $account, WhatsAppMessage::STATUS_FAILED);

        $this->assertAllowed($this->postStatic($conversation, $user));
    }

    public function test_a_template_with_no_row_stops_blocking_after_the_ceiling_and_is_shown_as_unconfirmed()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.ceil-norow-601');
        Queue::fake();
        $sender = $this->makeUser(['first_name' => 'Anna', 'last_name' => 'Sender']);
        $viewer = $this->makeUser();
        $thread = $this->sentAgo($conversation, $sender, PendingTemplate::CEILING + 1);

        $line = $this->unconfirmedLine($thread, $viewer, 'Anna Sender');
        $banner = $this->banner($conversation, $viewer);
        $this->assertStringContainsString($line, $banner);
        $this->assertAllEnabled($banner, 'banner');
        $picker = $this->picker($conversation, $viewer);
        $this->assertStringContainsString($line, $picker);
        $this->assertAllEnabled($picker, 'picker');

        $this->assertAllowed($this->postStatic($conversation, $sender));
    }

    public function test_a_template_still_sending_stops_blocking_after_the_ceiling_and_is_shown_as_unconfirmed()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.ceil-sending-601');
        Queue::fake();
        $sender = $this->makeUser(['first_name' => 'Anna', 'last_name' => 'Sender']);
        $viewer = $this->makeUser();
        $thread = $this->sentAgo($conversation, $sender, PendingTemplate::CEILING + 1);
        $this->jobRow($thread, $account, WhatsAppMessage::STATUS_SENDING);

        $line = $this->unconfirmedLine($thread, $viewer, 'Anna Sender');
        $banner = $this->banner($conversation, $viewer);
        $this->assertStringContainsString($line, $banner);
        $this->assertAllEnabled($banner, 'banner');
        $picker = $this->picker($conversation, $viewer);
        $this->assertStringContainsString($line, $picker);
        $this->assertAllEnabled($picker, 'picker');

        $this->assertAllowed($this->postStatic($conversation, $sender));
    }

    public function test_the_unconfirmed_line_escapes_the_senders_name()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.ceil-escape');
        Queue::fake();
        $sender = $this->makeUser(['first_name' => '<img src=x>', 'last_name' => '<b>Anna</b>']);
        $this->sentAgo($conversation, $sender, PendingTemplate::CEILING + 1);
        $viewer = $this->makeUser();

        foreach (['banner' => $this->banner($conversation, $viewer), 'picker' => $this->picker($conversation, $viewer)] as $where => $html) {
            $this->assertStringContainsString('&lt;img src=x&gt; &lt;b&gt;Anna&lt;/b&gt;', $html, $where);
            $this->assertStringNotContainsString('<img src=x>', $html, $where);
        }
    }

    public function test_a_template_meta_accepted_is_not_shown_as_unconfirmed_after_the_ceiling()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.ceil-sent-601');
        Queue::fake();
        $sender = $this->makeUser(['first_name' => 'Anna', 'last_name' => 'Sender']);
        $viewer = $this->makeUser();
        $thread = $this->sentAgo($conversation, $sender, PendingTemplate::CEILING + 1);
        $this->jobRow($thread, $account, WhatsAppMessage::STATUS_SENT);

        $this->assertStringNotContainsString($this->unconfirmedLine($thread, $viewer, 'Anna Sender'), $this->banner($conversation, $viewer));
    }

    // ------------------------------------------------------------------
    // The banner, and how the page learns that Meta answered
    // ------------------------------------------------------------------

    public function test_the_banner_at_90_seconds_with_no_row_is_disabled_until_the_ceiling_and_asks_to_be_checked()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.ceil-banner-90');
        Queue::fake();
        $thread = $this->sentAgo($conversation, $this->makeUser(), 90);

        $html = $this->banner($conversation, $this->makeUser());

        $this->assertAllDisabled($html);
        $this->assertStringContainsString(
            'data-metawhatsapp-available-at="' . $thread->created_at->copy()->addSeconds(PendingTemplate::CEILING)->toIso8601String() . '"',
            $html
        );
        // While nobody knows whether Meta accepted it, the page asks the
        // window-state endpoint again instead of waiting the whole ceiling.
        $this->assertStringContainsString(
            'data-metawhatsapp-pending-check="' . e(route('metawhatsapp.window_state', ['id' => $conversation->id])) . '"',
            $html
        );
    }

    public function test_the_banner_is_enabled_once_the_row_becomes_sent()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.ceil-banner-sent');
        Queue::fake();
        $thread = $this->sentAgo($conversation, $this->makeUser(), 90);
        $this->jobRow($thread, $account, WhatsAppMessage::STATUS_SENDING);
        $viewer = $this->makeUser();
        $this->assertAllDisabled($this->banner($conversation, $viewer), 'before Meta answered');

        WhatsAppMessage::where('thread_id', $thread->id)->update(['status' => WhatsAppMessage::STATUS_SENT]);

        $html = $this->banner($conversation, $viewer);
        $this->assertAllEnabled($html, 'after Meta answered');
        $this->assertStringNotContainsString('data-metawhatsapp-available-at', $html);
        $this->assertStringNotContainsString('data-metawhatsapp-pending-check', $html);
    }

    public function test_a_template_meta_accepted_moments_ago_still_waits_the_60_seconds_without_a_check()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.ceil-banner-sent-10');
        Queue::fake();
        $thread = $this->sentAgo($conversation, $this->makeUser(), 10);
        $this->jobRow($thread, $account, WhatsAppMessage::STATUS_DELIVERED);

        $html = $this->banner($conversation, $this->makeUser());

        $this->assertAllDisabled($html);
        $this->assertStringContainsString(
            'data-metawhatsapp-available-at="' . $thread->created_at->copy()->addSeconds(PendingTemplate::SECONDS)->toIso8601String() . '"',
            $html
        );
        $this->assertStringNotContainsString('data-metawhatsapp-pending-check', $html);
    }

    public function test_the_window_state_endpoint_says_when_the_pending_template_stops_blocking()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.ceil-endpoint');
        Queue::fake();
        $thread = $this->sentAgo($conversation, $this->makeUser(), 30);
        $viewer = $this->makeUser();

        $this->assertSame([
            'available_at' => $thread->created_at->copy()->addSeconds(PendingTemplate::CEILING)->toIso8601String(),
            'unresolved'   => true,
        ], $this->windowState($conversation, $viewer)['pending']);

        $this->jobRow($thread, $account, WhatsAppMessage::STATUS_SENT);
        $this->assertSame([
            'available_at' => $thread->created_at->copy()->addSeconds(PendingTemplate::SECONDS)->toIso8601String(),
            'unresolved'   => false,
        ], $this->windowState($conversation, $viewer)['pending']);

        Thread::where('id', $thread->id)->update(['created_at' => now()->subSeconds(90)]);
        $this->assertNull($this->windowState($conversation, $viewer)['pending']);
    }

    public function test_the_picker_at_90_seconds_with_no_row_is_disabled_until_the_ceiling_and_asks_to_be_checked()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.ceil-picker-90');
        Queue::fake();
        $thread = $this->sentAgo($conversation, $this->makeUser(), 90);

        $html = $this->picker($conversation, $this->makeUser());

        $this->assertAllDisabled($html);
        $this->assertStringContainsString(
            'data-metawhatsapp-available-at="' . $thread->created_at->copy()->addSeconds(PendingTemplate::CEILING)->toIso8601String() . '"',
            $html
        );
        $this->assertStringContainsString(
            'data-metawhatsapp-pending-check="' . e(route('metawhatsapp.window_state', ['id' => $conversation->id])) . '"',
            $html
        );
    }

    /**
     * A newer template that definitely failed reached nobody, so it must not
     * hide the older one Meta never answered for (found by our review of
     * 3.4.0): the agent would otherwise send that one again without the
     * warning that it may already have arrived.
     */
    public function test_a_newer_failed_template_does_not_hide_an_older_unconfirmed_one()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.ceil-hidden');
        Queue::fake();
        $sender = $this->makeUser(['first_name' => 'Anna', 'last_name' => 'Sender']);
        $viewer = $this->makeUser();
        $older  = $this->sentAgo($conversation, $sender, PendingTemplate::CEILING + 120);
        $this->jobRow($older, $account, WhatsAppMessage::STATUS_SENDING);
        $newer  = $this->sentAgo($conversation, $sender, 30);
        $this->jobRow($newer, $account, WhatsAppMessage::STATUS_FAILED);

        $line = $this->unconfirmedLine($older, $viewer, 'Anna Sender');
        $this->assertStringContainsString($line, $this->banner($conversation, $viewer));
        $this->assertStringContainsString($line, $this->picker($conversation, $viewer));
    }
}
