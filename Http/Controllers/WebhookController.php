<?php

namespace Modules\MetaWhatsApp\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Support\CredentialsUnreadable;
use Modules\MetaWhatsApp\Support\DebugLog;
use Modules\MetaWhatsApp\Support\Logger as MetaWhatsAppLogger;

class WebhookController extends Controller
{
    /**
     * El que veu una persona que obre aquest URL al navegador.
     *
     * Meta mai arriba aquí sense paràmetres, així que aquesta branca és
     * sempre algú que segueix la guia d'instal·lació. Fins ara li responíem
     * "Forbidden", que és una manera ben estranya de dir que tot va bé.
     */
    const REACHABLE_MESSAGE = "MetaWhatsApp is installed and this endpoint is reachable.\n\n"
        . "This is the webhook URL you paste into Meta. It only answers Meta's verification\n"
        . "handshake, so there is nothing else to see here.\n\n"
        . "If the installation guide sent you here: this is what success looks like.\n";

    /**
     * GET: handshake de subscripció de Meta.
     * Fail-closed: només respon el challenge si el verify_token pertany a un compte actiu.
     */
    public function verify(Request $request)
    {
        $mode      = $request->query('hub_mode');
        $token     = $request->query('hub_verify_token');
        $challenge = $request->query('hub_challenge');

        // Cap dels tres paràmetres: no és Meta, és una persona comprovant que
        // el mòdul respon. Es contesta amb 200 i no amb 403 a posta: molts
        // allotjaments compartits substitueixen les pàgines d'error per la
        // seva pròpia, i llavors la comprovació fallaria justament al tipus
        // d'allotjament on més falta fa.
        if (!$mode && !$token && !$challenge) {
            return response(self::REACHABLE_MESSAGE, 200)->header('Content-Type', 'text/plain');
        }

        // Amb algun paràmetre però no tots, o amb un mode que no toca, sí que
        // és una crida mal formada i es rebutja sense donar cap detall.
        if ($mode !== 'subscribe' || !$token || !$challenge) {
            return response('Forbidden', 403);
        }

        $exists = WhatsAppAccount::where('verify_token', $token)
            ->where('is_active', true)
            ->exists();

        if (!$exists) {
            return response('Forbidden', 403);
        }

        return response($challenge, 200)->header('Content-Type', 'text/plain');
    }

    /**
     * POST: esdeveniments de Meta. Fail-closed: resolució del compte per
     * phone_number_id del payload + verificació HMAC obligatòria abans
     * de despatxar res a la cua.
     */
    public function receive(Request $request)
    {
        // Raw body abans de cap parsing: l'stream només es pot llegir un cop
        // i la signatura es calcula sobre els bytes exactes.
        $rawBody = $request->getContent();

        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            \Log::warning('[MetaWhatsApp] Webhook rejected: invalid JSON', ['ip' => $request->ip()]);
            return response('Forbidden', 403);
        }

        // Tots els esdeveniments d'un POST pertanyen a la mateixa App (doc. Meta).
        // Els de missatges i estats identifiquen el compte pel phone_number_id.
        // Els de nivell WABA (estat i categoria de plantilles, qualitat del
        // número, avisos i restriccions del compte) no porten `metadata` en
        // absolut, i fins ara es rebutjaven aquí amb un 403: la conseqüència
        // era que res del que no fos un missatge arribava mai al mòdul.
        $phoneNumberId = $payload['entry'][0]['changes'][0]['value']['metadata']['phone_number_id'] ?? null;
        $wabaId        = $payload['entry'][0]['id'] ?? null;

        if ((!is_string($phoneNumberId) || $phoneNumberId === '') && (!is_string($wabaId) || $wabaId === '')) {
            \Log::warning('[MetaWhatsApp] Webhook rejected: no phone_number_id and no WABA id', ['ip' => $request->ip()]);

            return response('Forbidden', 403);
        }

        $account = $this->findAccount($phoneNumberId, $wabaId, true);

        if (!$account) {
            $this->logInactiveChannelPayload($phoneNumberId, $wabaId, $rawBody, (string) $request->header('X-Hub-Signature-256', ''), $payload);

            \Log::warning('[MetaWhatsApp] Webhook rejected: unknown or inactive account', [
                'phone_number_id' => $phoneNumberId,
                'waba_id'         => $wabaId,
                'ip'              => $request->ip(),
            ]);

            return response('Forbidden', 403);
        }

        $signature = (string) $request->header('X-Hub-Signature-256', '');

