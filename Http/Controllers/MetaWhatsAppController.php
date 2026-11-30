<?php

namespace Modules\MetaWhatsApp\Http\Controllers;

use App\Conversation;
use App\Mailbox;
use App\Thread;
use Illuminate\Routing\Controller;
use Modules\MetaWhatsApp\Http\Requests\WhatsAppAccountRequest;
use Modules\MetaWhatsApp\Jobs\SendWhatsAppTemplate;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Support\ErrorRecord;
use Modules\MetaWhatsApp\Support\ServiceUsage;
use Modules\MetaWhatsApp\Services\WhatsAppApiClient;
use Modules\MetaWhatsApp\Support\AccountEventLog;
use Modules\MetaWhatsApp\Support\CoreCompat;
use Modules\MetaWhatsApp\Support\DebugLog;
use Modules\MetaWhatsApp\Support\IdentityChangeAudit;
use Modules\MetaWhatsApp\Support\NoteAuthor;

class MetaWhatsAppController extends Controller
{
    /**
     * Permisos que el mòdul necessita per funcionar. Si en falta algun, els
     * enviaments fallen d'una manera difícil de diagnosticar des de fora, i
     * per això val la pena dir-ho en desar i no esperar al primer missatge.
     */
    const REQUIRED_SCOPES = ['whatsapp_business_messaging', 'whatsapp_business_management'];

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
        $subscribeResult = app(WhatsAppApiClient::class, ['account' => $account])->subscribeWebhook();
        if ($subscribeResult['ok']) {
            \Session::flash('flash_success_floating', __('metawhatsapp::metawhatsapp.account_created'));
        } else {
            \Session::flash('flash_success_floating', __('metawhatsapp::metawhatsapp.account_created'));
            \Session::flash('flash_warning_floating', __('metawhatsapp::metawhatsapp.webhook_subscribe_failed', [
                'error' => $subscribeResult['error_message'] ?: __('metawhatsapp::metawhatsapp.test_connection_unknown_error'),
            ]));
        }

        $this->refreshTokenHealth($account);

        return redirect()->route('metawhatsapp.settings');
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

        $result = app(WhatsAppApiClient::class, ['account' => $account])->checkToken();

        if (!$result['checked'] || !$result['ok']) {
            return;
        }

