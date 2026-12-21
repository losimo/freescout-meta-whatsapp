<?php

namespace Modules\MetaWhatsApp\Support;

/**
 * Which Meta errors concern one recipient, which pass on their own, and what
 * the agent is told to do about each (#67).
 *
 * Settled with MarkoD on #67: one default and two short lists, not a table
 * of every code and not ranges. Where an error arrives decides whether it
 * belongs to a conversation; its code only decides who else is told.
 *
 * - **The default, for every code not on list 1, including one nobody has
 *   seen yet:** account-wide. The agent gets a note and the administrator a
 *   record in the `metawhatsapp_errors` log. A wrong or missing entry
 *   therefore makes an administrator see something they did not need to,
 *   and never hides an account-wide fault from them.
 * - **List 1, one recipient only:** the note, and nothing for the
 *   administrator, who could not fix it anyway.
 * - **List 2, temporary:** the note says to send it again later. Still
 *   account-wide unless the code is also on list 1.
 *
 * Every listed code is in Meta's error code reference as archived on
 * 2026-11-26 (`docs/referencia/meta-whatsapp-docs-2026-11-26/
 * support_error-codes.md` in the development repository), and a test checks
 * that against the file when it is given one. That page is not a promise
 * that the list is complete: Meta adds codes, which is what the default is
 * for. 131066, from March 2027, is not on a list on purpose: only an
 * administrator can raise template quality or a price.
 */
class MetaErrorCodes
{
    /** Send a template instead. */
    const ADVICE_TEMPLATE = 'template';

    /** Send it again later, as a new message. */
    const ADVICE_LATER = 'later';

    /** Check the file, then send it again. */
    const ADVICE_CHECK_FILE = 'check_file';

    /** Sending it again will not help. */
    const ADVICE_NO_HELP = 'no_help';

    /** Do not send it again until an administrator has fixed the cause. */
    const ADVICE_ADMIN = 'admin';

    /** The template may have changed since it was offered: send it from the list as it is now (#83). */
    const ADVICE_TEMPLATE_CHANGED = 'template_changed';

    /**
     * The message can't go to a customer known only by their WhatsApp ID (#75).
     * Meta documents 131062 as "Business-scoped User ID (BSUID) recipients are
     * not supported for this message" in
     * docs/referencia/meta-whatsapp-docs-2026-11-22/business-scoped-user-ids.md:710-711
     * (development repository), not in its error code reference.
     */
    const ADVICE_BSUID_UNSUPPORTED = 'bsuid_unsupported';

    /**
     * Codes with their own advice that are still account-wide: the agent
     * reads the advice and the administrator gets the record too, because the
     * same code can come from the banner or from our own reading of the
     * templates (#83). Never counted by isOneRecipient().
     */
    const OWN_ADVICE = [
        '132000' => self::ADVICE_TEMPLATE_CHANGED,
        '132001' => self::ADVICE_TEMPLATE_CHANGED,
        '132012' => self::ADVICE_TEMPLATE_CHANGED,
        '132015' => self::ADVICE_TEMPLATE_CHANGED,
        '132016' => self::ADVICE_TEMPLATE_CHANGED,
        // Account-wide on purpose: only a banner template an administrator set up can cause it.
        '131062' => self::ADVICE_BSUID_UNSUPPORTED,
    ];

    /** List 1: one recipient only, with what the agent reads. */
    const ONE_RECIPIENT = [
        '131047' => self::ADVICE_TEMPLATE,
        '131056' => self::ADVICE_LATER,
        '131053' => self::ADVICE_CHECK_FILE,
        '131026' => self::ADVICE_NO_HELP,
        '131049' => self::ADVICE_NO_HELP,
        '131050' => self::ADVICE_NO_HELP,
        '131021' => self::ADVICE_NO_HELP,
        '130472' => self::ADVICE_NO_HELP,
    ];

