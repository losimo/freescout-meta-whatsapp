<?php

namespace Modules\MetaWhatsApp\Tests;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Services\WhatsAppApiClient;

/**
 * The token health check must not put the App Secret in the URL, where proxy
 * and web server logs and error messages that quote the URL would keep it.
 * The app token goes in Authorization: Bearer, like every other call.
 */
class CheckTokenHeaderTest extends TestCase
{
    use DatabaseTransactions;

    protected function spyClient(WhatsAppAccount $account, array &$captured)
    {
        $captured = ['calls' => 0, 'url' => null, 'headers' => null];

        return new class($account, $captured) extends WhatsAppApiClient {
            private $cap;

            public function __construct(WhatsAppAccount $account, array &$cap)
            {
                parent::__construct($account);
                $this->cap = &$cap;
            }

            protected function curlGet(string $url, array $headers): array
            {
                $this->cap['calls']++;
                $this->cap['url']     = $url;
                $this->cap['headers'] = $headers;

                return [
                    'ok' => true,
                    'body' => json_encode(['data' => [
                        'is_valid' => true,
                        'expires_at' => 1893456000,
                        'scopes' => ['whatsapp_business_messaging', 'whatsapp_business_management'],
                    ]]),
                    'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false,
                ];
            }
        };
    }

    public function test_check_token_keeps_the_app_secret_out_of_the_url()
    {
        $account = $this->createTestAccount(['app_id' => '1234567890']);
        $account->app_id = '1234567890';
        $cap = [];
        $this->spyClient($account, $cap)->checkToken();

        $this->assertStringContainsString('input_token=', $cap['url']);
        $this->assertStringNotContainsString('access_token', $cap['url']);
        $this->assertStringNotContainsString(self::TEST_APP_SECRET, $cap['url']);
        $this->assertStringNotContainsString(urlencode(self::TEST_APP_SECRET), $cap['url']);
    }

    public function test_check_token_sends_the_app_token_as_bearer_header()
    {
        $account = $this->createTestAccount();
        $account->app_id = '1234567890';
        $cap = [];
        $this->spyClient($account, $cap)->checkToken();

        $this->assertSame(
            ['Authorization: Bearer 1234567890|' . self::TEST_APP_SECRET],
            $cap['headers']
        );
    }

    public function test_check_token_parses_the_response_as_before()
    {
        $account = $this->createTestAccount();
        $account->app_id = '1234567890';
        $cap = [];
        $result = $this->spyClient($account, $cap)->checkToken();

        $this->assertTrue($result['checked']);
        $this->assertTrue($result['valid']);
        $this->assertSame(1893456000, $result['expires_at']);
        $this->assertSame(
            ['whatsapp_business_messaging', 'whatsapp_business_management'],
            $result['scopes']
        );
    }

    public function test_check_token_without_app_id_makes_no_call()
    {
        $account = $this->createTestAccount();
        $account->app_id = null;
        $cap = [];
        $result = $this->spyClient($account, $cap)->checkToken();

        $this->assertFalse($result['checked']);
        $this->assertSame(0, $cap['calls']);
    }
}
