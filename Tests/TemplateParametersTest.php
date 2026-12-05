<?php

namespace Modules\MetaWhatsApp\Tests;

use Modules\MetaWhatsApp\Support\TemplateParameters;
use PHPUnit\Framework\TestCase;

/**
 * Reading what a Meta template needs filled in, and building the
 * `components` Meta receives. Pure unit test: no database, no network.
 *
 * The fixtures follow Meta's own archived pages (copy of 2026-11-22, in
 * docs/referencia/meta-whatsapp-docs-2026-11-22/):
 * - named body, with its examples: templates_overview.md:70-93 (named
 *   parameters must be unique, :65) and the matching send payload,
 *   :96-124;
 * - positional parameters start at 1 and run in order: :132, examples
 *   under body_text: :146-152;
 * - header text: one parameter, example.header_text[0]:
 *   templates_components.md:45-49, :57;
 * - URL button: one variable, example[0] is the bare value ("summer2023",
 *   :477): templates_components.md:455-457, :467; percent-encoding of the value: :482-510;
 * - Meta returns parameter_format in upper case ("POSITIONAL"):
 *   direct-send_view-generated-templates.md:33;
 * - header send shape: catalogs_mpm-template-messages.md:351-359.
 *
 * Meta's list of component and button types is not exhaustive and grows, so
 * everything unknown has to block instead of being guessed at.
 */
class TemplateParametersTest extends TestCase
{
    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    private function body($text, array $example = null)
    {
        $c = ['type' => 'BODY', 'text' => $text];
        if ($example !== null) {
            $c['example'] = $example;
        }

        return $c;
    }

    private function ids(array $description)
    {
        return array_map(function ($f) {
            return $f['id'];
        }, $description['fields']);
    }

