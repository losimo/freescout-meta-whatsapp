<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Conversation;
use App\Customer;
use App\CustomerChannel;
use App\Jobs\SendNotificationToUsers;
use App\Notifications\WebsiteNotification;
use App\Subscription;
use App\Thread;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Modules\MetaWhatsApp\Jobs\ProcessInboundWebhook;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Services\WhatsAppApiClient;

require_once __DIR__ . '/../Database/Migrations/2026_08_02_000001_migrate_meta_whatsapp_channel_ids.php';

class ProcessInboundWebhookTest extends TestCase
{
    use DatabaseTransactions;

    protected function runJob(WhatsAppAccount $account, array $payload)
    {
        (new ProcessInboundWebhook($account->id, $payload))->handle();
    }

    /**
     * Any webhook field enabled for the app, not just messages, arrives on
     * the same URL. Those other events carry no `metadata`, so they
     * used to trip the cross-channel misattribution guard and were logged
     * as a phone_number_id mismatch, which is a different problem entirely
     * and sends whoever reads the log looking for a channel misconfiguration
     * that is not there.
     *
     * This proves the wiring, not the routing: that a change with no
     * `metadata` reaches WebhookEventRouter at all, and that the field named
     * in the log is the one that actually arrived. The router's own
     * behaviour for each field it knows about is covered separately in
     * WebhookEventRouterTest.
     */
    public function test_an_event_we_do_not_handle_says_so_and_names_the_field()
    {
        Log::spy();
        $account = $this->createTestAccount();

        // The example was account_alerts until #66 taught the router to
        // handle it. What this test is about is the wiring, so the field only
        // has to be one the module really does not read: a webhook family
        // Meta offers and we ignore on purpose.
        $this->runJob($account, ['entry' => [[
            'id'      => $account->waba_id,
            'changes' => [[
                'field' => 'business_capability_update',
                'value' => [
                    'max_daily_conversation_per_phone' => 1000,
                ],
            ]],
        ]]]);

        Log::shouldHaveReceived('info')->withArgs(function ($message, $context = []) {
            return strpos($message, 'not handled') !== false
                && ($context['field'] ?? null) === 'business_capability_update';
        })->once();

        Log::shouldNotHaveReceived('warning', [
            \Mockery::on(function ($message) {
                return strpos($message, 'phone_number_id not matching') !== false;
            }),
            \Mockery::any(),
        ]);
    }

    /**
     * Routing used to be decided by the absence of `metadata`, which was a
     * stand-in for "not a message" and worked by luck. `message_echoes`
     * carries metadata, so it would have sailed past the router into the
     * message path, found no `messages` key and done nothing at all, without
     * even a line saying so.
     */
    public function test_an_event_that_carries_metadata_still_reaches_the_router()
    {
        Log::spy();
        $account = $this->createTestAccount();

        $this->runJob($account, ['entry' => [[
            'id'      => $account->waba_id,
            'changes' => [[
                'field' => 'message_echoes',
                'value' => [
                    'metadata'       => ['phone_number_id' => $account->phone_number_id],
                    'message_echoes' => [],
                ],
            ]],
        ]]]);

        Log::shouldHaveReceived('info')->withArgs(function ($message, $context = []) {
            return strpos($message, 'not handled') !== false
                && ($context['field'] ?? null) === 'message_echoes';
        })->once();
    }

    /**
     * The account is resolved from the first entry. A batch carrying a second
     * entry for another WABA must not write that WABA's broken template onto
     * this account, which is what the phone_number_id guard does for messages
     * and what nothing did for account level events.
     */
    public function test_an_account_level_event_from_another_waba_is_discarded()
    {
        $account = $this->createTestAccount();

        $this->runJob($account, ['entry' => [[
            'id'      => 'somebody-elses-waba',
            'changes' => [[
                'field' => 'message_template_status_update',
                'value' => [
                    'event'                     => 'REJECTED',
                    'message_template_id'       => 1,
                    'message_template_name'     => 'not_ours',
                    'message_template_language' => 'en_US',
                ],
            ]],
        ]]]);

        $this->assertNull($account->fresh()->templates_issue);
    }

    /**
     * A message has nowhere to go without a mailbox, but an account level
     * fact like a template rejection has nothing to do with any mailbox. The
     * job used to give up before either, so such a channel heard nothing and
     * its panel stayed silently clean.
     *
     * Be honest about what this test is. `mailbox_id` carries an ON DELETE
     * RESTRICT foreign key, so the database refuses to remove a mailbox while
     * a channel points at it, and we know of no path that produces this state
     * on a real installation. The guard being tested is defensive and predates
     * this change; the test exists so its behaviour is pinned rather than
     * assumed, which is why it has to suspend the constraint to build a state
     * the schema forbids. If that ever stops being possible, delete the test
     * rather than weakening the constraint.
     */
    public function test_an_account_level_event_arrives_even_with_no_mailbox()
    {
        $account = $this->createTestAccount();

        // Suspended for this one delete only, to build a state the schema
        // does not allow. See the docblock: this is pinning defensive
        // behaviour, not reproducing something that happens.
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        \App\Mailbox::where('id', $account->mailbox_id)->delete();
        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        $this->runJob($account->fresh(), ['entry' => [[
            'id'      => $account->waba_id,
            'changes' => [[
                'field' => 'message_template_status_update',
                'value' => [
                    'event'                     => 'REJECTED',
                    'message_template_id'       => 1,
                    'message_template_name'     => 'order_update',
                    'message_template_language' => 'en_US',
                ],
            ]],
        ]]]);

        $this->assertCount(1, $account->fresh()->templates_issue);
    }

    /**
     * The signature of the POST is verified with the secret of the account
     * resolved from the FIRST phone_number_id in the payload. A change whose
     * metadata names a different number must never be attributed to this
     * account, or one channel's secret would authorise another channel's
     * messages. This guard had no test until now.
     */
    public function test_a_message_for_another_phone_number_is_never_attributed_to_this_account()
    {
        $account = $this->createTestAccount();
        $payload = $this->inboundPayload($account, 'wamid.foreign', '34611222333', 'Hola');
        $payload['entry'][0]['changes'][0]['value']['metadata']['phone_number_id'] = 'some-other-number';

        $this->runJob($account, $payload);

        $this->assertFalse(
            WhatsAppMessage::where('wamid', 'wamid.foreign')->exists(),
            'A change carrying another number\'s metadata must not create anything on this account.'
        );
    }

    /**
     * A group message carries `group_id` and a `from` that is the participant
     * who wrote, not the group. Processed as an ordinary message it would
     * become a private conversation with that person, and an agent's reply
     * would go to them alone rather than to the group. We do not support
     * groups, so the message is refused loudly instead of being filed as
     * something it is not.
     *
     * The log carries the group id and never the participant's phone: a group
     * brings in the numbers of people who never wrote to us, and the log is
     * the one place deletion cannot reach.
     */
    public function test_a_group_message_is_refused_instead_of_filed_as_a_private_conversation()
    {
        Log::spy();
        $account = $this->createTestAccount();
        $payload = $this->inboundPayload($account, 'wamid.group', '34611222333', 'Hola a tothom');
        $payload['entry'][0]['changes'][0]['value']['messages'][0]['group_id'] = '120363000000000000@g.us';

        $this->runJob($account, $payload);

        $this->assertFalse(
            WhatsAppMessage::where('wamid', 'wamid.group')->exists(),
            'A group message must not be recorded as an ordinary message.'
        );

        Log::shouldHaveReceived('error')->withArgs(function ($message, $context = []) {
            return strpos($message, 'group') !== false
                && ($context['group_id'] ?? null) === '120363000000000000@g.us'
                && !array_key_exists('from', $context);
        })->once();
    }

    /**
     * Meta's spec allows a business-scoped user ID of a two-letter country
     * code, a period, and up to 128 alphanumeric characters. Ours capped it
     * at 100 and threw away anything longer, and with no phone number in the
     * payload the message went with it: the customer wrote and nothing
     * appeared anywhere.
     */
    public function test_a_business_scoped_id_longer_than_a_hundred_characters_is_kept()
    {
        $bsuid   = 'US.' . str_repeat('a', 128);
        $payload = $this->inboundPayload($account = $this->createTestAccount(), 'wamid.longid', $bsuid, 'Hola', [[
            'profile' => ['name' => 'Pablo M.'],
            'user_id' => $bsuid,
        ]]);

        $this->runJob($account, $payload);

        $this->assertEquals(
            $bsuid,
            WhatsAppMessage::where('wamid', 'wamid.longid')->value('contact_user_id')
        );
    }

    /**
     * With WhatsApp usernames, someone can write without ever revealing a
     * phone number. When they also have no display name, the customer record
     * was named after the raw business-scoped ID, which is a wall of digits
     * that tells the agent nothing about who is on the other side. Meta sends
     * the username in the same payload and we were not reading it.
     *
     * Was test_a_customer_with_no_phone_is_named_after_their_username, and
     * reversed on the reporter's argument in #59: a username is as arbitrary
     * as a profile name, and what they want to read on a customer with no
     * phone number is an identifier, because it says "not matched to anybody
     * yet".
     */
    public function test_a_customer_with_no_phone_is_named_after_their_identifier()
    {
        $bsuid   = 'US.13491208655302741918';
        $account = $this->createTestAccount();
        $payload = $this->inboundPayload($account, 'wamid.username', $bsuid, 'Hola', [[
            'profile' => ['username' => 'pablomorales'],
            'user_id' => $bsuid,
        ]]);

        $this->runJob($account, $payload);

        $customer = \App\Customer::getCustomerByChannel(WhatsAppAccount::CHANNEL_BSUID, $bsuid);
        $this->assertNotNull($customer, 'The message should have created a customer.');
        $this->assertEquals($bsuid, $customer->getFullName());
        $this->assertStringNotContainsString('pablomorales', $customer->getFullName());
    }

    public function test_missatge_nou_crea_customer_conversa_i_thread()
    {
        $account = $this->createTestAccount();
        $payload = $this->inboundPayload($account, 'wamid.in1', '34611222333', "Hola!\nUn dubte.");

        $this->runJob($account, $payload);

        $msg = WhatsAppMessage::where('wamid', 'wamid.in1')->first();
        $this->assertNotNull($msg);
        $this->assertEquals('+34611222333', $msg->contact_phone);
        $this->assertEquals(WhatsAppMessage::STATUS_RECEIVED, $msg->status);

        $conversation = Conversation::find($msg->conversation_id);
        $this->assertEquals(Conversation::TYPE_CHAT, $conversation->type);
        $this->assertEquals($account->mailbox_id, $conversation->mailbox_id);
        $this->assertEquals(Conversation::STATUS_ACTIVE, $conversation->status);
        // channel ha d'anar ple perquè el core mostri el botó "Chat Mode" i
        // el fs-tag amb el nom del canal (issue #5): isChat() no n'hi ha prou.
        $this->assertEquals(WhatsAppAccount::CHANNEL, $conversation->channel);
        $this->assertEquals(WhatsAppAccount::CHANNEL_NAME, $conversation->getChannelName());

        $thread = Thread::find($msg->thread_id);
        $this->assertEquals(Thread::TYPE_CUSTOMER, $thread->type);
        $this->assertEquals(Thread::STATE_PUBLISHED, $thread->state);
        $this->assertTrue((bool) $thread->first);
        // El text s'escapa i els salts de línia es preserven.
        $this->assertStringContainsString('Hola!', $thread->body);

        $customer = Customer::getCustomerByChannel(WhatsAppAccount::CHANNEL, '+34611222333');
        $this->assertNotNull($customer);
        $this->assertEquals($conversation->customer_id, $customer->id);
    }

    public function test_idempotencia_el_mateix_wamid_no_duplica_res()
    {
        $account = $this->createTestAccount();
        $payload = $this->inboundPayload($account, 'wamid.in2', '34611222333', 'hola');

        $this->runJob($account, $payload);
        $this->runJob($account, $payload);

        $this->assertEquals(1, WhatsAppMessage::where('wamid', 'wamid.in2')->count());
        $msg = WhatsAppMessage::where('wamid', 'wamid.in2')->first();
        $this->assertEquals(1, Thread::where('conversation_id', $msg->conversation_id)->count());
    }

