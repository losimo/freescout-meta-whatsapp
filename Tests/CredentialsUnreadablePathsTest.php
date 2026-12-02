<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Conversation;
use App\Customer;
use App\Thread;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Modules\MetaWhatsApp\Jobs\ProcessInboundWebhook;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppMedia;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppMessage;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppTemplate;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Services\WhatsAppApiClient;
use Modules\MetaWhatsApp\Support\TemplateParameters;
use Modules\MetaWhatsApp\Support\TemplateShapeToken;

/**
 * #87, beyond the picker. A channel whose stored token or secret cannot be
 * decrypted (APP_KEY changed, or the database came from another install)
 * used to answer with a 500 on the admin's own buttons and on saving the
 * channel, and to accept a template send that the job then retried three
 * times before writing a note that only said the customer "may not" have
 * received it. Every path that reads the credentials now says what is wrong
 * and what to do, and nothing reaches Meta or the queue.
 */
class CredentialsUnreadablePathsTest extends TestCase
{
    use DatabaseTransactions;

    const KEY = 'metawhatsapp::metawhatsapp.templates_picker_credentials_unreadable';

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

    /**
     * Counts every client the controller builds for an account. None should
     * be built, so the stub never needs to answer anything.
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

    protected function admin()
    {
        return $this->actingAs($this->makeAdminUser())
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
    }

    protected function runInbound(WhatsAppAccount $account, array $payload)
    {
        (new ProcessInboundWebhook($account->id, $payload))->handle();
    }

    /** A module conversation whose customer window has closed. */
    protected function expiredConversation(WhatsAppAccount $account, string $wamid): Conversation
    {
        $this->runInbound($account, $this->inboundPayload($account, $wamid, '34611222333', 'hola'));
        $msg = WhatsAppMessage::where('wamid', $wamid)->first();
        WhatsAppMessage::where('id', $msg->id)->update(['created_at' => now()->subDay(), 'meta_sent_at' => now()->subDay()]);

        return Conversation::find($msg->conversation_id);
    }

    protected function auditThreads(Conversation $conversation): int
    {
        return Thread::where('conversation_id', $conversation->id)->where('body', 'like', '[WhatsApp template]%')->count();
    }

    /** An agent's reply, ready for an outbound job. */
    protected function replyThread(WhatsAppAccount $account, string $body = '<p>reply</p>'): Thread
    {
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
        $thread->body               = $body;
        $thread->source_via         = Thread::PERSON_USER;
        $thread->source_type        = Thread::SOURCE_TYPE_WEB;
        $thread->customer_id        = $customer->id;
        $thread->created_by_user_id = 1;
        $thread->save();

        return $thread;
    }

    /**
     * What every outbound job must leave behind: no row marked sent, nothing
     * still `sending`, a failed row, and the note that names the cause
     * rather than the generic retries-exhausted one.
     */
    protected function assertCredentialsFailure(Thread $thread): void
    {
        $this->assertSame(0, WhatsAppMessage::where('thread_id', $thread->id)
            ->where('status', WhatsAppMessage::STATUS_SENT)->count(), 'no row may be marked as sent');
        $this->assertSame(0, WhatsAppMessage::where('thread_id', $thread->id)
            ->where('status', 'sending')->count(), 'no row may be left sending');
        $this->assertSame(1, WhatsAppMessage::where('thread_id', $thread->id)
            ->where('status', WhatsAppMessage::STATUS_FAILED)->count(), 'the failure must leave its row');

        $notes = Thread::where('conversation_id', $thread->conversation_id)
            ->where('type', Thread::TYPE_NOTE)->pluck('body')->implode("\n");
        $this->assertStringContainsString('credentials for this channel could not be read', $notes);
        $this->assertStringContainsString('An administrator has to re-enter the token and secret', $notes);
        $this->assertStringNotContainsString('kept trying and gave up', $notes);
    }

    // ------------------------------------------------------------------
    // Admin actions
    // ------------------------------------------------------------------

