<?php

namespace Modules\MetaWhatsApp\Support;

/**
 * Reads what a Meta message template needs filled in before it can be sent,
 * and says so when it cannot be sent from here.
 *
 * The contract is Meta's own documentation, archived on 2026-11-22 in
 * docs/referencia/meta-whatsapp-docs-2026-11-22/ (templates_overview.md,
 * templates_components.md). That list of component and button types is not
 * exhaustive and Meta keeps adding to it, so the rule is: whatever this class
 * does not recognise is blocked, never guessed at. A blocked template has no
 * fields and the caller shows why instead of offering a send button.
 *
 * Pure: no database, no network.
 */
final class TemplateParameters
{
    /** Any {{marker}}, positional ({{1}}) or named ({{first_name}}). */
    // No spaces inside the braces: Meta keeps `{{ name }}` as plain text,
    // with no variable and no example field (MarkoD, #83, tried in WhatsApp
    // Manager). The spaced form then falls into hasStray() and the template
    // is blocked with its reason, instead of getting a field Meta would
    // refuse.
    const PLACEHOLDER = '/\{\{([a-z0-9_]+)\}\}/';

    /**
     * Longest value we accept per slot, in characters. For a button it is the
     * length after percent-encoding, which is what Meta counts in the URL.
     */
    const MAX_LENGTH = ['body' => 500, 'header' => 60, 'button' => 500];

    /** Meta's cap for a whole button URL, fixed part and value together. */
    const URL_MAX_LENGTH = 2000;

    /** Header formats that need a media file or a location. */
    private static $mediaFormats = ['IMAGE', 'VIDEO', 'DOCUMENT', 'LOCATION'];

    /** Button types that carry nothing to fill in. */
    private static $plainButtons = ['QUICK_REPLY', 'PHONE_NUMBER', 'VOICE_CALL'];

