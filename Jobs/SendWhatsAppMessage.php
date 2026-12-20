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
use Modules\MetaWhatsApp\Support\ReadReceipt;

class SendWhatsAppMessage implements ShouldQueue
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

    public function __construct(int $accountId, int $threadId, string $toPhone)
    {
        $this->accountId = $accountId;
        $this->threadId  = $threadId;
        $this->toPhone   = $toPhone;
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
        // A reply sends one text message (media sends one per file), so only
        // rows without an attachment count here.
        if (OutboundRecord::textExists($this->threadId)) {
            // Still `sending` means an earlier run never saw the answer: it
            // must not send again, and the agent hears about it once (#77).
            OutboundRecord::noteIfUnconfirmed($this->threadId);
            return;
        }

        $account = OutboundGuard::accountForSending(
            $this->accountId,
            $this->threadId,
            OutboundGuard::SUBJECT_MESSAGE
        );
        if (!$account) {
            // An inactive account and an erasure can land in the same
            // window (a synchronous 190 deactivates the account). Without
            // this check, recordFailure() below would write the erased
            // phone straight back into a failed-thread-N row.
            if (OutboundGuard::refuseIfUnreachable($this->accountId, $this->threadId, $this->toPhone)) {
                return;
            }
            // And no row when the channel is only switched off, which is
            // OutboundGuard::refusalLeavesARow(): since #89 nothing re-sends
            // the reply, so a row would stop nothing, and the note asks the
            // agent to send it again (decision 6 of the 3.5.0 spec).
            if (OutboundGuard::refusalLeavesARow($this->accountId, OutboundGuard::SUBJECT_MESSAGE)) {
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
        // serialitzat. L'undo converteix el thread en draft i no cancel·la
        // el TriggerAction que ens ha portat fins aquí.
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
        if (OutboundGuard::refuseIfAccountChanged($account, $thread, OutboundGuard::SUBJECT_MESSAGE, $this->toPhone)) {
            return;
        }

        $text = trim(\Helper::htmlToText($thread->body));
        if ($text === '') {
            return;
        }

        // The row first, then the call (#77): whatever happens after the call,
        // a retry finds the row and does not send again.
        // The client before the row: building it can throw (credentials the
        // APP_KEY cannot read), and nothing has been attempted yet then.
        // Building the client reads the token, and a token the APP_KEY
        // cannot decrypt (#87) is not something a retry fixes: the job would
        // burn its three attempts and end on the generic retries note. It
        // fails here, at once, before any row is written, with the note
        // that says what to do.
        try {
            $client = $this->apiClient($account);
        } catch (CredentialsUnreadable $e) {
            OutboundFailure::logCredentialsUnreadable($account->id, $thread->id);
            $this->recordFailure($account->id, $thread, OutboundFailure::CODE_CREDENTIALS_UNREADABLE);
            return;
        }
        $row    = OutboundRecord::begin($account->id, $thread, $this->toPhone, WhatsAppMessage::CATEGORY_SERVICE);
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
            $result = $client->sendText($this->toPhone, $text, $row->wamid);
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
            ReadReceipt::markLastInbound(function (WhatsAppAccount $receiving) {
                return $this->apiClient($receiving);
            }, $thread->conversation_id);
            return;
        }

        // It left and no clear answer came back: not sent again on its own.
        if (!empty($result['ambiguous'])) {
            OutboundRecord::unconfirmed($row, $thread, (string) $result['error_message']);
            return;
        }

        // Nothing reached Meta: the row goes and the worker retries.
        if ($result['transient']) {
            OutboundRecord::abandon($row);
            throw new \RuntimeException(
                '[MetaWhatsApp] Transient error sending message to Meta: ' . $result['error_message']
            );
        }

        // Semantic errors: retrying does not change the outcome. Logging
        // and error-code semantics live in DeliveryFailure so this path
        // cannot drift from the asynchronous one (issue #25).
        DeliveryFailure::record(
            $account,
            DeliveryFailure::SOURCE_SYNC,
            DeliveryFailure::SUBJECT_MESSAGE,
            $result['error_code'],
            $result['error_message'],
            ['thread_id' => $thread->id],
            null,
            $result['error_title'] ?? null
        );

        // Only a synchronous 190 deactivates: the call itself was rejected,
        // which is unambiguous. The asynchronous one is left alone.
        if (DeliveryFailure::isInvalidToken($result['error_code'])) {
            $account->is_active = false;
            $account->save();
            Log::error('[MetaWhatsApp] Access token rejected by Meta (190): account deactivated', [
                'account_id' => $account->id,
            ]);
        }

        $this->recordFailure($account->id, $thread, (string) $result['error_code'], ['title' => $result['error_title'] ?? null, 'details' => $result['error_details'] ?? null]);
    }

    protected function apiClient(WhatsAppAccount $account): WhatsAppApiClient
    {
        return new WhatsAppApiClient($account);
    }

    /**
     * The row, the note and the reopening all live in OutboundFailure, which
     * is shared with the other two outbound jobs (T04). This method stays as
     * the seam each job needs, because what identifies a failed send differs:
     * the media job fails per attachment.
     */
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
        Log::error('[MetaWhatsApp] SendWhatsAppMessage failed permanently', [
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
