<?php

namespace Modules\MetaWhatsApp\Http\Controllers;

use App\Conversation;
use App\Mailbox;
use App\Thread;
use Illuminate\Database\DetectsDeadlocks;
use Illuminate\Routing\Controller;
use Modules\MetaWhatsApp\Http\Requests\WhatsAppAccountRequest;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppTemplate;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Support\ErrorRecord;
use Modules\MetaWhatsApp\Support\ServiceUsage;
use Modules\MetaWhatsApp\Services\WhatsAppApiClient;
use Modules\MetaWhatsApp\Support\AccountEventLog;
use Modules\MetaWhatsApp\Support\ConversationAccount;
use Modules\MetaWhatsApp\Support\CoreCompat;
use Modules\MetaWhatsApp\Support\TemplateFieldLabel;
use Modules\MetaWhatsApp\Support\DebugLog;
use Modules\MetaWhatsApp\Support\IdentityChangeAudit;
use Modules\MetaWhatsApp\Support\NoteAuthor;
use Modules\MetaWhatsApp\Support\PendingTemplate;
use Modules\MetaWhatsApp\Support\TemplateParameters;
use Modules\MetaWhatsApp\Support\TemplateShapeToken;

class MetaWhatsAppController extends Controller
{
    use DetectsDeadlocks;

    /**
     * Permisos que el mòdul necessita per funcionar. Si en falta algun, els
     * enviaments fallen d'una manera difícil de diagnosticar des de fora, i
     * per això val la pena dir-ho en desar i no esperar al primer missatge.
     */
    const REQUIRED_SCOPES = ['whatsapp_business_messaging', 'whatsapp_business_management'];

    /**
     * How much of Meta's message a refused token check shows (#88). Meta's
     * messages run to a sentence or two; this keeps a whole one and stops an
     * unexpected body from filling the page.
     */
    const TOKEN_CHECK_MESSAGE_LIMIT = 300;

    /**
     * The conversation columns ThreadObserver::created() writes for a
     * published user message on a customer conversation: the count, the last
     * reply (setLastReplyAt() and last_reply_from), user_updated_at,
     * read_by_user, the preview, and updated_at through its save(). Checked
     * against the 1.8.253 and 1.8.254 cores and master. A failed template
     * dispatch writes them back (removeTemplateAuditThread()).
     */
    const TEMPLATE_OBSERVER_COLUMNS = [
        'threads_count', 'last_reply_at', 'last_reply_from', 'user_updated_at', 'read_by_user', 'preview', 'updated_at',
    ];

    public function settings()
    {
        $this->requireAdmin();
        $accounts = WhatsAppAccount::with('mailbox')->orderBy('created_at', 'desc')->get();

        // FreeScout no comprova el `freescout_version` del module.json d'un
        // mòdul de la comunitat, així que aquest és l'únic lloc on l'admin
        // se n'assabentarà. No bloqueja res: el mòdul funciona igualment.
        $coreOutdated   = !CoreCompat::isSupportedCore();
        $coreVersion    = CoreCompat::coreVersion();
        $coreMinimum    = CoreCompat::MINIMUM_FREESCOUT;

        $debug = [
            'enabled'    => DebugLog::isEnabled(),
            'forced_env' => DebugLog::isForcedByEnv(),
            'always'     => DebugLog::isAlwaysOn(),
            'expires_at' => DebugLog::expiresAt(),
            'retention'  => DebugLog::retentionDays(),
        ];

        // Coses que impedeixen que el mòdul funcioni i que no són del mòdul.
        // Van aquí i no al panell de cada canal perquè són de la instal·lació
        // sencera, i perquè qui arriba preguntant "per què no passa res" ho ha
        // de trobar abans d'entrar enlloc.
        $environmentProblems = \Modules\MetaWhatsApp\Support\EnvironmentCheck::problems();

        return view('metawhatsapp::settings', compact(
            'accounts', 'coreOutdated', 'coreVersion', 'coreMinimum', 'debug', 'environmentProblems'
        ));
    }

    /**
     * Finestra i retenció del registre detallat.
     *
     * Fins ara això només es podia tocar editant el `.env` del FreeScout, cosa
     * que en un allotjament compartit sovint queda fora de l'abast. La durada
     * i els dies que es conserven els decideix l'administrador: és el seu
     * servidor i les seves dades. La pantalla explica per què una finestra
     * curta acostuma a ser la resposta bona, i no ho imposa.
     */
    public function updateDiagnostics(\Illuminate\Http\Request $request)
    {
        $this->requireAdmin();

        // Three steps, in this order, and the order is the point.
        //
        // 1. Switching off, at once and on every save. An unticked box does
        //    not travel in the request, and the screen draws both boxes from
        //    the stored value rather than from old(): when they were written
        //    after the checks below, a save sent back for any other field left
        //    a box the administrator had just unticked switched on, and drawn
        //    ticked again (whole-release review of 3.2.0). The identifier
        //    switch decides whether a customer's identifier is written where
        //    the erasure screen cannot reach, so off must always land.
        // 2. Every check that can send the form back, before anything else is
        //    written, so that a page reporting a failure has changed nothing
        //    but step 1.
        // 3. The rest, switching on included: turning something on is a
        //    decision that must not land when the page says the save failed
        //    (external review of the step 1 fix, which wrote both directions
        //    first).
        if (!$request->input('account_events')) {
            \Option::set(AccountEventLog::OPTION_ENABLED, '');
        }
        if (!$request->input('audit_keep_identifiers')) {
            IdentityChangeAudit::setKeepsIdentifiers(false);
        }
        // Only when the box travelled: the switch is on by default, so a
        // request that never carried it must not turn it off (#67).
        if ($request->has('meta_errors') && !$request->input('meta_errors')) {
            ErrorRecord::setEnabled(false);
        }
        // And the detailed log, the third "off" on this form: it writes
        // message details to storage/logs, where the erasure screen does not
        // reach, so turning it off lands on every save too (external review
        // of 3.2.0; a stale note author used to stop it).
        if ($request->input('debug_window') === 'off') {
            DebugLog::disable();
        }

        $request->validate([
            'debug_window'    => 'nullable|in:off,1,3,7,30,always',
            'debug_retention' => 'required|integer|min:0|max:365',
        ]);

        // Who signs the module's automatic notes (issues #43 and #68). Empty
        // means the installation's first administrator, which is the default.
        // The chain itself belongs to NoteAuthor::forNote(); this screen only
        // stores the choice, so do not restate the order here where it would
        // drift.
        //
        // The check is here rather than an `exists:users,id` rule because the
        // answer has to be narrower than a row in that table: FreeScout
        // deletes a user by marking the row, and storing a deleted one would
        // save a setting that silently never applies. It also lets the screen
        // say what was wrong instead of bouncing back with nothing. Nothing but
        // a switch turned off is written until it passes, so a bad id leaves
        // every other field alone.
        $noteAuthor = trim((string) $request->input('note_author', ''));

        if ($noteAuthor !== '' && !NoteAuthor::isSelectable((int) $noteAuthor)) {
            \Session::flash('flash_error_floating', __('metawhatsapp::metawhatsapp.note_author_unknown'));

            // withInput(), like a failed validate(): the form shows the window
            // and retention that were chosen, so saving again after fixing
            // this field does not quietly drop them.
            return redirect()->route('metawhatsapp.settings')->withInput();
        }

        // Turning the detailed log on without being able to write to
        // storage/logs is not harmless: the log is written before the message
        // is processed, so Monolog throws and the job dies. The diagnostic
        // tool would take the channel down, right when somebody is
        // investigating a fault. Turning it off must always be possible.
        // Checked here, with the others, so a refusal leaves the retention
        // and the note author as they were; it used to run after both were
        // saved (external review of 3.2.0).
        if ($request->filled('debug_window') && $request->debug_window !== 'off' && !is_writable(storage_path('logs'))) {
            \Session::flash('flash_error_floating', __('metawhatsapp::metawhatsapp.env_logs_detail'));

            return redirect()->route('metawhatsapp.settings')->withInput();
        }

        \Option::set(AccountEventLog::OPTION_ENABLED, $request->input('account_events') ? '1' : '');
        IdentityChangeAudit::setKeepsIdentifiers((bool) $request->input('audit_keep_identifiers'));
        if ($request->has('meta_errors')) {
            ErrorRecord::setEnabled((bool) $request->input('meta_errors'));
        }

        // The dropdown always travels, so an absent field is not somebody
        // choosing the empty option: it is a request that never carried this
        // setting, and clearing it then would undo a choice nobody touched.
        // An empty value that did arrive does mean "back to the default".
        if ($request->has('note_author')) {
            NoteAuthor::setUserId($noteAuthor !== '' ? (int) $noteAuthor : null);
        }

        DebugLog::setRetentionDays((int) $request->debug_retention);

        // Buit vol dir "no toquis la finestra". Qui ve només a canviar els
        // dies de retenció no ha d'apagar el registre sense voler.
        if (!$request->filled('debug_window')) {
            \Session::flash('flash_success_floating', __('metawhatsapp::metawhatsapp.diagnostics_saved'));
            return redirect()->route('metawhatsapp.settings');
        }

        if ($request->debug_window === 'off') {
            DebugLog::disable();
        } elseif ($request->debug_window === DebugLog::ALWAYS) {
            DebugLog::enableFor(null);
        } else {
            DebugLog::enableFor((int) $request->debug_window);
        }

        \Session::flash('flash_success_floating', __('metawhatsapp::metawhatsapp.diagnostics_saved'));

        return redirect()->route('metawhatsapp.settings');
    }

