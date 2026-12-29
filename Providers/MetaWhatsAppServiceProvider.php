<?php

namespace Modules\MetaWhatsApp\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Support\ConversationAccount;
use Modules\MetaWhatsApp\Support\DatabaseErrors;
use Modules\MetaWhatsApp\Support\IdentityChangeAudit;

require_once __DIR__ . '/../vendor/autoload.php';

// The module's alias, once, as FreeScout's module development guide asks
// (#72). The namespace for config, views and translations and the public path
// of the scripts are all built from it. Guarded because phpunit loads this file
// in a process where it may already be defined.
if (!defined('METAWHATSAPP_MODULE')) {
    define('METAWHATSAPP_MODULE', 'metawhatsapp');
}

class MetaWhatsAppServiceProvider extends ServiceProvider
{
    /**
     * Answers that do not change inside one request, kept for that request
     * only (#54). See remembered().
     *
     * @var \Illuminate\Http\Request|null
     */
    private $rememberedFor = null;

    /** @var array */
    private $remembered = [];

    public function boot()
    {
        $this->registerViews();
        $this->registerTranslations();
        $this->loadMigrationsFrom(__DIR__ . '/../Database/Migrations');
        $this->registerMiddleware();
        $this->hooks();
    }

    /**
     * Issue #44. The core has no Eventy hook inside
     * ConversationsController@create and no filter on its route, so the only
     * way to refuse starting a conversation in a WhatsApp mailbox is from the
     * middleware stack. Pushed onto the `web` group rather than declared on a
     * route, because the route being guarded belongs to the core.
     */
    protected function registerMiddleware()
    {
        $this->app['router']->pushMiddlewareToGroup(
            'web',
            \Modules\MetaWhatsApp\Http\Middleware\RefuseNewConversation::class
        );
    }

    public function register()
    {
        $this->mergeConfigFrom(__DIR__ . '/../Config/config.php', METAWHATSAPP_MODULE);
    }

