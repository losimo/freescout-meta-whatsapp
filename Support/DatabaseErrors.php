<?php

namespace Modules\MetaWhatsApp\Support;

use Illuminate\Support\Facades\DB;

/**
 * The module's doors, where a database error loses its values (3.8.0).
 *
 * A QueryException's message is the statement with every binding spliced
 * in, and the module reads and writes by phone number, WhatsApp ID and Meta
 * message ID and stores the customer's text. FreeScout's exception handler
 * writes that message, and the previous exception's, to laravel-*.log; the
 * queue keeps it in failed_jobs. The final review of 3.8.0 found ten such
 * queries and said there were more, so this is applied at the doors and not
 * query by query: a job's handle() and failed() go through run(), every hook
 * the provider registers through hook(), and the routes through the
 * ReportDatabaseErrorsWithoutValues middleware, which uses withoutValues().
 *
 * Only at the outermost door. The catches inside (the duplicate key on
 * meta_whatsapp_messages, the deadlock on the template lock, OutboundFailure's
 * savepoint) still see the QueryException as it came, which is what they
 * read the driver's code from.
 *
 * A door can sit inside another: a hook the core fires while a module job
 * or route is running is a door of its own. What leaves the inner one is
 * already a DatabaseErrorWithoutValues, so a catch between the two doors
 * that looks for a QueryException no longer sees it. The webhook job's
 * duplicate-wamid catch is one: a duplicate key from inside such a hook
 * makes the job retry instead of passing for a duplicate delivery. Today
 * no module hook fired from inside the job runs a query
 * (ConversationCustomerChanged from the placeholder merge has no agent and
 * returns first); Tests/DatabaseErrorBoundaryTest.php pins the rule.
 *
 * What is thrown instead is a DatabaseErrorWithoutValues in JobQueue's
 * shape: where, Logger::describe() (the class, the SQLSTATE and the driver's
 * error number), and the module file and line the query was made from, with
 * no previous exception. Every door rebuilds one it receives, from a door
 * inside it or from the module's own rethrows (OutboundRecord,
 * OutboundFailure, JobQueue), because an exception's trace keeps the string
 * arguments of the frames it crossed, a phone number among them, and
 * FreeScout prints the trace. So the trace that is logged starts at the
 * outermost door, and the message keeps the file and line the module threw
 * it from. While a door is open, hideFrameArguments() keeps every other
 * exception created inside from holding its frames' arguments. A job is retried on it as on any exception.
 * Tests/RegressionGuardsTest.php holds that every door goes through here.
 */
class DatabaseErrors
{
    /**
     * Runs $body and returns what it returns; a database error leaving it
     * is thrown on without its values.
     *
     * @param string   $where what is running, for the message (a job's class)
     * @return mixed
     */
    public static function run(string $where, callable $body)
    {
        $arguments = self::hideFrameArguments();
        try {
            return $body();
        } catch (\Throwable $e) {
            throw self::withoutValues($e, $where);
        } finally {
            self::restoreFrameArguments($arguments);
        }
    }

