<?php

namespace Modules\MetaWhatsApp\Services;

use Modules\MetaWhatsApp\Support\MetaErrorCodes;
use Illuminate\Support\Facades\Log;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Support\Logger as MetaWhatsAppLogger;

class WhatsAppApiClient
{
    // Versió de la Graph API contra la qual parlem. Cal revisar-la de tant
    // en tant: Meta retira cada versió al cap d'uns dos anys i, quan passa,
    // no dona error sinó que redirigeix les crides "to the next oldest
    // usable version", així que una versió caducada aquí deixa de descriure
    // contra què parlem realment. La v19.0 va caducar el 2026-05-21 i les
    // crides s'estaven servint com a v20.0 sense que ho haguéssim decidit.
    // La v24.0 té suport fins al febrer del 2028.
    const API_VERSION = 'v24.0';

    /** @var WhatsAppAccount */
    protected $account;

    /** @var string */
    protected $accessToken;

    public function __construct(WhatsAppAccount $account)
    {
        $this->account     = $account;
        $this->accessToken = $account->readAccessToken();
    }

    /**
     * Sends a plain text message.
     *
     * The result, shared by every send:
     *  ok            bool, a 2xx with a message id
     *  wamid         string|null
     *  http_status   int
     *  error_code    string|null, Meta's code (for example '131047', '190')
     *  error_message string|null
     *  transient     bool, nothing left this machine, so sending again is safe
     *  ambiguous     bool, the request left and no clear answer came back (the
     *                body went up and the connection ended, a 5xx, or a 2xx
     *                with no message id): Meta may have delivered it, so it
     *                must not be sent again automatically (#77)
     * A failure that is neither is a refusal.
     */
    public function sendText(string $to, string $text, ?string $callbackData = null): array
    {
        return $this->postMessagePayload([
            'messaging_product' => 'whatsapp',
            'recipient_type'    => 'individual',
            'to'                => $to,
            'type'              => 'text',
            'text'              => [
                'preview_url' => false,
                'body'        => $text,
            ],
        ], $callbackData);
    }

