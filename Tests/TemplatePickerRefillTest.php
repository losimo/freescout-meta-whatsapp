<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Conversation;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Modules\MetaWhatsApp\Jobs\ProcessInboundWebhook;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Services\WhatsAppApiClient;
use Modules\MetaWhatsApp\Support\TemplateParameters;
use Modules\MetaWhatsApp\Support\TemplateShapeToken;

/**
 * A refused picker send comes back with what the agent typed (#92), but only
 * into the form of the very template it was typed for, and only when the
 * signed shape of that template is still the shape on the page.
 */
class TemplatePickerRefillTest extends TestCase
{
    use DatabaseTransactions;

    protected function expiredConversation(WhatsAppAccount $account, string $wamid, string $from = '34611222333'): Conversation
    {
        (new ProcessInboundWebhook($account->id, $this->inboundPayload($account, $wamid, $from, 'hola')))->handle();
        $msg = WhatsAppMessage::where('wamid', $wamid)->first();
        WhatsAppMessage::where('id', $msg->id)->update(['created_at' => now()->subDay(), 'meta_sent_at' => now()->subDay()]);

        return Conversation::find($msg->conversation_id);
    }

    protected function admin(): User
    {
        return factory(User::class)->create(['role' => User::ROLE_ADMIN]);
    }

    protected function row(string $name, array $components, array $extra = []): array
    {
        return array_merge(['name' => $name, 'language' => 'en', 'status' => 'APPROVED', 'category' => 'UTILITY',
            'components' => $components], $extra);
    }

    protected function listing(array $rows): void
    {
        $this->app->bind(WhatsAppApiClient::class, function ($app, $params) use ($rows) {
            if (!isset($params['account'])) {
                return new \stdClass();
            }

            return new class($params['account'], $rows) extends WhatsAppApiClient {
                private $rows;
                public function __construct($account, $rows)
                {
                    parent::__construct($account);
                    $this->rows = $rows;
                }
                protected function curlGet(string $url, array $headers): array
                {
                    return [
                        'ok' => true, 'body' => json_encode(['data' => $this->rows, 'paging' => ['cursors' => ['before' => 'B']]]),
                        'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false,
                    ];
                }
            };
        });
    }

