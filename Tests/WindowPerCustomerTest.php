<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Attachment;
use App\Conversation;
use App\Customer;
use App\Thread;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppMedia;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppTemplate;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Services\WhatsAppApiClient;
use Modules\MetaWhatsApp\Support\ReplyRecipient;

/**
 * Issue #117: Meta counts the 24-hour window per business number and
 * customer, and knows nothing of conversations. The window of a conversation
 * is the one of the person its reply goes to, on the number that sends, in
 * whatever conversation they wrote to it.
 *
 * WindowPerAccountTest holds the other half, the sending number (#103).
 */
class WindowPerCustomerTest extends TestCase
{
    use DatabaseTransactions;

    const PHONE       = '+34611222333';
    const OTHER_PHONE = '+34622333444';
    const BSUID       = 'ES.windowcustomer1';

    /** Conversations that need no row of their own in the core. */
    const HERE  = 777401;
    const THERE = 777402;

    // -----------------------------------------------------------------
    // Fixtures
    // -----------------------------------------------------------------

    /** @return WhatsAppAccount[] the number the conversation came in on, and the one that sends now */
    private function twoNumbers(): array
    {
        return [
            $this->createTestAccount(['phone_number' => '+34600111001']),
            $this->createTestAccount(['phone_number' => '+34600111002']),
        ];
    }

    private function inbound(WhatsAppAccount $account, int $conversationId, ?string $phone, ?string $bsuid, $sentAt): WhatsAppMessage
    {
        return WhatsAppMessage::create([
            'wamid'           => 'wamid.percustomer.' . uniqid('', true),
            'account_id'      => $account->id,
            'conversation_id' => $conversationId,
            'contact_phone'   => $phone,
            'contact_user_id' => $bsuid,
            'direction'       => WhatsAppMessage::DIRECTION_INBOUND,
            'status'          => WhatsAppMessage::STATUS_RECEIVED,
            'meta_sent_at'    => $sentAt,
        ]);
    }

    private function conversation(WhatsAppAccount $account): Conversation
    {
        $customer = new Customer();
        $customer->first_name = 'Window per customer';
        $customer->save();

        $conversation = new Conversation();
        $conversation->type           = Conversation::TYPE_CHAT;
        $conversation->state          = Conversation::STATE_PUBLISHED;
        $conversation->subject        = 'PHPUnit';
        $conversation->mailbox_id     = $account->mailbox_id;
        $conversation->customer_id    = $customer->id;
        $conversation->customer_email = '';
        $conversation->status         = Conversation::STATUS_ACTIVE;
        $conversation->source_via     = Conversation::PERSON_CUSTOMER;
        $conversation->source_type    = Conversation::SOURCE_TYPE_API;
        $conversation->preview        = 'x';
        $conversation->channel        = WhatsAppAccount::CHANNEL;
        $conversation->updateFolder();
        $conversation->save();

        return $conversation;
    }

    private function thread(Conversation $conversation, int $type): Thread
    {
        $thread = new Thread();
        $thread->conversation_id        = $conversation->id;
        $thread->type                   = $type;
        $thread->status                 = $conversation->status;
        $thread->state                  = Thread::STATE_PUBLISHED;
        $thread->body                   = '<p>a message</p>';
        $thread->source_via             = $type === Thread::TYPE_CUSTOMER ? Thread::PERSON_CUSTOMER : Thread::PERSON_USER;
        $thread->source_type            = Thread::SOURCE_TYPE_WEB;
        $thread->customer_id            = $conversation->customer_id;
        $thread->created_by_customer_id = $type === Thread::TYPE_CUSTOMER ? $conversation->customer_id : null;
        $thread->created_by_user_id     = $type === Thread::TYPE_CUSTOMER ? null : 1;
        $thread->save();

        return $thread;
    }

