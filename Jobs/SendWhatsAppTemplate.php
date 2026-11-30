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
use Modules\MetaWhatsApp\Support\DeliveryFailure;
use Modules\MetaWhatsApp\Support\OutboundFailure;
use Modules\MetaWhatsApp\Support\OutboundGuard;
use Modules\MetaWhatsApp\Support\OutboundRecord;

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
     */
    public function __construct(int $accountId, int $threadId, string $toPhone, ?string $templateId = null, ?string $templateLanguage = null, ?array $variables = null)
    {
        $this->accountId        = $accountId;
        $this->threadId         = $threadId;
        $this->toPhone          = $toPhone;
        $this->templateId       = $templateId;
        $this->templateLanguage = $templateLanguage;
        $this->variables        = $variables;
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
        return AgentNotifications::around(
            function () {
                return $this->run();
            },
            $this->notificationContext()
        );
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

        // Diferència (a): sense plantilla identificable no hi ha res legal
        // a enviar fora de la finestra de 24 h.
        $bodyParams = [];
        if ($this->variables !== null) {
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
        $client = $this->makeClient($account);
        $row    = OutboundRecord::begin($account->id, $thread, $this->toPhone, WhatsAppMessage::CATEGORY_TEMPLATE);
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
                $row->wamid
            );
        } catch (\Throwable $e) {
            OutboundRecord::unconfirmed($row, $thread, get_class($e));
            return;
        }

        if ($result['ok']) {
            OutboundRecord::sent($row, $result['wamid']);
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
        AgentNotifications::around(
            function () use ($e) {
                $this->runFailed($e);
            },
            $this->notificationContext()
        );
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
