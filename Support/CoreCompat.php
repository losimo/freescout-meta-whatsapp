<?php

namespace Modules\MetaWhatsApp\Support;

use App\Conversation;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;

/**
 * What this module expects from FreeScout, and what it does when it does not
 * get it.
 *
 * FreeScout does not enforce the `freescout_version` key in module.json. The
 * core only checks a required version for paid modules, through the licence
 * data the marketplace returns; a community module dropped into Modules/ is
 * simply loaded. So nothing stops the module from running on a core older
 * than it expects, and without this class the first sign of trouble would be
 * a queue worker dying on an undefined method, which is the quietest possible
 * way to fail.
 *
 * The answer is not to refuse to run. It is to keep working, and to say so
 * where an administrator will read it.
 */
class CoreCompat
{
    /**
     * Where the conversation status API this module uses was introduced.
     * Newer is recommended: 1.8.235, 1.8.236 and 1.8.237 each close security
     * issues in FreeScout itself.
     */
    const MINIMUM_FREESCOUT = '1.8.234';

    /**
     * The parameter with which an installation switches the core's chat
     * e-mail copy off for everybody. Added in the release after 1.8.252,
     * fed by APP_CHAT_CONVERSATION_REPLY_BY_EMAIL and on by default.
     */
    const CORE_CHAT_EMAIL_PARAMETER = 'app.chat_conversation_reply_by_email';

    /**
     * Where the core's addChannel() stopped overwriting a customer's
     * identifier for a channel and started keeping several of them.
     */
    const CORE_ADD_CHANNEL_KEEPS_SEVERAL = '1.8.253';

    public static function coreVersion(): string
    {
        return (string) config('app.version');
    }

    /**
     * checkAppVersion() is itself old enough to be safe to call anywhere:
     * verified present in 1.8.217, well below the floor this class describes.
     */
    public static function isSupportedCore(): bool
    {
        return \Helper::checkAppVersion(self::MINIMUM_FREESCOUT);
    }

    /**
     * Does the conversation currently sit in any of these statuses?
     *
     * From 1.8.234 the core can carry statuses added by other modules through
     * a hook, and `hasStatus()` resolves them to the standard status they
     * behave like. Comparing `status` by hand would file a custom status as
     * "none of the ones I know about" and decide wrongly.
     *
     * The fallback is not a lesser version of that. On a core without
     * `hasStatus()` there is no hook either, so a custom status cannot exist,
     * and a direct comparison is exactly right. Both branches are correct in
     * their own world, which is why this is worth having rather than forcing
     * everyone to upgrade first.
     */
    public static function conversationHasStatus(Conversation $conversation, array $statuses): bool
    {
        if (method_exists($conversation, 'hasStatus')) {
            return $conversation->hasStatus($statuses);
        }

        return in_array((int) $conversation->status, $statuses, true);
    }

    /**
     * Has this installation switched that feature off for everybody?
     *
     * The core gates both halves of it on this parameter: the view that
     * renders the checkbox (`resources/views/conversations/view.blade.php`)
     * and the controller block that reads the submitted field into the
     * thread's meta (`ConversationsController`). With it off there is no
     * checkbox and no meta, so the channel's own E-mail copy switch has
     * nothing left to switch and an administrator who turns it on gets
     * nothing. Reported by MarkoD on issue #57.
     *
     * The reason this is a method and not an inline `config()` call: on
     * 1.8.251 and 1.8.252 the key does not exist, so `config()` answers null,
     * and null is not the same answer as false. Those are the versions where
     * the feature is live and the channel switch is the only thing holding
     * the double send back, so telling an administrator there that the core
     * has it switched off would be false. Hence `has()` before the value,
     * which is also exactly what the core's two gates evaluate.
     *
     * A key that exists holding null counts as off, deliberately: the core's
     * own gate is a plain `config()` truth test, so null closes it there too.
     */
    public static function coreChatEmailCopyDisabled(): bool
    {
        return Config::has(self::CORE_CHAT_EMAIL_PARAMETER)
            && !Config::get(self::CORE_CHAT_EMAIL_PARAMETER);
    }

    /**
     * Does the core's addChannel() keep more than one identifier per customer
     * and channel?
     *
     * The only gate in this class that reads a version number instead of
     * asking the object what it can do, and it has to: the method exists on
     * both sides of the change and only its behaviour moved. Up to 1.8.252 it
     * kept one row per (customer, channel) and overwrote the identifier, so
     * learning a second one lost the first. From 1.8.253 it looks for the
     * exact (customer, channel, channel_id) row, answers null when that row
     * is already there and creates it when it is not, and its own docblock
     * says "A customer can have several channel IDs for the same channel"
     * (app/Customer.php:1642-1667, read on 1.8.253).
     *
     * The change came from asking rather than from waiting: upstream issue
     * #5848 asked whether several identifiers per channel were supported, and
     * the answer was to support them.
     *
     * CustomerMatcher::linkChannel() is the only caller. A test measures what
     * the core running here actually does and compares it against this
     * answer, so a wrong version number fails loudly instead of quietly
     * losing a row.
     */
    public static function addChannelKeepsSeveral(): bool
    {
        return \Helper::checkAppVersion(self::CORE_ADD_CHANNEL_KEEPS_SEVERAL);
    }