    protected function hooks()
    {
        // Every listener below is registered through DatabaseErrors::hook():
        // each runs inside an agent's request or a core job, whose handler
        // would report a failed query with the values of its statement, phone
        // numbers and Meta's message IDs among them (3.8.0). A guard in
        // Tests/RegressionGuardsTest.php fails on one that is not.

        // An agent's "Change customer" on a WhatsApp conversation (#76): the
        // number that wrote is the fact and the card is what the agent
        // corrected, so the identifier follows the conversation to the new
        // customer, and the core's column keeps the number our replies go
        // to. CustomerChange says what it does and what it leaves (steps 5
        // and 6 stay open on #76).
        //
        // A Laravel event and not an Eventy action, because the core offers
        // no action here. Registering by class name does not autoload
        // anything, so it is safe on a core where the event does not exist:
        // it simply never fires.
        \Event::listen(\App\Events\ConversationCustomerChanged::class, DatabaseErrors::hook('ConversationCustomerChanged', function ($event) {
            // An agent's change only. The core fires the same event when an
            // e-mail arrives from an address the conversation did not have
            // (FetchEmails.php:1699, by_user null): with the e-mail copy on, a
            // colleague replying to a forwarded mail would otherwise take the
            // person's WhatsApp number (whole-release review of 3.3.0).
            if (empty($event->conversation) || empty($event->by_user)) {
                return;
            }
            // Caught, because this runs inside the agent's own action: a
            // failure here must not turn "Change customer" into an error page
            // after the core has already saved the change.
            try {
                \Modules\MetaWhatsApp\Support\CustomerChange::follow($event->conversation, $event->prev_customer_id ?? null);
            } catch (\Throwable $e) {
                \Log::error('[MetaWhatsApp] Change of customer: the WhatsApp identifier could not follow the conversation', [
                    'conversation_id' => $event->conversation->id,
                    'error'           => get_class($e),
                ]);
            }
        }));

        // Before FreeScout 1.8.254 a merge deleted the absorbed customer's
        // channel rows, and with them the only route a business-scoped ID has
        // back to the person; this listener moves them first. From 1.8.254
        // the core moves them to the survivor itself, before firing this
        // event, so here the listener finds none left to move. Fired after
        // the survivor is saved and before the absorbed customer is deleted,
        // on every core this module supports.
        //
        // Caught, because this runs in the middle of the core's merge: the
        // conversations have already moved and the absorbed customer is not
        // deleted yet, so an exception here would stop the merge half way
        // and show the agent an error. Failing to move our rows is what
        // every merge did before this listener existed, so that is the
        // fallback, and the log says it happened.
        \Eventy::addAction('customer.merged', DatabaseErrors::hook('customer.merged', function ($survivor, $absorbed) {
            if (!($survivor instanceof \App\Customer) || !($absorbed instanceof \App\Customer)) {
                return;
            }
            try {
                \Modules\MetaWhatsApp\Support\CustomerMatcher::adoptChannelRows($survivor, $absorbed);
            } catch (\Throwable $e) {
                \Log::error('[MetaWhatsApp] Customer merge: the WhatsApp identifiers could not be moved to the surviving customer', [
                    'survivor_id' => $survivor->id,
                    'absorbed_id' => $absorbed->id,
                    'error'       => \Modules\MetaWhatsApp\Support\Logger::describe($e),
                ]);
            }
        }), 20, 2);

        // Entrada al menú Gestionar (només admins).
        \Eventy::addAction('menu.manage.append', DatabaseErrors::hook('menu.manage.append', function () {
            if (auth()->user() && auth()->user()->isAdmin()) {
                echo view('metawhatsapp::menu')->render();
            }
        }));

        // Registrar WhatsApp com a canal disponible.
        \Eventy::addFilter('channels.list', DatabaseErrors::hook('channels.list', function ($channels) {
            $channels[WhatsAppAccount::CHANNEL] = WhatsAppAccount::CHANNEL_NAME;
            $channels[WhatsAppAccount::CHANNEL_BSUID] = WhatsAppAccount::CHANNEL_BSUID_NAME;
            return $channels;
        }), 20, 1);

        // The module's own activity log, offered in the picker an
        // administrator chooses from under Settings » Alerts (issue #60). The
        // Logs screen itself lists whatever log names exist in the table, so
        // this is only about being alertable; without it the rows are
        // readable but nobody can ask to be told about them.
        //
        // The filter is the supported way in, and on 1.8.252 it is the only
        // one: getAvailableLogs() builds a list that merges the log names
        // present in the table and then returns the filter applied to the
        // static list instead, so the merge never reaches the caller.
        \Eventy::addFilter('activity_log.available_logs', DatabaseErrors::hook('activity_log.available_logs', function ($logs) {
            $logs[] = IdentityChangeAudit::LOG_NAME;
            // #67: Meta errors an administrator has to know about.
            $logs[] = \Modules\MetaWhatsApp\Support\ErrorRecord::LOG_NAME;

            return $logs;
        }), 20, 1);

        // Nom visible del canal enter a customer_channel (mecanisme del core:
        // CustomerChannel::getChannelName()).
        \Eventy::addFilter('channel.name', DatabaseErrors::hook('channel.name', function ($name, $channel = null) {
            if ((int) $channel === WhatsAppAccount::CHANNEL) {
                return WhatsAppAccount::CHANNEL_NAME;
            }
            if ((int) $channel === WhatsAppAccount::CHANNEL_BSUID) {
                return WhatsAppAccount::CHANNEL_BSUID_NAME;
            }
            return $name;
        }), 20, 2);

        // Outbound (A2): camí natiu del core per a canals chat. S'executa
        // post-undo (backgroundAction amb delay UNDO_TIMOUT via TriggerAction).
        \Eventy::addAction('chat_conversation.send_reply', DatabaseErrors::hook('chat_conversation.send_reply', function ($conversation, $replies, $customer) {
            $this->handleOutboundReplies($conversation, $replies);
        }), 20, 3);

        // Issue #57. Core 1.8.251 (core issue #5799) puts an "Also send reply
        // to customer by email" checkbox, ticked by default, on the reply
        // form of every chat conversation whose customer has an e-mail, and
        // ConversationsController reads it into Thread::META_CHAT_SEND_EMAIL
        // six lines before firing this hook. SendReplyToCustomer then
        // dispatches the WhatsApp send above and, with that flag present,
        // carries on and e-mails the same reply: the customer gets the answer
        // twice unless the agent unticks the box every single time.
        //
        // The stop has to be here and not in the stylesheet, because a
        // checkbox hidden by CSS is still submitted; hiding it alone would
        // only take away the agent's ability to untick it. The rule that
        // hides it is the second layer, so nobody is shown a control that
        // does nothing.
        //
        // The shape is the one the Kapso WhatsApp module settled on, which
        // MarkoD pointed at when he reported this.
        \Eventy::addAction('thread.before_save_from_request', DatabaseErrors::hook('thread.before_save_from_request', function ($thread, $request = null) {
            $this->dropCoreEmailCopy($thread);
        }), 20, 2);

        // T01. The core's Mailbox::deleteMailbox() (app/Mailbox.php:1141 in
        // 1.8.252) destroys every conversation, thread and folder of the
        // mailbox and only then deletes the mailbox row, which is where
        // this module's foreign key was stopping it: an error, and a
        // mailbox left alive with nothing in it. There is no earlier hook
        // to use. The first one the core offers is this one, fired from
        // MailboxObserver::deleting(), by which point the content is
        // already gone. Refusing the deletion up front would need a hook
        // the core does not have yet.
        \Eventy::addAction('mailbox.before_delete', DatabaseErrors::hook('mailbox.before_delete', function ($mailbox) {
            $accounts = WhatsAppAccount::where('mailbox_id', (int) $mailbox->id)->get();
            foreach ($accounts as $account) {
                \Modules\MetaWhatsApp\Support\ChannelTeardown::forAccount($account);
            }
        }), 20, 1);

        // #104. The core is about to delete these conversations for good, and
        // nothing of ours goes with them. The only hook there is: none fires
        // once the deletion has ended.
        \Eventy::addAction('conversations.before_delete_forever', DatabaseErrors::hook('conversations.before_delete_forever', function ($conversationIds) {
            \Modules\MetaWhatsApp\Support\ConversationCleanup::beforeDeletion($conversationIds);
        }), 20, 1);

        // UX clean-up on WhatsApp channel pages: the core's e-mail artefacts
        // (the Cc/Bcc toggle in the reply form, the technical address under
        // the mailbox name in the sidebar) say nothing on a channel that has
        // no e-mail. Only applied when the page belongs to a mailbox that has
        // a WhatsApp account.
        //
        // Injected at layout.head (inside <head>, before the browser starts
        // painting the <body>) and not at layout.body_bottom (just before
        // </body>): with body_bottom there was a real window in which the
        // Cc/Bcc toggle and the dashboard counters could be seen unhidden for
        // an instant, a flash, before the <style> at the end of the page
        // arrived (found through issue #17).
        \Eventy::addAction('layout.head', DatabaseErrors::hook('layout.head', function () {
            $account = $this->currentPageWhatsAppAccount();
            if ($account) {
                // Three selectors and not one: the core reveals the fields
                // by a path that does not go through the link. Restoring a
                // draft that carries cc or bcc makes it click `#toggle-cc`
                // itself, and a hidden element still answers a programmatic
                // click, so hiding only the link left the containers
                // reachable (issue #17, reopened twice on that). `.field-cc`
                // is carried by both the Cc and the Bcc block, `.cc-toggler`
                // is the wrapper the link sits in. The core does the same to
                // itself in chat mode.
                echo '<style>#toggle-cc, .cc-toggler, .field-cc { display: none !important; }</style>';
                echo $this->sidebarMailboxEmailCss();
                echo $this->sidebarPhoneMeta();
                echo '<style>.metawhatsapp-window-clock-open { color: #767676; } '
                    .'.metawhatsapp-window-clock-warning { color: #8a6d3b; }</style>';
                echo $this->hideSidebarNewConversationCss();
                // Second layer of issue #57: where the server drops the
                // flag, the checkbox would be a control that does nothing,
                // so it is hidden too. Where the channel allows the e-mail
                // copy, the checkbox is the control the agent uses and has
                // to stay visible. `.conv-chat-email` is the whole
                // form-group, label included.
                if (!$account->allow_core_email_copy) {
                    echo '<style>.conv-chat-email { display: none !important; }</style>';
                }
            }

            if (\Route::currentRouteName() == 'dashboard') {
                echo $this->dashboardCounterFixCss();
            }
        }));

        // Window clock (v2.0.0) + expired banner: only if the conversation
        // is the module's (has a meta_whatsapp_messages row). Clock A (real
        // 24h) decides which of the three states to show; Clock B
        // (template_threshold_minutes) still, and only, decides when the
        // recovery banner appears — see
        // docs/superpowers/specs/2026-09-23-metawhatsapp-window-clock-design.md.
        //
        // Split across two Eventy hooks (v2.0.1, review finding #2), not
        // one function: the core template wraps conversation.after_subject_block
        // in a Bootstrap collapse behind "Show Details" whenever the
        // conversation is in Chat Mode — and this module always puts its
        // conversations in Chat Mode, so that's the normal case, not an
        // edge case. conversation.after_subject fires a few lines earlier
        // in the same template and is never collapsed, in or out of Chat
        // Mode. The clock is the part that must be genuinely always
        // visible, so it moves to that hook; the banner stays on
        // after_subject_block exactly as before — moving it is a separate
        // decision for a separate patch, not fixed here.
        //
        // Each closure re-decides open/closed independently by calling the
        // same tested static methods below; only the account lookup itself
        // is shared, via windowClockAccountFor().
        \Eventy::addAction('conversation.after_subject', DatabaseErrors::hook('conversation.after_subject', function ($conversation, $mailbox) {
            $account = $this->windowClockAccountFor($conversation, $mailbox);
            if (!$account) {
                return;
            }

            echo '<div id="metawhatsapp-window-clock-wrapper" data-window-state-url="'
                . route('metawhatsapp.window_state', ['id' => $conversation->id])
                . '">'
                . \Modules\MetaWhatsApp\Support\WindowState::renderClock($conversation, $account)
                . '</div>';
        }), 20, 2);

        \Eventy::addAction('conversation.after_subject_block', DatabaseErrors::hook('conversation.after_subject_block', function ($conversation, $mailbox) {
            $account = $this->windowClockAccountFor($conversation, $mailbox);
            if (!$account) {
                return;
            }

            echo '<div id="metawhatsapp-window-banner">'
                . \Modules\MetaWhatsApp\Support\WindowState::renderBanner($conversation, $account)
                . '</div>';
        }), 20, 2);

        // Live updates for the window clock (#41) and the expired-window
        // banner (#42): loads the client-side script that polls the
        // window-state endpoint (Task 2) and listens to the existing
        // Polycast channel for new threads. Harmless on the mailbox-list
        // page too (currentPageIsWhatsAppMailbox() also returns true
        // there) — the script's own early-return guard finds no wrapper
        // elements on that page and exits immediately.
        //
        // Second file in the same filter (#45): the sidebar phone number, see
        // sidebarMailboxEmailCss() below. Kept apart from window-state.js
        // rather than appended to it because that one early-returns on any
        // page without a conversation_id, and the mailbox list page is
        // precisely one of the pages this has to work on.
        \Eventy::addFilter('javascripts', DatabaseErrors::hook('javascripts', function ($scripts) {
            if ($this->currentPageIsWhatsAppMailbox()) {
                // The core's own answer for where this module's public files
                // live, rather than the path written out (#72).
                $public    = \Module::getPublicPath(METAWHATSAPP_MODULE);
                $scripts[] = $public . '/js/window-state.js';
                $scripts[] = $public . '/js/sidebar-phone.js';
                $scripts[] = $public . '/js/send-once.js';
            } elseif (($route = \Route::current()) && $route->getName() === 'metawhatsapp.browse_templates') {
                // The picker page (#86) is not one of the pages
                // currentPageIsWhatsAppMailbox() knows, and its forms need
                // the send-once script, nothing else.
                $scripts[] = \Module::getPublicPath(METAWHATSAPP_MODULE) . '/js/send-once.js';
            }
            return $scripts;
        }), 20, 1);

        // Image preview under WhatsApp media. The core already lists every
        // attachment with its name and download link; this adds a preview for
        // images only, and video, audio and documents keep the core's row.
        //
        // Only in the module's own conversations (#50): the hook runs for
        // every attachment in every mailbox. "The module's own" is the test the
        // window clock uses, a row in meta_whatsapp_messages, remembered for
        // the request, or the channel column. The column alone would miss
        // conversations from before v3.0.0, which did not stamp it, the row
        // alone would drop the previews once a deleted channel takes its rows,
        // and the mailbox would catch an e-mail conversation in a mailbox
        // linked to a channel.
        \Eventy::addAction('thread.attachment_append', DatabaseErrors::hook('thread.attachment_append', function ($attachment, $thread, $conversation, $mailbox) {
            if ($attachment->type != \App\Attachment::TYPE_IMAGE) {
                return;
            }
            // The channel first, so a conversation keeps its previews after
            // its channel is deleted and its message rows go with it; the row
            // for the ones from before v3.0.0, which have no channel stamped.
            // Any row counts, also one of an account deleted since: the
            // preview follows "has module rows" and not the sending account
            // (#103, accepted 20-12).
            if (!$conversation
                || ((int) $conversation->channel !== WhatsAppAccount::CHANNEL && !$this->hasModuleRows($conversation))
            ) {
                return;
            }
            echo '<div class="metawhatsapp-attachment-preview">'
                . '<a href="' . e($attachment->url()) . '" target="_blank">'
                . '<img src="' . e($attachment->url()) . '" alt="' . e($attachment->file_name) . '" '
                . 'style="max-width:200px;max-height:200px;border-radius:4px;margin-top:6px;">'
                . '</a></div>';
        }), 20, 4);
    }

