<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Conversation;
use App\Customer;
use App\Thread;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Jobs\ProcessInboundWebhook;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Support\MetaErrorCodes;
use Modules\MetaWhatsApp\Support\NoteLanguage;
use Modules\MetaWhatsApp\Support\OutboundFailure;
use Modules\MetaWhatsApp\Support\OutboundGuard;

/**
 * #90. Every note and every text the webhook stores is written in the
 * installation's language, whatever language the worker was left in.
 *
 * The core's SendNotificationToUsers sets the worker's locale to each
 * recipient's and never puts it back (app/Jobs/SendNotificationToUsers.php
 * :164), so the next job on that worker wrote its notes in the last
 * recipient's language. And CustomerChange runs in the agent's request, in
 * the agent's language. Each test here sets the installation to Catalan,
 * leaves the "worker" in Spanish, and asks two things: the text is Catalan,
 * and the worker is still in Spanish afterwards.
 *
 * The installation's language is `config('app.real_locale')`, read through
 * \Helper::getRealAppLocale(), and not `app()->getLocale()` or
 * `config('app.locale')`: Laravel's setLocale() overwrites both.
 */
class NoteLanguageTest extends TestCase
{
    use DatabaseTransactions;

    const INSTALLATION = 'ca';
    const WORKER       = 'es';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.real_locale' => self::INSTALLATION]);
        app()->setLocale(self::WORKER);
    }

    protected function inInstallation(string $key, array $replace = []): string
    {
        return __('metawhatsapp::metawhatsapp.' . $key, $replace, self::INSTALLATION);
    }

    protected function assertWorkerLocaleUntouched(): void
    {
        $this->assertSame(self::WORKER, app()->getLocale(), 'the worker\'s locale was not left as it was found');
    }

    protected function makeConversation(WhatsAppAccount $account): array
    {
        $customer = new Customer();
        $customer->first_name = '+34611222333';
        $customer->save();

        $conversation = new Conversation();
        $conversation->type           = Conversation::TYPE_CHAT;
        $conversation->channel        = WhatsAppAccount::CHANNEL;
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
        $thread->body               = '<p>hola</p>';
        $thread->source_via         = Thread::PERSON_USER;
        $thread->source_type        = Thread::SOURCE_TYPE_WEB;
        $thread->customer_id        = $customer->id;
        $thread->created_by_user_id = 1;
        $thread->save();

        return [$conversation, $thread];
    }

    protected function notes(Conversation $conversation): string
    {
        return Thread::where('conversation_id', $conversation->id)
            ->where('type', Thread::TYPE_NOTE)
            ->pluck('body')
            ->implode("\n");
    }

    protected function runJob(WhatsAppAccount $account, array $payload): void
    {
        (new ProcessInboundWebhook($account->id, $payload))->handle();
    }

    protected function invoke($object, string $method, array $args = [])
    {
        $reflection = new \ReflectionMethod($object, $method);
        $reflection->setAccessible(true);

        return $reflection->invokeArgs($object, $args);
    }

    // ------------------------------------------------------ the helper itself

    public function test_the_helper_builds_in_the_installations_language_and_restores_the_workers()
    {
        $text = NoteLanguage::build(function () {
            return __('metawhatsapp::metawhatsapp.reaction_removed');
        });

        $this->assertSame($this->inInstallation('reaction_removed'), $text);
        $this->assertNotSame(__('metawhatsapp::metawhatsapp.reaction_removed'), $text, 'both languages say the same, so this asserts nothing');
        $this->assertWorkerLocaleUntouched();
    }

    public function test_the_locale_is_restored_when_building_the_text_throws()
    {
        try {
            NoteLanguage::build(function () {
                throw new \RuntimeException('building the text failed');
            });
            $this->fail('the exception was swallowed');
        } catch (\RuntimeException $e) {
            $this->assertSame('building the text failed', $e->getMessage());
        }

        $this->assertWorkerLocaleUntouched();
    }

    // ------------------------------------------------------------ the notes

    public function test_a_refusal_note_is_in_the_installations_language()
    {
        $account = $this->createTestAccount();
        [$conversation, $thread] = $this->makeConversation($account);

        OutboundGuard::noteRefusal($thread, 'metawhatsapp::metawhatsapp.not_sent_channel_gone');

        $this->assertSame(
            OutboundGuard::NOTE_MARKER . ' ' . $this->inInstallation('not_sent_channel_gone'),
            $this->notes($conversation)
        );
        $this->assertWorkerLocaleUntouched();
    }

    /** The advice is translated before noteRefusal() sees it, so it has to be built inside too. */
    public function test_a_meta_refusal_and_its_advice_are_in_the_installations_language()
    {
        $account = $this->createTestAccount();
        [$conversation, $thread] = $this->makeConversation($account);

        app()->setLocale(self::INSTALLATION);
        $advice = MetaErrorCodes::noteAdvice('131026', 'What Meta explains.');
        app()->setLocale(self::WORKER);
        $this->assertNotSame(MetaErrorCodes::noteAdvice('131026', 'What Meta explains.'), $advice, 'both languages say the same, so this asserts nothing');

        OutboundFailure::record($account->id, $thread, '131026', '+34611222333', null, false, [
            'title'   => 'Message undeliverable',
            'details' => 'What Meta explains.',
        ]);

        $this->assertSame(
            OutboundGuard::NOTE_MARKER . ' ' . $this->inInstallation('not_sent_meta_error', [
                'error'  => '131026 (Message undeliverable)',
                'advice' => $advice,
            ]),
            $this->notes($conversation)
        );
        $this->assertWorkerLocaleUntouched();
    }

    public function test_a_failed_delivery_note_its_prefix_and_its_advice_are_in_the_installations_language()
    {
        $account = $this->createTestAccount();
        [$conversation] = $this->makeConversation($account);
        WhatsAppMessage::create([
            'wamid'           => 'wamid.nl-out-1',
            'account_id'      => $account->id,
            'conversation_id' => $conversation->id,
            'contact_phone'   => '+34611222333',
            'direction'       => WhatsAppMessage::DIRECTION_OUTBOUND,
            'status'          => WhatsAppMessage::STATUS_SENT,
        ]);

        app()->setLocale(self::INSTALLATION);
        $advice = MetaErrorCodes::noteAdvice('131026', 'What Meta explains.');
        app()->setLocale(self::WORKER);

        $payload = $this->inboundPayload($account, 'unused', '34611222333', 'unused');
        unset($payload['entry'][0]['changes'][0]['value']['messages']);
        $payload['entry'][0]['changes'][0]['value']['statuses'] = [[
            'id'        => 'wamid.nl-out-1',
            'status'    => 'failed',
            'timestamp' => (string) time(),
            'errors'    => [['code' => 131026, 'title' => 'Message undeliverable', 'error_data' => ['details' => 'What Meta explains.']]],
        ]];
        $this->runJob($account, $payload);

        $this->assertSame(
            '[WhatsApp delivery failed] ' . $this->inInstallation('failed_note_message') . ' '
                . $this->inInstallation('async_delivery_failed', [
                    'error'  => '131026 - Message undeliverable',
                    'advice' => $advice,
                ]),
            $this->notes($conversation)
        );
        $this->assertWorkerLocaleUntouched();
    }

    public function test_a_number_change_note_is_in_the_installations_language()
    {
        $account = $this->createTestAccount();
        [$conversation] = $this->makeConversation($account);

        $this->invoke(new ProcessInboundWebhook($account->id, []), 'noteNumberChange', [[$conversation->id]]);

        $this->assertSame('[WhatsApp] ' . $this->inInstallation('contact_number_changed'), $this->notes($conversation));
        $this->assertWorkerLocaleUntouched();
    }

    public function test_a_note_about_several_matching_customers_is_in_the_installations_language()
    {
        $account = $this->createTestAccount();
        [$conversation] = $this->makeConversation($account);

        $job      = new ProcessInboundWebhook($account->id, []);
        $property = new \ReflectionProperty($job, 'otherMatchedCustomerIds');
        $property->setAccessible(true);
        $property->setValue($job, [7, 9]);

        $this->invoke($job, 'noteOtherMatchedCustomers', [$conversation]);

        $this->assertSame(
            '[WhatsApp] ' . $this->inInstallation('customer_matched_several', ['ids' => '#7, #9']),
            $this->notes($conversation)
        );
        $this->assertWorkerLocaleUntouched();
    }

    /** The web path: the note is written in the agent's request, in the agent's language. */
    public function test_a_change_of_customer_is_noted_in_the_installations_language_for_an_agent_who_reads_another()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.nl-cc1', '34611760002', 'hola'));
        $conversation = Conversation::where('mailbox_id', $account->mailbox_id)->firstOrFail();

        $chosen = new Customer();
        $chosen->first_name = 'The right card';
        $chosen->save();

        $agent = $this->makeAdminUser();
        $agent->locale = self::WORKER;
        $agent->save();
        app()->setLocale(self::WORKER);

        $conversation->changeCustomer('', $chosen, $agent);

        $this->assertStringContainsString('[WhatsApp] ' . $this->inInstallation('contact_moved_to_customer'), $this->notes($conversation));
        $this->assertStringNotContainsString(__('metawhatsapp::metawhatsapp.contact_moved_to_customer'), $this->notes($conversation));
        $this->assertWorkerLocaleUntouched();
    }

    // ------------------------------------------- what the webhook stores

    public function test_a_new_conversations_subject_is_in_the_installations_language()
    {
        // The subject reads the same in every shipped language, so the
        // worker's language gets one of its own for this test. Loaded first,
        // because lines added to a group that was never loaded stop the rest
        // of the file from loading.
        __('metawhatsapp::metawhatsapp.conversation_subject', [], self::WORKER);
        app('translator')->addLines(['metawhatsapp.conversation_subject' => 'Asunto :phone'], self::WORKER, 'metawhatsapp');

        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.nl-subj', '34611760003', 'hola'));

        $conversation = Conversation::where('mailbox_id', $account->mailbox_id)->firstOrFail();
        $this->assertSame($this->inInstallation('conversation_subject', ['phone' => '+34611760003']), $conversation->subject);
        $this->assertWorkerLocaleUntouched();
    }

    public function test_a_reaction_is_stored_in_the_installations_language()
    {
        $account = $this->createTestAccount();
        $payload = $this->inboundPayload($account, 'wamid.nl-react', '34611222333', 'x');
        $payload['entry'][0]['changes'][0]['value']['messages'][0] = [
            'from'      => '34611222333',
            'id'        => 'wamid.nl-react',
            'timestamp' => (string) time(),
            'type'      => 'reaction',
            'reaction'  => ['message_id' => 'wamid.nobody-has-this', 'emoji' => '👍'],
        ];

        $this->runJob($account, $payload);

        $record = WhatsAppMessage::where('wamid', 'wamid.nl-react')->firstOrFail();
        $this->assertStringContainsString($this->inInstallation('reaction_text', ['emoji' => '👍']), Thread::find($record->thread_id)->body);
        $this->assertWorkerLocaleUntouched();
    }

    public function test_a_message_the_module_cannot_draw_is_stored_in_the_installations_language()
    {
        $account = $this->createTestAccount();
        $payload = $this->inboundPayload($account, 'wamid.nl-uns', '34611222333', 'irrelevant');
        $payload['entry'][0]['changes'][0]['value']['messages'][0]['type']        = 'unsupported';
        $payload['entry'][0]['changes'][0]['value']['messages'][0]['unsupported'] = ['type' => 'poll_update'];
        unset($payload['entry'][0]['changes'][0]['value']['messages'][0]['text']);

        $this->runJob($account, $payload);

        $record = WhatsAppMessage::where('wamid', 'wamid.nl-uns')->firstOrFail();
        $this->assertStringContainsString(
            $this->inInstallation('inbound_unrenderable_named', ['kind' => 'poll_update']),
            Thread::find($record->thread_id)->body
        );
        $this->assertWorkerLocaleUntouched();
    }

    /** Stored on the customer record by whoever runs the erasure, in their language until #90. */
    public function test_an_erased_contacts_name_is_stored_in_the_installations_language()
    {
        $account = $this->createTestAccount();
        WhatsAppMessage::create([
            'wamid'           => 'wamid.nl-erase',
            'account_id'      => $account->id,
            'contact_phone'   => '+34611000041',
            'direction'       => WhatsAppMessage::DIRECTION_INBOUND,
            'status'          => WhatsAppMessage::STATUS_RECEIVED,
        ]);
        $customer = new Customer();
        $customer->first_name = '+34611000041';
        $customer->save();
        $customer->addChannel(WhatsAppAccount::CHANNEL, '+34611000041');

        \Modules\MetaWhatsApp\Support\PersonalDataErasure::erase('+34611000041');

        $this->assertSame($this->inInstallation('erased_contact_name'), $customer->fresh()->first_name);
        $this->assertWorkerLocaleUntouched();
    }
}
