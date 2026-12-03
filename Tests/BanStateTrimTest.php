<?php

namespace Modules\MetaWhatsApp\Tests;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Models\AccountEvent;
use Modules\MetaWhatsApp\Support\WebhookEventRouter;

/**
 * #66, 3.5.0 (MarkoD's note). Every value the account_update router maps to
 * a severity is trimmed except waba_ban_state, which was compared and stored
 * as it came. It failed towards "error", so a reinstatement padded with a
 * space was filed as a fault: the same case already fixed for
 * alert_severity.
 */
class BanStateTrimTest extends TestCase
{
    use DatabaseTransactions;

    public function test_a_reinstatement_with_spaces_is_still_info_and_stored_trimmed()
    {
        \Option::set('metawhatsapp.account_events', '1');
        $account = $this->createTestAccount(['waba_id' => 'waba-back-padded']);

        WebhookEventRouter::route($account, ['field' => 'account_update', 'value' => [
            'event'    => 'DISABLED_UPDATE',
            'ban_info' => ['waba_ban_state' => ' REINSTATE '],
        ]]);

        $event = AccountEvent::where('account_id', $account->id)->first();
        $this->assertNotNull($event, 'no account event was written, so this tests nothing');
        $this->assertEquals('info', $event->severity);
        $this->assertSame('REINSTATE', json_decode($event->details, true)['ban_state'], 'the ban state was stored with its spaces');
    }

    public function test_an_empty_ban_state_is_stored_as_none_and_stays_an_error()
    {
        \Option::set('metawhatsapp.account_events', '1');
        $account = $this->createTestAccount(['waba_id' => 'waba-ban-empty']);

        WebhookEventRouter::route($account, ['field' => 'account_update', 'value' => [
            'event'    => 'DISABLED_UPDATE',
            'ban_info' => ['waba_ban_state' => '   '],
        ]]);

        $event = AccountEvent::where('account_id', $account->id)->first();
        $this->assertEquals('error', $event->severity);
        $this->assertNull(json_decode($event->details, true)['ban_state'] ?? null, 'a blank ban state was stored as text');
    }
}
