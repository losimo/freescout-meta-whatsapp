<?php

namespace Modules\MetaWhatsApp\Tests;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Services\WhatsAppApiClient;
use Modules\MetaWhatsApp\Support\MetaErrorCodes;

/**
 * #118: a permission error says where to look, and saving a channel warns
 * when Meta will not open the channel's Messaging account with the token.
 */
class SetupDiagnosisTest extends TestCase
{
    use DatabaseTransactions;

    private $adminUser;

    const OK_SCOPES = ['whatsapp_business_messaging', 'whatsapp_business_management'];

    /**
     * Client that answers by URL: debug_token from $debug, phone_numbers from
     * $phones (a full result array). Counts the calls in $calls.
     */
    protected function clientAnswering(WhatsAppAccount $account, array $debug, array $phones, ?\stdClass $calls = null): WhatsAppApiClient
    {
        $calls = $calls ?: new \stdClass();
        $calls->phones = 0;

        return new class ($account, $debug, $phones, $calls) extends WhatsAppApiClient {
            private $debug;
            private $phones;
            private $calls;

            public function __construct($account, $debug, $phones, $calls)
            {
                parent::__construct($account);
                $this->debug  = $debug;
                $this->phones = $phones;
                $this->calls  = $calls;
            }

            protected function curlPostSimple(string $url, array $headers): array
            {
                return [
                    'ok' => false, 'body' => null, 'http_status' => 400,
                    'error_code' => '100', 'error_message' => 'refused', 'transient' => false,
                ];
            }

            protected function curlGet(string $url, array $headers): array
            {
                if (strpos($url, '/phone_numbers') !== false) {
                    $this->calls->phones++;
                    $this->calls->lastUrl = $url;
                    return $this->phones;
                }

                return [
                    'ok' => true, 'body' => json_encode(['data' => $this->debug]),
                    'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false,
                ];
            }
        };
    }

