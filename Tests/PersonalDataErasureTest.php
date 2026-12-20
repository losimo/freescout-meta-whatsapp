<?php

namespace Modules\MetaWhatsApp\Tests;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Jobs\ProcessInboundWebhook;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Support\PersonalDataErasure;

/**
 * Right of erasure: what the module holds about one person, and taking
 * it out. See docs/superpowers/specs/2026-11-06-metawhatsapp-dret-de-supressio-design.md
 */
class PersonalDataErasureTest extends TestCase
{
    use DatabaseTransactions;

    protected function runJob(WhatsAppAccount $account, array $payload)
    {
        (new ProcessInboundWebhook($account->id, $payload))->handle();
    }

    private function row($account, array $overrides = []): WhatsAppMessage
    {
        $message = new WhatsAppMessage();
        $message->account_id      = $account->id;
        $message->wamid           = 'wamid.erasure-' . uniqid();
        $message->direction       = WhatsAppMessage::DIRECTION_INBOUND;
        $message->status          = WhatsAppMessage::STATUS_RECEIVED;
        foreach ($overrides as $field => $value) {
            $message->$field = $value;
        }
        $message->save();

        return $message;
    }

    /**
     * The chain that one round of expansion misses. Outbound rows never
     * carry a BSUID, and Meta regenerates the BSUID when someone
     * re-registers, so a person's rows form a chain longer than two hops:
     * (P1,B1) -> (P1,B2) -> (null,B2). Searching by B1 must reach all of
     * them, or the receipt claims a completeness it does not have.
     *
     * The hyphen in the BSUID is deliberate, not a readable label:
     * extractContactUserId() accepts any printable ASCII except space, so a
     * stored BSUID may contain one. inputVariants() used to strip hyphens
     * from the raw input before ever searching, which made a hyphenated
     * BSUID unfindable on this exact search. This test is the regression
     * guard for that bug as well as for the fixed-point expansion.
     */
    public function test_expansion_reaches_a_three_hop_identity_chain()
    {
        $account = $this->createTestAccount();
        $a = $this->row($account, ['contact_phone' => '+34611000001', 'contact_user_id' => 'BSUID-OLD']);
        $b = $this->row($account, ['contact_phone' => '+34611000001', 'contact_user_id' => 'BSUID-NEW']);
        $c = $this->row($account, ['contact_phone' => null, 'contact_user_id' => 'BSUID-NEW']);

        PersonalDataErasure::erase('BSUID-OLD');

        foreach ([$a, $b, $c] as $row) {
            $fresh = $row->fresh();
            $this->assertNull($fresh->contact_phone, 'a phone survived the erasure');
            $this->assertNull($fresh->contact_user_id, 'a BSUID survived the erasure');
        }
    }

    public function test_erasure_keeps_everything_that_is_not_identity()
    {
        $account = $this->createTestAccount();
        $row = $this->row($account, [
            'contact_phone' => '+34611000002',
            'status'        => WhatsAppMessage::STATUS_READ,
        ]);
        $row->delivered_at = now()->subHour();
        $row->read_at      = now();
        $row->save();
        $wamid = $row->wamid;

        PersonalDataErasure::erase('+34611000002');

        $fresh = $row->fresh();

        // Meta's message id used to be asserted unchanged here, which is
        // what hid T02: the id is base64 with the contact's phone number
        // inside it, so it counts as identity and cannot be kept as it
        // was. What is kept is a one-way form of it, which is all
        // idempotency ever needed.
        $this->assertSame(WhatsAppMessage::erasedWamid($wamid), $fresh->wamid);
        $this->assertTrue(
            WhatsAppMessage::existsForWamid($wamid),
            'a redelivery of this message would no longer be recognised'
        );

        $this->assertEquals(WhatsAppMessage::STATUS_READ, $fresh->status);
        $this->assertNotNull($fresh->delivered_at);
        $this->assertNotNull($fresh->read_at);
    }

    /**
     * The module's own channel rows go, by identifier and not by customer:
     * learnBsuid() deliberately leaves the same BSUID on one customer and
     * the phone on another without merging them, so resolving "the"
     * customer would leave the other one's row alive.
     */
    public function test_erasure_removes_our_channel_rows_across_customers_and_leaves_others()
    {
        $account = $this->createTestAccount();
        $this->row($account, ['contact_phone' => '+34611000003', 'contact_user_id' => 'BSUID-SPLIT']);

        $withPhone = new \App\Customer();
        $withPhone->first_name = 'Phone side';
        $withPhone->save();
        $withPhone->addChannel(WhatsAppAccount::CHANNEL, '+34611000003');
        $withPhone->addChannel(99, 'someone@example.com');

        $withBsuid = new \App\Customer();
        $withBsuid->first_name = 'BSUID side';
        $withBsuid->save();
        $withBsuid->addChannel(WhatsAppAccount::CHANNEL_BSUID, 'BSUID-SPLIT');

        PersonalDataErasure::erase('+34611000003');

        $this->assertFalse(
            \App\CustomerChannel::where('channel', WhatsAppAccount::CHANNEL)
                ->where('channel_id', '+34611000003')->exists(),
            'the phone channel row survived'
        );
        $this->assertFalse(
            \App\CustomerChannel::where('channel', WhatsAppAccount::CHANNEL_BSUID)
                ->where('channel_id', 'BSUID-SPLIT')->exists(),
            'the BSUID channel row on the other customer survived'
        );
        $this->assertTrue(
            \App\CustomerChannel::where('customer_id', $withPhone->id)
                ->where('channel', 99)->exists(),
            'a channel row that is not ours was removed'
        );
    }