        // The channels this delivery may be for. A message or a status names
        // its number, which is unique, so one. An account level event names
        // only the WABA, and every active channel sharing it is a candidate:
        // under Meta's account model a WABA can be shared with more than one
        // app, each with its own secret, and Meta signs each delivery with the
        // secret of the app it delivers to (#58). The first channel whose
        // secret verifies is the one the event is filed on; the router fans
        // it out to the rest of the WABA from there.
        $candidates = is_string($phoneNumberId) && $phoneNumberId !== ''
            ? [$account]
            : $this->accountQuery(null, $wabaId)->where('is_active', true)->orderBy('id')->get()->all();

        $verified   = null;
        $unreadable = 0;
        foreach ($candidates as $candidate) {
            try {
                $appSecret = $candidate->readAppSecret();
            } catch (\Modules\MetaWhatsApp\Support\CredentialsUnreadable $e) {
                $unreadable++;
                continue;
            }

            if ($signature !== '' && is_string($appSecret) && $appSecret !== ''
                && hash_equals('sha256=' . hash_hmac('sha256', $rawBody, $appSecret), $signature)
            ) {
                $verified = $candidate;
                break;
            }
        }

        if (!$verified && $unreadable > 0) {
            // Without this, every Meta delivery was a 500 with the only clue
            // a DecryptException in laravel.log. Meta retries a delivery our
            // server did not answer with a 200 for up to seven days
            // (`webhooks_overview`, corpus of 2026-11-22), so days of 500s
            // are days of a growing retry backlog arriving at a route that
            // cannot read its own credentials, and nothing says why.
            // Answering 403 because nothing can be verified, and saying out
            // loud what happened. Said whenever a channel that could have
            // matched cannot be read, not only when none can, and then the
            // signature is not blamed (code review of #58).
            \Log::error('[MetaWhatsApp] Webhook rejected: credentials cannot be decrypted with the current APP_KEY. '
                . \Modules\MetaWhatsApp\Support\CredentialsUnreadable::HINT, [
                'account_id' => $account->id,
                'unreadable' => $unreadable,
            ]);

            return response('Forbidden', 403);
        }

        if (!$verified) {
            \Log::warning('[MetaWhatsApp] Webhook rejected: missing or invalid signature', [
                'account_id' => $account->id,
                'waba_id'    => $wabaId,
                'channels'   => count($candidates),
                'ip'         => $request->ip(),
            ]);

            // A delivery signed in Meta's format that matches no channel's
            // secret is how a changed app secret shows up, and the events it
            // carries are template approvals and account restrictions that
            // nobody misses for weeks (#58). So it reaches the administrator's
            // error record, with three limits (code review of #58):
            // - only Meta's format, `sha256=` and 64 hex characters, since
            //   anybody can post a header;
            // - only when none of these channels has had a delivery verified
            //   in the last hour: a second app subscribed to the same WABA
            //   sends copies signed with its own secret, and those misses are
            //   expected, while a changed secret stops every delivery;
            // - at most once an hour per channel.
            $metaShaped  = (bool) preg_match('/^sha256=[0-9a-f]{64}$/', $signature);
            $recentlyFine = false;
            foreach ($candidates as $candidate) {
                if (\Cache::has('metawhatsapp:signature-ok:' . $candidate->id)) {
                    $recentlyFine = true;
                    break;
                }
            }
            // A switched-off channel on the same WABA may hold the secret
            // that signed it: then it is that channel's delivery, written to
            // the detailed log as #71 does and refused, and nobody's secret
            // is wrong (DeepSeek on lot 4).
            $switchedOffSigned = !(is_string($phoneNumberId) && $phoneNumberId !== '')
                && $this->inactiveMatch(null, $wabaId, $rawBody, $signature) !== null;
            if ($switchedOffSigned) {
                $this->logInactiveChannelPayload(null, $wabaId, $rawBody, $signature, $payload);
            }

            // Throttled per number or per WABA, not per channel row: the
            // miss is the delivery's, whichever channel it was meant for.
            $scope = is_string($phoneNumberId) && $phoneNumberId !== '' ? 'phone:' . $phoneNumberId : 'waba:' . $wabaId;
            if ($metaShaped && !$recentlyFine && !$switchedOffSigned
                && \Cache::add('metawhatsapp:signature-miss:' . sha1($scope), 1, 60)
            ) {
                \Modules\MetaWhatsApp\Support\ErrorRecord::recordSignatureMismatch($account, count($candidates));
            }

            return response('Forbidden', 403);
        }

        $account = $verified;
        \Cache::put('metawhatsapp:signature-ok:' . $account->id, 1, 60);