    /**
     * Shared account lookup for the two window-clock hooks above: the
     * account that sends for this conversation (the current mailbox's,
     * ConversationAccount::sending(), #103), or null when the conversation
     * isn't the module's (no meta_whatsapp_messages row) or its mailbox has
     * no account. The controller's resolveModuleConversation() asks the same
     * two questions, so the clock, the banner, the picker and the POST agree.
     */
    private function windowClockAccountFor($conversation, $mailbox): ?WhatsAppAccount
    {
        if (!$this->hasModuleRows($conversation)) {
            return null;
        }

        // The core hands these hooks the conversation's mailbox
        // (ConversationsController::view(): $mailbox = $conversation->mailbox),
        // so this is ConversationAccount::sending(), asked once per page
        // together with the page's own account lookup.
        return $this->mailboxAccount(($mailbox && $mailbox->id) ? $mailbox->id : $conversation->mailbox_id);
    }

    /** ConversationAccount::forMailbox(), remembered for the request (#54). */
    private function mailboxAccount($mailboxId): ?WhatsAppAccount
    {
        return $this->remembered('mailbox-account:' . (int) $mailboxId, function () use ($mailboxId) {
            return ConversationAccount::forMailbox($mailboxId);
        });
    }

    /** ConversationAccount::hasModuleRows(), remembered for the request. */
    private function hasModuleRows($conversation): bool
    {
        return $this->remembered('module-rows:' . $conversation->id, function () use ($conversation) {
            return ConversationAccount::hasModuleRows($conversation);
        });
    }