    /**
     * The case of #117: the customer wrote to the first number two days ago,
     * the conversation was moved to the second number's mailbox, and an hour
     * ago they wrote to that second number, which opened a conversation of
     * its own.
     *
     * @return array [the moved conversation, the second number]
     */
    private function movedAndWrittenElsewhere(): array
    {
        [$first, $second] = $this->twoNumbers();
        $second->templates = [['id' => 'recover', 'language' => 'en', 'display_name' => 'recover', 'recovery_text' => null]];
        $second->save();

        $moved = $this->conversation($second);
        $this->inbound($first, $moved->id, self::PHONE, null, now()->subDays(2));
        $this->inbound($second, $this->conversation($second)->id, self::PHONE, null, now()->subHour());

        return [$moved, $second];
    }

    private function hookOutput(string $hook, Conversation $conversation): string
    {
        ob_start();
        \Eventy::action($hook, $conversation, $conversation->mailbox);

        return (string) ob_get_clean();
    }

    private function assertOpen(int $conversationId, WhatsAppAccount $account, string $message): void
    {
        $this->assertFalse(WhatsAppMessage::windowExpired($conversationId, $account), $message);
        $this->assertGreaterThan(0, (int) WhatsAppMessage::realWindowRemainingMinutes($conversationId, $account), 'the two clocks disagree');
    }

    private function assertClosed(int $conversationId, WhatsAppAccount $account, string $message): void
    {
        $this->assertTrue(WhatsAppMessage::windowExpired($conversationId, $account), $message);
        $this->assertLessThanOrEqual(0, (int) WhatsAppMessage::realWindowRemainingMinutes($conversationId, $account), 'the two clocks disagree');
    }

    // -----------------------------------------------------------------
    // Everything that reads the window sees it open
    // -----------------------------------------------------------------

    public function test_the_page_shows_the_clock_and_no_banner()
    {
        [$moved] = $this->movedAndWrittenElsewhere();

        $this->assertStringContainsString('metawhatsapp-window-clock-', str_replace('metawhatsapp-window-clock-wrapper', '', $this->hookOutput('conversation.after_subject', $moved)), 'the clock is empty: the message in the other conversation was not counted');
        $this->assertStringNotContainsString('send-template', $this->hookOutput('conversation.after_subject_block', $moved), 'the expired-window banner shows with the window open');
    }

    public function test_the_live_refresh_shows_the_clock_and_no_banner()
    {
        [$moved] = $this->movedAndWrittenElsewhere();

        $json = json_decode($this->actingAs($this->makeAdminUser())
            ->get($this->url('/meta-whatsapp/conversation/' . $moved->id . '/window-state'))
            ->assertStatus(200)->getContent(), true);

        $this->assertNotSame('', trim($json['clock']), 'the clock is empty: the message in the other conversation was not counted');
        $this->assertSame('', trim($json['banner']));
    }

    public function test_the_template_post_is_refused_because_the_window_is_open()
    {
        Queue::fake();
        [$moved, $second] = $this->movedAndWrittenElsewhere();

        $response = $this->actingAs($this->makeAdminUser())
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->from($this->url('/conversation/' . $moved->id))
            ->post($this->url('/meta-whatsapp/conversation/' . $moved->id . '/send-template'), [
                'template_id' => 'recover', 'template_language' => 'en', 'account_id' => (string) $second->id,
            ])->assertStatus(302);

        Queue::assertNotPushed(SendWhatsAppTemplate::class);
        $response->assertSessionHasErrors(['send_template' => __('metawhatsapp::metawhatsapp.template_window_open')]);
    }

