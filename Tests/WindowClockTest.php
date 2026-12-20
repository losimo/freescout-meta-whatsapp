<?php

namespace Modules\MetaWhatsApp\Tests;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;

/**
 * Clock A: the real 24h window from Meta's rule, always visible in the
 * conversation. Deliberately independent from Clock B (the internal,
 * configurable `template_threshold_minutes` that already exists) — see
 * test_clock_a_ignores_clock_bs_threshold below and
 * docs/superpowers/specs/2026-09-23-metawhatsapp-window-clock-design.md §2.
 */
class WindowClockTest extends TestCase
{
    use DatabaseTransactions;

    public function test_no_inbound_ever_returns_null()
    {
        $account = $this->createTestAccount();

        $this->assertNull(WhatsAppMessage::realWindowRemainingMinutes(555001, $account));
    }

    public function test_inbound_one_minute_ago_leaves_almost_24h()
    {
        $account = $this->createTestAccount();
        $this->makeInbound($account, 555002, now()->subMinute());

        $remaining = WhatsAppMessage::realWindowRemainingMinutes(555002, $account);

        $this->assertGreaterThanOrEqual(1438, $remaining);
        $this->assertLessThanOrEqual(1439, $remaining);
    }

    public function test_inbound_23h55_ago_leaves_under_an_hour()
    {
        $account = $this->createTestAccount();
        $this->makeInbound($account, 555003, now()->subHours(23)->subMinutes(55));

        $remaining = WhatsAppMessage::realWindowRemainingMinutes(555003, $account);

        $this->assertGreaterThanOrEqual(4, $remaining);
        $this->assertLessThanOrEqual(5, $remaining);
    }

    public function test_inbound_over_24h_ago_is_negative()
    {
        $account = $this->createTestAccount();
        $this->makeInbound($account, 555004, now()->subHours(25));

        $this->assertLessThan(0, WhatsAppMessage::realWindowRemainingMinutes(555004, $account));
    }

    public function test_describe_far_from_closing_shows_hours_and_minutes()
    {
        $described = \Modules\MetaWhatsApp\Support\WindowClock::describe(119);

        $this->assertFalse($described['closing_soon']);
        $this->assertEquals(
            __('metawhatsapp::metawhatsapp.window_clock_open'),
            $described['state_label']
        );
        $this->assertEquals(
            __('metawhatsapp::metawhatsapp.window_clock_hours_minutes_left', ['hours' => 1, 'minutes' => 59]),
            $described['countdown_label']
        );
    }

    public function test_describe_whole_hour_omits_the_zero_minutes()
    {
        $described = \Modules\MetaWhatsApp\Support\WindowClock::describe(120);

        $this->assertEquals(
            __('metawhatsapp::metawhatsapp.window_clock_hours_left', ['hours' => 2]),
            $described['countdown_label']
        );
    }

    public function test_describe_at_the_boundary_is_closing_soon_in_minutes()
    {
        $described = \Modules\MetaWhatsApp\Support\WindowClock::describe(60);

        $this->assertTrue($described['closing_soon']);
        $this->assertEquals(
            __('metawhatsapp::metawhatsapp.window_clock_closing_soon'),
            $described['state_label']
        );
        $this->assertEquals(
            __('metawhatsapp::metawhatsapp.window_clock_minutes_left', ['minutes' => 60]),
            $described['countdown_label']
        );
    }

    public function test_describe_under_an_hour_shows_exact_minutes()
    {
        $described = \Modules\MetaWhatsApp\Support\WindowClock::describe(42);

        $this->assertTrue($described['closing_soon']);
        $this->assertEquals(
            __('metawhatsapp::metawhatsapp.window_clock_minutes_left', ['minutes' => 42]),
            $described['countdown_label']
        );
    }

    /**
     * The independence guarded in the spec §2: moving Clock B's threshold
     * must never change Clock A's value. If someone ever couples them by
     * accident (e.g. reusing a variable), this test breaks.
     */
    public function test_clock_a_ignores_clock_bs_threshold()
    {
        $account = $this->createTestAccount();
        $this->makeInbound($account, 555010, now()->subMinutes(30));

        $account->template_threshold_minutes = 5;
        $account->save();
        $withLowThreshold = WhatsAppMessage::realWindowRemainingMinutes(555010, $account);

        $account->template_threshold_minutes = 1440;
        $account->save();
        $withHighThreshold = WhatsAppMessage::realWindowRemainingMinutes(555010, $account);

        $this->assertEquals($withLowThreshold, $withHighThreshold);
    }