    /**
     * The optional record of what Meta has reported about the account.
     *
     * It exists from the first day and not "later, via SQL", because the
     * people who most need it are on shared hosting with no shell. That is the
     * same reason the detailed log moved out of the .env in v1.11.0.
     */
    public function accountEvents()
    {
        $this->requireAdmin();

        $events = \Modules\MetaWhatsApp\Models\AccountEvent::orderByDesc('id')->limit(200)->get();

        // There is no Eloquent relation here because the table has no
        // foreign key, deliberately, like meta_whatsapp_messages: an event
        // outlives the account it belongs to. A lookup loses a deleted
        // channel's name just as much as a relation would; what keeps the
        // row readable is the view's fallback to '#' . $event->account_id.
        $accountNames = \Modules\MetaWhatsApp\Models\WhatsAppAccount::pluck('name', 'id');

        return view('metawhatsapp::account_events', compact('events', 'accountNames'));
    }

    /**
     * Right of erasure (GDPR / RGPD): what the module holds about one
     * person, and taking it out.
     *
     * The screen names the request an administrator is answering, never
     * the outcome: nothing here says, or implies, that clicking leaves an
     * installation compliant. They comply; we hand them the tool and a
     * receipt they can show.
     */
    public function erasure()
    {
        $this->requireAdmin();

        return view('metawhatsapp::erasure');
    }

    /**
     * POST and not GET on purpose: with GET the identifier would travel
     * in the query string and from there into the web server's access
     * log, proxies and browser history, which is the durable copy the
     * receipt works to avoid creating.
     */
    public function erasureSearch(\Illuminate\Http\Request $request)
    {
        $this->requireAdmin();
        $request->validate(['identifier' => 'required|string|max:191']);

        return view('metawhatsapp::erasure', [
            'identifier' => $request->input('identifier'),
            'summary'    => \Modules\MetaWhatsApp\Support\PersonalDataErasure::summary(
                $request->input('identifier')
            ),
            'searched'   => true,
        ]);
    }

    /**
     * Renders the receipt straight from the POST response: no redirect
     * and no Session::flash(), because with flash the text would pass
     * through the session store even for one request. It is the only
     * place in this design that names the person, so it must not persist.
     */
    public function erasureErase(\Illuminate\Http\Request $request)
    {
        $this->requireAdmin();
        $request->validate(['identifier' => 'required|string|max:191']);

        return view('metawhatsapp::erasure', [
            'identifier' => $request->input('identifier'),
            'receipt'    => \Modules\MetaWhatsApp\Support\PersonalDataErasure::erase(
                $request->input('identifier')
            ),
        ]);
    }

    public function create()
    {
        $this->requireAdmin();
        $account        = null;
        $generatedToken = bin2hex(random_bytes(32));
        $mailboxes      = $this->availableMailboxes();
        $webhookUrl     = $this->webhookUrl();
        // The two #57 conditions are passed here as well, although the
        // switch is not offered until the channel exists: the view is the
        // same file, and a variable that only some routes provide is how a
        // blank screen replaces a warning without anything failing.
        $coreEmailCopyDisabled          = CoreCompat::coreChatEmailCopyDisabled();
        $coreEmailCopyMailboxCannotSend = false;

        return view('metawhatsapp::account_form', compact(
            'account',
            'generatedToken',
            'mailboxes',
            'webhookUrl',
            'coreEmailCopyDisabled',
            'coreEmailCopyMailboxCannotSend'
        ));
    }

    public function store(WhatsAppAccountRequest $request)
    {
        if ($request->mailbox_mode === 'new') {
            $mailbox = new Mailbox();
            $mailbox->name       = $request->mailbox_name;
            $mailbox->email      = 'whatsapp-' . $request->phone_number_id . '@channel.internal';
            $mailbox->out_method = Mailbox::OUT_METHOD_PHP_MAIL;
            $mailbox->in_server  = '';
            $mailbox->out_server = '';
            // Folders are created by the core MailboxObserver on the
            // `created` model event (createPublicFolders + syncPersonalFolders
            // + createAdminPersonalFolders). Calling them again here produced a
            // second copy of every public folder, because createPublicFolders()
            // inserts unconditionally while the personal ones skip users that
            // already have folders -- which is why only Unassigned, Drafts,
            // Assigned, Closed, Deleted and Spam appeared twice (issue #30).
            $mailbox->save();
            $mailboxId   = $mailbox->id;
            $autoCreated = true;
        } else {
            $mailboxId   = (int) $request->mailbox_id;
            $autoCreated = false;

            if (WhatsAppAccount::where('mailbox_id', $mailboxId)->exists()) {
                return redirect()->back()->withInput()
                    ->withErrors(['mailbox_id' => __('metawhatsapp::metawhatsapp.mailbox_already_linked')]);
            }
        }

        $account = new WhatsAppAccount();
        $account->fill($request->only([
            'name', 'conversation_subject_template', 'phone_number', 'phone_number_id', 'waba_id', 'app_id',
            'verify_token', 'template_threshold_minutes',
        ]));
        $account->templates            = $this->cleanTemplates($request);
        $account->mailbox_id           = $mailboxId;
        $account->auto_created_mailbox = $autoCreated;
        $account->access_token         = encrypt($request->access_token);
        $account->app_secret           = encrypt($request->app_secret);
        $account->is_active            = true;
        $account->save();

        // Registre automàtic de webhook (roadmap: pas d'instal·lació que
        // sovint es passa per alt manualment). Best-effort: si falla, no
        // bloqueja la creació del compte — l'admin pot reintentar-ho des
        // del botó "Subscribe webhook" a l'edició.
        $client          = $this->readableClient($account);
        $subscribeResult = $client
            ? $client->subscribeWebhook()
            : ['ok' => false, 'error_message' => __('metawhatsapp::metawhatsapp.templates_picker_credentials_unreadable')];
        if ($subscribeResult['ok']) {
            \Session::flash('flash_success_floating', __('metawhatsapp::metawhatsapp.account_created'));
        } else {
            \Session::flash('flash_success_floating', __('metawhatsapp::metawhatsapp.account_created'));
            \Session::flash('flash_warning_floating', __('metawhatsapp::metawhatsapp.webhook_subscribe_failed', [
                'error' => $this->metaTextForFlash($subscribeResult['error_message'] ?? null) ?: __('metawhatsapp::metawhatsapp.test_connection_unknown_error'),
            ]));
        }

        $this->checkMessagingAccountReach($account);
        $this->refreshTokenHealth($account);

        return redirect()->route('metawhatsapp.settings');
    }