    /**
     * @param array       $components      the `components` of a Meta template
     * @param string|null $parameterFormat Meta's `parameter_format`, in any case
     *
     * @return array {format, fields[], blocked}; fields is [] when blocked
     */
    public static function describe(array $components, ?string $parameterFormat): array
    {
        $header  = [];
        $body    = [];
        $buttons = [];
        $markers = [];
        $blocked = null;
        $urlMarkers = [];

        // A response whose fields are not the strings the schema promises
        // cannot be read; guessing would send the wrong thing. Fail closed.
        if (self::malformed($components)) {
            return ['format' => 'positional', 'fields' => [], 'blocked' => ['reason' => 'variables']];
        }

        $seen = [];

        foreach ($components as $component) {
            if (!is_array($component)) {
                $blocked = $blocked ?: ['reason' => 'component', 'part' => 'unknown'];
                continue;
            }

            $type = strtoupper(isset($component['type']) ? (string) $component['type'] : '');

            // Two headers, bodies or button lists: the preview and the fields
            // would disagree and button ids would repeat. Meta allows one each.
            if (in_array($type, ['HEADER', 'BODY', 'BUTTONS'], true)) {
                if (isset($seen[$type])) {
                    $blocked = $blocked ?: ['reason' => 'variables'];
                    continue;
                }
                $seen[$type] = true;
            }

            if ($type === 'HEADER') {
                $format = strtoupper(isset($component['format']) ? (string) $component['format'] : 'TEXT');
                if (in_array($format, self::$mediaFormats, true)) {
                    $blocked = $blocked ?: ['reason' => 'media', 'media' => strtolower($format)];
                    continue;
                }
                if ($format !== 'TEXT') {
                    $blocked = $blocked ?: ['reason' => 'component', 'part' => strtolower($format)];
                    continue;
                }

                $found = self::markers($component);
                $markers = array_merge($markers, $found);
                if (self::hasStray($component)) {
                    $blocked = $blocked ?: ['reason' => 'variables'];
                    continue;
                }
                if (!$found) {
                    continue;
                }
                // Meta allows one variable in a header, positional ({{1}}) or
                // named ({{first_name}}); the marker itself is the key.
                if (count($found) !== 1 || (self::hasPositional($found) && !self::sequential($found))) {
                    $blocked = $blocked ?: ['reason' => 'variables'];
                    continue;
                }
                $fixed  = mb_strlen(preg_replace(self::PLACEHOLDER, '', (string) $component['text']), 'UTF-8');
                // Meta's 60 characters are the whole header (#101): fixed text
                // that already fills them leaves no room for any value.
                if ($fixed >= self::MAX_LENGTH['header']) {
                    $blocked = $blocked ?: ['reason' => 'variables'];
                    continue;
                }
                $header = [['slot' => 'header', 'key' => $found[0], 'index' => null, 'text' => null,
                    'max' => max(1, self::MAX_LENGTH['header'] - $fixed),
                    'example' => self::hasNamed($found)
                        ? self::headerNamedExample($component, $found[0])
                        : self::example($component, 'header_text', 0)]];
            } elseif ($type === 'BODY') {
                $found = self::markers($component);
                $markers = array_merge($markers, $found);
                if (self::hasStray($component) || self::unreliable($found)) {
                    $blocked = $blocked ?: ['reason' => 'variables'];
                    continue;
                }
                $body = self::bodyFields($component, $found);
            } elseif ($type === 'FOOTER') {
                continue;
            } elseif ($type === 'BUTTONS') {
                $list = isset($component['buttons']) && is_array($component['buttons']) ? array_values($component['buttons']) : [];
                foreach ($list as $position => $button) {
                    $buttonType = strtoupper(is_array($button) && isset($button['type']) ? (string) $button['type'] : '');
                    if (in_array($buttonType, self::$plainButtons, true)) {
                        continue;
                    }
                    if ($buttonType !== 'URL') {
                        $blocked = $blocked ?: ['reason' => 'component', 'part' => strtolower($buttonType)];
                        continue;
                    }

                    $url   = ['text' => isset($button['url']) ? $button['url'] : ''];
                    $found = self::markers($url);
                    $urlMarkers = array_merge($urlMarkers, $found);
                    // A lone {{1}} in a URL button is positional whatever the
                    // template's format: Meta takes it without a name, even
                    // beside named header and body variables (#83, #85). A
                    // named marker still counts in the mix checks below.
                    if (!(count($found) === 1 && ctype_digit($found[0]))) {
                        $markers = array_merge($markers, $found);
                    }
                    if (self::hasStray($url)) {
                        $blocked = $blocked ?: ['reason' => 'variables'];
                        continue;
                    }
                    if (!$found) {
                        continue;
                    }
                    if (self::unreliable($found) || count(array_unique($found)) > 1) {
                        $blocked = $blocked ?: ['reason' => 'variables'];
                        continue;
                    }
                    $fixed = strlen(preg_replace(self::PLACEHOLDER, '', (string) $url['text']));
                    // The same for the 2000 characters of a whole URL (#101).
                    if ($fixed >= self::URL_MAX_LENGTH) {
                        $blocked = $blocked ?: ['reason' => 'variables'];
                        continue;
                    }
                    $buttons[] = ['slot' => 'button', 'key' => $found[0], 'index' => $position,
                        'max' => max(1, min(self::MAX_LENGTH['button'], self::URL_MAX_LENGTH - $fixed)),
                        'text' => isset($button['text']) ? (string) $button['text'] : null,
                        'example' => self::urlExample($button, (string) $url['text'])];
                }
            } else {
                $blocked = $blocked ?: ['reason' => 'component', 'part' => strtolower($type)];
            }
        }

        $named = strtolower((string) $parameterFormat) === 'named' || self::hasNamed($markers);

        // A marker made only of digits is positional only when it reads as a
        // number with no leading zero (#101): {{01}}, {{007}} or {{0}} may not
        // be what Meta holds, and {{01}} beside {{1}} would be two fields for
        // one value. Checked over header, body and URL markers, the lone URL
        // marker of a named template included; a marker with any other
        // character ({{1a}}, {{_1}}) stays a name.
        if (!$blocked && self::hasLeadingZero(array_merge($markers, $urlMarkers))) {
            $blocked = ['reason' => 'variables'];
        }

        // The URL buttons of one template are filled in one way: a {{1}} next
        // to a {{code}} cannot be told apart.
        if (!$blocked && self::hasNamed($urlMarkers) && self::hasPositional($urlMarkers)) {
            $blocked = ['reason' => 'variables'];
        }

        // A positional marker in a named template, or the reverse, cannot be
        // filled in reliably.
        if (!$blocked && $markers && self::hasNamed($markers) && self::hasPositional($markers)) {
            $blocked = ['reason' => 'variables'];
        }
        if (!$blocked && $markers && $named && self::hasPositional($markers)) {
            $blocked = ['reason' => 'variables'];
        }

        $result = ['format' => $named ? 'named' : 'positional', 'fields' => [], 'blocked' => $blocked];
        if ($blocked) {
            return $result;
        }

        foreach (array_merge($header, $body, $buttons) as $f) {
            $result['fields'][] = [
                'id'           => $f['slot'] . '.' . ($f['slot'] === 'button' ? $f['index'] : $f['key']),
                'slot'         => $f['slot'],
                'key'          => $f['key'],
                'button_index' => $f['index'],
                'button_text'  => $f['text'],
                'max_length'   => isset($f['max']) ? $f['max'] : self::MAX_LENGTH[$f['slot']],
                'example'      => $f['example'],
            ];
        }

        return $result;
    }

