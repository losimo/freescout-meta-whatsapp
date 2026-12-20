<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Customer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Jobs\ProcessInboundWebhook;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Services\WhatsAppApiClient;
use Modules\MetaWhatsApp\Support\DebugLog;
use Modules\MetaWhatsApp\Support\DeliveryFailure;

/**
 * Issue #71: what reaches which log, at which level.
 *
 * FreeScout writes error level and above on every installation, keeps the
 * files for days, and the right-of-erasure screen cannot reach them. So a
 * line that means "somebody has to act" belongs at error, a routine line
 * stays below it, and no line carries an identifier in the clear (the guard
 * for that is in RegressionGuardsTest). The detailed log is the other side:
 * it keeps what Meta sent, and it must also have it when the channel is
 * switched off, which is when an administrator goes looking.
 */
class LogHygieneTest extends TestCase
{
    use DatabaseTransactions;

    protected function tearDown(): void
    {
        config(['metawhatsapp.debug' => false]);
        DebugLog::disable();
        if (file_exists($this->detailedLogPath())) {
            unlink($this->detailedLogPath());
        }
        parent::tearDown();
    }

    private function detailedLogPath(): string
    {
        return storage_path('logs/metawhatsapp-debug-' . date('Y-m-d') . '.log');
    }

    private function detailedLogOn(): void
    {
        config(['metawhatsapp.debug' => true]);
        if (file_exists($this->detailedLogPath())) {
            unlink($this->detailedLogPath());
        }
    }

    private function detailedLog(): string
    {
        return file_exists($this->detailedLogPath()) ? file_get_contents($this->detailedLogPath()) : '';
    }

    private function runJob(WhatsAppAccount $account, array $payload): void
    {
        (new ProcessInboundWebhook($account->id, $payload))->handle();
    }

    private function identityChange(WhatsAppAccount $account, string $wamid, ?string $from, array $system): array
    {
        $message = ['id' => $wamid, 'timestamp' => (string) time(), 'type' => 'system', 'system' => $system];
        if ($from !== null) {
            $message['from'] = $from;
        }

        return [
            'object' => 'whatsapp_business_account',
            'entry'  => [[
                'id'      => $account->waba_id,
                'changes' => [[
                    'value' => [
                        'messaging_product' => 'whatsapp',
                        'metadata'          => ['display_phone_number' => ltrim($account->phone_number, '+'), 'phone_number_id' => $account->phone_number_id],
                        'messages'          => [$message],
                    ],
                    'field' => 'messages',
                ]],
            ]],
        ];
    }

    private function loggedAt(string $level, string $fragment): bool
    {
        try {
            \Log::shouldHaveReceived($level)->withArgs(function ($message) use ($fragment) {
                return strpos($message, $fragment) !== false;
            });
        } catch (\Mockery\Exception\InvalidCountException $e) {
            return false;
        }

        return true;
    }

    /**
     * A refusal leaves the contact pointing at an identifier that will never
     * arrive again, and only a person can repair it: error, which every
     * installation writes. It was a warning, which none does by default.
     */
    public function test_an_identity_change_refused_because_the_new_number_is_taken_is_an_error()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.lh1', '34611222333', 'Hola'));
        $this->runJob($account, $this->inboundPayload($account, 'wamid.lh2', '34655444555', 'Jo soc un altre'));

        \Log::spy();
        $this->runJob($account, $this->identityChange($account, 'wamid.lhs1', '34611222333', [
            'body' => 'User changed number', 'wa_id' => '34655444555', 'type' => 'user_changed_number',
        ]));