    /**
     * Does this core's `conversations` table carry the `channel_id` column?
     *
     * Asked of the database and not of the version number, and that is the
     * difference between this gate and the one above. The column arrives with
     * a migration, so a core whose files are newer than its database is a
     * real state and not a hypothetical one: FreeScout's updater replaces the
     * files first and runs the migrations afterwards, and in between the
     * version reads 1.8.253 while the column is not there. Writing it then is
     * a fatal query on every inbound message, which is the quietest possible
     * way for an upgrade to go wrong.
     *
     * Asked once per process, because the answer costs a query against the
     * database's own catalogue and the inbound path would ask for every
     * message. What the cache costs is a queue worker that started before the
     * migration ran and goes on believing the column is missing: it writes
     * nothing, which is exactly the state of an older core, until the worker
     * restarts. Not quite only that, with more than one worker: the stale one
     * also skips rewrite() and the conversation-walk check, so a number change
     * it handles leaves the old number in a column a fresh worker has been
     * stamping, and that worker then skips the conversation for the new number
     * and opens a second one (whole-release review of 3.2.0; reasoned, not
     * reproduced). A single worker, FreeScout's usual setup, cannot meet it,
     * because nothing else stamps. The core's own after-update command restarts them
     * (`app/Console/Commands/AfterAppUpdate.php`, which calls
     * `queue:restart`), and notes itself that a `queue:work` process can miss
     * that signal.
     *
     * ConversationIdentity is the only caller, and a guard holds that.
     */
    public static function conversationsHaveChannelId(): bool
    {
        static $has = null;

        if ($has === null) {
            $has = Schema::hasColumn('conversations', 'channel_id');
        }

        return $has;
    }

    /**
     * Does this core's `customers` table still carry the `channel_id` column?
     *
     * Up to 1.8.253 the core kept a pair of columns on the customer,
     * `channel` and `channel_id`, as a flag meaning "this customer has rows
     * in customer_channel", and `addChannel()` filled both. FreeScout's
     * `master` drops `channel_id` (freescout-help-desk/freescout@c5874d9, in
     * the migration `2026_11_29_010101_adjust_channel_id_columns`), so from
     * the release that ships it the flag is `channel` alone and holds no
     * identifier. On that core a query that names the column fails, and this
     * module named it in the erasure screen and in the customer merge (#78).
     *
     * Asked of the database for the same reason as the gate above: the
     * updater replaces the files before it runs the migrations, so the
     * version number cannot say which side of the drop a database is on.
     * Asked once per process; a worker that started before the migration
     * goes on believing the column is there, and its next query that names
     * it fails until the worker restarts, which the core's after-update
     * command asks for.
     *
     * CustomerMatcher and PersonalDataErasure are the only files that name
     * the column, and a guard holds that both ask this first.
     */
    public static function customersHaveChannelId(): bool
    {
        static $has = null;

        if ($has === null) {
            $has = Schema::hasColumn('customers', 'channel_id');
        }

        return $has;
    }

    /** What customer_channel.channel_id held up to FreeScout 1.8.253. */
    const CUSTOMER_CHANNEL_ID_FALLBACK = 64;

    /**
     * How many characters customer_channel.channel_id holds on this database.
     *
     * 64 up to FreeScout 1.8.253, 191 from the release after it (#5860,
     * asked for by this module because a WhatsApp BSUID runs to the country
     * code, a period and up to 128 characters, with ENT in between for a
     * parent one; #75). Measured and not read off the version, for the reason
     * above: the updater replaces the files before it runs the migrations.
     * And measured rather than tried, because FreeScout runs MySQL outside
     * strict mode, where a value too long for the column is cut and stored
     * without a word: two identifiers sharing their first 64 characters would
     * then collide on the unique index with a value belonging to neither.
     *
     * When the database will not say, the old width: refusing an identifier
     * that would have fit is logged and costs a link, while storing one that
     * does not fit corrupts it. A real answer is kept for the process; the
     * fallback is not, so one failed query does not leave a worker refusing
     * IDs for the rest of its life (code review of #75). A worker started
     * before the core's migration keeps the old width until it restarts,
     * which the core's after-update command asks for.
     */
    public static function customerChannelIdMax(): int
    {
        static $max = null;

        if ($max === null) {
            $measured = self::columnLength('customer_channel', 'channel_id');
            if ($measured === null) {
                return self::CUSTOMER_CHANNEL_ID_FALLBACK;
            }
            $max = $measured;
        }

        return $max;
    }

    /** A string column's width from the database's own catalogue, or null. */
    protected static function columnLength(string $table, string $column): ?int
    {
        try {
            $connection = \DB::connection();
            $name       = $connection->getTablePrefix() . $table;

            switch ($connection->getDriverName()) {
                case 'mysql':
                    $row = $connection->selectOne(
                        'SELECT CHARACTER_MAXIMUM_LENGTH AS len FROM information_schema.COLUMNS'
                            . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                        [$name, $column]
                    );
                    break;
                case 'pgsql':
                    $row = $connection->selectOne(
                        'SELECT character_maximum_length AS len FROM information_schema.columns'
                            . ' WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?',
                        [$name, $column]
                    );
                    break;
                default:
                    return null;
            }
        } catch (\Throwable $e) {
            return null;
        }

        return $row && $row->len ? (int) $row->len : null;
    }
}