        $account->token_expires_at = $result['expires_at'] ? \Carbon\Carbon::createFromTimestamp($result['expires_at']) : null;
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
     * One flash for both exits of destroy().
     *
     * When Meta refused the unsubscribe the channel is still gone, so this
     * is not an error, but the administrator is left with something to do
     * and nobody else will tell them: the subscription has to be removed
     * by hand, or Meta keeps delivering events that this installation now
     * refuses and retries each one for up to seven days, to every app
     * subscribed to that account (`webhooks_overview`, corpus of
     * 2026-11-22). Meta's own reason is appended untranslated, because it
     * is Meta's sentence and not ours.
     */
    protected function flashTeardown(array $teardown, string $done)
    {
        if ($teardown['unsubscribed'] === false) {
            $message = $done . ' ' . __('metawhatsapp::metawhatsapp.account_deleted_unsubscribe_failed');
            if (!empty($teardown['error'])) {
                $message .= ' (' . $teardown['error'] . ')';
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

        $client = app(WhatsAppApiClient::class, ['account' => $account]);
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
                    'name' => $result['verified_name'] ?: $account->phone_number,
                ]));
            } else {
                \Session::flash('flash_success_floating', __('metawhatsapp::metawhatsapp.test_connection_success', [
                    'name' => $result['verified_name'] ?: $account->phone_number,
                ]));
            }
        } else {
            \Session::flash('flash_error_floating', __('metawhatsapp::metawhatsapp.test_connection_failed', [
                'error' => $result['error_message'] ?: __('metawhatsapp::metawhatsapp.test_connection_unknown_error'),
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

        $result = app(WhatsAppApiClient::class, ['account' => $account])->subscribeWebhook();

        if ($result['ok']) {
            \Session::flash('flash_success_floating', __('metawhatsapp::metawhatsapp.webhook_subscribed_success'));
        } else {
            \Session::flash('flash_error_floating', __('metawhatsapp::metawhatsapp.webhook_subscribe_failed', [
                'error' => $result['error_message'] ?: __('metawhatsapp::metawhatsapp.test_connection_unknown_error'),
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
        [$conversation, $account, $phone] = $this->resolveModuleConversation($id);
        if (!$phone) {
            return redirect()->back()
                ->withErrors(['send_template' => __('metawhatsapp::metawhatsapp.template_no_phone')]);
        }

        $templates = $account->getTemplateList();
        if (empty($templates)) {
            return redirect()->back()
                ->withErrors(['send_template' => __('metawhatsapp::metawhatsapp.template_not_configured')]);
        }

        // Amb una sola plantilla configurada el banner no envia template_id
        // (compatibilitat amb el formulari d'una sola plantilla); amb
        // diverses, cal que el botó premut identifiqui quina.
        if ($request->filled('template_id') && $request->filled('template_language')) {
            $template = $account->findTemplate($request->input('template_id'), $request->input('template_language'));
        } else {
            $template = count($templates) === 1 ? $templates[0] : null;
        }
        if (!$template) {
            return redirect()->back()
                ->withErrors(['send_template' => __('metawhatsapp::metawhatsapp.template_not_configured')]);
        }

        if ($guard = $this->guardTemplateWindowAndIdempotency($conversation, $account)) {
            return $guard;
        }

        // Text de l'auditoria (issue #2, punt 3): el recovery_text llegible
        // configurat per l'admin, si n'hi ha; si no, el nom de la plantilla.
        $thread = $this->createTemplateAuditThread($conversation, $template['recovery_text'] ?: $template['id']);

        SendWhatsAppTemplate::dispatch($account->id, $thread->id, $phone, $template['id'], $template['language']);

        \Session::flash('flash_success_floating', __('metawhatsapp::metawhatsapp.template_sent'));
        return redirect()->back();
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

        $result = app(WhatsAppApiClient::class, ['account' => $account])->listTemplates();

        return view('metawhatsapp::templates_picker', compact('conversation', 'account', 'phone', 'result'));
    }

    /**
     * Enviament amb variables des del picker dinàmic. Mateixos guards de
     * finestra/idempotència que sendTemplate(); a diferència d'aquell, el
     * nom/idioma venen del request (qualsevol plantilla APPROVED del WABA,
     * no només les configurades estàticament al compte).
     */
    public function sendDynamicTemplate($id, \Illuminate\Http\Request $request)
    {
        [$conversation, $account, $phone] = $this->resolveModuleConversation($id);
        if (!$phone) {
            return redirect()->back()
                ->withErrors(['send_template' => __('metawhatsapp::metawhatsapp.template_no_phone')]);
        }

        $name     = trim((string) $request->input('template_name'));
        $language = trim((string) $request->input('template_language'));
        if ($name === '' || $language === '') {
            return redirect()->back()
                ->withErrors(['send_template' => __('metawhatsapp::metawhatsapp.template_not_configured')]);
        }

        if ($guard = $this->guardTemplateWindowAndIdempotency($conversation, $account)) {
            return $guard;
        }

        $variables = array_values(array_map('strval', (array) $request->input('variables', [])));
        $label     = $name . (empty($variables) ? '' : ' (' . implode(', ', $variables) . ')');
        $thread    = $this->createTemplateAuditThread($conversation, $label);

        SendWhatsAppTemplate::dispatch($account->id, $thread->id, $phone, $name, $language, $variables);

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
     * Resol la conversa "del mòdul" (té almenys una fila
     * meta_whatsapp_messages) i el seu compte, amb el mateix guard
     * d'autorització que ConversationsController::view() del core
     * (policy viewCached). Retorna [conversation, account, phone|null] —
     * $phone pot ser null (contacte BSUID-only), cal comprovar-ho al crider.
     */
    private function resolveModuleConversation($id): array
    {
        $conversation = Conversation::find($id);
        if (!$conversation) {
            abort(404);
        }

        if (!auth()->user() || !auth()->user()->can('viewCached', $conversation)) {
            abort(403);
        }

        $accountId = WhatsAppMessage::where('conversation_id', $conversation->id)->value('account_id');
        $account   = $accountId ? WhatsAppAccount::find($accountId) : null;
        if (!$account) {
            abort(404);
        }

        $phone = WhatsAppMessage::where('conversation_id', $conversation->id)
            ->whereNotNull('contact_phone')
            ->orderByDesc('id')
            ->value('contact_phone');

        return [$conversation, $account, $phone];
    }

    /**
     * Re-check de finestra al servidor (el banner/picker es pot haver
     * renderitzat fa temps) + idempotència de 60s contra doble enviament.
     * Retorna una RedirectResponse d'error, o null si tot està bé.
     */
    private function guardTemplateWindowAndIdempotency(Conversation $conversation, WhatsAppAccount $account)
    {
        if (!WhatsAppMessage::windowExpired($conversation->id, $account)) {
            return redirect()->back()
                ->withErrors(['send_template' => __('metawhatsapp::metawhatsapp.template_window_open')]);
        }

        $recentTemplateSent = Thread::where('conversation_id', $conversation->id)
            ->where('body', 'like', '[WhatsApp template]%')
            ->where('created_at', '>=', now()->subSeconds(60))
            ->exists();
        if ($recentTemplateSent) {
            return redirect()->back()
                ->withErrors(['send_template' => __('metawhatsapp::metawhatsapp.template_already_sent')]);
        }

        return null;
    }

    /**
     * Thread d'auditoria: deixa constància visible a la conversa de qui i
     * quan s'ha disparat l'enviament d'una plantilla (estàtica o dinàmica).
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