    public function test_a_file_is_sent()
    {
        [$moved, $second] = $this->movedAndWrittenElsewhere();
        $reply = $this->thread($moved, Thread::TYPE_MESSAGE);
        $file  = Attachment::create('photo.jpg', 'image/jpeg', Attachment::typeNameToInt('image'), 'fake-bytes', '', false, $reply->id);

        $answer = ['ok' => true, 'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false, 'ambiguous' => false];
        $sent   = 0;
        $client = \Mockery::mock(WhatsAppApiClient::class);
        $client->shouldReceive('uploadMedia')->andReturn($answer + ['media_id' => 'media-1']);
        $client->shouldReceive('sendMedia')->andReturnUsing(function () use (&$sent, $answer) {
            $sent++;

            return $answer + ['wamid' => 'wamid.file.' . uniqid()];
        });
        $client->shouldReceive('markAsRead')->andReturn(['ok' => true, 'http_status' => 200]);
        $job = \Mockery::mock(SendWhatsAppMedia::class, [$second->id, $reply->id, self::PHONE, $file->id])
            ->makePartial()->shouldAllowMockingProtectedMethods();
        $job->shouldReceive('apiClient')->andReturn($client);
        $job->handle();

        $this->assertSame(1, $sent, 'the file was refused as outside a window that is open');
    }

    // -----------------------------------------------------------------
    // Who counts as the same person
    // -----------------------------------------------------------------

    public static function noPhone(): array
    {
        return ['no phone as NULL' => [null], 'no phone as an empty string' => ['']];
    }

    /**
     * One person reaches one number with their phone and the other with the
     * ID only: Meta decides which per business number.
     *
     * @dataProvider noPhone
     */
    public function test_a_message_with_the_same_id_and_no_phone_counts(?string $none)
    {
        [$first, $second] = $this->twoNumbers();
        $this->inbound($first, self::HERE, self::PHONE, self::BSUID, now()->subDays(2));
        $this->inbound($second, self::THERE, $none, self::BSUID, now()->subHour());

        $this->assertOpen(self::HERE, $second, 'the same person known by the ID was not counted');
    }

    /** @dataProvider noPhone */
    public function test_a_customer_known_here_by_the_id_only_is_found_by_it(?string $none)
    {
        [$first, $second] = $this->twoNumbers();
        $this->inbound($first, self::HERE, $none, self::BSUID, now()->subDays(2));
        $this->inbound($second, self::THERE, self::PHONE, self::BSUID, now()->subHour());

        $this->assertOpen(self::HERE, $second, 'the ID of the last message was not looked for');
    }

    public function test_the_same_id_with_another_phone_does_not_count()
    {
        [$first, $second] = $this->twoNumbers();
        $this->inbound($first, self::HERE, self::PHONE, self::BSUID, now()->subDays(2));
        $this->inbound($second, self::THERE, self::OTHER_PHONE, self::BSUID, now()->subHour());

        $this->assertClosed(self::HERE, $second, 'a message from another phone opened the window');
    }

    /** ReplyRecipient refuses such an ID as nobody's; two of them are not one person. */
    public function test_an_id_made_only_of_spaces_is_nobody()
    {
        [$first, $second] = $this->twoNumbers();
        $this->inbound($first, self::HERE, null, '   ', now()->subDays(2));
        $this->inbound($second, self::THERE, null, '   ', now()->subHour());

        $this->assertClosed(self::HERE, $second, 'a blank ID joined two people');
    }

    /** @return array which of the two rows is the later one */
    public static function laterRow(): array
    {
        return ['the phone\'s row' => [1, 3, 'phone'], 'the ID\'s row' => [3, 1, 'id'], 'the same second, the one written last' => [1, 1, 'id']];
    }

    /** @dataProvider laterRow */
    public function test_with_a_row_by_phone_and_another_by_id_the_later_one_counts(int $phoneHoursAgo, int $idHoursAgo, string $expected)
    {
        [$first, $second] = $this->twoNumbers();
        $now = now();
        $this->inbound($first, self::HERE, self::PHONE, self::BSUID, $now->copy()->subDays(2));
        $rows = [
            'phone' => $this->inbound($second, self::THERE, self::PHONE, null, $now->copy()->subHours($phoneHoursAgo)),
            'id'    => $this->inbound($second, self::THERE, null, self::BSUID, $now->copy()->subHours($idHoursAgo)),
        ];

        $found = WhatsAppMessage::lastInboundForWindow(self::HERE, $second->id);

        $this->assertSame($rows[$expected]->id, $found ? $found->id : null);
    }

    // -----------------------------------------------------------------
    // Two people in one conversation
    // -----------------------------------------------------------------

    public function test_with_two_people_the_window_is_the_one_of_who_gets_the_reply()
    {
        [$first, $second] = $this->twoNumbers();
        $conversation = $this->conversation($second);
        // Somebody else wrote to the sending number; the person who wrote
        // last, and gets the reply, wrote to the other one.
        $this->inbound($second, $conversation->id, self::OTHER_PHONE, null, now()->subHours(2));
        $this->inbound($first, $conversation->id, self::PHONE, null, now()->subHour());

        $this->assertSame(self::PHONE, ReplyRecipient::choose($conversation, $conversation->customer_id)['to']);
        $this->assertClosed($conversation->id, $second, 'another person\'s message holds the window open: Meta would refuse the reply');

        $this->inbound($second, self::THERE, self::PHONE, null, now()->subMinutes(90));

        $this->assertOpen($conversation->id, $second, 'the recipient wrote to this number in another conversation');
    }

    // -----------------------------------------------------------------
    // Merged conversations
    // -----------------------------------------------------------------

    public static function mergedPeople(): array
    {
        return ['the same person' => [self::PHONE, true], 'another person' => [self::OTHER_PHONE, false]];
    }

    /**
     * The core moves the threads; our rows go on naming the absorbed conversation.
     *
     * @dataProvider mergedPeople
     */
    public function test_after_a_merge_only_the_same_persons_message_counts(string $absorbedPhone, bool $open)
    {
        $account  = $this->createTestAccount();
        $kept     = $this->conversation($account);
        $absorbed = $this->conversation($account);
        $this->thread($kept, Thread::TYPE_CUSTOMER);
        $this->thread($absorbed, Thread::TYPE_CUSTOMER);
        $this->inbound($account, $kept->id, self::PHONE, null, now()->subDays(2));
        $this->inbound($account, $absorbed->id, $absorbedPhone, null, now()->subHour());

        $kept->mergeConversations($absorbed->fresh(), $this->makeAdminUser());

        $open
            ? $this->assertOpen($kept->id, $account, 'the message that came with the merge was not counted')
            : $this->assertClosed($kept->id, $account, 'a message of the person who was merged in opened the window');
    }

    // -----------------------------------------------------------------
    // Nobody to look for: as before
    // -----------------------------------------------------------------

    public function test_a_conversation_the_customer_never_wrote_in_stays_closed()
    {
        [, $second] = $this->twoNumbers();
        WhatsAppMessage::create([
            'wamid'           => 'wamid.percustomer.out.' . uniqid(),
            'account_id'      => $second->id,
            'conversation_id' => self::HERE,
            'contact_phone'   => self::PHONE,
            'direction'       => WhatsAppMessage::DIRECTION_OUTBOUND,
            'status'          => WhatsAppMessage::STATUS_SENT,
        ]);
        $this->inbound($second, self::THERE, self::PHONE, null, now()->subHour());

        $this->assertClosed(self::HERE, $second, 'a conversation with no message from the customer has nobody to count for');
    }

    /** @dataProvider noPhone */
    public function test_a_last_message_with_no_identity_keeps_the_conversations_own_rows(?string $none)
    {
        [$first, $second] = $this->twoNumbers();
        $this->inbound($second, self::HERE, $none, $none, now()->subHour());
        // Another erased person's row, on the other number.
        $this->inbound($first, self::THERE, $none, $none, now()->subHour());

        $this->assertOpen(self::HERE, $second, 'an erased row of this conversation stopped counting');
        $this->assertClosed(self::HERE, $first, 'two erased people were taken for one');
    }
}
