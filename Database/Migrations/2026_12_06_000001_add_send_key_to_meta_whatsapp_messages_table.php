<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Issue #98: the reservation a send makes lasts as long as its row.
 *
 * The row a send writes before calling Meta (#77) reserved the reply through
 * its wamid, and learning Meta's id replaced that wamid and freed the
 * reservation: a second run that reached the insert afterwards wrote a second
 * row and sent the reply again. send_key holds the same value the wamid
 * starts with, sending-thread-N or sending-thread-N-att-M, and nothing
 * rewrites it.
 *
 * Nullable on purpose. Inbound rows, the failure records and every row from
 * before this release have no key, and MySQL, MariaDB and PostgreSQL all let
 * a unique index hold many NULLs. The uniqueness holds because every send
 * writes a key. Old rows are not filled in: the bug this closes may have left
 * two rows for one reply, and filling both would stop the migration on a
 * duplicate.
 *
 * Additive: the previous release never reads or writes the column, so it
 * keeps working on this schema.
 */
class AddSendKeyToMetaWhatsappMessagesTable extends Migration
{
    public function up()
    {
        if (!Schema::hasColumn('meta_whatsapp_messages', 'send_key')) {
            Schema::table('meta_whatsapp_messages', function (Blueprint $table) {
                $table->string('send_key', 100)->nullable();
            });
        }

        // Checked on its own: MySQL runs the two changes as separate
        // statements that are not rolled back together, so a run that
        // failed between them leaves the column without its index, and the
        // reservation would hold nothing.
        if ($this->uniqueIndexName() === null) {
            Schema::table('meta_whatsapp_messages', function (Blueprint $table) {
                $table->unique('send_key');
            });
        }
    }

    public function down()
    {
        $index = $this->uniqueIndexName();
        if ($index !== null) {
            Schema::table('meta_whatsapp_messages', function (Blueprint $table) use ($index) {
                $table->dropUnique($index);
            });
        }
        if (Schema::hasColumn('meta_whatsapp_messages', 'send_key')) {
            Schema::table('meta_whatsapp_messages', function (Blueprint $table) {
                $table->dropColumn('send_key');
            });
        }
    }

    /** The name of send_key's unique index, whatever it is called, or null. */
    private function uniqueIndexName(): ?string
    {
        if (!Schema::hasColumn('meta_whatsapp_messages', 'send_key')) {
            return null;
        }

        $connection = Schema::getConnection();
        $indexes    = $connection->getDoctrineSchemaManager()
            ->listTableIndexes($connection->getTablePrefix() . 'meta_whatsapp_messages');

        foreach ($indexes as $index) {
            if ($index->isUnique() && $index->getColumns() === ['send_key']) {
                return $index->getName();
            }
        }

        return null;
    }
}