    /**
     * Keeping the wamid is the whole reason the row survives: without it
     * a Meta redelivery would recreate the person who was just erased.
     */
    public function test_idempotency_survives_the_erasure()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.erasure-idem', '34611000004', 'hola'));
        $conversationsBefore = \App\Conversation::count();
        $customersBefore     = \App\Customer::count();

        PersonalDataErasure::erase('+34611000004');

        $this->runJob($account, $this->inboundPayload($account, 'wamid.erasure-idem', '34611000004', 'hola'));

        $this->assertEquals($conversationsBefore, \App\Conversation::count());
        $this->assertEquals($customersBefore, \App\Customer::count());
    }

    /**
     * Stored phones are E.164 with '+'. People paste without it, and a
     * numeric BSUID is indistinguishable from a phone, so the input is
     * compared against both columns and both spellings.
     */
    public function test_search_finds_a_phone_pasted_without_the_plus_sign()
    {
        $account = $this->createTestAccount();
        $this->row($account, ['contact_phone' => '+34611000005']);

        $summary = PersonalDataErasure::summary('34611000005');

        $this->assertNotNull($summary);
        $this->assertEquals(1, $summary['messages']);
        $this->assertContains('+34611000005', $summary['identifiers']);
    }

    public function test_search_finds_a_phone_pasted_with_spaces_and_hyphens()
    {
        $account = $this->createTestAccount();
        $this->row($account, ['contact_phone' => '+34611000013']);

        $summary = PersonalDataErasure::summary('+34 611-000-013');

        $this->assertNotNull($summary);
        $this->assertEquals(1, $summary['messages']);
    }

    /**
     * Found by review. An administrator answering a request pastes the number
     * the way the requester wrote it, and people write phone numbers with
     * parentheses, dots, or a 00 international prefix. Stored numbers are
     * always E.164 with digits only, so none of those matched and the screen
     * answered "this module holds nothing about this person".
     *
     * On a screen whose entire purpose is to prove what we hold, a false
     * nothing is the worst output there is: it ends the search, and the
     * administrator reports back in good faith that there was nothing to
     * erase.
     *
     * @dataProvider phoneSpellings
     */
    public function test_search_finds_a_phone_however_the_requester_wrote_it(string $pasted)
    {
        $account = $this->createTestAccount();
        $this->row($account, ['contact_phone' => '+34611000021']);

        $summary = PersonalDataErasure::summary($pasted);

        $this->assertNotNull($summary, 'nothing found for ' . $pasted);
        $this->assertEquals(1, $summary['messages']);
        $this->assertContains('+34611000021', $summary['identifiers']);
    }

    public static function phoneSpellings(): array
    {
        return [
            'parentheses'          => ['+34 (611) 000 021'],
            'dots'                 => ['+34.611.000.021'],
            'double zero prefix'   => ['0034611000021'],
            'double zero spaced'   => ['00 34 611 000 021'],
            'slashes'              => ['+34/611/000/021'],
            'already canonical'    => ['+34611000021'],
        ];
    }

    public function test_search_finds_a_numeric_bsuid()
    {
        $account = $this->createTestAccount();
        $this->row($account, ['contact_phone' => null, 'contact_user_id' => '998877665544']);

        $summary = PersonalDataErasure::summary('998877665544');

        $this->assertNotNull($summary);
        $this->assertEquals(1, $summary['messages']);
    }

    public function test_search_returns_null_when_we_hold_nothing()
    {
        $this->assertNull(PersonalDataErasure::summary('+34699999999'));
    }

    public function test_summary_counts_rows_whose_conversation_is_gone()
    {
        $account = $this->createTestAccount();
        $this->row($account, ['contact_phone' => '+34611000006', 'conversation_id' => null]);
        $this->row($account, ['contact_phone' => '+34611000006', 'conversation_id' => 999777555]);

        $summary = PersonalDataErasure::summary('+34611000006');

        $this->assertEquals(2, $summary['messages']);
        $this->assertEquals(2, $summary['orphaned']);
    }

    public function test_the_log_line_never_names_the_person()
    {
        $account = $this->createTestAccount();
        $this->row($account, ['contact_phone' => '+34611000007', 'contact_user_id' => 'BSUID-LOGGED']);

        \Log::shouldReceive('info')->once()->withArgs(function ($message, $context = []) {
            $serialised = $message . ' ' . json_encode($context);
            $this->assertStringNotContainsString('+34611000007', $serialised);
            $this->assertStringNotContainsString('BSUID-LOGGED', $serialised);
            return true;
        });

        PersonalDataErasure::erase('+34611000007');
    }

    /**
     * The door, not just the class: with the identity gone, the recovery
     * banner must fall back to its existing "no phone on file" notice
     * instead of offering to send a paid template.
     *
     * Check first whether the existing BSUID-only coverage already walks
     * this path; if it does, fold this in as a variant of that test
     * rather than adding a new one.
     */
    public function test_the_recovery_banner_falls_back_to_the_no_phone_notice()
    {
        $account = $this->createTestAccount();
        // The recipient refusal takes precedence over "not configured" in
        // the banner (window_banner.blade.php:95-103), so the notice shows
        // either way; a template is configured here to keep the setup
        // realistic. The erased row has no ID either, so the notice is the
        // generic one, not the ID-only one.
        $account->templates = [[
            'id' => 'recover_conversation', 'language' => 'es_ES',
            'display_name' => 'recover_conversation', 'recovery_text' => null,
        ]];
        $account->save();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.erasure-banner', '34611000011', 'hola'));
        $inbound = WhatsAppMessage::where('wamid', 'wamid.erasure-banner')->first();
        $conversation = \App\Conversation::find($inbound->conversation_id);

        // Window state (and so the recovery banner) is driven by the inbound
        // message's created_at, not by wall-clock test runtime: back it off
        // past the account's threshold, same as the rest of the suite does
        // (see TemplateRecoveryTest), so the banner actually has a reason to
        // render instead of staying empty because the window is still open.
        // Both columns, because the window clock reads Meta's own time first
        // and falls back to created_at (T10). Ageing created_at alone no
        // longer ages the window, which is the whole point of that fix.
        WhatsAppMessage::where('id', $inbound->id)->update(['created_at' => now()->subDay(), 'meta_sent_at' => now()->subDay()]);

        PersonalDataErasure::erase('+34611000011');

        $rendered = \Modules\MetaWhatsApp\Support\WindowState::renderBanner($conversation, $account->fresh());

        $this->assertStringContainsString(
            e(__('metawhatsapp::metawhatsapp.template_no_phone_notice')),
            $rendered
        );
    }

    /**
     * An agent replying to a surviving conversation must not reach the
     * erased person. This is the hook path, not the queued job: without
     * removing the customer_channel rows, handleOutboundReplies()'s
     * fallback finds the phone and dispatches a send.
     */
    public function test_an_agent_reply_after_the_erasure_dispatches_nothing()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.erasure-reply', '34611000012', 'hola'));
        $inbound = WhatsAppMessage::where('wamid', 'wamid.erasure-reply')->first();
        $conversation = \App\Conversation::find($inbound->conversation_id);

        $thread = new \App\Thread();
        $thread->conversation_id = $conversation->id;
        $thread->type            = \App\Thread::TYPE_MESSAGE;
        $thread->status          = $conversation->status;
        $thread->state           = \App\Thread::STATE_PUBLISHED;
        $thread->body            = 'reply written after the erasure';
        $thread->source_via      = \App\Thread::PERSON_USER;
        $thread->source_type     = \App\Thread::SOURCE_TYPE_WEB;
        $thread->customer_id     = $conversation->customer_id;
        $thread->save();

        PersonalDataErasure::erase('+34611000012');

        \Queue::fake();
        \Eventy::action('chat_conversation.send_reply', $conversation, collect([$thread]), $conversation->customer);

        $this->assertNothingSentToMeta();
    }

    /**
     * An agent replying to a surviving conversation must not resend to an
     * erased person. Without removing the customer_channel rows, the
     * fallback in handleOutboundReplies() finds the phone and writes it
     * back into our table as a fresh outbound row.
     */
    public function test_a_queued_job_stops_after_the_erasure()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.erasure-job', '34611000009', 'hola'));
        $inbound = WhatsAppMessage::where('wamid', 'wamid.erasure-job')->first();
        $conversation = \App\Conversation::find($inbound->conversation_id);

        $thread = new \App\Thread();
        $thread->conversation_id = $conversation->id;
        $thread->type            = \App\Thread::TYPE_MESSAGE;
        $thread->status          = $conversation->status;
        $thread->state           = \App\Thread::STATE_PUBLISHED;
        $thread->body            = 'reply queued before the erasure';
        $thread->source_via      = \App\Thread::PERSON_USER;
        $thread->source_type     = \App\Thread::SOURCE_TYPE_WEB;
        $thread->customer_id     = $conversation->customer_id;
        $thread->save();

        // The job is built with the phone, exactly as the real path does.
        $job = new \Modules\MetaWhatsApp\Jobs\SendWhatsAppMessage(
            $account->id, $thread->id, '+34611000009'
        );

        PersonalDataErasure::erase('+34611000009');

        $outboundBefore = WhatsAppMessage::where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)->count();
        $job->handle();

        $this->assertEquals(
            $outboundBefore,
            WhatsAppMessage::where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)->count(),
            'a queued job wrote the erased phone back into the table'
        );
    }

    public function test_we_stop_holding_the_phone_after_an_erasure_and_held_it_before()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.erasure-route', '34611000010', 'hola'));

        $this->assertTrue(
            \Modules\MetaWhatsApp\Support\OutboundGuard::stillHoldsPhone('+34611000010')
        );

        PersonalDataErasure::erase('+34611000010');

        $this->assertFalse(
            \Modules\MetaWhatsApp\Support\OutboundGuard::stillHoldsPhone('+34611000010')
        );
    }

    /**
     * The case the conversation-based guard could not see, and the reason
     * the question had to move from the thread to the number.
     *
     * A job is queued carrying person A's phone. Before it runs, the
     * conversation is moved onto a different customer who has a WhatsApp
     * channel row of their own, which is what the core's "Change customer"
     * and Customer::mergeWith() both do. Then A is erased. The old guard
     * asked whether the CONVERSATION still had a route, found the new
     * customer's row, and let the job deliver to A anyway.
     */
    public function test_a_route_belonging_to_someone_else_does_not_let_the_job_through()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.erasure-moved', '34611000011', 'hola'));
        $inbound = WhatsAppMessage::where('wamid', 'wamid.erasure-moved')->first();

        // Somebody else entirely, with their own WhatsApp channel row.
        $other = new \App\Customer();
        $other->first_name = 'Somebody else';
        $other->save();
        $other->addChannel(WhatsAppAccount::CHANNEL, '+34611000012');

        // The conversation is moved onto them, as a merge or a customer
        // change would do, and then the first person is erased.
        $conversation = \App\Conversation::find($inbound->conversation_id);
        $conversation->customer_id = $other->id;
        $conversation->save();

        PersonalDataErasure::erase('+34611000011');

        $this->assertFalse(
            \Modules\MetaWhatsApp\Support\OutboundGuard::stillHoldsPhone('+34611000011'),
            'the erased number is still treated as reachable because somebody else has a route'
        );
        // And the other person is untouched: the guard must not have become
        // a blanket refusal.
        $this->assertTrue(
            \Modules\MetaWhatsApp\Support\OutboundGuard::stillHoldsPhone('+34611000012')
        );
    }

    /**
     * A retry of a message that already went out must stop on
     * idempotency, not on the erasure guard: writing "nothing was sent"
     * about a message the customer received would be a false statement in
     * their conversation.
     */
    public function test_a_retry_of_an_already_sent_message_does_not_claim_it_was_refused()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.erasure-retry', '34611000014', 'hola'));
        $inbound = WhatsAppMessage::where('wamid', 'wamid.erasure-retry')->first();
        $conversation = \App\Conversation::find($inbound->conversation_id);

        $thread = new \App\Thread();
        $thread->conversation_id = $conversation->id;
        $thread->type            = \App\Thread::TYPE_MESSAGE;
        $thread->status          = $conversation->status;
        $thread->state           = \App\Thread::STATE_PUBLISHED;
        $thread->body            = 'reply that already went out';
        $thread->source_via      = \App\Thread::PERSON_USER;
        $thread->source_type     = \App\Thread::SOURCE_TYPE_WEB;
        $thread->customer_id     = $conversation->customer_id;
        $thread->save();

        // What a successful send leaves behind, before the worker's ack is
        // lost and the job re-runs.
        WhatsAppMessage::create([
            'wamid'           => 'wamid.erasure-retry-sent',
            'account_id'      => $account->id,
            'conversation_id' => $thread->conversation_id,
            'thread_id'       => $thread->id,
            'contact_phone'   => '+34611000014',
            'direction'       => WhatsAppMessage::DIRECTION_OUTBOUND,
            'category'        => WhatsAppMessage::CATEGORY_SERVICE,
            'status'          => WhatsAppMessage::STATUS_SENT,
        ]);

        $job = new \Modules\MetaWhatsApp\Jobs\SendWhatsAppMessage(
            $account->id, $thread->id, '+34611000014'
        );

        PersonalDataErasure::erase('+34611000014');

        // The worker re-runs the job as if the ack never arrived.
        $job->handle();

        $this->assertFalse(
            \App\Thread::where('conversation_id', $thread->conversation_id)
                ->where('type', \App\Thread::TYPE_NOTE)
                ->where('body', 'like', \Modules\MetaWhatsApp\Support\OutboundGuard::NOTE_MARKER . '%')
                ->exists(),
            'a retry of an already-sent message wrote a false "not sent" note'
        );
    }

    /**
     * The inactive-account branch returns before hasContactRoute() is ever
     * reached, straight into recordFailure(). Without its own check, an
     * erasure landing in the same window as an account going inactive (a
     * synchronous 190 deactivates it automatically, and this module has
     * its own UX for exactly that) would still write the erased phone
     * back into a failed-thread-N row, falsifying a receipt already
     * handed over.
     */
    public function test_an_inactive_account_does_not_record_the_erased_phone()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.erasure-inactive', '34611000015', 'hola'));
        $inbound = WhatsAppMessage::where('wamid', 'wamid.erasure-inactive')->first();
        $conversation = \App\Conversation::find($inbound->conversation_id);

        $thread = new \App\Thread();
        $thread->conversation_id = $conversation->id;
        $thread->type            = \App\Thread::TYPE_MESSAGE;
        $thread->status          = $conversation->status;
        $thread->state           = \App\Thread::STATE_PUBLISHED;
        $thread->body            = 'reply queued, then the account went inactive';
        $thread->source_via      = \App\Thread::PERSON_USER;
        $thread->source_type     = \App\Thread::SOURCE_TYPE_WEB;
        $thread->customer_id     = $conversation->customer_id;
        $thread->save();

        // A synchronous 190 deactivates the account automatically; this is
        // the module's own path for that, not a test-only shortcut.
        $account->is_active = false;
        $account->save();

        $job = new \Modules\MetaWhatsApp\Jobs\SendWhatsAppMessage(
            $account->id, $thread->id, '+34611000015'
        );

        PersonalDataErasure::erase('+34611000015');

        $job->handle();

        $this->assertFalse(
            WhatsAppMessage::where('wamid', 'failed-thread-' . $thread->id)->exists(),
            'the inactive-account branch wrote a failed-thread row carrying the erased phone'
        );
        $this->assertFalse(
            WhatsAppMessage::where('contact_phone', '+34611000015')->exists(),
            'the erased phone was written back into the table'
        );
    }

    /**
     * The third way the same row got written back, and this one we made
     * ourselves: deleting a channel (or the mailbox it is attached to)
     * takes its message rows with it, and a job queued before that still
     * carries the phone number. The inactive-account branch it lands in
     * asks OutboundGuard, which used to answer "the phone is still held"
     * because the customer_channel row survives a channel deletion, and
     * then recordFailure() wrote a fresh failed-thread-N row with the
     * real number under the id of an account that no longer exists.
     */
    public function test_a_deleted_channel_does_not_record_the_phone_back()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.erasure-gone', '34611000019', 'hola'));
        $inbound      = WhatsAppMessage::where('wamid', 'wamid.erasure-gone')->first();
        $conversation = \App\Conversation::find($inbound->conversation_id);

        $thread = new \App\Thread();
        $thread->conversation_id = $conversation->id;
        $thread->type            = \App\Thread::TYPE_MESSAGE;
        $thread->status          = $conversation->status;
        $thread->state           = \App\Thread::STATE_PUBLISHED;
        $thread->body            = 'reply queued, then the channel was deleted';
        $thread->source_via      = \App\Thread::PERSON_USER;
        $thread->source_type     = \App\Thread::SOURCE_TYPE_WEB;
        $thread->customer_id     = $conversation->customer_id;
        $thread->save();

        $job = new \Modules\MetaWhatsApp\Jobs\SendWhatsAppMessage(
            $account->id, $thread->id, '+34611000019'
        );

        // Meta is not contacted here: the subscription call belongs to the
        // screens, and this test is about what the queue does afterwards.
        \Modules\MetaWhatsApp\Support\ChannelTeardown::forAccount($account, false);

        $job->handle();

        $this->assertFalse(
            WhatsAppMessage::where('wamid', 'failed-thread-' . $thread->id)->exists(),
            'a row was written under an account that no longer exists'
        );
        $this->assertFalse(
            WhatsAppMessage::where('contact_phone', '+34611000019')->exists(),
            'the phone number was written back into the table the teardown had just cleared'
        );

        $note = \App\Thread::where('conversation_id', $conversation->id)
            ->where('type', \App\Thread::TYPE_NOTE)
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($note, 'the agent was told nothing at all');
        $this->assertStringContainsString('channel of this mailbox was deleted', $note->body);
    }

    /**
     * failed() is the callback the worker invokes after the final retry
     * has exhausted $tries, not a path handle() ever walks again. It does
     * its own idempotency check and called recordFailure() directly, with
     * no erasure check at all: a job that kept failing on a persistent
     * 5xx or network error, with an erasure landing around the last
     * attempt, wrote the erased phone back into a failed-thread-N row the
     * same way the inactive-account branch did.
     */
    public function test_a_permanently_failed_job_does_not_record_the_erased_phone()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.erasure-failed', '34611000016', 'hola'));
        $inbound = WhatsAppMessage::where('wamid', 'wamid.erasure-failed')->first();
        $conversation = \App\Conversation::find($inbound->conversation_id);

        $thread = new \App\Thread();
        $thread->conversation_id = $conversation->id;
        $thread->type            = \App\Thread::TYPE_MESSAGE;
        $thread->status          = $conversation->status;
        $thread->state           = \App\Thread::STATE_PUBLISHED;
        $thread->body            = 'reply that kept failing on a transient error';
        $thread->source_via      = \App\Thread::PERSON_USER;
        $thread->source_type     = \App\Thread::SOURCE_TYPE_WEB;
        $thread->customer_id     = $conversation->customer_id;
        $thread->save();

        // The account stays active throughout: this is the retries-
        // exhausted path, not the inactive-account branch above.
        $job = new \Modules\MetaWhatsApp\Jobs\SendWhatsAppMessage(
            $account->id, $thread->id, '+34611000016'
        );

        PersonalDataErasure::erase('+34611000016');

        // What the worker calls once $tries is exhausted on a persistent
        // transient error.
        $job->failed(new \RuntimeException('persistent transient error'));

        $this->assertFalse(
            WhatsAppMessage::where('wamid', 'failed-thread-' . $thread->id)->exists(),
            'failed() wrote a failed-thread row carrying the erased phone'
        );
        $this->assertFalse(
            WhatsAppMessage::where('contact_phone', '+34611000016')->exists(),
            'the erased phone was written back into the table'
        );
    }

    /**
     * The false nothing, which is the worst output this screen can produce.
     *
     * Deleting the channel or the mailbox takes the module's message rows
     * out (T38) and leaves the contact links in `customer_channel`, which
     * the core's own edit form cannot reach. The search read only the
     * messages, so it answered "this module holds nothing under that
     * identifier" with the number still in a row this screen is the only
     * thing that can remove, and the screen could then never remove it: the
     * button only appears when something was found.
     */
    public function test_a_number_whose_messages_are_gone_is_still_found_and_removed()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.erasure-links', '34611000020', 'hola'));

        \Modules\MetaWhatsApp\Support\ChannelTeardown::forAccount($account, false);

        $this->assertSame(
            0,
            WhatsAppMessage::where('contact_phone', '+34611000020')->count(),
            'the teardown is supposed to have taken the message rows out first'
        );
        $this->assertTrue(
            \App\CustomerChannel::where('channel', WhatsAppAccount::CHANNEL)
                ->where('channel_id', '+34611000020')->exists(),
            'the contact link is what this case is about, and it is not there'
        );

        $summary = PersonalDataErasure::summary('+34611000020');
        $this->assertNotNull($summary, 'the screen answered that it holds nothing while the contact link was there');
        $this->assertSame(1, $summary['channel_rows']);
        $this->assertSame(0, $summary['messages']);

        $receipt = PersonalDataErasure::erase('+34611000020');
        $this->assertSame(1, $receipt['channel_rows']);
        $this->assertFalse(
            \App\CustomerChannel::where('channel', WhatsAppAccount::CHANNEL)
                ->where('channel_id', '+34611000020')->exists()
        );
    }

    /**
     * The number this module itself writes onto the customer record.
     *
     * `customers.phones` is where findOrCreateCustomer() puts it when it
     * creates the person, and it is the column `Customer::byPhone()`
     * searches, so a number left there goes on resolving to them: the
     * receipt said the identifiers were gone while the next message from
     * that number would have found this record again. `customers.channel_id`
     * is the same shape, written by the core's Customer::addChannel() and
     * cleared by nothing.
     */
    public function test_the_number_the_module_wrote_on_the_customer_record_is_removed()
    {
        $account = $this->createTestAccount();
        $this->runJob($account, $this->inboundPayload($account, 'wamid.erasure-rec', '34611000021', 'hola'));

        $customer = \App\Customer::getCustomerByChannel(WhatsAppAccount::CHANNEL, '+34611000021');
        $this->assertNotNull($customer);
        $this->assertContains(
            '+34611000021',
            array_column($customer->getPhones(), 'value'),
            'the module is supposed to have written the number on the record it created'
        );

        $summary = PersonalDataErasure::summary('+34611000021');
        $this->assertSame(1, $summary['records'], 'the screen did not say the record carries the number');

        $receipt = PersonalDataErasure::erase('+34611000021');

        $this->assertSame(1, $receipt['records']);
        $fresh = \App\Customer::find($customer->id);
        $this->assertNotContains(
            '+34611000021',
            array_column($fresh->getPhones(), 'value'),
            'the number stayed on the record, where Customer::byPhone() keeps finding the person'
        );
        $this->assertEmpty(
            \Modules\MetaWhatsApp\Support\CustomerMatcher::matchingIds('+34611000021'),
            'the number still resolves to somebody after a receipt said it was gone'
        );
        $this->assertNull($fresh->channel_id, "the core's channel flag kept the erased identifier");
    }

    /** Every other number on the record is somebody's work, and stays. */
    public function test_erasure_leaves_the_records_other_numbers_alone()
    {
        $account  = $this->createTestAccount();
        $customer = new \App\Customer();
        $customer->first_name = 'Two numbers';
        $customer->setPhones([
            ['value' => '+34930000000', 'type' => \App\Customer::PHONE_TYPE_WORK],
            ['value' => '+34611000022', 'type' => \App\Customer::PHONE_TYPE_MOBILE],
        ]);
        $customer->save();
        $customer->addChannel(WhatsAppAccount::CHANNEL, '+34611000022');
        $this->row($account, ['contact_phone' => '+34611000022']);

        PersonalDataErasure::erase('+34611000022');

        $phones = array_column(\App\Customer::find($customer->id)->getPhones(), 'value');
        $this->assertContains('+34930000000', $phones, 'a number the request said nothing about was removed');
        $this->assertNotContains('+34611000022', $phones);
    }

    /**
     * A business-scoped id is not read as a phone number, however numeric it
     * looks. Stripping the separators out of 'US.34611222333' leaves the
     * digits of a real number, and treating that as one is how a message
     * once landed in the conversation of whoever owns it. So the record
     * cleanup asks where an identifier is held rather than how it looks.
     */
    public function test_a_numeric_business_scoped_id_does_not_take_a_phone_off_a_record()
    {
        $account  = $this->createTestAccount();
        $customer = new \App\Customer();
        $customer->first_name = 'Someone else';
        $customer->setPhones([
            ['value' => '+34611000023', 'type' => \App\Customer::PHONE_TYPE_MOBILE],
        ]);
        $customer->save();

        // A contact known only by a business-scoped id whose digits are that
        // other person's number.
        $this->row($account, ['contact_user_id' => 'US.34611000023']);

        PersonalDataErasure::erase('US.34611000023');

        $this->assertContains(
            '+34611000023',
            array_column(\App\Customer::find($customer->id)->getPhones(), 'value'),
            "another person's phone was taken off their record by a business-scoped id that looked like it"
        );
    }

    /**
     * The trap the design walked away from: customer.deleting fires on a
     * merge, not on "forget this person". Hooking it would wipe the
     * identity of someone who is still a customer. A real merge, not a
     * hand-fired event, so this also covers the rest of the merge flow.
     */
    public function test_a_real_customer_merge_does_not_erase_anything()
    {
        $account = $this->createTestAccount();
        $row = $this->row($account, ['contact_phone' => '+34611000008', 'contact_user_id' => 'BSUID-MERGE']);

        $keep = new \App\Customer();
        $keep->first_name = 'Keep';
        $keep->save();
        $keep->addChannel(WhatsAppAccount::CHANNEL, '+34611000008');

        $absorb = new \App\Customer();
        $absorb->first_name = 'Absorb';
        $absorb->save();

        $keep->mergeWith($absorb);

        $fresh = $row->fresh();
        $this->assertEquals('+34611000008', $fresh->contact_phone, 'a merge erased the phone');
        $this->assertEquals('BSUID-MERGE', $fresh->contact_user_id, 'a merge erased the BSUID');
        $this->assertTrue(
            \App\CustomerChannel::where('channel', WhatsAppAccount::CHANNEL)
                ->where('channel_id', '+34611000008')->exists(),
            'a merge removed the channel row'
        );
    }

    /**
     * What happens when the person comes back.
     *
     * Albert's reading of the right, and the one this behaviour matches: a
     * person asks for erasure so that we cannot contact them, and if it is
     * they who write to us afterwards, that is a new exchange they started.
     * The ICO puts the same thing in terms of scope: the right applies to the
     * data held when the request arrives and not to data created later.
     *
     * So the module neither refuses the message nor hands the person their
     * old history back. The identifiers are gone, nothing matches, and a
     * fresh customer and a fresh conversation are what the next message
     * makes. The old record keeps the number as its visible name, which this
     * module wrote and does not rewrite, and docs/personal-data.md says so
     * on the receipt rather than here.
     */
    public function test_a_person_who_writes_again_after_an_erasure_starts_from_nothing()
    {
        $account = $this->createTestAccount();

        $this->runJob($account, $this->inboundPayload($account, 'wamid.gone-before', '34611777001', 'first message'));
        $before         = WhatsAppMessage::where('wamid', 'wamid.gone-before')->first();
        $oldConversation = \App\Conversation::find($before->conversation_id);
        $oldCustomerId   = $oldConversation->customer_id;

        PersonalDataErasure::erase('+34611777001');

        $this->runJob($account, $this->inboundPayload($account, 'wamid.gone-after', '34611777001', 'i am back'));
        $after = WhatsAppMessage::where('wamid', 'wamid.gone-after')->first();

        $this->assertNotNull($after, 'the message of someone who had been erased was not filed at all');
        $this->assertNotEquals(
            $oldCustomerId,
            \App\Conversation::find($after->conversation_id)->customer_id,
            'the new message was filed under the record the erasure had just emptied'
        );
        $this->assertNotEquals(
            $before->conversation_id,
            $after->conversation_id,
            'the new message reopened the erased conversation, handing the person their old history back'
        );
        $this->assertEquals(
            1,
            \App\Thread::where('conversation_id', $after->conversation_id)->count(),
            'the conversation the returning person landed in carries more than their new message'
        );
    }

    /**
     * And the identifiers really are what stops the match, rather than luck:
     * the same message filed before the erasure does reuse the record.
     */
    public function test_the_same_message_before_an_erasure_does_reuse_the_record()
    {
        $account = $this->createTestAccount();

        $this->runJob($account, $this->inboundPayload($account, 'wamid.kept-first', '34611777002', 'first message'));
        $first = WhatsAppMessage::where('wamid', 'wamid.kept-first')->first();

        $this->runJob($account, $this->inboundPayload($account, 'wamid.kept-second', '34611777002', 'and another'));
        $second = WhatsAppMessage::where('wamid', 'wamid.kept-second')->first();

        $this->assertEquals(
            $first->conversation_id,
            $second->conversation_id,
            'two messages from one number land in different conversations, so the test above proves nothing'
        );
    }

    // -----------------------------------------------------------------
    // The name, which is the most visible copy of the identity
    // -----------------------------------------------------------------

    protected function marker(): string
    {
        return __('metawhatsapp::metawhatsapp.erased_contact_name');
    }

    protected function customerNamed(string $name, ?string $surname = null): \App\Customer
    {
        $customer = new \App\Customer();
        $customer->first_name = $name;
        if ($surname !== null) {
            $customer->last_name = $surname;
        }
        $customer->save();

        return $customer;
    }

    /**
     * The case this exists for: the module names a customer it creates after
     * the number, so after an erasure the number was still the label on the
     * customer list, in search results and on every conversation in the
     * list, under a receipt that had just said the identity was gone.
     */
    public function test_a_record_whose_whole_name_is_the_erased_number_is_renamed()
    {
        $account  = $this->createTestAccount();
        $this->row($account, ['contact_phone' => '+34611000031']);
        $customer = $this->customerNamed('+34611000031');
        $customer->addChannel(WhatsAppAccount::CHANNEL, '+34611000031');

        $receipt = PersonalDataErasure::erase('+34611000031');

        $this->assertEquals($this->marker(), $customer->fresh()->first_name, 'the number is still the visible name');
        $this->assertEquals(1, $receipt['names'], 'the receipt does not count the record it renamed');
    }

    /**
     * The screen says how many of the records it is about to change hold
     * something besides this identity.
     *
     * The erasure reaches every record that carries the number, and not only
     * the ones the module wrote, because the column it searches is the one
     * Customer::byPhone() searches: a number left on somebody else's record
     * goes on resolving to this person, so the erasure would be incomplete
     * in the one way that matters here. The cost is that an administrator's
     * own contact can be one of them, and the number they see before the
     * button never said so.
     *
     * "Written by the module" is not a question the data can answer. When an
     * inbound message lands on a record that already existed, the core's own
     * addChannel() puts the same channel flag on it as on a record the module
     * created, and an agent can rename either. What the data does answer is
     * whether the record holds anything else: another number, an e-mail, or
     * a name somebody typed. That is the one that tells an administrator
     * whether they are looking at their own CRM contact.
     */
    public function test_the_screen_counts_the_records_that_hold_other_data_too()
    {
        $account = $this->createTestAccount();
        $this->row($account, ['contact_phone' => '+34611000041']);

        // What the module writes: the number as the name, and nothing else.
        $ours = $this->customerNamed('+34611000041');
        $ours->addChannel(WhatsAppAccount::CHANNEL, '+34611000041');

        // What an administrator writes: a person, with a second number.
        $theirs = $this->customerNamed('Imported', 'Contact');
        $theirs->setPhones([
            ['value' => '+34611000041', 'type' => \App\Customer::PHONE_TYPE_WORK],
            ['value' => '+34655000099', 'type' => \App\Customer::PHONE_TYPE_MOBILE],
        ]);
        $theirs->save();

        $summary = PersonalDataErasure::summary('+34611000041');

        $this->assertEquals(2, $summary['records'], 'the screen did not reach both records');
        $this->assertEquals(
            1,
            $summary['records_other_data'],
            'the screen did not say that one of the records it is about to change holds other data'
        );

        $receipt = PersonalDataErasure::erase('+34611000041');

        $this->assertEquals(1, $receipt['records_other_data'], 'the receipt does not say it either');

        // And what it did to that record: the erased number only.
        $kept = array_column($theirs->fresh()->getPhones(), 'value');
        $this->assertEquals(['+34655000099'], $kept, 'the erasure took a number it was not asked about');
        $this->assertEquals('Imported', $theirs->fresh()->first_name, 'a name somebody typed was renamed');
    }

    /**
     * A record can hold a name without holding a first name.
     *
     * The figure asked only about the first name, so an imported contact
     * filed under a surname alone answered "this record is only this
     * identity" and the screen reported none of the matched records as
     * somebody else's. That is the one question the figure exists to answer,
     * and the button after it cannot be undone.
     */
    public function test_a_record_with_only_a_surname_counts_as_holding_other_data()
    {
        $account = $this->createTestAccount();
        $this->row($account, ['contact_phone' => '+34611000043']);

        $imported = $this->customerNamed('', 'Garcia');
        $imported->setPhones([['value' => '+34611000043', 'type' => \App\Customer::PHONE_TYPE_WORK]]);
        $imported->save();

        $summary = PersonalDataErasure::summary('+34611000043');

        $this->assertEquals(1, $summary['records'], 'the record was not reached at all');
        $this->assertEquals(
            1,
            $summary['records_other_data'],
            'a surname somebody typed was not counted as other data on the record'
        );
    }

    /**
     * The search and the rename have to ask the same question, and the
     * question is about the name with its edges trimmed."""
     *
     * A record reachable only by its name is the case the search exists for:
     * the file says so a few lines above the query, because a run of the
     * earlier version of this screen left exactly those behind. The search
     * asked the database for the name as written while the rename trimmed
     * before comparing, so a name with stray whitespace, from a typo or an
     * import, was found by neither the screen nor the erasure: the number
     * stayed visible as the label in the customer list under a receipt that
     * said the identity was gone.
     */
    public function test_a_record_named_after_the_number_with_stray_whitespace_is_still_reached()
    {
        $account = $this->createTestAccount();
        $this->row($account, ['contact_phone' => '+34611000037']);

        // Nothing but the name points at the identifier: no phone entry on
        // the record and no contact link, which is the shape left over from
        // the earlier version of this screen.
        $customer = $this->customerNamed(' +34611000037 ');

        $summary = PersonalDataErasure::summary('+34611000037');
        $this->assertEquals(
            1,
            $summary['records'],
            'the screen did not count a record whose name is the number it is about to erase'
        );

        $receipt = PersonalDataErasure::erase('+34611000037');

        $this->assertEquals(
            $this->marker(),
            $customer->fresh()->first_name,
            'the number is still the visible name on the record'
        );
        $this->assertEquals(1, $receipt['names'], 'the receipt does not count the record it renamed');
    }

    /** The same for the other shape the module writes, a business-scoped id. */
    public function test_a_record_named_after_a_business_scoped_id_is_renamed()
    {
        $account  = $this->createTestAccount();
        $this->row($account, ['contact_user_id' => 'BSUID-NAMED']);
        $customer = $this->customerNamed('BSUID-NAMED');
        $customer->addChannel(WhatsAppAccount::CHANNEL_BSUID, 'BSUID-NAMED');

        PersonalDataErasure::erase('BSUID-NAMED');

        $this->assertEquals($this->marker(), $customer->fresh()->first_name);
    }

    /**
     * And the limit, which is the whole reason this is safe to do: a name
     * somebody typed is theirs, and renaming it would be this module
     * overwriting an agent's work on a record it may never have created.
     */
    public function test_a_name_somebody_typed_is_left_alone()
    {
        $account  = $this->createTestAccount();
        $this->row($account, ['contact_phone' => '+34611000032']);
        $customer = $this->customerNamed('Marta Puig');
        $customer->addChannel(WhatsAppAccount::CHANNEL, '+34611000032');

        $receipt = PersonalDataErasure::erase('+34611000032');

        $this->assertEquals('Marta Puig', $customer->fresh()->first_name, 'a name an agent wrote was overwritten');
        $this->assertEquals(0, $receipt['names'], 'the receipt claims a rename that did not happen');
    }

    /**
     * A surname means the record is not one of ours: the module writes the
     * identifier as the whole name and never a surname, so anything there
     * came from somewhere else and the first name is not ours to judge.
     */
    public function test_a_number_with_a_surname_beside_it_is_left_alone()
    {
        $account  = $this->createTestAccount();
        $this->row($account, ['contact_phone' => '+34611000033']);
        $customer = $this->customerNamed('+34611000033', 'Puig');
        $customer->addChannel(WhatsAppAccount::CHANNEL, '+34611000033');

        PersonalDataErasure::erase('+34611000033');

        $this->assertEquals('+34611000033', $customer->fresh()->first_name, 'a record with a surname was renamed');
    }

    /**
     * And the search and the rename have to ask the same question. A record
     * with a surname is not ours to rename, so the screen must not report it
     * as something it holds, or the receipt would promise a rename that
     * never arrives.
     */
    public function test_a_record_with_a_surname_is_not_even_reported_as_held()
    {
        $this->customerNamed('+34611000035', 'Puig');

        $this->assertNull(
            PersonalDataErasure::summary('+34611000035'),
            'the screen reports holding a record whose name it is going to leave exactly as it is'
        );
    }

    /**
     * Records that v3.0.0 erased keep the name, and no migration can reach
     * them: a migration cannot tell a name that is a number because the
     * person was erased from a name that is a number because they write
     * every day. Asking for the identifier again says which one is meant,
     * so the search looks at the name too and a second run finishes the job.
     */
    public function test_asking_again_reaches_a_record_the_earlier_version_left_named()
    {
        $customer = $this->customerNamed('+34611000034');

        // The state v3.0.0 left behind: no message rows, no channel link, no
        // phone on the record, and the number still the name.
        $receipt = PersonalDataErasure::erase('+34611000034');

        $this->assertEquals($this->marker(), $customer->fresh()->first_name);
        $this->assertEquals(1, $receipt['names']);
        $this->assertEquals(0, $receipt['messages'], 'the fixture is not the already-erased state it claims to be');
        $this->assertEquals(0, $receipt['channel_rows'], 'the fixture is not the already-erased state it claims to be');
    }
}
