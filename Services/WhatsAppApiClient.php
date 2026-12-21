<?php

namespace Modules\MetaWhatsApp\Services;

use Modules\MetaWhatsApp\Support\MetaErrorCodes;
use Modules\MetaWhatsApp\Support\ReplyRecipient;
use Modules\MetaWhatsApp\Support\TemplateParameters;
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
        ] + self::recipientFields($to) + [
            'type'              => 'text',
            'text'              => [
                'preview_url' => false,
                'body'        => $text,
            ],
        ], $callbackData);
    }

    /**
     * Who a message goes to, for sendText(), sendTemplate() and sendMedia()
     * alike (#75): `to` for a phone number, `recipient` for a business-scoped
     * ID, never both. Meta takes `to` when both are present and allows either
     * one alone (docs/referencia/meta-whatsapp-docs-2026-11-22/
     * business-scoped-user-ids.md:601-610, copy of 2026-11-22), so sending
     * both would quietly reach the phone. `recipient_type` stays `individual`
     * for both.
     *
     * $to is what the jobs carry in `$toPhone`: a phone, or a BSUID with
     * ReplyRecipient's mark, which only ReplyRecipient::recipientOf() reads.
     * The BSUID goes out unmarked and whole, whatever its length or an `ENT.`
     * parent prefix. A mark with nothing after it is no recipient: nothing
     * is built from it, never `recipient: ""`, and the call throws before
     * any request. The jobs refuse it earlier, in
     * OutboundGuard::stillHoldsPhone(), so this is the last line and not the
     * rule. The message names no recipient.
     */
    private static function recipientFields(string $to): array
    {
        $recipient = ReplyRecipient::recipientOf($to);

        if ($recipient['type'] === ReplyRecipient::TYPE_NONE) {
            throw new \InvalidArgumentException('[MetaWhatsApp] No recipient to send to: nothing was sent');
        }

        if ($recipient['type'] === ReplyRecipient::TYPE_BSUID) {
            return ['recipient' => $recipient['value']];
        }

        return ['to' => $recipient['value']];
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
     * $components (3.4.0): when not null, the caller has built the whole
     * components array (header, body, buttons, named parameters) and it goes
     * to Meta verbatim, with no key at all when empty; $bodyParams is then
     * ignored. When null, the path above, unchanged.
     * Mateix retorn estructurat que sendText().
     */
    public function sendTemplate(string $to, string $name, string $lang, array $bodyParams = [], ?string $callbackData = null, ?array $components = null): array
    {
        $template = [
            'name'     => $name,
            'language' => ['code' => $lang],
        ];

        if ($components !== null) {
            if (!empty($components)) {
                $template['components'] = $components;
            }
        } elseif (!empty($bodyParams)) {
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
        ] + self::recipientFields($to) + [
            'type'              => 'template',
            'template'          => $template,
        ], $callbackData);
    }

    /**
     * Most pages listTemplates() will read. 10 pages of 100 is up to 1,000
     * entries: our own bound on one page load, not Meta's. A verified
     * portfolio may have up to 6,000 templates per Messaging account
     * (whatsapp-business-accounts.md:16, templates_overview.md:241-243).
     * Above the bound the picker says the list may be incomplete instead of
     * looping.
     */
    const TEMPLATE_PAGE_LIMIT = 10;

    /**
     * Overall time budget, in seconds, for reading the template list (#84).
     * The real constraint is the agent's own request: each page may take up
     * to APP_CURL_TIMEOUT, so ten pages in sequence can outlast PHP's or the
     * web server's timeout. Whichever of this and TEMPLATE_PAGE_LIMIT comes
     * first stops the reading, with the same 'ceiling' result. It is checked
     * before each new page, and each page runs with a total and a connection
     * timeout of the smaller of the configured value and the budget left
     * (one second at least), so the whole read ends within the budget plus
     * about one second, whatever APP_CURL_TIMEOUT is (before: up to 55 s by
     * default, unbounded if raised). A page that times out is an ordinary
     * page failure: 'error' on a later page, with the list so far.
     */
    const TEMPLATE_TIME_BUDGET = 15;

    /**
     * The clock of the time budget, apart so that a test can move it.
     */
    protected function now(): float
    {
        return microtime(true);
    }

    /**
     * The timeouts curlHandle() applies on top of the core's, or null for
     * every request but a page of the template list (#84).
     *
     * @var array|null ['timeout' => int, 'connect' => int]
     */
    protected $pageTimeouts = null;

    /**
     * The timeouts for one page of the template list, given the seconds of
     * the budget already spent (#84): the administrator's value or what is
     * left of the budget, whichever is smaller, never under one second. A
     * configured value of 0 means no limit, so the budget alone applies.
     *
     * @return array ['timeout' => int, 'connect' => int]
     */
    protected function pageTimeoutsFor(float $elapsed): array
    {
        $left       = (int) ceil(self::TEMPLATE_TIME_BUDGET - $elapsed);
        $timeout    = (int) config('app.curl_timeout');
        $connect    = (int) config('app.curl_connect_timeout');
        $timeout    = $timeout > 0 ? min($timeout, $left) : $left;
        $connect    = $connect > 0 ? min($connect, $left) : $left;

        return ['timeout' => max(1, $timeout), 'connect' => max(1, $connect)];
    }

    /**
     * Lists the APPROVED templates of the account's WABA (Graph API
     * /{waba_id}/message_templates), page after page, each one described by
     * TemplateParameters: what it needs filled in, or why it cannot be sent
     * from here (#83, #84, #85).
     *
     * Paging (templates_template-management.md:146-152): the response carries
     * `paging.cursors.after` and `paging.next`. The next request is always
     * built here, from our own base URL plus `&after=` and the cursor,
     * url-encoded. `paging.next` is never requested: it is a URL that came
     * from a response, and the Bearer token would go with it. It only says
     * that there is more. Reading continues while `next` is present and
     * `after` is a non-empty cursor not seen before, up to
     * TEMPLATE_PAGE_LIMIT pages or TEMPLATE_TIME_BUDGET seconds, whichever
     * comes first; either stop is `incomplete` 'ceiling'.
     *
     * The status filter `status=approved` is in Meta's documented request
     * (templates_template-management.md:213-216); the `APPROVED` check on
     * each row stays, so a server that ignores the filter still cannot offer
     * a pending or rejected template.
     *
     * Meta pairs `next` with `cursors.after`
     * (templates_template-management.md:146-152). So `next` present while the
     * cursor is missing, not a string, empty or already seen is a broken
     * answer, not the end: 'error' and a warning with a short reason.
     * `incomplete` is null only when `next` is absent.
     *
     * An error on page 1 is returned as before, with no templates. An error
     * on a later page keeps what was read: ok true, `incomplete` 'error', and
     * a warning with the account, the HTTP status and the pages read, never
     * the token or a URL (the cursor is in the URL).
     *
     * Return: ['ok', 'templates' => [['name','language','category','body',
     * 'variable_count','header_text','format','fields','blocked'],...],
     * 'pages_read' => int, 'incomplete' => null|'ceiling'|'error',
     * 'http_status','error_code','error_message','transient'].
     */
    public function listTemplates(): array
    {
        $firstUrl = rtrim(config('metawhatsapp.api_base', 'https://graph.facebook.com'), '/')
            . '/' . self::API_VERSION . '/' . $this->account->waba_id
            . '/message_templates?fields=name,language,status,category,components,parameter_format&limit=100&status=approved';

        $templates  = [];
        $pagesRead  = 0;
        $incomplete = null;
        $seen       = [];
        $url        = $firstUrl;
        $last       = null;
        $startedAt  = $this->now();

        while (true) {
            $this->pageTimeouts = $this->pageTimeoutsFor($this->now() - $startedAt);
            try {
                $result = $this->curlGet($url, ['Authorization: Bearer ' . $this->accessToken]);
            } finally {
                $this->pageTimeouts = null;
            }

            if (!$result['ok']) {
                if ($pagesRead === 0) {
                    return $result + ['templates' => [], 'pages_read' => 0, 'incomplete' => null];
                }
                Log::warning('[MetaWhatsApp] Template list stopped on a later page', [
                    'account_id'  => $this->account->id,
                    'http_status' => isset($result['http_status']) ? $result['http_status'] : null,
                    'pages_read'  => $pagesRead,
                ]);
                $incomplete = 'error';
                break;
            }

            $pagesRead++;
            $last = $result;
            $data = json_decode($result['body'], true) ?: [];

            foreach (isset($data['data']) && is_array($data['data']) ? $data['data'] : [] as $row) {
                if (!is_array($row) || (isset($row['status']) ? $row['status'] : '') !== 'APPROVED') {
                    continue;
                }
                // A row without a readable name and language cannot be sent.
                if (!isset($row['name'], $row['language']) || !is_string($row['name']) || !is_string($row['language'])) {
                    continue;
                }
                $templates[] = self::describeTemplateRow($row);
            }

            $paging = isset($data['paging']) && is_array($data['paging']) ? $data['paging'] : [];
            $after  = isset($paging['cursors']['after']) ? $paging['cursors']['after'] : null;
            $more   = !empty($paging['next']);
            if (!$more) {
                break;
            }
            $reason = null;
            if (!is_string($after) || $after === '') {
                $reason = 'cursor_missing';
            } elseif (isset($seen[$after])) {
                $reason = 'cursor_repeated';
            }
            if ($reason !== null) {
                Log::warning('[MetaWhatsApp] Template list stopped: Meta sent a next page without a usable cursor', [
                    'account_id' => $this->account->id,
                    'pages_read' => $pagesRead,
                    'reason'     => $reason,
                ]);
                $incomplete = 'error';
                break;
            }
            if ($pagesRead >= self::TEMPLATE_PAGE_LIMIT) {
                $incomplete = 'ceiling';
                break;
            }
            if ($this->now() - $startedAt >= self::TEMPLATE_TIME_BUDGET) {
                $incomplete = 'ceiling';
                break;
            }

            $seen[$after] = true;
            $url          = $firstUrl . '&after=' . rawurlencode($after);
        }

        return [
            'ok' => true, 'templates' => $templates,
            'pages_read' => $pagesRead, 'incomplete' => $incomplete,
            'http_status' => $last ? $last['http_status'] : 200, 'error_code' => null,
            'error_message' => null, 'transient' => false,
        ];
    }

    /** One approved row of Meta's template list, as the picker needs it. */
    private static function describeTemplateRow(array $row): array
    {
        $components = isset($row['components']) && is_array($row['components']) ? $row['components'] : [];
        $body       = '';
        $headerText = '';
        foreach ($components as $component) {
            if (!is_array($component)) {
                continue;
            }
            $type = isset($component['type']) && is_string($component['type']) ? strtoupper($component['type']) : '';
            $text = isset($component['text']) && is_string($component['text']) ? $component['text'] : '';
            if ($type === 'BODY' && $body === '') {
                $body = $text;
            }
            if ($type === 'HEADER' && $headerText === ''
                && (!isset($component['format']) || (is_string($component['format']) && strtoupper($component['format']) === 'TEXT'))) {
                $headerText = $text;
            }
        }

        if (isset($row['parameter_format']) && !is_string($row['parameter_format'])) {
            $description = ['format' => 'positional', 'fields' => [], 'blocked' => ['reason' => 'variables']];
        } else {
            $description = TemplateParameters::describe(
                $components,
                isset($row['parameter_format']) ? $row['parameter_format'] : null
            );
        }

        return [
            'name'           => $row['name'],
            'language'       => $row['language'],
            'category'       => isset($row['category']) && is_string($row['category']) ? $row['category'] : '',
            'body'           => $body,
            'variable_count' => count($description['fields']),
            'header_text'    => $headerText,
            'format'         => $description['format'],
            'fields'         => $description['fields'],
            'blocked'        => $description['blocked'],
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
        ] + self::recipientFields($to) + [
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
     * Can the access token open this channel's Messaging account? (#118)
     *
     * A direct question instead of reading the token's own list of accounts:
     * a system user with no Messaging account assigned has nothing to list,
     * and an Admin with one explicit assignment may get a partial list, so
     * `target_ids` cannot be trusted either way. GET /{waba_id}/phone_numbers
     * is the endpoint that lists the numbers of a Messaging account
     * (docs/referencia/meta-whatsapp-docs-2026-11-22/
     * business-phone-numbers_phone-numbers.md:359, copy of 2026-11-22).
     * Without access Meta answers code 100, "does not exist, cannot be loaded
     * due to missing permissions"
     * (docs/referencia/meta-whatsapp-docs-2026-11-22/
     * conversation-routing_routing-roles.md:110), so 100 means a wrong ID or
     * no access, both worth the warning; our request carries only
     * `fields=id`, so a 100 cannot be a misspelled parameter of ours. The
     * permission codes are 3, 10 and 200 to 299
     * (docs/referencia/meta-whatsapp-docs-2026-11-26/
     * support_error-codes.md:77-81, copy of 2026-11-26).
     *
     * Return added to the usual structured format:
     *   checked  bool   it could be asked (false with no Messaging account ID)
     *   reaches  ?bool  true if Meta answered, false if it refused for
     *                   permission or because the ID is not reachable, null
     *                   when unknown (transient, network, any other code)
     */
    public function checkMessagingAccountAccess(): array
    {
        if (empty($this->account->waba_id)) {
            return [
                'ok' => false, 'checked' => false, 'reaches' => null,
                'error_code' => null, 'error_message' => null, 'transient' => false,
            ];
        }

        $url = rtrim(config('metawhatsapp.api_base', 'https://graph.facebook.com'), '/')
            . '/' . self::API_VERSION . '/' . rawurlencode((string) $this->account->waba_id)
            . '/phone_numbers?fields=id';

        $result = $this->curlGet($url, ['Authorization: Bearer ' . $this->accessToken]);
        $result['checked'] = true;

        if ($result['ok']) {
            $result['reaches'] = true;
        } elseif (empty($result['transient'])
            && (MetaErrorCodes::area($result['error_code'] ?? null) === 'permission' || (string) ($result['error_code'] ?? '') === '100')) {
            $result['reaches'] = false;
        } else {
            $result['reaches'] = null;
        }

        return $result;
    }

    /**
     * Health of the access token: when it expires, whether it is still alive
     * and which permissions it carries.
     *
     * Meta does not accept the token vouching for itself: the calling token
     * must be an app token, `<APP_ID>|<APP_SECRET>`. That is why the App ID is
     * needed, and why this method returns 'checked' => false when the account
     * has none, instead of making a call we know will fail.
     *
     * The app token travels in `Authorization: Bearer`, never in the URL, so
     * the App Secret does not end up in proxy or web server logs or in error
     * messages that quote the URL. Meta documents debug_token this way
     * (docs/referencia/meta-whatsapp-docs-2026-11-22/permissions.md:37-38,
     * copy of 2026-11-22). Only `input_token` stays in the query, because
     * debug_token takes it only as a parameter.
     *
     * Return added to the usual structured format:
     *   checked     bool    it could be asked
     *   valid       bool    Meta says the token is alive
     *   expires_at  ?int    unixtime, or null if it never expires (Meta sends 0)
     *   scopes      array   granted permissions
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
            . '?input_token=' . urlencode($this->accessToken);

        $result = $this->curlGet($url, ['Authorization: Bearer ' . $appToken]);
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
        if ($this->pageTimeouts !== null) {
            // Set only while a page of the template list is read (#84), so
            // that the page cannot outlast what is left of its budget.
            curl_setopt($ch, CURLOPT_TIMEOUT, $this->pageTimeouts['timeout']);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $this->pageTimeouts['connect']);
        }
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
