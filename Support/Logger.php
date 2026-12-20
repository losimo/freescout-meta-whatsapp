<?php

namespace Modules\MetaWhatsApp\Support;

use Illuminate\Support\Facades\Log;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Logger as Monolog;

class Logger
{
    /**
     * An exception for a log line, without what a database error carries.
     *
     * A query exception's message includes the statement's bindings, and
     * the module's inserts carry phone numbers, message IDs and text: a
     * duplicate row in meta_whatsapp_messages logged both (whole-release
     * review of 3.3.0). Its class, its code (the SQLSTATE) and the
     * driver's own error number say what went wrong without them: the
     * number only, because the driver's message beside it can quote the
     * value ("Duplicate entry '+34...' for key"). Any other exception keeps
     * its message, which is the module's own text or the transport's.
     */
    public static function describe(\Throwable $e): string
    {
        if ($e instanceof \Illuminate\Database\QueryException || $e instanceof \PDOException) {
            $parts      = ['code ' . $e->getCode()];
            $driverCode = $e->errorInfo[1] ?? null;
            if (is_int($driverCode) || (is_string($driverCode) && ctype_digit($driverCode))) {
                $parts[] = 'driver code ' . (int) $driverCode;
            }
            // Laravel's queue worker stops on a lost database connection by
            // reading the message (DetectsLostConnections), and a worker left
            // running on a dead connection fails every job after. The phrase
            // it looks for is kept, in a fixed form that carries no value.
            if (self::lostConnection($e)) {
                $parts[] = 'Lost connection';
            }

            return get_class($e) . ' (' . implode(', ', $parts) . ')';
        }

        return $e->getMessage();
    }

    /** Laravel's own test for a lost connection, the one the queue worker uses. */
    private static function lostConnection(\Exception $e): bool
    {
        static $detector = null;
        if ($detector === null) {
            $detector = new class {
                use \Illuminate\Database\DetectsLostConnections;

                public function lost(\Exception $e): bool
                {
                    return $this->causedByLostConnection($e);
                }
            };
        }

        return $detector->lost($e);
    }

    /**
     * Debug-log structured data (webhook payloads, API requests/responses).
     *
     * Array values in $context are JSON-encoded before logging: Monolog's
     * normalizer has a max depth of 9, and WhatsApp webhook payloads nest
     * past that, so logging them as raw arrays silently truncates every
     * value below the limit to "Over 9 levels deep, aborting normalization".
     *
     * Written only while detailed logging is on (see DebugLog), to a
     * module-only file at debug level, independent of the app-wide log level.
     * It used to be written to FreeScout's own log as well, a line left over
     * from before this file existed: an administrator who lowered the app's
     * log level for an unrelated reason got every WhatsApp payload there,
     * outside the window and the retention, warned about nowhere (#71).
     *
     * This is the one place in the module that writes Meta's identifiers as
     * they came: message IDs, which carry the phone number, phone numbers,
     * and WhatsApp IDs (BSUIDs). Every other log line writes a fingerprint
     * instead, and a guard in Tests/RegressionGuardsTest.php holds that.
     * The exception is deliberate. For a message the module has no row for
     * (a group message, one without a readable sender, a failed status for
     * a message sent elsewhere), this file is the last place that can say
     * which message and which contact it was, and a fingerprint would be a
     * dead end with no row to match it against. Its protection is the window
     * and the retention an administrator chose, and the help text and the
     * erasure receipt that warn about it, not redaction.
     * Tests/LoggerTest.php holds that the payload comes out unchanged.
     */
    public static function debugData(string $message, array $context): void
    {
        foreach ($context as $key => $value) {
            if (is_array($value)) {
                $context[$key] = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
        }

        if (DebugLog::isEnabled()) {
            // Rotated daily (issue #10 follow-up), the same pattern as
            // Laravel's 'daily' channel: metawhatsapp-debug-YYYY-MM-DD.log.
            // The administrator chooses the retention from the panel,
            // because it is their server and their data.
            //
            // A write that fails must not change what the caller does: this
            // is called on the 403 path of a switched-off channel, before a
            // job's inactive-channel return and between an ambiguous send and
            // its result, and a file the worker cannot open (storage/logs
            // left owned by root) would turn each into an exception (code
            // review of #71). The failure is said in FreeScout's log, without
            // the context, which is what must not go there.
            try {
                $logger = new Monolog('metawhatsapp');
                $logger->pushHandler(new RotatingFileHandler(
                    storage_path('logs/metawhatsapp-debug.log'),
                    DebugLog::retentionDays(),
                    Monolog::DEBUG
                ));
                $logger->debug($message, $context);
            } catch (\Throwable $e) {
                Log::error('[MetaWhatsApp] The detailed log could not be written: ' . get_class($e), [
                    'line' => $message,
                ]);
            }
        }
    }
}
