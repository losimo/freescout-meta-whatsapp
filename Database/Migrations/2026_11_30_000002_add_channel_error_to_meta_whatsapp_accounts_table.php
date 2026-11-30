<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The last error Meta reported for the channel with no message attached
 * (#62): `value.errors`, such as 130429, the rate limit.
 *
 * On the account row and not in a table of its own, like templates_issue:
 * the health panel answers "is something wrong now", and that has to work
 * whatever the account events or error record switches say (MarkoD on #62).
 * The current state, not a history, cleared by the next successful send or
 * inbound message. Meta's code and title only, never its details.
 */
class AddChannelErrorToMetaWhatsAppAccountsTable extends Migration
{
    public function up()
    {
        Schema::table('meta_whatsapp_accounts', function (Blueprint $table) {
            $table->string('channel_error_code', 20)->nullable();
            $table->string('channel_error_title', 191)->nullable();
            $table->timestamp('channel_error_at')->nullable();
        });
    }

    public function down()
    {
        Schema::table('meta_whatsapp_accounts', function (Blueprint $table) {
            $table->dropColumn(['channel_error_code', 'channel_error_title', 'channel_error_at']);
        });
    }
}