        $this->assertTrue($this->loggedAt('error', 'already belongs to another customer'), 'the refusal was not logged at error');
    }

    public function test_an_identity_change_refused_because_the_new_id_is_too_long_is_an_error()
    {
        $account  = $this->createTestAccount();
        $oldBsuid = 'US.13491208655302741918';
        $this->runJob($account, $this->inboundPayload($account, 'wamid.lh3', $oldBsuid, 'Hola', [[
            'profile' => ['name' => 'Pau'], 'user_id' => $oldBsuid,
        ]]));
        $this->assertNotNull(Customer::getCustomerByChannel(WhatsAppAccount::CHANNEL_BSUID, $oldBsuid));

        \Log::spy();
        $this->runJob($account, $this->identityChange($account, 'wamid.lhs3', null, [
            'body' => 'User changed their WhatsApp ID', 'type' => 'user_changed_user_id',
            'user_id' => $this->bsuidTooLongForTheCore(), 'previous_user_id' => $oldBsuid,
        ]));

        $this->assertTrue($this->loggedAt('error', 'longer than customer_channel allows'), 'the refusal was not logged at error');
    }

    /**
     * Cases that shared one info line. A missing field points at a payload
     * whose shape changed; the same identifier twice is a no-op. Separate
     * tests, because Log::spy() keeps the calls of an earlier spy in the
     * same test.
     */
    public function test_an_identity_change_missing_an_identifier_is_a_warning()
    {
        $account = $this->createTestAccount();

        \Log::spy();
        $this->runJob($account, $this->identityChange($account, 'wamid.lhs4', '34611222333', [
            'body' => 'User changed number', 'type' => 'user_changed_number',
        ]));

        $this->assertTrue($this->loggedAt('warning', 'without the new identifier'), 'a missing identifier was not a warning');
    }

    /**
     * Meta documents `previous_user_id` as omitted when the previous BSUID is
     * unavailable, so its absence is not a changed payload (code review).
     */
    public function test_a_bsuid_change_without_the_previous_bsuid_stays_at_info()
    {
        $account = $this->createTestAccount();

        \Log::spy();
        $this->runJob($account, $this->identityChange($account, 'wamid.lhs8', null, [
            'body' => 'User changed their WhatsApp ID', 'type' => 'user_changed_user_id',
            'user_id' => 'US.99991208655302741918',
        ]));

        $this->assertTrue($this->loggedAt('info', 'did not have the previous identifier'));
        $this->assertFalse($this->loggedAt('warning', 'Identity change'), 'a documented omission was reported as a changed payload');
    }

    public function test_an_identity_change_to_the_same_identifier_is_debug()
    {
        $account = $this->createTestAccount();

        \Log::spy();
        $this->runJob($account, $this->identityChange($account, 'wamid.lhs5', '34611222333', [
            'body' => 'User changed number', 'wa_id' => '34611222333', 'type' => 'user_changed_number',
        ]));

        $this->assertTrue($this->loggedAt('debug', 'old and new identifiers are the same'));
        $this->assertFalse($this->loggedAt('warning', 'Identity change'), 'a harmless no-op was raised to warning');
    }

    /**
     * #102: what an installation at APP_LOG_LEVEL=info reads, and what the
     * default level (error) must not lose.
     */
    public function test_processing_a_webhook_is_debug()
    {
        $account = $this->createTestAccount();

        \Log::spy();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.lh102a', '34611222333', 'Hola'));

        $this->assertTrue($this->loggedAt('debug', 'Processing inbound webhook'));
        $this->assertFalse($this->loggedAt('info', 'Processing inbound webhook'), 'the per-webhook line is still at info');
    }

    public function test_an_identity_change_with_neither_identifier_to_move_is_debug()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.lh102b', '34611222333', 'Hola'));

        \Log::spy();
        $this->runJob($account, $this->identityChange($account, 'wamid.lhs102b', '34611222333', [
            'body' => 'User changed number', 'wa_id' => '34655444555', 'type' => 'user_changed_number',
        ]));

        $this->assertTrue($this->loggedAt('debug', 'neither identifier of this kind is on the message'));
        $this->assertFalse($this->loggedAt('info', 'neither identifier of this kind is on the message'));
    }

    public function test_a_channel_without_a_mailbox_drops_the_message_at_error()
    {
        $account = $this->createTestAccount();
        $payload = $this->inboundPayload($account, 'wamid.lh102c', '34611222333', 'Hola');
        // The mailbox of a channel can be deleted under it; the key would
        // refuse the update, so it is switched off for this one statement.
        \DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            $account->mailbox_id = 999999999;
            $account->save();
        } finally {
            \DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        \Log::spy();
        $this->runJob($account, $payload);

        $this->assertTrue($this->loggedAt('error', 'account has no mailbox'), 'a dropped message was not logged at error');
    }

    public function test_a_message_event_without_phone_number_id_is_dropped_at_error()
    {
        $account = $this->createTestAccount();
        $payload = $this->inboundPayload($account, 'wamid.lh102d', '34611222333', 'Hola');
        unset($payload['entry'][0]['changes'][0]['value']['metadata']['phone_number_id']);

        \Log::spy();
        $this->runJob($account, $payload);

        $this->assertTrue($this->loggedAt('error', 'without phone_number_id'), 'a dropped message was not logged at error');
    }

    public function test_a_job_for_a_channel_missing_or_switched_off_is_an_error()
    {
        $account = $this->createTestAccount();
        $payload = $this->inboundPayload($account, 'wamid.lh102e', '34611222333', 'Hola');
        $account->is_active = false;
        $account->save();

        \Log::spy();
        $this->runJob($account, $payload);

        $this->assertTrue($this->loggedAt('error', 'account missing or inactive'));
    }

    public function test_an_error_record_that_cannot_be_written_is_an_error()
    {
        $account = $this->createTestAccount();
        $this->app->bind(\Spatie\Activitylog\ActivityLogger::class, function () {
            throw new \RuntimeException('activity log unavailable');
        });

        \Log::spy();
        \Modules\MetaWhatsApp\Support\ErrorRecord::record($account, 'webhook', '131026', 'Undeliverable');

        $this->assertTrue($this->loggedAt('error', 'Could not write the error record'));
    }

    public function test_a_further_identifier_held_by_another_customer_is_an_error()
    {
        $holder = new Customer();
        $holder->first_name = 'Holder';
        $holder->save();
        \Modules\MetaWhatsApp\Support\CustomerMatcher::linkChannel($holder, WhatsAppAccount::CHANNEL_BSUID, 'US.LH102F');
        $other = new Customer();
        $other->first_name = 'Other';
        $other->save();

        \Log::spy();
        \Modules\MetaWhatsApp\Support\CustomerMatcher::linkChannel($other, WhatsAppAccount::CHANNEL_BSUID, 'US.LH102F');

        $this->assertTrue($this->loggedAt('error', 'Could not add a further identifier'));
    }

    public function test_an_account_update_with_no_event_is_a_warning()
    {
        $account = $this->createTestAccount();

        \Log::spy();
        \Modules\MetaWhatsApp\Support\WebhookEventRouter::route($account, ['field' => 'account_update', 'value' => []]);

        $this->assertTrue($this->loggedAt('warning', 'Account update with no event'));
    }

    /**
     * A number change carries the BSUIDs only once Meta has given the account
     * BSUIDs. Before that, its BSUID half has nothing to move, and every
     * ordinary number change must not leave a warning saying the payload
     * changed shape. A BSUID change without its BSUIDs does mean that.
     */
    public function test_a_number_change_without_bsuids_is_not_a_warning()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.lh6', '34611222333', 'Hola'));

        \Log::spy();
        $this->runJob($account, $this->identityChange($account, 'wamid.lhs6', '34611222333', [
            'body' => 'User changed number', 'wa_id' => '34655444555', 'type' => 'user_changed_number',
        ]));

        $this->assertTrue($this->loggedAt('info', 'Identity change applied'), 'the number change itself did not go through');
        $this->assertFalse($this->loggedAt('warning', 'Identity change'), 'an ordinary number change left a warning');
    }

    public function test_a_bsuid_change_without_its_bsuids_is_a_warning()
    {
        $account = $this->createTestAccount();

        \Log::spy();
        $this->runJob($account, $this->identityChange($account, 'wamid.lhs7', null, [
            'body' => 'User changed their WhatsApp ID', 'type' => 'user_changed_user_id',
        ]));

        $this->assertTrue($this->loggedAt('warning', 'without the new identifier'), 'a BSUID change without its BSUIDs was not a warning');
    }

    /**
     * The failure line names the conversation, so an administrator gets
     * there without a lookup, and the message by its fingerprint, also when
     * the caller passed neither. Since #102 it is also the line that carries
     * a second, different code, as previous_code.
     */
    public function test_the_failure_line_names_the_conversation_and_fingerprints_the_message()
    {
        $account = $this->createTestAccount();
        $row = WhatsAppMessage::create([
            'wamid'           => 'wamid.HBgLMzQ2MTEyMjIzMzMVAgARGBI1',
            'account_id'      => $account->id,
            'conversation_id' => 4242,
            'contact_phone'   => '+34611222333',
            'direction'       => WhatsAppMessage::DIRECTION_OUTBOUND,
            'status'          => WhatsAppMessage::STATUS_FAILED,
            'error_code'      => '131026',
        ]);

        \Log::spy();
        DeliveryFailure::record($account, DeliveryFailure::SOURCE_ASYNC, DeliveryFailure::SUBJECT_MESSAGE, '131049', null, [], $row);

        \Log::shouldHaveReceived('error')->once()->withArgs(function ($message, $context = []) use ($row) {
            return ($context['previous_code'] ?? null) === '131026'
                && ($context['error_code'] ?? null) === '131049'
                && ($context['conversation_id'] ?? null) === 4242
                && ($context['message_fingerprint'] ?? null) === WhatsAppMessage::erasedWamid('wamid.HBgLMzQ2MTEyMjIzMzMVAgARGBI1')
                && !in_array('wamid.HBgLMzQ2MTEyMjIzMzMVAgARGBI1', $context, true);
        });
    }

    /**
     * A channel switched off between the delivery and the run still had Meta
     * send it something, and the payload used to be written only after the
     * channel check.
     */
    public function test_the_job_writes_the_payload_to_the_detailed_log_for_a_channel_switched_off()
    {
        $account = $this->createTestAccount();
        $payload = $this->inboundPayload($account, 'wamid.lh-off', '34611222333', 'Hola');
        $account->is_active = false;
        $account->save();
        $this->detailedLogOn();

        $this->runJob($account, $payload);

        $this->assertStringContainsString('wamid.lh-off', $this->detailedLog(), 'the payload for a channel switched off was not written');
        $this->assertSame(0, WhatsAppMessage::where('wamid', 'wamid.lh-off')->count(), 'a channel switched off processed the message');
    }

    /**
     * The controller refuses a delivery for a channel that is switched off,
     * as before, but writes it to the detailed log first when the signature
     * is that channel's own. Unsigned, it writes nothing: anybody can send
     * that.
     */
    public function test_a_signed_delivery_for_a_channel_switched_off_is_written_and_still_refused()
    {
        $account = $this->createTestAccount();
        $body    = json_encode($this->inboundPayload($account, 'wamid.lh-signed', '34611222333', 'Hola'));
        $account->is_active = false;
        $account->save();
        $this->detailedLogOn();

        $response = $this->call('POST', $this->url('/meta-whatsapp/webhook'), [], [], [], $this->signedHeaders($body), $body);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringContainsString('switched off', $this->detailedLog());
        $this->assertStringContainsString('wamid.lh-signed', $this->detailedLog());
    }

    /**
     * An account level event finds its channel by WABA, and several
     * switched-off channels can share one, some holding an older secret.
     * The signature is checked against each of them, not only the first
     * (code review of #71).
     */
    public function test_a_signed_account_event_is_written_when_another_switched_off_channel_comes_first()
    {
        $stale = $this->createTestAccount(['waba_id' => 'waba-lh', 'is_active' => false]);
        $stale->app_secret = encrypt('an-older-secret');
        $stale->save();
        $this->createTestAccount(['waba_id' => 'waba-lh', 'is_active' => false]);

        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [[
            'id' => 'waba-lh', 'changes' => [['field' => 'account_update', 'value' => ['event' => 'lh-marker']]],
        ]]]);
        $this->detailedLogOn();

        $response = $this->call('POST', $this->url('/meta-whatsapp/webhook'), [], [], [], $this->signedHeaders($body), $body);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringContainsString('lh-marker', $this->detailedLog(), 'only the first switched-off channel was asked');
    }

    /**
     * #102 leaves this line where it was: a delivery for a channel nobody
     * has is somebody else's traffic or a misconfigured callback, not a lost
     * message of ours, so it stays at warning.
     */
    public function test_a_delivery_for_an_unknown_channel_is_rejected_at_warning()
    {
        $account = $this->createTestAccount();
        $payload = $this->inboundPayload($account, 'wamid.lh102g', '34611222333', 'Hola');
        $payload['entry'][0]['id'] = 'waba-nobody-' . uniqid();
        $payload['entry'][0]['changes'][0]['value']['metadata']['phone_number_id'] = 'nobody' . uniqid();
        $body = json_encode($payload);

        \Log::spy();
        $response = $this->call('POST', $this->url('/meta-whatsapp/webhook'), [], [], [], $this->signedHeaders($body), $body);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertTrue($this->loggedAt('warning', 'Webhook rejected: unknown or inactive account'));
        $this->assertFalse($this->loggedAt('error', 'Webhook rejected'), 'the rejection was raised to error');
    }

    public function test_an_unsigned_delivery_for_a_channel_switched_off_is_not_written()
    {
        $account = $this->createTestAccount();
        $body    = json_encode($this->inboundPayload($account, 'wamid.lh-forged', '34611222333', 'Hola'));
        $account->is_active = false;
        $account->save();
        $this->detailedLogOn();

        $forged = $this->call('POST', $this->url('/meta-whatsapp/webhook'), [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X-Hub-Signature-256' => 'sha256=' . str_repeat('0', 64),
        ], $body);
        $unsigned = $this->call('POST', $this->url('/meta-whatsapp/webhook'), [], [], [], ['CONTENT_TYPE' => 'application/json'], $body);

        $this->assertSame(403, $forged->getStatusCode());
        $this->assertSame(403, $unsigned->getStatusCode());
        $this->assertStringNotContainsString('wamid.lh-forged', $this->detailedLog(), 'a delivery anybody could have sent reached the detailed log');
    }

    /**
     * A cURL failure returned before the response line, so the detailed log
     * showed a request with nothing after it.
     */
    public function test_a_send_that_fails_in_curl_completes_its_pair_in_the_detailed_log()
    {
        config(['metawhatsapp.api_base' => 'http://127.0.0.1:9', 'app.proxy' => '']);
        $this->detailedLogOn();

        $result = (new WhatsAppApiClient($this->createTestAccount()))->sendText('+34611000000', 'hola');

        $this->assertFalse($result['ok']);
        $log = $this->detailedLog();
        $this->assertStringContainsString('Outbound message payload', $log);
        $this->assertStringContainsString('Outbound message failed before any response', $log, 'the request line has nothing after it');
        $this->assertStringContainsString('"bytes_uploaded":0', $log);
    }
}
