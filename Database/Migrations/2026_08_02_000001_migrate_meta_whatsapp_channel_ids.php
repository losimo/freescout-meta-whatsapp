<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Migrations\Migration;

class MigrateMetaWhatsappChannelIds extends Migration
{
    // The provisional IDs used up to v1.5.0, and the official ones the
    // FreeScout team assigned (the module's issue #4).
    const OLD_PHONE = 100;
    const NEW_PHONE = 103;
    const OLD_BSUID = 101;
    const NEW_BSUID = 104;

    public function up()
    {
        $this->remap(self::OLD_PHONE, self::NEW_PHONE, self::OLD_BSUID, self::NEW_BSUID);
    }

    public function down()
    {
        $this->remap(self::NEW_PHONE, self::OLD_PHONE, self::NEW_BSUID, self::OLD_BSUID);
    }

    protected function remap($fromPhone, $toPhone, $fromBsuid, $toBsuid)
    {
        foreach (['customer_channel', 'customers'] as $table) {
            // The phone channel: only this module's rows. Channel 100 may be
            // another module's (the clash this migration resolves), so an
            // identity is ours when it appears in meta_whatsapp_messages.
            //
            // The customers half needs customers.channel_id to tell, and
            // FreeScout drops that column after 1.8.253 (#78); naming it
            // there would fail the install. Without it the flag is a channel
            // number alone, so it follows the rows instead: customer_channel
            // went first in this loop, and a customer whose flag is the old
            // number and who now holds a row of ours on the new one is ours
            // (code review of #78). Another module's customer on channel 100
            // holds no such row and keeps its flag.
            if (Schema::hasColumn($table, 'channel_id')) {
                DB::table($table)
                    ->where('channel', $fromPhone)
                    ->whereIn('channel_id', function ($query) {
                        $query->select('contact_phone')
                            ->from('meta_whatsapp_messages')
                            ->whereNotNull('contact_phone');
                    })
                    ->update(['channel' => $toPhone]);
            } else {
                DB::table($table)
                    ->where('channel', $fromPhone)
                    ->whereIn('id', function ($query) use ($toPhone) {
                        $query->select('customer_id')
                            ->from('customer_channel')
                            ->where('channel', $toPhone);
                    })
                    ->update(['channel' => $toPhone]);
            }

            // The BSUID channel: introduced by this module, used by no other.
            DB::table($table)
                ->where('channel', $fromBsuid)
                ->update(['channel' => $toBsuid]);
        }
    }
}