    protected static function granted(): array
    {
        return ['ok' => true, 'body' => '{"data":[]}', 'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false];
    }

    protected static function refused(string $code, bool $transient = false): array
    {
        return ['ok' => false, 'body' => null, 'http_status' => 400, 'error_code' => $code, 'error_message' => 'x', 'transient' => $transient];
    }

    protected static function validToken(array $scopes = self::OK_SCOPES): array
    {
        return ['is_valid' => true, 'expires_at' => 0, 'scopes' => $scopes];
    }

    protected function accessFor(array $phones, string $waba = '222'): array
    {
        $account = $this->createTestAccount();
        $account->waba_id = $waba;
        $account->save();

        return $this->clientAnswering($account, self::validToken(), $phones)->checkMessagingAccountAccess();
    }

    public function test_permission_codes_get_the_permission_area()
    {
        foreach (['3', '10', '200', '250', '299'] as $code) {
            $this->assertSame('permission', MetaErrorCodes::area($code), "code $code");
        }
    }

    public function test_other_codes_keep_their_area()
    {
        $this->assertNull(MetaErrorCodes::area('190'));
        $this->assertNull(MetaErrorCodes::area('300'));
        $this->assertNull(MetaErrorCodes::area('131047'));
        $this->assertSame('template', MetaErrorCodes::area('132000'));
        $this->assertSame('number', MetaErrorCodes::area('133010'));
    }

    public function test_a_permission_error_note_says_where_to_look()
    {
        $advice = MetaErrorCodes::noteAdvice('10', null);

        $this->assertStringContainsString(__('metawhatsapp::metawhatsapp.meta_error_area_permission'), $advice);
        $this->assertStringContainsString(__('metawhatsapp::metawhatsapp.meta_error_advice_' . MetaErrorCodes::ADVICE_ADMIN), $advice);
    }

    public function test_an_answered_question_reaches()
    {
        $result = $this->accessFor(self::granted());

        $this->assertTrue($result['checked']);
        $this->assertTrue($result['reaches']);
    }

    public function test_permission_and_unreachable_codes_do_not_reach()
    {
        foreach (['10', '200', '3', '100'] as $code) {
            $this->assertFalse($this->accessFor(self::refused($code))['reaches'], "code $code");
        }
    }

    public function test_unknown_answers_are_null()
    {
        $this->assertNull($this->accessFor(self::refused('10', true))['reaches'], 'transient');
        $this->assertNull($this->accessFor(self::refused('131000'))['reaches'], 'another code');
        $this->assertNull($this->accessFor(self::refused('190'))['reaches'], 'token error is not ours to say');
    }

    public function test_no_waba_id_asks_nothing()
    {
        $account = $this->createTestAccount();
        $account->waba_id = '';

        $calls = new \stdClass();
        $result = $this->clientAnswering($account, self::validToken(), self::granted(), $calls)->checkMessagingAccountAccess();

        $this->assertFalse($result['checked']);
        $this->assertNull($result['reaches']);
        $this->assertSame(0, $calls->phones, 'a call went out with no Messaging account ID');
    }

    public function test_the_waba_id_is_encoded_in_the_path()
    {
        $account = $this->createTestAccount();
        $account->waba_id = 'a/b?c';

        $calls = new \stdClass();
        $this->clientAnswering($account, self::validToken(), self::granted(), $calls)->checkMessagingAccountAccess();

        $this->assertStringContainsString('/a%2Fb%3Fc/phone_numbers?fields=id', $calls->lastUrl);
    }

    protected function stubMeta(array $debug, array $phones)
    {
        $this->app->bind(WhatsAppApiClient::class, function ($app, $params) use ($debug, $phones) {
            return $this->clientAnswering($params['account'], $debug, $phones);
        });
    }

    protected function update(WhatsAppAccount $account, array $override = [])
    {
        if (!$this->adminUser) {
            $this->adminUser = $this->makeAdminUser();
        }

        return $this->actingAs($this->adminUser)
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->put($this->url('/meta-whatsapp/settings/' . $account->id), array_merge([
                'name'                       => 'Diagnosis',
                'phone_number'               => '+34600123998',
                'phone_number_id'            => $account->phone_number_id,
                'waba_id'                    => '222',
                'app_id'                     => '',
                'verify_token'               => str_repeat('a', 64),
                'template_threshold_minutes' => 1435,
            ], $override));
    }

    public function test_updating_without_an_app_id_still_warns()
    {
        $this->stubMeta(self::validToken(), self::refused('10'));

        $response = $this->update($this->createTestAccount());

        $response->assertStatus(302);
        $flash = session('flash_warning_floating');
        $this->assertStringContainsString('222', (string) $flash);
        $this->assertStringContainsString(__('metawhatsapp::metawhatsapp.webhook_subscribe_button'), $flash);
    }

    public function test_updating_is_quiet_when_meta_answers()
    {
        $this->stubMeta(self::validToken(), self::granted());

        $response = $this->update($this->createTestAccount(), ['app_id' => '123456789']);

        $response->assertStatus(302);
        $response->assertSessionMissing('flash_warning_floating');
    }

    public function test_updating_is_quiet_when_the_answer_is_unknown()
    {
        $this->stubMeta(self::validToken(), self::refused('131000'));

        $response = $this->update($this->createTestAccount(), ['app_id' => '123456789']);

        $response->assertSessionMissing('flash_warning_floating');
    }

    public function test_missing_scopes_win_over_reach()
    {
        $this->stubMeta(self::validToken(['whatsapp_business_messaging']), self::refused('10'));

        $this->update($this->createTestAccount(), ['app_id' => '123456789']);

        $this->assertSame(
            __('metawhatsapp::metawhatsapp.token_missing_scopes_warning', ['scopes' => 'whatsapp_business_management']),
            session('flash_warning_floating')
        );
    }

    public function test_creating_a_channel_shows_the_reach_warning_over_the_subscribe_failure()
    {
        $this->stubMeta(self::validToken(), self::refused('10'));

        $response = $this->actingAs($this->makeAdminUser())
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post($this->url('/meta-whatsapp/settings'), [
                'name'            => 'Diagnosis create',
                'phone_number'    => '+34600111777',
                'phone_number_id' => 'diag-create-' . uniqid(),
                'waba_id'         => '222',
                'verify_token'    => bin2hex(random_bytes(32)),
                'access_token'    => str_repeat('a', 25),
                'app_secret'      => str_repeat('b', 20),
                'mailbox_mode'    => 'new',
                'mailbox_name'    => 'Diagnosis create mailbox',
            ]);

        $response->assertStatus(302);
        $flash = session('flash_warning_floating');
        $this->assertStringContainsString('222', (string) $flash, 'the reach warning did not win the flash');
        $this->assertStringContainsString(__('metawhatsapp::metawhatsapp.webhook_subscribe_button'), $flash);
    }

    public function test_the_waba_id_is_escaped_in_the_flash()
    {
        $this->stubMeta(self::validToken(), self::refused('10'));

        $this->update($this->createTestAccount(), ['waba_id' => '<b>x</b>']);

        $flash = (string) session('flash_warning_floating');
        $this->assertStringContainsString('&lt;b&gt;', $flash);
        $this->assertStringNotContainsString('<b>', $flash);
    }
}
