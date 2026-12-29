<?php

namespace Modules\MetaWhatsApp\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;

/**
 * Single place where an outbound delivery failure is logged and its error
 * code persisted, whichever channel reported it (issue #25).
 *
 * Meta returns Cloud API errors "either synchronously as a Graph API
 * response, asynchronously via Webhook, or sometimes through both", and
 * the documented channel is not reliable: 131047 is listed as synchronous
 * yet arrives over the webhook in practice. Keeping the semantics here
 * means neither channel can silently drift from the other.
 *
 * This class deliberately does not decide what to do with the account.
 * Deactivating on a synchronous 190 stays with the caller that saw the
 * rejected call, because an asynchronous 190 attached to a delivery
 * status is weaker evidence and must not deactivate anything.
 */
class DeliveryFailure
{
    /** Reported in the Graph API response to our own call. */
    const SOURCE_SYNC = 'sync';

    /** Reported later through the statuses webhook. */
    const SOURCE_ASYNC = 'async';

    /** What failed to arrive, so the log line still says it plainly. */
    const SUBJECT_MESSAGE  = 'message';
    const SUBJECT_MEDIA    = 'media';
    const SUBJECT_TEMPLATE = 'template';

    /** Customer service window closed; free-form messages are rejected. */
    const CODE_WINDOW_EXPIRED = '131047';

    /** Access token expired or revoked. */
    const CODE_INVALID_TOKEN = '190';

    /**
     * Logs a delivery failure at error level and, when a message row is
     * given, persists the error code on it.
     *
     * Callers own de-duplication: this always logs. The asynchronous path
     * guards the whole sequence with failure_noted_at before calling.
     *
     * Also where the administrator hears about it (#67): every code that is
     * not about one recipient goes to the error record, whichever way it
     * arrived, so the two paths cannot disagree about who is told.
     *
     * The order is deliberate (#102): the stored code is read first and
     * written last. The line goes out before the error record because the
     * record reads the database for the conversation number, and the code is
     * stored after both because the stored code only feeds the health panel
     * and the next comparison: a write that fails there must not cost the
     * failure line, the record, or the agent's note the caller writes next.
     *
     * @param string|null $title Meta's title for the code, the only text of
     *                           Meta's the error record keeps
     */
    public static function record(
        WhatsAppAccount $account,
        string $source,
        string $subject,
        ?string $errorCode,
        ?string $errorMessage = null,
        array $context = [],
        ?WhatsAppMessage $record = null,
        ?string $title = null
    ): void {
        $errorCode = (string) $errorCode;
        $previous  = $record ? (string) $record->error_code : '';

        // Meta told us two different things about the same message: the
        // earlier code rides on this line, which is at error and so readable
        // on every installation, instead of a line of its own (#102).
        $changed = $errorCode !== '' && $previous !== '' && $previous !== $errorCode;

        // Read from the row when the caller did not say, so the line always
        // leads to the conversation, and to the message by its fingerprint,
        // never by Meta's raw ID (#71). The caller's context wins over these
        // defaults and the base keys win over both: array_merge, because a
        // '+' union would silently drop any key the base already holds, and
        // nulls are kept, because "conversation_id: null" is precisely the
        // diagnostic worth having.
        $fromRow = $record ? [
            'conversation_id'     => $record->conversation_id,
            'message_fingerprint' => WhatsAppMessage::erasedWamid((string) $record->wamid),
        ] : [];

        Log::error(self::message($subject, $errorCode), array_merge($fromRow, $context, [
            'account_id' => $account->id,
            'source'     => $source,
            'error_code' => $errorCode !== '' ? $errorCode : null,
            'error'      => $errorMessage,
        ], $changed ? ['previous_code' => $previous] : []));

        ErrorRecord::recordUnlessOneRecipient(
            $account,
            $source === self::SOURCE_SYNC ? ErrorRecord::SOURCE_SEND : ErrorRecord::SOURCE_STATUS,
            $errorCode,
            $title,
            self::conversationOf($context, $record)
        );

        if ($record && $errorCode !== '' && $previous !== $errorCode) {
            self::persistErrorCode($record, $errorCode, $account, $source);
        }
    }