        // An account level event reaches every app subscribed to the WABA,
        // each copy signed with that app's secret, and the router already
        // fans one copy out to every channel on the WABA. So a second copy
        // within ten minutes is answered and not processed again (code
        // review of #58). Messages and statuses name their own row and are
        // deduplicated by it. Cache::add() is best-effort on the file cache
        // (not atomic): the worst case is an account event processed twice.
        if (!(is_string($phoneNumberId) && $phoneNumberId !== '')
            && !\Cache::add($this->accountEventKey($payload), 1, 10)
        ) {
            return response('OK', 200);
        }

        try {
            // Thrown on without the payload, which a database queue's
            // exception spells out (JobQueue::push()).
            \Modules\MetaWhatsApp\Support\JobQueue::push('an incoming webhook', function () use ($account, $payload) {
                \Modules\MetaWhatsApp\Jobs\ProcessInboundWebhook::dispatch($account->id, $payload);
            });
        } catch (\Throwable $e) {
            // Not queued, so Meta's retry must not be taken for a duplicate
            // of it (whole-release review of 3.3.0).
            if (!(is_string($phoneNumberId) && $phoneNumberId !== '')) {
                \Cache::forget($this->accountEventKey($payload));
            }

            throw $e;
        }

        return response('OK', 200);
    }

    /**
     * One key for the add and the forget of an account level event. Built from
     * each entry's `id` and `changes` only: Meta resends the same event with a
     * different `entry[].time` (#58), which must not make it a new one.
     */
    private function accountEventKey(array $payload): string
    {
        $entries = [];
        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            $entries[] = [
                'id'      => is_array($entry) ? ($entry['id'] ?? null) : null,
                'changes' => is_array($entry) ? ($entry['changes'] ?? []) : [],
            ];
        }

        return 'metawhatsapp:account-event:' . sha1(json_encode($entries));
    }

    /**
     * The channel a delivery is for: by `phone_number_id` when the payload
     * carries one, which messages and statuses do, and otherwise by the WABA,
     * for account level events, which carry no `metadata` at all.
     *
     * An account level event belongs to every channel on that WABA, and
     * receive() verifies the signature against each of them, because a WABA
     * shared with more than one app means more than one secret (#58); the
     * fan-out to every channel happens in the router. Ordered by `id` so the
     * same account is picked every time, rather than whichever row the
     * database happens to return.
     */
    private function findAccount($phoneNumberId, $wabaId, bool $active): ?WhatsAppAccount
    {
        return $this->accountQuery($phoneNumberId, $wabaId)->where('is_active', $active)->orderBy('id')->first();
    }

    private function inactiveAccounts($phoneNumberId, $wabaId)
    {
        return $this->accountQuery($phoneNumberId, $wabaId)->where('is_active', false)->orderBy('id')->get();
    }

    private function accountQuery($phoneNumberId, $wabaId)
    {
        return is_string($phoneNumberId) && $phoneNumberId !== ''
            ? WhatsAppAccount::where('phone_number_id', $phoneNumberId)
            : WhatsAppAccount::where('waba_id', $wabaId);
    }

    /**
     * The switched-off channel whose secret signed this delivery, if any.
     * Every switched-off row and not the first: a channel removed and added
     * again leaves rows with an older secret, and the one Meta signs with may
     * be any of them (code review of #71).
     */
    private function inactiveMatch($phoneNumberId, $wabaId, string $rawBody, string $signature): ?WhatsAppAccount
    {
        if ($signature === '') {
            return null;
        }

        foreach ($this->inactiveAccounts($phoneNumberId, $wabaId) as $inactive) {
            try {
                $secret = $inactive->readAppSecret();
            } catch (CredentialsUnreadable $e) {
                continue;
            }

            if (is_string($secret) && $secret !== '' && hash_equals('sha256=' . hash_hmac('sha256', $rawBody, $secret), $signature)) {
                return $inactive;
            }
        }

        return null;
    }

    /**
     * Issue #71. A delivery for a channel that is switched off is refused,
     * as before, but Meta sent it, and after a 190 has switched the channel
     * off the detailed log is exactly where an administrator looks for what
     * Meta keeps sending. So when the channel exists and the signature is
     * its own, the payload is written there first. Unsigned deliveries, and
     * those for no channel at all, stay out of it: anybody can send those.
     */
    private function logInactiveChannelPayload($phoneNumberId, $wabaId, string $rawBody, string $signature, array $payload): void
    {
        if (!DebugLog::isEnabled() || $signature === '') {
            return;
        }

        $matched = $this->inactiveMatch($phoneNumberId, $wabaId, $rawBody, $signature);

        if (!$matched) {
            return;
        }

        MetaWhatsAppLogger::debugData('[MetaWhatsApp] Webhook payload for a channel that is switched off, not processed', [
            'account_id' => $matched->id,
            'payload'    => $payload,
        ]);
    }
}