    /**
     * #118: warns when Meta will not open the channel's Messaging account with
     * this access token, which is what makes every send fail. Needs no App ID.
     * Called before refreshTokenHealth(), so an invalid token or missing
     * permissions, which are more basic, overwrite it, and it overwrites the
     * "webhook not subscribed" flash on create, its text carrying that hint.
     * Unreadable credentials say nothing here; with an App ID,
     * refreshTokenHealth() reports them.
     */
    protected function checkMessagingAccountReach(WhatsAppAccount $account): void
    {
        $client = $this->readableClient($account);
        if (!$client) {
            return;
        }

        if ($client->checkMessagingAccountAccess()['reaches'] === false) {
            \Session::flash('flash_warning_floating', __('metawhatsapp::metawhatsapp.token_waba_unreachable_warning', [
                'waba' => e($account->waba_id),
            ]));
        }
    }

    /**
     * Pregunta a Meta quan caduca el testimoni i desa la data.
     *
     * Es fa en desar el compte i no en pintar la pantalla: una crida HTTP a
     * cada càrrega del formulari el faria lent i el deixaria a mercè d'una
     * caiguda de Meta. La data de caducitat, a diferència de la validesa, no
     * es mou, així que desar-la és honest; la validesa i els permisos es
     * diuen aquí i ara, i no es guarden enlloc.
     *
     * Best-effort de cap a peus: si no hi ha App ID, si Meta no respon o si
     * el testimoni ja no és viu, el compte es desa igualment. Aquesta pantalla
     * serveix per configurar el canal, no per barrar-lo.
     */
    protected function refreshTokenHealth(WhatsAppAccount $account): void
    {
        if (empty($account->app_id)) {
            return;
        }

        // Unreadable credentials (#87): the save has already happened, which
        // is how the administrator repairs them, so only the check is skipped
        // and the page says why.
        $client = $this->readableClient($account);
        if (!$client) {
            \Session::flash('flash_error_floating', __('metawhatsapp::metawhatsapp.templates_picker_credentials_unreadable'));
            return;
        }

        $result = $client->checkToken();

        if (!$result['checked'] || !$result['ok']) {
            $this->tokenCheckRefused($account, $result);
            return;
        }

        $account->token_expires_at = $result['expires_at'] ? \Carbon\Carbon::createFromTimestamp($result['expires_at']) : null;
        $account->token_checked_at = now();
        // #94: kept until a check Meta answers finds the token valid, so the
        // panel does not say "Does not expire" for a token Meta calls dead.
        $account->token_invalid_at = $result['valid'] === false ? now() : null;
        $account->save();

        if ($result['valid'] === false) {
            \Session::flash('flash_warning_floating', __('metawhatsapp::metawhatsapp.token_invalid_warning'));
            return;
        }

        $missing = array_diff(self::REQUIRED_SCOPES, $result['scopes']);
        if ($missing) {
            \Session::flash('flash_warning_floating', __('metawhatsapp::metawhatsapp.token_missing_scopes_warning', [
                'scopes' => implode(', ', $missing),
            ]));
        }
    }

    /**
     * A token check Meta did not answer (#88): a mistyped or rotated App
     * Secret, an outage, a network error. It used to return without a word,
     * and the panel then said "Does not expire".
     *
     * The old date and the moment of the last good check are cleared, so the
     * panel says the token is not confirmed instead of repeating a date that
     * may belong to a token that was just replaced. The log line carries
     * Meta's code and message and nothing else: never the URL, the headers,
     * the token or the secret. Meta's message is cut and escaped before it
     * reaches the page, because the core prints floating flashes as HTML.
     */
    private function tokenCheckRefused(WhatsAppAccount $account, array $result): void
    {
        $account->token_expires_at = null;
        $account->token_checked_at = null;
        $account->token_invalid_at = null;
        $account->save();

        $message = mb_substr(trim((string) ($result['error_message'] ?? '')), 0, self::TOKEN_CHECK_MESSAGE_LIMIT);
        if ($message === '') {
            $message = __('metawhatsapp::metawhatsapp.test_connection_unknown_error');
        }

        \Log::warning('[MetaWhatsApp] Meta refused the token check', [
            'account_id'    => $account->id,
            'error_code'    => $result['error_code'] ?? null,
            'error_message' => $message,
        ]);

        \Session::flash('flash_warning_floating', __('metawhatsapp::metawhatsapp.token_check_failed_warning', [
            'message' => e($message),
        ]));
    }

    public function edit($id)
    {
        $this->requireAdmin();
        $account    = WhatsAppAccount::with('mailbox')->findOrFail($id);
        $webhookUrl = $this->webhookUrl();

        // Instantània de salut: es llegeix de meta_whatsapp_messages, cap
        // dada nova a persistir (delivered_at/read_at/error_code ja existeixen).
        $healthSnapshot = [
            'last_inbound'  => WhatsAppMessage::where('account_id', $account->id)
                ->where('direction', WhatsAppMessage::DIRECTION_INBOUND)
                ->latest('id')->first(),
            'last_outbound' => WhatsAppMessage::where('account_id', $account->id)
                ->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)
                ->latest('id')->first(),
            'last_error'    => WhatsAppMessage::where('account_id', $account->id)
                ->where('status', WhatsAppMessage::STATUS_FAILED)
                ->latest('id')->first(),
        ];

        // Només es calcula si l'administrador ha engegat el comptador: qui no
        // el vol no paga la consulta a cada visita al formulari.
        $serviceMessagesThisMonth = $account->usage_counter_enabled
            ? ServiceUsage::sentThisMonth($account)
            : 0;
        $serviceUsageSince = ServiceUsage::monthStart()->format('Y-m-d');

        // Issue #57. The E-mail copy switch below only means anything while
        // the core offers that feature at all, and two conditions outside
        // this module can take it away. Both are said next to the switch
        // rather than acted on: with the core's gate closed there is nothing
        // for this module to do differently.
        //
        // The installation-wide one, which an administrator sets in .env.
        $coreEmailCopyDisabled = CoreCompat::coreChatEmailCopyDisabled();

        // And the per-channel one. From the release after 1.8.252 the core
        // also gates the checkbox on `$mailbox->isOutActive()`, which is
        // false for a mailbox whose outgoing method is SMTP with no server
        // filled in, and for any mailbox a module's `mailbox.out_active`
        // filter refuses. A mailbox this module creates sends through PHP
        // mail, which counts as active with nothing configured, so this is
        // silent on a channel left as it was made.
        $coreEmailCopyMailboxCannotSend = $account->mailbox
            ? !$account->mailbox->isOutActive()
            : false;

