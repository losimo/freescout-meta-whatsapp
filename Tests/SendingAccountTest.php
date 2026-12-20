<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Conversation;
use App\Mailbox;
use App\Thread;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Modules\MetaWhatsApp\Jobs\ProcessInboundWebhook;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppTemplate;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Services\WhatsAppApiClient;
use Modules\MetaWhatsApp\Support\ConversationAccount;
use Modules\MetaWhatsApp\Support\TemplateParameters;
use Modules\MetaWhatsApp\Support\TemplateShapeToken;

/**
 * One sending account (#103, point 1): the account of the mailbox the
 * conversation is in now. The banner, the clock, the picker, the template
 * POST and the window-state endpoint all take it from
 * ConversationAccount::sending(), the same account the reply leaves from,
 * and only for a conversation with module rows (any direction).
 */
class SendingAccountTest extends TestCase
{
    use DatabaseTransactions;

    private function accountWithTemplate(string $templateId = 'recover_conversation'): WhatsAppAccount
    {
        $account = $this->createTestAccount();
        $account->templates = [[
            'id' => $templateId, 'language' => 'en',
            'display_name' => $templateId, 'recovery_text' => null,
        ]];
        $account->save();

        return $account;
    }

    /** A conversation the customer wrote to $account a day ago (window closed). */
    private function expiredConversation(WhatsAppAccount $account, string $wamid): Conversation
    {
        (new ProcessInboundWebhook($account->id, $this->inboundPayload($account, $wamid, '34611222333', 'hola')))->handle();
        $msg = WhatsAppMessage::where('wamid', $wamid)->first();
        WhatsAppMessage::where('id', $msg->id)->update(['created_at' => now()->subDay(), 'meta_sent_at' => now()->subDay()]);

        return Conversation::find($msg->conversation_id);
    }

    private function moveTo(Conversation $conversation, int $mailboxId): Conversation
    {
        $conversation->mailbox_id = $mailboxId;
        $conversation->save();

        return Conversation::find($conversation->id);
    }

    private function emailMailbox(): Mailbox
    {
        $mailbox = new Mailbox();
        $mailbox->name       = 'PHPUnit e-mail';
        $mailbox->email      = 'support-' . mt_rand(100000, 999999) . '@example.com';
        $mailbox->out_method = Mailbox::OUT_METHOD_PHP_MAIL;
        $mailbox->in_server  = '';
        $mailbox->out_server = '';
        $mailbox->save();

        return $mailbox;
    }

    private function admin(): User
    {
        return factory(User::class)->create(['role' => User::ROLE_ADMIN]);
    }

    private function hookOutput(string $hook, Conversation $conversation): string
    {
        ob_start();
        \Eventy::action($hook, $conversation, $conversation->mailbox);

        return (string) ob_get_clean();
    }