    /**
     * The description without what Meta's examples and the button label add:
     * this is what gets signed into the form. Examples are hints for the
     * screen only and must never reach a value, a token or a payload.
     */
    public static function shape(array $description): array
    {
        $fields = [];
        foreach ($description['fields'] as $field) {
            unset($field['example'], $field['button_text']);
            $fields[] = $field;
        }

        return [
            'format'  => $description['format'],
            'fields'  => $fields,
            'blocked' => $description['blocked'],
        ];
    }

    /**
     * Builds the `components` of a send request: header, body, buttons.
     *
     * Reads only fields[].id|slot|key|button_index and blocked, never
     * `example`. Whether a parameter carries parameter_name comes from its key
     * alone: a name has one, a number does not. $values is indexed by field id.
     *
     * @throws \InvalidArgumentException on a blocked template, a missing
     *                                   value, or a value for an unknown id
     */
    public static function components(array $description, array $values): array
    {
        if (!empty($description['blocked'])) {
            throw new \InvalidArgumentException('A blocked template cannot be sent.');
        }

        $fields = isset($description['fields']) ? $description['fields'] : [];
        $ids    = [];
        foreach ($fields as $field) {
            $ids[] = $field['id'];
            if (!array_key_exists($field['id'], $values)) {
                throw new \InvalidArgumentException('Missing value for ' . $field['id']);
            }
        }
        foreach (array_keys($values) as $id) {
            if (!in_array((string) $id, $ids, true)) {
                throw new \InvalidArgumentException('No such field: ' . $id);
            }
        }

        $out   = ['header' => [], 'body' => [], 'button' => []];

        foreach ($fields as $field) {
            $value     = (string) $values[$field['id']];
            $parameter = ['type' => 'text'];

            // A named marker travels with its name in every slot (Meta refuses
            // a named header without parameter_name); a positional one never
            // does, so a {{1}} button stays bare in a named template.
            if (!ctype_digit((string) $field['key'])) {
                $parameter['parameter_name'] = $field['key'];
            }
            $parameter['text'] = $field['slot'] === 'button' ? rawurlencode($value) : $value;

            if ($field['slot'] === 'button') {
                $out['button'][] = [
                    'type'       => 'button',
                    'sub_type'   => 'url',
                    'index'      => (string) $field['button_index'],
                    'parameters' => [$parameter],
                ];
            } else {
                $out[$field['slot']][] = $parameter;
            }
        }

        $components = [];
        foreach (['header', 'body'] as $slot) {
            if ($out[$slot]) {
                $components[] = ['type' => $slot, 'parameters' => $out[$slot]];
            }
        }

        return array_merge($components, $out['button']);
    }