    protected function openPicker(Conversation $conversation): string
    {
        $response = $this->actingAs($this->admin())
            ->get($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/templates?refresh=1'));
        $response->assertStatus(200);

        return $response->getContent();
    }

    protected function token(WhatsAppAccount $account, Conversation $conversation, string $name, array $components, ?string $format = null): string
    {
        return TemplateShapeToken::issue(
            $account->id,
            $conversation->id,
            $name,
            'en',
            TemplateParameters::shape(TemplateParameters::describe($components, $format))
        );
    }

    protected function postPicker(Conversation $conversation, array $form)
    {
        $this->flushSession();

        return $this->actingAs($this->admin())
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-dynamic-template'), $form);
    }

    protected function twoFields(): array
    {
        return [['type' => 'BODY', 'text' => 'Hi {{1}} and {{2}}']];
    }

    /** Refuses the post (the second value is over the 500 limit) and keeps the first one. */
    protected function refuse(WhatsAppAccount $account, Conversation $conversation, string $name, array $components, $format = null, array $values = null)
    {
        $values = $values ?: ['body' => ['1' => 'MARKER-ONE', '2' => str_repeat('x', 501)]];
        $response = $this->postPicker($conversation, [
            'template_token' => $this->token($account, $conversation, $name, $components, $format),
            'values'         => $values,
        ]);
        $response->assertStatus(302);
        $this->assertTrue(session()->hasOldInput(), 'the refusal did not flash the input');
        $this->assertNotNull(app('session.store')->get('errors'));
    }

    public function test_refused_send_comes_back_with_its_values_in_its_own_form()
    {
        Queue::fake();
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.r1');
        $this->listing([
            $this->row('first_one', $this->twoFields()),
            $this->row('second_one', $this->twoFields()),
        ]);

        $this->refuse($account, $conversation, 'first_one', $this->twoFields());
        $html = $this->openPicker($conversation);

        $this->assertSame(1, substr_count($html, 'value="MARKER-ONE"'));
        $this->assertSame(1, substr_count($html, 'value="' . str_repeat('x', 501) . '"'));
        $first  = strpos($html, 'value="MARKER-ONE"');
        $second = strpos($html, 'name="template_token"', strpos($html, 'second_one'));
        $this->assertNotFalse($second);
        $this->assertLessThan($second, $first, 'the value must sit in the first form');
    }

    public function test_token_from_another_conversation_refills_nothing()
    {
        Queue::fake();
        $account = $this->createTestAccount();
        $a       = $this->expiredConversation($account, 'wamid.r2a', '34611222333');
        $b       = $this->expiredConversation($account, 'wamid.r2b', '34611222444');
        $this->listing([$this->row('first_one', $this->twoFields())]);

        $this->refuse($account, $a, 'first_one', $this->twoFields());
        $html = $this->openPicker($b);

        $this->assertStringNotContainsString('MARKER-ONE', $html);
    }

    public function test_changed_template_refills_nothing()
    {
        Queue::fake();
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.r3');
        $this->listing([$this->row('first_one', [['type' => 'BODY', 'text' => 'Hi {{1}}']])]);

        $this->refuse($account, $conversation, 'first_one', [['type' => 'BODY', 'text' => 'Hi {{1}}']],
            null, ['body' => ['1' => 'MARKER-ONE' . str_repeat('x', 501)]]);

        $this->listing([$this->row('first_one', $this->twoFields())]);
        $html = $this->openPicker($conversation);

        $this->assertStringNotContainsString('MARKER-ONE', $html);
    }

    public function test_shape_with_another_max_length_refills_nothing()
    {
        Queue::fake();
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.r4');
        $before = [
            ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Order {{1}}'],
            ['type' => 'BODY', 'text' => 'Hi {{1}}'],
        ];
        $after = [
            ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Order number now {{1}}'],
            ['type' => 'BODY', 'text' => 'Hi {{1}}'],
        ];
        $this->listing([$this->row('first_one', $before)]);

        $this->refuse($account, $conversation, 'first_one', $before, null,
            ['header' => ['1' => 'MARKER-HEAD'], 'body' => ['1' => str_repeat('x', 501)]]);

        $this->listing([$this->row('first_one', $after)]);
        $html = $this->openPicker($conversation);

        $this->assertStringNotContainsString('MARKER-HEAD', $html);
    }

    public function test_reordered_fields_refill_nothing()
    {
        Queue::fake();
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.r5');
        $before = [['type' => 'BODY', 'text' => 'Hi {{a}} and {{b}}']];
        $after  = [['type' => 'BODY', 'text' => 'Hi {{b}} and {{a}}']];
        $this->listing([$this->row('first_one', $before, ['parameter_format' => 'NAMED'])]);

        $this->refuse($account, $conversation, 'first_one', $before, 'NAMED',
            ['body' => ['a' => 'MARKER-A', 'b' => str_repeat('x', 501)]]);

        $this->listing([$this->row('first_one', $after, ['parameter_format' => 'NAMED'])]);
        $html = $this->openPicker($conversation);

        $this->assertStringNotContainsString('MARKER-A', $html);
    }

    public function test_non_string_value_does_not_break_the_picker()
    {
        Queue::fake();
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.r6');
        $this->listing([$this->row('first_one', [['type' => 'BODY', 'text' => 'Hi {{1}}']])]);

        $response = $this->postPicker($conversation, [
            'template_token' => $this->token($account, $conversation, 'first_one', [['type' => 'BODY', 'text' => 'Hi {{1}}']]),
            'values'         => ['body' => ['1' => ['x']]],
        ]);
        $response->assertStatus(302);
        $this->assertTrue(session()->hasOldInput(), 'the refusal did not flash the input');

        $html = $this->openPicker($conversation);

        $this->assertStringNotContainsString('value="Array"', $html);
        $this->assertStringContainsString('name="values[body][1]"', $html);
    }

    public function test_refilled_value_is_escaped()
    {
        Queue::fake();
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.r7');
        $this->listing([$this->row('first_one', $this->twoFields())]);

        $this->refuse($account, $conversation, 'first_one', $this->twoFields(), null,
            ['body' => ['1' => '<script>x</script>', '2' => str_repeat('x', 501)]]);
        $html = $this->openPicker($conversation);

        $this->assertStringContainsString('value="&lt;script&gt;x&lt;/script&gt;"', $html);
        $this->assertStringNotContainsString('<script>x', $html);
    }

    public function test_banner_refusal_does_not_flash_input()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->expiredConversation($account, 'wamid.r8');
        Queue::fake();
        $this->flushSession();

        $response = $this->actingAs($this->admin())
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->post($this->url('/meta-whatsapp/conversation/' . $conversation->id . '/send-template'), ['values' => ['body' => ['1' => 'MARKER-ONE']]]);

        $response->assertStatus(302);
        $this->assertNotNull(app('session.store')->get('errors'), 'the banner send was not refused');
        Queue::assertNotPushed(\Modules\MetaWhatsApp\Jobs\SendWhatsAppTemplate::class);
        $this->assertFalse(session()->hasOldInput());
    }

    // sameShape()

    protected function field(string $id, string $slot, string $key, $index = null, int $max = 500): array
    {
        return ['id' => $id, 'slot' => $slot, 'key' => $key, 'button_index' => $index, 'max_length' => $max];
    }

    protected function shapeOf(array $fields, string $format = 'positional'): array
    {
        return ['format' => $format, 'fields' => $fields, 'blocked' => null];
    }

    public function test_same_shape_accepts_an_identical_shape()
    {
        $fields = [$this->field('body.1', 'body', '1'), $this->field('button.0', 'button', '1', 0, 100)];

        $this->assertTrue(TemplateShapeToken::sameShape($this->shapeOf($fields), $this->shapeOf($fields)));
    }

    public function test_same_shape_rejects_every_difference()
    {
        $base = $this->shapeOf([$this->field('body.1', 'body', '1'), $this->field('body.2', 'body', '2')]);

        $this->assertFalse(TemplateShapeToken::sameShape($base, $this->shapeOf($base['fields'], 'named')));
        $this->assertFalse(TemplateShapeToken::sameShape($base, $this->shapeOf([$base['fields'][0]])));
        $this->assertFalse(TemplateShapeToken::sameShape($base, $this->shapeOf(array_reverse($base['fields']))));
        $this->assertFalse(TemplateShapeToken::sameShape($base, $this->shapeOf([$base['fields'][0], $this->field('body.2', 'body', '2', null, 499)])));
        $this->assertFalse(TemplateShapeToken::sameShape($base, $this->shapeOf([$base['fields'][0], $this->field('body.2', 'body', '2', 0)])));
        // "==" would call these equal: the shape is compared strictly.
        $this->assertFalse(TemplateShapeToken::sameShape($base, $this->shapeOf([$base['fields'][0], array_merge($this->field('body.2', 'body', '2'), ['max_length' => '500'])])));
    }
}