    /**
     * One answer per key per request (#54).
     *
     * A page asked which account it belonged to three times and a conversation
     * asked for its window clock's account twice, each time with a query. The
     * provider is one object for the whole PHP process, so an answer kept on it
     * must say which request it belongs to, or the next page inherits it. That
     * is why it is keyed by the request object itself and not by a hash of it:
     * holding the object keeps it alive, so a later request can never be given
     * the same identity, which spl_object_hash() allows once the first one is
     * freed. Tests/PageLookupTest.php holds both halves.
     *
     * @return mixed
     */
    private function remembered(string $key, callable $compute)
    {
        // Outside a dispatched web request, a queue worker or tinker,
        // request() is one object for the whole process, so nothing would ever
        // reset. None of the callers runs there today; if one ever does, it
        // asks every time. A resolved route is what only a dispatched request
        // has (phpunit's HTTP calls included).
        if (!\Route::current()) {
            return $compute();
        }

        $request = request();
        if ($this->rememberedFor !== $request) {
            $this->rememberedFor = $request;
            $this->remembered    = [];
        }

        if (!array_key_exists($key, $this->remembered)) {
            $this->remembered[$key] = $compute();
        }

        return $this->remembered[$key];
    }

    protected function currentPageIsWhatsAppMailbox(): bool
    {
        return (bool) $this->currentPageWhatsAppAccount();
    }

    /**
     * The WhatsApp account the current page belongs to, or null when the page
     * is not one of the module's or its mailbox has no account.
     *
     * Split out of currentPageIsWhatsAppMailbox() for issue #45, which needs
     * the row itself (the phone number) and not just the yes/no answer. The
     * two must keep agreeing, so one is written in terms of the other rather
     * than repeating the route switch.
     *
     * Remembered for the current request only, through remembered(): the
     * same provider instance serves several requests inside one PHP process,
     * so an answer kept without its request would leak into the next one.
     */
    protected function currentPageWhatsAppAccount(): ?WhatsAppAccount
    {
        return $this->remembered('page-account', function () {
            return $this->lookUpCurrentPageWhatsAppAccount();
        });
    }

    private function lookUpCurrentPageWhatsAppAccount(): ?WhatsAppAccount
    {
        $route = \Route::current();
        if (!$route) {
            return null;
        }

        $mailboxId = null;
        switch ($route->getName()) {
            case 'conversations.view':
                $conversation = \App\Conversation::find($route->parameter('id'));
                $mailboxId    = $conversation->mailbox_id ?? null;
                break;
            case 'conversations.chats':
                // The empty state of a brand new channel. This route usually
                // redirects to the first chat, which lands on
                // conversations.view above, but with no conversations yet it
                // renders itself, and that is exactly the page somebody sees
                // right after configuring the channel. Carries mailbox_id
                // rather than id.
                $mailboxId = $route->parameter('mailbox_id');
                break;
            case 'mailboxes.view':
            case 'mailboxes.view.folder':
                $mailboxId = $route->parameter('id');
                break;
            default:
                return null;
        }

        if (!$mailboxId) {
            return null;
        }

        return $this->mailboxAccount($mailboxId);
    }