    /**
     * WindowClock::describe(int) takes only a raw int, so at the API level
     * it already cannot accept Clock B's account/threshold. This guard makes
     * sure nobody adds that coupling later by reaching into WhatsAppAccount
     * or the threshold setting from inside the class body.
     */
    public function test_window_clock_source_never_references_clock_b()
    {
        $source = $this->sourceWithoutComments(file_get_contents(__DIR__ . '/../Support/WindowClock.php'));

        $this->assertStringNotContainsString(
            'windowExpired',
            $source,
            'WindowClock must not reference windowExpired() (independence from Clock B)'
        );

        $this->assertStringNotContainsString(
            'template_threshold_minutes',
            $source,
            'WindowClock must not reference template_threshold_minutes (independence from Clock B)'
        );

        $this->assertStringNotContainsString(
            'WhatsAppAccount',
            $source,
            'WindowClock must not reference WhatsAppAccount (independence from Clock B)'
        );
    }

    private function sourceWithoutComments(string $source): string
    {
        $code = '';

        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    continue;
                }
                $code .= $token[1];
                continue;
            }
            $code .= $token;
        }

        return $code;
    }

    public function test_partial_renders_open_state_with_tooltip()
    {
        $html = \View::make('metawhatsapp::partials/window_clock', [
            'remainingMinutes' => 119,
        ])->render();

        $this->assertStringContainsString(__('metawhatsapp::metawhatsapp.window_clock_open'), $html);
        $this->assertStringContainsString('1 h 59', $html);
        $this->assertStringContainsString(e(__('metawhatsapp::metawhatsapp.window_clock_tooltip')), $html);
        $this->assertStringNotContainsString('metawhatsapp-window-clock-warning', $html);
    }

    public function test_partial_renders_closing_soon_with_warning_class()
    {
        $html = \View::make('metawhatsapp::partials/window_clock', [
            'remainingMinutes' => 42,
        ])->render();

        $this->assertStringContainsString(__('metawhatsapp::metawhatsapp.window_clock_closing_soon'), $html);
        $this->assertStringContainsString('metawhatsapp-window-clock-warning', $html);
    }

    public function test_partial_embeds_the_svg_without_an_external_request()
    {
        $html = \View::make('metawhatsapp::partials/window_clock', [
            'remainingMinutes' => 119,
        ])->render();

        $this->assertStringContainsString('<svg', $html);
        $this->assertStringNotContainsString('http', $html);
    }

    /**
     * aria-label overrides an element's visible text content in the
     * accessible-name computation, so a screen reader would announce only
     * the tooltip and never the countdown itself — the entire point of the
     * feature. The explanation instead goes in an .sr-only span, read
     * after the visible countdown text, not instead of it.
     */
    public function test_partial_does_not_hide_the_countdown_behind_aria_label()
    {
        $html = \View::make('metawhatsapp::partials/window_clock', [
            'remainingMinutes' => 119,
        ])->render();

        $this->assertStringNotContainsString('aria-label=', $html);
        $this->assertStringContainsString(__('metawhatsapp::metawhatsapp.window_clock_open'), $html);
        $this->assertStringContainsString('1 h 59', $html);

        $this->assertMatchesRegularExpression(
            '/<span class="sr-only">\s*' . preg_quote(e(__('metawhatsapp::metawhatsapp.window_clock_tooltip')), '/') . '\s*<\/span>/',
            $html
        );
    }

    private function makeInbound($account, int $conversationId, $createdAt): WhatsAppMessage
    {
        $message = new WhatsAppMessage();
        $message->account_id      = $account->id;
        $message->conversation_id = $conversationId;
        $message->direction       = WhatsAppMessage::DIRECTION_INBOUND;
        $message->wamid            = 'wamid.clock-' . $conversationId;
        $message->status            = WhatsAppMessage::STATUS_RECEIVED;
        $message->save();
        $message->created_at = $createdAt;
        $message->save();

        return $message;
    }

    /**
     * The clock now lives on conversation.after_subject (never collapsed
     * behind Chat Mode's "Show Details" — v2.0.1 finding #2), while the
     * banner stays on conversation.after_subject_block. Both assertions
     * below establish that the two hooks agree: the clock fires and the
     * banner hook stays silent for the very same open-window scenario.
     */
    public function test_hook_renders_the_clock_for_an_open_window_and_not_the_banner()
    {
        $account = $this->createTestAccount();
        $this->makeInbound($account, 555020, now()->subMinutes(30));
        $conversation = $this->fakeConversation(555020);

        $clockHtml = $this->renderAfterSubject($conversation, $account);
        $this->assertStringContainsString(__('metawhatsapp::metawhatsapp.window_clock_open'), $clockHtml);
        $this->assertStringNotContainsString(__('metawhatsapp::metawhatsapp.window_expired_notice'), $clockHtml);

        $bannerHtml = $this->renderAfterSubjectBlock($conversation, $account);
        $this->assertSame('<div id="metawhatsapp-window-banner"></div>', $bannerHtml);
    }

    /**
     * Mirror of the above for the closed-window case: the banner hook
     * renders it, and the clock hook stays silent for the same scenario.
     */
    public function test_hook_renders_only_the_banner_once_the_real_window_is_closed()
    {
        $account = $this->createTestAccount();
        $this->makeInbound($account, 555021, now()->subHours(25));
        $conversation = $this->fakeConversation(555021);

        $bannerHtml = $this->renderAfterSubjectBlock($conversation, $account);
        $this->assertStringContainsString(__('metawhatsapp::metawhatsapp.window_expired_notice'), $bannerHtml);
        $this->assertStringNotContainsString(__('metawhatsapp::metawhatsapp.window_clock_open'), $bannerHtml);
        $this->assertStringNotContainsString(__('metawhatsapp::metawhatsapp.window_clock_closing_soon'), $bannerHtml);

        // CollisionDetection also listens on conversation.after_subject
        // (unrelated to this module), so the hook's total output isn't
        // empty — only assert our own clock markup is absent from it.
        $clockHtml = $this->renderAfterSubject($conversation, $account);
        $this->assertStringNotContainsString(__('metawhatsapp::metawhatsapp.window_clock_open'), $clockHtml);
        $this->assertStringNotContainsString(__('metawhatsapp::metawhatsapp.window_clock_closing_soon'), $clockHtml);
    }

    public function test_hook_renders_nothing_for_a_conversation_outside_the_module()
    {
        $conversation = $this->fakeConversation(555022);

        $this->assertSame('', $this->renderAfterSubjectBlock($conversation, null));

        // conversation.after_subject also carries CollisionDetection's
        // listener, so assert absence of our own markup, not an empty
        // string overall.
        $clockHtml = $this->renderAfterSubject($conversation, null);
        $this->assertStringNotContainsString(__('metawhatsapp::metawhatsapp.window_clock_open'), $clockHtml);
        $this->assertStringNotContainsString(__('metawhatsapp::metawhatsapp.window_clock_closing_soon'), $clockHtml);
    }

    /**
     * Issue #29: an inactive channel must show the banner (not the clock)
     * even when the window is still open by Meta's real rule — it's
     * exactly when an agent believes the channel works and replies
     * normally that a silent delivery failure goes unnoticed.
     */
    public function test_hook_renders_the_banner_not_the_clock_when_channel_inactive_but_window_open()
    {
        $account = $this->createTestAccount(['is_active' => false]);
        $this->makeInbound($account, 555023, now()->subMinutes(30));
        $conversation = $this->fakeConversation(555023);

        $bannerHtml = $this->renderAfterSubjectBlock($conversation, $account);
        $this->assertStringContainsString(__('metawhatsapp::metawhatsapp.account_inactive_banner'), $bannerHtml);

        $clockHtml = $this->renderAfterSubject($conversation, $account);
        $this->assertStringNotContainsString(__('metawhatsapp::metawhatsapp.window_clock_open'), $clockHtml);
        $this->assertStringNotContainsString(__('metawhatsapp::metawhatsapp.window_clock_closing_soon'), $clockHtml);
    }

    /**
     * The banner hook must now ALWAYS emit the wrapper div when an account
     * exists, even with nothing to show inside — the JS (Task 3) needs a
     * stable element to swap content into later, regardless of what state
     * the page was in at load time.
     */
    public function test_banner_hook_always_emits_the_wrapper_div_when_an_account_exists()
    {
        $account = $this->createTestAccount();
        $this->makeInbound($account, 555030, now()->subMinutes(30));
        $conversation = $this->fakeConversation(555030);

        $bannerHtml = $this->renderAfterSubjectBlock($conversation, $account);

        $this->assertSame('<div id="metawhatsapp-window-banner"></div>', $bannerHtml);
    }

    /**
     * Mirror for the clock hook: the wrapper must be present even when
     * there's nothing to show (window closed), so a later live refresh can
     * still find somewhere to put a fresh clock if the window reopens.
     */
    public function test_clock_hook_always_emits_the_wrapper_div_when_an_account_exists()
    {
        $account = $this->createTestAccount();
        $this->makeInbound($account, 555031, now()->subHours(25));
        $conversation = $this->fakeConversation(555031);

        $clockHtml = $this->renderAfterSubject($conversation, $account);

        $this->assertStringContainsString('<div id="metawhatsapp-window-clock-wrapper"', $clockHtml);
        $this->assertStringNotContainsString(__('metawhatsapp::metawhatsapp.window_clock_open'), $clockHtml);

        // The sole bridge from this PHP-rendered page to window-state.js's
        // fetch calls (#41/#42 live refresh). It lives on the outer wrapper,
        // so it's emitted regardless of open/closed state — asserted here on
        // the closed-window case precisely because that's the one with the
        // least other markup to accidentally keep this test green.
        $this->assertStringContainsString('data-window-state-url="', $clockHtml);
        $this->assertStringContainsString('/window-state', $clockHtml);
    }

    /**
     * WindowState::renderClock()/renderBanner() must agree with the hooks
     * that already-tested behavior above didn't just move the goalposts:
     * same open-window scenario, same split (clock yes, banner no).
     */
    public function test_window_state_render_clock_and_render_banner_agree_with_the_hooks()
    {
        $account = $this->createTestAccount();
        $this->makeInbound($account, 555032, now()->subMinutes(30));
        $conversation = $this->fakeConversation(555032);

        $clockHtml = \Modules\MetaWhatsApp\Support\WindowState::renderClock($conversation, $account);
        $this->assertStringContainsString(__('metawhatsapp::metawhatsapp.window_clock_open'), $clockHtml);

        $bannerHtml = \Modules\MetaWhatsApp\Support\WindowState::renderBanner($conversation, $account);
        $this->assertSame('', $bannerHtml);
    }

    public function test_window_state_render_banner_matches_the_expired_window_case()
    {
        $account = $this->createTestAccount();
        $this->makeInbound($account, 555033, now()->subHours(25));
        $conversation = $this->fakeConversation(555033);

        $bannerHtml = \Modules\MetaWhatsApp\Support\WindowState::renderBanner($conversation, $account);
        $this->assertStringContainsString(__('metawhatsapp::metawhatsapp.window_expired_notice'), $bannerHtml);

        $clockHtml = \Modules\MetaWhatsApp\Support\WindowState::renderClock($conversation, $account);
        $this->assertSame('', $clockHtml);
    }

    /**
     * The clock partial must carry data-expires-at plus the raw,
     * already-translated templates (with their :placeholder markers
     * intact) for JS to do its own arithmetic — never a format JS has to
     * reimplement. Checked in every locale the module writes itself, not just
     * English (spec §8, item 1): a JS-side reformat bug would otherwise only
     * show up for non-English users.
     */
    public function test_clock_partial_carries_data_attributes_for_js_in_every_locale()
    {
        foreach (['en', 'es', 'ca', 'sk'] as $locale) {
            app()->setLocale($locale);

            $html = \View::make('metawhatsapp::partials/window_clock', [
                'remainingMinutes' => 119,
            ])->render();

            $this->assertStringContainsString('id="metawhatsapp-window-clock"', $html);
            $this->assertStringContainsString('data-expires-at="', $html);
            $this->assertStringContainsString(
                'data-label-open="' . e(__('metawhatsapp::metawhatsapp.window_clock_open')) . '"',
                $html
            );
            $this->assertStringContainsString(
                'data-label-closing="' . e(__('metawhatsapp::metawhatsapp.window_clock_closing_soon')) . '"',
                $html
            );
            $this->assertStringContainsString(
                'data-template-minutes="' . e(__('metawhatsapp::metawhatsapp.window_clock_minutes_left')) . '"',
                $html
            );
            $this->assertStringContainsString(
                'data-template-hours="' . e(__('metawhatsapp::metawhatsapp.window_clock_hours_left')) . '"',
                $html
            );
            $this->assertStringContainsString(
                'data-template-hours-minutes="' . e(__('metawhatsapp::metawhatsapp.window_clock_hours_minutes_left')) . '"',
                $html
            );
            $this->assertStringContainsString('id="metawhatsapp-window-clock-text"', $html);
        }

        app()->setLocale('en');
    }

    private function fakeConversation(int $id): \App\Conversation
    {
        $conversation = new \App\Conversation();
        $conversation->id = $id;

        return $conversation;
    }

    private function renderAfterSubjectBlock(\App\Conversation $conversation, $account): string
    {
        ob_start();
        \Eventy::action('conversation.after_subject_block', $conversation, $account ? $account->mailbox : new \App\Mailbox());
        return ob_get_clean();
    }

    private function renderAfterSubject(\App\Conversation $conversation, $account): string
    {
        ob_start();
        \Eventy::action('conversation.after_subject', $conversation, $account ? $account->mailbox : new \App\Mailbox());
        return ob_get_clean();
    }
}
