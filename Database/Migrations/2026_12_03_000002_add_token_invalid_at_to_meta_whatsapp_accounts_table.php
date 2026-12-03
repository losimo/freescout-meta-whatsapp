<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When Meta last said the access token is not valid (#94).
 *
 * Meta answers a revoked token with is_valid false and expires_at 0, and the
 * empty date read as "Does not expire" for good after one flash. The column
 * is set when Meta says so and cleared by the first check that finds the
 * token valid, or by a check Meta refuses, which clears the other two.
 *
 * No backfill: nothing stored before tells an invalid token apart, so every
 * row starts empty and the next save asks Meta again. Additive: the previous
 * release never reads the column, so it keeps working on this schema.
 */
class AddTokenInvalidAtToMetaWhatsAppAccountsTable extends Migration
{
    public function up()
    {
        if (!Schema::hasColumn('meta_whatsapp_accounts', 'token_invalid_at')) {
            Schema::table('meta_whatsapp_accounts', function (Blueprint $table) {
                $table->timestamp('token_invalid_at')->nullable()->after('token_checked_at');
            });
        }
    }

    public function down()
    {
        if (Schema::hasColumn('meta_whatsapp_accounts', 'token_invalid_at')) {
            Schema::table('meta_whatsapp_accounts', function (Blueprint $table) {
                $table->dropColumn('token_invalid_at');
            });
        }
    }
}