    /** List 2: temporary, so the agent is told to send it again later. */
    const TEMPORARY = ['130429', '4', '80007', '131056', '131057', '1', '2', '131000', '131016'];

    /** Longer than this, a "title" is a sentence and is not kept. */
    const TITLE_MAX = 100;

    /** Is this error about one recipient only, so the administrator is not told? */
    public static function isOneRecipient(?string $code): bool
    {
        return isset(self::ONE_RECIPIENT[(string) $code]);
    }

    /** Is the code on either list? An unknown code is recorded as such. */
    public static function isKnown(?string $code): bool
    {
        return self::isOneRecipient($code) || isset(self::OWN_ADVICE[(string) $code]) || in_array((string) $code, self::TEMPORARY, true);
    }

    /** What the agent is told to do, one of the ADVICE_ constants. */
    public static function advice(?string $code): string
    {
        $code = (string) $code;

        if (isset(self::ONE_RECIPIENT[$code])) {
            return self::ONE_RECIPIENT[$code];
        }

        if (isset(self::OWN_ADVICE[$code])) {
            return self::OWN_ADVICE[$code];
        }

        return in_array($code, self::TEMPORARY, true) ? self::ADVICE_LATER : self::ADVICE_ADMIN;
    }

    /**
     * What kind of problem an unlisted code is, by Meta's own ranges, for the
     * wording only and never for who is told: 132xxx codes are about
     * templates, 133xxx about the number and its registration, and codes 3,
     * 10 and 200 to 299 about permissions: Meta describes them as a capability
     * or permissions issue, or a permission not granted or removed, which a
     * system user without the app or the account causes (#118;
     * docs/referencia/meta-whatsapp-docs-2026-11-26/support_error-codes.md:77-81,
     * copy of 2026-11-26; both accounts are needed, access-tokens.md:28-35,
     * copy of 2026-11-22).
     */
    public static function area(?string $code): ?string
    {
        $code = (string) $code;

        if (preg_match('/^132\d{3}$/', $code)) {
            return 'template';
        }

        if (preg_match('/^133\d{3}$/', $code)) {
            return 'number';
        }

        if (in_array($code, ['3', '10'], true) || preg_match('/^2\d{2}$/', $code)) {
            return 'permission';
        }

        return null;
    }

    /**
     * Meta's title out of a Graph error message, which is the code and the
     * title together: "(#130429) Rate limit hit" (support_error-codes.md:50).
     */
    public static function titleFrom(?string $message): ?string
    {
        // Only a message in that shape is a title. Others are sentences Meta
        // writes as it likes, a token error with two dates in it, say, and
        // the error record keeps no free text (code review of #67).
        if (!preg_match('/^\(#\d+\)\s*(.+)$/s', trim((string) $message), $m)) {
            return null;
        }

        $title = trim($m[1]);

        return $title !== '' && mb_strlen($title) <= self::TITLE_MAX ? $title : null;
    }

    /**
     * The sentences a note adds after saying what failed: what kind of
     * problem it is, what Meta said about it, and what to do. Meta's own
     * words go in because the agent cannot read the server log (#67).
     */
    public static function noteAdvice(?string $code, ?string $details): string
    {
        $sentences = [];

        $area = self::isOneRecipient($code) ? null : self::area($code);
        if ($area) {
            $sentences[] = __('metawhatsapp::metawhatsapp.meta_error_area_' . $area);
        }

        // Meta's words go into a placeholder of the note's own sentence, and
        // Laravel replaces placeholders one after the other, so a ":error"
        // inside them would be replaced too (code review of #67). A space
        // after the colon keeps the text readable and out of reach.
        $details = preg_replace('/:(?=(?:error|advice|details))/i', ': ', trim((string) $details));
        if ($details !== '') {
            $sentences[] = __('metawhatsapp::metawhatsapp.meta_error_details', ['details' => $details]);
        }

        $sentences[] = __('metawhatsapp::metawhatsapp.meta_error_advice_' . self::advice($code));

        return implode(' ', $sentences);
    }
}
