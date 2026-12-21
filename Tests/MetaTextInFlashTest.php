<?php

namespace Modules\MetaWhatsApp\Tests;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Services\WhatsAppApiClient;

/**
 * Text Meta wrote (an error message, the number's verified name) reaches a
 * floating flash escaped and cut, as the teardown reason does since #87:
 * FreeScout prints floating flashes as HTML ({!! safe_raw_html() !!}).
 * Every test goes through the route an administrator uses.
 */
class MetaTextInFlashTest extends TestCase
{
    use DatabaseTransactions;

    /** Leading blanks to trim, the HTML, then more than the 300 characters kept. */
    const META_TEXT = '  <b>x</b>';

    private function metaText(): string
    {
        return self::META_TEXT . str_repeat('y', 400);
    }

    /** What the flash must hold: trimmed, cut at 300 characters, escaped. */
    private function expected(): string
    {
        // '<b>x</b>' is 8 of the 300.
        return e('<b>x</b>') . str_repeat('y', 292);
    }

    private function assertEscapedAndCut(string $message): void
    {
        $this->assertStringNotContainsString('<b>', $message, "Meta's text reaches the page as HTML");
        $this->assertStringContainsString($this->expected(), $message);
        $this->assertStringNotContainsString(str_repeat('y', 293), $message, "Meta's text is not cut");
    }

    /** A client whose every GET and simple POST is answered by $answer. */
    private function metaAnswers(array $answer): void
    {
        $this->app->bind(WhatsAppApiClient::class, function ($app, $params) use ($answer) {
            return new class($params['account'], $answer) extends WhatsAppApiClient {
                private $answer;

                public function __construct($account, $answer)
                {
                    parent::__construct($account);
                    $this->answer = $answer;
                }

                protected function curlGet(string $url, array $headers): array
                {
                    if (strpos($url, '/phone_numbers') !== false) {
                        // #118: the Messaging account check is answered ok.
                        return [
                            'ok' => true, 'body' => '{"data":[]}',
                            'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false,
                        ];
                    }

                    return $this->answer;
                }

                protected function curlPostSimple(string $url, array $headers): array
                {
                    return $this->answer;
                }
            };
        });
    }

    private function refusal(): array
    {
        return ['ok' => false, 'body' => null, 'http_status' => 400,
            'error_code' => '100', 'error_message' => $this->metaText(), 'transient' => false];
    }

    private function verifiedAs(string $name): array
    {
        return ['ok' => true, 'body' => json_encode(['verified_name' => $name]),
            'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false];
    }

    private function admin()
    {
        return $this->actingAs($this->makeAdminUser())
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
    }

    public function test_a_failed_test_connection_escapes_metas_error()
    {
        $account = $this->createTestAccount();
        $this->metaAnswers($this->refusal());

        $response = $this->admin()->post($this->url('/meta-whatsapp/settings/' . $account->id . '/test-connection'));

        $response->assertSessionHas('flash_error_floating');
        $this->assertEscapedAndCut(session('flash_error_floating'));
    }

    public function test_a_successful_test_connection_escapes_the_verified_name()
    {
        $account = $this->createTestAccount();
        $this->metaAnswers($this->verifiedAs($this->metaText()));

        $response = $this->admin()->post($this->url('/meta-whatsapp/settings/' . $account->id . '/test-connection'));

        $response->assertSessionHas('flash_success_floating');
        $this->assertEscapedAndCut(session('flash_success_floating'));
    }

    public function test_a_reactivated_channel_escapes_the_verified_name()
    {
        $account = $this->createTestAccount(['is_active' => false]);
        $this->metaAnswers($this->verifiedAs($this->metaText()));

        $response = $this->admin()->post($this->url('/meta-whatsapp/settings/' . $account->id . '/test-connection'));

        $response->assertSessionHas('flash_success_floating');
        $this->assertEscapedAndCut(session('flash_success_floating'));
    }

    public function test_a_failed_webhook_subscription_escapes_metas_error()
    {
        $account = $this->createTestAccount();
        $this->metaAnswers($this->refusal());

        $response = $this->admin()->post($this->url('/meta-whatsapp/settings/' . $account->id . '/subscribe-webhook'));

        $response->assertSessionHas('flash_error_floating');
        $this->assertEscapedAndCut(session('flash_error_floating'));
    }

    public function test_a_failed_subscription_on_creating_a_channel_escapes_metas_error()
    {
        $this->metaAnswers($this->refusal());

        $response = $this->admin()->post($this->url('/meta-whatsapp/settings'), [
            'name'            => 'PHPUnit flash',
            'phone_number'    => '+34600111444',
            'phone_number_id' => 'flash-test-' . uniqid(),
            'waba_id'         => 'waba-flash-test',
            'verify_token'    => bin2hex(random_bytes(32)),
            'access_token'    => str_repeat('a', 25),
            'app_secret'      => str_repeat('b', 20),
            'mailbox_mode'    => 'new',
            'mailbox_name'    => 'PHPUnit flash mailbox',
        ]);

        $response->assertStatus(302);
        $response->assertSessionHas('flash_warning_floating');
        $this->assertEscapedAndCut(session('flash_warning_floating'));
    }

    /** Our own fallback when Meta gave no text is shown as it is. */
    public function test_no_text_from_meta_falls_back_to_unknown_error()
    {
        $account = $this->createTestAccount();
        $answer  = $this->refusal();
        $answer['error_message'] = '   ';
        $this->metaAnswers($answer);

        $response = $this->admin()->post($this->url('/meta-whatsapp/settings/' . $account->id . '/test-connection'));

        $response->assertSessionHas('flash_error_floating', __('metawhatsapp::metawhatsapp.test_connection_failed', [
            'error' => __('metawhatsapp::metawhatsapp.test_connection_unknown_error'),
        ]));
    }
}
