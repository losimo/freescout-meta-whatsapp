<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Conversation;
use App\Customer;
use App\Thread;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Jobs\ProcessInboundWebhook;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppMessage;
use Modules\MetaWhatsApp\Models\AccountEvent;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Support\AccountEventLog;
use Modules\MetaWhatsApp\Support\ErrorRecord;
use Modules\MetaWhatsApp\Support\MetaErrorCodes;
use Modules\MetaWhatsApp\Support\OutboundGuard;
use Modules\MetaWhatsApp\Support\OutboundRecord;
use Modules\MetaWhatsApp\Support\WebhookEventRouter;

/**
 * Which Meta errors an agent sees and which an administrator sees (#67),
 * and Meta's errors for a channel with no message attached (#62).
 *
 * The rule, settled on #67: where an error arrives decides whether it
 * belongs to a conversation; its code decides only whether the
 * administrator is told as well. Every code is account-wide unless it is on
 * list 1, so a code nobody has seen reaches the administrator.
 */
class MetaErrorsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        // On by default; set here so a value left by another test cannot decide.
        ErrorRecord::setEnabled(true);
        \Option::set(AccountEventLog::OPTION_ENABLED, '');
    }

    protected function makeReply(WhatsAppAccount $account): array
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
        $thread->body               = '<p>hola</p>';
        $thread->source_via         = Thread::PERSON_USER;
        $thread->source_type        = Thread::SOURCE_TYPE_WEB;
        $thread->customer_id        = $customer->id;
        $thread->created_by_user_id = 1;
        $thread->save();

        WhatsAppMessage::create([
            'wamid'           => 'wamid.inbound-' . uniqid(),
            'account_id'      => $account->id,
            'conversation_id' => $conversation->id,
            'contact_phone'   => '+34611222333',
            'direction'       => WhatsAppMessage::DIRECTION_INBOUND,
            'status'          => WhatsAppMessage::STATUS_RECEIVED,
        ]);

        return [$conversation->fresh(), $thread];
    }

    /** A text reply Meta refuses with this code, title and details, through the real job. */
    protected function refuse(WhatsAppAccount $account, Thread $thread, string $code, string $title = 'A title', ?string $details = 'What Meta explains.')
    {
        $client = \Mockery::mock(\Modules\MetaWhatsApp\Services\WhatsAppApiClient::class);
        $client->shouldReceive('sendText')->andReturn([
            'ok'            => false,
            'wamid'         => null,
            'http_status'   => 400,
            'error_code'    => $code,
            'error_message' => '(#' . $code . ') ' . $title,
            'error_title'   => $title,
            'error_details' => $details,
            'transient'     => false,
        ]);
        $client->shouldReceive('markAsRead')->andReturn(['ok' => true, 'http_status' => 200]);

        $job = \Mockery::mock(SendWhatsAppMessage::class, [$account->id, $thread->id, '+34611222333'])->makePartial();
        $job->shouldAllowMockingProtectedMethods();
        $job->shouldReceive('apiClient')->andReturn($client);
        $job->handle();
    }

    protected function note(Conversation $conversation): ?string
    {
        $note = Thread::where('conversation_id', $conversation->id)
            ->where('type', Thread::TYPE_NOTE)
            ->where('body', 'like', OutboundGuard::NOTE_MARKER . '%')
            ->first();

        return $note ? $note->body : null;
    }

    protected function records()
    {
        return \Spatie\Activitylog\Models\Activity::where('log_name', ErrorRecord::LOG_NAME)->orderBy('id')->get();
    }

    protected function channelErrorPayload(WhatsAppAccount $account, array $errors, ?string $phoneNumberId = null): array
    {
        return [
            'object' => 'whatsapp_business_account',
            'entry'  => [[
                'id'      => $account->waba_id,
                'changes' => [[
                    'value' => [
                        'messaging_product' => 'whatsapp',
                        'metadata'          => [
                            'display_phone_number' => ltrim($account->phone_number, '+'),
                            'phone_number_id'      => $phoneNumberId ?? $account->phone_number_id,
                        ],
                        'errors' => $errors,
                    ],
                    'field' => 'messages',
                ]],
            ]],
        ];
    }

    /** Meta's own example, webhooks_reference_messages_errors.md:77-87 (2026-11-22 copy). */
    protected function rateLimit(): array
    {
        return [[
            'code'       => 130429,
            'title'      => 'Rate limit hit',
            'message'    => 'Rate limit hit',
            'error_data' => ['details' => 'Message failed to send because there were too many messages sent from this phone number in a short period of time'],
            'href'       => '/documentation/business-messaging/whatsapp/support/error-codes',
        ]];
    }

    // ------------------------------------------------------------ the lists

    /**
     * Codes Meta documents outside its error code reference page, with where.
     * Explicit and short on purpose: any other code missing from the
     * reference must still fail the two tests below.
     */
    const NOT_IN_REFERENCE = [
        '131062' => 'docs/referencia/meta-whatsapp-docs-2026-11-22/business-scoped-user-ids.md:710-711',
    ];

    /**
     * Every listed code is in Meta's error code reference. The reference is
     * Meta's text and is not published with the module, so the test is given
     * its path: METAWHATSAPP_META_ERROR_CODES, pointing at
     * docs/referencia/meta-whatsapp-docs-2026-11-26/support_error-codes.md of
     * the development repository. Without it, it is skipped and says so.
     */
    public function test_every_listed_code_is_in_metas_archived_reference()
    {
        $path = getenv('METAWHATSAPP_META_ERROR_CODES');
        if (!$path || !is_readable($path)) {
            $this->markTestSkipped('METAWHATSAPP_META_ERROR_CODES does not point at the archived support_error-codes.md');
        }

        $reference = file_get_contents($path);
        $codes     = array_unique(array_merge(array_keys(MetaErrorCodes::ONE_RECIPIENT), MetaErrorCodes::TEMPORARY));

        foreach ($codes as $code) {
            if (isset(self::NOT_IN_REFERENCE[(string) $code])) {
                continue;
            }
            $this->assertMatchesRegularExpression(
                '/^\| `' . preg_quote((string) $code, '/') . '` \|/m',
                $reference,
                'code ' . $code . ' is on a list but not in Meta\'s reference'
            );
        }
    }

    /** Same check as above for the codes that carry their own advice (#83). */
    public function test_every_own_advice_code_is_in_metas_archived_reference()
    {
        $path = getenv('METAWHATSAPP_META_ERROR_CODES');
        if (!$path || !is_readable($path)) {
            $this->markTestSkipped('METAWHATSAPP_META_ERROR_CODES does not point at the archived support_error-codes.md');
        }

        $reference = file_get_contents($path);

        foreach (array_keys(MetaErrorCodes::OWN_ADVICE) as $code) {
            if (isset(self::NOT_IN_REFERENCE[(string) $code])) {
                continue;
            }
            $this->assertMatchesRegularExpression(
                '/^\| `' . preg_quote((string) $code, '/') . '` \|/m',
                $reference,
                'code ' . $code . ' has its own advice but is not in Meta\'s reference'
            );
        }
    }

    public function test_the_lists_say_who_is_told_and_what_to_do()
    {
        $this->assertTrue(MetaErrorCodes::isOneRecipient('131047'));
        $this->assertSame(MetaErrorCodes::ADVICE_TEMPLATE, MetaErrorCodes::advice('131047'));
        $this->assertSame(MetaErrorCodes::ADVICE_LATER, MetaErrorCodes::advice('131056'));
        $this->assertSame(MetaErrorCodes::ADVICE_NO_HELP, MetaErrorCodes::advice('131049'));
        $this->assertSame(MetaErrorCodes::ADVICE_LATER, MetaErrorCodes::advice('130429'));
        $this->assertFalse(MetaErrorCodes::isOneRecipient('130429'), 'a rate limit is the whole account\'s');
        // 131066 arrives from March 2027 and only an administrator can act on it.
        $this->assertFalse(MetaErrorCodes::isOneRecipient('131066'));
        $this->assertSame(MetaErrorCodes::ADVICE_ADMIN, MetaErrorCodes::advice('131066'));
        $this->assertSame(MetaErrorCodes::ADVICE_ADMIN, MetaErrorCodes::advice('999999'), 'a code nobody has seen must reach the administrator');
        $this->assertSame('(#130429) Rate limit hit', '(#130429) ' . MetaErrorCodes::titleFrom('(#130429) Rate limit hit'));
    }

    public function test_the_five_template_codes_get_the_template_changed_advice_and_still_tell_the_administrator()
    {
        foreach (['132000', '132001', '132012', '132015', '132016'] as $code) {
            $this->assertSame(MetaErrorCodes::ADVICE_TEMPLATE_CHANGED, MetaErrorCodes::advice($code), $code);
            $this->assertFalse(MetaErrorCodes::isOneRecipient($code), $code . ': the administrator must still be told');
            $this->assertTrue(MetaErrorCodes::isKnown($code), $code);
            $this->assertArrayHasKey($code, MetaErrorCodes::OWN_ADVICE);
        }
    }

    public function test_131062_gets_its_own_advice_and_the_administrator_is_still_told()
    {
        // Meta documents it in business-scoped-user-ids.md:710-711, not in the error code reference.
        $this->assertSame(MetaErrorCodes::ADVICE_BSUID_UNSUPPORTED, MetaErrorCodes::advice('131062'));
        $this->assertFalse(MetaErrorCodes::isOneRecipient('131062'), 'the cause is a template an administrator configured');
        $this->assertTrue(MetaErrorCodes::isKnown('131062'));

        $text = __('metawhatsapp::metawhatsapp.meta_error_advice_bsuid_unsupported');
        $this->assertStringContainsString('WhatsApp ID', $text);
        $this->assertStringContainsString('template of another type', $text);
        $this->assertStringContainsString('administrator', $text);
        $this->assertStringNotContainsString('bsuid:', $text);
        $this->assertStringContainsString($text, MetaErrorCodes::noteAdvice('131062', null));
    }

    public function test_the_template_changed_advice_fits_the_banner_as_well_as_the_list()
    {
        $text = __('metawhatsapp::metawhatsapp.meta_error_advice_template_changed');
        $this->assertStringContainsString('may have changed in WhatsApp Manager', $text);
        $this->assertStringNotContainsString('open the template list again', $text);
    }

    public function test_a_132000_from_a_template_send_gets_the_template_changed_advice_and_is_recorded()
    {
        $account = $this->createTestAccount();
        [$conversation, $thread] = $this->makeReply($account);

        // MarkoD's real send, #83.
        $response = json_decode('{"error":{"message":"(#132000) Number of parameters does not match the expected number of params","code":132000,"type":"OAuthException","error_data":{"messaging_product":"whatsapp","details":"body: number of localizable_params (1) does not match the expected number of params (2)"}}}', true);

        $client = \Mockery::mock(\Modules\MetaWhatsApp\Services\WhatsAppApiClient::class);
        $client->shouldReceive('sendTemplate')->andReturn([
            'ok'            => false,
            'wamid'         => null,
            'http_status'   => 400,
            'error_code'    => (string) $response['error']['code'],
            'error_message' => $response['error']['message'],
            'error_title'   => MetaErrorCodes::titleFrom($response['error']['message']),
            'error_details' => $response['error']['error_data']['details'],
            'transient'     => false,
        ]);
        $client->shouldReceive('markAsRead')->andReturn(['ok' => true, 'http_status' => 200]);

        $job = \Mockery::mock(\Modules\MetaWhatsApp\Jobs\SendWhatsAppTemplate::class, [$account->id, $thread->id, '+34611222333', 'hello_world', 'en_US', []])->makePartial();
        $job->shouldAllowMockingProtectedMethods();
        $job->shouldReceive('makeClient')->andReturn($client);
        $job->handle();

        $note = (string) $this->note($conversation);
        $this->assertStringContainsString(__('metawhatsapp::metawhatsapp.meta_error_advice_template_changed'), $note);
        $this->assertStringContainsString('The template may have changed in WhatsApp Manager since it was offered here.', $note);
        $this->assertStringContainsString('number of localizable_params (1)', $note, 'Meta\'s details did not reach the agent');
        $this->assertStringNotContainsString(__('metawhatsapp::metawhatsapp.meta_error_advice_admin'), $note);
        $records = $this->records();
        $this->assertCount(1, $records, 'the administrator record was lost');
        $this->assertSame('132000', $records[0]->properties['code']);
        $this->assertTrue($records[0]->properties['known']);
    }

    // ------------------------------------------------- a refusal at send time

    public function test_an_account_wide_refusal_tells_the_agent_what_meta_said_and_records_it()
    {
        $account = $this->createTestAccount();
        [$conversation, $thread] = $this->makeReply($account);

        $this->refuse($account, $thread, '131042', 'Business eligibility payment issue', 'There was an error related to your payment method.');

        $note = $this->note($conversation);
        $this->assertNotNull($note, 'the refusal left no note');
        $this->assertStringContainsString('131042 (Business eligibility payment issue)', $note);
        $this->assertStringContainsString('There was an error related to your payment method.', $note, 'Meta\'s own explanation did not reach the agent');
        $this->assertStringContainsString(__('metawhatsapp::metawhatsapp.meta_error_advice_admin'), $note);

        $records = $this->records();
        $this->assertCount(1, $records, 'the administrator was not told about an account-wide refusal');
        $properties = $records[0]->properties->toArray();
        $this->assertSame([
            'source'       => ErrorRecord::SOURCE_SEND,
            'channel'      => $account->name,
            'code'         => '131042',
            'title'        => 'Business eligibility payment issue',
            'conversation' => (int) $conversation->number,
            'known'        => false,
        ], $properties);
    }

    public function test_a_refusal_about_one_recipient_stays_in_the_conversation()
    {
        $account = $this->createTestAccount();
        [$conversation, $thread] = $this->makeReply($account);

        $this->refuse($account, $thread, '131026', 'Message undeliverable');

        $this->assertStringContainsString(__('metawhatsapp::metawhatsapp.meta_error_advice_no_help'), (string) $this->note($conversation));
        $this->assertCount(0, $this->records(), 'an error about one recipient was sent to the administrator, who cannot fix it');
    }

    public function test_a_temporary_account_wide_refusal_says_to_send_it_later_and_is_recorded_as_known()
    {
        $account = $this->createTestAccount();
        [$conversation, $thread] = $this->makeReply($account);

        $this->refuse($account, $thread, '130429', 'Rate limit hit');

        $this->assertStringContainsString(__('metawhatsapp::metawhatsapp.meta_error_advice_later'), (string) $this->note($conversation));
        $this->assertTrue($this->records()[0]->properties['known']);
    }

    public function test_an_unlisted_template_code_says_it_is_a_template_problem()
    {
        $account = $this->createTestAccount();
        [$conversation, $thread] = $this->makeReply($account);

        $this->refuse($account, $thread, '132099', 'Something about a template', null);

        $note = (string) $this->note($conversation);
        $this->assertStringContainsString(__('metawhatsapp::metawhatsapp.meta_error_area_template'), $note);
        $this->assertStringNotContainsString(__('metawhatsapp::metawhatsapp.meta_error_details', ['details' => '']), $note, 'a quote of nothing was written');
    }

    public function test_with_the_switch_off_the_agent_is_still_told_and_nothing_is_recorded()
    {
        ErrorRecord::setEnabled(false);
        $account = $this->createTestAccount();
        [$conversation, $thread] = $this->makeReply($account);

        $this->refuse($account, $thread, '131042', 'Business eligibility payment issue');

        $this->assertNotNull($this->note($conversation));
        $this->assertCount(0, $this->records());
    }

    /** Only the code and the title: never Meta's details, never the number. */
    public function test_a_record_holds_no_free_text_and_no_identifier()
    {
        $account = $this->createTestAccount();
        [$conversation, $thread] = $this->makeReply($account);

        $this->refuse($account, $thread, '100', 'Invalid parameter', 'The parameter to was +34611222333');

        $json = json_encode($this->records()[0]->properties);
        $this->assertStringNotContainsString('34611222333', $json);
        $this->assertStringNotContainsString('The parameter', $json);
        $this->assertStringNotContainsString('wamid', $json);
    }

    // ------------------------------------------------------ a failed status

    public function test_a_failed_status_follows_the_same_rule()
    {
        $account = $this->createTestAccount();
        [$conversation, $thread] = $this->makeReply($account);
        WhatsAppMessage::create([
            'wamid'           => 'wamid.out-1',
            'account_id'      => $account->id,
            'conversation_id' => $conversation->id,
            'thread_id'       => $thread->id,
            'contact_phone'   => '+34611222333',
            'direction'       => WhatsAppMessage::DIRECTION_OUTBOUND,
            'status'          => WhatsAppMessage::STATUS_SENT,
        ]);
        WhatsAppMessage::create([
            'wamid'           => 'wamid.out-2',
            'account_id'      => $account->id,
            'conversation_id' => $conversation->id,
            'thread_id'       => $thread->id,
            'contact_phone'   => '+34611222333',
            'direction'       => WhatsAppMessage::DIRECTION_OUTBOUND,
            'status'          => WhatsAppMessage::STATUS_SENT,
        ]);

        foreach (['wamid.out-1' => '131050', 'wamid.out-2' => '131031'] as $wamid => $code) {
            $payload = $this->channelErrorPayload($account, []);
            unset($payload['entry'][0]['changes'][0]['value']['errors']);
            $payload['entry'][0]['changes'][0]['value']['statuses'] = [[
                'id'        => $wamid,
                'status'    => 'failed',
                'timestamp' => (string) time(),
                'errors'    => [['code' => (int) $code, 'title' => 'Title ' . $code, 'error_data' => ['details' => 'Details ' . $code]]],
            ]];
            (new ProcessInboundWebhook($account->id, $payload))->handle();
        }

        $records = $this->records();
        $this->assertCount(1, $records, 'only the account-wide failure should reach the administrator');
        $this->assertSame('131031', $records[0]->properties['code']);
        $this->assertSame(ErrorRecord::SOURCE_STATUS, $records[0]->properties['source']);

        $notes = Thread::where('conversation_id', $conversation->id)->where('type', Thread::TYPE_NOTE)->pluck('body')->implode("\n");
        $this->assertStringContainsString('Details 131031', $notes, 'Meta\'s explanation did not reach the agent');
        $this->assertStringContainsString(__('metawhatsapp::metawhatsapp.meta_error_advice_no_help'), $notes);
    }

    /** #65: no conversation, so even an error about one recipient has only this. */
    public function test_a_failure_for_a_message_we_have_no_row_for_is_recorded()
    {
        $account = $this->createTestAccount();
        $payload = $this->channelErrorPayload($account, []);
        unset($payload['entry'][0]['changes'][0]['value']['errors']);
        $payload['entry'][0]['changes'][0]['value']['statuses'] = [[
            'id'        => 'wamid.nobody-knows',
            'status'    => 'failed',
            'timestamp' => (string) time(),
            'errors'    => [['code' => 131026, 'title' => 'Message undeliverable']],
        ]];

        \Cache::forget('metawhatsapp:unknown-failure:' . WhatsAppMessage::erasedWamid('wamid.nobody-knows'));
        (new ProcessInboundWebhook($account->id, $payload))->handle();
        // Meta redelivers webhooks; the administrator hears about it once.
        (new ProcessInboundWebhook($account->id, $payload))->handle();

        $records = $this->records();
        $this->assertCount(1, $records);
        $this->assertSame(['source' => 'status', 'channel' => $account->name, 'code' => '131026', 'title' => 'Message undeliverable', 'conversation' => null, 'known' => true], $records[0]->properties->toArray());
    }

    // ------------------------------------------- #62, errors for the channel

    public function test_an_error_for_the_channel_is_logged_recorded_and_shown_on_the_panel()
    {
        \Option::set(AccountEventLog::OPTION_ENABLED, '1');
        $account = $this->createTestAccount();
        \Log::spy();

        (new ProcessInboundWebhook($account->id, $this->channelErrorPayload($account, $this->rateLimit())))->handle();

        \Log::shouldHaveReceived('error')->withArgs(function ($message, $context) {
            return strpos($message, 'Meta reported an error for the channel') !== false
                && ($context['error_code'] ?? null) === '130429'
                && strpos((string) ($context['details'] ?? ''), 'too many messages') !== false;
        })->once();

        $records = $this->records();
        $this->assertCount(1, $records);
        $this->assertSame(ErrorRecord::SOURCE_WEBHOOK, $records[0]->properties['source']);
        $this->assertSame('Rate limit hit', $records[0]->properties['title']);

        $event = AccountEvent::where('account_id', $account->id)->where('event_type', 'errors')->first();
        $this->assertNotNull($event, 'the account events table has no row while it is switched on');
        $this->assertSame('error', $event->severity);
        $this->assertSame(['code' => '130429', 'title' => 'Rate limit hit'], json_decode($event->details, true));

        $fresh = $account->fresh();
        $this->assertSame('130429', $fresh->channel_error_code);
        $this->assertSame('Rate limit hit', $fresh->channel_error_title);
        $this->assertNotNull($fresh->channel_error_at);
    }

    /** The panel is the one place left with both switches off (MarkoD on #67). */
    public function test_with_both_switches_off_the_panel_still_shows_it()
    {
        ErrorRecord::setEnabled(false);
        $account = $this->createTestAccount();

        (new ProcessInboundWebhook($account->id, $this->channelErrorPayload($account, $this->rateLimit())))->handle();

        $this->assertCount(0, $this->records());
        $this->assertSame(0, AccountEvent::where('account_id', $account->id)->count());
        $this->assertSame('130429', $account->fresh()->channel_error_code);

        $html = $this->actingAs($this->makeAdminUser())
            ->get(route('metawhatsapp.edit', ['id' => $account->id]))
            ->assertStatus(200)
            ->getContent();
        $this->assertStringContainsString(__('metawhatsapp::metawhatsapp.channel_error_title'), $html);
        $this->assertStringContainsString('Rate limit hit', $html);
    }

    /**
     * Built the way ProcessInboundWebhookTest builds it, for the reason its
     * docblock gives: the schema forbids the state, and the guard is
     * defensive. What is pinned is that the channel errors sit before it.
     */
    public function test_a_channel_without_a_mailbox_still_hears_about_its_errors()
    {
        $account = $this->createTestAccount();
        \DB::statement('SET FOREIGN_KEY_CHECKS=0');
        \App\Mailbox::where('id', $account->mailbox_id)->delete();
        \DB::statement('SET FOREIGN_KEY_CHECKS=1');

        (new ProcessInboundWebhook($account->id, $this->channelErrorPayload($account, $this->rateLimit())))->handle();

        $this->assertSame('130429', $account->fresh()->channel_error_code);
    }

    /** The phone_number_id checks run first, so another number's error is not filed here. */
    public function test_an_error_for_another_number_is_not_filed_on_this_channel()
    {
        $account = $this->createTestAccount();

        (new ProcessInboundWebhook($account->id, $this->channelErrorPayload($account, $this->rateLimit(), 'another-number-id')))->handle();

        $this->assertNull($account->fresh()->channel_error_code);
        $this->assertCount(0, $this->records());
    }

    public function test_the_panel_clears_once_a_message_arrives()
    {
        $account = $this->createTestAccount();
        (new ProcessInboundWebhook($account->id, $this->channelErrorPayload($account, $this->rateLimit())))->handle();

        (new ProcessInboundWebhook($account->id, $this->inboundPayload($account, 'wamid.after-error', '34611222333', 'hola')))->handle();

        $this->assertNull($account->fresh()->channel_error_at, 'the panel still shows an error after the channel received a message');
    }

    public function test_the_panel_clears_once_a_send_goes_through()
    {
        $account = $this->createTestAccount();
        [, $thread] = $this->makeReply($account);
        $account->setChannelError('130429', 'Rate limit hit');

        $row = OutboundRecord::begin($account->id, $thread, '+34611222333', 'service');
        OutboundRecord::sent($row, 'wamid.went-through');

        $this->assertNull($account->fresh()->channel_error_at, 'the panel still shows an error after Meta accepted a send');
    }

    // ---------------------------------------------- account events as errors

    public function test_an_account_event_rated_as_an_error_is_recorded_with_the_events_table_off()
    {
        $account = $this->createTestAccount();

        WebhookEventRouter::route($account, [
            'field' => 'account_update',
            'value' => ['event' => 'ACCOUNT_RESTRICTION', 'restriction_info' => [['restriction_type' => 'RESTRICTED_ADD_PHONE_NUMBER_ACTION']]],
        ]);
        WebhookEventRouter::route($account, [
            'field' => 'account_update',
            'value' => ['event' => 'PARTNER_ADDED'],
        ]);

        $records = $this->records();
        $this->assertCount(1, $records, 'only the error-rated event should reach the error record');
        $this->assertSame(ErrorRecord::SOURCE_ACCOUNT, $records[0]->properties['source']);
        $this->assertSame('account_update', $records[0]->properties['family']);
        $this->assertSame('ACCOUNT_RESTRICTION', $records[0]->properties['event'], 'what happened was lost');
    }

    // ------------------------------------------------- the administrator's side

    public function test_the_log_can_be_picked_under_alerts()
    {
        $this->assertContains(ErrorRecord::LOG_NAME, \Eventy::filter('activity_log.available_logs', []));
    }

    public function test_the_switch_is_saved_from_the_settings_page_and_a_save_without_it_leaves_it_alone()
    {
        $admin = $this->makeAdminUser();

        $this->actingAs($admin)
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post(route('metawhatsapp.diagnostics'), ['meta_errors' => '0', 'debug_retention' => 7]);
        $this->assertFalse(ErrorRecord::isEnabled());

        $this->actingAs($admin)
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post(route('metawhatsapp.diagnostics'), ['debug_retention' => 7]);
        $this->assertFalse(ErrorRecord::isEnabled(), 'a request that never carried the box changed it');

        $this->actingAs($admin)
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post(route('metawhatsapp.diagnostics'), ['meta_errors' => '1', 'debug_retention' => 7]);
        $this->assertTrue(ErrorRecord::isEnabled());
    }

    public function test_the_switch_is_on_when_nobody_has_touched_it()
    {
        \App\Option::where('name', ErrorRecord::OPTION_ENABLED)->delete();

        $this->assertTrue(ErrorRecord::isEnabled());
    }

    // ------------------------------------------- the code review of #67

    /** No conversation to tell an agent in, so the administrator is told whatever the code. */
    public function test_a_failure_whose_conversation_is_gone_reaches_the_administrator_once()
    {
        $account = $this->createTestAccount();
        [$conversation, $thread] = $this->makeReply($account);
        $row = WhatsAppMessage::create([
            'wamid'           => 'wamid.out-gone',
            'account_id'      => $account->id,
            'conversation_id' => $conversation->id,
            'thread_id'       => $thread->id,
            'contact_phone'   => '+34611222333',
            'direction'       => WhatsAppMessage::DIRECTION_OUTBOUND,
            'status'          => WhatsAppMessage::STATUS_SENT,
        ]);
        \DB::statement('SET FOREIGN_KEY_CHECKS=0');
        Conversation::where('id', $conversation->id)->delete();
        \DB::statement('SET FOREIGN_KEY_CHECKS=1');

        $payload = $this->channelErrorPayload($account, []);
        unset($payload['entry'][0]['changes'][0]['value']['errors']);
        $payload['entry'][0]['changes'][0]['value']['statuses'] = [[
            'id'        => 'wamid.out-gone',
            'status'    => 'failed',
            'timestamp' => (string) time(),
            'errors'    => [['code' => 131026, 'title' => 'Message undeliverable']],
        ]];

        (new ProcessInboundWebhook($account->id, $payload))->handle();
        (new ProcessInboundWebhook($account->id, $payload))->handle();

        $records = $this->records();
        $this->assertCount(1, $records, 'a failure nobody could be told about was lost, or recorded on every redelivery');
        $this->assertSame('131026', $records[0]->properties['code']);
        $this->assertNotNull($row->fresh()->failure_noted_at);
    }

    /** One delivery with an error and a message must not hide the error it has just shown. */
    public function test_an_error_and_a_message_in_one_delivery_leave_the_error_on_the_panel()
    {
        $account = $this->createTestAccount();
        $payload = $this->inboundPayload($account, 'wamid.with-error', '34611222333', 'hola');
        $payload['entry'][0]['changes'][0]['value']['errors'] = $this->rateLimit();

        (new ProcessInboundWebhook($account->id, $payload))->handle();

        $this->assertSame('130429', $account->fresh()->channel_error_code);
    }

    /** A sentence is not a title, and the record keeps no free text. */
    public function test_only_a_short_prefixed_message_counts_as_a_title()
    {
        $this->assertSame('Rate limit hit', MetaErrorCodes::titleFrom('(#130429) Rate limit hit'));
        $this->assertNull(MetaErrorCodes::titleFrom('Error validating access token: Session has expired on Monday, 30-Nov-26 10:00:00 PST.'));
        $this->assertNull(MetaErrorCodes::titleFrom('(#100) ' . str_repeat('word ', 30)));
    }

    /** Meta's words are quoted as they came, even when they look like a placeholder. */
    public function test_metas_details_are_not_rewritten_by_the_notes_placeholders()
    {
        $account = $this->createTestAccount();
        [$conversation, $thread] = $this->makeReply($account);

        $this->refuse($account, $thread, '131042', 'Payment issue', 'Check the field :error_code in your request.');

        $note = (string) $this->note($conversation);
        $this->assertStringContainsString('error_code in your request', $note);
        $this->assertSame(1, substr_count($note, '131042 (Payment issue)'), 'the code and title were spliced into Meta\'s sentence');
    }

    /** A fact about the WABA reaches every channel of it, and the administrator once. */
    public function test_an_account_event_shared_by_several_channels_is_recorded_once()
    {
        $account = $this->createTestAccount(['waba_id' => 'waba-shared-67', 'phone_number' => '+34600000067']);
        $this->createTestAccount(['waba_id' => 'waba-shared-67', 'phone_number' => '+34600000068']);

        WebhookEventRouter::route($account, [
            'field' => 'account_update',
            'value' => ['event' => 'ACCOUNT_VIOLATION', 'violation_info' => ['violation_type' => 'SPAM']],
        ]);

        $this->assertCount(1, $this->records());
    }

    /** A retried delivery of an older message does not clear an error reported after it (DeepSeek on lot 3). */
    public function test_an_older_message_does_not_clear_a_newer_error()
    {
        $account = $this->createTestAccount();
        (new ProcessInboundWebhook($account->id, $this->channelErrorPayload($account, $this->rateLimit())))->handle();

        $payload = $this->inboundPayload($account, 'wamid.older', '34611222333', 'hola');
        $payload['entry'][0]['changes'][0]['value']['messages'][0]['timestamp'] = (string) (time() - 600);
        (new ProcessInboundWebhook($account->id, $payload))->handle();

        $this->assertSame('130429', $account->fresh()->channel_error_code, 'a message sent before the error cleared it');
    }

    /** A message that throws and gets the delivery retried does not record the channel's error twice. */
    public function test_a_retried_delivery_with_an_error_and_a_throwing_message_records_the_error_once()
    {
        $account = $this->createTestAccount();
        $payload = $this->inboundPayload($account, 'wamid.throws', '34611222333', 'hola');
        $payload['entry'][0]['changes'][0]['value']['errors'] = $this->rateLimit();
        $queued = \Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
        $queued->shouldReceive('getJobId')->andReturn('job-retried-62');

        $first = \Mockery::mock(ProcessInboundWebhook::class, [$account->id, $payload])->makePartial();
        $first->shouldAllowMockingProtectedMethods();
        $first->setJob($queued);
        $first->shouldReceive('processMessage')->once()->andThrow(new \RuntimeException('first attempt'));
        try {
            $first->handle();
        } catch (\RuntimeException $e) {
        }

        $retry = new ProcessInboundWebhook($account->id, $payload);
        $retry->setJob($queued);
        $retry->handle();

        $this->assertCount(1, $this->records(), 'the retried delivery recorded the same error twice');
    }

    /** The same error delivered again after a message cleared it is shown again (whole-release review of 3.3.0). */
    public function test_the_same_error_delivered_again_is_shown_again()
    {
        $account = $this->createTestAccount();
        (new ProcessInboundWebhook($account->id, $this->channelErrorPayload($account, $this->rateLimit())))->handle();
        (new ProcessInboundWebhook($account->id, $this->inboundPayload($account, 'wamid.between', '34611222333', 'hola')))->handle();
        $this->assertNull($account->fresh()->channel_error_code);

        (new ProcessInboundWebhook($account->id, $this->channelErrorPayload($account, $this->rateLimit())))->handle();

        $this->assertSame('130429', $account->fresh()->channel_error_code, 'the error Meta reported again was swallowed');
    }

    /** A message that keeps throwing cannot keep the channel's error from being shown (code review of #75). */
    public function test_a_message_that_keeps_throwing_does_not_hide_the_channel_error()
    {
        $account = $this->createTestAccount();
        $payload = $this->inboundPayload($account, 'wamid.always-throws', '34611222333', 'hola');
        $payload['entry'][0]['changes'][0]['value']['errors'] = $this->rateLimit();

        $job = \Mockery::mock(ProcessInboundWebhook::class, [$account->id, $payload])->makePartial();
        $job->shouldAllowMockingProtectedMethods();
        $job->shouldReceive('processMessage')->andThrow(new \RuntimeException('always'));
        try {
            $job->handle();
        } catch (\RuntimeException $e) {
        }

        $this->assertSame('130429', $account->fresh()->channel_error_code);
        $this->assertCount(1, $this->records());
    }
}
