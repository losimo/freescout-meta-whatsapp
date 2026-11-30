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

    public function test_an_identity_change_to_the_same_identifier_stays_at_info()
    {
        $account = $this->createTestAccount();

        \Log::spy();
        $this->runJob($account, $this->identityChange($account, 'wamid.lhs5', '34611222333', [
            'body' => 'User changed number', 'wa_id' => '34611222333', 'type' => 'user_changed_number',
        ]));

        $this->assertTrue($this->loggedAt('info', 'old and new identifiers are the same'));
        $this->assertFalse($this->loggedAt('warning', 'Identity change'), 'a harmless no-op was raised to warning');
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
     * The second-error-code line names the conversation, so an administrator
     * gets there without a lookup, and the message by its fingerprint.
     */
    public function test_a_second_error_code_names_the_conversation_and_fingerprints_the_message()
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

        \Log::shouldHaveReceived('error')->withArgs(function ($message, $context = []) use ($row) {
            return strpos($message, 'second, different error code') !== false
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
