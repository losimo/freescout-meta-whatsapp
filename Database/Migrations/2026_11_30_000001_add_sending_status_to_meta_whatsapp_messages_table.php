<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Issue #77: an outbound row is written before the send, as `sending`, and
 * settled once Meta answers.
 *
 * `status` is an ENUM, and MySQL outside strict mode stores a value the list
 * does not have as an empty string without a word, so the new status has to
 * be in the column before any code writes it. Laravel 5.5's schema builder
 * cannot change that list of values, hence the raw statements. On PostgreSQL the
 * same builder made a text column with a CHECK constraint named after it.
 */
class AddSendingStatusToMetaWhatsappMessagesTable extends Migration
{
    const WITH    = "'received','sent','delivered','read','failed','sending'";
    const WITHOUT = "'received','sent','delivered','read','failed'";

    public function up()
    {
        $this->setAllowed(self::WITH);
    }

    public function down()
    {
        // A send nobody could confirm is the closest thing the old list has
        // to a word for it; leaving the value would empty it on MySQL.
        DB::table('meta_whatsapp_messages')->where('status', 'sending')->update(['status' => 'failed']);

        $this->setAllowed(self::WITHOUT);
    }

    private function setAllowed(string $values): void
    {
        $driver = DB::connection()->getDriverName();
        // Raw statements do not apply the connection's table prefix.
        $table = DB::connection()->getTablePrefix() . 'meta_whatsapp_messages';

        if ($driver === 'mysql') {
            DB::statement("ALTER TABLE $table MODIFY status ENUM($values) NOT NULL DEFAULT 'received'");
        } elseif ($driver === 'pgsql') {
            // Found by what it checks rather than by the name Laravel would
            // have given it: a table restored or renamed keeps a constraint
            // under another name, and dropping a name that is not there
            // would leave the old list in force next to the new one, so that
            // every send failed at its first write (code review of #77).
            $old = DB::select(
                "SELECT conname FROM pg_constraint WHERE conrelid = ?::regclass AND contype = 'c' AND pg_get_constraintdef(oid) LIKE '%status%'",
                [$table]
            );
            foreach ($old as $constraint) {
                DB::statement('ALTER TABLE ' . $table . ' DROP CONSTRAINT "' . str_replace('"', '""', $constraint->conname) . '"');
            }
            DB::statement("ALTER TABLE $table ADD CONSTRAINT {$table}_status_check CHECK (status IN ($values))");
        }
    }
}
