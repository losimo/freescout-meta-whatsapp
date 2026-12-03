<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Conversation;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Modules\MetaWhatsApp\Jobs\ProcessInboundWebhook;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppTemplate;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Services\WhatsAppApiClient;

/**
 * 3.5.0, a security check the maintainer asked for. Meta's example for each
 * field and a URL button's label reach the picker, which shows them, and the
 * picker keeps its list for 120 seconds. Neither may reach the signed token
 * of the form, also when the list comes from that cache, nor what is sent to
 * Meta. Through the real path: the picker opened twice over HTTP, the send
 * posted over HTTP, and the queued job run against a client that captures
 * the payload. Nothing reaches Meta.
 *
 * What each half proves. The token half reads the cached list and was
 * verified by putting the examples into the token on purpose: it fails.
 * The payload half cannot fail on its own: the job never reads the template
 * list or the cache, and builds the payload only from the signed shape and
 * the agent's values, which may not be empty. So an example can reach Meta
 * only through the token, and the token assertions catch it first. The
 * payload assertions stay as a second line, not as separate proof. Only a
 * positional template is covered.
 */
class TemplateExamplesNeverSentTest extends TestCase
{
    use DatabaseTransactions;

    const EXAMPLES = ['EXAMPLE-HEADER-7731', 'EXAMPLE-BODY-ANNA', 'EXAMPLE-BODY-ORDER', 'EXAMPLE-URL-4410'];

    const BUTTON_LABEL = 'BUTTONLABEL-9921';

    private function template(): array
    {
        return [
            'name' => 'order_ready', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'UTILITY',
            'parameter_format' => 'POSITIONAL',
            'components' => [
                ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Visit on {{1}}',
                    'example' => ['header_text' => ['EXAMPLE-HEADER-7731']]],
                ['type' => 'BODY', 'text' => 'Hi {{1}}, order {{2}} is ready.',
                    'example' => ['body_text' => [['EXAMPLE-BODY-ANNA', 'EXAMPLE-BODY-ORDER']]]],
                ['type' => 'BUTTONS', 'buttons' => [[
                    'type' => 'URL', 'text' => self::BUTTON_LABEL,
                    'url' => 'https://www.example.com/track/{{1}}',
                    'example' => ['https://www.example.com/track/EXAMPLE-URL-4410'],
                ]]],
            ],
        ];
    }

    /** Serves the template list, captures what would be posted to Meta. */
    private function bindMeta(): \stdClass
    {
        $seen = new \stdClass();
        $seen->lists   = 0;
        $seen->payload = null;
        $row = $this->template();

        $this->app->bind(WhatsAppApiClient::class, function ($app, $params) use ($seen, $row) {
            return new class ($params['account'], $seen, $row) extends WhatsAppApiClient {
                private $seen;
                private $row;

                public function __construct($account, $seen, $row)
                {
                    parent::__construct($account);
                    $this->seen = $seen;
                    $this->row  = $row;
                }

                protected function curlGet(string $url, array $headers): array
                {
                    $this->seen->lists++;

                    return [
                        'ok' => true, 'body' => json_encode(['data' => [$this->row], 'paging' => ['cursors' => ['before' => 'B']]]),
                        'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false,
                    ];
                }

                protected function postMessagePayload(array $payload, ?string $callbackData = null): array
                {
                    $this->seen->payload = $payload;

                    return ['ok' => true, 'wamid' => 'wamid.examples', 'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false];
                }
            };
        });

        return $seen;
    }

    private function expiredConversation($account): Conversation
    {
        (new ProcessInboundWebhook($account->id, $this->inboundPayload($account, 'wamid.examples-in', '34611222444', 'hola')))->handle();
        $message = WhatsAppMessage::where('wamid', 'wamid.examples-in')->first();
        WhatsAppMessage::where('id', $message->id)->update(['created_at' => now()->subDay(), 'meta_sent_at' => now()->subDay()]);

        return Conversation::find($message->conversation_id);
    }

    public function test_no_example_or_button_label_reaches_the_token_or_meta_when_the_list_is_cached()
    {
        Queue::fake();
        $meta         = $this->bindMeta();
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account);
        $agent        = $this->makeAdminUser();
        $pickerUrl    = $this->url('/meta-whatsapp/conversation/' . $conversation->id . '/templates');

        $this->actingAs($agent)->get($pickerUrl)->assertStatus(200);
        $html = $this->actingAs($agent)->get($pickerUrl)->assertStatus(200)->getContent();
        $this->assertSame(1, $meta->lists, 'the second picker did not come from the cache, so this tests nothing');

        // The screen keeps them, so the data really carries them.
        $this->assertStringContainsString('EXAMPLE-BODY-ANNA', $html, 'no example reached the picker, so this tests nothing');

        $this->assertSame(1, preg_match('/name="template_token" value="([^"]+)"/', $html, $m), 'no signed token on the picker');
        $token = html_entity_decode($m[1], ENT_QUOTES);
        $json  = base64_decode(strtr(explode('.', $token)[0], '-_', '+/'), true);
        $this->assertNotFalse($json);
        $this->assertStringContainsString('order_ready', $json, 'the token was not decoded');
        foreach (self::EXAMPLES as $example) {
            $this->assertStringNotContainsString($example, $json, "Meta's example $example is in the signed token");
        }
        $this->assertStringNotContainsString(self::BUTTON_LABEL, $json, 'the button label is in the signed token');

        $this->actingAs($agent)
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-dynamic-template'), [
                'template_token' => $token,
                'values'         => [
                    'header' => ['1' => 'Monday'],
                    'body'   => ['1' => 'Anna', '2' => 'A-17'],
                    'button' => ['0' => 'A-17'],
                ],
            ])->assertStatus(302);

        $jobs = Queue::pushed(SendWhatsAppTemplate::class);
        $this->assertCount(1, $jobs, 'the send was not queued');
        $job = unserialize(serialize($jobs->first()));
        $job->handle();

        $this->assertNotNull($meta->payload, 'nothing was posted, so this tests nothing');
        $sent = json_encode($meta->payload);
        $this->assertStringContainsString('Anna', $sent);
        foreach (self::EXAMPLES as $example) {
            $this->assertStringNotContainsString($example, $sent, "Meta's example $example was sent");
        }
        $this->assertStringNotContainsString(self::BUTTON_LABEL, $sent, 'the button label was sent');
    }
}
