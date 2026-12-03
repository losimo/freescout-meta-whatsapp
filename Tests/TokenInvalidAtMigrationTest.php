<?php

namespace Modules\MetaWhatsApp\Tests;

use Illuminate\Support\Facades\Schema;

/**
 * #94: the token_invalid_at migration rolls back and comes back, and leaves
 * the #88 columns where they are.
 *
 * No DatabaseTransactions, for the reason TokenCheckedAtMigrationTest gives:
 * MySQL commits implicitly on any schema change. The test writes no rows and
 * leaves the column in place for the rest of the suite.
 */
class TokenInvalidAtMigrationTest extends TestCase
{
    const MIGRATION = '2026_12_03_000002_add_token_invalid_at_to_meta_whatsapp_accounts_table';

    protected function migration()
    {
        $file = __DIR__ . '/../Database/Migrations/' . self::MIGRATION . '.php';
        if (!is_file($file)) {
            $this->fail('the token_invalid_at migration does not exist');
        }
        require_once $file;

        return new \AddTokenInvalidAtToMetaWhatsAppAccountsTable();
    }

    public function test_down_removes_the_column_and_up_puts_it_back()
    {
        $migration = $this->migration();
        $this->assertTrue(Schema::hasColumn('meta_whatsapp_accounts', 'token_invalid_at'), 'the migration has not been run on this database');

        try {
            $migration->down();
            $this->assertFalse(Schema::hasColumn('meta_whatsapp_accounts', 'token_invalid_at'), 'down() left the column');
            $this->assertTrue(Schema::hasColumn('meta_whatsapp_accounts', 'token_checked_at'), 'down() took the #88 column with it');
            $this->assertTrue(Schema::hasColumn('meta_whatsapp_accounts', 'token_expires_at'), 'down() took the 3.4.0 column with it');
        } finally {
            $migration->up();
        }

        $this->assertTrue(Schema::hasColumn('meta_whatsapp_accounts', 'token_invalid_at'), 'up() did not add the column back');
        $migration->up();
        $this->assertTrue(Schema::hasColumn('meta_whatsapp_accounts', 'token_invalid_at'), 'a second up() broke the column');
    }
}
