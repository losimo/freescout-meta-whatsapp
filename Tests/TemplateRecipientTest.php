<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Conversation;
use App\Customer;
use App\Thread;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Modules\MetaWhatsApp\Jobs\ProcessInboundWebhook;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppTemplate;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Support\TemplateParameters;
use Modules\MetaWhatsApp\Support\TemplateShapeToken;
use Modules\MetaWhatsApp\Support\WindowState;

/**
 * #76, 3.7.0 review. A template goes to the number a reply would go to:
 * ReplyRecipient's order, without the queued-customer step, since a template
 * send reads the conversation as it is now. Until 3.7.0 the template took the
 * newest row of any direction with a number.
 */
class TemplateRecipientTest extends TestCase
{
    use DatabaseTransactions;

    const OLD_NUMBER = '+34611222333';

    protected function jobProperty($job, string $name)
    {
        $prop = (new \ReflectionObject($job))->getProperty($name);
        $prop->setAccessible(true);

        return $prop->getValue($job);
    }

    protected function withTemplate(WhatsAppAccount $account): WhatsAppAccount
    {
        $account->templates = [[
            'id' => 'recover_conversation', 'language' => 'es_ES',
            'display_name' => 'recover_conversation', 'recovery_text' => null,
        ]];
        $account->save();

        return $account;
    }

    /** A module conversation whose window has closed, opened by OLD_NUMBER. */
    protected function expiredConversation(WhatsAppAccount $account, string $wamid): Conversation
    {
        (new ProcessInboundWebhook($account->id, $this->inboundPayload($account, $wamid, ltrim(self::OLD_NUMBER, '+'), 'hola')))->handle();
        $msg = WhatsAppMessage::where('wamid', $wamid)->first();
        WhatsAppMessage::where('id', $msg->id)->update(['created_at' => now()->subDays(2), 'meta_sent_at' => now()->subDays(2)]);

        return Conversation::find($msg->conversation_id);
    }

    /**
     * The last inbound message carries a business-scoped ID only, and the
     * agent then moved the conversation to a card holding $numbers.
     */
    protected function bsuidOnlyThenCustomerChanged(Conversation $conversation, WhatsAppAccount $account, array $numbers): Conversation
    {
        WhatsAppMessage::create([
            'wamid'           => 'wamid.bsuid.' . $conversation->id,
            'account_id'      => $account->id,
            'conversation_id' => $conversation->id,
            'contact_user_id' => 'ES.bsuid-' . $conversation->id,
            'direction'       => WhatsAppMessage::DIRECTION_INBOUND,
            'status'          => WhatsAppMessage::STATUS_RECEIVED,
            'meta_sent_at'    => now()->subDay(),
        ]);
        WhatsAppMessage::where('wamid', 'wamid.bsuid.' . $conversation->id)->update(['created_at' => now()->subDay()]);

        $card = new Customer();
        $card->first_name = 'New card';
        $card->save();
        foreach ($numbers as $number) {
            $card->addChannel(WhatsAppAccount::CHANNEL, $number);
        }
        Conversation::where('id', $conversation->id)->update(['customer_id' => $card->id]);

        return Conversation::find($conversation->id);
    }

    /**
     * The conversation keeps no inbound row and holds no number, and the
     * agent then moved it to a card holding $numbers. The only way left to
     * the several-numbers refusal since 3.7.1, when an ID-only last message
     * is refused first. Its row is turned outbound rather than deleted: the
     * template endpoints serve only a conversation with a row of ours.
     */
    protected function noInboundThenCustomerChanged(Conversation $conversation, array $numbers): Conversation
    {
        WhatsAppMessage::where('conversation_id', $conversation->id)->update(['direction' => WhatsAppMessage::DIRECTION_OUTBOUND]);
        if (\Modules\MetaWhatsApp\Support\CoreCompat::conversationsHaveChannelId()) {
            Conversation::where('id', $conversation->id)->update(['channel_id' => null]);
        }

        $card = new Customer();
        $card->first_name = 'New card';
        $card->save();
        // CustomerChannel::create() and not addChannel(): before 1.8.253 the
        // latter replaced the customer's row, so a second number never stuck.
        foreach ($numbers as $number) {
            \App\CustomerChannel::create($card->id, WhatsAppAccount::CHANNEL, $number);
        }
        Conversation::where('id', $conversation->id)->update(['customer_id' => $card->id]);

        return Conversation::find($conversation->id);
    }

