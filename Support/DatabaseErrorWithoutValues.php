<?php

namespace Modules\MetaWhatsApp\Support;

/**
 * A database error with its values taken out (3.8.0, see DatabaseErrors).
 *
 * Its own class so every door can tell it from any other RuntimeException
 * and rebuild it: an exception's trace keeps the string arguments of every
 * frame it crossed, a phone number among them, and FreeScout prints that
 * trace. Rebuilt at the outermost door, the trace that reaches the log
 * starts there. Never has a previous exception.
 *
 * Also what JobQueue::push() and OutboundRecord::putBack() throw for any
 * failure to queue or release a job, a database one or not (a Redis
 * transport, a serialization error): the default queue is the database
 * and its failure carries the serialized job, so both go out in this
 * shape, rebuilt at the doors like the rest. Their message says what could
 * not be done and keeps a non-database error's own message, so the name
 * of this class is the one thing that overstates it.
 */
final class DatabaseErrorWithoutValues extends \RuntimeException
{
}
