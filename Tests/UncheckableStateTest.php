<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Conversation;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Jobs\ProcessInboundWebhook;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Services\WhatsAppApiClient;

/**
 * #95 and the two #87 follow-ups: the panel and the picker never show a
 * state the module cannot know.
 *
 * - A channel whose credentials cannot be decrypted kept showing the token
 *   date from its last good check, as if it still held (#95).
 * - The picker only failed on an unreadable token: with a readable token
 *   and an unreadable secret it listed templates with send buttons that
 *   every send then refused (#87).
 * - Meta's reason for refusing the unsubscribe reached the floating flash,
 *   which the core prints as HTML, unescaped and uncut (#87).
 */
class UncheckableStateTest extends TestCase
{
    use DatabaseTransactions;

    const ADMIN_KEY = 'metawhatsapp::metawhatsapp.templates_picker_credentials_unreadable';
    const AGENT_KEY = 'metawhatsapp::metawhatsapp.credentials_unreadable_agent';
    const PANEL_KEY = 'metawhatsapp::metawhatsapp.health_token_unreadable';
    const PANEL_EN  = 'Can\'t be checked: the credentials can\'t be decrypted. See above.';

    /** Valid ciphertext for another key: what is left after APP_KEY changes. */
    protected function foreignCiphertext(): string
    {
        return base64_encode(json_encode([
            'iv'    => base64_encode(random_bytes(16)),
            'value' => base64_encode(random_bytes(32)),
            'mac'   => str_repeat('a', 64),
        ]));
    }

    /** A channel whose last good check said the token expires in 30 days. */
    protected function datedAccount(): WhatsAppAccount
    {
        $account = $this->createTestAccount();
        $account->app_id           = '123456789';
        $account->token_checked_at = now()->subDays(3);
        $account->token_expires_at = now()->addDays(30)->setTime(10, 17);
        $account->save();

        return $account;
    }

    protected function panel(WhatsAppAccount $account): string
    {
        $response = $this->actingAs($this->makeAdminUser())
            ->get($this->url('/meta-whatsapp/settings/' . $account->id . '/edit'));
        $response->assertStatus(200);

        return $response->getContent();
    }

    // ------------------------------------------------------------------
    // #95: the panel
    // ------------------------------------------------------------------

    public function test_the_panel_text_exists_in_english()
    {
        $this->assertSame(self::PANEL_EN, __(self::PANEL_KEY));
    }

    public function test_an_unreadable_token_with_old_dates_is_unreadable_and_the_date_is_not_shown()
    {
        $account = $this->datedAccount();
        $date    = $account->token_expires_at->format('Y-m-d H:i');
        $account->access_token = $this->foreignCiphertext();
        $account->save();

        $fresh = $account->fresh();
        $this->assertSame('unreadable', $fresh->tokenExpiryState());
        $this->assertNull($fresh->daysUntilTokenExpiry(), 'an unreadable token still counts down to an expiry');

        $html = $this->panel($account);
        $this->assertStringContainsString(e(self::PANEL_EN), $html);
        $this->assertStringNotContainsString($date, $html, 'the panel repeats a date it cannot vouch for');
    }

    /** MarkoD's worst case: a new token saved next to a secret the APP_KEY cannot read. */
    public function test_a_readable_token_with_an_unreadable_secret_is_unreadable_too()
    {
        $account = $this->datedAccount();
        $date    = $account->token_expires_at->format('Y-m-d H:i');
        $account->app_secret = $this->foreignCiphertext();
        $account->save();

        $this->assertSame('unreadable', $account->fresh()->tokenExpiryState());

        $html = $this->panel($account);
        $this->assertStringContainsString(e(self::PANEL_EN), $html);
        $this->assertStringNotContainsString($date, $html);
    }

    public function test_an_invalid_mark_does_not_hide_that_the_credentials_cannot_be_read()
    {
        $account = $this->datedAccount();
        $account->token_invalid_at = now()->subDay();
        $account->access_token     = $this->foreignCiphertext();
        $account->save();

        $this->assertSame('unreadable', $account->fresh()->tokenExpiryState());
    }

    public function test_no_app_id_stays_unknown_even_when_the_credentials_cannot_be_read()
    {
        $account = $this->createTestAccount();
        $account->app_id       = null;
        $account->access_token = $this->foreignCiphertext();
        $account->save();

        $this->assertSame('unknown', $account->fresh()->tokenExpiryState());
    }

    public function test_readable_credentials_keep_their_date()
    {
        $account = $this->datedAccount();

        $this->assertSame('expires', $account->fresh()->tokenExpiryState());

        $html = $this->panel($account);
        $this->assertStringContainsString($account->token_expires_at->format('Y-m-d H:i'), $html);
        $this->assertStringNotContainsString(e(self::PANEL_EN), $html);
    }

    // ------------------------------------------------------------------
    // #87: the picker with an unreadable secret
    // ------------------------------------------------------------------

    /** Lists one approved template if a client is ever built, and counts them. */
    protected function listing(): \stdClass
    {
        $count = new \stdClass();
        $count->clients = 0;
        $this->app->bind(WhatsAppApiClient::class, function ($app, $params) use ($count) {
            if (!isset($params['account'])) {
                return new \stdClass();
            }
            $count->clients++;

            return new class($params['account']) extends WhatsAppApiClient {
                protected function curlGet(string $url, array $headers): array
                {
                    $rows = [['name' => 'thanks_plain', 'language' => 'en', 'status' => 'APPROVED',
                        'category' => 'UTILITY', 'components' => [['type' => 'BODY', 'text' => 'Thanks']]]];

                    return [
                        'ok' => true, 'body' => json_encode(['data' => $rows, 'paging' => ['cursors' => ['before' => 'B']]]),
                        'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false,
                    ];
                }
            };
        });

        return $count;
    }

