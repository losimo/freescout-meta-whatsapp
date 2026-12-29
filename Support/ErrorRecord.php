<?php

namespace Modules\MetaWhatsApp\Support;

use App\Conversation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;

/**
 * The administrator's record of Meta errors, in FreeScout's activity log
 * under `metawhatsapp_errors` (#67).
 *
 * Written for every error the agent cannot fix on their own: the default
 * for any code not on MetaErrorCodes' list 1, an error that belongs to no
 * conversation (#62's `value.errors`, #65's failure for a message we have no
 * row for), and an account event rated as an error. Listed under Settings »
 * Alerts, so an administrator can be e-mailed about it without reading the
 * server log.
 *
 * Its own switch, on by default, and not `metawhatsapp.account_events`:
 * that one shipped off by default in 3.0.0, and an administrator who left it
 * off decided something this must not override (#67, open 2).
 *
 * What a record holds is the code and Meta's title, never Meta's details or
 * message: they are free text Meta can rewrite, and the alert e-mail prints
 * the properties as they are (MarkoD on #67 and #62). No message ID, no
 * number, no name: the source, the channel's name, the conversation number
 * and whether the code is on a list. The error-level log line keeps the
 * details.
 */
class ErrorRecord
{
    const LOG_NAME       = 'metawhatsapp_errors';
    const OPTION_ENABLED = 'metawhatsapp.errors';

    /** Meta refused a send in its answer to it. */
    const SOURCE_SEND = 'send';

    /** Meta reported a send as failed in a status webhook. */
    const SOURCE_STATUS = 'status';

    /** Meta reported an error for the channel, with no message (`value.errors`). */
    const SOURCE_WEBHOOK = 'webhook';

    /** An account event this module rates as an error. */
    const SOURCE_ACCOUNT = 'account';

    /** A customer's message that could not be filed (#75). */
    const SOURCE_INBOUND = 'inbound';

    /** A signed delivery that matched no channel's app secret (#58). */
    const SOURCE_SIGNATURE = 'signature';

    /** A webhook the queue stopped retrying (#116). */
    const SOURCE_GAVE_UP = 'gave_up';

    const DESCRIPTIONS = [
        self::SOURCE_SEND    => 'Meta refused an outbound message',
        self::SOURCE_STATUS  => 'Meta reported an outbound message as failed',
        self::SOURCE_WEBHOOK => 'Meta reported an error for the channel',
        self::SOURCE_ACCOUNT => 'Meta reported a problem with the account',
        self::SOURCE_INBOUND => 'A customer\'s message was lost: update FreeScout, which fixes only the messages after it',
        self::SOURCE_SIGNATURE => 'A delivery from Meta was refused: its signature matches no channel\'s app secret. Check the app secret, or add the other app\'s if the WhatsApp account is shared with one',
        self::SOURCE_GAVE_UP => 'A webhook from Meta could not be processed after several attempts: a customer\'s message or the note of a delivery failure may be missing. The application log says why',
    ];

    /**
     * The account events already recorded in the delivery being routed, or
     * null outside one. An event about the WABA is applied to every channel
     * that shares it, and the administrator needs it once, not once per
     * channel in the same alert e-mail (code review of #67).
     */
    protected static $routed = null;

    /** Runs $route with account events recorded once each. */
    public static function once(callable $route): void
    {
        $outer         = self::$routed;
        self::$routed  = [];

        try {
            $route();
        } finally {
            self::$routed = $outer;
        }
    }

    public static function isEnabled(): bool
    {
        // Read without Option's static cache, for the reason AccountEventLog
        // gives: this is read from queue workers that live for days.
        return (bool) \Option::get(self::OPTION_ENABLED, '1', true, false);
    }

    public static function setEnabled(bool $enabled): void
    {
        \Option::set(self::OPTION_ENABLED, $enabled ? '1' : '');
    }

    /**
     * One error. The code and title only, whatever the caller has.
     *
     * @param int|null $conversationId the conversation the error showed up
     *                                 in, recorded by its number
     */
    public static function record(
        WhatsAppAccount $account,
        string $source,
        ?string $code,
        ?string $title,
        ?int $conversationId = null
    ): void {
        $code  = trim((string) $code);
        $title = trim((string) $title);

        self::write($account, $source, [
            'code'         => $code !== '' ? $code : null,
            'title'        => $title !== '' ? mb_substr($title, 0, 191) : null,
            'conversation' => self::conversationNumber($conversationId),
            'known'        => MetaErrorCodes::isKnown($code),
        ]);
    }

    /**
     * A Meta error that showed up in a conversation: recorded unless its code
     * is about one recipient only, which is the whole of #67's routing rule.
     * Every path that has a Meta error code comes through here, so none of
     * them can apply the rule differently.
     */
    public static function recordUnlessOneRecipient(
        WhatsAppAccount $account,
        string $source,
        ?string $code,
        ?string $title,
        ?int $conversationId = null
    ): void {
        if (MetaErrorCodes::isOneRecipient($code)) {
            return;
        }

        self::record($account, $source, $code, $title, $conversationId);
    }

