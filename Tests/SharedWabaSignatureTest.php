<?php

namespace Modules\MetaWhatsApp\Tests;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Modules\MetaWhatsApp\Jobs\ProcessInboundWebhook;
use Modules\MetaWhatsApp\Support\ErrorRecord;

/**
 * An account level event names only the WABA, and a WABA can be shared with
 * more than one app, each signing with its own secret (#58). Every active
 * channel on that WABA is asked, and a signed delivery none of them can
 * verify reaches the administrator, at most once an hour. Through the real
 * route.
 */
class SharedWabaSignatureTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        ErrorRecord::setEnabled(true);
        Queue::fake();
    }

    protected function accountEvent(string $waba): string
    {
        return json_encode(['object' => 'whatsapp_business_account', 'entry' => [[
            'id' => $waba, 'changes' => [['field' => 'account_update', 'value' => ['event' => 'ACCOUNT_VIOLATION']]],
        ]]]);
    }

    protected function deliver(string $body, array $headers)
    {
        return $this->call('POST', $this->url('/meta-whatsapp/webhook'), [], [], [], $headers + ['CONTENT_TYPE' => 'application/json'], $body);
    }

    protected function signedWith(string $secret, string $body): array
    {
        return ['HTTP_X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', $body, $secret)];
    }

    protected function signatureRecords()
    {
        return \Spatie\Activitylog\Models\Activity::where('log_name', ErrorRecord::LOG_NAME)
            ->where('properties', 'like', '%signature_matches_no_channel%')
            ->get();
    }

    public function test_an_event_signed_by_the_second_app_on_a_shared_waba_is_accepted_and_filed_on_its_channel()
    {
        $first  = $this->createTestAccount(['waba_id' => 'waba-shared-58', 'phone_number' => '+34600000581']);
        $second = $this->createTestAccount(['waba_id' => 'waba-shared-58', 'phone_number' => '+34600000582']);
        $second->app_secret = encrypt('the-other-apps-secret');
        $second->save();
        $body = $this->accountEvent('waba-shared-58');

        $response = $this->deliver($body, $this->signedWith('the-other-apps-secret', $body));

        $this->assertSame(200, $response->getStatusCode(), 'only the first channel\'s secret was asked');
        Queue::assertPushed(ProcessInboundWebhook::class, function ($job) use ($second) {
            $property = new \ReflectionProperty($job, 'accountId');
            $property->setAccessible(true);

            return $property->getValue($job) === $second->id;
        });
    }

    public function test_a_signed_event_no_channel_can_verify_reaches_the_administrator_once_an_hour()
    {
        $this->createTestAccount(['waba_id' => 'waba-miss-58']);
        $body = $this->accountEvent('waba-miss-58');

        $this->assertSame(403, $this->deliver($body, $this->signedWith('a-secret-nobody-here-holds', $body))->getStatusCode());
        $this->assertSame(403, $this->deliver($body, $this->signedWith('a-secret-nobody-here-holds', $body))->getStatusCode());

        $this->assertCount(1, $this->signatureRecords(), 'the miss was not recorded, or recorded on every delivery');
    }

    /** Anybody can post without a signature; that is not Meta and stays in the log line. */
    public function test_an_unsigned_event_is_not_recorded()
    {
        $this->createTestAccount(['waba_id' => 'waba-unsigned-58']);

        $this->assertSame(403, $this->deliver($this->accountEvent('waba-unsigned-58'), [])->getStatusCode());

        $this->assertCount(0, $this->signatureRecords());
    }

    /** The same event from two apps on one WABA is processed once (code review of #58). */
    public function test_the_same_account_event_from_a_second_app_is_processed_once()
    {
        $first  = $this->createTestAccount(['waba_id' => 'waba-twice-58', 'phone_number' => '+34600000583']);
        $second = $this->createTestAccount(['waba_id' => 'waba-twice-58', 'phone_number' => '+34600000584']);
        $second->app_secret = encrypt('app-two');
        $second->save();
        $body = $this->accountEvent('waba-twice-58');

        $this->assertSame(200, $this->deliver($body, $this->signedHeaders($body))->getStatusCode());
        $this->assertSame(200, $this->deliver($body, $this->signedWith('app-two', $body))->getStatusCode());

        Queue::assertPushed(ProcessInboundWebhook::class, 1);
    }

    protected function timedAccountEvent(string $waba, int $time, string $event = 'ACCOUNT_VIOLATION'): string
    {
        return json_encode(['object' => 'whatsapp_business_account', 'entry' => [[
            'id' => $waba, 'time' => $time,
            'changes' => [['field' => 'account_update', 'value' => ['event' => $event]]],
        ]]]);
    }

    /** Meta resends an account event with only entry[].time changed (#58). */
    public function test_an_account_event_resent_with_a_new_time_is_processed_once()
    {
        $waba = 'waba-time-58-' . uniqid();
        $this->createTestAccount(['waba_id' => $waba, 'phone_number' => '+34600000591']);
        $first  = $this->timedAccountEvent($waba, 1700000000);
        $second = $this->timedAccountEvent($waba, 1700000007);

        $this->assertSame(200, $this->deliver($first, $this->signedHeaders($first))->getStatusCode());
        $this->assertSame(200, $this->deliver($second, $this->signedHeaders($second))->getStatusCode());

        Queue::assertPushed(ProcessInboundWebhook::class, 1);
    }

    /** The key must not be so broad that a different event is swallowed. */
    public function test_two_account_events_that_differ_in_their_changes_are_both_processed()
    {
        $waba = 'waba-diff-58-' . uniqid();
        $this->createTestAccount(['waba_id' => $waba, 'phone_number' => '+34600000592']);
        $first  = $this->timedAccountEvent($waba, 1700000000, 'ACCOUNT_VIOLATION');
        $second = $this->timedAccountEvent($waba, 1700000000, 'ACCOUNT_RESTRICTION');

        $this->assertSame(200, $this->deliver($first, $this->signedHeaders($first))->getStatusCode());
        $this->assertSame(200, $this->deliver($second, $this->signedHeaders($second))->getStatusCode());

        Queue::assertPushed(ProcessInboundWebhook::class, 2);
    }

    /** Copies from a second app are expected misses while the channel's own deliveries verify. */
    public function test_misses_while_the_channel_verifies_its_own_deliveries_are_not_recorded()
    {
        $account = $this->createTestAccount(['waba_id' => 'waba-copies-58']);
        $mine    = json_encode($this->inboundPayload($account, 'wamid.mine-58', '34611222333', 'hola'));
        $theirs  = json_encode($this->inboundPayload($account, 'wamid.theirs-58', '34611222333', 'hola'));

        $this->assertSame(200, $this->deliver($mine, $this->signedHeaders($mine))->getStatusCode());
        $this->assertSame(403, $this->deliver($theirs, $this->signedWith('another-apps-secret', $theirs))->getStatusCode());

        $this->assertCount(0, $this->signatureRecords());
    }

    /** A header anybody could type is not Meta's and leaves no record. */
    public function test_a_signature_not_in_metas_format_leaves_no_record()
    {
        $this->createTestAccount(['waba_id' => 'waba-shape-58']);

        $this->deliver($this->accountEvent('waba-shape-58'), ['HTTP_X-Hub-Signature-256' => 'x']);

        $this->assertCount(0, $this->signatureRecords());
    }

    /** One unreadable channel is said as such, not blamed on the signature. */
    public function test_an_unreadable_channel_on_the_waba_is_said_and_not_recorded_as_a_bad_secret()
    {
        $readable   = $this->createTestAccount(['waba_id' => 'waba-key-58', 'phone_number' => '+34600000585']);
        $unreadable = $this->createTestAccount(['waba_id' => 'waba-key-58', 'phone_number' => '+34600000586']);
        \DB::table('meta_whatsapp_accounts')->where('id', $unreadable->id)->update(['app_secret' => 'not-decryptable']);
        $body = $this->accountEvent('waba-key-58');

        \Log::spy();
        $this->assertSame(403, $this->deliver($body, $this->signedWith('the-unreadable-ones-secret', $body))->getStatusCode());

        \Log::shouldHaveReceived('error')->withArgs(function ($message) {
            return strpos($message, 'credentials cannot be decrypted') !== false;
        })->once();
        $this->assertCount(0, $this->signatureRecords());
    }

    /** A switched-off channel's own delivery is not a bad secret (DeepSeek on lot 4). */
    public function test_a_delivery_signed_by_a_switched_off_channel_on_the_waba_is_not_recorded_as_a_bad_secret()
    {
        $this->createTestAccount(['waba_id' => 'waba-off-58', 'phone_number' => '+34600000587']);
        $off = $this->createTestAccount(['waba_id' => 'waba-off-58', 'phone_number' => '+34600000588', 'is_active' => false]);
        $off->app_secret = encrypt('the-switched-off-ones');
        $off->save();
        $body = $this->accountEvent('waba-off-58');

        $this->assertSame(403, $this->deliver($body, $this->signedWith('the-switched-off-ones', $body))->getStatusCode());

        $this->assertCount(0, $this->signatureRecords());
    }
}