    /**
     * Issue #45. `.sidebar-title-email` is the line under the mailbox name in
     * the left sidebar, and on a WhatsApp mailbox the core fills it with the
     * technical address of the channel mailbox
     * (whatsapp-<phone_number_id>@channel.internal), which means nothing to
     * anyone reading it.
     *
     * Until now the module hid it with `display: none`, and that collapsed the
     * header: `.sidebar-title` measures 51.8px tall normally and 24.4px with
     * the element taken out of the flow, so everything below shifted up by
     * 27px and the 50x50 hover icon of the official Mailbox Icons module ended
     * up covered.
     *
     * `visibility: hidden` keeps the box exactly as tall as it was, because
     * the element still takes part in layout and only its painting is
     * suppressed, while the address itself is not painted, not selectable and
     * not exposed to a screen reader. It is also what the official Global
     * Mailbox module settled on for the same line: leave the element in place
     * and empty rather than remove it.
     *
     * Not `!important` on purpose: sidebar-phone.js turns the element visible
     * again through an inline style, and an inline style only wins over a
     * declaration that is not `!important`.
     *
     * Why this cannot flash the technical address. The rule travels in the
     * <head>, so it belongs to the first style resolution the browser does
     * and applies before the sidebar is painted for the first time: the
     * address is never painted at all, not even for a frame. The script then
     * works in the only safe order, text first and visibility second, so
     * there is no moment at which the element is visible while still holding
     * the old text. The reverse order, or a rule injected at the end of the
     * body, is exactly the flash this module already paid for in issue #17.
     *
     * If the script never runs, the reader is left with an empty box of the
     * right height, which is the honest degradation: no technical address and
     * no 27px collapse either.
     */
    protected function sidebarMailboxEmailCss(): string
    {
        return '<style>.sidebar-title-email { visibility: hidden; }</style>';
    }

    /**
     * Issue #57: take the core's "also send this reply by e-mail" flag off a
     * reply that belongs to a WhatsApp mailbox, so SendReplyToCustomer stops
     * after dispatching the WhatsApp send instead of sending the same text
     * again by e-mail.
     *
     * Keyed on the thread's own conversation and not on the request or the
     * page, because this hook fires on every reply in the install and both
     * of the core's call sites have to get the same answer: the reply path
     * (ConversationsController:1251 in 1.8.252) and the per-recipient copies
     * of a new conversation (:1410). The second should be unreachable here,
     * since this module refuses starting a conversation in a WhatsApp
     * mailbox, and answering for it costs a query it will never run.
     *
     * Silent on a core older than 1.8.251, which has neither the checkbox nor
     * the constant. That silence is the risk the tripwire in
     * CoreChatEmailCopyTest covers: if the core renames the constant while
     * keeping the checkbox, this guard would quietly stop guarding.
     */
    protected function dropCoreEmailCopy($thread): void
    {
        if (!$thread instanceof \App\Thread
            || !defined(\App\Thread::class . '::META_CHAT_SEND_EMAIL')
        ) {
            return;
        }

        $mailboxId = (int) optional($thread->conversation)->mailbox_id;
        if (!$mailboxId) {
            $mailboxId = (int) \App\Conversation::where('id', (int) $thread->conversation_id)
                ->value('mailbox_id');
        }

        if (!$mailboxId) {
            return;
        }

        $account = WhatsAppAccount::where('mailbox_id', $mailboxId)->first();
        if (!$account) {
            return;
        }

        // The channel can be told to allow it. The core's own default is to
        // offer this checkbox, so a module that refuses it for everyone is
        // overruling the core rather than fixing the defect, which was the
        // box arriving ticked (#57). Off by default: the accident stays
        // closed for an installation that never thinks about it.
        if ($account->allow_core_email_copy) {
            return;
        }

        $thread->unsetMeta(\App\Thread::META_CHAT_SEND_EMAIL);
    }

    /**
     * Issue #45. The account's phone number, for sidebar-phone.js to put where
     * the technical address used to be.
     *
     * It travels as a <meta> in the <head> and not as a data attribute on an
     * element inside the sidebar because the core's sidebar view
     * (resources/views/mailboxes/sidebar_menu_view.blade.php, checked against
     * FreeScout 1.8.251) has no hook after `.sidebar-title-email`. The only
     * hook inside that block, `mailbox.view.before_name`, fires before the
     * mailbox name, so anything echoed through it would be a stray element
     * sitting in the core's title box. Emitting the value here also means the
     * number and the rule that hides the address are written under one single
     * condition and can never disagree.
     *
     * Empty string when the account has no number stored. The reader then
     * keeps the empty box from the rule above, which is the right answer:
     * there is nothing useful to show, and the technical address was not
     * useful either.
     */
    protected function sidebarPhoneMeta(): string
    {
        $account = $this->currentPageWhatsAppAccount();
        if (!$account || !$account->phone_number) {
            return '';
        }

        return '<meta name="metawhatsapp-sidebar-phone" content="'
            . e($account->phone_number) . '">';
    }