    public function test_test_connection_explains_unreadable_credentials_without_calling_meta()
    {
        $account = $this->createTestAccount();
        $this->breakToken($account);
        $count = $this->countClients();

        $response = $this->admin()->post($this->url('/meta-whatsapp/settings/' . $account->id . '/test-connection'));

        $response->assertStatus(302);
        $response->assertRedirect($this->url('/meta-whatsapp/settings/' . $account->id . '/edit'));
        $response->assertSessionHas('flash_error_floating', __(self::KEY));
        $response->assertSessionMissing('flash_success_floating');
        $this->assertSame(0, $count->clients, 'no client may be built');
    }

    public function test_subscribe_webhook_explains_unreadable_credentials_without_calling_meta()
    {
        $account = $this->createTestAccount();
        $this->breakToken($account);
        $count = $this->countClients();

        $response = $this->admin()->post($this->url('/meta-whatsapp/settings/' . $account->id . '/subscribe-webhook'));

        $response->assertStatus(302);
        $response->assertRedirect($this->url('/meta-whatsapp/settings/' . $account->id . '/edit'));
        $response->assertSessionHas('flash_error_floating', __(self::KEY));
        $response->assertSessionMissing('flash_success_floating');
        $this->assertSame(0, $count->clients, 'no client may be built');
    }

    protected function updateForm(WhatsAppAccount $account, array $extra = []): array
    {
        return array_merge([
            'name'                       => 'Renamed while broken',
            'phone_number'               => '+34600123999',
            'phone_number_id'            => $account->phone_number_id,
            'waba_id'                    => $account->waba_id ?: 'waba-test',
            'app_id'                     => '123456789',
            'verify_token'               => str_repeat('a', 64),
            'template_threshold_minutes' => 1435,
        ], $extra);
    }

    public function test_update_saves_and_skips_the_token_health_check_when_credentials_are_unreadable()
    {
        $account = $this->createTestAccount();
        $this->breakToken($account);
        $count = $this->countClients();

        $response = $this->admin()->put($this->url('/meta-whatsapp/settings/' . $account->id), $this->updateForm($account));

        $response->assertStatus(302);
        $this->assertSame('Renamed while broken', $account->fresh()->name, 'the save itself must succeed');
        $response->assertSessionHas('flash_success_floating');
        $response->assertSessionHas('flash_error_floating', __(self::KEY));
        $this->assertSame(0, $count->clients, 'the token health check must be skipped');
        $this->assertNull($account->fresh()->token_expires_at);
    }

    /**
     * MarkoD's case: the admin re-enters the token only, so the secret is
     * still the one the APP_KEY cannot read. The new token is saved, and the
     * page says the credentials still cannot be read.
     */
    public function test_update_reentering_only_the_token_saves_it_and_still_says_the_secret_is_unreadable()
    {
        $account = $this->createTestAccount();
        $account->app_secret = $this->foreignCiphertext();
        $account->save();
        $count = $this->countClients();

        $response = $this->admin()->put(
            $this->url('/meta-whatsapp/settings/' . $account->id),
            $this->updateForm($account, ['access_token' => str_repeat('t', 30)])
        );

        $response->assertStatus(302);
        $this->assertSame(str_repeat('t', 30), $account->fresh()->readAccessToken(), 'the new token must be saved');
        $response->assertSessionHas('flash_error_floating', __(self::KEY));
        $this->assertSame(0, $count->clients);
    }

    // ------------------------------------------------------------------
    // Both send actions
    // ------------------------------------------------------------------

