<?php

namespace Modules\MetaWhatsApp\Tests;

use Modules\MetaWhatsApp\Support\TemplateShapeToken;

/**
 * The signed template shape the picker form carries (#83, #85). The server
 * sends what this token says the template needs, never what the form says,
 * so every way of getting a different shape past read() must end in null.
 */
class TemplateShapeTokenTest extends TestCase
{
    protected function shape(): array
    {
        return [
            'format'  => 'named',
            'fields'  => [[
                'id' => 'body.first_name', 'slot' => 'body', 'key' => 'first_name',
                'button_index' => null, 'max_length' => 500,
            ]],
            'blocked' => null,
        ];
    }

    /** Splits a token into its decoded JSON and its signature. */
    protected function parts(string $token): array
    {
        list($payload, $signature) = explode('.', $token, 2);
        $json = base64_decode(strtr($payload, '-_', '+/'));

        return [json_decode($json, true), $signature];
    }

    /** Re-encodes a changed payload and keeps the original signature. */
    protected function reassemble(array $data, string $signature): string
    {
        $payload = rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '=');

        return $payload . '.' . $signature;
    }

    public function test_token_round_trip()
    {
        $token = TemplateShapeToken::issue(3, 41, 'promo_named', 'ca', $this->shape());

        $this->assertSame(
            ['name' => 'promo_named', 'language' => 'ca', 'shape' => $this->shape()],
            TemplateShapeToken::read($token, 3, 41)
        );
        $this->assertSame(1, preg_match('/^[A-Za-z0-9_-]+\.[0-9a-f]{64}$/', $token), 'the token must be safe in a form field as is');
    }

    public function test_token_refuses_another_account()
    {
        $token = TemplateShapeToken::issue(3, 41, 'promo_named', 'ca', $this->shape());

        $this->assertNull(TemplateShapeToken::read($token, 4, 41));
    }

    public function test_token_refuses_another_conversation()
    {
        $token = TemplateShapeToken::issue(3, 41, 'promo_named', 'ca', $this->shape());

        $this->assertNull(TemplateShapeToken::read($token, 3, 42));
    }

    public function test_token_refuses_tampered_json()
    {
        $token = TemplateShapeToken::issue(3, 41, 'promo_named', 'ca', $this->shape());
        list($data, $signature) = $this->parts($token);

        $changes = [
            'name'     => function ($d) { $d['name'] = 'other_template'; return $d; },
            'language' => function ($d) { $d['language'] = 'en'; return $d; },
            'account'  => function ($d) { $d['account_id'] = 4; return $d; },
            'length'   => function ($d) { $d['shape']['fields'][0]['max_length'] = 100000; return $d; },
            'fields'   => function ($d) { $d['shape']['fields'] = []; return $d; },
            'issued'   => function ($d) { $d['issued_at'] = $d['issued_at'] + 3600; return $d; },
        ];
        foreach ($changes as $what => $change) {
            $this->assertNull(
                TemplateShapeToken::read($this->reassemble($change($data), $signature), 3, 41),
                'a token with a changed ' . $what . ' and the old signature was accepted'
            );
        }

        // The account changed both in the JSON and in the question: still the old signature.
        $moved = $data;
        $moved['account_id'] = 4;
        $this->assertNull(TemplateShapeToken::read($this->reassemble($moved, $signature), 4, 41));

        // The control: the same reassembly with nothing changed is accepted,
        // so the refusals above are about the change and not the encoding.
        $this->assertNotNull(TemplateShapeToken::read($this->reassemble($data, $signature), 3, 41));
    }

    public function test_token_refuses_an_expired_token()
    {
        $token = TemplateShapeToken::issue(3, 41, 'promo_named', 'ca', $this->shape());
        list($data) = $this->parts($token);
        $key = (string) config('app.key');

        // Re-signed properly, so only the age can refuse it.
        $aged = function ($seconds) use ($data, $key) {
            $data['issued_at'] = time() - $seconds;
            $json = json_encode($data);

            return rtrim(strtr(base64_encode($json), '+/', '-_'), '=') . '.' . hash_hmac('sha256', TemplateShapeToken::CONTEXT . $json, $key);
        };

        $this->assertNotNull(TemplateShapeToken::read($aged(12 * 3600 - 60), 3, 41), 'a token under 12 hours old was refused');
        $this->assertNull(TemplateShapeToken::read($aged(12 * 3600 + 60), 3, 41));
        $this->assertNull(TemplateShapeToken::read($aged(-3600), 3, 41), 'a token issued an hour from now was accepted');
    }

    public function test_token_refuses_a_token_signed_with_another_app_key()
    {
        config(['app.key' => 'base64:' . base64_encode(str_repeat('a', 32))]);
        $token = TemplateShapeToken::issue(3, 41, 'promo_named', 'ca', $this->shape());
        $this->assertNotNull(TemplateShapeToken::read($token, 3, 41));

        config(['app.key' => 'base64:' . base64_encode(str_repeat('b', 32))]);
        $this->assertNull(TemplateShapeToken::read($token, 3, 41));
    }

    /**
     * The signature covers a context prefix, so an HMAC that something else
     * keyed with APP_KEY computes over the same JSON is not a token.
     */
    public function test_token_refuses_a_mac_over_the_bare_json()
    {
        $token = TemplateShapeToken::issue(3, 41, 'promo_named', 'ca', $this->shape());
        list($payload) = explode('.', $token, 2);
        $json = base64_decode(strtr($payload, '-_', '+/'));

        $this->assertNull(TemplateShapeToken::read(
            $payload . '.' . hash_hmac('sha256', $json, (string) config('app.key')),
            3,
            41
        ));
        $this->assertSame(
            hash_hmac('sha256', TemplateShapeToken::CONTEXT . $json, (string) config('app.key')),
            explode('.', $token, 2)[1],
            'the issued signature is not the one over the context prefix'
        );
    }

    public function test_token_refuses_malformed_tokens_without_throwing()
    {
        $token = TemplateShapeToken::issue(3, 41, 'promo_named', 'ca', $this->shape());
        list($data, $signature) = $this->parts($token);
        $key = (string) config('app.key');

        $signed = function ($json) use ($key) {
            return rtrim(strtr(base64_encode($json), '+/', '-_'), '=') . '.' . hash_hmac('sha256', TemplateShapeToken::CONTEXT . $json, $key);
        };

        $malformed = [
            'empty'          => '',
            'no dot'         => str_replace('.', '', $token),
            'two dots'       => $token . '.x',
            'bad base64'     => '!!!.' . $signature,
            'short sig'      => substr($token, 0, -1),
            'upper sig'      => explode('.', $token)[0] . '.' . strtoupper($signature),
            // Correctly signed, so only the content checks can refuse these.
            'not json'       => $signed('not json'),
            'json scalar'    => $signed('"text"'),
            'no shape'       => $signed(json_encode(array_diff_key($data, ['shape' => 1]))),
            'no issued_at'   => $signed(json_encode(array_diff_key($data, ['issued_at' => 1]))),
            'string account' => $signed(json_encode(array_merge($data, ['account_id' => '3']))),
            'empty name'     => $signed(json_encode(array_merge($data, ['name' => '']))),
            'array language' => $signed(json_encode(array_merge($data, ['language' => ['ca']]))),
            'shape string'   => $signed(json_encode(array_merge($data, ['shape' => 'x']))),
            'field no id'    => $signed(json_encode(array_merge($data, ['shape' => ['format' => 'named', 'blocked' => null,
                'fields' => [['slot' => 'body', 'key' => 'a', 'button_index' => null, 'max_length' => 500]]]]))),
            'bad slot'       => $signed(json_encode(array_merge($data, ['shape' => ['format' => 'named', 'blocked' => null,
                'fields' => [['id' => 'footer.a', 'slot' => 'footer', 'key' => 'a', 'button_index' => null, 'max_length' => 500]]]]))),
        ];

        foreach ($malformed as $what => $bad) {
            $this->assertNull(TemplateShapeToken::read($bad, 3, 41), 'accepted: ' . $what);
        }

        // An empty APP_KEY signs nothing anyone should trust: a token signed
        // with the empty key is refused even while the key is empty.
        config(['app.key' => '']);
        $json = json_encode($data);
        $this->assertNull(TemplateShapeToken::read(
            rtrim(strtr(base64_encode($json), '+/', '-_'), '=') . '.' . hash_hmac('sha256', TemplateShapeToken::CONTEXT . $json, ''),
            3,
            41
        ));
    }
}
