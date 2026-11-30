<?php

namespace Modules\MetaWhatsApp\Tests;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Services\WhatsAppApiClient;

/**
 * Issue #77, the client's half: telling a send that never left from one
 * whose fate is unknown.
 *
 * A cURL failure is not one thing. If nothing went up the wire, the request
 * never reached Meta and sending it again is safe. If the body went up and no
 * answer came back, Meta may well have accepted it, and sending it again is
 * how a customer gets the same message twice. `curl_errno()` cannot tell the
 * two apart (a timeout is errno 28 either way, measured on #74); the bytes
 * uploaded can. A 5xx is in the second group too: the request was read and
 * whether Meta acted on it is not known.
 *
 * These run against a throwaway local server, because the cases are about
 * what happens on the socket.
 */
class SendAmbiguityTest extends TestCase
{
    use DatabaseTransactions;

    private $server;
    private $port;

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        parent::tearDown();
    }

    /**
     * A throwaway server: 'close' reads the request and hangs up without a
     * word, 'error' answers 500. It serves connections in a loop, so the
     * probe that waits for it to listen does not use up the real call.
     */
    private function serve(string $mode): void
    {
        $this->port = 20000 + random_int(0, 9999);
        $script = '$s = stream_socket_server("tcp://127.0.0.1:' . $this->port . '"); '
            . 'while ($c = @stream_socket_accept($s, 30)) { '
            . 'stream_set_timeout($c, 2); '
            . '$r = ""; while (strpos($r, "\r\n\r\n") === false && !feof($c)) { $d = fread($c, 8192); if ($d === "" || $d === false) { break; } $r .= $d; } '
            . ($mode === 'error'
                ? 'if ($r !== "") { fwrite($c, "HTTP/1.1 500 Internal Server Error\r\nContent-Type: application/json\r\nContent-Length: 2\r\nConnection: close\r\n\r\n{}"); } '
                : '')
            . 'fclose($c); }';

        $this->server = proc_open([PHP_BINARY, '-r', $script], [], $pipes);

        for ($i = 0; $i < 50; $i++) {
            $probe = @stream_socket_client('tcp://127.0.0.1:' . $this->port, $errno, $errstr, 0.1);
            if ($probe) {
                fclose($probe);

                return;
            }
            usleep(100000);
        }
        $this->fail('the local server never came up');
    }

    private function client(): WhatsAppApiClient
    {
        config([
            'metawhatsapp.api_base' => 'http://127.0.0.1:' . $this->port,
            'app.proxy'             => '',
        ]);

        return new WhatsAppApiClient($this->createTestAccount());
    }

    public function test_a_request_that_never_left_is_safe_to_send_again()
    {
        $this->port = 9; // nothing listens: the connection is refused before a byte goes up
        $result = $this->client()->sendText('+34611000000', 'hola', 'sending-thread-1');

        $this->assertFalse($result['ok']);
        $this->assertTrue($result['transient'], 'a refused connection was not offered for a retry');
        $this->assertFalse($result['ambiguous'], 'a request that never left was called ambiguous');
    }

    public function test_a_request_sent_with_no_answer_back_is_ambiguous()
    {
        $this->serve('close');
        $result = $this->client()->sendText('+34611000000', 'hola', 'sending-thread-1');

        $this->assertFalse($result['ok']);
        $this->assertTrue($result['ambiguous'], 'the body went up and nothing came back, yet it was called safe to resend');
        $this->assertFalse($result['transient'], 'an ambiguous send would be retried automatically');
    }

    public function test_a_server_error_from_meta_is_ambiguous()
    {
        $this->serve('error');
        $result = $this->client()->sendText('+34611000000', 'hola', 'sending-thread-1');

        $this->assertFalse($result['ok']);
        $this->assertSame(500, $result['http_status']);
        $this->assertTrue($result['ambiguous']);
        $this->assertFalse($result['transient'], 'a 5xx would still be retried automatically');
    }

    /**
     * The row's own identifier travels with the send, so Meta's status
     * webhook can say which row a doubtful send was.
     */
    public function test_the_send_carries_the_rows_identifier_for_meta_to_echo()
    {
        $client = new class($this->createTestAccount()) extends WhatsAppApiClient {
            public $sent;
            protected function postMessagePayload(array $payload, ?string $callbackData = null): array
            {
                if ($callbackData !== null) {
                    $payload['biz_opaque_callback_data'] = $callbackData;
                }
                $this->sent = $payload;

                return ['ok' => true, 'wamid' => 'wamid.x', 'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false, 'ambiguous' => false];
            }
        };

        $client->sendText('+34611000000', 'hola', 'sending-thread-7');
        $this->assertSame('sending-thread-7', $client->sent['biz_opaque_callback_data'] ?? null);

        $client->sendTemplate('+34611000000', 'hello', 'en', [], 'sending-thread-8');
        $this->assertSame('sending-thread-8', $client->sent['biz_opaque_callback_data'] ?? null);

        $client->sendMedia('+34611000000', 'image', 'media-1', null, null, 'sending-thread-9-att-3');
        $this->assertSame('sending-thread-9-att-3', $client->sent['biz_opaque_callback_data'] ?? null);

        $client->sendText('+34611000000', 'hola');
        $this->assertArrayNotHasKey('biz_opaque_callback_data', $client->sent, 'a send with nothing to echo carried an empty field');
    }
}
