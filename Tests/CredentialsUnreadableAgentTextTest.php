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
 * #87, the agent's text. A channel whose token cannot be decrypted used to
 * tell everyone to "re-enter the token and secret in the channel settings",
 * but the channel settings are admin-only, so an agent who followed it got a
 * 403. An agent is now told to ask an administrator, and the banner shows
 * that instead of template buttons a click could only get refused. An
 * administrator keeps the text that tells them what to do.
 */
class CredentialsUnreadableAgentTextTest extends TestCase
{
    use DatabaseTransactions;

    const ADMIN_KEY = 'metawhatsapp::metawhatsapp.templates_picker_credentials_unreadable';
    const AGENT_KEY = 'metawhatsapp::metawhatsapp.credentials_unreadable_agent';
    const AGENT_EN  = 'This channel\'s credentials can\'t be read. Ask an administrator to re-enter them in the channel settings.';

    /** Valid ciphertext for another key: what is left after APP_KEY changes. */
    protected function foreignCiphertext(): string
    {
        return base64_encode(json_encode([
            'iv'    => base64_encode(random_bytes(16)),
            'value' => base64_encode(random_bytes(32)),
            'mac'   => str_repeat('a', 64),
        ]));
    }

    protected function breakToken(WhatsAppAccount $account): void
    {
        $account->access_token = $this->foreignCiphertext();
        $account->save();
    }

    protected function makeAdminUser(): User
    {
        return factory(User::class)->create(['role' => User::ROLE_ADMIN]);
    }

    /** A non-admin agent who can see the channel's mailbox. */
    protected function makeAgent(WhatsAppAccount $account): User
    {
        $agent = factory(User::class)->create(['role' => User::ROLE_USER]);
        $account->mailbox->users()->attach($agent->id);

        return $agent;
    }

    /**
     * Counts every client built for an account. None should be, so nothing
     * can reach Meta.
     */
    protected function countClients(): \stdClass
    {
        $count = new \stdClass();
        $count->clients = 0;
        $this->app->bind(WhatsAppApiClient::class, function ($app, $params) use ($count) {
            if (!isset($params['account'])) {
                return new \stdClass();
            }
            $count->clients++;

            return new WhatsAppApiClient($params['account']);
        });

        return $count;
    }

    /** A module conversation with one static template and a closed window. */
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

    protected function conversationUrl(Conversation $conversation): string
    {
        // The folder in the query string, or the core redirects to add it.
        return $this->url('/conversation/' . $conversation->id . '?folder_id=' . $conversation->folder_id);
    }

    protected function auditThreads(Conversation $conversation): int
    {
        return Thread::where('conversation_id', $conversation->id)->where('body', 'like', '[WhatsApp template]%')->count();
    }

    public function test_the_agent_text_exists_in_english()
    {
        $this->assertSame(self::AGENT_EN, __(self::AGENT_KEY));
    }

    public function test_an_agent_opening_the_picker_is_told_to_ask_an_administrator()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.cua-picker');
        $agent        = $this->makeAgent($account);
        $this->breakToken($account);
        $count = $this->countClients();

        $response = $this->actingAs($agent)
            ->get($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/templates'));
        $response->assertStatus(200);
        $html = $response->getContent();

        $this->assertStringContainsString(e(self::AGENT_EN), $html);
        $this->assertStringNotContainsString(e(__(self::ADMIN_KEY)), $html);
        $this->assertSame(0, $count->clients, 'nothing may reach Meta');
    }

    public function test_an_admin_opening_the_picker_still_sees_the_admin_text()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.cua-picker-admin');
        $this->breakToken($account);
        $count = $this->countClients();

        $response = $this->actingAs($this->makeAdminUser())
            ->get($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/templates'));
        $response->assertStatus(200);
        $html = $response->getContent();

        $this->assertStringContainsString(e(__(self::ADMIN_KEY)), $html);
        $this->assertStringNotContainsString(e(self::AGENT_EN), $html);
        $this->assertSame(0, $count->clients, 'nothing may reach Meta');
    }

