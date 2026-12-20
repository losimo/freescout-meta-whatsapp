<?php

namespace Modules\MetaWhatsApp\Support;

class JobQueue
{
    /**
     * Queues a job, and when that fails throws on without the job.
     *
     * The default queue is the database one, and a failed insert into `jobs`
     * (the database gone, a lock timeout) is a QueryException whose message
     * is the statement with its bindings: the serialized job, with the
     * customer's number in it, or for the webhook the whole Meta payload.
     * FreeScout's exception handler writes that message to laravel-*.log.
     * What is thrown instead names what could not be queued and carries the
     * exception's class and code (Logger::describe()), with no previous
     * exception, whose message the handler would print as well: the shape
     * OutboundFailure uses for its own inserts. Whoever called still gets an
     * exception, so nothing else changes: Meta still gets a 5xx and retries,
     * and a reply hook still fails its job.
     *
     * dispatch() queues when its PendingDispatch is destroyed, at the end of
     * the statement inside $dispatch, so the failure is thrown in the try
     * below. $dispatch must not return the PendingDispatch.
     *
     * @param string   $what     what could not be queued, for the message ("a reply")
     * @param callable $dispatch one statement that dispatches the job
     */
    public static function push(string $what, callable $dispatch): void
    {
        try {
            $dispatch();
        } catch (\Throwable $e) {
            throw new DatabaseErrorWithoutValues('[MetaWhatsApp] Could not queue ' . $what . ': ' . Logger::describe($e));
        }
    }
}