    public function test_send_template_refuses_before_writing_the_audit_thread_or_queueing()
    {
        $account = $this->createTestAccount();
        $account->templates = [[
            'id' => 'recover_conversation', 'language' => 'es_ES',
            'display_name' => 'recover_conversation', 'recovery_text' => null,
        ]];
        $account->save();
        $conversation = $this->expiredConversation($account, 'wamid.cu-static');
        $this->breakToken($account);

        Queue::fake();
        $response = $this->admin()->post($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-template'));

        $response->assertStatus(302);
        $response->assertSessionHasErrors(['send_template' => __(self::KEY)]);
        $response->assertSessionMissing('flash_success_floating');
        Queue::assertNotPushed(SendWhatsAppTemplate::class);
        $this->assertSame(0, $this->auditThreads($conversation), 'no "[WhatsApp template]" thread may be written');
    }

    public function test_send_dynamic_template_refuses_before_writing_the_audit_thread_or_queueing()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.cu-dynamic');
        $token        = TemplateShapeToken::issue(
            $account->id,
            $conversation->id,
            'thanks_plain',
            'ca',
            TemplateParameters::shape(TemplateParameters::describe([['type' => 'BODY', 'text' => 'Thanks']], null))
        );
        $this->breakToken($account);

        Queue::fake();
        $response = $this->admin()->post(
            $this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-dynamic-template'),
            ['template_token' => $token]
        );

        $response->assertStatus(302);
        $response->assertSessionHasErrors(['send_template' => __(self::KEY)]);
        $response->assertSessionMissing('flash_success_floating');
        Queue::assertNotPushed(SendWhatsAppTemplate::class);
        $this->assertSame(0, $this->auditThreads($conversation), 'no "[WhatsApp template]" thread may be written');
    }

    // ------------------------------------------------------------------
    // Queued jobs: fail at once, send nothing, say why
    // ------------------------------------------------------------------

    public function test_template_job_fails_at_once_with_the_credentials_note()
    {
        $account = $this->createTestAccount();
        $thread  = $this->replyThread($account, '[WhatsApp template] hello_world');
        $this->breakToken($account);

        // A throw here is what makes the worker retry three times.
        (new SendWhatsAppTemplate($account->id, $thread->id, '+34611222333', 'hello_world', 'en_US', []))->handle();

        $this->assertCredentialsFailure($thread);
    }

    public function test_text_job_fails_at_once_with_the_credentials_note()
    {
        $account = $this->createTestAccount();
        $thread  = $this->replyThread($account);
        $this->breakToken($account);

        (new SendWhatsAppMessage($account->id, $thread->id, '+34611222333'))->handle();

        $this->assertCredentialsFailure($thread);
    }

    public function test_media_job_fails_at_once_with_the_credentials_note()
    {
        $account    = $this->createTestAccount();
        $thread     = $this->replyThread($account);
        $attachment = \App\Attachment::create('photo.jpg', 'image/jpeg', \App\Attachment::typeNameToInt('image'), 'fake-bytes', '', false, $thread->id);
        WhatsAppMessage::create([
            'wamid'           => 'wamid.inbound-' . uniqid(),
            'account_id'      => $account->id,
            'conversation_id' => $thread->conversation_id,
            'contact_phone'   => '+34611222333',
            'direction'       => WhatsAppMessage::DIRECTION_INBOUND,
            'status'          => WhatsAppMessage::STATUS_RECEIVED,
        ]);
        $this->breakToken($account);

        (new SendWhatsAppMedia($account->id, $thread->id, '+34611222333', $attachment->id))->handle();

        $this->assertCredentialsFailure($thread);
    }

    /**
     * Inbound: the webhook was accepted (the secret is readable), but the
     * token is not, so the file cannot be fetched. The customer's message
     * must still land, with the usual missing-file notice, instead of the
     * whole job throwing.
     */
    public function test_inbound_media_with_an_unreadable_token_still_lands_the_message()
    {
        $account = $this->createTestAccount();
        $this->breakToken($account);

        $payload = $this->inboundPayload($account, 'wamid.cu-inbound', '34611222333', 'irrelevant');
        $payload['entry'][0]['changes'][0]['value']['messages'][0]['type']  = 'image';
        $payload['entry'][0]['changes'][0]['value']['messages'][0]['image'] = ['id' => 'media-1', 'caption' => 'the invoice'];
        unset($payload['entry'][0]['changes'][0]['value']['messages'][0]['text']);

        $this->runInbound($account, $payload);

        $record = WhatsAppMessage::where('wamid', 'wamid.cu-inbound')->first();
        $this->assertNotNull($record, 'the inbound message must be recorded');
        $this->assertStringContainsString('the invoice', Thread::find($record->thread_id)->body);
    }
}
