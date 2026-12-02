<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Conversation;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Modules\MetaWhatsApp\Jobs\ProcessInboundWebhook;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Services\WhatsAppApiClient;
use Modules\MetaWhatsApp\Support\TemplateParameters;
use Modules\MetaWhatsApp\Support\TemplateShapeToken;

/**
 * A template the expired-window banner could not send says why on the
 * conversation page. The refusals went into the `send_template` error bag,
 * which only the picker page prints, so on the conversation the agent
 * pressed the button, the page reloaded and nothing was said.
 *
 * Every test posts through the HTTP route from the conversation page,
 * follows the redirect and reads the page the agent lands on.
 */
class BannerRefusalVisibleTest extends TestCase
{
    use DatabaseTransactions;

    protected function makeAdminUser(): User
    {
        return factory(User::class)->create(['role' => User::ROLE_ADMIN]);
    }

    /** A module conversation with one static template configured. */
    protected function moduleConversation(WhatsAppAccount $account, string $wamid, bool $expired = true): Conversation
    {
        $account->templates = [[
            'id' => 'recover_conversation', 'language' => 'es_ES',
            'display_name' => 'recover_conversation', 'recovery_text' => null,
        ]];
        $account->save();

        (new ProcessInboundWebhook($account->id, $this->inboundPayload($account, $wamid, '34611222333', 'hola')))->handle();
        $msg = WhatsAppMessage::where('wamid', $wamid)->first();
        if ($expired) {
            WhatsAppMessage::where('id', $msg->id)->update(['created_at' => now()->subDay(), 'meta_sent_at' => now()->subDay()]);
        }

        return Conversation::find($msg->conversation_id);
    }

    protected function conversationUrl(Conversation $conversation): string
    {
        // The folder in the query string, or the core redirects to add it.
        return $this->url('/conversation/' . $conversation->id . '?folder_id=' . $conversation->folder_id);
    }

    /** Posts the banner form from the conversation page and returns the page the agent lands on. */
    protected function pressBannerButton(Conversation $conversation, User $user): string
    {
        $response = $this->actingAs($user)
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->from($this->conversationUrl($conversation))
            ->followingRedirects()
            ->post($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-template'));
        $response->assertStatus(200);

        return $response->getContent();
    }

    /**
     * The refusal is shown as an error, exactly once. Counted inside error
     * alerts only: some messages (template_not_configured) are also the
     * banner's own text, which is not a refusal.
     */
    protected function assertShownOnce(string $key, string $html): void
    {
        $message = __('metawhatsapp::metawhatsapp.' . $key);
        preg_match_all('/<div class="alert alert-danger[^"]*">(.*?)<\/div>/s', $html, $m);
        $shown = 0;
        foreach ($m[1] as $alert) {
            if (strpos($alert, $message) !== false || strpos($alert, e($message)) !== false) {
                $shown++;
            }
        }
        $this->assertSame(1, $shown, 'the refusal "' . $key . '" should be shown once, as an error');
    }

    public function test_already_sent_refusal_is_shown_on_the_conversation_page()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->moduleConversation($account, 'wamid.brv-sent');
        $user         = $this->makeAdminUser();
        Queue::fake();

        $this->pressBannerButton($conversation, $user);
        $this->flushSession();
        $html = $this->pressBannerButton($conversation, $user);

        $this->assertShownOnce('template_already_sent', $html);
    }

    public function test_unreadable_credentials_refusal_is_shown_on_the_conversation_page()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->moduleConversation($account, 'wamid.brv-creds');
        // Valid ciphertext for another key: what is left after APP_KEY changes.
        $account->access_token = base64_encode(json_encode([
            'iv'    => base64_encode(random_bytes(16)),
            'value' => base64_encode(random_bytes(32)),
            'mac'   => str_repeat('a', 64),
        ]));
        $account->save();
        Queue::fake();

        $html = $this->pressBannerButton($conversation, $this->makeAdminUser());

        $this->assertShownOnce('templates_picker_credentials_unreadable', $html);
    }

    public function test_window_open_refusal_is_shown_on_the_conversation_page()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->moduleConversation($account, 'wamid.brv-open', false);
        Queue::fake();

        $html = $this->pressBannerButton($conversation, $this->makeAdminUser());

        $this->assertShownOnce('template_window_open', $html);
    }

    public function test_not_configured_refusal_is_shown_on_the_conversation_page()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->moduleConversation($account, 'wamid.brv-none');
        $account->templates = [];
        $account->save();
        Queue::fake();

        $html = $this->pressBannerButton($conversation, $this->makeAdminUser());

        $this->assertShownOnce('template_not_configured', $html);
    }

    /**
     * The live refresh replaces the banner with what the window-state
     * endpoint renders. The refusal is not part of the banner, so the
     * refresh neither removes it nor adds a second copy.
     */
    public function test_window_state_refresh_does_not_repeat_the_refusal()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->moduleConversation($account, 'wamid.brv-live');
        $user         = $this->makeAdminUser();
        Queue::fake();

        $this->pressBannerButton($conversation, $user);
        $this->flushSession();
        $this->pressBannerButton($conversation, $user);

        $response = $this->actingAs($user)
            ->get($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/window-state'));
        $response->assertStatus(200);
        $banner = json_decode($response->getContent(), true)['banner'];

        $message = __('metawhatsapp::metawhatsapp.template_already_sent');
        $this->assertStringNotContainsString($message, $banner);
        $this->assertStringNotContainsString(e($message), $banner);
    }

    /**
     * The picker already prints its refusals from the error bag; a picker
     * refusal must not also float, or the picker would say it twice.
     */
    public function test_picker_refusal_is_still_shown_once_on_the_picker()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->moduleConversation($account, 'wamid.brv-picker');
        $user         = $this->makeAdminUser();
        $this->app->bind(WhatsAppApiClient::class, function ($app, $params) {
            if (!isset($params['account'])) {
                return new \stdClass();
            }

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
        Queue::fake();

        // A first template makes the second one pending.
        $this->pressBannerButton($conversation, $user);
        $this->flushSession();

        $token = TemplateShapeToken::issue(
            $account->id,
            $conversation->id,
            'thanks_plain',
            'ca',
            TemplateParameters::shape(TemplateParameters::describe([['type' => 'BODY', 'text' => 'Thanks']], null))
        );
        $response = $this->actingAs($user)
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->from($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/templates'))
            ->followingRedirects()
            ->post($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-dynamic-template'), ['template_token' => $token]);
        $response->assertStatus(200);

        $this->assertShownOnce('template_already_sent', $response->getContent());
    }
}