    private function positionalHeaderAndButton()
    {
        return [
            ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Sale starts {{1}}',
             'example' => ['header_text' => ['December 1st']]],
            $this->body('Hi {{1}}, your code is {{2}}.', ['body_text' => [['Pablo', 'X-1']]]),
            ['type' => 'FOOTER', 'text' => 'Thanks'],
            ['type' => 'BUTTONS', 'buttons' => [
                ['type' => 'QUICK_REPLY', 'text' => 'Stop'],
                ['type' => 'URL', 'text' => 'Open', 'url' => 'https://example.com/{{1}}',
                 'example' => ['summer2023']],
            ]],
        ];
    }

    // ------------------------------------------------------------------
    // describe()
    // ------------------------------------------------------------------

    public function test_describe_positional_body_matches_todays_count()
    {
        $d = TemplateParameters::describe([$this->body('Hi {{1}}, about {{2}}.')], 'positional');

        $this->assertSame('positional', $d['format']);
        $this->assertSame(['body.1', 'body.2'], $this->ids($d));
        $this->assertSame('body', $d['fields'][0]['slot']);
        $this->assertSame('1', $d['fields'][0]['key']);
        $this->assertNull($d['fields'][0]['button_index']);
        $this->assertNull($d['fields'][0]['button_text']);
        $this->assertNull($d['fields'][0]['example']);
        $this->assertNull($d['blocked']);
    }

    public function test_describe_named_body_uses_parameter_names()
    {
        // templates_overview.md:70-93
        $d = TemplateParameters::describe([$this->body(
            'Thank you, {{first_name}}! Your order number is {{order_number}}.',
            ['body_text_named_params' => [
                ['param_name' => 'first_name', 'example' => 'Pablo'],
                ['param_name' => 'order_number', 'example' => '860198-230332'],
            ]]
        )], 'named');

        $this->assertSame('named', $d['format']);
        $this->assertSame(['body.first_name', 'body.order_number'], $this->ids($d));
        $this->assertSame('first_name', $d['fields'][0]['key']);
        $this->assertSame('Pablo', $d['fields'][0]['example']);
        $this->assertSame('860198-230332', $d['fields'][1]['example']);
        $this->assertNull($d['blocked']);
    }

    public function test_describe_detects_named_from_text_when_format_is_missing()
    {
        // No spaces inside the braces since 3.5.0: Meta keeps `{{ name }}` as
        // text (#83); changed with the maintainer's approval.
        $d = TemplateParameters::describe([$this->body('Hello {{first_name}}')], null);

        $this->assertSame('named', $d['format']);
        $this->assertSame(['body.first_name'], $this->ids($d));
    }

    public function test_describe_uppercase_positional_format()
    {
        // direct-send_view-generated-templates.md:33
        $d = TemplateParameters::describe([$this->body('Hi {{1}}')], 'POSITIONAL');

        $this->assertSame('positional', $d['format']);
        $this->assertSame(['body.1'], $this->ids($d));

        $named = TemplateParameters::describe([$this->body('Hi {{name}}')], 'NAMED');
        $this->assertSame('named', $named['format']);
    }

    public function test_describe_positional_header_and_url_button()
    {
        $d = TemplateParameters::describe($this->positionalHeaderAndButton(), 'POSITIONAL');

        $this->assertNull($d['blocked']);
        $this->assertSame(['header.1', 'body.1', 'body.2', 'button.1'], $this->ids($d));

        $header = $d['fields'][0];
        $this->assertSame('header', $header['slot']);
        $this->assertSame('1', $header['key']);
        $this->assertSame('December 1st', $header['example']);

        $this->assertSame('Pablo', $d['fields'][1]['example']);
        $this->assertSame('X-1', $d['fields'][2]['example']);

        $button = $d['fields'][3];
        $this->assertSame('button', $button['slot']);
        $this->assertSame(1, $button['button_index']);
        $this->assertSame('Open', $button['button_text']);
        $this->assertSame('summer2023', $button['example']);
    }

    /**
     * Was test_describe_named_header_is_blocked. Inverted in 3.6.0 with the
     * maintainer's approval: a named header now gets a field of its own.
     */
    public function test_describe_named_header_gets_a_field()
    {
        $d = TemplateParameters::describe([
            ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Hello {{first_name}}'],
            $this->body('Body {{first_name}}'),
        ], 'named');

        $this->assertNull($d['blocked']);
        $header = $d['fields'][0];
        $this->assertSame('header.first_name', $header['id']);
        $this->assertSame('header', $header['slot']);
        $this->assertSame('first_name', $header['key']);
    }

    public function test_manager_named_template_with_url_one_is_sendable()
    {
        // MarkoD, #85, 2026-12-03, read with GET message_templates
        $d = TemplateParameters::describe([
            ['type'=>'HEADER','format'=>'TEXT','text'=>'Appointment on {{appointment_date}}','example'=>['header_text_named_params'=>[['param_name'=>'appointment_date','example'=>'12 December 2026']]]],
            ['type'=>'BODY','text'=>'Hello {{patient_name}}, we have received your appointment request. You can check its status using the button below.','example'=>['body_text_named_params'=>[['param_name'=>'patient_name','example'=>'Eva']]]],
            ['type'=>'BUTTONS','buttons'=>[['type'=>'URL','text'=>'Check status','url'=>'https://www.example.com/status/{{1}}','example'=>['https://www.example.com/status/A1B2C3']]]],
        ], 'NAMED');

        $this->assertNull($d['blocked']);
        $this->assertSame(['header.appointment_date', 'body.patient_name', 'button.0'], $this->ids($d));
        $this->assertSame('12 December 2026', $d['fields'][0]['example']);
        $this->assertSame('A1B2C3', $d['fields'][2]['example']);
    }

    /**
     * Send A was accepted (HTTP 200). Send E, the header without
     * parameter_name, was refused with "(#100) Invalid parameter", details
     * "Parameter name is missing or empty", so this exact match is what keeps
     * E from shipping. Only the text of the template is known here, not the
     * GET row.
     */
    public function test_components_send_a_shape()
    {
        $d = TemplateParameters::describe([
            ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Appointment on {{appointment_date}}'],
            $this->body('Hello {{patient_name}}, your request {{request_id}} has been received.'),
            ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Check', 'url' => 'https://www.example.com/status/{{1}}']]],
        ], 'NAMED');

        $built = TemplateParameters::components($d, [
            'header.appointment_date' => 'TEST-A date',
            'body.patient_name'       => 'TEST-A name',
            'body.request_id'         => 'TEST-A',
            'button.0'                => 'TEST-A',
        ]);

        $this->assertSame([
            ['type'=>'header','parameters'=>[['type'=>'text','parameter_name'=>'appointment_date','text'=>'TEST-A date']]],
            ['type'=>'body','parameters'=>[['type'=>'text','parameter_name'=>'patient_name','text'=>'TEST-A name'],['type'=>'text','parameter_name'=>'request_id','text'=>'TEST-A']]],
            ['type'=>'button','sub_type'=>'url','index'=>'0','parameters'=>[['type'=>'text','text'=>'TEST-A']]],
        ], $built);
    }

    public function test_named_template_with_only_url_one_sends_button_without_name()
    {
        $d = TemplateParameters::describe([
            $this->body('No variables here'),
            ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Go', 'url' => 'https://e.com/{{1}}']]],
        ], 'NAMED');

        $this->assertNull($d['blocked']);

        $built = TemplateParameters::components($d, ['button.0' => 'abc']);
        $this->assertArrayNotHasKey('parameter_name', $built[0]['parameters'][0]);
    }

    public function test_describe_mixes_that_stay_blocked()
    {
        $url = function ($u) {
            return ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Go', 'url' => $u]]];
        };
        $header = function ($t) {
            return ['type' => 'HEADER', 'format' => 'TEXT', 'text' => $t];
        };

        foreach ([
            'body 1 + url name'      => [[$this->body('{{1}}'), $url('https://e.com/{{code}}')], null],
            'header 1 + body name'   => [[$header('On {{1}}'), $this->body('Hi {{name}}')], 'named'],
            'header name + body 1'   => [[$header('Hi {{name}}'), $this->body('Order {{1}}')], null],
            'two urls 1 and name'    => [[$this->body('Hi {{name}}'), ['type' => 'BUTTONS', 'buttons' => [
                ['type' => 'URL', 'text' => 'A', 'url' => 'https://e.com/{{1}}'],
                ['type' => 'URL', 'text' => 'B', 'url' => 'https://e.com/x/{{code}}'],
            ]]], 'named'],
            'header repeated 1'      => [[$header('{{1}} - {{1}}')], 'positional'],
        ] as $label => $case) {
            $d = TemplateParameters::describe($case[0], $case[1]);
            $this->assertSame(['reason' => 'variables'], $d['blocked'], $label);
        }
    }

    public function test_describe_repeated_named_parameter_is_blocked()
    {
        // templates_overview.md:65: named parameters must be unique
        $d = TemplateParameters::describe([$this->body('{{name}} and again {{name}}')], 'named');

        $this->assertSame(['reason' => 'variables'], $d['blocked']);
    }

    public function test_describe_positional_gap_is_blocked()
    {
        // templates_overview.md:132: they start at 1 and run in order
        $gap = TemplateParameters::describe([$this->body('{{1}} and {{3}}')], 'positional');
        $this->assertSame(['reason' => 'variables'], $gap['blocked']);

        $notFromOne = TemplateParameters::describe([$this->body('{{2}}')], 'positional');
        $this->assertSame(['reason' => 'variables'], $notFromOne['blocked']);
    }

    public function test_describe_mixed_named_and_positional_is_blocked()
    {
        $inOne = TemplateParameters::describe([$this->body('{{1}} and {{name}}')], null);
        $this->assertSame(['reason' => 'variables'], $inOne['blocked']);

        $acrossParts = TemplateParameters::describe([
            $this->body('{{1}}'),
            ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Go', 'url' => 'https://e.com/{{code}}']]],
        ], null);
        $this->assertSame(['reason' => 'variables'], $acrossParts['blocked']);
    }

    /**
     * WhatsApp Manager refuses a repeated positional, as it refuses a
     * repeated name (MarkoD, #83), so since 3.5.0 such a text is blocked.
     * Until 3.4.0 this test pinned that it counted once; changed with the
     * maintainer's approval.
     */
    public function test_describe_repeated_positional_is_blocked()
    {
        $d = TemplateParameters::describe([$this->body('{{1}} then {{2}} then {{1}}')], 'positional');

        $this->assertSame(['reason' => 'variables'], $d['blocked']);
    }

    public function test_describe_media_header_blocks_with_media_kind()
    {
        foreach (['IMAGE' => 'image', 'VIDEO' => 'video', 'DOCUMENT' => 'document', 'LOCATION' => 'location'] as $format => $kind) {
            $d = TemplateParameters::describe([
                ['type' => 'HEADER', 'format' => $format, 'example' => ['header_handle' => ['h']]],
                $this->body('Hi {{1}}'),
            ], 'positional');

            $this->assertSame(['reason' => 'media', 'media' => $kind], $d['blocked'], $format);
        }
    }

    public function test_describe_unknown_component_or_button_blocks()
    {
        $carousel = TemplateParameters::describe([
            $this->body('Hi'),
            ['type' => 'CAROUSEL', 'cards' => []],
        ], 'positional');
        $this->assertSame(['reason' => 'component', 'part' => 'carousel'], $carousel['blocked']);

        $copy = TemplateParameters::describe([
            $this->body('Code'),
            ['type' => 'BUTTONS', 'buttons' => [['type' => 'COPY_CODE', 'example' => 'X']]],
        ], 'positional');
        $this->assertSame(['reason' => 'component', 'part' => 'copy_code'], $copy['blocked']);
    }

    public function test_describe_blocked_has_no_fields()
    {
        $media = TemplateParameters::describe([
            ['type' => 'HEADER', 'format' => 'IMAGE'],
            $this->body('Hi {{1}}'),
        ], 'positional');
        $this->assertSame([], $media['fields']);

        // Changed in 3.6.0 with the maintainer's approval: a named header is no longer blocked; a positional header in a named template still is.
        $named = TemplateParameters::describe([
            ['type' => 'HEADER', 'format' => 'TEXT', 'text' => '{{1}}'],
            $this->body('Hi {{b}}'),
        ], 'named');
        $this->assertSame([], $named['fields']);

        $vars = TemplateParameters::describe([$this->body('{{1}} {{3}}')], 'positional');
        $this->assertSame([], $vars['fields']);
        $this->assertNotNull($vars['blocked']);
    }

    public function test_describe_without_parameters_has_no_fields()
    {
        $d = TemplateParameters::describe([
            ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Plain header'],
            $this->body('No variables here'),
            ['type' => 'FOOTER', 'text' => 'Bye'],
            ['type' => 'BUTTONS', 'buttons' => [
                ['type' => 'QUICK_REPLY', 'text' => 'Yes'],
                ['type' => 'PHONE_NUMBER', 'text' => 'Call', 'phone_number' => '+1555'],
                ['type' => 'VOICE_CALL', 'text' => 'Voice'],
                ['type' => 'URL', 'text' => 'Site', 'url' => 'https://example.com'],
            ]],
        ], 'POSITIONAL');

        $this->assertSame([], $d['fields']);
        $this->assertNull($d['blocked']);
        $this->assertSame('positional', $d['format']);
    }

    // ------------------------------------------------------------------
    // components(), shape(), validateValue()
    // ------------------------------------------------------------------

    public function test_components_positional_body_is_byte_identical_to_today()
    {
        $d = TemplateParameters::describe([$this->body('Hi {{1}}, about {{2}}.')], 'positional');

        $built = TemplateParameters::components($d, ['body.1' => 'Anna', 'body.2' => 'the invoice']);

        // What WhatsAppApiClient::sendTemplate() builds from ['Anna', 'the invoice'].
        $today = [[
            'type'       => 'body',
            'parameters' => [
                ['type' => 'text', 'text' => 'Anna'],
                ['type' => 'text', 'text' => 'the invoice'],
            ],
        ]];

        $this->assertSame($today, $built);
        $this->assertSame(json_encode($today), json_encode($built));
    }

    public function test_components_named_body_carries_parameter_name()
    {
        // templates_overview.md:109-124
        $d = TemplateParameters::describe([$this->body('Thank you, {{first_name}}! Order {{order_number}}.')], 'named');

        $built = TemplateParameters::components($d, [
            'body.first_name'   => 'Jessica',
            'body.order_number' => 'SKBUP2-4CPIG9',
        ]);

        $this->assertSame([[
            'type'       => 'body',
            'parameters' => [
                ['type' => 'text', 'parameter_name' => 'first_name', 'text' => 'Jessica'],
                ['type' => 'text', 'parameter_name' => 'order_number', 'text' => 'SKBUP2-4CPIG9'],
            ],
        ]], $built);
    }

    /**
     * Pinned before the 3.6.0 parameter rule: a named URL marker has always
     * been sent with its parameter_name, and must keep being so.
     */
    public function test_components_named_url_marker_keeps_parameter_name()
    {
        $d = TemplateParameters::describe([
            $this->body('Hi {{name}}'),
            ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Go', 'url' => 'https://e.com/{{code}}']]],
        ], 'named');

        $built = TemplateParameters::components($d, ['body.name' => 'Anna', 'button.0' => 'AB 12']);

        $this->assertSame([
            ['type' => 'body', 'parameters' => [['type' => 'text', 'parameter_name' => 'name', 'text' => 'Anna']]],
            ['type' => 'button', 'sub_type' => 'url', 'index' => '0',
             'parameters' => [['type' => 'text', 'parameter_name' => 'code', 'text' => 'AB%2012']]],
        ], $built);
    }

    public function test_components_percent_encodes_url_button_values()
    {
        // templates_components.md:482-510
        $d = TemplateParameters::describe([
            $this->body('Hi'),
            ['type' => 'BUTTONS', 'buttons' => [
                ['type' => 'QUICK_REPLY', 'text' => 'Stop'],
                ['type' => 'URL', 'text' => 'Open', 'url' => 'https://example.com/{{1}}'],
            ]],
        ], 'positional');

        $a = TemplateParameters::components($d, ['button.1' => 'Gonçalves']);
        $this->assertSame([[
            'type'       => 'button',
            'sub_type'   => 'url',
            'index'      => '1',
            'parameters' => [['type' => 'text', 'text' => 'Gon%C3%A7alves']],
        ]], $a);

        $b = TemplateParameters::components($d, ['button.1' => 'New York']);
        $this->assertSame('New%20York', $b[0]['parameters'][0]['text']);
        $this->assertSame('1', $b[0]['index']);
    }

    public function test_components_order_is_header_body_button()
    {
        $d = TemplateParameters::describe($this->positionalHeaderAndButton(), 'POSITIONAL');

        // Values in a different order than the fields: the output order is ours.
        $built = TemplateParameters::components($d, [
            'button.1' => 'summer',
            'body.2'   => 'B',
            'body.1'   => 'A',
            'header.1' => 'H',
        ]);

        $this->assertSame(['header', 'body', 'button'], array_map(function ($c) {
            return $c['type'];
        }, $built));
        $this->assertSame([['type' => 'text', 'text' => 'H']], $built[0]['parameters']);
        $this->assertArrayNotHasKey('parameter_name', $built[0]['parameters'][0]);
        $this->assertSame('A', $built[1]['parameters'][0]['text']);
        $this->assertSame('B', $built[1]['parameters'][1]['text']);

        $none = TemplateParameters::describe([$this->body('No variables')], 'positional');
        $this->assertSame([], TemplateParameters::components($none, []));
    }

    public function test_components_refuses_missing_extra_value_and_blocked()
    {
        $d = TemplateParameters::describe([$this->body('Hi {{1}} {{2}}')], 'positional');

        foreach ([
            'missing' => ['body.1' => 'A'],
            'extra'   => ['body.1' => 'A', 'body.2' => 'B', 'body.3' => 'C'],
            'renamed' => ['body.1' => 'A', 'body.x' => 'B'],
        ] as $label => $values) {
            try {
                TemplateParameters::components($d, $values);
                $this->fail('Expected InvalidArgumentException for ' . $label);
            } catch (\InvalidArgumentException $e) {
                $this->assertTrue(true);
            }
        }

        $blocked = TemplateParameters::describe([['type' => 'HEADER', 'format' => 'IMAGE'], $this->body('Hi')], 'positional');
        $this->expectException(\InvalidArgumentException::class);
        TemplateParameters::components($blocked, []);
    }

    public function test_components_and_shape_never_carry_examples()
    {
        $description = TemplateParameters::describe([
            ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Hi {{1}}',
             'example' => ['header_text' => ['EXAMPLE_SENTINEL_1']]],
            $this->body('{{1}} {{2}}', ['body_text' => [['EXAMPLE_SENTINEL_2', 'EXAMPLE_SENTINEL_3']]]),
            ['type' => 'BUTTONS', 'buttons' => [
                ['type' => 'URL', 'text' => 'EXAMPLE_BUTTON_TEXT', 'url' => 'https://e.com/{{1}}',
                 'example' => ['EXAMPLE_SENTINEL_4']],
            ]],
        ], 'positional');

        $this->assertStringContainsString('EXAMPLE_SENTINEL_1', json_encode($description), 'the fixture must carry examples');

        $built = TemplateParameters::components($description, [
            'header.1' => 'h', 'body.1' => 'a', 'body.2' => 'b', 'button.0' => 'u',
        ]);
        $this->assertStringNotContainsString('EXAMPLE_SENTINEL', json_encode($built));

        $shape = TemplateParameters::shape($description);
        $this->assertStringNotContainsString('EXAMPLE_SENTINEL', json_encode($shape));
        $this->assertStringNotContainsString('EXAMPLE_BUTTON_TEXT', json_encode($shape));
        foreach ($shape['fields'] as $field) {
            $this->assertArrayNotHasKey('example', $field);
            $this->assertArrayNotHasKey('button_text', $field);
        }
        $this->assertSame(['header.1', 'body.1', 'body.2', 'button.0'], array_map(function ($f) {
            return $f['id'];
        }, $shape['fields']));
        $this->assertSame('positional', $shape['format']);
        $this->assertNull($shape['blocked']);

        // A shape is enough to build components from.
        $this->assertSame($built, TemplateParameters::components($shape, [
            'header.1' => 'h', 'body.1' => 'a', 'body.2' => 'b', 'button.0' => 'u',
        ]));
    }

    public function test_validate_value_limits_and_control_characters()
    {
        $this->assertNull(TemplateParameters::validateValue('body', str_repeat('a', 500)));
        $this->assertSame('too_long', TemplateParameters::validateValue('body', str_repeat('a', 501)));
        $this->assertNull(TemplateParameters::validateValue('header', str_repeat('a', 60)));
        $this->assertSame('too_long', TemplateParameters::validateValue('header', str_repeat('a', 61)));
        $this->assertNull(TemplateParameters::validateValue('button', str_repeat('a', 500)));
        $this->assertSame('too_long', TemplateParameters::validateValue('button', str_repeat('a', 501)));

        $this->assertSame('control', TemplateParameters::validateValue('body', "a\nb"));
        $this->assertSame('control', TemplateParameters::validateValue('body', "a\tb"));
        $this->assertSame('control', TemplateParameters::validateValue('body', "a\x7Fb"));
        $this->assertSame('empty', TemplateParameters::validateValue('body', '   '));
        $this->assertSame('empty', TemplateParameters::validateValue('body', ''));

        // Multibyte counts characters, not bytes.
        $this->assertNull(TemplateParameters::validateValue('body', 'Gonçalves'));
        $this->assertNull(TemplateParameters::validateValue('header', str_repeat('ç', 60)));
        $this->assertSame('too_long', TemplateParameters::validateValue('header', str_repeat('ç', 61)));

        // The value is looked at after trim().
        $this->assertNull(TemplateParameters::validateValue('header', '  ' . str_repeat('a', 60) . '  '));
    }

    // ------------------------------------------------------------------
    // Gaps found by the independent review
    // ------------------------------------------------------------------

    public function test_describe_orders_ten_positional_variables_numerically()
    {
        $text = implode(' ', array_map(function ($n) {
            return '{{' . $n . '}}';
        }, [10, 2, 1, 9, 3, 8, 4, 7, 5, 6]));
        $d = TemplateParameters::describe([$this->body($text)], 'positional');

        $expected = [];
        $values   = [];
        for ($n = 1; $n <= 10; $n++) {
            $expected[]        = 'body.' . $n;
            $values['body.' . $n] = 'v' . $n;
        }
        $this->assertSame($expected, $this->ids($d));

        $built = TemplateParameters::components($d, $values);
        $this->assertSame(
            ['v1', 'v2', 'v3', 'v4', 'v5', 'v6', 'v7', 'v8', 'v9', 'v10'],
            array_map(function ($p) {
                return $p['text'];
            }, $built[0]['parameters'])
        );
    }

    public function test_describe_declared_named_with_positional_markers_is_blocked()
    {
        $d = TemplateParameters::describe([$this->body('Hi {{1}}')], 'NAMED');

        $this->assertSame(['reason' => 'variables'], $d['blocked']);
        $this->assertSame([], $d['fields']);
    }

    public function test_describe_header_and_button_with_more_than_one_variable_or_a_gap_are_blocked()
    {
        $twoInHeader = TemplateParameters::describe([
            ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'A {{1}} B {{2}}'],
            $this->body('Hi'),
        ], 'positional');
        $this->assertSame(['reason' => 'variables'], $twoInHeader['blocked']);

        $gapInButton = TemplateParameters::describe([
            $this->body('Hi'),
            ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Go', 'url' => 'https://x/{{2}}']]],
        ], 'positional');
        $this->assertSame(['reason' => 'variables'], $gapInButton['blocked']);

        $twoInButton = TemplateParameters::describe([
            $this->body('Hi'),
            ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Go', 'url' => 'https://x/{{1}}/{{2}}']]],
        ], 'positional');
        $this->assertSame(['reason' => 'variables'], $twoInButton['blocked']);
    }

    public function test_describe_marker_syntax_we_do_not_recognise_is_blocked()
    {
        foreach (['Hi {{First_Name}}', 'Hi {{ }}', 'Hi {{first-name}}', 'Hi {{1}} and {{'] as $text) {
            $inBody = TemplateParameters::describe([$this->body($text)], null);
            $this->assertSame(['reason' => 'variables'], $inBody['blocked'], 'body: ' . $text);

            $inHeader = TemplateParameters::describe([
                ['type' => 'HEADER', 'format' => 'TEXT', 'text' => $text],
                $this->body('Hi'),
            ], null);
            $this->assertSame(['reason' => 'variables'], $inHeader['blocked'], 'header: ' . $text);

            $inUrl = TemplateParameters::describe([
                $this->body('Hi'),
                ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Go', 'url' => 'https://x/' . $text]]],
            ], null);
            $this->assertSame(['reason' => 'variables'], $inUrl['blocked'], 'url: ' . $text);
        }
    }

    public function test_describe_header_max_length_leaves_room_for_the_fixed_text()
    {
        // templates_components.md:57: 60 characters is the whole header text.
        $d = TemplateParameters::describe([
            ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Order {{1}} is ready'],
            $this->body('Hi {{1}}'),
            ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Go', 'url' => 'https://x/{{1}}']]],
        ], 'positional');

        $this->assertSame(45, $d['fields'][0]['max_length']);
        $this->assertSame(500, $d['fields'][1]['max_length']);
        $this->assertSame(500, $d['fields'][2]['max_length']);
        $this->assertSame(45, TemplateParameters::shape($d)['fields'][0]['max_length']);

        $this->assertNull(TemplateParameters::validateValue('header', str_repeat('a', 45), 45));
        $this->assertSame('too_long', TemplateParameters::validateValue('header', str_repeat('a', 46), 45));

        // A header whose fixed text fills the 60 characters is blocked.
        $long = TemplateParameters::describe([
            ['type' => 'HEADER', 'format' => 'TEXT', 'text' => str_repeat('x', 70) . '{{1}}'],
            $this->body('Hi'),
        ], 'positional');
        // Changed for #101 (3.7.0), approved by Albert 2026-12-05
        $this->assertSame(['reason' => 'variables'], $long['blocked']);
    }

    public function test_validate_value_refuses_line_separators_and_long_runs_of_spaces()
    {
        $this->assertSame('control', TemplateParameters::validateValue('body', "a\u{2028}b"));
        $this->assertSame('control', TemplateParameters::validateValue('body', "a\u{2029}b"));

        $this->assertNull(TemplateParameters::validateValue('body', 'a    b'));
        $this->assertSame('control', TemplateParameters::validateValue('body', 'a     b'));
    }

    public function test_describe_blocks_non_string_fields_instead_of_raising()
    {
        $shapes = [
            [['type' => 'BODY', 'text' => ['a']]],
            [['type' => ['BODY'], 'text' => 'x']],
            [['type' => 'HEADER', 'format' => ['TEXT'], 'text' => 'x']],
            [['type' => 'HEADER', 'format' => 'TEXT', 'text' => ['x']]],
            [['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'url' => ['https://x/{{1}}']]]]],
            [['type' => 'BUTTONS', 'buttons' => [['type' => ['URL'], 'url' => 'https://x/{{1}}']]]],
            [['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => ['a']]]]],
        ];
        foreach ($shapes as $i => $components) {
            $result = TemplateParameters::describe($components, null);

            $this->assertSame([], $result['fields'], 'shape ' . $i);
            $this->assertSame('variables', $result['blocked']['reason'], 'shape ' . $i);
        }
    }

    // ------------------------------------------------------------------
    // Gaps found by the whole-branch code review
    // ------------------------------------------------------------------

    public function test_describe_survives_a_non_string_param_name_in_the_examples()
    {
        $d = TemplateParameters::describe([$this->body('Hi {{first_name}}', [
            'body_text_named_params' => [
                ['param_name' => ['x'], 'example' => 'Pablo'],
                ['param_name' => 'first_name', 'example' => 'Anna'],
            ],
        ])], 'named');

        $this->assertNull($d['blocked']);
        $this->assertSame(['body.first_name'], $this->ids($d));
        $this->assertSame('Anna', $d['fields'][0]['example']);
    }

    private function urlButton($example)
    {
        return [
            $this->body('Hi'),
            ['type' => 'BUTTONS', 'buttons' => [
                ['type' => 'URL', 'text' => 'Track', 'url' => 'https://shop.test/track/{{1}}', 'example' => $example],
            ]],
        ];
    }

    public function test_describe_button_hint_drops_the_fixed_part_of_a_whole_url_example()
    {
        // templates_components.md:465: the example may be the whole URL.
        $d = TemplateParameters::describe($this->urlButton(['https://shop.test/track/summer2023']), 'positional');
        $this->assertSame('summer2023', $d['fields'][0]['example']);
    }

    public function test_describe_button_hint_is_dropped_when_it_is_a_url_for_another_address()
    {
        foreach (['https://other.test/x', 'http://other.test/x'] as $example) {
            $d = TemplateParameters::describe($this->urlButton([$example]), 'positional');
            $this->assertNull($d['fields'][0]['example'], $example);
        }
    }

    public function test_describe_button_hint_keeps_a_bare_example()
    {
        $d = TemplateParameters::describe($this->urlButton(['summer2023']), 'positional');
        $this->assertSame('summer2023', $d['fields'][0]['example']);
    }

    public function test_button_room_counts_the_encoded_value_against_the_whole_url()
    {
        // templates_components.md:467: 2000 characters for the whole URL.
        $d = TemplateParameters::describe([
            $this->body('Hi'),
            ['type' => 'BUTTONS', 'buttons' => [
                ['type' => 'URL', 'text' => 'Go', 'url' => 'https://x.test/' . str_repeat('p', 1960) . '{{1}}'],
            ]],
        ], 'positional');
        $room = $d['fields'][0]['max_length'];
        $this->assertSame(2000 - strlen('https://x.test/' . str_repeat('p', 1960)), $room);
        $this->assertNull(TemplateParameters::validateValue('button', str_repeat('a', $room), $room));
        $this->assertSame('too_long', TemplateParameters::validateValue('button', str_repeat('a', $room + 1), $room));

        // 100 emoji are 100 characters but 1200 bytes once percent-encoded.
        $emoji = str_repeat("\u{1F600}", 100);
        $this->assertSame('too_long', TemplateParameters::validateValue('button', $emoji));
        $this->assertSame('too_long', TemplateParameters::validateValue('button', str_repeat("\u{1F600}", 2), 5));
        $this->assertNull(TemplateParameters::validateValue('button', "\u{1F600}", 12));

        // The body still counts characters.
        $this->assertNull(TemplateParameters::validateValue('body', $emoji));

        // A fixed URL that fills the 2000 characters is blocked, and a short one keeps 500.
        $tight = TemplateParameters::describe([
            $this->body('Hi'),
            ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Go', 'url' => str_repeat('p', 2100) . '{{1}}']]],
        ], 'positional');
        // Changed for #101 (3.7.0), approved by Albert 2026-12-05
        $this->assertSame(['reason' => 'variables'], $tight['blocked']);
        $short = TemplateParameters::describe($this->urlButton(null), 'positional');
        $this->assertSame(500, $short['fields'][0]['max_length']);
    }

    public function test_describe_more_than_one_header_body_or_buttons_component_is_blocked()
    {
        $buttons = ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Go', 'url' => 'https://x/{{1}}']]];
        $header  = ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Hi {{1}}'];

        foreach ([
            'body'    => [$this->body('A {{1}}'), $this->body('B {{1}}')],
            'header'  => [$header, $header, $this->body('Hi')],
            'buttons' => [$this->body('Hi'), $buttons, $buttons],
        ] as $label => $components) {
            $d = TemplateParameters::describe($components, 'positional');
            $this->assertSame(['reason' => 'variables'], $d['blocked'], $label);
            $this->assertSame([], $d['fields'], $label);
        }
    }

    // ------------------------------------------------------------------
    // #101: leading-zero markers and fixed text that fills the limit
    // ------------------------------------------------------------------

    public function leadingZeroTemplates()
    {
        $header = function ($t) {
            return ['type' => 'HEADER', 'format' => 'TEXT', 'text' => $t];
        };
        $url = function ($u) {
            return ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Go', 'url' => $u]]];
        };

        return [
            'body 01'                => [[$this->body('A {{01}}')], 'positional'],
            'body 01 then 2'         => [[$this->body('A {{01}} B {{2}}')], 'positional'],
            'body 1 to 6 then 007'   => [[$this->body('{{1}} {{2}} {{3}} {{4}} {{5}} {{6}} {{007}}')], 'positional'],
            'header 01'              => [[$header('Hi {{01}}'), $this->body('Hi {{1}}')], 'positional'],
            'url 01'                 => [[$this->body('Hi {{1}}'), $url('https://x.test/{{01}}')], 'positional'],
            'named body and url 01'  => [[$this->body('Hi {{name}}'), $url('https://x.test/{{01}}')], 'NAMED'],
            'body 1 and 01'          => [[$this->body('{{1}} and {{01}}')], 'positional'],
        ];
    }

    /**
     * @dataProvider leadingZeroTemplates
     */
    public function test_describe_blocks_leading_zero_markers(array $components, $format)
    {
        $d = TemplateParameters::describe($components, $format);

        $this->assertTrue((bool) $d['blocked']);
        $this->assertSame('variables', $d['blocked']['reason']);
        $this->assertSame([], $d['fields']);

        try {
            TemplateParameters::components($d, []);
            $this->fail('A blocked template must not build components.');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('A blocked template cannot be sent.', $e->getMessage());
        }
    }

    public function test_describe_keeps_non_digit_keys_as_names()
    {
        $d = TemplateParameters::describe([$this->body('Hi {{1a}} and {{_1}}')], 'NAMED');

        $this->assertNull($d['blocked']);
        $this->assertSame('named', $d['format']);
        $this->assertSame(['body.1a', 'body._1'], $this->ids($d));
    }

    public function test_describe_blocks_a_header_whose_fixed_text_fills_the_limit()
    {
        $full = TemplateParameters::describe([
            ['type' => 'HEADER', 'format' => 'TEXT', 'text' => str_repeat('x', 60) . '{{1}}'],
            $this->body('Hi'),
        ], 'positional');
        $this->assertSame(['reason' => 'variables'], $full['blocked']);
        $this->assertSame([], $full['fields']);

        $room = TemplateParameters::describe([
            ['type' => 'HEADER', 'format' => 'TEXT', 'text' => str_repeat('x', 59) . '{{1}}'],
            $this->body('Hi'),
        ], 'positional');
        $this->assertNull($room['blocked']);
        $this->assertSame(['header.1'], $this->ids($room));
        $this->assertSame(1, $room['fields'][0]['max_length']);
    }

    public function test_describe_blocks_a_url_whose_fixed_part_fills_the_limit()
    {
        $full = TemplateParameters::describe([
            $this->body('Hi'),
            ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Go', 'url' => str_repeat('p', 2000) . '{{1}}']]],
        ], 'positional');
        $this->assertSame(['reason' => 'variables'], $full['blocked']);
        $this->assertSame([], $full['fields']);

        $room = TemplateParameters::describe([
            $this->body('Hi'),
            ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Go', 'url' => str_repeat('p', 1999) . '{{1}}']]],
        ], 'positional');
        $this->assertNull($room['blocked']);
        $this->assertSame(['button.0'], $this->ids($room));
        $this->assertSame(1, $room['fields'][0]['max_length']);
    }
}