    /** The conversation an error showed up in, from whatever the caller had. */
    protected static function conversationOf(array $context, ?WhatsAppMessage $record): ?int
    {
        if ($record && $record->conversation_id) {
            return (int) $record->conversation_id;
        }

        if (!empty($context['conversation_id'])) {
            return (int) $context['conversation_id'];
        }

        if (!empty($context['thread_id'])) {
            $conversationId = \App\Thread::where('id', $context['thread_id'])->value('conversation_id');

            return $conversationId ? (int) $conversationId : null;
        }

        return null;
    }

    public static function isWindowExpired(?string $errorCode): bool
    {
        return (string) $errorCode === self::CODE_WINDOW_EXPIRED;
    }

    public static function isInvalidToken(?string $errorCode): bool
    {
        return (string) $errorCode === self::CODE_INVALID_TOKEN;
    }

    /**
     * Pulls the most useful error text out of a Meta status payload. Meta
     * puts the actionable wording in error_data.details and only a short
     * label in title, so details wins when both are present.
     */
    public static function errorTextFrom(array $error): ?string
    {
        foreach (['details', 'message', 'title'] as $key) {
            $value = $key === 'details'
                ? ($error['error_data']['details'] ?? null)
                : ($error[$key] ?? null);

            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    /**
     * Stores the new code on the row. The caller has already checked that
     * it is not empty, so a later status without errors never erases the
     * reason a message failed, and that it differs from the stored one.
     *
     * Through its own update query and not $record->save(): if the write
     * fails, error_code must not stay dirty on $record, or a later save of
     * the row would try it again and fail again (#102).
     *
     * In a transaction of its own, for the asynchronous path, which calls
     * this inside one (#116): PostgreSQL refuses every query after a failed
     * one until the transaction it happened in is rolled back, and the
     * agent's note comes next.
     *
     * A database error here is logged once and not rethrown. Rethrowing
     * would repeat the failure line and the error record on every retry and
     * still never reach the note. The exception is an error that undid the
     * caller's transaction, the mark that says the failure is noted with it:
     * the note would be written without its mark, and again by the retry
     * (#116). Anything else is a programming error and goes on up.
     */
    protected static function persistErrorCode(
        WhatsAppMessage $record,
        string $errorCode,
        WhatsAppAccount $account,
        string $source
    ): void {
        $code = substr($errorCode, 0, 20);

        try {
            DB::transaction(function () use ($record, $code) {
                WhatsAppMessage::where('id', $record->id)->update(['error_code' => $code]);
            });
        } catch (\Illuminate\Database\QueryException | \PDOException $e) {
            if (DatabaseErrors::undidTransaction($e)) {
                throw $e;
            }

            Log::error('[MetaWhatsApp] Delivery failure: could not store the error code on the message', [
                'account_id'      => $account->id,
                'source'          => $source,
                'row_id'          => $record->id,
                'conversation_id' => $record->conversation_id,
                'error_code'      => $code,
                'error'           => Logger::describe($e),
            ]);

            return;
        }

        // The row now holds the code; the model says so too, without a dirty
        // attribute for the next save to write again.
        $record->error_code = $code;
        $record->syncOriginalAttribute('error_code');
    }

    /**
     * Log message identifying the failure class and what failed to arrive,
     * so the reason is legible in laravel-*.log without cross-referencing
     * the code table or the context keys.
     */
    protected static function message(string $subject, string $errorCode): string
    {
        if (self::isWindowExpired($errorCode)) {
            return '[MetaWhatsApp] Outside the 24h window (131047): ' . $subject . ' not delivered';
        }

        if (self::isInvalidToken($errorCode)) {
            return '[MetaWhatsApp] Access token rejected by Meta (190)';
        }

        return '[MetaWhatsApp] Meta reported a delivery failure sending ' . $subject;
    }
}