    /**
     * Issue #44. The core gates its "New Conversation" button differently in
     * two places, and the gates changed between versions. A WhatsApp mailbox
     * has no incoming e-mail server on purpose and stores the PHP mail out
     * method, so isConnected() is false and isOutActive() is true.
     *
     * The filter is reachable here, but it wraps the whole `.sidebar-buttons`
     * block, so returning false from it would also take away the Mailbox
     * Settings button next to it. Hiding one link instead of three quarters
     * of the sidebar's controls is worth doing in CSS.
     *
     * Done without adding an element: the container is a Bootstrap
     * `btn-group-justified`, which lays its children out as table cells, so a
     * marker element would claim a column of its own and skew the row. The
     * rules key on markup the core already writes.
     *
     * Sidebar. FreeScout 1.8.252 to 1.8.254 gate the link on
     * `$mailbox->isConnected()` in
     * resources/views/mailboxes/sidebar_menu_view.blade.php, so on a WhatsApp
     * mailbox it is not rendered there and the rule matches nothing.
     * FreeScout 1.8.255 brings it back in a new place: a large
     * `.sidebar-new-conv` button above the folder list, outside
     * `.sidebar-buttons`, gated on `$mailbox->isOutActive()`, which is true
     * for a WhatsApp mailbox, so the button shows and the route still refuses
     * it. The second selector hides that button, keyed on its own class and
     * the same link, so it cannot reach anything else in the sidebar. The
     * small link inside `.sidebar-buttons` is kept in 1.8.255 for narrow
     * screens, so the first selector is still needed there too.
     *
     * FreeScout 1.8.256 moves the large button into `.sidebar-new-group`,
     * which carries `has-new` and, when the settings button is shown,
     * `has-settings`. With the button hidden, the settings button would keep
     * the shape the core gives it beside a button. The extra rules give it the
     * shape the core gives a group without the new button. They key on
     * `has-new`, which older cores never write, so they match nothing there.
     * Each of those four selectors starts with `body `: this <style> is
     * written into the head before the core stylesheet, and a rule of equal
     * specificity that comes first loses. The extra element raises it, so it
     * wins. The `display: none` rule needs no prefix.
     *
     * Dashboard. 1.8.254 gates the dashboard link on `isConnected()`, so a
     * WhatsApp mailbox does not get it. 1.8.255 and 1.8.256 gate it on
     * `isOutActive()`, so a WhatsApp mailbox shows it there, and
     * dashboardCounterFixCss() hides it. The dashboard does not require
     * `isActive()`.
     *
     * None of the selectors sits behind a version check on purpose: a check
     * could misread a patched template and bring the button back on an
     * install where the route refuses it regardless.
     *
     * Deliberately only this one link. Hiding the whole strip when it has
     * nothing left (an agent without permission to see the settings button)
     * would be one more rule, and it cannot be written safely:
     * `mailbox.sidebar.buttons` is a public hook, so another module may have
     * put its own button in that strip, and a rule broad enough to catch the
     * empty case would take that button with it. An empty strip is a cosmetic
     * problem; removing another module's button is a functional one.
     */
    protected function hideSidebarNewConversationCss(): string
    {
        return '<style>.sidebar-buttons a[href*="/new-ticket"], '
            . 'a.sidebar-new-conv[href*="/new-ticket"] { display: none !important; }'
            . '@media (min-width: 992px) {'
            . 'body .sidebar-new-group.has-new { justify-content: flex-end; }'
            . 'body .sidebar-new-group.has-new > .sidebar-new-settings { margin-left: 0; }'
            . 'body .sidebar-new-group.has-new > .sidebar-new-settings > .btn { '
            . 'border-top-left-radius: var(--fs-radius, 4px) !important; '
            . 'border-bottom-left-radius: var(--fs-radius, 4px) !important; border-left: 0; }'
            . '}'
            . '@media (max-width: 991px) {'
            . 'body .sidebar-new-group.has-new.has-settings ~ .sidebar-buttons { right: 47px; }'
            . '}</style>';
    }

    /**
     * FreeScout's dashboard hides ticket counters (Unassigned/Mine/Starred)
     * behind the `dash-card-inactive` class whenever a mailbox has no
     * incoming e-mail server configured. On 1.8.255 and 1.8.256 the core
     * writes the class when `!isConnected() || isArchived()`
     * (resources/views/secure/dashboard.blade.php:12), and a WhatsApp mailbox
     * is not connected. WhatsApp mailboxes are intentionally configured this
     * way (to avoid mixing e-mail and WhatsApp conversations), but the counters
     * themselves are always computed server-side regardless of that class
     * (see resources/views/secure/dashboard.blade.php); only the CSS toggle
     * hides them. This overrides that toggle for WhatsApp mailboxes only,
     * without touching Mailbox::isInActive() itself — doing that instead
     * would also flip freescout:fetch-emails' per-mailbox guard and make it
     * attempt a real IMAP connection with an empty server (issue #22).
     */
    protected function dashboardCounterFixCss(): string
    {
        $mailboxIds = WhatsAppAccount::pluck('mailbox_id')->filter();
        if ($mailboxIds->isEmpty()) {
            return '';
        }

        // Cada selector complet (base + descendent) s'ha de repetir per
        // mailbox: una coma en CSS separa selectors sencers, no prefixos
        // compartits — '.a, .b .x' NO aplica .x a .a i .b totes dues.
        $listSelectors    = [];
        $contentSelectors = [];
        $cardSelectors    = [];
        $newLinkSelectors = [];
        foreach ($mailboxIds as $id) {
            $base = '.dash-card.dash-card-inactive[data-mailbox-id="'.(int) $id.'"]';
            $listSelectors[]    = $base.' .dash-card-list';
            $contentSelectors[] = $base.' .dash-card-inactive-content';
            $cardSelectors[]    = $base;
            // 1.8.255 and 1.8.256 show the link on any mailbox with an out
            // method, so a WhatsApp mailbox gets one the route refuses.
            $newLinkSelectors[] = '.dash-card[data-mailbox-id="'.(int) $id.'"] a[href$="/new-ticket"]';
        }

        // El core també pinta la targeta inactiva amb fons gris
        // (.dash-card.dash-card-inactive { background: #f4f5f5 }). Ensenyar
        // els comptadors damunt d'un fons d'inactiu era una mitja mesura:
        // la targeta activa no defineix cap fons, així que es retorna a
        // transparent per igualar-la.
        return '<style>'
            .implode(', ', $listSelectors).' { display: block; }'
            .implode(', ', $contentSelectors).' { display: none; }'
            .implode(', ', $cardSelectors).' { background: transparent; }'
            .implode(', ', $newLinkSelectors).' { display: none !important; }'
            .'</style>';
    }

    /**
     * The reply this event is for, read again from the database, or null
     * when there is nothing to send: an internal note, or a reply withdrawn
     * with undo.
     *
     * Issue #89. The core hands the hook every customer and message thread
     * of the conversation, newest first, and drops only the ones written
     * after the event's own reply (app/Listeners/SendReplyToCustomer.php:41-61,
     * read on 1.8.252, 1.8.253 and core master). So the event's reply is the
     * first element and everything after it is history. The hook used to
     * walk the whole list and dispatch any reply without an outbound row,
     * and every way a reply can lose or never get one (a channel deleted
     * and created again on the same mailbox, a refusal that writes no row,
     * an imported conversation) turned the next reply into a resend of the
     * agent's history. Only the first element is looked at now, and no
     * earlier reply is ever dispatched from here again.
     */
    protected function eventReply($replies): ?\App\Thread
    {
        $first = collect($replies)->first();
        $fresh = \App\Thread::find($first->id ?? null);

        if (!$fresh
            || $fresh->type != \App\Thread::TYPE_MESSAGE
            || $fresh->state != \App\Thread::STATE_PUBLISHED
        ) {
            return null;
        }

        return $fresh;
    }

