<?php

namespace Modules\MetaWhatsApp\Tests;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Services\WhatsAppApiClient;

/**
 * Issue #72. Every request this module makes to Meta goes out the way the
 * rest of FreeScout does: through the proxy an administrator configured, with
 * the timeouts they chose, except the two calls a queue worker makes on every
 * reply, which keep a short bound of their own.
 *
 * The proxy is checked by behaviour rather than by reading the code. The API
 * base points at a host that cannot resolve and the proxy at a local port
 * nothing listens on: a request that ignores the proxy fails on the name, and
 * one that uses it fails connecting to 127.0.0.1. Only the second error
 * names the proxy's address.
 */
class OutboundTransportTest extends TestCase
{
    use DatabaseTransactions;

    const PROXY = 'http://127.0.0.1:9';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'metawhatsapp.api_base'     => 'http://metawhatsapp-proxy-test.invalid',
            'app.proxy'                 => self::PROXY,
            'app.curl_timeout'          => 5,
            'app.curl_connect_timeout'  => 5,
        ]);
    }

    private function wentThroughTheProxy(array $result): bool
    {
        return strpos(json_encode($result), '127.0.0.1') !== false;
    }

    public function test_each_kind_of_request_goes_through_the_configured_proxy()
    {
        $client = new WhatsAppApiClient($this->createTestAccount());

        $file = tempnam(sys_get_temp_dir(), 'mwa');
        file_put_contents($file, 'x');

        $calls = [
            'send (postMessagePayload)' => function () use ($client) { return $client->sendText('+34611000000', 'hola'); },
            'upload (uploadMedia)'      => function () use ($client, $file) { return $client->uploadMedia($file, 'image/jpeg', 'x.jpg'); },
            'subscribe (curlSimple)'    => function () use ($client) { return $client->subscribeWebhook(); },
            'connection test (curlGet)' => function () use ($client) { return $client->testConnection(); },
        ];

        foreach ($calls as $name => $call) {
            $result = $call();
            $this->assertFalse((bool) ($result['ok'] ?? false), $name . ' reached a host that does not exist');
            $this->assertTrue($this->wentThroughTheProxy($result), $name . ' ignored the configured proxy: ' . json_encode($result));
        }

        @unlink($file);
    }

    /**
     * No proxy configured is the common case, and an empty value must mean
     * "go direct", not "a proxy called nothing".
     */
    public function test_no_proxy_configured_goes_direct()
    {
        config(['app.proxy' => '']);
        $client = new WhatsAppApiClient($this->createTestAccount());

        $result = $client->testConnection();

        $this->assertFalse((bool) ($result['ok'] ?? false));
        $this->assertFalse($this->wentThroughTheProxy($result), 'an empty proxy setting was used as a proxy');
    }

    /**
     * The read receipt returns no error text, so its transport is held by
     * the guard below rather than by behaviour. The guard reads the client:
     * one curl_init(), inside curlHandle(), which applies the core's defaults
     * first and sets peer and host verification again last, because the
     * core takes peer verification from a setting an administrator can turn
     * off and this module sends a long-lived access token on every request.
     */
    public function test_every_request_is_built_by_one_handle()
    {
        $source = file_get_contents(__DIR__ . '/../Services/WhatsAppApiClient.php');

        $this->assertSame(1, substr_count($source, 'curl_init('), 'a request builds its own cURL handle instead of curlHandle()');

        // And nowhere else in the module: a second client somewhere would
        // ignore the proxy the same way this one used to.
        $elsewhere = [];
        foreach (['Http', 'Jobs', 'Models', 'Providers', 'Support'] as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../' . $dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if ($file->getExtension() === 'php' && preg_match('/\bcurl_init\s*\(/', file_get_contents($file->getPathname()))) {
                    $elsewhere[] = $dir . '/' . $file->getFilename();
                }
            }
        }
        $this->assertSame([], $elsewhere, 'a request to the outside is built outside WhatsAppApiClient::curlHandle()');

        preg_match('/function curlHandle\(.*?\n    \}/s', $source, $m);
        $this->assertNotEmpty($m, 'curlHandle() is gone');
        $body = $m[0];

        $helper = strpos($body, 'setCurlDefaultOptions(');
        $own    = strpos($body, 'curl_setopt_array(');
        $peer   = strrpos($body, 'CURLOPT_SSL_VERIFYPEER, true');
        $host   = strrpos($body, 'CURLOPT_SSL_VERIFYHOST, 2');

        $this->assertNotFalse($helper, 'the core defaults (proxy, timeouts) are not applied');
        $this->assertNotFalse($own);
        $this->assertTrue($helper < $own, 'the core defaults would override the module\'s own options');
        $this->assertTrue($peer !== false && $peer > $own && $host !== false && $host > $own, 'verification is not set again after the core defaults');
    }

    /**
     * The two calls on every reply keep a short bound of their own; nothing
     * else sets a timeout, so the administrator's value applies there.
     */
    public function test_only_the_send_and_the_read_receipt_set_their_own_timeout()
    {
        $source = file_get_contents(__DIR__ . '/../Services/WhatsAppApiClient.php');

        $this->assertSame(2, preg_match_all('/CURLOPT_TIMEOUT\s*=>/', $source), 'a timeout was hard-coded somewhere other than the send and the read receipt');
        $this->assertSame(0, preg_match_all('/CURLOPT_CONNECTTIMEOUT\s*=>/', $source));
    }

    /**
     * The guard above counts `CURLOPT_TIMEOUT =>` and so cannot see a
     * timeout set with curl_setopt(). Since 62e667c the template list sets
     * one that way, deliberately: each page gets only what is left of its
     * 15-second budget (#84), and nothing else in the client should. This
     * counts the curl_setopt() form, so a third timeout cannot come in by
     * changing how it is written.
     */
    public function test_only_the_template_list_shortens_a_timeout_with_curl_setopt()
    {
        $source = file_get_contents(__DIR__ . '/../Services/WhatsAppApiClient.php');

        $this->assertSame(1, preg_match_all('/curl_setopt\(\s*\$\w+\s*,\s*CURLOPT_TIMEOUT\s*,/', $source), 'a timeout is set with curl_setopt() somewhere other than the template list');
        $this->assertSame(1, preg_match_all('/curl_setopt\(\s*\$\w+\s*,\s*CURLOPT_CONNECTTIMEOUT\s*,/', $source), 'a connection timeout is set with curl_setopt() somewhere other than the template list');
        $this->assertSame(1, preg_match_all('/\$this->pageTimeouts\s*=\s*\$this->pageTimeoutsFor\(/', $source), 'something other than listTemplates() sets the page timeouts');
    }

    /**
     * The second half of #72: the alias in one place, and the scripts' public
     * path from the core rather than written out. The page still loading
     * both scripts is held by SidebarMailboxEmailTest, which reads what the
     * page actually serves.
     */
    public function test_the_alias_lives_in_one_place()
    {
        $provider = file_get_contents(__DIR__ . '/../Providers/MetaWhatsAppServiceProvider.php');

        $this->assertSame('metawhatsapp', METAWHATSAPP_MODULE);
        $this->assertStringNotContainsString("'/modules/metawhatsapp", $provider, 'a public path is written out instead of asked of the core');
        $this->assertSame(0, preg_match_all("/(mergeConfigFrom|loadViewsFrom|loadTranslationsFrom)\\([^)]*'metawhatsapp'\\)/", $provider), 'a namespace repeats the alias as a literal');
    }
}
