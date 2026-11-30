<?php

namespace Modules\MetaWhatsApp\Tests;

use Illuminate\Support\Facades\Log;
use Modules\MetaWhatsApp\Support\DebugLog;
use Modules\MetaWhatsApp\Support\Logger;

class LoggerTest extends TestCase
{
    protected function tearDown(): void
    {
        config(['metawhatsapp.debug' => false]);
        DebugLog::disable();
        if (file_exists($this->rotatedLogPath())) {
            unlink($this->rotatedLogPath());
        }
        parent::tearDown();
    }

    /**
     * Monolog\RotatingFileHandler's real file name: '{filename}-{date}' with
     * dateFormat 'Y-m-d', inserted before the extension.
     */
    protected function rotatedLogPath(): string
    {
        return storage_path('logs/metawhatsapp-debug-' . date('Y-m-d') . '.log');
    }

    private function enabled(): void
    {
        config(['metawhatsapp.debug' => true]);
        if (file_exists($this->rotatedLogPath())) {
            unlink($this->rotatedLogPath());
        }
    }

    public function test_debug_data_encodes_array_values_as_json_so_monolog_does_not_truncate_them()
    {
        // Ten levels deep, past Monolog's default limit of nine: the shape
        // that produced "Over 9 levels deep..." on Meta's payloads.
        $deep = 'leaf';
        for ($i = 0; $i < 10; $i++) {
            $deep = ['level' . $i => $deep];
        }
        $this->enabled();

        Logger::debugData('[MetaWhatsApp] test message', ['account_id' => 1, 'payload' => $deep]);

        $written = file_get_contents($this->rotatedLogPath());
        $this->assertStringContainsString(json_encode(json_encode($deep, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $written);
        $this->assertStringNotContainsString('Over 9 levels deep', $written);
    }

    public function test_debug_data_writes_the_modules_own_dated_file_while_detailed_logging_is_on()
    {
        $this->enabled();

        Logger::debugData('[MetaWhatsApp] enabled test', ['account_id' => 42]);

        $this->assertTrue(file_exists($this->rotatedLogPath()));
        $this->assertStringContainsString('[MetaWhatsApp] enabled test', file_get_contents($this->rotatedLogPath()));
    }

    public function test_debug_data_writes_nothing_while_detailed_logging_is_off()
    {
        // Since 1.11 a saved option turns detailed logging on as well, not
        // only the .env. Switching one off and leaving the other on would
        // make this pass for the wrong reason.
        config(['metawhatsapp.debug' => false]);
        DebugLog::disable();
        if (file_exists($this->rotatedLogPath())) {
            unlink($this->rotatedLogPath());
        }

        Logger::debugData('[MetaWhatsApp] disabled test', ['account_id' => 7]);

        $this->assertFalse(file_exists($this->rotatedLogPath()));
    }

    /**
     * Issue #71. The payload used to go to FreeScout's own log as well,
     * whenever its log level was lowered to debug for any reason, outside
     * the window and the retention. Neither switch state may write there.
     */
    public function test_debug_data_never_writes_to_freescouts_own_log()
    {
        Log::shouldReceive('debug')->never();

        config(['metawhatsapp.debug' => false]);
        DebugLog::disable();
        Logger::debugData('[MetaWhatsApp] off', ['payload' => ['from' => '34611000000']]);

        $this->enabled();
        Logger::debugData('[MetaWhatsApp] on', ['payload' => ['from' => '34611000000']]);

        $this->assertTrue(file_exists($this->rotatedLogPath()), 'the module file was not written either');
    }

    /**
     * Issue #71, the other side of the guard that fingerprints every ID in
     * the log lines: for a message the module has no row for, this file is
     * the only place that can still say which message and which contact it
     * was, so it must keep what Meta sent, untouched. The fixture carries
     * every identifier a payload can bring: the message ID, the phone number
     * under `from`, `wa_id` and `recipient_id`, and a WhatsApp ID (BSUID)
     * under `from_user_id`, `contacts[].user_id` and `recipient_user_id`,
     * the last one on a failed status, where Meta sends no `contacts`.
     */
    public function test_the_detailed_log_keeps_the_payload_byte_for_byte()
    {
        $payload = [
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'contacts' => [['wa_id' => '34611000000', 'user_id' => 'ES.13491208655302741918', 'profile' => ['name' => 'Anna', 'username' => 'anna.s']]],
                        'messages' => [
                            ['id' => 'wamid.HBgLMzQ2MTEwMDAwMDAVAgASGBQzQUY1', 'from' => '34611000000', 'type' => 'text', 'text' => ['body' => 'hola']],
                            ['id' => 'wamid.HBgLMzQ2MTEwMDAwMDAVAgASGBQzQUY2', 'from_user_id' => 'ES.13491208655302741918', 'type' => 'text', 'text' => ['body' => 'adéu']],
                        ],
                        'statuses' => [
                            ['id' => 'wamid.HBgLMzQ2MTEwMDAwMDAVAgARGBI0', 'status' => 'failed', 'recipient_id' => '34611000000', 'recipient_user_id' => 'ES.13491208655302741918', 'errors' => [['code' => 131026, 'title' => 'Message undeliverable']]],
                        ],
                    ],
                ]],
            ]],
        ];
        $this->enabled();

        Logger::debugData('[MetaWhatsApp] Inbound webhook payload', ['account_id' => 1, 'payload' => $payload]);

        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $line    = file_get_contents($this->rotatedLogPath());

        // Monolog writes the context as JSON, so the encoded payload sits in
        // the line as a JSON string: decode the context back and compare.
        $this->assertSame(1, preg_match('/Inbound webhook payload (\{.*\}) \[\]$/m', $line, $m), 'the line is not in the expected shape: ' . $line);
        $context = json_decode($m[1], true);
        $this->assertSame($encoded, $context['payload'] ?? null, 'the detailed log changed the payload on its way to the file');
    }

    /**
     * A detailed log the worker cannot write must not turn the caller's path
     * into an exception (code review of #71): it is written on a webhook's
     * 403 path and between an ambiguous send and its result.
     */
    public function test_a_detailed_log_that_cannot_be_written_does_not_throw()
    {
        $this->enabled();
        $path = $this->rotatedLogPath();
        mkdir($path); // a directory where the file should be: the handler cannot open it

        try {
            Log::spy();
            Logger::debugData('[MetaWhatsApp] unwritable', ['payload' => ['from' => '34611000000']]);

            Log::shouldHaveReceived('error')->withArgs(function ($message, $context = []) {
                return strpos($message, 'could not be written') !== false
                    && strpos(json_encode($context), '34611000000') === false;
            });
        } finally {
            rmdir($path);
        }
    }
}