    public function test_an_agent_sending_from_the_banner_is_told_to_ask_an_administrator()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.cua-banner');
        $agent        = $this->makeAgent($account);
        $this->breakToken($account);
        $count = $this->countClients();

        Queue::fake();
        $response = $this->actingAs($agent)
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->from($this->conversationUrl($conversation))
            ->post($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-template'));

        $response->assertStatus(302);
        $response->assertSessionHasErrors(['send_template' => self::AGENT_EN]);
        Queue::assertNotPushed(SendWhatsAppTemplate::class);
        $this->assertSame(0, $this->auditThreads($conversation));
        $this->assertSame(0, $count->clients, 'nothing may reach Meta');
    }

    public function test_an_agent_sending_from_the_picker_is_told_to_ask_an_administrator()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.cua-dynamic');
        $agent        = $this->makeAgent($account);
        $token        = TemplateShapeToken::issue(
            $account->id,
            $conversation->id,
            'thanks_plain',
            'ca',
            TemplateParameters::shape(TemplateParameters::describe([['type' => 'BODY', 'text' => 'Thanks']], null))
        );
        $this->breakToken($account);
        $count = $this->countClients();

        Queue::fake();
        $response = $this->actingAs($agent)
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->from($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/templates'))
            ->post(
                $this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-dynamic-template'),
                ['template_token' => $token]
            );

        $response->assertStatus(302);
        $response->assertSessionHasErrors(['send_template' => self::AGENT_EN]);
        Queue::assertNotPushed(SendWhatsAppTemplate::class);
        $this->assertSame(0, $this->auditThreads($conversation));
        $this->assertSame(0, $count->clients, 'nothing may reach Meta');
    }

    public function test_the_conversation_page_shows_an_agent_the_message_instead_of_template_buttons()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.cua-page');
        $agent        = $this->makeAgent($account);
        $this->breakToken($account);
        $count = $this->countClients();

        $response = $this->actingAs($agent)->get($this->conversationUrl($conversation));
        $response->assertStatus(200);
        $html = $response->getContent();

        $this->assertStringContainsString(e(self::AGENT_EN), $html);
        $this->assertStringNotContainsString(e(__(self::ADMIN_KEY)), $html);
        $this->assertStringNotContainsString('/send-template"', $html, 'no template button may be offered');
        $this->assertStringNotContainsString(
            route('metawhatsapp.edit', ['id' => $account->id]),
            $html,
            'an agent may not be linked to the admin-only channel settings'
        );
        $this->assertSame(0, $count->clients, 'nothing may reach Meta');
    }

    public function test_the_conversation_page_shows_an_admin_the_admin_text_linked_to_the_settings()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.cua-page-admin');
        $this->breakToken($account);

        $response = $this->actingAs($this->makeAdminUser())->get($this->conversationUrl($conversation));
        $response->assertStatus(200);
        $html = $response->getContent();

        $this->assertStringContainsString(e(__(self::ADMIN_KEY)), $html);
        $this->assertStringNotContainsString('/send-template"', $html, 'no template button may be offered');
        $this->assertStringContainsString(route('metawhatsapp.edit', ['id' => $account->id]), $html);
        $this->assertStringNotContainsString(
            route('metawhatsapp.browse_templates', ['id' => $conversation->id]),
            $html,
            'the picker cannot list or send anything either, as for a stopped channel'
        );
    }

    public function test_the_conversation_page_keeps_the_template_buttons_when_credentials_are_readable()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.cua-page-ok');
        $agent        = $this->makeAgent($account);

        $response = $this->actingAs($agent)->get($this->conversationUrl($conversation));
        $response->assertStatus(200);
        $html = $response->getContent();

        $this->assertStringContainsString('/send-template"', $html);
        $this->assertStringNotContainsString(e(self::AGENT_EN), $html);
    }
}
