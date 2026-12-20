<?php

namespace Modules\MetaWhatsApp\Jobs;

use App\Thread;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Services\WhatsAppApiClient;
use Modules\MetaWhatsApp\Support\AgentNotifications;
use Modules\MetaWhatsApp\Support\CredentialsUnreadable;
use Modules\MetaWhatsApp\Support\DatabaseErrors;
use Modules\MetaWhatsApp\Support\DeliveryFailure;
use Modules\MetaWhatsApp\Support\OutboundFailure;
use Modules\MetaWhatsApp\Support\OutboundGuard;
use Modules\MetaWhatsApp\Support\OutboundRecord;
use Modules\MetaWhatsApp\Support\PendingTemplate;

/**
 * Mirall de SendWhatsAppMessage per al mecanisme de recuperació: envia una
 * plantilla pre-aprovada quan la finestra de servei de 24 h ha expirat.
 * Diferències respecte al job de text pla: (a) llegeix les plantilles
 * configurades del compte i avorta si no n'hi ha cap; (b) crida sendTemplate()
 * en lloc de sendText() — per tant no hi ha branch 131047 (fora de
 * finestra), ja que la plantilla és precisament el mecanisme legal per
 * a aquest cas.
 */
class SendWhatsAppTemplate implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    // El backoff entre reintents el gestiona el worker (Laravel 5.5).
    public $tries = 3;

    /** @var int */
    protected $accountId;

    /** @var int */
    protected $threadId;

    /** @var string */
    protected $toPhone;

    /** @var string|null */
    protected $templateId;

    /** @var string|null */
    protected $templateLanguage;

    /** @var array|null */
    protected $variables;

    /**
     * Key inside $variables under which the controller's send payload
     * travels (see the constructor docblock).
     */
    const SEND_KEY = '__metawhatsapp_send_v1';

    /**
     * $templateId/$templateLanguage identifiquen quina plantilla cal enviar.
     * Si es deixen null, s'agafa la primera plantilla configurada
     * del compte (comptes d'una sola plantilla, compatibilitat amb crides
     * existents).
     *
     * $variables distingeix el picker dinàmic (issue #2, punt 2 complet) de
     * les plantilles estàtiques del compte: null (per defecte) = plantilla
     * estàtica, es valida $templateId/$templateLanguage contra
     * $account->findTemplate() abans d'enviar (defensa en profunditat).
     * Array (fins i tot buit) = plantilla dinàmica del catàleg APPROVED en
     * viu de Meta: NO es valida contra la llista estàtica, i els valors
     * s'envien com a paràmetres {{1}}, {{2}}... del cos.
     *
     * Atenció: aquest comentari deia que la plantilla dinàmica arriba "ja
     * validada pel controlador". Era fals. sendDynamicTemplate() només
     * comprova que el nom i l'idioma no siguin cadenes buides; no els
     * contrasta amb res. I ha de ser així, perquè el picker existeix
     * precisament per enviar qualsevol plantilla aprovada al WABA, no
     * només les cinc configurades. La confiança recau en qui té accés a
     * la conversa, no en una validació que no existeix.
     *
     * 3.4.0: $variables stays for the labels and for jobs queued before
     * 3.4.0. $send is what the picker built:
     * ['name' => string, 'language' => string, 'components' => array]. When it
     * is not null the constructor forces $templateId and $templateLanguage to
     * null and stores [self::SEND_KEY => $send] as $variables, whatever the
     * other arguments were, and run() sends exactly that name, language and
     * components. A 3.3.1 worker reading such a job sees `$this->variables !==
     * null`, takes its dynamic branch, gets an empty name
     * (`$templateName = $this->templateId;`), reaches
     * `if (empty($templateName) || empty($templateLang))`, writes the
     * template-not-configured failure and sends nothing (checked against
     * commit 0451cac, the published v3.3.1). A payload of the wrong shape is
     * treated the same way here, with no fallback.
     *
     * There is deliberately NO new property (2026-12-02). A 3.3.1 worker
     * unserializing a job with a property its class does not declare triggers
     * PHP 8.2's "Creation of dynamic property" deprecation; FreeScout runs
     * with error_reporting(-1), so the deprecation becomes an ErrorException
     * in the queue's unserialize, the job fails three times and the agent is
     * told nothing. A declared property is serialized even when null, so
     * every job would have been hit. A guard test lists the declared
     * properties for that reason.
     */
    public function __construct(int $accountId, int $threadId, string $toPhone, ?string $templateId = null, ?string $templateLanguage = null, ?array $variables = null, ?array $send = null)
    {
        $this->accountId        = $accountId;
        $this->threadId         = $threadId;
        $this->toPhone          = $toPhone;
        $this->templateId       = $templateId;
        $this->templateLanguage = $templateLanguage;
        $this->variables        = $variables;
        if ($send !== null) {
            $this->templateId       = null;
            $this->templateLanguage = null;
            $this->variables        = [self::SEND_KEY => $send];
        }
    }

    /**
     * Issue #64. The whole job runs inside AgentNotifications::around(),
     * which flushes the subscription buffer once the run is over so that a
     * note this job writes actually reaches the agents subscribed to notes.
     *
     * Around the job and not on the last line of run(): the body returns
     * early on several paths that have just written a note, and failed()
     * writes one too. What exactly is flushed, what is put back when the run
     * throws, and why that is not a finally, are all in that class and in
     * one copy, which is the difference between this and #18, #25, #28, #29.
     */
    public function handle()
    {
        // A failed query leaves the job without its values (DatabaseErrors).
        return DatabaseErrors::run(static::class, function () {
            return AgentNotifications::around(
                function () {
                    return $this->run();
                },
                $this->notificationContext()
            );
        });
    }

    /** The job itself. Everything it writes is flushed by handle(). */
    protected function run()
    {
        // First of all, before the channel is even looked at (code review of
        // #77): a reply that already has its row is done, and a run that
        // reaches the inactive-channel branch below with a row still
        // `sending` would settle a send Meta may have delivered as failed,
        // "nothing was sent".
        if (OutboundRecord::textExists($this->threadId)) {
            // See the text job: still `sending` is a send nobody saw finish (#77).
            OutboundRecord::noteIfUnconfirmed($this->threadId);
            return;
        }

        $account = OutboundGuard::accountForSending(
            $this->accountId,
            $this->threadId,
            OutboundGuard::SUBJECT_TEMPLATE
        );
        if (!$account) {
            // An inactive account and an erasure can land in the same
            // window (a synchronous 190 deactivates the account). Without
            // this check, recordFailure() below would write the erased
            // phone straight back into a failed-thread-N row.
            if (OutboundGuard::refuseIfUnreachable($this->accountId, $this->threadId, $this->toPhone)) {
                return;
            }
            // Through the same decision as the reply jobs, where this one
            // is the exception that keeps its row: nothing re-sends a
            // template, so there is no pending reply for a row to block.
            // Asking anyway, rather than writing it straight, is what keeps
            // the rule in one place and the exception visible as a case.
            if (OutboundGuard::refusalLeavesARow($this->accountId, OutboundGuard::SUBJECT_TEMPLATE)) {
                $thread = Thread::find($this->threadId);
                if ($thread) {
                    $this->recordFailure($this->accountId, $thread, 'account_inactive');
                }
            }
            return;
        }

        // A queued or retried job must not resend to someone whose
        // identity was erased while it waited. See
        // OutboundGuard::stillHoldsPhone().
        //
        // Deliberately after the idempotency check: a retry of a message
        // that already went out must stop there, not here, or we would
        // write a "nothing was sent" note about a message the customer
        // actually received.
        if (!OutboundGuard::stillHoldsPhone($this->toPhone)) {
            OutboundGuard::noteRefusal(
                Thread::find($this->threadId),
                'metawhatsapp::metawhatsapp.not_sent_contact_erased'
            );
            return;
        }

        // Guard post-undo (H7/A6): estat SEMPRE fresc de BD, mai del model
        // serialitzat.
        $thread = Thread::find($this->threadId);
        if (!$thread
            || $thread->type != Thread::TYPE_MESSAGE
            || $thread->state != Thread::STATE_PUBLISHED
        ) {
            return;
        }

        // The account of the mailbox the conversation is in now, not the one
        // the job was prepared with (#103): refused with one note when they
        // differ. See OutboundGuard::refuseIfAccountChanged().
        if (OutboundGuard::refuseIfAccountChanged($account, $thread, OutboundGuard::SUBJECT_TEMPLATE, $this->toPhone)) {
            return;
        }

        // #86: after PendingTemplate::CEILING an unanswered template stops
        // blocking another one, so a second agent may already have sent. A
        // queue that was stopped and resumes would then deliver both. A job
        // that waited that long sends nothing and says so; the agent decides
        // whether it is still needed. Before the row and the client, so
        // nothing can reach Meta. Measured on the audit thread, which is
        // written when the agent pressed send: the job carries no timestamp
        // of its own and must not gain a property (see the constructor).
        if ($this->waitedTooLong($thread)) {
            $this->recordFailure($account->id, $thread, OutboundFailure::CODE_WAITED_TOO_LONG);
            return;
        }

        // Diferència (a): sense plantilla identificable no hi ha res legal
        // a enviar fora de la finestra de 24 h.
        $bodyParams = [];
        $components = null;
        if ($this->templateId === null
            && is_array($this->variables)
            && array_key_exists(self::SEND_KEY, $this->variables)
        ) {
            $send = $this->variables[self::SEND_KEY];
            // Built by the controller. Anything of the wrong shape is "not
            // configured" and sends nothing; it never falls back to the old
            // slots, which are empty on purpose for these jobs.
            $valid = is_array($send)
                && isset($send['name'], $send['language'], $send['components'])
                && is_string($send['name']) && $send['name'] !== ''
                && is_string($send['language']) && $send['language'] !== ''
                && is_array($send['components']);
            $templateName = $valid ? $send['name'] : null;
            $templateLang = $valid ? $send['language'] : null;
            $components   = $valid ? $send['components'] : null;
        } elseif ($this->variables !== null) {
            // Dinàmica: nom/idioma ja validats pel controlador contra el
            // catàleg APPROVED en viu de Meta (vegeu docblock constructor).
            $templateName = $this->templateId;
            $templateLang = $this->templateLanguage;
            $bodyParams   = $this->variables;
        } elseif ($this->templateId && $this->templateLanguage) {
            $template = $account->findTemplate($this->templateId, $this->templateLanguage);
            $templateName = $template['id'] ?? null;
            $templateLang = $template['language'] ?? null;
        } else {
            // Sense plantilla identificada: la primera configurada. Abans
            // aquí es llegia el parell template_name/template_lang, que la
            // #2 va plegar dins les ranures i ja no existeix.
            $first        = $account->getTemplateList()[0] ?? null;
            $templateName = $first['id'] ?? null;
            $templateLang = $first['language'] ?? null;
        }

        if (empty($templateName) || empty($templateLang)) {
            Log::error('[MetaWhatsApp] Template not configured for the account', [
                'account_id' => $account->id,
                'thread_id'  => $thread->id,
            ]);
            $this->recordFailure($account->id, $thread, 'template-not-configured');
            return;
        }

        // The row first, then the call (#77), as in the text job.
        // The client before the row, as in the text job.
        // Building the client reads the token, and a token the APP_KEY
        // cannot decrypt (#87) is not something a retry fixes: the job would
        // burn its three attempts and end on the generic retries note. It
        // fails here, at once, before any row is written, with the note
        // that says what to do.
        try {
            $client = $this->makeClient($account);
        } catch (CredentialsUnreadable $e) {
            OutboundFailure::logCredentialsUnreadable($account->id, $thread->id);
            $this->recordFailure($account->id, $thread, OutboundFailure::CODE_CREDENTIALS_UNREADABLE);
            return;
        }
        $row    = OutboundRecord::begin($account->id, $thread, $this->toPhone, WhatsAppMessage::CATEGORY_TEMPLATE);
        // Another run of this reply holds its row and sends it (#98).
        if (!$row) {
            return;
        }
        // Anything that throws between the row and Meta's answer: the row
        // stays `sending`, and the worker's retry comes within seconds, well
        // inside the window in which noteIfUnconfirmed() stays silent, so the
        // reply would be lost with nobody told (whole-release review of
        // 3.3.0). Whether the request left cannot be known here, so it is the
        // unconfirmed case: not sent again, and the agent is told.
        try {
            $result = $client->sendTemplate(
                $this->toPhone,
                $templateName,
                $templateLang,
                $bodyParams,
                $row->wamid,
                $components
            );
        } catch (\Throwable $e) {
            OutboundRecord::unconfirmed($row, $thread, get_class($e));
            return;
        }

        if ($result['ok']) {
            // Meta accepted it, so nothing may send it again. A throw here
            // leaves the row `sending`; see OutboundRecord::notRecorded()
            // for why the job is released past the in-flight window instead
            // of thrown on (#77).
            try {
                OutboundRecord::sent($row, $result['wamid']);
            } catch (\Throwable $e) {
                OutboundRecord::notRecorded($row, $e);
                OutboundRecord::putBack($this);
                return;
            }
            return;
        }

        if (!empty($result['ambiguous'])) {
            OutboundRecord::unconfirmed($row, $thread, (string) $result['error_message']);
            return;
        }

        if ($result['transient']) {
            OutboundRecord::abandon($row);
            throw new \RuntimeException(
                '[MetaWhatsApp] Transient error sending template to Meta: ' . $result['error_message']
            );
        }

        // Semantic errors: retrying does not change the outcome. Shares the
        // handler with the other outbound jobs and the webhook (issue #25),
        // so the three cannot drift apart again.
        DeliveryFailure::record(
            $account,
            DeliveryFailure::SOURCE_SYNC,
            DeliveryFailure::SUBJECT_TEMPLATE,
            $result['error_code'],
            $result['error_message'],
            ['thread_id' => $thread->id],
            null,
            $result['error_title'] ?? null
        );

        if (DeliveryFailure::isInvalidToken($result['error_code'])) {
            $account->is_active = false;
            $account->save();
            Log::error('[MetaWhatsApp] Access token rejected by Meta (190): account deactivated', [
                'account_id' => $account->id,
            ]);
        }

        $this->recordFailure($account->id, $thread, (string) $result['error_code'], ['title' => $result['error_title'] ?? null, 'details' => $result['error_details'] ?? null]);
    }

    /**
     * Seam d'instanciació: permet substituir el transport HTTP a tests
     * (bind al contenidor) sense tocar la resta de la lògica del job.
     */
    protected function makeClient(WhatsAppAccount $account): WhatsAppApiClient
    {
        return app(WhatsAppApiClient::class, ['account' => $account]);
    }

    /**
     * True when the agent pressed send more than PendingTemplate::JOB_DEADLINE
     * seconds ago: a minute before PendingTemplate::CEILING, the point at
     * which the banner and the picker let another template through, so a send
     * that starts in time is over before that point.
     */
    protected function waitedTooLong(Thread $thread): bool
    {
        return $thread->created_at !== null
            && $thread->created_at->lt(now()->subSeconds(PendingTemplate::JOB_DEADLINE));
    }

    /** See the same method in the text job: the shared part is OutboundFailure (T04). */
    protected function recordFailure(int $accountId, Thread $thread, string $errorCode, array $meta = [])
    {
        OutboundFailure::record($accountId, $thread, $errorCode, $this->toPhone, null, false, $meta);
    }

    /**
     * The retries are over, and this writes a note too (#64), through
     * OutboundFailure, so it needs the same flush as handle().
     */
    public function failed(\Throwable $e)
    {
        // A door of its own: the worker calls it once the retries are over.
        DatabaseErrors::run(static::class . '::failed()', function () use ($e) {
            AgentNotifications::around(
                function () use ($e) {
                    $this->runFailed($e);
                },
                $this->notificationContext()
            );
        });
    }

    protected function runFailed(\Throwable $e)
    {
        Log::error('[MetaWhatsApp] SendWhatsAppTemplate failed permanently', [
            'account_id' => $this->accountId,
            'thread_id'  => $this->threadId,
            'error'      => \Modules\MetaWhatsApp\Support\Logger::describe($e),
        ]);

        $exists = OutboundRecord::textExists($this->threadId);
        if ($exists) {
            OutboundRecord::noteIfUnconfirmed($this->threadId);
        } else {
            // Same reason as the !$account branch above: a job that
            // exhausted its retries can still land here after an erasure,
            // and recordFailure() would write the phone straight back.
            if (OutboundGuard::refuseIfUnreachable($this->accountId, $this->threadId, $this->toPhone)) {
                return;
            }
            $thread = Thread::find($this->threadId);
            if ($thread) {
                $this->recordFailure($this->accountId, $thread, 'transient');
            }
        }
    }

    /** What the discarded-notifications log line carries for this job. */
    protected function notificationContext(): array
    {
        return [
            'job'        => static::class,
            'account_id' => $this->accountId,
            'thread_id'  => $this->threadId,
        ];
    }
}