        return view('metawhatsapp::account_form', compact(
            'account',
            'webhookUrl',
            'healthSnapshot',
            'serviceMessagesThisMonth',
            'serviceUsageSince',
            'coreEmailCopyDisabled',
            'coreEmailCopyMailboxCannotSend'
        ));
    }

    public function update(WhatsAppAccountRequest $request, $id)
    {
        $account = WhatsAppAccount::findOrFail($id);

        // L'associació canal-bústia és immutable en edició (spec v0.3 §3.2).
        $account->fill($request->only([
            'name', 'conversation_subject_template', 'phone_number', 'phone_number_id', 'waba_id', 'app_id',
            'verify_token', 'template_threshold_minutes',
        ]));
        $account->templates = $this->cleanTemplates($request);
        // Una casella desmarcada no viatja al request, així que s'ha de
        // decidir explícitament i no deixar-la al que hi hagués abans.
        //
        // Sense `Request::boolean()`: no existeix en aquesta versió de Laravel
        // (el contenidor corre la 5.5.40, no la 5.8 que dèiem) i cridar-la
        // llançava una BadMethodCallException, o sigui un 500 en desar
        // qualsevol canal i l'edició perduda.
        $account->usage_counter_enabled = (bool) $request->input('usage_counter_enabled');
        $account->allow_core_email_copy  = (bool) $request->input('allow_core_email_copy');
        if ($request->filled('access_token')) {
            $account->access_token = encrypt($request->access_token);
        }
        if ($request->filled('app_secret')) {
            $account->app_secret = encrypt($request->app_secret);
        }
        $account->save();

        $this->checkMessagingAccountReach($account);
        $this->refreshTokenHealth($account);

        \Session::flash('flash_success_floating', __('metawhatsapp::metawhatsapp.account_updated'));
        return redirect()->route('metawhatsapp.settings');
    }

    public function destroy($id)
    {
        $this->requireAdmin();
        $account = WhatsAppAccount::with('mailbox')->findOrFail($id);
        $mailbox = $account->mailbox;
        $autoCreated = $account->auto_created_mailbox;

        // Ordre imposat per la FK ON DELETE RESTRICT: primer el compte, després la bústia.
        // L'enderroc viu a ChannelTeardown perquè el ganxo mailbox.before_delete
        // (T01) ha de fer exactament el mateix i no una còpia.
        $teardown = \Modules\MetaWhatsApp\Support\ChannelTeardown::forAccount($account);

        if ($autoCreated && $mailbox) {
            if ($mailbox->conversations()->exists()) {
                $this->flashTeardown($teardown, __('metawhatsapp::metawhatsapp.account_deleted_mailbox_kept'));
                return redirect()->route('metawhatsapp.settings');
            }
            $mailbox->delete();
        }

        $this->flashTeardown($teardown, __('metawhatsapp::metawhatsapp.account_deleted'));
        return redirect()->route('metawhatsapp.settings');
    }

    /**
     * Text Meta wrote (an error message, a verified name), ready for a
     * floating flash: trimmed, cut like tokenCheckRefused() and
     * flashTeardown(), and escaped, because the core prints floating flashes
     * as HTML. An empty string when there is nothing, so the caller's own
     * fallback (our text, not escaped) takes over with ?:.
     */
    private function metaTextForFlash($text): string
    {
        $text = mb_substr(trim((string) $text), 0, self::TOKEN_CHECK_MESSAGE_LIMIT);

        return $text === '' ? '' : e($text);
    }

    /**
     * One flash for both exits of destroy().
     *
     * When Meta refused the unsubscribe the channel is still gone, so this
     * is not an error, but the administrator is left with something to do
     * and nobody else will tell them: the subscription has to be removed
     * by hand, or Meta keeps delivering events that this installation now
     * refuses and retries each one for up to seven days, to every app
     * subscribed to that account (`webhooks_overview`, corpus of
     * 2026-11-22). Meta's own reason is appended untranslated, because it
     * is Meta's sentence and not ours, and it is cut and escaped first (#87).
     */
    protected function flashTeardown(array $teardown, string $done)
    {
        if ($teardown['unsubscribed'] === false) {
            $message = $done . ' ' . __('metawhatsapp::metawhatsapp.account_deleted_unsubscribe_failed');
            // Cut and escaped like tokenCheckRefused(): the core prints
            // floating flashes as HTML.
            $error = mb_substr(trim((string) ($teardown['error'] ?? '')), 0, self::TOKEN_CHECK_MESSAGE_LIMIT);
            if ($error !== '') {
                $message .= ' (' . e($error) . ')';
            }
            \Session::flash('flash_warning_floating', $message);

            return;
        }

        \Session::flash('flash_success_floating', $done);
    }

    /**
     * Botó "Test connection" del formulari de compte: crida lleugera a
     * Graph API per confirmar que el phone_number_id i el token encara són
     * vàlids, sense enviar cap missatge. Resultat via flash, redirigint a
     * edit(), mateix patró que la resta d'accions d'aquest controlador.
     */
    public function testConnection($id)
    {
        $this->requireAdmin();
        $account = WhatsAppAccount::findOrFail($id);

        $client = $this->readableClient($account);
        if (!$client) {
            \Session::flash('flash_error_floating', __('metawhatsapp::metawhatsapp.templates_picker_credentials_unreadable'));
            return redirect()->route('metawhatsapp.edit', $id);
        }
        $result = $client->testConnection();

        if ($result['ok']) {
            // El test de connexió ja és una comprovació en viu deliberada, o
            // sigui que és el lloc on preguntar pels grups sense encarir cada
            // càrrega del formulari. Si falla, no s'escriu res: val més "no
            // comprovat" que una xifra vella presentada com si fos d'ara.
            $groups = $client->listGroups();
            if ($groups['ok']) {
                $account->groups_count      = $groups['count'];
                $account->groups_checked_at = now();
                $account->save();
            }

            // Reactivació guiada (issue #9): un test de connexió amb èxit
            // sobre un compte desactivat (p. ex. per un error 190 anterior)
            // el reactiva automàticament, amb audit trail (qui/quan).
            if (!$account->is_active) {
                $account->is_active      = true;
                $account->reactivated_at = now();
                $account->reactivated_by = auth()->id();
                $account->save();

                \Session::flash('flash_success_floating', __('metawhatsapp::metawhatsapp.account_reactivated', [
                    'name' => $this->metaTextForFlash($result['verified_name'] ?? null) ?: e($account->phone_number),
                ]));
            } else {
                \Session::flash('flash_success_floating', __('metawhatsapp::metawhatsapp.test_connection_success', [
                    'name' => $this->metaTextForFlash($result['verified_name'] ?? null) ?: e($account->phone_number),
                ]));
            }
        } else {
            \Session::flash('flash_error_floating', __('metawhatsapp::metawhatsapp.test_connection_failed', [
                'error' => $this->metaTextForFlash($result['error_message'] ?? null) ?: __('metawhatsapp::metawhatsapp.test_connection_unknown_error'),
            ]));
        }

        return redirect()->route('metawhatsapp.edit', $id);
    }

    /**
     * Registre manual de webhook (roadmap): reintent per si l'automàtic en
     * crear el compte va fallar, o per readoptar la subscripció si algú
     * l'ha revocada des del Meta App Dashboard.
     */
    public function subscribeWebhook($id)
    {
        $this->requireAdmin();
        $account = WhatsAppAccount::findOrFail($id);

        $client = $this->readableClient($account);
        if (!$client) {
            \Session::flash('flash_error_floating', __('metawhatsapp::metawhatsapp.templates_picker_credentials_unreadable'));
            return redirect()->route('metawhatsapp.edit', $id);
        }
        $result = $client->subscribeWebhook();

        if ($result['ok']) {
            \Session::flash('flash_success_floating', __('metawhatsapp::metawhatsapp.webhook_subscribed_success'));
        } else {
            \Session::flash('flash_error_floating', __('metawhatsapp::metawhatsapp.webhook_subscribe_failed', [
                'error' => $this->metaTextForFlash($result['error_message'] ?? null) ?: __('metawhatsapp::metawhatsapp.test_connection_unknown_error'),
            ]));
        }

        return redirect()->route('metawhatsapp.edit', $id);
    }

    /**
     * Banner de finestra expirada: enviament manual de la plantilla de
     * recuperació des de la conversa. Mateix guard d'autorització que
     * ConversationsController::view() del core (policy viewCached).
     */
    public function sendTemplate($id, \Illuminate\Http\Request $request)
    {
        [$conversation, $account, $phone, $noPhone] = $this->resolveModuleConversation($id, $request);

        $template = null;
        $refusal  = $this->bannerTemplateRefusal($request, $conversation, $account, $phone, $noPhone, $template);
        if ($refusal !== null) {
            return $this->refuseBannerTemplate($refusal);
        }

        // Text de l'auditoria (issue #2, punt 3): el recovery_text llegible
        // configurat per l'admin, si n'hi ha; si no, el nom de la plantilla.
        // A row edited by hand may lack the key, which on PHP 8 is an
        // ErrorException under FreeScout's error_reporting(-1), so a 500.
        $thread = $this->claimTemplateSend($conversation, $account, e(($template['recovery_text'] ?? null) ?: $template['id']), $before);
        if (is_string($thread)) {
            // Refused under the lock: the window reopened, or another template is pending.
            return $this->refuseBannerTemplate($thread);
        }

        $queued = $this->queueTemplate($conversation, $thread, $before, function () use ($account, $thread, $phone, $template) {
            SendWhatsAppTemplate::dispatch($account->id, $thread->id, $phone, $template['id'], $template['language']);
        });
        if (!$queued) {
            return $this->refuseBannerTemplate(__('metawhatsapp::metawhatsapp.template_queue_failed'));
        }
        $this->announceTemplateThread($conversation, $thread);

        \Session::flash('flash_success_floating', __('metawhatsapp::metawhatsapp.template_sent'));
        return redirect()->back();
    }

    /**
     * The banner's refusal. The banner lives on the conversation page, which
     * does not print the send_template error bag (only the picker does). The
     * core's floating flash is rendered by its layout on every page, outside
     * the banner, so the live refresh of the banner (window-state.js) can
     * neither remove it nor show it a second time.
     */
    private function refuseBannerTemplate(string $refusal): \Illuminate\Http\RedirectResponse
    {
        \Session::flash('flash_error_floating', $refusal);

        return $this->refuseTemplate($refusal);
    }

    /**
     * Every reason the banner's send is refused before the lock, in the
     * order they are checked, as the message to show; null when the send may
     * go on to claimTemplateSend(), which checks the window and the pending
     * template under the lock. $template is set to the template to send.
     */
    private function bannerTemplateRefusal(\Illuminate\Http\Request $request, Conversation $conversation, WhatsAppAccount $account, ?string $phone, ?string $noPhone, &$template): ?string
    {
        if ($refusal = $this->unreadableCredentialsRefusal($account)) {
            return $refusal;
        }
        if (!$phone) {
            return __($noPhone);
        }

        $templates = $account->getTemplateList();
        if (empty($templates)) {
            return __('metawhatsapp::metawhatsapp.template_not_configured');
        }

        // With a single template configured the banner sends no template_id
        // (compatible with the single-template form); with several, the
        // button pressed has to say which one.
        if ($request->filled('template_id') && $request->filled('template_language')) {
            $template = $account->findTemplate($request->input('template_id'), $request->input('template_language'));
        } else {
            $template = count($templates) === 1 ? $templates[0] : null;
        }
        if (!$template) {
            return __('metawhatsapp::metawhatsapp.template_not_configured');
        }

        return null;
    }

    /**
     * Live refresh for the clock/banner wrappers — see
     * docs/superpowers/specs/2026-11-03-metawhatsapp-window-clock-live-update-design.md.
     * Returns the SAME HTML a fresh page load would render for both,
     * via WindowState — never a separate representation of the state
     * that could drift from what conversation.after_subject/
     * after_subject_block already show.
     */
    public function windowState($id)
    {
        [$conversation, $account] = $this->resolveModuleConversation($id);

        return response()->json([
            'clock'  => \Modules\MetaWhatsApp\Support\WindowState::renderClock($conversation, $account),
            'banner' => \Modules\MetaWhatsApp\Support\WindowState::renderBanner($conversation, $account),
            // #86: a page waiting on a template Meta has not answered for
            // asks again here (send-once.js), and gives its buttons back as
            // soon as this says the template was accepted or failed.
            'pending' => $account->is_active ? PendingTemplate::describe($conversation->id) : null,
        ]);
    }

    /**
     * Picker de plantilles en viu (issue #2, punt 2 — versió completa amb
     * fetch dinàmic de Meta i variables, kapsowhatsapp-style). Complementa
     * la llista estàtica del banner, no la substitueix: aquí es llisten
     * TOTES les plantilles APPROVED del WABA, amb un input per variable
     * ({{n}}) detectada al cos.
     */
    public function browseTemplates($id)
    {
        [$conversation, $account, $phone] = $this->resolveModuleConversation($id);

        // The list is cached for two minutes per account and credentials
        // (the key changes by itself when the WABA or the token does, and
        // holds neither). Only a complete, successful list is stored, so a
        // truncated or failed one is asked for again on the next open.
        // ?refresh=1 skips the read and rewrites the entry. What is stored
        // is the list as listTemplates() returns it: the shape token is
        // added below, on every render, and never reaches the cache.
        // A channel whose token or secret cannot be decrypted (APP_KEY
        // changed, or the database came from another install) is explained
        // on the page (#87): no client is built, Meta is not called and
        // nothing is cached. Both are checked, and before the cache read,
        // the same as the sends: listing needs only the token, so a readable
        // token next to an unreadable secret used to list templates with
        // send buttons that every send then refused.
        if (!$account->credentialsAreReadable()) {
            $result = [
                'ok' => false, 'templates' => [], 'incomplete' => null, 'pages_read' => 0,
                'error_message' => '', 'credentials_unreadable' => true,
            ];
        } else {
            $key    = 'metawhatsapp:templates:' . $account->id . ':'
                . sha1($account->waba_id . '|' . $account->readAccessToken());
            $result = request()->query('refresh') === '1' ? null : \Cache::get($key);

            if (!is_array($result) || empty($result['ok']) || !isset($result['templates'])) {
                $result = app(WhatsAppApiClient::class, ['account' => $account])->listTemplates();
                if (!empty($result['ok']) && $result['incomplete'] === null) {
                    \Cache::put($key, $result, now()->addSeconds(120));
                }
            }
        }

        // A token per sendable template, bound to this conversation.
        foreach ($result['templates'] as $i => $template) {
            if (empty($template['blocked'])) {
                $result['templates'][$i]['shape_token'] = TemplateShapeToken::issue(
                    (int) $account->id,
                    (int) $conversation->id,
                    $template['name'],
                    $template['language'],
                    TemplateParameters::shape($template)
                );
            }
        }

        $refill = $this->refillFromOldInput($result['templates'], $account, $conversation);
        foreach ($result['templates'] as $i => $template) {
            $result['templates'][$i]['refill'] = $refill[$i];
        }

        // The field that failed is marked only in the form that was refused.
        $failed = session('metawhatsapp_failed_field');
        $found  = is_string($failed) ? $this->refusedTemplate($result['templates'], $account, $conversation) : null;
        if ($found !== null) {
            $result['templates'][$found[0]]['failed_field'] = $failed;
            // Only 'too_long' or 'control' is ever flashed; anything else marks no message.
            $problem = session('metawhatsapp_failed_problem');
            $result['templates'][$found[0]]['failed_problem'] = in_array($problem, ['too_long', 'control'], true) ? $problem : null;
        }

        $pending     = PendingTemplate::find($conversation->id);
        $unconfirmed = $pending ? null : PendingTemplate::unconfirmed($conversation->id);

        return view('metawhatsapp::templates_picker', compact('conversation', 'account', 'phone', 'result', 'pending', 'unconfirmed'));
    }

    /**
     * Sends a template from the live picker (#83, #85). Name, language and
     * the fields to fill all come from the signed shape the picker put in the
     * form (TemplateShapeToken), never from the form itself; the form only
     * supplies the values, and only for exactly the fields that shape lists.
     * Same window and idempotency guards as sendTemplate(), checked after the
     * form and before anything is written or queued.
     */
    public function sendDynamicTemplate($id, \Illuminate\Http\Request $request)
    {
        [$conversation, $account, $phone, $noPhone] = $this->resolveModuleConversation($id);
        if ($refusal = $this->unreadableCredentialsRefusal($account)) {
            return $this->refusePickerTemplate($refusal);
        }
        if (!$phone) {
            return $this->refusePickerTemplate(__($noPhone));
        }

        $send = $this->templateSendFromRequest($request, $account, $conversation);
        if ($send instanceof \Symfony\Component\HttpFoundation\Response) {
            return $send;
        }

        // The note is a thread body, shown as HTML to every agent. The
        // purifier drops scripts but keeps an <img>, so a value could load a
        // remote image for each of them: escape what the agent typed. The
        // "[WhatsApp template]" prefix the idempotency guard matches is ours
        // and stays as it is.
        $label  = e($send['name']) . (empty($send['values']) ? '' : ' (' . implode(', ', array_map('e', $send['values'])) . ')');
        $thread = $this->claimTemplateSend($conversation, $account, $label, $before);
        if (is_string($thread)) {
            return $this->refusePickerTemplate($thread);
        }

        $queued = $this->queueTemplate($conversation, $thread, $before, function () use ($account, $thread, $phone, $send) {
            if ($send['components'] === null) {
                // The shape 3.3.1 sent: no fields, or positional body fields
                // only. Same job, same bytes to Meta.
                SendWhatsAppTemplate::dispatch($account->id, $thread->id, $phone, $send['name'], $send['language'], $send['values']);
            } else {
                SendWhatsAppTemplate::dispatch($account->id, $thread->id, $phone, null, null, null, [
                    'name'       => $send['name'],
                    'language'   => $send['language'],
                    'components' => $send['components'],
                ]);
            }
        });
        if (!$queued) {
            return $this->refusePickerTemplate(__('metawhatsapp::metawhatsapp.template_queue_failed'));
        }
        $this->announceTemplateThread($conversation, $thread);

        \Session::flash('flash_success_floating', __('metawhatsapp::metawhatsapp.template_sent'));

        // T26. Back from here is the picker, because that is where the form
        // was posted from. The agent has just sent a message, so the page
        // worth showing is the conversation carrying it. Only this redirect
        // moves: the refusals above and in the shared guard stay where they
        // are, because an error has to be read on the page that raised it,
        // and sendTemplate() keeps ->back() because the banner it answers
        // already lives on the conversation.
        return redirect()->route('conversations.view', ['id' => $conversation->id]);
    }

    /**
     * Reads the picker form against the signed shape. Returns what to send,
     * ['name', 'language', 'values' (in field order), 'components' (null for
     * the 3.3.1 job shape)], or the redirect that refuses it. Nothing is
     * written or queued here, so a refusal leaves no trace.
     *
     * In order: a missing or unreadable token (which is also what a picker
     * page from before 3.4.0 posts) asks for the list to be opened again; a
     * blocked shape is not sent; the posted fields must be exactly the
     * shape's fields, as strings; each value is trimmed and checked with the
     * signed max_length. The empty string arrives as null, because the core
     * runs ConvertEmptyStringsToNull, so null counts as an empty value.
     *
     * @return array|\Illuminate\Http\RedirectResponse
     */
    private function templateSendFromRequest(\Illuminate\Http\Request $request, WhatsAppAccount $account, Conversation $conversation)
    {
        $refuse = function ($key, array $replace = [], $fieldId = null, $problem = null) {
            return $this->refusePickerTemplate(__('metawhatsapp::metawhatsapp.' . $key, $replace), $fieldId, $problem);
        };

        $token  = $request->input('template_token');
        $signed = is_string($token) && $token !== ''
            ? TemplateShapeToken::read($token, (int) $account->id, (int) $conversation->id)
            : null;
        if ($signed === null) {
            return $refuse('template_picker_reload');
        }

        $shape = $signed['shape'];
        if (!empty($shape['blocked'])) {
            return $refuse('template_not_configured');
        }

        $posted = $request->input('values', []);
        if ($posted === null) {
            $posted = [];
        }
        if (!is_array($posted)) {
            return $refuse('template_picker_reload');
        }

        $received = [];
        foreach ($posted as $slot => $entries) {
            if (!is_array($entries)) {
                return $refuse('template_picker_reload');
            }
            foreach ($entries as $key => $value) {
                if ($value !== null && !is_string($value)) {
                    return $refuse('template_picker_reload');
                }
                $received[$slot . '.' . $key] = $value;
            }
        }

        $ids = [];
        foreach ($shape['fields'] as $field) {
            $ids[] = $field['id'];
        }
        $receivedIds = array_map('strval', array_keys($received));
        sort($ids);
        sort($receivedIds);
        if ($ids !== $receivedIds) {
            return $refuse('template_picker_reload');
        }

        $values = [];
        foreach ($shape['fields'] as $field) {
            $value   = trim((string) $received[$field['id']]);
            $problem = TemplateParameters::validateValue($field['slot'], $value, $field['max_length']);
            if ($problem === 'empty') {
                return $refuse('template_value_missing', [], $field['id'], $problem);
            }
            if ($problem !== null) {
                // The field is named the way the page labels it; a button has
                // no text in the signed shape, so it is "the link".
                $named = TemplateFieldLabel::for($field, $shape['format']);
                $key = $problem === 'control'
                    ? 'template_value_control'
                    : ($field['slot'] === 'button' ? 'template_value_too_long_link' : 'template_value_too_long');

                return $refuse($key, ['field' => $named, 'max' => (int) $field['max_length']], $field['id'], $problem);
            }
            $values[$field['id']] = $value;
        }

        $legacy = true;
        foreach ($shape['fields'] as $field) {
            if ($field['slot'] !== 'body' || $shape['format'] !== 'positional' || !ctype_digit($field['key'])) {
                $legacy = false;
            }
        }

        if ($legacy) {
            $ordered = $shape['fields'];
            usort($ordered, function ($a, $b) {
                return (int) $a['key'] - (int) $b['key'];
            });
            $variables = [];
            foreach ($ordered as $field) {
                $variables[] = $values[$field['id']];
            }

            return ['name' => $signed['name'], 'language' => $signed['language'], 'values' => $variables, 'components' => null];
        }

        try {
            $components = TemplateParameters::components($shape, $values);
        } catch (\InvalidArgumentException $e) {
            return $refuse('template_picker_reload');
        }

        return [
            'name'       => $signed['name'],
            'language'   => $signed['language'],
            'values'     => array_values($values),
            'components' => $components,
        ];
    }

    /**
     * The client for an account, or null when its stored token or secret
     * cannot be decrypted (#87). Asked up front so the caller can explain it
     * instead of answering with a 500; the catch is the second line, for
     * credentials that change between the check and the construction.
     */
    private function readableClient(WhatsAppAccount $account): ?WhatsAppApiClient
    {
        if (!$account->credentialsAreReadable()) {
            return null;
        }

        try {
            return app(WhatsAppApiClient::class, ['account' => $account]);
        } catch (\Modules\MetaWhatsApp\Support\CredentialsUnreadable $e) {
            return null;
        }
    }

    /**
     * Both send actions refuse a channel whose credentials cannot be read
     * (#87) before anything is written or queued: the job could not send it,
     * and an audit thread would say a template went out when none can.
     * Returns the message to refuse with, or null.
     */
    private function unreadableCredentialsRefusal(WhatsAppAccount $account): ?string
    {
        if ($account->credentialsAreReadable()) {
            return null;
        }

        return $this->credentialsUnreadableMessage();
    }

    /**
     * What a user is told when a channel's credentials cannot be read. The
     * channel settings are admin-only, so an agent is told to ask an
     * administrator instead of being sent to a 403 (#87). The same split as
     * $canConfigure in the banner and the picker.
     */
    private function credentialsUnreadableMessage(): string
    {
        return auth()->user() && auth()->user()->isAdmin()
            ? __('metawhatsapp::metawhatsapp.templates_picker_credentials_unreadable')
            : __('metawhatsapp::metawhatsapp.credentials_unreadable_agent');
    }

    /**
     * Back to the page the form was posted from, with the refusal in the
     * send_template error bag. Every template refusal goes through here.
     */
    private function refuseTemplate(string $message): \Illuminate\Http\RedirectResponse
    {
        return redirect()->back()->withErrors(['send_template' => $message]);
    }

    /**
     * The picker's refusal: the same, and the form is flashed so the page can
     * show it again (#92), with the id of the field that failed, if one did,
     * so the page can mark it and say what is wrong with it. The banner has no form to refill and keeps
     * refuseTemplate().
     */
    private function refusePickerTemplate(string $message, ?string $fieldId = null, ?string $problem = null): \Illuminate\Http\RedirectResponse
    {
        $response = $this->refuseTemplate($message)->withInput();
        if ($fieldId === null) {
            return $response;
        }

        // The problem ('too_long' or 'control', never the value) lets the
        // picker write the message under the field with the label it draws.
        return $response->with('metawhatsapp_failed_field', $fieldId)->with('metawhatsapp_failed_problem', $problem);
    }

    /**
     * The template whose form the refused post came from: the index in
     * $templates and the signed token it was posted with, or null. Only a
     * template whose signed token (this account, this conversation) names the
     * same template and the same shape matches. The refill and the failed
     * field mark both follow this, so they never disagree.
     *
     * @return array|null [index, signed]
     */
    private function refusedTemplate(array $templates, WhatsAppAccount $account, Conversation $conversation): ?array
    {
        $old    = old('template_token');
        $signed = is_string($old) && $old !== ''
            ? TemplateShapeToken::read($old, (int) $account->id, (int) $conversation->id)
            : null;
        if ($signed === null) {
            return null;
        }

        foreach ($templates as $i => $template) {
            if (!empty($template['blocked'])
                || $template['name'] !== $signed['name'] || $template['language'] !== $signed['language']
                || !TemplateShapeToken::sameShape($signed['shape'], TemplateParameters::shape($template))) {
                continue;
            }

            return [$i, $signed];
        }

        return null;
    }

    /**
     * What the agent typed in the refused form, per template: field id to
     * string. Only the template refusedTemplate() finds gets any, and only
     * the fields of the current shape; nothing else of old() is read.
     */
    private function refillFromOldInput(array $templates, WhatsAppAccount $account, Conversation $conversation): array
    {
        $refill = array_fill_keys(array_keys($templates), []);
        $typed  = old('values');
        $found  = $this->refusedTemplate($templates, $account, $conversation);
        if ($found === null || !is_array($typed)) {
            return $refill;
        }

        $i = $found[0];
        foreach (TemplateParameters::shape($templates[$i])['fields'] as $field) {
            $key = $field['slot'] === 'button' ? $field['button_index'] : $field['key'];
            if (isset($typed[$field['slot']]) && is_array($typed[$field['slot']])
                && isset($typed[$field['slot']][$key]) && is_string($typed[$field['slot']][$key])) {
                $refill[$i][$field['id']] = $typed[$field['slot']][$key];
            }
        }

        return $refill;
    }

    /**
     * Resolves a module conversation (one with at least one
     * meta_whatsapp_messages row) behind the same authorization guard as the
     * core's ConversationsController::view() (policy viewCached). Returns
     * [conversation, account, to|null, refusal|null].
     *
     * The recipient is ReplyRecipient's, the one a reply would use (3.7.0
     * review of #76): a number, or a marked business-scoped ID when that is
     * all the customer sent (#75), passed to the job as it is and read only
     * through ReplyRecipient::recipientOf(). When there is none, refusal is
     * the key of the template refusal that says why
     * (ReplyRecipient::forTemplate()). The
     * account is the one that sends for the conversation, its current
     * mailbox's (ConversationAccount::sending(), #103), the same one the
     * clock, the banner and the reply use. A conversation without module
     * rows, or in a mailbox with no account, is a 404, as before.
     *
     * $bannerForm is the banner's POST. The banner says which account it
     * offered its templates from (account_id), and the send is refused with
     * a floating note, never sent from another account, when that is no
     * longer the conversation's account: it was moved to another channel's
     * mailbox, or to one with none, after the page was rendered. A banner
     * rendered before 3.9.0 carries no account_id and is not checked. The
     * picker needs no such field: its signed token is bound to the account
     * (TemplateShapeToken), so a move makes it ask for the list again.
     */
    private function resolveModuleConversation($id, ?\Illuminate\Http\Request $bannerForm = null): array
    {
        $conversation = Conversation::find($id);
        if (!$conversation) {
            abort(404);
        }

        if (!auth()->user() || !auth()->user()->can('viewCached', $conversation)) {
            abort(403);
        }

        if (!ConversationAccount::hasModuleRows($conversation)) {
            abort(404);
        }

        $account = ConversationAccount::sending($conversation);
        // A banner rendered before 3.9.0 has no account_id and is not
        // checked (accepted, 20-12): it sends from the mailbox's account,
        // the one the reply uses.
        if ($bannerForm !== null && $bannerForm->has('account_id')) {
            $offered = $bannerForm->input('account_id');
            if (!$account || !is_string($offered) || !ctype_digit($offered) || (int) $offered !== (int) $account->id) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(
                    $this->refuseBannerTemplate(__('metawhatsapp::metawhatsapp.template_account_changed'))
                );
            }
        }
        // No account now: a 404, as before 3.9.0, for the endpoint, the
        // picker and its POST. The picker POST after a move to a mailbox
        // without an account therefore gets a 404 and not a note (accepted,
        // 20-12): nothing is sent, and only the banner form says which
        // account it offered.
        if (!$account) {
            abort(404);
        }

        $recipient = \Modules\MetaWhatsApp\Support\ReplyRecipient::forTemplate($conversation);

        return [$conversation, $account, $recipient['to'], $recipient['refusal']];
    }

    /**
     * Checks the window again on the server (the banner or the picker may
     * have been rendered long ago) and refuses a template while another one
     * is pending (PendingTemplate, #86). Returns the message to refuse
     * with, or null when the send may go ahead.
     */
    private function templateWindowOrPendingRefusal(Conversation $conversation, WhatsAppAccount $account): ?string
    {
        if (!WhatsAppMessage::windowExpired($conversation->id, $account)) {
            return __('metawhatsapp::metawhatsapp.template_window_open');
        }

        // Same rule as the banner and the picker (#86): a template blocks
        // another one until Meta has accepted it (then for 60 seconds) or
        // failed it, or until PendingTemplate::CEILING passes.
        if (PendingTemplate::find($conversation->id)) {
            return __('metawhatsapp::metawhatsapp.template_already_sent');
        }

        return null;
    }

    /**
     * Checks the window and the pending template and writes the audit thread
     * under a row lock on the conversation (#91), so two POSTs for one
     * conversation can never both get past the check: the second waits for
     * the first to commit and then finds its thread pending. Returns the
     * audit thread, or the message to refuse with.
     *
     * The lock is the first statement of the transaction. Under MySQL's
     * REPEATABLE READ the snapshot is taken at the first plain read, so a
     * read before the lock would let the waiting request check against what
     * was there before the first one committed. For the same reason no
     * transaction may be open when this runs: Laravel would only add a
     * savepoint inside it. Both send actions call this from a plain web
     * request.
     *
     * Only the lock, the check and the insert are inside. The push to open
     * pages and the job come after the commit (the caller does both), so the
     * lock is held for milliseconds and no job can run before its thread is
     * visible.
     *
     * One attempt, the default: the insert fires thread.created, and other
     * modules' listeners must not run twice. A deadlock or a lock wait
     * timeout (the conversation row is also written by the inbound job and
     * by a customer change) is refused with "please try again"; any other
     * error goes out as before.
     *
     * $before gets, read under the lock and before the insert, the columns
     * of the conversation row that ThreadObserver::created() is about to
     * write for the audit thread (TEMPLATE_OBSERVER_COLUMNS), raw. If the
     * job cannot be queued, removeTemplateAuditThread() puts them back. It
     * stays in this request's memory: nothing is stored for it.
     *
     * @return Thread|string
     */
    private function claimTemplateSend(Conversation $conversation, WhatsAppAccount $account, string $label, ?array &$before = null)
    {
        $refusal = null;
        $thread  = null;
        $before  = null;

        try {
            \DB::transaction(function () use ($conversation, $account, $label, &$refusal, &$thread, &$before) {
                $locked = Conversation::whereKey($conversation->id)->lockForUpdate()->first();
                if ($locked) {
                    $before = array_intersect_key($locked->getAttributes(), array_flip(self::TEMPLATE_OBSERVER_COLUMNS));
                }

                $refusal = $this->templateWindowOrPendingRefusal($conversation, $account);
                if ($refusal !== null) {
                    return;
                }

                $thread = $this->createTemplateAuditThread($conversation, $label);
            });
        } catch (\Exception $e) {
            if (!$this->causedByDeadlock($e)) {
                throw $e;
            }

            \Log::warning('[MetaWhatsApp] A template send was refused: the conversation was locked by another write', [
                'conversation_id' => $conversation->id,
                'error'           => \Modules\MetaWhatsApp\Support\Logger::describe($e),
            ]);

            return __('metawhatsapp::metawhatsapp.template_try_again');
        }

        return $refusal ?? $thread;
    }

    /**
     * Thread d'auditoria: deixa constància visible a la conversa de qui i
     * quan s'ha disparat l'enviament d'una plantilla (estàtica o dinàmica).
     * Written inside claimTemplateSend()'s lock; the caller announces it
     * after the commit.
     */
    private function createTemplateAuditThread(Conversation $conversation, string $bodyText): Thread
    {
        $thread = new Thread();
        $thread->conversation_id    = $conversation->id;
        // The conversation's assignee, not whoever pressed the button. The
        // core writes this column that way on every published thread
        // (ConversationsController line 1117, and Thread::create's own
        // fallback), and uses the auth user only for drafts. Putting the
        // sender here named them as the assignee in the thread group label
        // and could make the next thread look like an assignment change to
        // Subscription::usersToNotify(). Who sent it is created_by_user_id,
        // set below. Found by review as the third writer the #43 fix did not
        // reach; the other two are in OutboundGuard and ProcessInboundWebhook.
        $thread->user_id            = $conversation->user_id;
        $thread->type               = Thread::TYPE_MESSAGE;
        $thread->status             = $conversation->status;
        $thread->state              = Thread::STATE_PUBLISHED;
        $thread->body               = '[WhatsApp template] ' . $bodyText;
        $thread->source_via         = Thread::PERSON_USER;
        $thread->source_type        = Thread::SOURCE_TYPE_WEB;
        $thread->customer_id        = $conversation->customer_id;
        $thread->created_by_user_id = auth()->id();
        $thread->save();

        return $thread;
    }

    /**
     * Queues the template job for an audit thread claimTemplateSend() has
     * just committed. The job is queued before the thread is announced, so
     * open pages are never told about a template that is not going out.
     *
     * The queue can fail after the commit (the database queue's insert, a
     * Redis that is down). The thread would then stay without a job, and
     * PendingTemplate counts a thread without its outbound row as pending
     * for up to ten minutes: templates blocked for a send that was never
     * going to happen, and then called unconfirmed. So the thread goes: no
     * customer has seen it and nothing will send it. The rule is that a
     * failed dispatch leaves neither a thread nor a job.
     *
     * Nothing logged carries what failed to queue: the job's payload holds
     * the customer's number, and a database queue's exception spells it out.
     *
     * One case this does not close: a push the queue stored but reported as
     * failed (the connection dropped after the insert committed). A worker
     * that runs that job after the thread is deleted sends nothing
     * (SendWhatsAppTemplate returns when its thread is gone). A worker that
     * reserves it in the moment before the delete commits sends the
     * template, while the agent is told to try again and the retry is not
     * refused as pending: the customer can get it twice. It needs an
     * ambiguous push and a worker inside that window, and has no cheap fix.
     *
     * @param array|null $before what claimTemplateSend() read under its lock
     * @return bool false when the job could not be queued (the caller refuses)
     */
    private function queueTemplate(Conversation $conversation, Thread $thread, ?array $before, callable $dispatch): bool
    {
        try {
            // dispatch() queues when its PendingDispatch is destroyed, at the
            // end of the statement inside the closure, so a failure is
            // thrown here.
            $dispatch();

            return true;
        } catch (\Throwable $e) {
            \Log::error('[MetaWhatsApp] A template could not be queued: its audit thread is removed and the agent is asked to try again', [
                'conversation_id' => $conversation->id,
                'thread_id'       => $thread->id,
                'error'           => \Modules\MetaWhatsApp\Support\Logger::describe($e),
            ]);
        }

        try {
            $this->removeTemplateAuditThread($thread, $before);
        } catch (\Throwable $e) {
            \Log::error('[MetaWhatsApp] The audit thread of a template that could not be queued could not be removed: templates stay blocked until it ages out', [
                'conversation_id' => $conversation->id,
                'thread_id'       => $thread->id,
                'error'           => \Modules\MetaWhatsApp\Support\Logger::describe($e),
            ]);
        }

        return false;
    }

    /**
     * Removes an audit thread the way the core removes a thread
     * (Thread::deleteThread(): its attachments, then the row, with the
     * thread.deleting action), and undoes what ThreadObserver::created()
     * wrote on the conversation row for it. The core's deleteThread() only
     * refreshes the preview for a note, and nothing in the core undoes the
     * rest on delete.
     *
     * The conversation lock is the first statement, as in
     * claimTemplateSend(): under REPEATABLE READ a plain read first (the
     * attachments deleteThread() looks up) would fix the snapshot, and what
     * follows would not see a customer message committed while we waited.
     *
     * Undone, not recomputed. If no thread came after the template, the
     * columns read before the insert are written back exactly: a recompute
     * moves "waiting since" under the core's
     * waiting_since_as_first_unanswered_customer_message setting, and would
     * leave user_updated_at and read_by_user as the template left them.
     * If a thread came after it, that thread's observer has already written
     * those columns, and only the count the template added is taken back,
     * plus the preview if it still shows the template.
     */
    private function removeTemplateAuditThread(Thread $thread, ?array $before): void
    {
        \DB::transaction(function () use ($thread, $before) {
            $conversationId = $thread->conversation_id;
            $conversation   = Conversation::whereKey($conversationId)->lockForUpdate()->first();

            $thread->deleteThread();

            if (!$conversation) {
                return;
            }

            $later = Thread::where('conversation_id', $conversationId)->where('id', '>', $thread->id)->exists();
            if (!$later && $before !== null) {
                // Raw, as read: no mutator, and updated_at as it was.
                $conversation->setRawAttributes(array_merge($conversation->getAttributes(), $before));
                $conversation->timestamps = false;
                $conversation->save();

                return;
            }

            // The observer counted it (a published message): uncount it.
            if ($conversation->threads_count > 0) {
                $conversation->threads_count--;
                $conversation->save();
            }

            $shown = new Conversation();
            $shown->setPreview($thread->body);
            if ($conversation->preview === $shown->preview) {
                Conversation::updatePreview($conversationId);
            }
        });
    }

    /**
     * Pushes the audit thread to the pages other agents have open (#86), the
     * way AgentNotifications does for the module's notes. The core only does
     * this by itself for customer threads and drafts, so without it another
     * agent saw no template and active buttons, and window-state.js, which
     * refreshes the banner on RealtimeConvNewThread, was never asked to.
     *
     * The template is already written and its job queued: a broadcast that
     * fails must not turn that into an error page, and the server guard
     * still refuses a second template whatever the other page shows.
     */
    private function announceTemplateThread(Conversation $conversation, Thread $thread): void
    {
        try {
            Conversation::refreshConversations($conversation, $thread);
        } catch (\Throwable $e) {
            \Log::warning('[MetaWhatsApp] Could not push the template audit thread to open pages', [
                'conversation_id' => $conversation->id,
                'thread_id'       => $thread->id,
                'error'           => \Modules\MetaWhatsApp\Support\Logger::describe($e),
            ]);
        }
    }

    /**
     * Neteja les fins a 5 files del formulari de plantilles (issue #2, punts
     * 2-4): descarta files sense id o sense language (les considera buides)
     * i talla display_name/recovery_text al camp corresponent.
     */
    private function cleanTemplates(\Illuminate\Http\Request $request): array
    {
        $rows = $request->input('templates', []);
        if (!is_array($rows)) {
            return [];
        }

        $clean = [];
        foreach ($rows as $row) {
            $id       = trim($row['id'] ?? '');
            $language = trim($row['language'] ?? '');
            if ($id === '' || $language === '') {
                continue;
            }
            $clean[] = [
                'id'            => $id,
                'language'      => $language,
                'display_name'  => trim($row['display_name'] ?? '') ?: $id,
                'recovery_text' => trim($row['recovery_text'] ?? '') ?: null,
            ];
        }

        return $clean;
    }

    /**
     * Bústies associables: sense servidor d'entrada ni de sortida configurat
     * (els defaults de columna són in_protocol=1 i out_method=1, per això el
     * criteri és in_server/out_server buits) i no vinculades ja a un altre compte.
     */
    private function availableMailboxes()
    {
        $linked = WhatsAppAccount::pluck('mailbox_id');

        return Mailbox::where(function ($q) {
                $q->whereNull('in_server')->orWhere('in_server', '');
            })
            ->where(function ($q) {
                $q->whereNull('out_server')->orWhere('out_server', '');
            })
            ->whereNotIn('id', $linked)
            ->orderBy('name')
            ->get();
    }

    private function webhookUrl(): string
    {
        return rtrim(config('app.url'), '/') . '/meta-whatsapp/webhook';
    }

    private function requireAdmin(): void
    {
        if (!auth()->user() || !auth()->user()->isAdmin()) {
            abort(403);
        }
    }
}