    /**
     * A customer wrote and the message could not be filed: they are known
     * only by a WhatsApp ID longer than this FreeScout's
     * customer_channel.channel_id holds (#75). Written whatever the code
     * list says, since there is no conversation and no agent to tell.
     *
     * The record says the message is lost and that updating FreeScout fixes
     * only the ones after it (MarkoD on #75). It does not say who wrote: that
     * would put an identifier in a log the erasure screen cannot reach and
     * that may leave by e-mail. The cost is that nobody can tell that person
     * their message was not read, and the switch's help text says so.
     */
    public static function recordUnfiledMessage(WhatsAppAccount $account, int $columnLength): void
    {
        self::write($account, self::SOURCE_INBOUND, [
            'reason'        => 'identifier_too_long',
            'column_length' => $columnLength,
        ]);
    }

    /**
     * A delivery signed with a secret no active channel holds (#58): an app
     * secret changed at Meta and not here, or a WhatsApp account shared with
     * another app. The caller limits it to once an hour per channel.
     */
    public static function recordSignatureMismatch(WhatsAppAccount $account, int $channelsTried = 1): void
    {
        // The channel named is the first of those tried; channels_tried says
        // when there were more, so nobody re-enters one secret that was fine
        // (DeepSeek on lot 4).
        self::write($account, self::SOURCE_SIGNATURE, [
            'reason'         => 'signature_matches_no_channel',
            'channels_tried' => $channelsTried,
        ]);
    }

    /**
     * A webhook the queue gave up on (#116). What the failed attempts wrote
     * was undone with them, the record of a delivery failure included, so
     * without this only the application log would know. Who it was about is
     * left out, the conversation's number too: how many failed messages
     * nobody was told about, and Meta's code for them, and no more.
     *
     * @param string[] $codes Meta's code of each failed message without a note
     */
    public static function recordGivingUp(WhatsAppAccount $account, array $codes): void
    {
        // Meta's codes are short numbers. Anything else is not repeated here.
        $clean = array_filter(array_unique($codes), function ($code) {
            return (bool) preg_match('/^\d{1,7}$/', $code);
        });

        self::write($account, self::SOURCE_GAVE_UP, [
            'undelivered' => count($codes),
            'code'        => $clean ? implode(', ', $clean) : null,
        ]);
    }

    /**
     * An account event rated as an error, with the fields its family
     * declares in AccountEventLog::ALLOWED_DETAILS and nothing else: values
     * Meta documents as enumerations, no free text (#66).
     */
    public static function recordAccountEvent(WhatsAppAccount $account, string $eventType, array $details): void
    {
        $allowed = AccountEventLog::ALLOWED_DETAILS[$eventType] ?? [];

        $kept = array_intersect_key($details, array_flip($allowed));

        if (self::$routed !== null) {
            $key = $eventType . json_encode($kept);
            if (isset(self::$routed[$key])) {
                return;
            }
            self::$routed[$key] = true;
        }

        // `family` and not `event`: account_update declares a detail called
        // event, which says what happened, and must not be overwritten.
        self::write($account, self::SOURCE_ACCOUNT, ['family' => $eventType] + $kept);
    }

    protected static function write(WhatsAppAccount $account, string $source, array $properties): void
    {
        if (!self::isEnabled()) {
            return;
        }

        try {
            // In a transaction of its own (#116): the caller may be in one,
            // and PostgreSQL would refuse all that follows a failed query,
            // the agent's note included, although the error is caught here.
            DB::transaction(function () use ($account, $source, $properties) {
                activity()
                    ->withProperties(['source' => $source, 'channel' => $account->name] + $properties)
                    ->useLog(self::LOG_NAME)
                    ->log(self::DESCRIPTIONS[$source] ?? self::DESCRIPTIONS[self::SOURCE_WEBHOOK]);
            });
        } catch (\Throwable $e) {
            // Unless the caller's transaction went with it: what it had
            // written is gone, and it must not go on as if it were there.
            if (DatabaseErrors::undidTransaction($e)) {
                throw $e;
            }

            // The record reports something that already happened, so failing
            // to write it must not undo the note or the send's outcome.
            Log::error('[MetaWhatsApp] Could not write the error record', [
                'account_id' => $account->id,
                'source'     => $source,
                'error'      => get_class($e),
            ]);
        }
    }

    protected static function conversationNumber(?int $conversationId): ?int
    {
        if (!$conversationId) {
            return null;
        }

        // Through the model and not the column: the number an agent sees is
        // what the model answers, which the column alone does not always hold.
        $conversation = Conversation::find($conversationId);

        return $conversation && $conversation->number !== null ? (int) $conversation->number : null;
    }
}