    /**
     * null when the value is fine, otherwise 'empty', 'too_long' or 'control'.
     *
     * Looks at the value after trim(). The form is a plain text input and
     * cannot produce a control character, and Meta's pages do not say which
     * ones it accepts, so what the form cannot write is not sent. Invalid
     * UTF-8 counts as control for the same reason, and so do U+2028 and
     * U+2029 (line and paragraph separators, which no text input produces).
     *
     * More than four spaces in a row are refused too. That rule is an
     * assumption (2026-12-02): it comes from the 132018 message Meta is
     * commonly reported to return for template parameters, not from the
     * archived pages, which only name error 132018 for send-time parameter
     * problems without giving the rule (templates_template-management.md:284).
     * Refusing it here costs the agent one edit of the value; sending it
     * could cost a failed send.
     *
     * $maxLength, when given, replaces MAX_LENGTH[$slot]. A header needs it:
     * Meta's 60 characters are the whole header text, not the value
     * (templates_components.md:57), and describe() works the room out.
     */
    public static function validateValue(string $slot, string $value, ?int $maxLength = null): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return 'empty';
        }
        if (preg_match('/[\x00-\x1F\x7F\x{2028}\x{2029}]/u', $value) !== 0 || strpos($value, '     ') !== false) {
            return 'control';
        }
        $max = $maxLength !== null
            ? $maxLength
            : (isset(self::MAX_LENGTH[$slot]) ? self::MAX_LENGTH[$slot] : self::MAX_LENGTH['body']);

        // A button value travels percent-encoded inside a URL capped at 2000
        // characters (templates_components.md:467), so it is the encoded
        // length that counts there; everywhere else it is characters.
        $length = $slot === 'button' ? strlen(rawurlencode($value)) : mb_strlen($value, 'UTF-8');

        return $length > $max ? 'too_long' : null;
    }

    /** True when a field that must be a string is something else. */
    private static function malformed(array $components)
    {
        foreach ($components as $component) {
            if (!is_array($component)) {
                continue;
            }
            foreach (['type', 'format', 'text'] as $key) {
                if (isset($component[$key]) && !is_string($component[$key])) {
                    return true;
                }
            }
            if (isset($component['buttons']) && !is_array($component['buttons'])) {
                return true;
            }
            foreach (isset($component['buttons']) ? $component['buttons'] : [] as $button) {
                if (!is_array($button)) {
                    continue;
                }
                foreach (['type', 'text', 'url'] as $key) {
                    if (isset($button[$key]) && !is_string($button[$key])) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * A "{{" left over once every recognised marker is taken out: syntax we
     * do not understand ({{First_Name}}, {{ }}, {{first-name}}), so what the
     * text asks for is a guess.
     */
    private static function hasStray(array $component)
    {
        $text = isset($component['text']) ? (string) $component['text'] : '';

        return strpos(preg_replace(self::PLACEHOLDER, '', $text), '{{') !== false;
    }

    /** Every marker of a component's text, in order of appearance. */
    private static function markers(array $component)
    {
        $text = isset($component['text']) ? (string) $component['text'] : '';
        preg_match_all(self::PLACEHOLDER, $text, $m);

        return $m[1];
    }

    private static function hasNamed(array $found)
    {
        foreach ($found as $marker) {
            if (!ctype_digit($marker)) {
                return true;
            }
        }

        return false;
    }

    private static function hasPositional(array $found)
    {
        foreach ($found as $marker) {
            if (ctype_digit($marker)) {
                return true;
            }
        }

        return false;
    }

    /** A digit-only marker that is not a number written without a leading zero. */
    private static function hasLeadingZero(array $found)
    {
        foreach ($found as $marker) {
            if (ctype_digit($marker) && !preg_match('/^[1-9][0-9]*$/', $marker)) {
                return true;
            }
        }

        return false;
    }

    /** Positional markers of one component must be exactly 1..n. */
    private static function sequential(array $found)
    {
        $numbers = array_values(array_unique(array_map('intval', $found)));
        sort($numbers);

        return $numbers === range(1, count($numbers));
    }

    /**
     * One component with a repeated name, a gap between positionals, or both
     * kinds at once: Meta forbids them, so what the text means is a guess.
     */
    private static function unreliable(array $found)
    {
        if (!$found) {
            return false;
        }
        if (self::hasNamed($found)) {
            return self::hasPositional($found) || count($found) !== count(array_unique($found));
        }

        // A repeated positional, like a repeated name: WhatsApp Manager
        // refuses both (MarkoD, #83), so such a text is not one Meta holds.
        return count($found) !== count(array_unique($found)) || !self::sequential($found);
    }

    /** The example of a named header variable, from header_text_named_params, or null. */
    private static function headerNamedExample(array $component, $name)
    {
        $named = isset($component['example']['header_text_named_params']) ? $component['example']['header_text_named_params'] : [];
        foreach (is_array($named) ? $named : [] as $pair) {
            if (is_array($pair) && isset($pair['param_name'], $pair['example'])
                && $pair['param_name'] === $name && is_string($pair['example'])) {
                return $pair['example'];
            }
        }

        return null;
    }

    private static function bodyFields(array $component, array $found)
    {
        if (!$found) {
            return [];
        }

        $fields = [];
        if (self::hasNamed($found)) {
            $examples = [];
            $named = isset($component['example']['body_text_named_params']) ? $component['example']['body_text_named_params'] : [];
            foreach (is_array($named) ? $named : [] as $pair) {
                if (is_array($pair) && isset($pair['param_name'], $pair['example'])
                    && is_string($pair['param_name']) && is_string($pair['example'])) {
                    $examples[$pair['param_name']] = $pair['example'];
                }
            }
            foreach ($found as $name) {
                $fields[] = ['slot' => 'body', 'key' => $name, 'index' => null, 'text' => null,
                    'example' => isset($examples[$name]) ? $examples[$name] : null];
            }

            return $fields;
        }

        $numbers = array_unique(array_map('intval', $found));
        sort($numbers);
        foreach ($numbers as $n) {
            $fields[] = ['slot' => 'body', 'key' => (string) $n, 'index' => null, 'text' => null,
                'example' => self::example($component, 'body_text', $n - 1, 0)];
        }

        return $fields;
    }

    /**
     * The hint for a URL button. Meta's example may be the bare value or the
     * whole URL (templates_components.md:465), so the fixed part of the URL
     * is taken off when the example starts with it; a whole URL for any other
     * address gives no hint rather than a wrong one.
     */
    private static function urlExample(array $button, string $url)
    {
        $example = self::example($button, null, 0);
        if ($example === null) {
            return null;
        }

        $cut    = strpos($url, '{{');
        $prefix = $cut === false ? '' : substr($url, 0, $cut);
        if ($prefix !== '' && strpos($example, $prefix) === 0) {
            $rest = substr($example, strlen($prefix));

            return $rest === '' || $rest === false ? null : $rest;
        }
        if (preg_match('#^https?://#i', $example)) {
            return null;
        }

        return $example;
    }

    /**
     * Meta's example value, or null. $group names the example key
     * (header_text, body_text) and $position the entry in it; $row is the
     * nested row body_text has. A button's example is a plain list.
     */
    private static function example(array $component, $group, $position, $row = null)
    {
        $example = isset($component['example']) ? $component['example'] : null;
        if ($group !== null) {
            $example = is_array($example) && isset($example[$group]) ? $example[$group] : null;
        }
        if ($row !== null) {
            $example = is_array($example) && isset($example[$row]) ? $example[$row] : null;
        }
        $value = is_array($example) && isset($example[$position]) ? $example[$position] : null;

        return is_string($value) ? $value : null;
    }
}