    /**
     * Marca un missatge entrant com a llegit (el doble tick blau al client).
     * No reutilitza postMessagePayload() perquè la resposta d'aquest
     * endpoint no té 'messages[0].id' com un enviament, té 'success': true.
     * Segons la documentació de Meta els errors de retorn no cal gestionar-
     * los: si falla (finestra de 30 dies, permisos, etc.) l'única
     * conseqüència és que el client no veu el tick blau, no afecta
     * l'enviament de la resposta de l'agent, que ja s'ha fet abans de
     * cridar aquest mètode.
     */
    public function markAsRead(string $wamid): array
    {
        $url = rtrim(config('metawhatsapp.api_base', 'https://graph.facebook.com'), '/')
            . '/' . self::API_VERSION
            . '/' . $this->account->phone_number_id
            . '/messages';

        $ch = $this->curlHandle($url, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode([
                'messaging_product' => 'whatsapp',
                'status'            => 'read',
                'message_id'        => $wamid,
            ]),
            // Its own short bound, like the send: see curlHandle().
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $this->accessToken,
                'Content-Type: application/json',
            ],
        ]);

        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

        $data = $response !== false ? (json_decode($response, true) ?: []) : [];

        return [
            'ok'          => $httpCode >= 200 && $httpCode < 300 && ($data['success'] ?? false) === true,
            'http_status' => $httpCode,
        ];
    }

    /**
     * Envia una plantilla pre-aprovada (fora de la finestra de 24 h).
     * $bodyParams són els valors de les variables {{1}}, {{2}}... del cos,
     * en ordre — buit per a plantilles sense variables (comportament previ,
     * payload idèntic sense la clau 'components').
     * Mateix retorn estructurat que sendText().
     */
    public function sendTemplate(string $to, string $name, string $lang, array $bodyParams = [], ?string $callbackData = null): array
    {
        $template = [
            'name'     => $name,
            'language' => ['code' => $lang],
        ];

        if (!empty($bodyParams)) {
            $template['components'] = [[
                'type'       => 'body',
                'parameters' => array_map(function ($value) {
                    return ['type' => 'text', 'text' => (string) $value];
                }, $bodyParams),
            ]];
        }

        return $this->postMessagePayload([
            'messaging_product' => 'whatsapp',
            'recipient_type'    => 'individual',
            'to'                => $to,
            'type'              => 'template',
            'template'          => $template,
        ], $callbackData);
    }

    /**
     * Llista les plantilles APPROVED del WABA del compte (Graph API
     * /{waba_id}/message_templates), amb el cos i el nombre de variables
     * {{n}} detectades — base del picker dinàmic (issue #2, punt 2 complet).
     * Descarta PENDING/REJECTED: no s'han d'oferir per enviar.
     *
     * Retorn: ['ok', 'templates' => [['name','language','category','body','variable_count'],...],
     * 'http_status','error_code','error_message','transient'] — mateix
     * esperit estructurat que la resta del client.
     */
    public function listTemplates(): array
    {
        $url = rtrim(config('metawhatsapp.api_base', 'https://graph.facebook.com'), '/')
            . '/' . self::API_VERSION . '/' . $this->account->waba_id
            . '/message_templates?fields=name,language,status,category,components&limit=100';

        $result = $this->curlGet($url, ['Authorization: Bearer ' . $this->accessToken]);
        if (!$result['ok']) {
            return $result + ['templates' => []];
        }

        $data      = json_decode($result['body'], true) ?: [];
        $templates = [];
        foreach ($data['data'] ?? [] as $row) {
            if (($row['status'] ?? '') !== 'APPROVED') {
                continue;
            }

            $body = '';
            foreach ($row['components'] ?? [] as $component) {
                if (($component['type'] ?? '') === 'BODY') {
                    $body = $component['text'] ?? '';
                    break;
                }
            }
            preg_match_all('/\{\{\s*(\d+)\s*\}\}/', $body, $matches);

            $templates[] = [
                'name'           => $row['name'] ?? '',
                'language'       => $row['language'] ?? '',
                'category'       => $row['category'] ?? '',
                'body'           => $body,
                'variable_count' => count(array_unique($matches[1] ?? [])),
            ];
        }

        return [
            'ok' => true, 'templates' => $templates,
            'http_status' => $result['http_status'], 'error_code' => null,
            'error_message' => null, 'transient' => false,
        ];
    }

    /**
     * Descarrega un adjunt multimèdia inbound: GET /{media-id} per obtenir
     * la URL temporal + mime_type, després GET d'aquesta URL amb el mateix
     * Bearer token (la URL caduca en minuts, cal encadenar sense demora).
     * Mateix esperit de retorn estructurat que sendText().
     */
    public function downloadMedia(string $mediaId): array
    {
        $metaUrl = rtrim(config('metawhatsapp.api_base', 'https://graph.facebook.com'), '/')
            . '/' . self::API_VERSION
            . '/' . $mediaId;

        $metaResponse = $this->curlGet($metaUrl, ['Authorization: Bearer ' . $this->accessToken]);
        if (!$metaResponse['ok']) {
            return [
                'ok' => false, 'bytes' => null, 'mime_type' => null,
                'http_status'   => $metaResponse['http_status'],
                'error_code'    => $metaResponse['error_code'],
                'error_message' => $metaResponse['error_message'],
                'transient'     => $metaResponse['transient'],
            ];
        }

        $meta        = json_decode($metaResponse['body'], true) ?: [];
        $downloadUrl = $meta['url'] ?? null;
        $mimeType    = $meta['mime_type'] ?? null;
        if (!$downloadUrl) {
            return [
                'ok' => false, 'bytes' => null, 'mime_type' => null,
                'http_status'   => $metaResponse['http_status'],
                'error_code'    => null,
                'error_message' => 'Meta media metadata response without url',
                'transient'     => false,
            ];
        }

        // El fitxer viatja sencer en memòria, i WhatsApp accepta documents de
        // fins a 100 MB mentre molts allotjaments compartits van a 64M o 128M.
        // Sense aquesta comprovació el worker mor per falta de memòria, crema
        // els tres intents i **s'endú el missatge sencer**, no només l'adjunt,
        // perquè el fil es crea dins la mateixa transacció. Meta ens diu la
        // mida abans de baixar res: val més refusar-lo dient-ho que perdre el
        // que el client havia escrit.
        $tooBig = $this->mediaTooBigForMemory($meta['file_size'] ?? null);

        if ($tooBig !== null) {
            return [
                'ok' => false, 'bytes' => null, 'mime_type' => $mimeType,
                'http_status'   => $metaResponse['http_status'],
                'error_code'    => null,
                'error_message' => $tooBig,
                'transient'     => false,
            ];
        }

        $fileResponse = $this->curlGet($downloadUrl, ['Authorization: Bearer ' . $this->accessToken]);
        if (!$fileResponse['ok']) {
            return [
                'ok' => false, 'bytes' => null, 'mime_type' => $mimeType,
                'http_status'   => $fileResponse['http_status'],
                'error_code'    => $fileResponse['error_code'],
                'error_message' => $fileResponse['error_message'],
                'transient'     => $fileResponse['transient'],
            ];
        }

        return [
            'ok' => true, 'bytes' => $fileResponse['body'], 'mime_type' => $mimeType,
            'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false,
        ];
    }

    /**
     * Puja un fitxer a Meta per obtenir un media_id reutilitzable a
     * sendMedia(). Camí recomanat per Meta per a producció (vs. link
     * directe): el fitxer viu al CDN de Meta abans d'intentar l'enviament.
     */
    public function uploadMedia(string $filePath, string $mimeType, string $fileName): array
    {
        $url = rtrim(config('metawhatsapp.api_base', 'https://graph.facebook.com'), '/')
            . '/' . self::API_VERSION
            . '/' . $this->account->phone_number_id
            . '/media';

        $ch = $this->curlHandle($url, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => [
                'messaging_product' => 'whatsapp',
                'file'              => new \CURLFile($filePath, $mimeType, $fileName),
            ],
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $this->accessToken,
            ],
        ]);

        $response  = curl_exec($ch);
        $httpCode  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);

        if ($response === false) {
            return ['ok' => false, 'media_id' => null, 'http_status' => 0, 'error_code' => null, 'error_message' => 'cURL: ' . $curlError, 'transient' => true];
        }

        $data = json_decode($response, true) ?: [];
        if ($httpCode >= 200 && $httpCode < 300 && !empty($data['id'])) {
            return ['ok' => true, 'media_id' => $data['id'], 'http_status' => $httpCode, 'error_code' => null, 'error_message' => null, 'transient' => false];
        }

        return [
            'ok' => false, 'media_id' => null, 'http_status' => $httpCode,
            'error_code'    => isset($data['error']['code']) ? (string) $data['error']['code'] : null,
            'error_message' => $data['error']['message'] ?? ('HTTP ' . $httpCode),
            'error_title'   => MetaErrorCodes::titleFrom($data['error']['message'] ?? null),
            'error_details' => self::errorDetails($data),
            'transient'     => $httpCode >= 500,
        ];
    }

    /**
     * Envia un missatge multimèdia referenciant un media_id ja pujat.
     * $caption s'ignora si el tipus és 'audio' (Meta no ho suporta).
     * $filename només s'aplica a 'document'.
     *
     * $caption/$filename sense tipar explícitament com a `?string`: el
     * mockery/mockery 1.1.0 fixat al projecte genera codi invàlid
     * (`?\?string`) en regenerar la signatura d'un mètode amb tipus
     * nullable escalar en fer un mock complet de la classe (vegeu
     * ProcessInboundWebhookTest i SendWhatsAppMediaTest, que en fan
     * `Mockery::mock(WhatsAppApiClient::class)`). Mantenir sense tipar.
     */
    public function sendMedia(string $to, string $type, string $mediaId, $caption = null, $filename = null, ?string $callbackData = null): array
    {
        $mediaObject = ['id' => $mediaId];
        if ($caption !== null && $caption !== '' && $type !== 'audio') {
            $mediaObject['caption'] = $caption;
        }
        if ($filename !== null && $type === 'document') {
            $mediaObject['filename'] = $filename;
        }

        return $this->postMessagePayload([
            'messaging_product' => 'whatsapp',
            'recipient_type'    => 'individual',
            'to'                => $to,
            'type'              => $type,
            $type               => $mediaObject,
        ], $callbackData);
    }

    /**
     * Crida lleugera a Graph API (GET del phone number, sense enviar cap
     * missatge) per validar que el phone_number_id i el token encara són
     * vàlids. Mateix format ok/http_status/error_code/error_message/transient
     * que downloadMedia(), amb 'verified_name' afegit si la crida té èxit.
     */
    public function testConnection(): array
    {
        $url = rtrim(config('metawhatsapp.api_base', 'https://graph.facebook.com'), '/')
            . '/' . self::API_VERSION . '/' . $this->account->phone_number_id
            . '?fields=verified_name,display_phone_number';

        $result = $this->curlGet($url, [
            'Authorization: Bearer ' . $this->accessToken,
        ]);

        if ($result['ok']) {
            $data = json_decode($result['body'], true) ?: [];
            $result['verified_name'] = $data['verified_name'] ?? null;
        }

        return $result;
    }

    /**
     * Groups this business number belongs to (GET /{phone_number_id}/groups).
     *
     * The module never creates one, so a non-empty list means the number was
     * put in a group through the API from elsewhere, and the webhook is
     * refusing those messages. Only the count is kept: the group ids and their
     * participants are not ours to store.
     */
    public function listGroups(): array
    {
        $url = rtrim(config('metawhatsapp.api_base', 'https://graph.facebook.com'), '/')
            . '/' . self::API_VERSION . '/' . $this->account->phone_number_id . '/groups';

        $result = $this->curlGet($url, [
            'Authorization: Bearer ' . $this->accessToken,
        ]);

        if ($result['ok']) {
            $data = json_decode($result['body'], true) ?: [];
            $result['count'] = count($data['data'] ?? []);
        }

        return $result;
    }

    /**
     * Salut del testimoni d'accés: quan caduca, si encara és viu i quins
     * permisos porta.
     *
     * Meta no accepta que el testimoni s'autentiqui a si mateix: `access_token`
     * ha de ser un testimoni d'aplicació, `<APP_ID>|<APP_SECRET>`. Per això
     * cal l'App ID, i per això aquest mètode retorna 'checked' => false quan
     * el compte no en té, en comptes de fer una crida que sabem que fallarà.
     *
     * Retorn afegit al format estructurat de sempre:
     *   checked     bool    s'ha pogut preguntar
     *   valid       bool    Meta diu que el testimoni és viu
     *   expires_at  ?int    unixtime, o null si no caduca mai (Meta hi posa 0)
     *   scopes      array   permisos concedits
     */
    public function checkToken(): array
    {
        if (empty($this->account->app_id)) {
            return [
                'ok' => false, 'checked' => false, 'valid' => null,
                'expires_at' => null, 'scopes' => [],
                'error_code' => null, 'error_message' => null, 'transient' => false,
            ];
        }

        $appToken = $this->account->app_id . '|' . $this->account->readAppSecret();

        $url = rtrim(config('metawhatsapp.api_base', 'https://graph.facebook.com'), '/')
            . '/' . self::API_VERSION . '/debug_token'
            . '?input_token=' . urlencode($this->accessToken)
            . '&access_token=' . urlencode($appToken);

        $result = $this->curlGet($url, []);
        $result['checked'] = true;
        $result['valid']      = null;
        $result['expires_at'] = null;
        $result['scopes']     = [];

        if (!$result['ok']) {
            return $result;
        }

        $data = json_decode($result['body'], true)['data'] ?? [];

        $result['valid']  = (bool) ($data['is_valid'] ?? false);
        $result['scopes'] = $data['scopes'] ?? [];

        // Meta escriu 0 quan el testimoni no caduca mai, que és el cas d'un
        // usuari de sistema ben configurat. Es normalitza a null perquè qui
        // ho llegeixi no hagi de recordar aquesta convenció.
        $expiresAt = (int) ($data['expires_at'] ?? 0);
        $result['expires_at'] = $expiresAt > 0 ? $expiresAt : null;

        return $result;
    }

    /**
     * Subscriu l'app de Meta configurada als webhooks d'aquest WABA
     * (POST /{waba_id}/subscribed_apps) — pas d'instal·lació que sovint es
     * passa per alt manualment (issue de roadmap: "registre automàtic de
     * webhook", inspirat en kapsowhatsapp). Nota: això NOMÉS subscriu el
     * WABA a l'app; la URL/verify-token del webhook en si es configura una
     * vegada al Meta App Dashboard, pas que no es pot automatitzar amb el
     * token d'aquest compte (calen permisos d'app, no de WABA).
     */
    public function subscribeWebhook(): array
    {
        $url = rtrim(config('metawhatsapp.api_base', 'https://graph.facebook.com'), '/')
            . '/' . self::API_VERSION . '/' . $this->account->waba_id . '/subscribed_apps';

        return $this->curlPostSimple($url, ['Authorization: Bearer ' . $this->accessToken]);
    }

    /**
     * Removes this app's webhook subscription for the account
     * (DELETE /{waba_id}/subscribed_apps), the mirror of
     * subscribeWebhook(). Called when a channel is taken down, so that
     * Meta stops delivering events for a number this installation no
     * longer answers: without it every delivery is refused with a 403 by
     * the webhook route, and Meta retries each refused delivery with
     * decreasing frequency for up to seven days, to every app subscribed
     * to that account (`webhooks_overview`, corpus of 2026-11-22).
     *
     * Account-wide and not per number, which is why ChannelTeardown only
     * sends it for the last channel on a Messaging account.
     *
     * The endpoint is the same one, with the verb changed:
     * `GET`, `POST` and `DELETE` on `/<WHATSAPP_BUSINESS_ACCOUNT_ID>/subscribed_apps`.
     */
    public function unsubscribeWebhook(): array
    {
        $url = rtrim(config('metawhatsapp.api_base', 'https://graph.facebook.com'), '/')
            . '/' . self::API_VERSION . '/' . $this->account->waba_id . '/subscribed_apps';

        return $this->curlDeleteSimple($url, ['Authorization: Bearer ' . $this->accessToken]);
    }

    /**
     * POST genèric sense body JSON (Meta accepta els subscribed_apps sense
     * payload), amb el mateix format de retorn estructurat que curlGet().
     */
    protected function curlPostSimple(string $url, array $headers): array
    {
        return $this->curlSimple('POST', $url, $headers);
    }

    /**
     * DELETE without a body, the mirror of curlPostSimple(). Meta accepts
     * the subscribed_apps calls with no payload in either direction.
     */
    protected function curlDeleteSimple(string $url, array $headers): array
    {
        return $this->curlSimple('DELETE', $url, $headers);
    }

    /**
     * The one implementation behind both. Written as one method on
     * purpose: the same guard copied into three jobs is what produced the
     * bug reported four times as #18, #25, #28 and #29, and a second copy
     * of this error handling would drift from the first the same way.
     */
    protected function curlSimple(string $method, string $url, array $headers): array
    {
        $ch = $this->curlHandle($url, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_POSTFIELDS     => '',
            CURLOPT_HTTPHEADER     => $headers,
        ]);

        $response  = curl_exec($ch);
        $httpCode  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);

        if ($response === false) {
            return ['ok' => false, 'body' => null, 'http_status' => 0, 'error_code' => null, 'error_message' => 'cURL: ' . $curlError, 'transient' => true];
        }
        if ($httpCode >= 200 && $httpCode < 300) {
            return ['ok' => true, 'body' => $response, 'http_status' => $httpCode, 'error_code' => null, 'error_message' => null, 'transient' => false];
        }

        $data = json_decode($response, true) ?: [];
        return [
            'ok' => false, 'body' => null, 'http_status' => $httpCode,
            'error_code'    => isset($data['error']['code']) ? (string) $data['error']['code'] : null,
            'error_message' => $data['error']['message'] ?? ('HTTP ' . $httpCode),
            'error_title'   => MetaErrorCodes::titleFrom($data['error']['message'] ?? null),
            'error_details' => self::errorDetails($data),
            'transient'     => $httpCode >= 500,
        ];
    }

    /**
     * Un missatge si el fitxer no cap a la memòria d'aquest PHP, o null si sí.
     *
     * El factor de 3 no és supersticiós: el cos arriba com una cadena, es
     * copia en escriure l'adjunt, i el procés ja porta Laravel a sobre. Amb
     * memòria il·limitada o mida desconeguda no es refusa res: preferim
     * intentar-ho abans que rebutjar un fitxer que hauria anat bé.
     */
    // Sense tipus de retorn a posta: el Mockery d'aquesta versió no sap
    // generar un mock d'una classe amb tipus de retorn nullable i peta amb un
    // ParseError. Ja ens va passar al Media MVP. Torna una cadena o null.
    protected function mediaTooBigForMemory($fileSize)
    {
        $limitMb = \Modules\MetaWhatsApp\Support\EnvironmentCheck::memoryLimitMb();

        if ($limitMb === null || !$fileSize) {
            return null;
        }

        $neededMb = ((int) $fileSize * 3) / 1048576;

        if ($neededMb <= $limitMb) {
            return null;
        }

        return 'Media of ' . round((int) $fileSize / 1048576, 1) . ' MB not downloaded: PHP memory_limit is '
            . $limitMb . ' MB and holding the file needs roughly ' . (int) ceil($neededMb)
            . ' MB. The message was kept; the attachment was not.';
    }

    /**
     * GET genèric amb Bearer, reutilitzat per downloadMedia(). Mateix patró
     * de retorn estructurat que postMessagePayload(), amb 'body' en lloc
     * dels camps específics de missatge.
     */
    protected function curlGet(string $url, array $headers): array
    {
        $ch = $this->curlHandle($url, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
        ]);

        $response  = curl_exec($ch);
        $httpCode  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);

        if ($response === false) {
            return ['ok' => false, 'body' => null, 'http_status' => 0, 'error_code' => null, 'error_message' => 'cURL: ' . $curlError, 'transient' => true];
        }
        if ($httpCode >= 200 && $httpCode < 300) {
            return ['ok' => true, 'body' => $response, 'http_status' => $httpCode, 'error_code' => null, 'error_message' => null, 'transient' => false];
        }

        $data = json_decode($response, true) ?: [];
        return [
            'ok' => false, 'body' => null, 'http_status' => $httpCode,
            'error_code'    => isset($data['error']['code']) ? (string) $data['error']['code'] : null,
            'error_message' => $data['error']['message'] ?? ('HTTP ' . $httpCode),
            'error_title'   => MetaErrorCodes::titleFrom($data['error']['message'] ?? null),
            'error_details' => self::errorDetails($data),
            'transient'     => $httpCode >= 500,
        ];
    }

    /**
     * Every request to Meta starts here (#72).
     *
     * The core's defaults first, so the module goes out the way the rest of
     * FreeScout does: through APP_PROXY, with APP_CURL_TIMEOUT and
     * APP_CURL_CONNECTION_TIMEOUT. Before this, an installation whose traffic
     * must go through a proxy could send nothing and download nothing, and the
     * administrator saw a connection error with nothing pointing at the proxy.
     * `Helper::setCurlDefaultOptions()` is in the 1.8.234 floor.
     *
     * Then the caller's own options, which win. Only two of them set their own
     * timeout, the send and the read receipt, the two calls a queue worker
     * makes on every reply: a send that times out after the request has left
     * is ambiguous (#77), and a short bound keeps that window small. File
     * transfers, the template list, the connection test and the webhook
     * subscription take the administrator's value, which they could not raise
     * before.
     *
     * Peer and host verification last, again: the core takes peer
     * verification from APP_CURL_SSL_VERIFYPEER, which an administrator can
     * turn off for other reasons, and this module sends a long-lived access
     * token on every request.
     *
     * Tests/OutboundTransportTest.php checks the proxy by behaviour and holds
     * the rest: one place that opens a handle, this order, and no timeout
     * outside the two calls above.
     *
     * @return resource|\CurlHandle
     */
    protected function curlHandle(string $url, array $options)
    {
        $ch = curl_init($url);
        \Helper::setCurlDefaultOptions($ch);
        curl_setopt_array($ch, $options);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

        return $ch;
    }

    /**
     * Transport comú: construeix la URL, fa la crida cURL a Meta i normalitza
     * la resposta al retorn estructurat descrit a sendText(). Extret de
     * sendText() perquè sendTemplate() (i qualsevol futur tipus de missatge)
     * el reutilitzin sense duplicar la part de xarxa.
     *
     * **`transient` and `ambiguous` (#77).** A failure is safe to send again
     * only when the request never reached Meta. Two cases are not: the body
     * went up and no answer came back, and a 5xx, where the request was read
     * and whether Meta acted on it is not known. A 2xx with no message id
     * is the same, the other way round: Meta accepted something and did not
     * say what. Those come back as `ambiguous` and never as `transient`, so
     * no worker retries them; the job keeps its row as `sending` and tells
     * the agent. `curl_errno()` cannot tell the cases apart, since a timeout
     * is errno 28 whether or not anything left (measured on #74); the bytes
     * uploaded can. It proves the bytes left this machine, not that Meta
     * read them, which is the side to err on. `CURLINFO_SIZE_UPLOAD_T` does
     * not exist on PHP 7.1, which this module supports, so the float form is
     * the fallback there.
     *
     * `$callbackData` is the row's own identifier, sent as
     * `biz_opaque_callback_data` so that Meta's status webhook can name the
     * row a doubtful send belongs to (#77).
     */
    protected function postMessagePayload(array $payload, ?string $callbackData = null): array
    {
        if ($callbackData !== null && $callbackData !== '') {
            $payload['biz_opaque_callback_data'] = $callbackData;
        }

        $url = rtrim(config('metawhatsapp.api_base', 'https://graph.facebook.com'), '/')
            . '/' . self::API_VERSION
            . '/' . $this->account->phone_number_id
            . '/messages';

        $body = json_encode($payload);

        MetaWhatsAppLogger::debugData('[MetaWhatsApp] Outbound message payload', [
            'account_id' => $this->account->id,
            'payload'    => $payload,
        ]);

        $ch = $this->curlHandle($url, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            // Its own short bound rather than APP_CURL_TIMEOUT: see curlHandle().
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $this->accessToken,
                'Content-Type: application/json',
            ],
        ]);

        $response  = curl_exec($ch);
        $httpCode  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);

        if ($response === false) {
            $uploaded = defined('CURLINFO_SIZE_UPLOAD_T')
                ? (int) curl_getinfo($ch, CURLINFO_SIZE_UPLOAD_T)
                : (int) curl_getinfo($ch, CURLINFO_SIZE_UPLOAD);

            // The other half of the request line above, so the detailed log
            // does not show a request with nothing after it (#71). The bytes
            // that went up are what decided whether this send is retried.
            MetaWhatsAppLogger::debugData('[MetaWhatsApp] Outbound message failed before any response', [
                'account_id'     => $this->account->id,
                'error'          => 'cURL: ' . $curlError,
                'bytes_uploaded' => $uploaded,
            ]);

            return [
                'ok'            => false,
                'wamid'         => null,
                'http_status'   => 0,
                'error_code'    => null,
                'error_message' => 'cURL: ' . $curlError,
                'transient'     => $uploaded === 0,
                'ambiguous'     => $uploaded > 0,
            ];
        }

        $data = json_decode($response, true) ?: [];

        MetaWhatsAppLogger::debugData('[MetaWhatsApp] Outbound message response', [
            'account_id'  => $this->account->id,
            'http_status' => $httpCode,
            'response'    => $data,
        ]);

        if ($httpCode >= 200 && $httpCode < 300) {
            $wamid = $data['messages'][0]['id'] ?? null;
            return [
                'ok'            => (bool) $wamid,
                'wamid'         => $wamid,
                'http_status'   => $httpCode,
                'error_code'    => null,
                'error_message' => $wamid ? null : '2xx response without a wamid',
                'transient'     => false,
                'ambiguous'     => !$wamid,
            ];
        }

        return [
            'ok'            => false,
            'wamid'         => null,
            'http_status'   => $httpCode,
            'error_code'    => isset($data['error']['code']) ? (string) $data['error']['code'] : null,
            'error_message' => $data['error']['message'] ?? ('HTTP ' . $httpCode),
            'error_title'   => MetaErrorCodes::titleFrom($data['error']['message'] ?? null),
            'error_details' => self::errorDetails($data),
            'transient'     => false,
            'ambiguous'     => $httpCode >= 500,
        ];
    }

    /**
     * Meta's explanation of a refusal, `error.error_data.details`, which is
     * where the actionable sentence lives (support_error-codes.md:46, and :50 for the title).
     * Carried to the agent's note (#67); never stored.
     */
    protected static function errorDetails(array $data): ?string
    {
        $details = $data['error']['error_data']['details'] ?? null;

        return is_string($details) && trim($details) !== '' ? trim($details) : null;
    }
}