    /**
     * Queues the WhatsApp send of the reply this event is for (#89), and of
     * no other.
     *
     * TriggerAction serialitza els paràmetres com a array pla: els models
     * arriben com a snapshot del moment del reply, NO re-hidratats. Tot el
     * que és decisiu (estat del thread) es re-consulta fresc de BD aquí i
     * al job.
     *
     * Inside AgentNotifications::around(), for the same reason the jobs are
     * (#64), and the reason is this hook's own transport. The core fires
     * `chat_conversation.send_reply` through Helper::backgroundAction()
     * (app/Listeners/SendReplyToCustomer.php:89), which dispatches the
     * App\Jobs\TriggerAction job with the undo delay, so this method runs
     * inside a queue worker and not in the request that wrote the reply. The
     * first version of the #64 fix got that wrong and left the commonest
     * refusal of all, a channel switched off, writing a note that notified
     * nobody. Worse than nobody, in fact: a registered event sits in a
     * static buffer until the next job of ours on that worker flushes it
     * along with its own.
     */
    protected function handleOutboundReplies($conversation, $replies)
    {
        return \Modules\MetaWhatsApp\Support\AgentNotifications::around(
            function () use ($conversation, $replies) {
                return $this->dispatchOutboundReplies($conversation, $replies);
            },
            ['hook' => 'chat_conversation.send_reply', 'mailbox_id' => $conversation->mailbox_id ?? null]
        );
    }