    public function test_segon_missatge_del_mateix_client_va_a_la_mateixa_conversa()
    {
        $account = $this->createTestAccount();

        $this->runJob($account, $this->inboundPayload($account, 'wamid.in3', '34611222333', 'primer'));
        $this->runJob($account, $this->inboundPayload($account, 'wamid.in4', '34611222333', 'segon'));

        $m1 = WhatsAppMessage::where('wamid', 'wamid.in3')->first();
        $m2 = WhatsAppMessage::where('wamid', 'wamid.in4')->first();
        $this->assertEquals($m1->conversation_id, $m2->conversation_id);
        $this->assertEquals(2, Thread::where('conversation_id', $m1->conversation_id)->count());
    }

    /**
     * Issue #44. FreeScout's sidebar offers a "New Conversation" button even
     * on a WhatsApp mailbox, and an agent who uses it gets an email-type
     * conversation the module can never send through. The reporter then saw
     * the customer's next inbound message land inside that conversation
     * instead of the chat one, because the reuse query orders by created_at
     * and the agent's conversation is the newer row.
     *
     * The module owns chat conversations and nothing else: line 298 of the
     * job is the only place in production code that creates one, and it
     * always stamps TYPE_CHAT, so restricting the reuse query to chat
     * conversations can only ever skip a row the module did not create.
     *
     * This is the half that protects installs which already have such
     * conversations, since hiding the button and refusing the route only
     * stop new ones from appearing.
     */
    public function test_an_inbound_message_never_lands_in_an_agent_created_email_conversation()
    {
        $account = $this->createTestAccount();

        $this->runJob($account, $this->inboundPayload($account, 'wamid.in3a', '34611222333', 'first'));
        $chatConversation = WhatsAppMessage::where('wamid', 'wamid.in3a')->first()->conversation_id;

        // What the agent gets by clicking the sidebar button: same customer,
        // same mailbox, email type, and newer than the chat conversation.
        $customer = Customer::getCustomerByChannel(WhatsAppAccount::CHANNEL, '+34611222333');
        $agentConversation                 = new Conversation();
        $agentConversation->type           = Conversation::TYPE_EMAIL;
        $agentConversation->state          = Conversation::STATE_PUBLISHED;
        $agentConversation->subject        = 'Created from the sidebar button';
        $agentConversation->mailbox_id     = $account->mailbox_id;
        $agentConversation->customer_id    = $customer->id;
        $agentConversation->customer_email = '';
        $agentConversation->status         = Conversation::STATUS_ACTIVE;
        $agentConversation->source_via     = Conversation::PERSON_USER;
        $agentConversation->source_type    = Conversation::SOURCE_TYPE_WEB;
        $agentConversation->preview        = 'x';
        $agentConversation->save();
        // Set explicitly: both rows are created inside the same second, so
        // without this the ordering the bug depends on is a coin toss.
        $agentConversation->created_at = $chatConversation
            ? Conversation::find($chatConversation)->created_at->copy()->addMinute()
            : null;
        $agentConversation->save();

        $this->runJob($account, $this->inboundPayload($account, 'wamid.in3b', '34611222333', 'second'));

        $landedIn = WhatsAppMessage::where('wamid', 'wamid.in3b')->first()->conversation_id;
        $this->assertEquals(
            $chatConversation,
            $landedIn,
            'the inbound message was filed into the agent-created email conversation'
        );
        $this->assertEquals(0, Thread::where('conversation_id', $agentConversation->id)->count());
    }

    public function test_status_actualitza_la_fila_best_effort()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.in5', '34611222333', 'hola'));

        $statusPayload = $this->inboundPayload($account, 'x', 'x', 'x');
        $statusPayload['entry'][0]['changes'][0]['value'] = [
            'messaging_product' => 'whatsapp',
            'metadata'          => ['phone_number_id' => $account->phone_number_id],
            'statuses'          => [[
                'id'     => 'wamid.in5',
                'status' => 'read',
            ]],
        ];
        $this->runJob($account, $statusPayload);

