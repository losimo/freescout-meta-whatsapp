<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Conversation;
use App\Thread;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Modules\MetaWhatsApp\Jobs\ProcessInboundWebhook;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppTemplate;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;

/**
 * #86, after the review of the pending rule:
 *
 * - the refusal text is true both for a template Meta accepted moments ago
 *   and for one still waiting for Meta for up to ten minutes;
 * - the page's pending check cannot stop for good on one request that never
 *   answers;
 * - a stored template row without `recovery_text` (one edited by hand) does
 *   not give a 500 when the banner sends it.
 */
class PendingCheckHardeningTest extends TestCase
{
    use DatabaseTransactions;

    protected function expiredConversation(WhatsAppAccount $account, string $wamid, array $templates): Conversation
    {
        $account->templates = $templates;
        $account->save();

        (new ProcessInboundWebhook($account->id, $this->inboundPayload($account, $wamid, '34611222333', 'hola')))->handle();
        $msg = WhatsAppMessage::where('wamid', $wamid)->first();
        WhatsAppMessage::where('id', $msg->id)->update(['created_at' => now()->subDay(), 'meta_sent_at' => now()->subDay()]);

        return Conversation::find($msg->conversation_id);
    }

    protected function postBanner(Conversation $conversation)
    {
        return $this->actingAs(factory(User::class)->create(['role' => User::ROLE_ADMIN]))
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-template'));
    }

    // ------------------------------------------------------------------
    // The refusal text
    // ------------------------------------------------------------------

    /** @dataProvider locales */
    public function test_the_refusal_text_does_not_claim_the_template_was_sent_moments_ago(string $locale, string $stale)
    {
        app()->setLocale($locale);
        $text = __('metawhatsapp::metawhatsapp.template_already_sent');
        app()->setLocale('en');

        $this->assertStringNotContainsString($stale, $text, $locale . ': a template may wait up to ten minutes for Meta');
    }

    public static function locales(): array
    {
        return [
            'en' => ['en', 'moments ago'],
            'ca' => ['ca', 'fa uns moments'],
            'es' => ['es', 'hace unos momentos'],
            'sk' => ['sk', 'pred chvíľou'],
        ];
    }

    public function test_the_english_refusal_says_the_template_is_still_pending()
    {
        $text = __('metawhatsapp::metawhatsapp.template_already_sent');

        $this->assertStringContainsString('still pending', $text);
        $this->assertStringContainsString('check the conversation', $text);
    }

    // ------------------------------------------------------------------
    // The pending check in send-once.js
    // ------------------------------------------------------------------

    protected function script(): string
    {
        return file_get_contents(__DIR__ . '/../Public/js/send-once.js');
    }

    /** The body of checkPending(), up to the next top-level function. */
    protected function checkPendingBody(): string
    {
        $script = $this->script();
        $start  = strpos($script, 'function checkPending()');
        $this->assertNotFalse($start);
        $end = strpos($script, "\n    }\n", $start);

        return substr($script, $start, $end - $start);
    }

    public function test_the_pending_check_request_has_an_eight_second_timeout()
    {
        $this->assertRegExpCompat('/\.timeout\s*=\s*(8000|CHECK_TIMEOUT)\s*;/', $this->checkPendingBody());
        $this->assertRegExpCompat('/var\s+CHECK_TIMEOUT\s*=\s*8000\s*;/', $this->script());
    }

    public function test_the_pending_check_resets_on_timeout_error_and_abort()
    {
        $body = $this->checkPendingBody();

        foreach (['ontimeout', 'onerror', 'onabort'] as $handler) {
            $this->assertRegExpCompat('/request\.' . $handler . '\s*=\s*[A-Za-z_]+\s*;|request\.' . $handler . '\s*=\s*function/', $body, $handler);
        }
        $this->assertRegExpCompat('/function\s+done\s*\(\)\s*\{\s*checking\s*=\s*false;/', $body);
    }

    public function test_send_once_stays_plain_es5()
    {
        $script = $this->script();

        $this->assertDoesNotMatchRegExpCompat('/\b(let|const)\s/', $script);
        $this->assertStringNotContainsString('=>', $script);
        $this->assertStringNotContainsString('`', $script);
    }

    // ------------------------------------------------------------------
    // A stored template row without recovery_text
    // ------------------------------------------------------------------

    public function test_a_template_row_without_recovery_text_is_sent_from_the_banner()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.hard-norecovery', [[
            'id' => 'recover_conversation', 'language' => 'es_ES', 'display_name' => 'Recover',
        ]]);
        Queue::fake();

        $response = $this->postBanner($conversation);

        $response->assertStatus(302);
        $response->assertSessionHas('flash_success_floating', __('metawhatsapp::metawhatsapp.template_sent'));
        Queue::assertPushed(SendWhatsAppTemplate::class, 1);
        $body = Thread::where('conversation_id', $conversation->id)->where('body', 'like', '[WhatsApp template]%')->value('body');
        $this->assertStringContainsString('recover_conversation', (string) $body);
    }

    protected function assertRegExpCompat(string $pattern, string $subject, string $message = ''): void
    {
        $this->assertSame(1, preg_match($pattern, $subject), $message ?: 'pattern ' . $pattern . ' not found');
    }

    protected function assertDoesNotMatchRegExpCompat(string $pattern, string $subject): void
    {
        $this->assertSame(0, preg_match($pattern, $subject), 'pattern ' . $pattern . ' found');
    }
}
