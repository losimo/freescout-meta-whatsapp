<?php

namespace Modules\MetaWhatsApp\Tests;

use Illuminate\Support\Facades\Schema;

/**
 * #88: the token_checked_at migration rolls back and comes back.
 *
 * No DatabaseTransactions here on purpose: MySQL commits implicitly on any
 * schema change, so a transaction around down() would hold nothing and the
 * rollback at the end of the test would fail. The test writes no rows, and
 * whatever happens it leaves the column in place for the rest of the suite.
 * The backfill is proved in TokenStatePanelTest, inside a transaction.
 */
class TokenCheckedAtMigrationTest extends TestCase
{
    const MIGRATION = '2026_12_03_000001_add_token_checked_at_to_meta_whatsapp_accounts_table';

    protected function migration()
    {
        $file = __DIR__ . '/../Database/Migrations/' . self::MIGRATION . '.php';
        if (!is_file($file)) {
            $this->fail('the token_checked_at migration does not exist');
        }
        require_once $file;

        return new \AddTokenCheckedAtToMetaWhatsAppAccountsTable();
    }

    public function test_down_removes_the_column_and_up_puts_it_back()
    {
        $migration = $this->migration();
        $this->assertTrue(Schema::hasColumn('meta_whatsapp_accounts', 'token_checked_at'), 'the migration has not been run on this database');

        try {
            $migration->down();
            $this->assertFalse(Schema::hasColumn('meta_whatsapp_accounts', 'token_checked_at'), 'down() left the column');
            $this->assertTrue(Schema::hasColumn('meta_whatsapp_accounts', 'token_expires_at'), 'down() took the 3.4.0 column with it');
        } finally {
            $migration->up();
        }

        $this->assertTrue(Schema::hasColumn('meta_whatsapp_accounts', 'token_checked_at'), 'up() did not add the column back');
    }
}