    private function postBanner(Conversation $conversation, array $form = [])
    {
        return $this->actingAs($this->admin())
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->from($this->url('/conversation/' . $conversation->id))
            ->post($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-template'), $form);
    }

    private function jobProperty($job, string $name)
    {
        $prop = (new \ReflectionObject($job))->getProperty($name);
        $prop->setAccessible(true);

        return $prop->getValue($job);
    }

    private function auditThreadExists(Conversation $conversation): bool
    {
        return Thread::where('conversation_id', $conversation->id)
            ->where('body', 'like', '[WhatsApp template]%')
            ->exists();
    }

    private function listing(array $rows): void
    {
        $this->app->bind(WhatsAppApiClient::class, function ($app, $params) use ($rows) {
            return new class($params['account'], $rows) extends WhatsAppApiClient {
                private $rows;
                public function __construct($account, $rows)
                {
                    parent::__construct($account);
                    $this->rows = $rows;
                }
                protected function curlGet(string $url, array $headers): array
                {
                    return [
                        'ok' => true, 'body' => json_encode(['data' => $this->rows, 'paging' => ['cursors' => ['before' => 'B']]]),
                        'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false,
                    ];
                }
            };
        });
    }

    public function test_sending_is_the_current_mailboxs_account_and_has_module_rows_any_direction()
    {
        $a = $this->accountWithTemplate();
        $b = $this->accountWithTemplate();
        $conversation = $this->expiredConversation($a, 'wamid.sa-rule');

        $this->assertSame($a->id, ConversationAccount::sending($conversation)->id);
        $this->assertTrue(ConversationAccount::hasModuleRows($conversation));

        $moved = $this->moveTo($conversation, $b->mailbox_id);
        $this->assertSame($b->id, ConversationAccount::sending($moved)->id);
        $this->assertTrue(ConversationAccount::hasModuleRows($moved));

        // Outbound rows count too, the rule the clock has always used.
        WhatsAppMessage::where('conversation_id', $moved->id)->update(['direction' => WhatsAppMessage::DIRECTION_OUTBOUND]);
        $this->assertTrue(ConversationAccount::hasModuleRows($moved));

        $email = $this->moveTo($moved, $this->emailMailbox()->id);
        $this->assertNull(ConversationAccount::sending($email));
    }

    public function test_an_inactive_account_is_still_the_sending_account()
    {
        $account = $this->createTestAccount(['is_active' => false]);
        $conversation = new Conversation();
        $conversation->mailbox_id = $account->mailbox_id;

        $this->assertSame($account->id, ConversationAccount::sending($conversation)->id);
    }

    public function test_a_moved_conversation_shows_the_banner_and_sends_templates_from_the_new_account()
    {
        $a = $this->accountWithTemplate('recover_a');
        $b = $this->accountWithTemplate('recover_b');
        $conversation = $this->moveTo($this->expiredConversation($a, 'wamid.sa-moved'), $b->mailbox_id);

        $banner = $this->hookOutput('conversation.after_subject_block', $conversation);
        $this->assertStringContainsString('recover_b', $banner, 'The banner must offer the new account\'s templates.');
        $this->assertStringNotContainsString('recover_a', $banner);
        $this->assertStringContainsString('name="account_id" value="' . $b->id . '"', $banner);

        Queue::fake();
        $response = $this->postBanner($conversation, [
            'template_id' => 'recover_b', 'template_language' => 'en', 'account_id' => (string) $b->id,
        ]);
        $response->assertStatus(302);
        $this->assertNull(app('session.store')->get('errors'));

        Queue::assertPushed(SendWhatsAppTemplate::class, function ($job) use ($b) {
            return $this->jobProperty($job, 'accountId') === $b->id
                && $this->jobProperty($job, 'toPhone') === '+34611222333';
        });
    }

    public function test_the_banner_the_endpoint_the_picker_and_the_post_use_one_account()
    {
        $a = $this->accountWithTemplate('recover_a');
        $b = $this->accountWithTemplate('recover_b');
        $conversation = $this->moveTo($this->expiredConversation($a, 'wamid.sa-one'), $b->mailbox_id);

        // The window-state endpoint renders the banner from B.
        $json = json_decode($this->actingAs($this->admin())
            ->get($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/window-state'))
            ->assertStatus(200)->getContent(), true);
        $this->assertStringContainsString('recover_b', $json['banner']);
        $this->assertStringContainsString('name="account_id" value="' . $b->id . '"', $json['banner']);

        // The picker signs its tokens for B.
        $this->listing([['name' => 'picker_tpl', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'UTILITY',
            'components' => [['type' => 'BODY', 'text' => 'Hello']]]]);
        $html = $this->actingAs($this->admin())
            ->get($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/templates?refresh=1'))
            ->assertStatus(200)->getContent();
        $this->assertSame(1, preg_match('/name="template_token" value="([^"]+)"/', $html, $m));
        $token = html_entity_decode($m[1], ENT_QUOTES);
        $this->assertNotNull(TemplateShapeToken::read($token, $b->id, $conversation->id));
        $this->assertNull(TemplateShapeToken::read($token, $a->id, $conversation->id));

        // The picker's POST sends from B.
        Queue::fake();
        $this->actingAs($this->admin())
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-dynamic-template'), ['template_token' => $token])
            ->assertStatus(302);
        Queue::assertPushed(SendWhatsAppTemplate::class, function ($job) use ($b) {
            return $this->jobProperty($job, 'accountId') === $b->id;
        });
    }

    public function test_the_reply_and_the_rest_ask_the_same_function()
    {
        $provider   = file_get_contents(__DIR__ . '/../Providers/MetaWhatsAppServiceProvider.php');
        $controller = file_get_contents(__DIR__ . '/../Http/Controllers/MetaWhatsAppController.php');

        $this->assertStringContainsString('ConversationAccount::sending($current)', $provider, 'The reply hook must ask ConversationAccount::sending().');
        $this->assertStringContainsString('ConversationAccount::sending(', $controller);
        // No account read from "any row of the conversation" is left.
        foreach (['provider' => $provider, 'controller' => $controller] as $name => $source) {
            $this->assertSame(0, preg_match("/WhatsAppMessage::where\\('conversation_id',[^;]*->value\\('account_id'\\)/s", $source), $name . ' still takes the account of any row.');
        }
    }

    public function test_a_module_conversation_in_an_email_mailbox_shows_nothing_and_the_endpoints_404()
    {
        $a = $this->accountWithTemplate();
        $conversation = $this->moveTo($this->expiredConversation($a, 'wamid.sa-email'), $this->emailMailbox()->id);

        $this->assertStringNotContainsString('metawhatsapp', $this->hookOutput('conversation.after_subject_block', $conversation));
        $this->assertStringNotContainsString('metawhatsapp', $this->hookOutput('conversation.after_subject', $conversation));

        $this->actingAs($this->admin())
            ->get($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/window-state'))
            ->assertStatus(404);
        $this->actingAs($this->admin())
            ->get($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/templates'))
            ->assertStatus(404);

        Queue::fake();
        $this->postBanner($conversation)->assertStatus(404);
        Queue::assertNotPushed(SendWhatsAppTemplate::class);
    }

    public function test_a_conversation_with_module_rows_in_a_mailbox_whose_account_was_removed_offers_nothing()
    {
        $a = $this->accountWithTemplate();
        $conversation = $this->expiredConversation($a, 'wamid.sa-noaccount');
        // The mailbox stays, its account goes; the message rows stay too.
        WhatsAppAccount::where('id', $a->id)->delete();
        $conversation = Conversation::find($conversation->id);

        $this->assertTrue(ConversationAccount::hasModuleRows($conversation));
        $this->assertNull(ConversationAccount::sending($conversation));
        $this->assertStringNotContainsString('metawhatsapp', $this->hookOutput('conversation.after_subject_block', $conversation));
        $this->assertStringNotContainsString('metawhatsapp', $this->hookOutput('conversation.after_subject', $conversation));

        $this->actingAs($this->admin())
            ->get($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/window-state'))
            ->assertStatus(404);
        $this->actingAs($this->admin())
            ->get($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/templates'))
            ->assertStatus(404);

        Queue::fake();
        $this->postBanner($conversation, ['template_id' => 'recover_conversation', 'template_language' => 'en'])->assertStatus(404);
        $this->actingAs($this->admin())
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-dynamic-template'), ['template_token' => 'x'])
            ->assertStatus(404);
        Queue::assertNotPushed(SendWhatsAppTemplate::class);
        $this->assertFalse($this->auditThreadExists($conversation));
    }

    public function test_a_conversation_without_module_rows_in_a_whatsapp_mailbox_shows_no_banner()
    {
        $a = $this->accountWithTemplate();
        $conversation = $this->expiredConversation($a, 'wamid.sa-norows');
        WhatsAppMessage::where('conversation_id', $conversation->id)->delete();

        $this->assertFalse(ConversationAccount::hasModuleRows($conversation));
        $this->assertStringNotContainsString('metawhatsapp', $this->hookOutput('conversation.after_subject_block', $conversation));
        $this->assertStringNotContainsString('metawhatsapp', $this->hookOutput('conversation.after_subject', $conversation));

        $this->actingAs($this->admin())
            ->get($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/window-state'))
            ->assertStatus(404);

        Queue::fake();
        $this->postBanner($conversation, ['account_id' => (string) $a->id])->assertStatus(404);
        Queue::assertNotPushed(SendWhatsAppTemplate::class);
    }

    public function test_an_inactive_account_gives_todays_channel_inactive_note()
    {
        $a = $this->accountWithTemplate();
        $conversation = $this->expiredConversation($a, 'wamid.sa-inactive');
        WhatsAppAccount::where('id', $a->id)->update(['is_active' => false]);

        $banner = $this->hookOutput('conversation.after_subject_block', $conversation);
        $this->assertStringContainsString(__('metawhatsapp::metawhatsapp.account_inactive_banner'), $banner);

        Queue::fake();
        $this->postBanner($conversation, ['account_id' => (string) $a->id])->assertStatus(302);

        $queued = Queue::pushed(SendWhatsAppTemplate::class)->first();
        $this->assertNotNull($queued, 'Today the POST queues and the job leaves the note.');
        $this->assertSame($a->id, $this->jobProperty($queued, 'accountId'));

        $queued->handle();
        $failed = WhatsAppMessage::where('conversation_id', $conversation->id)
            ->where('status', WhatsAppMessage::STATUS_FAILED)->first();
        $this->assertNotNull($failed);
        $this->assertSame('account_inactive', $failed->error_code);
    }

    public function test_a_banner_for_one_account_is_refused_after_the_conversation_moved_to_another()
    {
        $a = $this->accountWithTemplate('recover_conversation');
        $b = $this->accountWithTemplate('recover_conversation');
        $conversation = $this->expiredConversation($a, 'wamid.sa-stale');

        $banner = $this->hookOutput('conversation.after_subject_block', $conversation);
        $this->assertStringContainsString('name="account_id" value="' . $a->id . '"', $banner);

        $conversation = $this->moveTo($conversation, $b->mailbox_id);

        Queue::fake();
        $response = $this->postBanner($conversation, [
            'template_id' => 'recover_conversation', 'template_language' => 'en', 'account_id' => (string) $a->id,
        ]);

        $response->assertStatus(302);
        $this->assertSame(__('metawhatsapp::metawhatsapp.template_account_changed'), session('flash_error_floating'));
        Queue::assertNotPushed(SendWhatsAppTemplate::class);
        $this->assertFalse($this->auditThreadExists($conversation));
    }

    public function test_a_banner_post_after_the_conversation_left_every_whatsapp_mailbox_is_refused_with_the_note()
    {
        $a = $this->accountWithTemplate();
        $conversation = $this->moveTo($this->expiredConversation($a, 'wamid.sa-left'), $this->emailMailbox()->id);

        Queue::fake();
        $response = $this->postBanner($conversation, [
            'template_id' => 'recover_conversation', 'template_language' => 'en', 'account_id' => (string) $a->id,
        ]);

        $response->assertStatus(302);
        $this->assertSame(__('metawhatsapp::metawhatsapp.template_account_changed'), session('flash_error_floating'));
        Queue::assertNotPushed(SendWhatsAppTemplate::class);
        $this->assertFalse($this->auditThreadExists($conversation));
    }

    public function test_a_banner_post_with_an_unreadable_account_field_is_refused()
    {
        $a = $this->accountWithTemplate();
        $conversation = $this->expiredConversation($a, 'wamid.sa-garbage');

        Queue::fake();
        $response = $this->postBanner($conversation, [
            'template_id' => 'recover_conversation', 'template_language' => 'en', 'account_id' => ['x'],
        ]);

        $response->assertStatus(302);
        $this->assertSame(__('metawhatsapp::metawhatsapp.template_account_changed'), session('flash_error_floating'));
        Queue::assertNotPushed(SendWhatsAppTemplate::class);
    }

    public function test_a_picker_token_for_the_old_account_is_refused_after_a_move()
    {
        $a = $this->accountWithTemplate();
        $b = $this->accountWithTemplate();
        $conversation = $this->expiredConversation($a, 'wamid.sa-picker');
        $components = [['type' => 'BODY', 'text' => 'Hello']];
        $token = TemplateShapeToken::issue($a->id, $conversation->id, 'picker_tpl', 'en',
            TemplateParameters::shape(TemplateParameters::describe($components, null)));

        $conversation = $this->moveTo($conversation, $b->mailbox_id);

        Queue::fake();
        $response = $this->actingAs($this->admin())
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->from($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/templates'))
            ->post($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-dynamic-template'), ['template_token' => $token]);

        $response->assertStatus(302);
        $response->assertSessionHasErrors(['send_template' => __('metawhatsapp::metawhatsapp.template_picker_reload')]);
        Queue::assertNotPushed(SendWhatsAppTemplate::class);
    }

    public function test_rows_of_an_account_that_no_longer_exists_use_the_mailboxs_account()
    {
        $b = $this->accountWithTemplate('recover_b');
        $conversation = $this->expiredConversation($b, 'wamid.sa-gone');
        // The rows belong to an account that has been removed since.
        $gone = (int) WhatsAppAccount::max('id') + 1000;
        WhatsAppMessage::where('conversation_id', $conversation->id)->update(['account_id' => $gone]);

        $this->assertSame($b->id, ConversationAccount::sending($conversation)->id);

        $banner = $this->hookOutput('conversation.after_subject_block', $conversation);
        $this->assertStringContainsString('recover_b', $banner);
        $this->assertStringContainsString('name="account_id" value="' . $b->id . '"', $banner);

        Queue::fake();
        $this->postBanner($conversation, [
            'template_id' => 'recover_b', 'template_language' => 'en', 'account_id' => (string) $b->id,
        ])->assertStatus(302);
        Queue::assertPushed(SendWhatsAppTemplate::class, function ($job) use ($b) {
            return $this->jobProperty($job, 'accountId') === $b->id;
        });
    }
}
