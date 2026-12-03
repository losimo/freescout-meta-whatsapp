<?php

namespace Modules\MetaWhatsApp\Tests;

use Modules\MetaWhatsApp\Support\TemplateParameters;
use PHPUnit\Framework\TestCase;

/**
 * #83, 3.5.0. Meta reads a marker only when nothing sits between the braces
 * and the name: MarkoD tried `{{ patient_name }}` in WhatsApp Manager and it
 * was kept as plain text, with no variable and no example field. The picker's
 * pattern used to accept the spaces, so for such a template it offered a
 * field and sent a parameter Meta does not know, and the send was refused.
 *
 * The pattern is used in four places in TemplateParameters: the fixed length
 * of a text header, the fixed length of a URL button, hasStray() and
 * markers(). The tests below pin what each of them gives for templates
 * without spaces, so that tightening the pattern cannot move a field or a
 * length anywhere else.
 */
class TemplatePlaceholderStrictTest extends TestCase
{
    private function body(string $text): array
    {
        return ['type' => 'BODY', 'text' => $text];
    }

    private function header(string $text): array
    {
        return ['type' => 'HEADER', 'format' => 'TEXT', 'text' => $text];
    }

    private function urlButton(string $url): array
    {
        return ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Check status', 'url' => $url]]];
    }

    private function field(array $description, string $slot): array
    {
        foreach ($description['fields'] as $field) {
            if ($field['slot'] === $slot) {
                return $field;
            }
        }
        $this->fail('no ' . $slot . ' field');
    }

    // --- The change ------------------------------------------------------

    public function test_a_named_marker_with_spaces_is_text_to_meta_so_the_template_is_blocked()
    {
        $d = TemplateParameters::describe([$this->body('Hello {{ patient_name }}, see you soon.')], 'named');

        $this->assertSame(['reason' => 'variables'], $d['blocked']);
        $this->assertSame([], $d['fields'], 'a field was offered for a marker Meta treats as text');
    }

    public function test_a_positional_marker_with_spaces_is_blocked_too()
    {
        $d = TemplateParameters::describe([$this->body('Hello {{ 1 }}')], 'positional');

        $this->assertSame(['reason' => 'variables'], $d['blocked']);
        $this->assertSame([], $d['fields']);
    }

    public function test_a_spaced_marker_in_the_header_or_the_url_is_blocked()
    {
        $header = TemplateParameters::describe([$this->header('On {{ 1 }}'), $this->body('Hello')], 'positional');
        $this->assertSame(['reason' => 'variables'], $header['blocked'], 'header');

        $url = TemplateParameters::describe([$this->body('Hello'), $this->urlButton('https://www.example.com/status/{{ 1 }}')], 'positional');
        $this->assertSame(['reason' => 'variables'], $url['blocked'], 'URL button');
    }

    public function test_a_repeated_positional_is_blocked_like_a_repeated_name()
    {
        // WhatsApp Manager refuses `{{1}} ... {{1}}` (MarkoD, #83), as it
        // refuses a repeated name.
        $d = TemplateParameters::describe([$this->body('Hello {{1}}, please confirm {{1}} is correct.')], 'positional');

        $this->assertSame(['reason' => 'variables'], $d['blocked']);
    }

    // --- Every other use of the pattern gives what it gave before -------

    public function test_markers_still_yield_the_same_fields_for_a_clean_template()
    {
        $named = TemplateParameters::describe([$this->body('Hello {{patient_name}}, your request {{request_id}} is in.')], 'named');
        $this->assertNull($named['blocked']);
        $this->assertSame(['patient_name', 'request_id'], array_column($named['fields'], 'key'));

        $positional = TemplateParameters::describe([$this->body('Hello {{1}}, your request {{2}} is in.')], 'positional');
        $this->assertNull($positional['blocked']);
        $this->assertSame(['1', '2'], array_column($positional['fields'], 'key'));
    }

    public function test_has_stray_still_ignores_a_clean_marker_and_still_catches_a_broken_one()
    {
        $clean = TemplateParameters::describe([$this->body('Order {{1}} ready')], 'positional');
        $this->assertNull($clean['blocked'], 'a clean marker was taken for a stray one');

        $broken = TemplateParameters::describe([$this->body('Hello {{First-Name}}')], 'named');
        $this->assertSame(['reason' => 'variables'], $broken['blocked']);
    }

    public function test_the_header_room_is_still_the_cap_minus_the_fixed_text()
    {
        $d = TemplateParameters::describe([$this->header('Appointment on {{1}}'), $this->body('Hello')], 'positional');

        $this->assertNull($d['blocked']);
        $this->assertSame(
            TemplateParameters::MAX_LENGTH['header'] - mb_strlen('Appointment on ', 'UTF-8'),
            $this->field($d, 'header')['max_length']
        );
    }

    public function test_the_url_room_is_still_the_url_cap_minus_the_fixed_part()
    {
        $prefix = 'https://www.example.com/status/';
        $d = TemplateParameters::describe([$this->body('Hello'), $this->urlButton($prefix . '{{1}}')], 'positional');

        $this->assertNull($d['blocked']);
        $this->assertSame(
            min(TemplateParameters::MAX_LENGTH['button'], TemplateParameters::URL_MAX_LENGTH - strlen($prefix)),
            $this->field($d, 'button')['max_length']
        );
    }
}