    protected function postBanner(Conversation $conversation)
    {
        $this->flushSession();

        return $this->actingAs(factory(User::class)->create(['role' => User::ROLE_ADMIN]))
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-template'));
    }

    protected function postPicker(Conversation $conversation, WhatsAppAccount $account)
    {
        $this->flushSession();
        $token = TemplateShapeToken::issue(
            $account->id,
            $conversation->id,
            'plain',
            'en',
            TemplateParameters::shape(TemplateParameters::describe([['type' => 'BODY', 'text' => 'Hello.']], null))
        );

        return $this->actingAs(factory(User::class)->create(['role' => User::ROLE_ADMIN]))
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-dynamic-template'), [
                'template_token' => $token,
            ]);
    }

    protected function auditThreads(Conversation $conversation): int
    {
        return Thread::where('conversation_id', $conversation->id)->where('body', 'like', '[WhatsApp template]%')->count();
    }

    /**
     * #75, 3.9.0: a last inbound message with a business-scoped ID only
     * names that ID, and the new card's number is not taken in its place
     * (MarkoD on #76). Until 3.7.0 the template went to that number, and
     * from 3.7.1 to 3.8.0 it was refused.
     */
    public function test_the_banner_template_goes_to_the_bsuid_when_the_last_inbound_has_an_id_only()
    {
        $account      = $this->withTemplate($this->createTestAccount());
        $conversation = $this->bsuidOnlyThenCustomerChanged($this->expiredConversation($account, 'wamid.tr1'), $account, ['+34699000111']);
        Queue::fake();

        $this->postBanner($conversation)->assertStatus(302);

        $this->assertSame(['bsuid:ES.bsuid-' . $conversation->id], $this->queuedTemplateRecipients($account));
        $this->assertNull(app('session.store')->get('errors'), 'the send was refused');
        $this->assertSame(1, $this->auditThreads($conversation));
    }

    public function test_the_picker_template_goes_to_the_bsuid_when_the_last_inbound_has_an_id_only()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->bsuidOnlyThenCustomerChanged($this->expiredConversation($account, 'wamid.tr2'), $account, ['+34699000222']);
        Queue::fake();

        $this->postPicker($conversation, $account)->assertStatus(302);

        $this->assertSame(['bsuid:ES.bsuid-' . $conversation->id], $this->queuedTemplateRecipients($account));
        $this->assertNull(app('session.store')->get('errors'), 'the send was refused');
        $this->assertSame(1, $this->auditThreads($conversation));
    }

    /** The banner offers the send in that case, with no refusal notice. */
    public function test_the_banner_offers_the_send_when_the_last_inbound_has_an_id_only()
    {
        $account      = $this->withTemplate($this->createTestAccount());
        $conversation = $this->bsuidOnlyThenCustomerChanged($this->expiredConversation($account, 'wamid.tr5'), $account, ['+34699000551']);
        $this->actingAs(factory(User::class)->create(['role' => User::ROLE_ADMIN]));

        $html = WindowState::renderBanner($conversation, $account);

        $this->assertStringContainsString(route('metawhatsapp.send_template', ['id' => $conversation->id]), $html, 'the banner offers no send to the BSUID');
        $this->assertStringNotContainsString(e(__('metawhatsapp::metawhatsapp.template_id_only_notice')), $html);
        $this->assertStringNotContainsString(e(__('metawhatsapp::metawhatsapp.template_no_phone_notice')), $html);
        $this->assertStringNotContainsString(e(__('metawhatsapp::metawhatsapp.template_several_numbers_notice')), $html);
    }

    public function test_the_banner_without_inbound_or_numbers_shows_the_generic_notice()
    {
        $account      = $this->withTemplate($this->createTestAccount());
        $conversation = $this->noInboundThenCustomerChanged($this->expiredConversation($account, 'wamid.tr10'), []);
        $this->actingAs(factory(User::class)->create(['role' => User::ROLE_ADMIN]));

        $html = WindowState::renderBanner($conversation, $account);

        $this->assertStringContainsString(e(__('metawhatsapp::metawhatsapp.template_no_phone_notice')), $html);
        $this->assertStringNotContainsString(e(__('metawhatsapp::metawhatsapp.template_id_only_notice')), $html);

        Queue::fake();
        $this->postBanner($conversation)->assertStatus(302);
        Queue::assertNotPushed(SendWhatsAppTemplate::class);
        $this->assertSame(
            [__('metawhatsapp::metawhatsapp.template_no_phone')],
            app('session.store')->get('errors')->getBag('default')->get('send_template')
        );
    }

    public function test_a_template_is_refused_when_the_new_card_has_several_numbers()
    {
        $account      = $this->withTemplate($this->createTestAccount());
        $conversation = $this->noInboundThenCustomerChanged($this->expiredConversation($account, 'wamid.tr3'), ['+34699000331', '+34699000332']);
        Queue::fake();

        $banner = $this->postBanner($conversation);
        $banner->assertStatus(302);
        $this->assertSame(
            [__('metawhatsapp::metawhatsapp.template_several_numbers')],
            app('session.store')->get('errors')->getBag('default')->get('send_template')
        );

        $picker = $this->postPicker($conversation, $account);
        $picker->assertStatus(302);
        $this->assertSame(
            [__('metawhatsapp::metawhatsapp.template_several_numbers')],
            app('session.store')->get('errors')->getBag('default')->get('send_template')
        );

        Queue::assertNotPushed(SendWhatsAppTemplate::class);
        $this->assertSame(0, $this->auditThreads($conversation));
    }

    public function test_the_banner_says_why_when_the_new_card_has_several_numbers()
    {
        $account      = $this->withTemplate($this->createTestAccount());
        $conversation = $this->noInboundThenCustomerChanged($this->expiredConversation($account, 'wamid.tr4'), ['+34699000441', '+34699000442']);
        $this->actingAs(factory(User::class)->create(['role' => User::ROLE_ADMIN]));

        $html = WindowState::renderBanner($conversation, $account);

        $this->assertStringNotContainsString(route('metawhatsapp.send_template', ['id' => $conversation->id]), $html, 'the banner offers a send that would be refused');
        $this->assertStringContainsString(e(__('metawhatsapp::metawhatsapp.template_several_numbers_notice')), $html);
        $this->assertStringNotContainsString(e(__('metawhatsapp::metawhatsapp.template_several_numbers')), $html, 'the banner says a template was not sent before anything was tried');
    }

    /** Picker-only setup (no static template): the picker is offered for the BSUID, with no refusal notice. */
    public function test_the_banner_without_static_templates_offers_the_picker_when_the_last_inbound_has_an_id_only()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->bsuidOnlyThenCustomerChanged($this->expiredConversation($account, 'wamid.tr8'), $account, ['+34699000661']);
        $this->actingAs(factory(User::class)->create(['role' => User::ROLE_ADMIN]));

        $html = WindowState::renderBanner($conversation, $account);

        $this->assertStringContainsString(route('metawhatsapp.browse_templates', ['id' => $conversation->id]), $html, 'the banner offers no picker for the BSUID');
        $this->assertStringNotContainsString(e(__('metawhatsapp::metawhatsapp.template_id_only_notice')), $html);
        $this->assertStringNotContainsString(e(__('metawhatsapp::metawhatsapp.template_no_phone_notice')), $html);
        $this->assertStringContainsString(e(__('metawhatsapp::metawhatsapp.template_not_configured')), $html, 'the administrator is not told that no static template is configured');
    }

    public function test_the_banner_without_static_templates_says_the_card_has_several_numbers()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->noInboundThenCustomerChanged($this->expiredConversation($account, 'wamid.tr9'), ['+34699000771', '+34699000772']);
        $this->actingAs(factory(User::class)->create(['role' => User::ROLE_ADMIN]));

        $html = WindowState::renderBanner($conversation, $account);

        $this->assertStringContainsString(e(__('metawhatsapp::metawhatsapp.template_several_numbers_notice')), $html);
        $this->assertStringNotContainsString(e(__('metawhatsapp::metawhatsapp.template_not_configured')), $html);
        $this->assertStringNotContainsString(e(__('metawhatsapp::metawhatsapp.template_not_configured_agent')), $html);
    }

    /** `to` of every SendWhatsAppTemplate queued, all of them from $account. */
    protected function queuedTemplateRecipients(WhatsAppAccount $account): array
    {
        return Queue::pushed(SendWhatsAppTemplate::class)->map(function ($job) use ($account) {
            $this->assertSame($account->id, $this->jobProperty($job, 'accountId'), 'a template was queued from another account');

            return $this->jobProperty($job, 'toPhone');
        })->values()->all();
    }

    public function test_a_normal_conversation_keeps_its_recipient()
    {
        $account      = $this->withTemplate($this->createTestAccount());
        $conversation = $this->expiredConversation($account, 'wamid.tr7');
        Queue::fake();

        $this->postBanner($conversation)->assertStatus(302);

        Queue::assertPushed(SendWhatsAppTemplate::class, function ($job) use ($account) {
            return $this->jobProperty($job, 'accountId') === $account->id
                && $this->jobProperty($job, 'toPhone') === self::OLD_NUMBER;
        });
    }

    // -----------------------------------------------------------------
    // #75, 3.9.0: a blank BSUID through the doors
    // -----------------------------------------------------------------

    /** The last inbound message carries an ID of spaces and no number. */
    protected function blankBsuidLast(Conversation $conversation, WhatsAppAccount $account): Conversation
    {
        WhatsAppMessage::create([
            'wamid'           => 'wamid.blank.' . $conversation->id,
            'account_id'      => $account->id,
            'conversation_id' => $conversation->id,
            'contact_user_id' => '   ',
            'direction'       => WhatsAppMessage::DIRECTION_INBOUND,
            'status'          => WhatsAppMessage::STATUS_RECEIVED,
            'meta_sent_at'    => now()->subDay(),
        ]);
        WhatsAppMessage::where('wamid', 'wamid.blank.' . $conversation->id)->update(['created_at' => now()->subDay()]);

        return Conversation::find($conversation->id);
    }

    /** No `recipient: ""`: the banner offers nothing and every POST is refused as having no number. */
    public function test_a_blank_bsuid_is_no_recipient_at_the_banner_and_both_posts()
    {
        $account      = $this->withTemplate($this->createTestAccount());
        $conversation = $this->blankBsuidLast($this->expiredConversation($account, 'wamid.tr11'), $account);
        $this->actingAs(factory(User::class)->create(['role' => User::ROLE_ADMIN]));

        $html = WindowState::renderBanner($conversation, $account);
        $this->assertStringNotContainsString(route('metawhatsapp.send_template', ['id' => $conversation->id]), $html, 'the banner offers a send that would be refused');
        $this->assertStringContainsString(e(__('metawhatsapp::metawhatsapp.template_no_phone_notice')), $html);

        Queue::fake();
        $this->postBanner($conversation)->assertStatus(302);
        $this->assertSame(
            [__('metawhatsapp::metawhatsapp.template_no_phone')],
            app('session.store')->get('errors')->getBag('default')->get('send_template')
        );
        $this->postPicker($conversation, $account)->assertStatus(302);
        $this->assertSame(
            [__('metawhatsapp::metawhatsapp.template_no_phone')],
            app('session.store')->get('errors')->getBag('default')->get('send_template')
        );
        Queue::assertNotPushed(SendWhatsAppTemplate::class);
        $this->assertSame(0, $this->auditThreads($conversation));
    }
}
