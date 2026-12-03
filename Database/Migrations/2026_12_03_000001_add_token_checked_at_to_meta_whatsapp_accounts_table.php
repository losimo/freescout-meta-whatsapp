<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When Meta last answered a token check (#88).
 *
 * An empty token_expires_at meant "does not expire", and it is also what a
 * check Meta refused leaves behind, so a channel whose check never succeeded
 * said "Does not expire" (MarkoD on #88). An empty expiry now means "does not
 * expire" only next to a token_checked_at.
 *
 * Rows that already have an expiry date got it from a check that succeeded,
 * since nothing else writes it, so they are marked as checked at the moment
 * they were last saved. Rows with an App ID and no date cannot be told apart:
 * a permanent token and a refused check look the same, so they show "not
 * confirmed with Meta yet" until the channel is saved again.
 *
 * Additive: the previous release never reads the column, so it keeps working
 * on this schema.
 */
class AddTokenCheckedAtToMetaWhatsAppAccountsTable extends Migration
{
    public function up()
    {
        if (!Schema::hasColumn('meta_whatsapp_accounts', 'token_checked_at')) {
            Schema::table('meta_whatsapp_accounts', function (Blueprint $table) {
                $table->timestamp('token_checked_at')->nullable()->after('token_expires_at');
            });
        }

        DB::table('meta_whatsapp_accounts')
            ->whereNotNull('token_expires_at')
            ->whereNull('token_checked_at')
            ->update(['token_checked_at' => DB::raw('COALESCE(updated_at, CURRENT_TIMESTAMP)')]);
    }

    public function down()
    {
        if (Schema::hasColumn('meta_whatsapp_accounts', 'token_checked_at')) {
            Schema::table('meta_whatsapp_accounts', function (Blueprint $table) {
                $table->dropColumn('token_checked_at');
            });
        }
    }
}
