<?php

namespace Modules\MetaWhatsApp\Support;

/**
 * The language every note and every text the webhook stores is written in:
 * the installation's, whoever is reading and whatever the worker was left in
 * (#90, MarkoD's design).
 *
 * Two things made it otherwise. The core's SendNotificationToUsers sets the
 * worker's locale to each recipient's and never restores it
 * (app/Jobs/SendNotificationToUsers.php:164, reported upstream as #5875), so
 * the next job on the same worker wrote in the last recipient's language.
 * And CustomerChange runs in the agent's request, in that agent's language.
 *
 * The installation's language is \Helper::getRealAppLocale(), which reads
 * `config('app.real_locale')`. Not `app()->getLocale()` and not
 * `config('app.locale')`: Laravel's setLocale() overwrites both, which is
 * why the core keeps the real one apart.
 *
 * The whole text is built inside, replacements included, because some parts
 * are translated before they reach the writer (MetaErrorCodes::noteAdvice(),
 * the prefix of a failed delivery). Wrapping only the write would be too late.
 * A guard in RegressionGuardsTest fails if a note writer translates outside.
 *
 * Screen texts (banner, picker, panel, flashes) do not go through here: one
 * person reads them, and they follow that person's language.
 */
final class NoteLanguage
{
    /** Builds a text in the installation's language and restores the previous one. */
    public static function build(callable $build): string
    {
        $previous = app()->getLocale();
        app()->setLocale(\Helper::getRealAppLocale() ?: $previous);

        try {
            return $build();
        } finally {
            app()->setLocale($previous);
        }
    }
}