    /** The hook itself. Everything it writes is flushed by the wrapper above. */
    protected function dispatchOutboundReplies($conversation, $replies)
    {
        // The conversation as it is now, not the snapshot the queue carried:
        // the agent may have moved it to another mailbox during the undo
        // delay, and the reply has to leave on the channel of the mailbox it
        // is in, not of the one it left (3.5.0 review).
        $current = \App\Conversation::find($conversation->id);
        if (!$current) {
            return;
        }

        $account = ConversationAccount::sending($current);
        if (!$account) {
            // A mailbox with no channel. A conversation stamped with our
            // channel is ours whose channel an administrator deleted: the
            // reply cannot leave and nothing will send it later, so the
            // agent is told (3.5.0 review, DeepSeek). It used to return here
            // in silence, and the reply looked delivered.
            //
            // A conversation made before 19 August 2026 carries no stamp, and
            // its reply must not be lost in silence either (see
            // mayReplyOverWhatsApp()). Without the stamp, a WhatsApp number on
            // the customer is what makes it clearly ours: a channel teardown
            // keeps those. With neither, it may be another module's chat, and
            // nothing is said (3.5.0 second review).
            $stamped   = (int) $current->channel === WhatsAppAccount::CHANNEL;
            $unstamped = $current->channel === null
                && $current->customer_id
                && \App\CustomerChannel::where('customer_id', $current->customer_id)
                    ->where('channel', WhatsAppAccount::CHANNEL)
                    ->exists();
            if ($stamped || $unstamped) {
                $fresh = $this->eventReply($replies);
                if ($fresh) {
                    \Log::error('[MetaWhatsApp] Reply not sent: the mailbox has no WhatsApp channel any more', [
                        'conversation_id' => $current->id,
                        'mailbox_id'      => $current->mailbox_id,
                    ]);
                    \Modules\MetaWhatsApp\Support\OutboundGuard::noteRefusal(
                        $fresh,
                        'metawhatsapp::metawhatsapp.not_sent_channel_deleted'
                    );
                }
            }

            return;
        }

        // A WhatsApp mailbox does not make a conversation ours (#89). A chat
        // conversation of another module moved into it kept that module's
        // channel, and with a customer holding one WhatsApp number its
        // replies went out over WhatsApp. Checked before anything is sent or
        // noted.
        //
        // The narrower rule, mayReplyOverWhatsApp(), and not isOurs(): a
        // conversation without a channel stays ours here, so that an older
        // conversation whose rows were deleted does not lose the reply in
        // silence. See the docblock there.
        if (!\Modules\MetaWhatsApp\Support\ConversationIdentity::mayReplyOverWhatsApp($current)) {
            return;
        }

        $fresh = $this->eventReply($replies);
        if (!$fresh) {
            return; // Nothing to send, so nothing to refuse either.
        }

        // T28. The lookup used to ask for is_active = true, so a channel an
        // administrator had switched off took the return above, the one that
        // means "not ours". It is ours, stopped, and the agent who pressed
        // send has to be told.
        //
        // Since #89 a refused reply does not go out by itself when the
        // channel comes back: only the event's own reply is ever dispatched
        // from here. So the note is the jobs' note, which says the reply was
        // not sent and has to be sent again once the connection is back, and
        // no failed row is written, because nothing would re-dispatch the
        // reply for a row to stop (decision 6 of the 3.5.0 spec).
        if (!$account->is_active) {
            \Log::error('[MetaWhatsApp] Reply not sent: the channel is inactive', [
                'conversation_id' => $conversation->id,
                'account_id'      => $account->id,
            ]);
            \Modules\MetaWhatsApp\Support\OutboundGuard::noteRefusal(
                $fresh,
                'metawhatsapp::metawhatsapp.not_sent_channel_inactive'
            );

            return;
        }

        // Where the reply goes (#76, #75): the rule is ReplyRecipient's and
        // only there. It gets the conversation as it is now and the
        // customer the queued copy named, so a customer changed during the
        // undo delay is seen instead of followed to a number of the
        // previous card. $phone is a number or a marked business-scoped ID
        // (ReplyRecipient::recipientOf()), handed to the jobs as it is.
        $recipient = \Modules\MetaWhatsApp\Support\ReplyRecipient::choose(
            $current,
            $conversation->customer_id !== null ? (int) $conversation->customer_id : null
        );
        $phone   = $recipient['to'];
        $refusal = $recipient['refusal'];

        if ($refusal !== null) {
            if ($refusal === \Modules\MetaWhatsApp\Support\ReplyRecipient::SEVERAL_NUMBERS) {
                \Log::error('[MetaWhatsApp] Reply not sent: the customer has several WhatsApp numbers and the conversation has no inbound message to choose one', [
                    'conversation_id' => $current->id,
                ]);
            } elseif ($refusal === \Modules\MetaWhatsApp\Support\ReplyRecipient::CUSTOMER_CHANGED) {
                \Log::error('[MetaWhatsApp] Reply not sent: the customer was changed while it was being sent', [
                    'conversation_id' => $current->id,
                ]);
            } else {
                \Log::error('[MetaWhatsApp] Reply without recipient phone, not sent', [
                    'conversation_id' => $current->id,
                ]);
            }
            // The agent has already written and pressed send: the thread is
            // in the conversation and looks delivered. The note is the only
            // thing that says otherwise.
            \Modules\MetaWhatsApp\Support\OutboundGuard::noteRefusal($fresh, $refusal);

            return;
        }

        $attachments = $fresh->attachments;

        if ($attachments->isEmpty()) {
            // Any row, not only a text row: a reply with no files now may
            // have had one, with the text as its caption, that no longer
            // resolves (code review of #77).
            if (\Modules\MetaWhatsApp\Support\OutboundRecord::anyExists($fresh->id)) {
                return; // Already sent, or failed for good.
            }
            // Each dispatch here throws on without the number if it cannot
            // be queued (JobQueue::push()).
            \Modules\MetaWhatsApp\Support\JobQueue::push('a reply', function () use ($account, $fresh, $phone) {
                \Modules\MetaWhatsApp\Jobs\SendWhatsAppMessage::dispatch($account->id, $fresh->id, $phone);
            });
            return;
        }

        // Multimèdia (A3): un missatge de WhatsApp per adjunt (Meta no
        // permet més d'un objecte multimèdia per missatge). El text de
        // la resposta viatja com a caption del primer adjunt.
        //
        // Two reasons it cannot: Meta takes no caption on audio, and a
        // caption over MAX_CAPTION characters has the whole message
        // refused. Both end the same way, with the text dispatched as a
        // message of its own, so they are one condition and they are
        // decided here.
        //
        // The length rule lives here and not inside the media job, which
        // is where the review found it: there it ran before the upload,
        // and a transient error brought the worker back with the caption
        // restored from the serialized payload, so the text could be
        // dispatched twice or, if the first attempt died earlier still,
        // never. Here it is decided once per reply, from the thread, with
        // no retry around it.
        $text         = trim(\Helper::htmlToText($fresh->body));
        $firstIsAudio = \Modules\MetaWhatsApp\Jobs\SendWhatsAppMedia::mediaCategory($attachments->first()->mime_type) === 'audio';
        // Issue #114. An existing text row means an earlier attempt, a failed
        // one included, so a text that failed does not ride as a caption
        // later ("Already sent, or failed for good"). A text still queued
        // with no row yet is not seen here, so two runs of this hook in that
        // gap can send the words twice. MarkoD measured that as very unlikely
        // on #114, and it is left documented.
        $textExists   = \Modules\MetaWhatsApp\Support\OutboundRecord::textExists($fresh->id);
        // A text that already has its row went on its own, from an earlier
        // run of this hook that saw no file (undo, then send again). The
        // file goes without it, or the customer gets the words twice.
        $textRides    = $text !== ''
            && !$textExists
            && !$firstIsAudio
            && mb_strlen($text) <= \Modules\MetaWhatsApp\Jobs\SendWhatsAppMedia::MAX_CAPTION;

        // Deliberately without a window check of its own, after the
        // fourth review round showed what one costs here. Deciding it in
        // the request rather than in the job takes a snapshot: with the
        // window shut no text job was queued, and if the customer wrote
        // in before the media job ran, the file went out and the agent's
        // words were dropped with nothing to say so. It would also make
        // the module stricter than Meta on an administrator's own margin,
        // refusing a text that Meta might still have taken. Meta decides,
        // and its refusal leaves a note like any other.
        if ($text !== '' && !$textRides && !$textExists) {
            \Modules\MetaWhatsApp\Support\JobQueue::push('the text of a reply', function () use ($account, $fresh, $phone) {
                \Modules\MetaWhatsApp\Jobs\SendWhatsAppMessage::dispatch($account->id, $fresh->id, $phone);
            });
        }

        foreach ($attachments as $index => $attachment) {
            if (\Modules\MetaWhatsApp\Support\OutboundRecord::attachmentExists($fresh->id, (int) $attachment->id)) {
                continue; // Already sent, or failed for good.
            }

            $caption = ($index === 0 && $textRides) ? $text : null;

            \Modules\MetaWhatsApp\Support\JobQueue::push('a file of a reply', function () use ($account, $fresh, $phone, $attachment, $caption) {
                \Modules\MetaWhatsApp\Jobs\SendWhatsAppMedia::dispatch($account->id, $fresh->id, $phone, $attachment->id, $caption);
            });
        }
    }

    protected function registerViews()
    {
        $this->loadViewsFrom(__DIR__ . '/../Views', METAWHATSAPP_MODULE);
    }

    protected function registerTranslations()
    {
        $this->loadTranslationsFrom(__DIR__ . '/../Resources/lang', METAWHATSAPP_MODULE);
    }
}