        $this->assertEquals(
            WhatsAppMessage::STATUS_READ,
            WhatsAppMessage::where('wamid', 'wamid.in5')->value('status')
        );
    }

    public function test_status_failed_asincron_crea_nota_visible_amb_el_codi_derror()
    {
        // Reconciliació d'esdeveniments outbound: un enviament que Meta va
        // acceptar (wamid real) però rebutja després amb un status 'failed'
        // async no tenia cap senyal visible per a l'agent.
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.fail-in1', '34611222333', 'hola'));
        $inbound      = WhatsAppMessage::where('wamid', 'wamid.fail-in1')->first();
        $conversation = Conversation::find($inbound->conversation_id);

        $outboundThread = new Thread();
        $outboundThread->conversation_id = $conversation->id;
        $outboundThread->type            = Thread::TYPE_MESSAGE;
        $outboundThread->status          = $conversation->status;
        $outboundThread->state           = Thread::STATE_PUBLISHED;
        $outboundThread->body            = 'Hola, tens un missatge pendent';
        $outboundThread->source_via      = Thread::PERSON_USER;
        $outboundThread->source_type     = Thread::SOURCE_TYPE_WEB;
        $outboundThread->customer_id     = $conversation->customer_id;
        $outboundThread->save();

        WhatsAppMessage::create([
            'wamid'           => 'wamid.out-fail1',
            'account_id'      => $account->id,
            'conversation_id' => $conversation->id,
            'thread_id'       => $outboundThread->id,
            'contact_phone'   => '+34611222333',
            'direction'       => WhatsAppMessage::DIRECTION_OUTBOUND,
            'status'          => WhatsAppMessage::STATUS_SENT,
        ]);

        $statusPayload = $this->inboundPayload($account, 'x', 'x', 'x');
        $statusPayload['entry'][0]['changes'][0]['value'] = [
            'messaging_product' => 'whatsapp',
            'metadata'          => ['phone_number_id' => $account->phone_number_id],
            'statuses'          => [[
                'id'     => 'wamid.out-fail1',
                'status' => 'failed',
                'errors' => [['code' => 131047, 'title' => 'Re-engagement message']],
            ]],
        ];
        $this->runJob($account, $statusPayload);

        $this->assertEquals(WhatsAppMessage::STATUS_FAILED, WhatsAppMessage::where('wamid', 'wamid.out-fail1')->value('status'));

        $note = Thread::where('conversation_id', $conversation->id)
            ->where('type', Thread::TYPE_NOTE)
            ->where('body', 'like', '[WhatsApp delivery failed]%')
            ->first();
        $this->assertNotNull($note, 'Ha de crear una nota interna visible amb la fallida.');
        $this->assertStringContainsString('131047', $note->body);
        $this->assertStringContainsString('Re-engagement message', $note->body);
        // Issue #19: extracte del missatge, no el wamid cru.
        $this->assertStringContainsString('"Hola, tens un missatge pendent"', $note->body);
        $this->assertStringNotContainsString('wamid.out-fail1', $note->body);
    }

    /**
     * Issue #43, then #68. The reporter asked for the module's automatic
     * notes to look like a user's note, with an avatar and the name on the
     * left instead of the right. The core decides both with
     * Thread::getPerson(), which reads created_by_user_cached for a note, and
     * the module was leaving that column empty.
     *
     * Filling it with the agent whose message failed was the first answer and
     * the wrong one: the core renders a note to its own author as "you", so
     * that agent read the module's sentence about them as their own. Since
     * #68 the author is the installation's, which user exactly being
     * NoteAuthor's question and pinned in NoteAuthorTest. What this test owns
     * is that the column is filled and that it is not filled with the agent.
     */
    public function test_a_delivery_failure_note_is_attributed_to_the_installation_and_not_to_the_agent()
    {
        // An administrator has to exist for the expectation to mean anything;
        // see the same fixture in OutboundRefusalTest.
        $this->makeAdminUser();

        $agent = new User();
        $agent->first_name = 'Agent';
        $agent->last_name  = 'OfRecord';
        $agent->email      = 'agent-' . uniqid() . '@example.com';
        $agent->password   = bcrypt('secret');
        $agent->role       = User::ROLE_USER;
        $agent->save();

        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.attr-in1', '34611222333', 'hola'));
        $conversation = Conversation::find(
            WhatsAppMessage::where('wamid', 'wamid.attr-in1')->first()->conversation_id
        );

        $outboundThread = new Thread();
        $outboundThread->conversation_id     = $conversation->id;
        $outboundThread->type                = Thread::TYPE_MESSAGE;
        $outboundThread->status              = $conversation->status;
        $outboundThread->state               = Thread::STATE_PUBLISHED;
        $outboundThread->body                = 'A reply that Meta will reject';
        $outboundThread->source_via          = Thread::PERSON_USER;
        $outboundThread->source_type         = Thread::SOURCE_TYPE_WEB;
        $outboundThread->customer_id         = $conversation->customer_id;
        $outboundThread->created_by_user_id  = $agent->id;
        $outboundThread->save();

        WhatsAppMessage::create([
            'wamid'           => 'wamid.attr-out1',
            'account_id'      => $account->id,
            'conversation_id' => $conversation->id,
            'thread_id'       => $outboundThread->id,
            'contact_phone'   => '+34611222333',
            'direction'       => WhatsAppMessage::DIRECTION_OUTBOUND,
            'status'          => WhatsAppMessage::STATUS_SENT,
        ]);

        $statusPayload = $this->inboundPayload($account, 'x', 'x', 'x');
        $statusPayload['entry'][0]['changes'][0]['value'] = [
            'messaging_product' => 'whatsapp',
            'metadata'          => ['phone_number_id' => $account->phone_number_id],
            'statuses'          => [[
                'id'     => 'wamid.attr-out1',
                'status' => 'failed',
                'errors' => [['code' => 131047, 'title' => 'Re-engagement message']],
            ]],
        ];
        $this->runJob($account, $statusPayload);

        $note = Thread::where('conversation_id', $conversation->id)
            ->where('type', Thread::TYPE_NOTE)
            ->where('body', 'like', '[WhatsApp delivery failed]%')
            ->first();
        $this->assertNotNull($note);
        $this->assertNotNull(
            $note->created_by_user_id,
            'a note with no author takes the core print view down with it (#55)'
        );
        $this->assertNotEquals(
            $agent->id,
            $note->created_by_user_id,
            'the note named the agent whose message failed, so the core renders it to them as "you" (#68)'
        );
        $this->assertEquals(
            \App\User::ROLE_ADMIN,
            (int) \App\User::find($note->created_by_user_id)->role,
            'the delivery failure note must be signed by an administrator when no author is configured'
        );
    }

    /**
     * Issue #43, the degradation path. An old row, a deleted user or a
     * template the system sent leaves no resolvable author, and the note
     * still has to be written: it carries the only visible trace of the
     * failure. It renders as it did before, without a face.
     */
    public function test_a_delivery_failure_note_with_no_resolvable_agent_is_still_written()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.attr-in2', '34611222333', 'hola'));
        $conversation = Conversation::find(
            WhatsAppMessage::where('wamid', 'wamid.attr-in2')->first()->conversation_id
        );

        // No thread_id at all: the thread the message belonged to is gone.
        WhatsAppMessage::create([
            'wamid'           => 'wamid.attr-out2',
            'account_id'      => $account->id,
            'conversation_id' => $conversation->id,
            'thread_id'       => null,
            'contact_phone'   => '+34611222333',
            'direction'       => WhatsAppMessage::DIRECTION_OUTBOUND,
            'status'          => WhatsAppMessage::STATUS_SENT,
        ]);

        $statusPayload = $this->inboundPayload($account, 'x', 'x', 'x');
        $statusPayload['entry'][0]['changes'][0]['value'] = [
            'messaging_product' => 'whatsapp',
            'metadata'          => ['phone_number_id' => $account->phone_number_id],
            'statuses'          => [[
                'id'     => 'wamid.attr-out2',
                'status' => 'failed',
                'errors' => [['code' => 131047, 'title' => 'Re-engagement message']],
            ]],
        ];
        $this->runJob($account, $statusPayload);

        $note = Thread::where('conversation_id', $conversation->id)
            ->where('type', Thread::TYPE_NOTE)
            ->where('body', 'like', '[WhatsApp delivery failed]%')
            ->first();
        $this->assertNotNull($note, 'the note must survive an unresolvable author');
        // Until issue #55 this asserted null, which was the point of the
        // test: the note had to be written even when no agent could be
        // resolved. The note is still written; what changed is that an
        // authorless one broke the core's print view, so a note nobody wrote
        // now carries the installation's administrator. See NoteAuthorTest.
        $this->assertEquals(\App\User::getSuperAdmin()->id, $note->created_by_user_id);
    }

    public function test_status_failed_asincron_no_duplica_la_nota_en_rebre_el_webhook_dues_vegades()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.fail-in2', '34611222333', 'hola'));
        $inbound      = WhatsAppMessage::where('wamid', 'wamid.fail-in2')->first();
        $conversation = Conversation::find($inbound->conversation_id);

        $outboundThread = new Thread();
        $outboundThread->conversation_id = $conversation->id;
        $outboundThread->type            = Thread::TYPE_MESSAGE;
        $outboundThread->status          = $conversation->status;
        $outboundThread->state           = Thread::STATE_PUBLISHED;
        $outboundThread->body            = 'x';
        $outboundThread->source_via      = Thread::PERSON_USER;
        $outboundThread->source_type     = Thread::SOURCE_TYPE_WEB;
        $outboundThread->customer_id     = $conversation->customer_id;
        $outboundThread->save();

        WhatsAppMessage::create([
            'wamid'           => 'wamid.out-fail2',
            'account_id'      => $account->id,
            'conversation_id' => $conversation->id,
            'thread_id'       => $outboundThread->id,
            'contact_phone'   => '+34611222333',
            'direction'       => WhatsAppMessage::DIRECTION_OUTBOUND,
            'status'          => WhatsAppMessage::STATUS_SENT,
        ]);

        $statusPayload = $this->inboundPayload($account, 'x', 'x', 'x');
        $statusPayload['entry'][0]['changes'][0]['value'] = [
            'messaging_product' => 'whatsapp',
            'metadata'          => ['phone_number_id' => $account->phone_number_id],
            'statuses'          => [[
                'id' => 'wamid.out-fail2', 'status' => 'failed', 'errors' => [['code' => 470]],
            ]],
        ];
        $this->runJob($account, $statusPayload);
        $this->runJob($account, $statusPayload);

        $this->assertEquals(
            1,
            Thread::where('conversation_id', $conversation->id)
                ->where('body', 'like', '[WhatsApp delivery failed]%')
                ->count()
        );
    }

    /**
     * Helper per als casos de fallida asíncrona (#19): deixa la conversa amb
     * un missatge outbound nostre llest per rebre un status 'failed'.
     */
    protected function seedOutboundForFailure($account, string $inboundWamid, string $outboundWamid, string $body): array
    {
        $this->runJob($account, $this->inboundPayload($account, $inboundWamid, '34611222333', 'hola'));
        $inbound      = WhatsAppMessage::where('wamid', $inboundWamid)->first();
        $conversation = Conversation::find($inbound->conversation_id);

        $thread = new Thread();
        $thread->conversation_id = $conversation->id;
        $thread->type            = Thread::TYPE_MESSAGE;
        $thread->status          = $conversation->status;
        $thread->state           = Thread::STATE_PUBLISHED;
        $thread->body            = $body;
        $thread->source_via      = Thread::PERSON_USER;
        $thread->source_type     = Thread::SOURCE_TYPE_WEB;
        $thread->customer_id     = $conversation->customer_id;
        $thread->save();

        WhatsAppMessage::create([
            'wamid'           => $outboundWamid,
            'account_id'      => $account->id,
            'conversation_id' => $conversation->id,
            'thread_id'       => $thread->id,
            'contact_phone'   => '+34611222333',
            'direction'       => WhatsAppMessage::DIRECTION_OUTBOUND,
            'status'          => WhatsAppMessage::STATUS_SENT,
        ]);

        return [$conversation, $thread];
    }

    protected function failedStatusPayload($account, string $wamid): array
    {
        $payload = $this->inboundPayload($account, 'x', 'x', 'x');
        $payload['entry'][0]['changes'][0]['value'] = [
            'messaging_product' => 'whatsapp',
            'metadata'          => ['phone_number_id' => $account->phone_number_id],
            'statuses'          => [[
                'id' => $wamid, 'status' => 'failed', 'errors' => [['code' => 131047]],
            ]],
        ];

        return $payload;
    }

    public function test_extracte_de_la_nota_es_talla_als_60_caracters()
    {
        $account = $this->createTestAccount();
        $llarg   = str_repeat('a', 80);
        [$conversation] = $this->seedOutboundForFailure($account, 'wamid.fail-in-long', 'wamid.out-long', $llarg);

        $this->runJob($account, $this->failedStatusPayload($account, 'wamid.out-long'));

        $note = Thread::where('conversation_id', $conversation->id)
            ->where('type', Thread::TYPE_NOTE)
            ->where('body', 'like', '[WhatsApp delivery failed]%')
            ->first();
        $this->assertNotNull($note);
        $this->assertStringContainsString('"' . str_repeat('a', 60) . '…"', $note->body);
    }

    public function test_with_no_message_body_the_note_names_the_kind_and_not_the_identifier()
    {
        // Media with no caption: there is no text to quote. This used to
        // fall back to Meta's message id, which carries the contact's
        // phone number in base64 and left a readable copy of it in a note
        // body that no erasure reaches (T02).
        $account = $this->createTestAccount();
        [$conversation] = $this->seedOutboundForFailure($account, 'wamid.fail-in-empty', 'wamid.out-empty', '');

        $this->runJob($account, $this->failedStatusPayload($account, 'wamid.out-empty'));

        $note = Thread::where('conversation_id', $conversation->id)
            ->where('type', Thread::TYPE_NOTE)
            ->where('body', 'like', '[WhatsApp delivery failed]%')
            ->first();
        $this->assertNotNull($note);
        $this->assertStringNotContainsString('wamid.out-empty', $note->body);
        $this->assertStringContainsString('a message with no text', $note->body);
    }

    public function test_una_fallida_reobre_la_conversa_tancada()
    {
        $account = $this->createTestAccount();
        [$conversation] = $this->seedOutboundForFailure($account, 'wamid.fail-in-closed', 'wamid.out-closed', 'text');

        $conversation->status = Conversation::STATUS_CLOSED;
        $conversation->save();

        $this->runJob($account, $this->failedStatusPayload($account, 'wamid.out-closed'));

        $this->assertEquals(
            Conversation::STATUS_ACTIVE,
            Conversation::find($conversation->id)->status,
            'Una fallida de lliurament ha de tornar la conversa a Activa.'
        );
    }

    public function test_una_fallida_no_treu_la_conversa_de_correu_brossa()
    {
        $account = $this->createTestAccount();
        [$conversation] = $this->seedOutboundForFailure($account, 'wamid.fail-in-spam', 'wamid.out-spam', 'text');

        $conversation->status = Conversation::STATUS_SPAM;
        $conversation->save();

        $this->runJob($account, $this->failedStatusPayload($account, 'wamid.out-spam'));

        $this->assertEquals(
            Conversation::STATUS_SPAM,
            Conversation::find($conversation->id)->status,
            'Una conversa marcada com a spam no s\'ha de ressuscitar.'
        );
    }

    public function test_dos_missatges_fallits_a_la_mateixa_conversa_generen_dues_notes()
    {
        // Cas límit plantejat pel reportador: una tanda d'enviaments seguits
        // on en fallen més d'un. La idempotència és per missatge, no per
        // conversa, així que cada wamid fallit manté la seva nota.
        $account = $this->createTestAccount();
        [$conversation] = $this->seedOutboundForFailure($account, 'wamid.fail-in-multi', 'wamid.out-multi1', 'primer missatge');

        $segon = new Thread();
        $segon->conversation_id = $conversation->id;
        $segon->type            = Thread::TYPE_MESSAGE;
        $segon->status          = $conversation->status;
        $segon->state           = Thread::STATE_PUBLISHED;
        $segon->body            = 'segon missatge';
        $segon->source_via      = Thread::PERSON_USER;
        $segon->source_type     = Thread::SOURCE_TYPE_WEB;
        $segon->customer_id     = $conversation->customer_id;
        $segon->save();

        WhatsAppMessage::create([
            'wamid'           => 'wamid.out-multi2',
            'account_id'      => $account->id,
            'conversation_id' => $conversation->id,
            'thread_id'       => $segon->id,
            'contact_phone'   => '+34611222333',
            'direction'       => WhatsAppMessage::DIRECTION_OUTBOUND,
            'status'          => WhatsAppMessage::STATUS_SENT,
        ]);

        $this->runJob($account, $this->failedStatusPayload($account, 'wamid.out-multi1'));
        $this->runJob($account, $this->failedStatusPayload($account, 'wamid.out-multi2'));

        $notes = Thread::where('conversation_id', $conversation->id)
            ->where('type', Thread::TYPE_NOTE)
            ->where('body', 'like', '[WhatsApp delivery failed]%')
            ->get();

        $this->assertCount(2, $notes);
        $bodies = $notes->pluck('body')->implode(' | ');
        $this->assertStringContainsString('"primer missatge"', $bodies);
        $this->assertStringContainsString('"segon missatge"', $bodies);
    }

    /**
     * Issue #25, punt 1: una fallida asíncrona ha de deixar rastre al
     * registre. Abans només creava la nota a la conversa i el log quedava
     * mut, que és el que la #18 demanava des del principi.
     */
    public function test_una_fallida_asincrona_es_registra_al_log()
    {
        Log::spy();
        $account = $this->createTestAccount();
        $this->seedOutboundForFailure($account, 'wamid.in-log', 'wamid.out-log', 'text');

        $payload = $this->failedStatusPayload($account, 'wamid.out-log');
        $payload['entry'][0]['changes'][0]['value']['statuses'][0]['errors'][0]['title'] = 'Re-engagement message';
        $this->runJob($account, $payload);

        Log::shouldHaveReceived('error')->withArgs(function ($message, $context = []) {
            return strpos($message, '131047') !== false
                && ($context['source'] ?? null) === 'async'
                && ($context['error_code'] ?? null) === '131047'
                // By its fingerprint and never the raw ID, which carries the
                // customer's phone number (#71).
                && ($context['message_fingerprint'] ?? null) === \Modules\MetaWhatsApp\Models\WhatsAppMessage::erasedWamid('wamid.out-log')
                && !array_key_exists('wamid', $context);
        })->once();
    }

    /**
     * Issue #25, punt 2: el 131047 arriba pel webhook (Meta el documenta
     * com a síncron, però a la pràctica no ho és) i s'ha d'identificar
     * com a finestra caducada, no com un error genèric.
     */
    public function test_un_131047_asincron_sidentifica_com_a_finestra_caducada()
    {
        Log::spy();
        $account = $this->createTestAccount();
        $this->seedOutboundForFailure($account, 'wamid.in-win', 'wamid.out-win', 'text');

        $this->runJob($account, $this->failedStatusPayload($account, 'wamid.out-win'));

        Log::shouldHaveReceived('error')->withArgs(function ($message) {
            return $message === '[MetaWhatsApp] Outside the 24h window (131047): message not delivered';
        })->once();

        $this->assertEquals('131047', WhatsAppMessage::where('wamid', 'wamid.out-win')->value('error_code'));
    }

    /**
     * Issue #25, punt 3: un 190 asíncron es registra i es persisteix, però
     * NO desactiva el compte. Un token rebutjat dins d'un estat de
     * lliurament és evidència més feble que un que rebutja la nostra crida.
     */
    public function test_un_190_asincron_no_desactiva_el_compte()
    {
        Log::spy();
        $account = $this->createTestAccount();
        $this->seedOutboundForFailure($account, 'wamid.in-190', 'wamid.out-190', 'text');

        $payload = $this->failedStatusPayload($account, 'wamid.out-190');
        $payload['entry'][0]['changes'][0]['value']['statuses'][0]['errors'][0]['code'] = 190;
        $this->runJob($account, $payload);

        $this->assertTrue(
            (bool) WhatsAppAccount::find($account->id)->is_active,
            'Un 190 asíncron no ha de desactivar el compte (issue #25).'
        );
        $this->assertEquals('190', WhatsAppMessage::where('wamid', 'wamid.out-190')->value('error_code'));

        Log::shouldHaveReceived('error')->withArgs(function ($message, $context = []) {
            return $message === '[MetaWhatsApp] Access token rejected by Meta (190)'
                && ($context['source'] ?? null) === 'async';
        })->once();
    }

    /**
     * Issue #25, punt 4: Meta pot lliurar el mateix error pels dos canals.
     * failure_noted_at (issue #19) evita registrar-lo i anotar-lo dues
     * vegades.
     */
    public function test_failure_noted_at_evita_registrar_la_fallida_dues_vegades()
    {
        Log::spy();
        $account = $this->createTestAccount();
        [$conversation] = $this->seedOutboundForFailure($account, 'wamid.in-dup', 'wamid.out-dup', 'text');

        $payload = $this->failedStatusPayload($account, 'wamid.out-dup');
        $this->runJob($account, $payload);
        $this->runJob($account, $payload);

        Log::shouldHaveReceived('error')->withArgs(function ($message) {
            return strpos($message, '131047') !== false;
        })->once();

        $this->assertEquals(
            1,
            Thread::where('conversation_id', $conversation->id)
                ->where('type', Thread::TYPE_NOTE)
                ->where('body', 'like', '[WhatsApp delivery failed]%')
                ->count()
        );
    }

    /**
     * Una fallida sobre un missatge ENTRANT no és nostra per reportar, i
     * si es registrés no pararia mai: no hi ha res que la marqui com a
     * vista i Meta reenvia els webhooks.
     */
    public function test_una_fallida_sobre_un_missatge_entrant_no_es_registra()
    {
        Log::spy();
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.in-only', '34611222333', 'hola'));

        $payload = $this->failedStatusPayload($account, 'wamid.in-only');
        $this->runJob($account, $payload);
        $this->runJob($account, $payload);

        Log::shouldNotHaveReceived('error');
    }

    /**
     * Un segon 'failed' sense clau errors no ha d'esborrar el codi que ja
     * teníem: era la raó per la qual el missatge va fallar.
     */
    public function test_un_status_sense_errors_no_esborra_el_codi_derror()
    {
        $account = $this->createTestAccount();
        $this->seedOutboundForFailure($account, 'wamid.in-keep', 'wamid.out-keep', 'text');

        $this->runJob($account, $this->failedStatusPayload($account, 'wamid.out-keep'));

        $sense = $this->failedStatusPayload($account, 'wamid.out-keep');
        unset($sense['entry'][0]['changes'][0]['value']['statuses'][0]['errors']);
        $this->runJob($account, $sense);

        $this->assertEquals(
            '131047',
            WhatsAppMessage::where('wamid', 'wamid.out-keep')->value('error_code'),
            'Un status posterior sense errors no ha de buidar el codi.'
        );
    }

    public function test_status_failed_dun_missatge_inbound_no_crea_nota()
    {
        // El 'failed' de Meta reporta l'entrega d'un enviament nostre: no té
        // sentit aplicar-ho a un missatge inbound (client -> nosaltres).
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.fail-in3', '34611222333', 'hola'));

        $statusPayload = $this->inboundPayload($account, 'x', 'x', 'x');
        $statusPayload['entry'][0]['changes'][0]['value'] = [
            'messaging_product' => 'whatsapp',
            'metadata'          => ['phone_number_id' => $account->phone_number_id],
            'statuses'          => [[
                'id' => 'wamid.fail-in3', 'status' => 'failed', 'errors' => [['code' => 470]],
            ]],
        ];
        $this->runJob($account, $statusPayload);

        $this->assertFalse(
            Thread::where('type', Thread::TYPE_NOTE)
                ->where('body', 'like', '[WhatsApp delivery failed]%')
                ->exists()
        );
    }

    public function test_subject_amb_plantilla_personalitzada_substitueix_year_i_phone()
    {
        $account = $this->createTestAccount();
        $account->conversation_subject_template = 'WhatsApp conversation %YEAR% - :phone';
        $account->save();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.in10', '34611222333', 'hola'));

        $msg = WhatsAppMessage::where('wamid', 'wamid.in10')->first();
        $conversation = Conversation::find($msg->conversation_id);

        $this->assertEquals('WhatsApp conversation ' . date('Y') . ' - +34611222333', $conversation->subject);
    }

    public function test_subject_sense_plantilla_usa_el_format_per_defecte()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.in11', '34611222333', 'hola'));

        $msg = WhatsAppMessage::where('wamid', 'wamid.in11')->first();
        $conversation = Conversation::find($msg->conversation_id);

        $this->assertEquals('WhatsApp +34611222333', $conversation->subject);
    }

    /**
     * A status is always about a message that already existed, and a status
     * dated before its own row is now refused as the garbage value it looks
     * like. So the row is put where it belongs in time, which is also what
     * stops this case passing for the wrong reason: with both times falling
     * back to now() the two would match whatever the code did with Meta's.
     */
    private function backdate(string $wamid, int $minutes): void
    {
        WhatsAppMessage::where('wamid', $wamid)->update(['created_at' => now()->subMinutes($minutes)]);
    }

    public function test_status_read_sense_delivered_previ_omple_els_dos_timestamps()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.in8', '34611222333', 'hola'));
        $this->backdate('wamid.in8', 30);

        $readAt = now()->subMinutes(10)->timestamp;

        $statusPayload = $this->inboundPayload($account, 'x', 'x', 'x');
        $statusPayload['entry'][0]['changes'][0]['value'] = [
            'messaging_product' => 'whatsapp',
            'metadata'          => ['phone_number_id' => $account->phone_number_id],
            'statuses'          => [[
                'id'        => 'wamid.in8',
                'status'    => 'read',
                'timestamp' => (string) $readAt,
            ]],
        ];
        $this->runJob($account, $statusPayload);

        $msg = WhatsAppMessage::where('wamid', 'wamid.in8')->first();
        $this->assertEquals($readAt, $msg->read_at->timestamp);
        $this->assertEquals(
            $readAt,
            $msg->delivered_at->timestamp,
            'a read with no delivered before it leaves the delivery time empty'
        );
    }

    /**
     * The times were fixed constants from 2023 until the 3.0.0 review, which
     * read as a delivery that happened before the message existed. A status
     * dated before its own row is now refused, because that is what a
     * garbage value looks like, so the fixture says what it means: delivered
     * a while ago, read after that.
     */
    public function test_status_delivered_seguit_de_read_no_sobreescriu_delivered_at()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.in9', '34611222333', 'hola'));
        $this->backdate('wamid.in9', 30);

        $deliveredAt = now()->subMinutes(10)->timestamp;
        $readAt      = now()->subMinutes(4)->timestamp;

        $deliveredPayload = $this->inboundPayload($account, 'x', 'x', 'x');
        $deliveredPayload['entry'][0]['changes'][0]['value'] = [
            'messaging_product' => 'whatsapp',
            'metadata'          => ['phone_number_id' => $account->phone_number_id],
            'statuses'          => [[
                'id'        => 'wamid.in9',
                'status'    => 'delivered',
                'timestamp' => (string) $deliveredAt,
            ]],
        ];
        $this->runJob($account, $deliveredPayload);

        $readPayload = $this->inboundPayload($account, 'x', 'x', 'x');
        $readPayload['entry'][0]['changes'][0]['value'] = [
            'messaging_product' => 'whatsapp',
            'metadata'          => ['phone_number_id' => $account->phone_number_id],
            'statuses'          => [[
                'id'        => 'wamid.in9',
                'status'    => 'read',
                'timestamp' => (string) $readAt,
            ]],
        ];
        $this->runJob($account, $readPayload);

        $msg = WhatsAppMessage::where('wamid', 'wamid.in9')->first();
        $this->assertEquals($deliveredAt, $msg->delivered_at->timestamp, 'the read rewrote the delivery time');
        $this->assertEquals($readAt, $msg->read_at->timestamp);
    }

    /**
     * Was test_tipus_no_suportat_es_descarta_sense_efectes, which asserted
     * that an `order` left no row and no conversation. T39 reversed that on
     * purpose: a message the person sent reaches the conversation even when
     * this module cannot draw it, because the alternative is a customer
     * waiting for an answer to something nobody was shown.
     *
     * What is still worth guarding is that it does not become a *second*
     * conversation: it belongs in the one the person already has.
     */
    public function test_tipus_no_suportat_va_a_la_conversa_que_ja_hi_ha()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.in6a', '34611222333', 'Hola'));
        $before = Conversation::where('mailbox_id', $account->mailbox_id)->count();

        $payload = $this->inboundPayload($account, 'wamid.in6', '34611222333', 'x');
        $payload['entry'][0]['changes'][0]['value']['messages'][0] = [
            'from'      => '34611222333',
            'id'        => 'wamid.in6',
            'timestamp' => (string) time(),
            'type'      => 'order',
            'order'     => ['catalog_id' => 'cat-1', 'product_items' => []],
        ];

        $this->runJob($account, $payload);

        $this->assertEquals(1, WhatsAppMessage::where('wamid', 'wamid.in6')->count());
        $this->assertEquals(
            $before,
            Conversation::where('mailbox_id', $account->mailbox_id)->count(),
            'the message opened a second conversation for the same person'
        );
    }

    public function test_missatge_button_es_processa_amb_el_text_del_boto()
    {
        $account = $this->createTestAccount();
        $payload = $this->inboundPayload($account, 'wamid.in7', '34611222333', 'x');
        $payload['entry'][0]['changes'][0]['value']['messages'][0] = [
            'from'      => '34611222333',
            'id'        => 'wamid.in7',
            'timestamp' => (string) time(),
            'type'      => 'button',
            'button'    => ['text' => 'Yes, continue the conversation', 'payload' => 'YES_CONTINUE'],
        ];

        $this->runJob($account, $payload);

        $msg = WhatsAppMessage::where('wamid', 'wamid.in7')->first();
        $this->assertNotNull($msg);

        $thread = Thread::find($msg->thread_id);
        $this->assertStringContainsString('Yes, continue the conversation', $thread->body);
    }

    public function test_missatge_location_es_formata_amb_enllac_de_google_maps()
    {
        $account = $this->createTestAccount();
        $payload = $this->inboundPayload($account, 'wamid.in7b', '34611222333', 'x');
        $payload['entry'][0]['changes'][0]['value']['messages'][0] = [
            'from'      => '34611222333',
            'id'        => 'wamid.in7b',
            'timestamp' => (string) time(),
            'type'      => 'location',
            'location'  => [
                'latitude'  => 41.3874,
                'longitude' => 2.1686,
                'name'      => 'Plaça Catalunya',
                'address'   => 'Barcelona, Spain',
            ],
        ];

        $this->runJob($account, $payload);

        $msg = WhatsAppMessage::where('wamid', 'wamid.in7b')->first();
        $this->assertNotNull($msg);

        $thread = Thread::find($msg->thread_id);
        $this->assertStringContainsString('Plaça Catalunya - Barcelona, Spain', $thread->body);
        $this->assertStringContainsString('https://www.google.com/maps?q=41.3874,2.1686', $thread->body);
    }

    public function test_missatge_contacts_es_processa_amb_nom_i_telefon()
    {
        $account = $this->createTestAccount();
        $payload = $this->inboundPayload($account, 'wamid.contacts1', '34611222333', 'x');
        $payload['entry'][0]['changes'][0]['value']['messages'][0] = [
            'from'      => '34611222333',
            'id'        => 'wamid.contacts1',
            'timestamp' => (string) time(),
            'type'      => 'contacts',
            'contacts'  => [
                ['name' => ['formatted_name' => 'John Smith'], 'phones' => [['phone' => '+1234567890']]],
                ['name' => ['formatted_name' => 'Jane Doe'], 'phones' => [['phone' => '+1234567891']]],
            ],
        ];

        $this->runJob($account, $payload);

        $msg    = WhatsAppMessage::where('wamid', 'wamid.contacts1')->first();
        $this->assertNotNull($msg);
        $thread = Thread::find($msg->thread_id);
        $this->assertStringContainsString('John Smith (+1234567890)', $thread->body);
        $this->assertStringContainsString('Jane Doe (+1234567891)', $thread->body);
    }

    public function test_missatge_contacts_sense_nom_ni_telefon_usa_text_generic()
    {
        $account = $this->createTestAccount();
        $payload = $this->inboundPayload($account, 'wamid.contacts2', '34611222333', 'x');
        $payload['entry'][0]['changes'][0]['value']['messages'][0] = [
            'from'      => '34611222333',
            'id'        => 'wamid.contacts2',
            'timestamp' => (string) time(),
            'type'      => 'contacts',
            'contacts'  => [['name' => [], 'phones' => []]],
        ];

        $this->runJob($account, $payload);

        $msg    = WhatsAppMessage::where('wamid', 'wamid.contacts2')->first();
        $this->assertNotNull($msg);
        $thread = Thread::find($msg->thread_id);
        $this->assertStringContainsString(
            __('metawhatsapp::metawhatsapp.contacts_shared_empty'),
            $thread->body
        );
    }

    public function test_missatge_reaction_es_processa_amb_emoji()
    {
        $account = $this->createTestAccount();
        $payload = $this->inboundPayload($account, 'wamid.in7c', '34611222333', 'x');
        $payload['entry'][0]['changes'][0]['value']['messages'][0] = [
            'from'      => '34611222333',
            'id'        => 'wamid.in7c',
            'timestamp' => (string) time(),
            'type'      => 'reaction',
            'reaction'  => ['message_id' => 'wamid.previous', 'emoji' => '👍'],
        ];

        $this->runJob($account, $payload);

        $msg = WhatsAppMessage::where('wamid', 'wamid.in7c')->first();
        $this->assertNotNull($msg);

        $thread = Thread::find($msg->thread_id);
        $this->assertStringContainsString('👍', $thread->body);
    }

    public function test_reaction_cita_extracte_del_missatge_al_qual_reacciona()
    {
        $account = $this->createTestAccount();

        // Missatge original al qual es reaccionarà.
        $this->runJob($account, $this->inboundPayload($account, 'wamid.target1', '34611222333', 'Quin és el preu del producte X?'));

        $payload = $this->inboundPayload($account, 'wamid.react1', '34611222333', 'x');
        $payload['entry'][0]['changes'][0]['value']['messages'][0] = [
            'from'      => '34611222333',
            'id'        => 'wamid.react1',
            'timestamp' => (string) time(),
            'type'      => 'reaction',
            'reaction'  => ['message_id' => 'wamid.target1', 'emoji' => '👍'],
        ];
        $this->runJob($account, $payload);

        $msg    = WhatsAppMessage::where('wamid', 'wamid.react1')->first();
        $thread = Thread::find($msg->thread_id);
        $this->assertStringContainsString('👍', $thread->body);
        $this->assertStringContainsString('Quin és el preu del producte X?', $thread->body);
    }

    public function test_reaction_eliminada_tambe_cita_extracte()
    {
        $account = $this->createTestAccount();

        $this->runJob($account, $this->inboundPayload($account, 'wamid.target2', '34611222333', 'Un altre missatge'));

        $payload = $this->inboundPayload($account, 'wamid.react2', '34611222333', 'x');
        $payload['entry'][0]['changes'][0]['value']['messages'][0] = [
            'from'      => '34611222333',
            'id'        => 'wamid.react2',
            'timestamp' => (string) time(),
            'type'      => 'reaction',
            'reaction'  => ['message_id' => 'wamid.target2', 'emoji' => ''],
        ];
        $this->runJob($account, $payload);

        $msg    = WhatsAppMessage::where('wamid', 'wamid.react2')->first();
        $thread = Thread::find($msg->thread_id);
        $this->assertStringContainsString('Un altre missatge', $thread->body);
    }

    public function test_reaction_sense_target_localitzable_cau_al_text_generic()
    {
        $account = $this->createTestAccount();
        $payload = $this->inboundPayload($account, 'wamid.react3', '34611222333', 'x');
        $payload['entry'][0]['changes'][0]['value']['messages'][0] = [
            'from'      => '34611222333',
            'id'        => 'wamid.react3',
            'timestamp' => (string) time(),
            'type'      => 'reaction',
            'reaction'  => ['message_id' => 'wamid.no-existeix', 'emoji' => '❤️'],
        ];
        $this->runJob($account, $payload);

        $msg    = WhatsAppMessage::where('wamid', 'wamid.react3')->first();
        $thread = Thread::find($msg->thread_id);
        $this->assertStringContainsString('❤️', $thread->body);
        $this->assertStringNotContainsString(':excerpt', $thread->body);
    }

    public function test_change_amb_phone_number_id_dun_altre_numero_es_descarta()
    {
        $account = $this->createTestAccount();
        $payload = $this->inboundPayload($account, 'wamid.in8', '34611222333', 'hola');
        // El change diu ser d'un altre número: no s'ha d'atribuir a aquest compte.
        $payload['entry'][0]['changes'][0]['value']['metadata']['phone_number_id'] = 'altre-numero';

        $this->runJob($account, $payload);

        $this->assertEquals(0, WhatsAppMessage::where('wamid', 'wamid.in8')->count());
    }

    public function test_inbound_amb_wa_id_i_user_id_persisteix_tots_dos()
    {
        $account = $this->createTestAccount();
        $payload = $this->inboundPayload($account, 'wamid.bs1', '34611222333', 'hola', [[
            'profile' => ['name' => 'Test'],
            'wa_id'   => '34611222333',
            'user_id' => '9876543210987654321',
        ]]);

        $this->runJob($account, $payload);

        $msg = WhatsAppMessage::where('wamid', 'wamid.bs1')->first();
        $this->assertNotNull($msg);
        $this->assertEquals('+34611222333', $msg->contact_phone);
        $this->assertEquals('9876543210987654321', $msg->contact_user_id);
        // El flux per telèfon es conserva intacte: conversa i thread creats.
        $this->assertNotNull($msg->conversation_id);
        $this->assertNotNull($msg->thread_id);
        $this->assertNotNull(Customer::getCustomerByChannel(WhatsAppAccount::CHANNEL, '+34611222333'));
    }

    public function test_bsuid_desconegut_crea_placeholder_i_conversa()
    {
        $account = $this->createTestAccount();
        $bsuid   = '1234567890123456789';
        $payload = $this->inboundPayload($account, 'wamid.f2a', $bsuid, 'hola', [[
            'profile' => ['name' => 'Anna Prova'],
            'user_id' => $bsuid,
        ]]);

        $this->runJob($account, $payload);

        // Fase 2: el BSUID resol un client placeholder amb conversa i thread.
        $customer = Customer::getCustomerByChannel(WhatsAppAccount::CHANNEL_BSUID, $bsuid);
        $this->assertNotNull($customer);
        // Named after the identifier since #59, not after the profile name
        // the payload carries. The assertion is on the displayed name because
        // how it splits across the two columns is the core's rule
        // (Customer::parseName) and not this module's decision.
        $this->assertEquals($bsuid, $customer->getFullName());
        $this->assertStringNotContainsString('Anna', $customer->getFullName());

        $msg = WhatsAppMessage::where('wamid', 'wamid.f2a')->first();
        $this->assertNotNull($msg);
        $this->assertEquals($bsuid, $msg->contact_user_id);
        $this->assertNull($msg->contact_phone);
        $this->assertNotNull($msg->conversation_id);
        $this->assertNotNull($msg->thread_id);

        $conversation = Conversation::find($msg->conversation_id);
        $this->assertEquals($customer->id, $conversation->customer_id);
    }

    public function test_bsuid_conegut_reutilitza_client_i_conversa()
    {
        $account = $this->createTestAccount();
        $bsuid   = '1234567890123456789';
        $contacts = [['profile' => ['name' => 'Anna Prova'], 'user_id' => $bsuid]];

        $this->runJob($account, $this->inboundPayload($account, 'wamid.f2b1', $bsuid, 'hola', $contacts));
        $this->runJob($account, $this->inboundPayload($account, 'wamid.f2b2', $bsuid, 'segon', $contacts));

        $msg1 = WhatsAppMessage::where('wamid', 'wamid.f2b1')->first();
        $msg2 = WhatsAppMessage::where('wamid', 'wamid.f2b2')->first();
        // Mateixa conversa (oberta) i un sol client per al mateix BSUID.
        $this->assertEquals($msg1->conversation_id, $msg2->conversation_id);
        $this->assertEquals(1, Customer::getCustomerByChannel(WhatsAppAccount::CHANNEL_BSUID, $bsuid)
            ->conversations()->count());
    }

    public function test_from_numeric_igual_a_user_id_no_es_tracta_com_telefon()
    {
        $account = $this->createTestAccount();
        // BSUID numèric de 15 dígits: passaria el regex de telèfon, però
        // contacts[].user_id idèntic delata que no és un número real.
        $bsuid   = '123456789012345';
        $payload = $this->inboundPayload($account, 'wamid.bs3', $bsuid, 'hola', [[
            'user_id' => $bsuid,
        ]]);

        $this->runJob($account, $payload);

        $msg = WhatsAppMessage::where('wamid', 'wamid.bs3')->first();
        $this->assertNotNull($msg);
        $this->assertEquals($bsuid, $msg->contact_user_id);
        $this->assertNull($msg->contact_phone);
        // Fase 2: ara sí que hi ha conversa, però via canal BSUID, mai com a telèfon.
        $this->assertNotNull($msg->conversation_id);
        $this->assertNull(Customer::getCustomerByChannel(WhatsAppAccount::CHANNEL, '+' . $bsuid));
        // Sense profile.name, el placeholder pren el BSUID com a nom.
        $this->assertEquals($bsuid, Customer::getCustomerByChannel(WhatsAppAccount::CHANNEL_BSUID, $bsuid)->first_name);
    }

    public function test_inbound_nomes_amb_wa_id_deixa_contact_user_id_null()
    {
        $account = $this->createTestAccount();
        $payload = $this->inboundPayload($account, 'wamid.bs4', '34611222333', 'hola', [[
            'profile' => ['name' => 'Test'],
            'wa_id'   => '34611222333',
        ]]);

        $this->runJob($account, $payload);

        $msg = WhatsAppMessage::where('wamid', 'wamid.bs4')->first();
        $this->assertNotNull($msg);
        $this->assertEquals('+34611222333', $msg->contact_phone);
        $this->assertNull($msg->contact_user_id);
        $this->assertNotNull($msg->conversation_id);
    }

    public function test_idempotencia_bsuid_el_mateix_wamid_no_duplica_res()
    {
        $account = $this->createTestAccount();
        $bsuid   = '1234567890123456789';
        $payload = $this->inboundPayload($account, 'wamid.bs5', $bsuid, 'hola', [[
            'user_id' => $bsuid,
        ]]);

        $this->runJob($account, $payload);
        $this->runJob($account, $payload);

        $this->assertEquals(1, WhatsAppMessage::where('wamid', 'wamid.bs5')->count());
    }

    public function test_telefon_i_bsuid_apren_el_canal_al_client_del_telefon()
    {
        $account = $this->createTestAccount();
        $bsuid   = '9876543210987654321';
        $payload = $this->inboundPayload($account, 'wamid.f2c', '34611222333', 'hola', [[
            'wa_id' => '34611222333', 'user_id' => $bsuid,
        ]]);

        $this->runJob($account, $payload);

        $byPhone = Customer::getCustomerByChannel(WhatsAppAccount::CHANNEL, '+34611222333');
        $byBsuid = Customer::getCustomerByChannel(WhatsAppAccount::CHANNEL_BSUID, $bsuid);
        // El BSUID s'ha après com a segon canal del mateix client.
        $this->assertNotNull($byBsuid);
        $this->assertEquals($byPhone->id, $byBsuid->id);
    }

    public function test_aprenentatge_bsuid_es_idempotent()
    {
        $account  = $this->createTestAccount();
        $bsuid    = '9876543210987654321';
        $contacts = [['wa_id' => '34611222333', 'user_id' => $bsuid]];

        $this->runJob($account, $this->inboundPayload($account, 'wamid.f2d1', '34611222333', 'un', $contacts));
        $this->runJob($account, $this->inboundPayload($account, 'wamid.f2d2', '34611222333', 'dos', $contacts));

        $this->assertEquals(1, CustomerChannel::where('channel', WhatsAppAccount::CHANNEL_BSUID)
            ->where('channel_id', $bsuid)->count());
    }

    public function test_conversa_tancada_es_reobre_per_defecte()
    {
        $account = $this->createTestAccount();

        $this->runJob($account, $this->inboundPayload($account, 'wamid.qw1a', '34611222333', 'hola'));
        $msg1 = WhatsAppMessage::where('wamid', 'wamid.qw1a')->first();
        $conversation = Conversation::find($msg1->conversation_id);
        $conversation->status = Conversation::STATUS_CLOSED;
        $conversation->save();

        $this->runJob($account, $this->inboundPayload($account, 'wamid.qw1b', '34611222333', 'una altra cosa'));

        // Patró de xat del core: sense l'opció de bústia, la conversa tancada
        // es reobre i el missatge nou s'hi encadena.
        $msg2 = WhatsAppMessage::where('wamid', 'wamid.qw1b')->first();
        $this->assertEquals($msg1->conversation_id, $msg2->conversation_id);
        $this->assertEquals(Conversation::STATUS_ACTIVE, Conversation::find($msg1->conversation_id)->status);
    }

    /**
     * Issue #7 was that firePostEvents() passed null as $user to
     * conversation.status_changed, which breaks modules like Workflows (they
     * read $user->id without checking) and lost the message. The answer then
     * was to always resolve a user.
     *
     * Issue #53 removed the event instead: the core never fires it for
     * anything a customer did, so inventing a user for it was the defect,
     * not the fix. The behaviour now lives in
     * Tests/CustomerReopenEventsTest.php.
     *
     * What is kept here is the rule that outlasted both tickets, and it is
     * about any future caller rather than this path: if this module ever
     * fires that event again, it may not pass null. Asserted against the
     * source, because there is no call left to run.
     */
    public function test_el_modul_no_dispara_mai_status_changed_amb_un_user_nul()
    {
        $source = file_get_contents(__DIR__ . '/../Jobs/ProcessInboundWebhook.php');

        $this->assertStringNotContainsString(
            "\\Eventy::action('conversation.status_changed'",
            $source,
            'the module fires an event the core reserves for agent actions (#53)'
        );
        $this->assertStringNotContainsString(
            'conversation.status_changed\', $conversation, null',
            $source,
            'the null that broke Workflows is back (#7)'
        );
    }

    /**
     * Issue #8 asked for the discard of an unsupported type to stop being
     * invisible, and the answer then was a log line at error level with the
     * sender in it. T39 went further: the message now reaches the
     * conversation, so the log line is no longer the only trace and no longer
     * an error, and the sender's phone number has come out of it because the
     * log is one of the places erasure cannot reach.
     *
     * What issue #8 actually asked for is still asserted, in
     * Tests/InboundUnsupportedTypeTest.php: the type is named, and the event
     * is visible. This test keeps the half that has not changed, which is that
     * the line exists at all.
     */
    public function test_tipus_no_suportat_deixa_linia_al_registre_amb_el_tipus()
    {
        Log::spy();
        $account = $this->createTestAccount();

        $payload = $this->inboundPayload($account, 'wamid.au1', '34611222333', 'irrelevant');
        $payload['entry'][0]['changes'][0]['value']['messages'][0]['type']  = 'order';
        $payload['entry'][0]['changes'][0]['value']['messages'][0]['order'] = ['catalog_id' => 'cat-1', 'product_items' => []];
        unset($payload['entry'][0]['changes'][0]['value']['messages'][0]['text']);

        $this->runJob($account, $payload);

        Log::shouldHaveReceived('warning')->withArgs(function ($message, $context = []) {
            return strpos($message, '[MetaWhatsApp]') === 0
                && ($context['type'] ?? null) === 'order';
        })->once();
    }

    public function test_conversa_tancada_amb_opcio_de_bustia_crea_conversa_nova()
    {
        $account = $this->createTestAccount();
        $account->mailbox->setMetaParam('chat_start_new', true, true);

        $this->runJob($account, $this->inboundPayload($account, 'wamid.qw2a', '34611222333', 'hola'));
        $msg1 = WhatsAppMessage::where('wamid', 'wamid.qw2a')->first();
        $conversation = Conversation::find($msg1->conversation_id);
        $conversation->status = Conversation::STATUS_CLOSED;
        $conversation->save();

        $this->runJob($account, $this->inboundPayload($account, 'wamid.qw2b', '34611222333', 'una altra cosa'));

        // Amb 'chat_start_new' actiu, la tancada no es reutilitza.
        $msg2 = WhatsAppMessage::where('wamid', 'wamid.qw2b')->first();
        $this->assertNotEquals($msg1->conversation_id, $msg2->conversation_id);
        $this->assertEquals(Conversation::STATUS_CLOSED, Conversation::find($msg1->conversation_id)->status);
    }

    /**
     * Crea conversa via inbound i hi afegeix un thread de resposta d'agent
     * amb la seva fila outbound, com deixaria SendWhatsAppMessage.
     * Retorna [Thread, WhatsAppMessage].
     */
    private function createOutboundMessage(WhatsAppAccount $account, string $wamid): array
    {
        $this->runJob($account, $this->inboundPayload($account, $wamid . '-in', '34611222333', 'hola'));
        $inbound      = WhatsAppMessage::where('wamid', $wamid . '-in')->first();
        $conversation = Conversation::find($inbound->conversation_id);

        $thread = new Thread();
        $thread->conversation_id = $conversation->id;
        $thread->user_id         = null;
        $thread->type            = Thread::TYPE_MESSAGE;
        $thread->status          = $conversation->status;
        $thread->state           = Thread::STATE_PUBLISHED;
        $thread->body            = 'resposta de prova';
        $thread->source_via      = Thread::PERSON_USER;
        $thread->source_type     = Thread::SOURCE_TYPE_WEB;
        $thread->customer_id     = $conversation->customer_id;
        $thread->save();

        $message = WhatsAppMessage::create([
            'wamid'           => $wamid,
            'account_id'      => $account->id,
            'conversation_id' => $conversation->id,
            'thread_id'       => $thread->id,
            'contact_phone'   => '+34611222333',
            'direction'       => WhatsAppMessage::DIRECTION_OUTBOUND,
            'status'          => WhatsAppMessage::STATUS_SENT,
        ]);

        return [$thread, $message];
    }

    /**
     * A Meta payload carrying one status for one wamid.
     *
     * @param array $extra the rest of the status object, for the cases that
     *                     need Meta's error block or its recipient_id
     */
    private function statusPayload(WhatsAppAccount $account, string $wamid, string $status, array $extra = []): array
    {
        $payload = $this->inboundPayload($account, 'unused', 'unused', 'unused');
        unset($payload['entry'][0]['changes'][0]['value']['messages']);
        $payload['entry'][0]['changes'][0]['value']['statuses'] = [array_merge([
            'id'     => $wamid,
            'status' => $status,
        ], $extra)];

        return $payload;
    }

    public function test_status_read_marca_el_thread_com_a_obert()
    {
        $account = $this->createTestAccount();
        [$thread, $message] = $this->createOutboundMessage($account, 'wamid.qw3');
        $this->assertNull($thread->opened_at);

        $this->runJob($account, $this->statusPayload($account, 'wamid.qw3', 'read'));

        // El 'read' de Meta usa el mateix mecanisme natiu que el píxel dels emails.
        $this->assertNotNull(Thread::find($thread->id)->opened_at);
        $this->assertEquals(WhatsAppMessage::STATUS_READ, $message->fresh()->status);
    }

    public function test_status_read_posterior_no_sobreescriu_opened_at()
    {
        $account = $this->createTestAccount();
        [$thread] = $this->createOutboundMessage($account, 'wamid.qw4');
        $original = '2026-01-01 10:00:00';
        $thread->opened_at = $original;
        $thread->save();

        $this->runJob($account, $this->statusPayload($account, 'wamid.qw4', 'read'));

        // Es conserva la primera lectura. Cast a string: robust tant si el
        // model retorna Carbon com si retorna l'string cru de la BD.
        $this->assertEquals($original, (string) Thread::find($thread->id)->opened_at);
    }

    public function test_status_delivered_no_toca_opened_at()
    {
        $account = $this->createTestAccount();
        [$thread] = $this->createOutboundMessage($account, 'wamid.qw5');

        $this->runJob($account, $this->statusPayload($account, 'wamid.qw5', 'delivered'));

        $this->assertNull(Thread::find($thread->id)->opened_at);
    }

    /**
     * 'played' arrives for voice notes once the customer actually plays
     * them, distinct from 'delivered'/'read' in Meta's own webhook. We map
     * it to the same STATUS_READ and the same native "opened" indicator as
     * 'read' already gets (issue found via the Meta changelog check), on
     * the view that a played voice note is read in every sense that
     * matters to an agent.
     */
    public function test_status_played_marca_el_thread_com_a_obert()
    {
        $account = $this->createTestAccount();
        [$thread, $message] = $this->createOutboundMessage($account, 'wamid.qw6');
        $this->assertNull($thread->opened_at);

        $this->runJob($account, $this->statusPayload($account, 'wamid.qw6', 'played'));

        $this->assertNotNull(Thread::find($thread->id)->opened_at);
        $this->assertEquals(WhatsAppMessage::STATUS_READ, $message->fresh()->status);
    }

    public function test_status_played_posterior_no_sobreescriu_opened_at()
    {
        $account = $this->createTestAccount();
        [$thread] = $this->createOutboundMessage($account, 'wamid.qw7');
        $original = '2026-01-01 10:00:00';
        $thread->opened_at = $original;
        $thread->save();

        $this->runJob($account, $this->statusPayload($account, 'wamid.qw7', 'played'));

        $this->assertEquals($original, (string) Thread::find($thread->id)->opened_at);
    }

    public function test_status_played_sense_delivered_previ_omple_els_dos_timestamps()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.in12', '34611222333', 'hola'));

        $statusPayload = $this->inboundPayload($account, 'x', 'x', 'x');
        $statusPayload['entry'][0]['changes'][0]['value'] = [
            'messaging_product' => 'whatsapp',
            'metadata'          => ['phone_number_id' => $account->phone_number_id],
            'statuses'          => [[
                'id'        => 'wamid.in12',
                'status'    => 'played',
                'timestamp' => (string) 1700000000,
            ]],
        ];
        $this->runJob($account, $statusPayload);

        $msg = WhatsAppMessage::where('wamid', 'wamid.in12')->first();
        $this->assertNotNull($msg->delivered_at);
        $this->assertNotNull($msg->read_at);
        $this->assertEquals($msg->delivered_at->timestamp, $msg->read_at->timestamp);
        $this->assertEquals(WhatsAppMessage::STATUS_READ, $msg->status);
    }

    public function test_compte_inactiu_no_processa_res()
    {
        $account = $this->createTestAccount(['is_active' => false]);
        $this->runJob($account, $this->inboundPayload($account, 'wamid.in7', '34611222333', 'hola'));

        $this->assertEquals(0, WhatsAppMessage::where('wamid', 'wamid.in7')->count());
    }

    public function test_fusio_de_placeholder_pur_en_revelar_el_telefon()
    {
        $account = $this->createTestAccount();
        $bsuid   = '1234567890123456789';

        // 1) Només arriba el BSUID: es crea un placeholder pur (sense telèfon).
        $this->runJob($account, $this->inboundPayload($account, 'wamid.f2e1', $bsuid, 'hola', [[
            'profile' => ['name' => 'Anna Prova'],
            'user_id' => $bsuid,
        ]]));
        $placeholder = Customer::getCustomerByChannel(WhatsAppAccount::CHANNEL_BSUID, $bsuid);
        $this->assertNotNull($placeholder);

        // 2) El mateix BSUID revela ara el telèfon: cal fusionar el placeholder
        // dins del client real associat al telèfon.
        $this->runJob($account, $this->inboundPayload($account, 'wamid.f2e2', '34611222333', 'segon', [[
            'wa_id' => '34611222333', 'user_id' => $bsuid,
        ]]));

        $target = Customer::getCustomerByChannel(WhatsAppAccount::CHANNEL, '+34611222333');
        $this->assertNotNull($target);
        $this->assertNotEquals($placeholder->id, $target->id);

        // El canal BSUID ara apunta al client real, no al placeholder.
        $this->assertEquals($target->id, Customer::getCustomerByChannel(WhatsAppAccount::CHANNEL_BSUID, $bsuid)->id);

        $msg1 = WhatsAppMessage::where('wamid', 'wamid.f2e1')->first();
        $msg2 = WhatsAppMessage::where('wamid', 'wamid.f2e2')->first();
        $this->assertEquals($target->id, Conversation::find($msg2->conversation_id)->customer_id);
        // La conversa del placeholder s'ha mogut i el segon missatge s'hi ha encadenat.
        $this->assertEquals($msg1->conversation_id, $msg2->conversation_id);

        // El placeholder queda inert: sense canals, sense converses i anotat.
        $placeholder = Customer::find($placeholder->id);
        $this->assertNotNull($placeholder);
        $this->assertStringContainsString('Merged into customer #' . $target->id, (string) $placeholder->notes);
        $this->assertEquals(0, CustomerChannel::where('customer_id', $placeholder->id)->count());
        $this->assertEquals(0, Conversation::where('customer_id', $placeholder->id)->count());
    }

    public function test_bsuid_de_client_real_no_es_fusiona()
    {
        $account = $this->createTestAccount();
        $bsuid   = '1234567890123456789';

        // Client real A: telèfon P1 amb BSUID après (no és placeholder pur).
        $this->runJob($account, $this->inboundPayload($account, 'wamid.f2f1', '34611222333', 'hola', [[
            'wa_id' => '34611222333', 'user_id' => $bsuid,
        ]]));
        $customerA = Customer::getCustomerByChannel(WhatsAppAccount::CHANNEL, '+34611222333');

        // Anomalia: el mateix BSUID arriba amb un telèfon diferent P2.
        $this->runJob($account, $this->inboundPayload($account, 'wamid.f2f2', '34699888777', 'hola', [[
            'wa_id' => '34699888777', 'user_id' => $bsuid,
        ]]));

        // Cap fusió: el BSUID continua apuntant a A i el missatge es resol per P2.
        $this->assertEquals($customerA->id, Customer::getCustomerByChannel(WhatsAppAccount::CHANNEL_BSUID, $bsuid)->id);
        $customerC = Customer::getCustomerByChannel(WhatsAppAccount::CHANNEL, '+34699888777');
        $this->assertNotEquals($customerA->id, $customerC->id);
        $msg2 = WhatsAppMessage::where('wamid', 'wamid.f2f2')->first();
        $this->assertEquals($customerC->id, Conversation::find($msg2->conversation_id)->customer_id);
        // A conserva els seus dos canals intactes.
        $this->assertEquals(2, CustomerChannel::where('customer_id', $customerA->id)->count());
    }

    public function test_bsuid_massa_llarg_amb_telefon_no_sapren_com_a_canal()
    {
        $account = $this->createTestAccount();
        $bsuid   = $this->bsuidTooLongForTheCore('');
        $payload = $this->inboundPayload($account, 'wamid.f2g', '34611222333', 'hola', [[
            'wa_id' => '34611222333', 'user_id' => $bsuid,
        ]]);

        $this->runJob($account, $payload);

        // El flux per telèfon no es veu afectat i el BSUID queda al missatge...
        $msg = WhatsAppMessage::where('wamid', 'wamid.f2g')->first();
        $this->assertEquals($bsuid, $msg->contact_user_id);
        $this->assertNotNull($msg->conversation_id);
        // ...però mai al canal.
        $this->assertEquals(0, CustomerChannel::where('channel_id', $bsuid)->count());
        // Sense el guard, MySQL no estricte truncaria el BSUID a 64 caràcters
        // en inserir-lo: tampoc no hi pot haver cap fila amb el prefix truncat.
        $this->assertEquals(0, CustomerChannel::where('channel_id', substr($bsuid, 0, \Modules\MetaWhatsApp\Support\CoreCompat::customerChannelIdMax()))->count());
    }

    public function test_bsuid_massa_llarg_sense_telefon_persisteix_sense_conversa()
    {
        $account = $this->createTestAccount();
        $bsuid   = $this->bsuidTooLongForTheCore('');
        $payload = $this->inboundPayload($account, 'wamid.f2h', $bsuid, 'hola', [[
            'user_id' => $bsuid,
        ]]);

        $this->runJob($account, $payload);

        // Sense telèfon ni canal possible: fallada controlada estil fase 1.
        $msg = WhatsAppMessage::where('wamid', 'wamid.f2h')->first();
        $this->assertNotNull($msg);
        $this->assertEquals($bsuid, $msg->contact_user_id);
        $this->assertNull($msg->conversation_id);
        $this->assertEquals(0, CustomerChannel::where('channel_id', $bsuid)->count());
    }

    public function test_missatge_imatge_es_descarrega_i_es_penja_com_a_adjunt()
    {
        $account = $this->createTestAccount();

        $payload = $this->inboundPayload($account, 'wamid.img1', '34611222333', 'irrelevant');
        $payload['entry'][0]['changes'][0]['value']['messages'][0]['type']  = 'image';
        $payload['entry'][0]['changes'][0]['value']['messages'][0]['image'] = [
            'id'      => 'media-123',
            'caption' => 'Look at this',
        ];
        unset($payload['entry'][0]['changes'][0]['value']['messages'][0]['text']);

        $fakeClient = \Mockery::mock(WhatsAppApiClient::class);
        $fakeClient->shouldReceive('downloadMedia')
            ->with('media-123')
            ->andReturn([
                'ok' => true, 'bytes' => 'fake-image-bytes', 'mime_type' => 'image/jpeg',
                'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false,
            ]);

        $job = new class($account->id, $payload) extends ProcessInboundWebhook {
            private $fakeApiClient;
            public function setFakeApiClient($client) {
                $this->fakeApiClient = $client;
            }
            protected function apiClient(WhatsAppAccount $account): WhatsAppApiClient {
                return $this->fakeApiClient ?? parent::apiClient($account);
            }
        };
        $job->setFakeApiClient($fakeClient);
        $job->handle();

        $msg = WhatsAppMessage::where('wamid', 'wamid.img1')->first();
        $this->assertNotNull($msg);
        $thread = Thread::find($msg->thread_id);
        $this->assertStringContainsString('Look at this', $thread->body);
        $this->assertTrue((bool) $thread->has_attachments);

        $attachment = \App\Attachment::where('thread_id', $thread->id)->first();
        $this->assertNotNull($attachment);
        $this->assertEquals('image/jpeg', $attachment->mime_type);
        $this->assertEquals(\App\Attachment::TYPE_IMAGE, $attachment->type);

        $conversation = Conversation::find($msg->conversation_id);
        $this->assertTrue((bool) $conversation->has_attachments);
    }

    public function test_missatge_sticker_es_processa_com_a_imatge()
    {
        $account = $this->createTestAccount();

        $payload = $this->inboundPayload($account, 'wamid.sti1', '34611222333', 'irrelevant');
        $payload['entry'][0]['changes'][0]['value']['messages'][0]['type']    = 'sticker';
        $payload['entry'][0]['changes'][0]['value']['messages'][0]['sticker'] = ['id' => 'media-sticker-1'];
        unset($payload['entry'][0]['changes'][0]['value']['messages'][0]['text']);

        $fakeClient = \Mockery::mock(WhatsAppApiClient::class);
        $fakeClient->shouldReceive('downloadMedia')
            ->with('media-sticker-1')
            ->andReturn([
                'ok' => true, 'bytes' => 'fake-webp-bytes', 'mime_type' => 'image/webp',
                'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false,
            ]);

        $job = new class($account->id, $payload) extends ProcessInboundWebhook {
            private $fakeApiClient;
            public function setFakeApiClient($client) {
                $this->fakeApiClient = $client;
            }
            protected function apiClient(WhatsAppAccount $account): WhatsAppApiClient {
                return $this->fakeApiClient ?? parent::apiClient($account);
            }
        };
        $job->setFakeApiClient($fakeClient);
        $job->handle();

        $msg = WhatsAppMessage::where('wamid', 'wamid.sti1')->first();
        $this->assertNotNull($msg);
        $thread = Thread::find($msg->thread_id);
        $this->assertTrue((bool) $thread->has_attachments);

        $attachment = \App\Attachment::where('thread_id', $thread->id)->first();
        $this->assertNotNull($attachment);
        $this->assertEquals('image/webp', $attachment->mime_type);
        $this->assertEquals(\App\Attachment::TYPE_IMAGE, $attachment->type);
    }

    public function test_missatge_document_sense_caption_usa_preview_generica_i_mapa_a_application()
    {
        $account = $this->createTestAccount();

        $payload = $this->inboundPayload($account, 'wamid.doc1', '34611222333', 'irrelevant');
        $payload['entry'][0]['changes'][0]['value']['messages'][0]['type']     = 'document';
        $payload['entry'][0]['changes'][0]['value']['messages'][0]['document'] = [
            'id'       => 'media-456',
            'filename' => 'invoice.pdf',
        ];
        unset($payload['entry'][0]['changes'][0]['value']['messages'][0]['text']);

        $fakeClient = \Mockery::mock(WhatsAppApiClient::class);
        $fakeClient->shouldReceive('downloadMedia')
            ->with('media-456')
            ->andReturn([
                'ok' => true, 'bytes' => 'fake-pdf-bytes', 'mime_type' => 'application/pdf',
                'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false,
            ]);

        $job = new class($account->id, $payload) extends ProcessInboundWebhook {
            private $fakeApiClient;
            public function setFakeApiClient($client) {
                $this->fakeApiClient = $client;
            }
            protected function apiClient(WhatsAppAccount $account): WhatsAppApiClient {
                return $this->fakeApiClient ?? parent::apiClient($account);
            }
        };
        $job->setFakeApiClient($fakeClient);
        $job->handle();

        $msg    = WhatsAppMessage::where('wamid', 'wamid.doc1')->first();
        $thread = Thread::find($msg->thread_id);
        $this->assertStringContainsString('document', $thread->body);

        $attachment = \App\Attachment::where('thread_id', $thread->id)->first();
        $this->assertEquals('invoice.pdf', $attachment->file_name);
        $this->assertEquals(\App\Attachment::TYPE_APPLICATION, $attachment->type);
    }

    public function test_placeholder_buit_no_descarta_el_missatge_amb_adjunt()
    {
        // #11: traduir media_preview_no_caption a una cadena buida (via el
        // mecanisme de traduccio del propi FreeScout) ha de seguir desant
        // el missatge i l'adjunt, no descartar-los silenciosament.
        Lang::addLines(['metawhatsapp::metawhatsapp.media_preview_no_caption' => ''], app()->getLocale());

        $account = $this->createTestAccount();

        $payload = $this->inboundPayload($account, 'wamid.img-empty1', '34611222333', 'irrelevant');
        $payload['entry'][0]['changes'][0]['value']['messages'][0]['type']  = 'image';
        $payload['entry'][0]['changes'][0]['value']['messages'][0]['image'] = ['id' => 'media-empty-1'];
        unset($payload['entry'][0]['changes'][0]['value']['messages'][0]['text']);

        $fakeClient = \Mockery::mock(WhatsAppApiClient::class);
        $fakeClient->shouldReceive('downloadMedia')
            ->with('media-empty-1')
            ->andReturn([
                'ok' => true, 'bytes' => 'fake-image-bytes', 'mime_type' => 'image/jpeg',
                'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false,
            ]);

        $job = new class($account->id, $payload) extends ProcessInboundWebhook {
            private $fakeApiClient;
            public function setFakeApiClient($client) {
                $this->fakeApiClient = $client;
            }
            protected function apiClient(WhatsAppAccount $account): WhatsAppApiClient {
                return $this->fakeApiClient ?? parent::apiClient($account);
            }
        };
        $job->setFakeApiClient($fakeClient);
        $job->handle();

        $msg = WhatsAppMessage::where('wamid', 'wamid.img-empty1')->first();
        $this->assertNotNull($msg, 'The message must not be discarded when the placeholder translates to an empty string.');

        $thread = Thread::find($msg->thread_id);
        $this->assertNotNull($thread);
        $this->assertTrue((bool) $thread->has_attachments);

        $attachment = \App\Attachment::where('thread_id', $thread->id)->first();
        $this->assertNotNull($attachment);
        $this->assertEquals('image/jpeg', $attachment->mime_type);
    }

    public function test_descarrega_fallida_crea_thread_amb_avis_i_sense_adjunt()
    {
        Log::spy();
        $account = $this->createTestAccount();

        $payload = $this->inboundPayload($account, 'wamid.fail1', '34611222333', 'irrelevant');
        $payload['entry'][0]['changes'][0]['value']['messages'][0]['type']  = 'video';
        $payload['entry'][0]['changes'][0]['value']['messages'][0]['video'] = ['id' => 'media-789'];
        unset($payload['entry'][0]['changes'][0]['value']['messages'][0]['text']);

        $fakeClient = \Mockery::mock(WhatsAppApiClient::class);
        $fakeClient->shouldReceive('downloadMedia')
            ->with('media-789')
            ->andReturn([
                'ok' => false, 'bytes' => null, 'mime_type' => null,
                'http_status' => 404, 'error_code' => '404', 'error_message' => 'Not found', 'transient' => false,
            ]);

        $job = new class($account->id, $payload) extends ProcessInboundWebhook {
            private $fakeApiClient;
            public function setFakeApiClient($client) {
                $this->fakeApiClient = $client;
            }
            protected function apiClient(WhatsAppAccount $account): WhatsAppApiClient {
                return $this->fakeApiClient ?? parent::apiClient($account);
            }
        };
        $job->setFakeApiClient($fakeClient);
        $job->handle();

        $msg    = WhatsAppMessage::where('wamid', 'wamid.fail1')->first();
        $this->assertNotNull($msg);
        $thread = Thread::find($msg->thread_id);
        $this->assertEquals(0, \App\Attachment::where('thread_id', $thread->id)->count());
        $this->assertFalse((bool) $thread->has_attachments);

        Log::shouldHaveReceived('error')->withArgs(function ($message, $context = []) {
            return $message === '[MetaWhatsApp] Failed to download inbound media, attachment not stored'
                && ($context['type'] ?? null) === 'video';
        })->once();
    }

    public function test_migracio_reassigna_nomes_els_channel_ids_del_modul()
    {
        $account = $this->createTestAccount();
        // Identitat nostra amb fila de missatge (com deixaria una instal·lació antiga).
        $this->runJob($account, $this->inboundPayload($account, 'wamid.qw6', '34611222333', 'hola', [[
            'wa_id' => '34611222333', 'user_id' => '9876543210987654321',
        ]]));
        // Simula l'esquema antic: les files del mòdul als canals 100/101.
        DB::table('customer_channel')->where('channel', WhatsAppAccount::CHANNEL)
            ->where('channel_id', '+34611222333')->update(['channel' => 100]);
        DB::table('customer_channel')->where('channel', WhatsAppAccount::CHANNEL_BSUID)
            ->update(['channel' => 101]);
        // Fila d'un ALTRE mòdul al canal 100: no s'ha de tocar mai.
        DB::table('customer_channel')->insert([
            'customer_id' => Conversation::first()->customer_id,
            'channel'     => 100,
            'channel_id'  => 'telegram-777',
        ]);

        (new \MigrateMetaWhatsappChannelIds())->up();

        $this->assertEquals(1, DB::table('customer_channel')
            ->where('channel', WhatsAppAccount::CHANNEL)->where('channel_id', '+34611222333')->count());
        $this->assertEquals(1, DB::table('customer_channel')
            ->where('channel', WhatsAppAccount::CHANNEL_BSUID)->where('channel_id', '9876543210987654321')->count());
        // La fila aliena continua intacta al canal 100.
        $this->assertEquals(1, DB::table('customer_channel')
            ->where('channel', 100)->where('channel_id', 'telegram-777')->count());

        (new \MigrateMetaWhatsappChannelIds())->down();
        $this->assertEquals(1, DB::table('customer_channel')
            ->where('channel', 100)->where('channel_id', '+34611222333')->count());
        // La fila aliena tampoc no s'ha tocat en el rollback.
        $this->assertEquals(1, DB::table('customer_channel')
            ->where('channel', 100)->where('channel_id', 'telegram-777')->count());
    }

    /**
     * The same migration on a core without customers.channel_id (#78): the
     * customer's flag follows our rows, and another module's customer on
     * channel 100 keeps its flag. On an older core the column decides, as the
     * test above holds.
     */
    public function test_the_channel_id_migration_moves_the_customer_flag_without_the_column()
    {
        if (\Modules\MetaWhatsApp\Support\CoreCompat::customersHaveChannelId()) {
            $this->markTestSkipped('this core still has customers.channel_id, so the column decides');
        }

        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.qw78', '34611222378', 'hola'));
        // The conversation this test just created, not the first one in a
        // database that already holds others (approved by Albert, 05-12-2026).
        $ours = Conversation::orderBy('id', 'desc')->first()->customer_id;

        DB::table('customer_channel')->where('customer_id', $ours)->update(['channel' => 100]);
        DB::table('customers')->where('id', $ours)->update(['channel' => 100]);

        $theirs = new \App\Customer();
        $theirs->first_name = 'Another module';
        $theirs->save();
        DB::table('customer_channel')->insert(['customer_id' => $theirs->id, 'channel' => 100, 'channel_id' => 'telegram-778']);
        DB::table('customers')->where('id', $theirs->id)->update(['channel' => 100]);

        (new \MigrateMetaWhatsappChannelIds())->up();

        $this->assertEquals(WhatsAppAccount::CHANNEL, DB::table('customers')->where('id', $ours)->value('channel'));
        $this->assertEquals(100, DB::table('customers')->where('id', $theirs->id)->value('channel'));

        (new \MigrateMetaWhatsappChannelIds())->down();

        $this->assertEquals(100, DB::table('customers')->where('id', $ours)->value('channel'));
        $this->assertEquals(100, DB::table('customers')->where('id', $theirs->id)->value('channel'));
    }

    /**
     * Issue #66, the wiring half. The account families are routed from the
     * job, through the guard that refuses an entry belonging to another WABA,
     * so the row has to arrive by that path and not only from a direct call
     * to the router.
     */
    public function test_an_account_restriction_arrives_through_the_job()
    {
        \Option::set('metawhatsapp.account_events', '1');
        $account = $this->createTestAccount(['waba_id' => 'waba-through-the-job']);

        $payload = [
            'object' => 'whatsapp_business_account',
            'entry'  => [[
                'id'      => $account->waba_id,
                'changes' => [[
                    'field' => 'account_update',
                    'value' => [
                        'event'            => 'ACCOUNT_RESTRICTION',
                        'restriction_info' => [['restriction_type' => 'RESTRICTED_BIZ_INITIATED_MESSAGING']],
                    ],
                ]],
            ]],
        ];

        $this->runJob($account, $payload);

        $row = \Modules\MetaWhatsApp\Models\AccountEvent::where('account_id', $account->id)->first();
        $this->assertNotNull($row, 'the restriction never reached the event log through the job');
        $this->assertEquals('error', $row->severity);
    }

    /**
     * And the guard still holds for the new families: an entry from another
     * WhatsApp account must not be filed against this one, which is the
     * check that exists because these payloads carry no metadata to resolve
     * the channel from.
     */
    public function test_an_account_restriction_from_another_waba_is_discarded()
    {
        \Option::set('metawhatsapp.account_events', '1');
        $account = $this->createTestAccount(['waba_id' => 'waba-ours']);

        $payload = [
            'object' => 'whatsapp_business_account',
            'entry'  => [[
                'id'      => 'waba-somebody-elses',
                'changes' => [[
                    'field' => 'account_update',
                    'value' => ['event' => 'ACCOUNT_RESTRICTION'],
                ]],
            ]],
        ];

        $this->runJob($account, $payload);

        $this->assertEquals(
            0,
            \Modules\MetaWhatsApp\Models\AccountEvent::where('account_id', $account->id)->count(),
            'another account\'s restriction was filed against this channel'
        );
    }

    /**
     * Issue #65, reported by MarkoD on #62 with the line numbers.
     *
     * A failed status for a wamid with no row of ours used to end in a
     * Log::debug and a return. FreeScout's default log level is error
     * (config/app.php:154), so that line is written nowhere on an ordinary
     * installation: a message failed, and the failure left no trace in the
     * conversation, in the log, or in the health panel.
     *
     * It is not an exotic case. A message sent before the module was
     * installed, a message sent from another system on the same number, and
     * a row an erasure removed all arrive here.
     *
     * What is in the line matters as much as the level. Meta's message id is
     * base64 with the contact's phone number inside it (T02), so it goes in
     * as the same one-way fingerprint the erasure uses: two failures of the
     * same message can still be told from two different messages, and the
     * number cannot be read back out of the log.
     */
    public function test_a_failed_status_for_a_message_we_cannot_match_is_logged_where_it_can_be_seen()
    {
        Log::spy();
        $account = $this->createTestAccount();

        $this->runJob($account, $this->statusPayload($account, 'wamid.unmatched-fail', 'failed', [
            'recipient_id' => '34611222333',
            'errors'       => [['code' => 131026, 'title' => 'Message undeliverable']],
        ]));

        Log::shouldHaveReceived('error')->withArgs(function ($message, $context = []) {
            return strpos($message, 'unknown') !== false
                && (string) ($context['error_code'] ?? '') === '131026'
                && ($context['error_title'] ?? null) === 'Message undeliverable'
                // The number arrives in the payload twice, as recipient_id
                // and inside the wamid, and neither may reach the log.
                && !array_key_exists('recipient_id', $context)
                && !array_key_exists('wamid', $context)
                && strpos(json_encode($context), '34611222333') === false
                && strpos(json_encode($context), 'wamid.unmatched-fail') === false;
        })->once();
    }

    /**
     * And the other half of the same issue, which is what keeps the log
     * readable: a delivered or read status for a message we cannot match
     * says nothing is wrong, so it stays as quiet as it was.
     */
    public function test_a_delivered_status_for_a_message_we_cannot_match_stays_quiet()
    {
        Log::spy();
        $account = $this->createTestAccount();

        $this->runJob($account, $this->statusPayload($account, 'wamid.unmatched-ok', 'delivered'));

        Log::shouldNotHaveReceived('error');
        Log::shouldNotHaveReceived('warning');
    }

    /**
     * Subscribes an admin (admins have access to every mailbox) to new
     * conversations through the email medium, which is also the medium that
     * feeds the notifications menu.
     */
    protected function subscribeToNewConversations(User $user): void
    {
        Subscription::create([
            'user_id' => $user->id,
            'medium'  => Subscription::MEDIUM_EMAIL,
            'event'   => Subscription::EVENT_NEW_CONVERSATION,
        ]);

        // The buffer is a static array shared by the whole PHP process, so
        // another test in this run may have left events in it. Starting from
        // empty is what makes the assertions below mean something.
        Subscription::$occurred_events = [];
    }

    /**
     * Issue #46: no agent ever got a notification for an inbound message, by
     * any medium. The core listener does not notify anyone, it only appends
     * the event to Subscription's static buffer, and the two places where
     * core flushes that buffer (the TerminateHandler middleware and the
     * FetchEmails command) never run inside a queue worker. Our job runs on
     * the queue, so every registered event died in the worker's memory.
     *
     * This asserts what the agent ends up with rather than that the flush was
     * called: a subscribed admin gets the website notification and the email
     * job, and the buffer is empty by the time the job returns.
     */
    public function test_an_inbound_message_notifies_the_subscribed_agents()
    {
        $account = $this->createTestAccount();
        $admin   = $this->makeAdminUser();
        $this->subscribeToNewConversations($admin);

        Queue::fake();
        Notification::fake();

        $this->runJob($account, $this->inboundPayload($account, 'wamid.notify1', '34611222333', 'hola'));

        $this->assertSame(
            [],
            Subscription::$occurred_events,
            'The job returned with events still buffered, so nothing flushed them.'
        );

        Notification::assertSentTo($admin, WebsiteNotification::class);

        $conversationId = (int) WhatsAppMessage::where('wamid', 'wamid.notify1')->first()->conversation_id;
        Queue::assertPushed(SendNotificationToUsers::class, function ($job) use ($admin, $conversationId) {
            $userIds = [];
            foreach ($job->users as $user) {
                $userIds[] = (int) $user->id;
            }

            return (int) $job->conversation->id === $conversationId
                && in_array((int) $admin->id, $userIds, true);
        });
    }

    /**
     * The other half of issue #46. Registration happens inside the
     * DB::transaction() of processMessage() and the buffer is a static array,
     * which no rollback touches. An exception thrown after the event was
     * registered (here, another module hooking
     * conversation.created_by_customer) leaves the buffer holding an event
     * for a conversation that was never committed, and the next flush, this
     * job's or another job's on the same worker, would notify about it.
     */
    public function test_a_rolled_back_message_leaves_nothing_behind_to_notify_about()
    {
        $account = $this->createTestAccount();
        $admin   = $this->makeAdminUser();
        $this->subscribeToNewConversations($admin);

        Queue::fake();
        Notification::fake();

        // Runs right after event(new CustomerCreatedConversation()), so the
        // event is already buffered when the transaction rolls back.
        \Eventy::addAction('conversation.created_by_customer', function () {
            throw new \RuntimeException('a module threw after the event was registered');
        }, 20, 3);

        $thrown = null;
        try {
            $this->runJob($account, $this->inboundPayload($account, 'wamid.notify2', '34611222333', 'hola'));
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'The job swallowed the exception, so the queue would never retry it.');
        $this->assertNull(
            WhatsAppMessage::where('wamid', 'wamid.notify2')->first(),
            'The message was committed, so this no longer tests a rollback.'
        );
        $this->assertSame(
            [],
            Subscription::$occurred_events,
            'A rolled back event stayed in the buffer and would be flushed by the next job.'
        );
        Notification::assertNotSentTo($admin, WebsiteNotification::class);
        Queue::assertNotPushed(SendNotificationToUsers::class);
    }
}