    protected function expiredConversation(WhatsAppAccount $account, string $wamid): Conversation
    {
        (new ProcessInboundWebhook($account->id, $this->inboundPayload($account, $wamid, '34611222333', 'hola')))->handle();
        $msg = WhatsAppMessage::where('wamid', $wamid)->first();
        WhatsAppMessage::where('id', $msg->id)->update(['created_at' => now()->subDay(), 'meta_sent_at' => now()->subDay()]);

        return Conversation::find($msg->conversation_id);
    }

    protected function openPicker(User $user, Conversation $conversation): string
    {
        $response = $this->actingAs($user)
            ->get($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/templates'));
        $response->assertStatus(200);

        return $response->getContent();
    }

    public function test_the_picker_with_an_unreadable_secret_shows_the_admin_text_and_no_send_button()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.uc-picker-admin');
        $account->app_secret = $this->foreignCiphertext();
        $account->save();
        $count = $this->listing();

        $html = $this->openPicker($this->makeAdminUser(), $conversation);

        $this->assertStringContainsString(e(__(self::ADMIN_KEY)), $html);
        $this->assertStringNotContainsString('/send-dynamic-template', $html, 'a send form is offered that can only be refused');
        $this->assertStringNotContainsString('thanks_plain', $html, 'templates were listed that no send can use');
        $this->assertSame(0, $count->clients, 'nothing may reach Meta');
    }

    public function test_the_picker_with_an_unreadable_secret_tells_an_agent_to_ask_an_administrator()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.uc-picker-agent');
        $account->app_secret = $this->foreignCiphertext();
        $account->save();
        $agent = factory(User::class)->create(['role' => User::ROLE_USER]);
        $account->mailbox->users()->attach($agent->id);
        $count = $this->listing();

        $html = $this->openPicker($agent, $conversation);

        $this->assertStringContainsString(e(__(self::AGENT_KEY)), $html);
        $this->assertStringNotContainsString(e(__(self::ADMIN_KEY)), $html);
        $this->assertStringNotContainsString('/send-dynamic-template', $html, 'a send form is offered that can only be refused');
        $this->assertSame(0, $count->clients, 'nothing may reach Meta');
    }

    public function test_the_picker_with_readable_credentials_still_lists_templates()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.uc-picker-ok');
        $count        = $this->listing();

        $response = $this->actingAs($this->makeAdminUser())
            ->get($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/templates?refresh=1'));
        $response->assertStatus(200);
        $html = $response->getContent();

        $this->assertStringContainsString('thanks_plain', $html);
        $this->assertStringContainsString('/send-dynamic-template', $html, 'the send-form check would pass on any page');
        $this->assertStringNotContainsString(e(__(self::ADMIN_KEY)), $html);
        $this->assertSame(1, $count->clients);
    }

    /**
     * The agent's control: with readable credentials the same agent, on the
     * same route, gets the list and the send form and neither unreadable
     * text, so the agent test above cannot pass on a page that never lists
     * anything for an agent.
     */
    public function test_the_picker_with_readable_credentials_still_lists_templates_for_an_agent()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.uc-picker-agent-ok');
        $agent = factory(User::class)->create(['role' => User::ROLE_USER]);
        $account->mailbox->users()->attach($agent->id);
        $count = $this->listing();

        $response = $this->actingAs($agent)
            ->get($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/templates?refresh=1'));
        $response->assertStatus(200);
        $html = $response->getContent();

        $this->assertStringContainsString('thanks_plain', $html);
        $this->assertStringContainsString('/send-dynamic-template', $html, 'the send-form check would pass on any page');
        $this->assertStringNotContainsString(e(__(self::AGENT_KEY)), $html);
        $this->assertStringNotContainsString(e(__(self::ADMIN_KEY)), $html);
        $this->assertSame(1, $count->clients);
    }

    // ------------------------------------------------------------------
    // #87: Meta's reason in the teardown flash
    // ------------------------------------------------------------------

    public function test_metas_reason_in_the_teardown_flash_is_escaped_and_cut()
    {
        $reason = '  <b>x</b>' . str_repeat('y', 400);
        $this->app->bind(WhatsAppApiClient::class, function ($app, $params) use ($reason) {
            return new class($params['account'], $reason) extends WhatsAppApiClient {
                private $reason;

                public function __construct($account, $reason)
                {
                    parent::__construct($account);
                    $this->reason = $reason;
                }

                protected function curlSimple(string $method, string $url, array $headers): array
                {
                    return ['ok' => false, 'body' => null, 'http_status' => 400,
                        'error_code' => '100', 'error_message' => $this->reason, 'transient' => false];
                }
            };
        });
        $account = $this->createTestAccount(['waba_id' => 'uc-teardown-' . mt_rand(100000, 999999)]);

        $response = $this->actingAs($this->makeAdminUser())
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->delete($this->url('/meta-whatsapp/settings/' . $account->id));

        $response->assertSessionHas('flash_warning_floating');
        $message = session('flash_warning_floating');
        $this->assertStringNotContainsString('<b>', $message, "Meta's reason reaches the page as HTML");
        // Trimmed, then cut at 300 characters like tokenCheckRefused(): '<b>x</b>' is 8 of them.
        $this->assertStringContainsString('(' . e('<b>x</b>') . str_repeat('y', 292) . ')', $message);
        $this->assertStringNotContainsString(str_repeat('y', 293), $message, "Meta's reason is not cut");
    }
}