    /**
     * Turns zend.exception_ignore_args on for as long as a door is open, and
     * returns what it was, for restoreFrameArguments().
     *
     * Any exception created inside the module, database error or not, then
     * keeps its file and line and none of its frames' arguments: a TypeError
     * or a notice in a method that takes the customer's number would
     * otherwise put the number in the trace FreeScout logs. PHP's
     * php.ini-production sets it On since 7.4 and php.ini-development Off;
     * this stack runs with it Off. It only acts on exceptions created while
     * it is on. Before PHP 7.4 the setting does not exist (ini_get() returns
     * false) and this does nothing. A failure to set it must never stop the
     * door, so it is not allowed to throw.
     *
     * @return string|null null when there is nothing to put back
     */
    public static function hideFrameArguments(): ?string
    {
        try {
            $previous = ini_get('zend.exception_ignore_args');
            if ($previous === false) {
                return null;
            }
            ini_set('zend.exception_ignore_args', '1');

            return (string) $previous;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Puts back what hideFrameArguments() found. Nested doors each put back their own. */
    public static function restoreFrameArguments(?string $previous): void
    {
        if ($previous === null) {
            return;
        }
        try {
            ini_set('zend.exception_ignore_args', $previous);
        } catch (\Throwable $e) {
            // Nothing to do: the setting stays on, which hides more, not less.
        }
    }

    /**
     * Whether $e left the transaction the caller is in undone, or one that
     * cannot be trusted, so that going on would write outside it (#116).
     *
     * For code inside a transaction that swallows the error of a write it can
     * do without. A deadlock (MySQL 1213, PostgreSQL 40P01) and a
     * serialization failure (40001) end the whole transaction. A MySQL lock
     * wait timeout (1205) undoes its own statement and the rest stands,
     * unless innodb_rollback_on_timeout is on. The error is the same either
     * way, so the server is asked (measured on MySQL 8.0, 2026-12-29).
     *
     * With no transaction open there is nothing to lose, and it is false.
     */
    public static function undidTransaction(\Throwable $e): bool
    {
        if (DB::transactionLevel() === 0
            || !($e instanceof \Illuminate\Database\QueryException || $e instanceof \PDOException)
        ) {
            return false;
        }

        $info = is_array($e->errorInfo) ? $e->errorInfo : [];

        if (in_array((string) ($info[0] ?? $e->getCode()), ['40001', '40P01'], true)) {
            return true;
        }

        $driverCode = (int) ($info[1] ?? 0);

        return $driverCode === 1213 || ($driverCode === 1205 && self::timeoutUndoesTransaction());
    }

    /**
     * Asked only after a 1205. If it cannot be asked, the transaction is not
     * trusted.
     *
     * Asking has a cost when the answer is yes. Until then PDO believes the
     * transaction is open, and Laravel's rollBack() ends it. The answer of
     * the server tells PDO (from PHP 8) that there is none, and then that
     * rollBack() throws before it lowers Laravel's level, and the queue
     * worker goes on at level 1 with no transaction. So it is given an empty
     * one to roll back.
     */
    private static function timeoutUndoesTransaction(): bool
    {
        try {
            $undoes = (bool) DB::selectOne('select @@innodb_rollback_on_timeout as undoes')->undoes;
            $pdo    = DB::connection()->getPdo();
            if (!$pdo->inTransaction()) {
                // Do not remove: it looks idle, and it is what Laravel's
                // rollBack() ends. Without it PDO has no transaction, that
                // rollBack() throws, and the worker stays at level 1.
                $pdo->beginTransaction();
                $undoes = true;
            }

            return $undoes;
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * $listener as a hook body that goes through run(). For a filter, the
     * value it returns is handed back.
     */
    public static function hook(string $name, callable $listener): \Closure
    {
        return function (...$arguments) use ($name, $listener) {
            return self::run('the ' . $name . ' hook', function () use ($listener, $arguments) {
                return $listener(...$arguments);
            });
        };
    }

    /**
     * $e itself, unless it or an exception it carries as previous is a
     * database error or a DatabaseErrorWithoutValues: then a new
     * DatabaseErrorWithoutValues, so the whole chain is replaced (a
     * wrapper's message may quote the database's) and the trace starts here.
     */
    public static function withoutValues(\Throwable $e, string $where): \Throwable
    {
        for ($link = $e; $link; $link = $link->getPrevious()) {
            if ($link instanceof DatabaseErrorWithoutValues) {
                // One the module threw itself (OutboundRecord, OutboundFailure,
                // JobQueue) says where; one rebuilt here already said it.
                $thrownAt = $link->getFile() === __FILE__ ? '' : self::moduleLine($link->getFile(), $link->getLine());

                return new DatabaseErrorWithoutValues(
                    $link->getMessage() . $thrownAt . ($link === $e ? '' : ' (wrapped in ' . get_class($e) . ')')
                );
            }
            if ($link instanceof \Illuminate\Database\QueryException || $link instanceof \PDOException) {
                return new DatabaseErrorWithoutValues(
                    '[MetaWhatsApp] Database error in ' . $where . ': '
                    . ($link === $e ? '' : get_class($e) . ' from ')
                    . Logger::describe($link)
                    . self::origin($link)
                );
            }
        }

        return $e;
    }

    /** " at Jobs/X.php:123": the first frame in the module's own code, without arguments. */
    private static function origin(\Throwable $e): string
    {
        foreach ($e->getTrace() as $frame) {
            $at = self::moduleLine($frame['file'] ?? '', $frame['line'] ?? 0);
            if ($at !== '') {
                return $at;
            }
        }

        return '';
    }

    /** " at Support/X.php:12" for a file of the module's own code, or ''. */
    private static function moduleLine(string $file, int $line): string
    {
        $root = dirname(__DIR__) . DIRECTORY_SEPARATOR;
        if (strpos($file, $root) !== 0 || strpos($file, $root . 'vendor' . DIRECTORY_SEPARATOR) === 0) {
            return '';
        }

        return ' at ' . substr($file, strlen($root)) . ':' . $line;
    }
}
