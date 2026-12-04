<?php

namespace Modules\MetaWhatsApp\Support;

/**
 * Signs the shape of a template into the picker form, so the server sends
 * what the template needs and not what the form says (#83, #85).
 *
 * The token is base64url(json) . '.' . hex HMAC-SHA256 of CONTEXT . json,
 * keyed with the application key. The json carries the account, the conversation,
 * the template name and language, the shape from TemplateParameters::shape()
 * (no Meta examples, no button labels) and when it was issued.
 *
 * read() answers null for anything it cannot vouch for: a bad signature, a
 * token for another account or conversation, one older than MAX_AGE, or any
 * malformed input. It never throws, because what reaches it is whatever a
 * browser posted.
 */
final class TemplateShapeToken
{
    /**
     * Prefixed to the JSON before it is signed, so that no other HMAC keyed
     * with APP_KEY over the same bytes can stand in for this signature.
     */
    const CONTEXT = 'metawhatsapp.template-shape.v1|';

    /** How long a picker page stays usable, in seconds. */
    const MAX_AGE = 43200;

    /** Clock difference tolerated for a token issued "in the future". */
    const SKEW = 300;

    /** Longest token read() even looks at, in bytes. */
    const MAX_LENGTH = 65536;

    private static $slots = ['body', 'header', 'button'];

    public static function issue(int $accountId, int $conversationId, string $name, string $language, array $shape): string
    {
        $json = json_encode([
            'account_id'      => $accountId,
            'conversation_id' => $conversationId,
            'name'            => $name,
            'language'        => $language,
            'shape'           => $shape,
            'issued_at'       => time(),
        ]);

        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=') . '.' . self::sign($json);
    }

    /**
     * @return array|null ['name' => string, 'language' => string, 'shape' => array]
     */
    public static function read(string $token, int $accountId, int $conversationId): ?array
    {
        try {
            return self::verify($token, $accountId, $conversationId);
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function verify(string $token, int $accountId, int $conversationId): ?array
    {
        if ((string) config('app.key') === '' || strlen($token) > self::MAX_LENGTH) {
            return null;
        }
        if (!preg_match('/^([A-Za-z0-9_-]+)\.([0-9a-f]{64})$/D', $token, $m)) {
            return null;
        }

        $json = base64_decode(strtr($m[1], '-_', '+/'), true);
        if ($json === false || !hash_equals(self::sign($json), $m[2])) {
            return null;
        }

        $data = json_decode($json, true, 32);
        if (!is_array($data)) {
            return null;
        }
        foreach (['account_id', 'conversation_id', 'issued_at'] as $key) {
            if (!isset($data[$key]) || !is_int($data[$key])) {
                return null;
            }
        }
        foreach (['name', 'language'] as $key) {
            if (!isset($data[$key]) || !is_string($data[$key]) || $data[$key] === '') {
                return null;
            }
        }
        if ($data['account_id'] !== $accountId || $data['conversation_id'] !== $conversationId) {
            return null;
        }

        $age = time() - $data['issued_at'];
        if ($age > self::MAX_AGE || $age < -self::SKEW) {
            return null;
        }

        if (!isset($data['shape']) || !self::wellFormed($data['shape'])) {
            return null;
        }

        return ['name' => $data['name'], 'language' => $data['language'], 'shape' => $data['shape']];
    }

    /**
     * Whether two shapes ask the agent for the same fields in the same
     * order, so that what was typed for one can be shown in the other.
     * Strict on purpose: nothing is compared with "==" and a shape that
     * differs in any field the form prints is another shape.
     */
    public static function sameShape(array $signed, array $current): bool
    {
        if (!isset($signed['format'], $signed['fields'], $current['format'], $current['fields'])
            || $signed['format'] !== $current['format']
            || !is_array($signed['fields']) || !is_array($current['fields'])
            || count($signed['fields']) !== count($current['fields'])) {
            return false;
        }

        $signedFields  = array_values($signed['fields']);
        $currentFields = array_values($current['fields']);
        foreach ($signedFields as $i => $a) {
            $b = $currentFields[$i];
            if (!is_array($a) || !is_array($b)) {
                return false;
            }
            foreach (['id', 'slot', 'key', 'button_index', 'max_length'] as $name) {
                if (!array_key_exists($name, $a) || !array_key_exists($name, $b) || $a[$name] !== $b[$name]) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function sign(string $json): string
    {
        return hash_hmac('sha256', self::CONTEXT . $json, (string) config('app.key'));
    }

    /**
     * What the controller relies on. The shape is ours and signed, so this
     * is not about trust: it keeps a token from an older or newer build of
     * this class from reaching code that would read a missing key.
     */
    private static function wellFormed($shape)
    {
        if (!is_array($shape) || !array_key_exists('blocked', $shape)
            || !isset($shape['format'], $shape['fields'])
            || !is_string($shape['format']) || !is_array($shape['fields'])) {
            return false;
        }

        foreach ($shape['fields'] as $field) {
            if (!is_array($field) || !isset($field['id'], $field['slot'], $field['key'], $field['max_length'])
                || !array_key_exists('button_index', $field)
                || !is_string($field['id']) || !is_string($field['key']) || !is_int($field['max_length'])
                || !in_array($field['slot'], self::$slots, true)) {
                return false;
            }
            $expected = $field['slot'] . '.' . ($field['slot'] === 'button' ? $field['button_index'] : $field['key']);
            if ($field['id'] !== $expected || ($field['slot'] === 'button' && !is_int($field['button_index']))) {
                return false;
            }
        }

        return true;
    }
}
