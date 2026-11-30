<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Conversation;
use App\Customer;
use App\CustomerChannel;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Support\CoreCompat;

/**
 * What the module expects from the core, and what it does when it does not
 * get it.
 *
 * FreeScout does not read the `freescout_version` key of a community module,
 * so nothing stops an old install from loading this one. The module keeps
 * working and says so on the settings screen instead of dying in a queue
 * worker on an undefined method.
 */
class CoreCompatTest extends TestCase
{
    use DatabaseTransactions;

    protected function makeConversation(int $status): Conversation
    {
        $customer = new Customer();
        $customer->first_name = 'PHPUnit';
        $customer->save();

        $conversation = new Conversation();
        $conversation->type           = Conversation::TYPE_CHAT;
        $conversation->state          = Conversation::STATE_PUBLISHED;
        $conversation->subject        = 'PHPUnit';
        $conversation->mailbox_id     = 1;
        $conversation->customer_id    = $customer->id;
        $conversation->customer_email = '';
        $conversation->status         = $status;
        $conversation->source_via     = Conversation::PERSON_CUSTOMER;
        $conversation->source_type    = Conversation::SOURCE_TYPE_API;
        $conversation->preview        = 'x';
        $conversation->save();

        return $conversation;
    }

    public function test_the_core_running_here_meets_the_declared_minimum()
    {
        $this->assertTrue(
            CoreCompat::isSupportedCore(),
            'the development install is on FreeScout ' . CoreCompat::coreVersion()
                . ', below the ' . CoreCompat::MINIMUM_FREESCOUT . ' this module declares.'
                . ' Either the environment needs updating or the declared minimum is wrong.'
        );
    }

    public function test_status_matching_answers_the_same_on_both_branches()
    {
        $active = $this->makeConversation(Conversation::STATUS_ACTIVE);
        $closed = $this->makeConversation(Conversation::STATUS_CLOSED);

        $list = [Conversation::STATUS_ACTIVE, Conversation::STATUS_SPAM];

        $this->assertTrue(CoreCompat::conversationHasStatus($active, $list));
        $this->assertFalse(CoreCompat::conversationHasStatus($closed, $list));

        // The fallback is what an old core would run. It has to reach the same
        // answer for standard statuses, otherwise the two branches disagree
        // and the behaviour depends on which FreeScout you happen to be on.
        $this->assertTrue(in_array((int) $active->status, $list, true));
        $this->assertFalse(in_array((int) $closed->status, $list, true));
    }

    public function test_the_settings_screen_warns_only_when_the_core_is_behind()
    {
        $rendered = \View::make('metawhatsapp::partials/core_notice', [
            'coreOutdated' => true,
            'coreVersion'  => '1.8.100',
            'coreMinimum'  => CoreCompat::MINIMUM_FREESCOUT,
        ])->render();

        $this->assertStringContainsString('1.8.100', $rendered);
        $this->assertStringContainsString(CoreCompat::MINIMUM_FREESCOUT, $rendered);

        $quiet = \View::make('metawhatsapp::partials/core_notice', [
            'coreOutdated' => false,
            'coreVersion'  => CoreCompat::coreVersion(),
            'coreMinimum'  => CoreCompat::MINIMUM_FREESCOUT,
        ])->render();

        $this->assertStringNotContainsString(
            CoreCompat::MINIMUM_FREESCOUT,
            $quiet,
            'the notice shows on an up-to-date install, where it is only noise'
        );
    }

    /**
     * The one gate here that reads a version number, checked against what the
     * core actually does rather than against the number.
     *
     * addChannelKeepsSeveral() is the gate that can be wrong without anything
     * noticing: a release number off by one would quietly go back to losing a
     * customer's second identifier, which is the defect of issue #61 and
     * nobody sees it happen. So the core is measured, by adding two
     * identifiers through its own addChannel() and counting the rows it left.
     *
     * This test is the reason the development stack now runs two containers,
     * one per side of the gate: on 1.8.252 it expects one row and on 1.8.253
     * two, and it is the same test either way.
     */
    public function test_the_add_channel_gate_matches_what_this_core_really_does()
    {
        $customer = new Customer();
        $customer->first_name = 'PHPUnit';
        $customer->save();

        $channel = WhatsAppAccount::CHANNEL_BSUID;
        $customer->addChannel($channel, 'US.11111111111111111111');
        $customer->addChannel($channel, 'US.22222222222222222222');

        $rows = CustomerChannel::where('customer_id', $customer->id)
            ->where('channel', $channel)
            ->count();

        $this->assertSame(
            CoreCompat::addChannelKeepsSeveral(),
            $rows === 2,
            'CoreCompat says addChannel() '
                . (CoreCompat::addChannelKeepsSeveral() ? 'keeps several identifiers' : 'overwrites')
                . ' on FreeScout ' . CoreCompat::coreVersion() . ', and it left ' . $rows
                . ' row(s) out of two. CORE_ADD_CHANNEL_KEEPS_SEVERAL ('
                . CoreCompat::CORE_ADD_CHANNEL_KEEPS_SEVERAL . ') does not describe this core.'
        );
    }
}
