<?php

namespace Modules\MetaWhatsApp\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsAppAccount extends Model
{
    /**
     * Canal enter propi del mòdul a customer_channel (el core no en defineix cap;
     * la columna és unsignedTinyInteger). El nom visible es registra via el
     * filter Eventy 'channel.name'. IDs oficials assignats per l'equip de
     * FreeScout (issue #4); abans de v1.5.1 el mòdul usava 100/101 provisionals.
     */
    const CHANNEL = 103;
    const CHANNEL_NAME = 'WhatsApp';

    /**
     * Canal dedicat per als BSUID (user_id de Meta): el core només permet una
     * fila de customer_channel per client i canal, així que el telèfon viu al
     * canal 103 i el BSUID en aquest.
     */
    const CHANNEL_BSUID      = 104;
    const CHANNEL_BSUID_NAME = 'WhatsApp ID';

    protected $table = 'meta_whatsapp_accounts';

    protected $fillable = [
        'mailbox_id',
        'name',
        'conversation_subject_template',
        'phone_number',
        'phone_number_id',
        'waba_id',
        'app_id',
        'verify_token',
        'auto_created_mailbox',
        'is_active',
        'template_threshold_minutes',
        'templates',
        'usage_counter_enabled',
        'allow_core_email_copy',
    ];

    // access_token i app_secret mai fillable: s'assignen explícitament amb encrypt().
    // reactivated_at/reactivated_by tampoc: només els escriu el controlador
    // en reactivar (issue #9), mai des d'un request de l'usuari.

    protected $casts = [
        'auto_created_mailbox'  => 'boolean',
        'is_active'             => 'boolean',
        'usage_counter_enabled' => 'boolean',
        'allow_core_email_copy'  => 'boolean',
        'templates'            => 'array',
        'reactivated_at'       => 'datetime',
        'groups_checked_at'    => 'datetime',
        'templates_issue'      => 'array',
        'token_expires_at'     => 'datetime',
        'token_checked_at'     => 'datetime',
        'token_invalid_at'     => 'datetime',
        'channel_error_at'     => 'datetime',
    ];

    /**
     * The last error Meta reported for the channel with no message attached
     * (#62), for the health panel. Written by query, so a channel saved
     * elsewhere at the same moment does not lose or undo it.
     */
    public function setChannelError(?string $code, ?string $title): void
    {
        $values = [
            'channel_error_code'  => $code !== null && $code !== '' ? mb_substr($code, 0, 20) : null,
            'channel_error_title' => $title !== null && $title !== '' ? mb_substr($title, 0, 191) : null,
            'channel_error_at'    => now(),
        ];

        static::where('id', $this->id)->update($values);
        foreach ($values as $column => $value) {
            $this->$column = $value;
        }
    }

    /**
     * The channel works again: a send Meta accepted, or a message that
     * arrived. One conditional update, which changes nothing and costs one
     * indexed statement when no error is standing.
     *
     * $evidenceAt is when that send was accepted or that message was sent.
     * An error recorded after it stands: a retried delivery of an older
     * message says nothing about the error that came later (DeepSeek on
     * lot 3).
     */
    public static function clearChannelError(int $accountId, \DateTimeInterface $evidenceAt): void
    {
        static::where('id', $accountId)
            ->whereNotNull('channel_error_at')
            ->where('channel_error_at', '<=', $evidenceAt)
            ->update(['channel_error_code' => null, 'channel_error_title' => null, 'channel_error_at' => null]);
    }

    /**
     * When the access token expires, as the health panel shows it.
     *
     * - unknown: no App ID, so the module cannot ask Meta at all;
     * - unreadable: the token or the secret cannot be decrypted with the
     *   current APP_KEY (#95). It goes before every stored date and mark,
     *   which belong to credentials the module can no longer use or check.
     *   Nothing is written: put the old APP_KEY back and the real state
     *   shows again at once;
     * - invalid: the last check Meta answered said the token is not valid
     *   (#94). It goes before any date Meta gave with it, which would
     *   otherwise read as "Does not expire" or as a countdown;
     * - unchecked: an App ID, but no check Meta answered (#88). A refused
     *   check lands here, and so does a row migrated with an App ID and no
     *   date, since a permanent token and a refused check look the same;
     * - never: Meta answered and wrote expires_at = 0, stored as null;
     * - expires / expired: a date Meta gave.
     *
     * An empty expiry date means "does not expire" only next to
     * token_checked_at; on its own it means nothing.
     */
    public function tokenExpiryState(): string
    {
        if (!$this->app_id) {
            return 'unknown';
        }

        if (!$this->credentialsAreReadable()) {
            return 'unreadable';
        }

        if ($this->token_invalid_at) {
            return 'invalid';
        }

        if (!$this->token_checked_at) {
            return 'unchecked';
        }

        if (!$this->token_expires_at) {
            return 'never';
        }

        return $this->token_expires_at->isPast() ? 'expired' : 'expires';
    }

    /**
     * Dies que falten perquè caduqui, o null si no aplica. Serveix per decidir
     * si val la pena avisar: amb un testimoni permanent no hi ha res a dir.
     */
    public function daysUntilTokenExpiry(): ?int
    {
        if ($this->tokenExpiryState() !== 'expires') {
            return null;
        }

        // Arrodoniment cap amunt i a partir dels segons, no amb diffInDays():
        // aquell trunca, i un testimoni que caduca d'aquí a deu dies menys un
        // microsegon sortiria com a nou. En un compte enrere val més dir de
        // més que de menys, i el que caduca d'aquí a una hora ha de dir 1 dia,
        // no 0.
        return (int) ceil(($this->token_expires_at->getTimestamp() - time()) / 86400);
    }

    public function reactivatedBy()
    {
        return $this->belongsTo(\App\User::class, 'reactivated_by');
    }

    /**
     * Plantilles configurades del compte (id, language, display_name,
     * recovery_text). Una sola font des de la #2: el
     * parell heretat template_name/template_lang es va plegar dins les
     * ranures i les columnes ja no existeixen, així que aquí no hi ha cap
     * fallback ni cap regla de precedència a documentar.
     */
    public function getTemplateList(): array
    {
        return array_values(array_filter($this->templates ?: [], function ($t) {
            return is_array($t) && !empty($t['id']) && !empty($t['language']);
        }));
    }

    /**
     * Troba una plantilla configurada pel seu id+language exactes. Null si
     * no coincideix amb cap de les configurades (ni de la llista JSON ni del
     * fallback legacy) — evita enviar-ne una d'arbitrària des del request.
     */
    public function findTemplate(string $id, string $language): ?array
    {
        foreach ($this->getTemplateList() as $template) {
            if ($template['id'] === $id && $template['language'] === $language) {
                return $template;
            }
        }

        return null;
    }

    /**
     * Credentials are stored encrypted with FreeScout's APP_KEY. If that key
     * changes — migrating servers without carrying over the .env, or running
     * `key:generate` on a forum's advice — these two lines throw
     * DecryptException, and the failure profile is the bad kind: the channel
     * screen paints fine because listing never decrypts anything, and
     * everything that touches Meta dies. Every inbound webhook, a 500. Every
     * outbound send, a job that burns its three attempts.
     *
     * They go through here so the module can say so instead of crashing, and
     * so the answer to "why is nothing working" is a sentence, not a trace in
     * laravel.log.
     */
    public function readAccessToken(): string
    {
        return $this->readCredential($this->access_token, 'access_token');
    }

    public function readAppSecret(): string
    {
        return $this->readCredential($this->app_secret, 'app_secret');
    }

    /**
     * Whether the credentials can be read. For the panel, which should say so
     * before a customer discovers it by writing in and getting no reply.
     */
    public function credentialsAreReadable(): bool
    {
        try {
            $this->readAccessToken();
            $this->readAppSecret();

            return true;
        } catch (\Modules\MetaWhatsApp\Support\CredentialsUnreadable $e) {
            return false;
        }
    }

    protected function readCredential($value, string $which): string
    {
        try {
            return decrypt($value);
        } catch (\Illuminate\Contracts\Encryption\DecryptException $e) {
            throw new \Modules\MetaWhatsApp\Support\CredentialsUnreadable(
                'The ' . $which . ' of channel ' . $this->id . ' cannot be decrypted with the current APP_KEY.'
            );
        }
    }

    public function mailbox()
    {
        return $this->belongsTo(\App\Mailbox::class);
    }

    public function messages()
    {
        return $this->hasMany(WhatsAppMessage::class, 'account_id');
    }

    /**
     * Estat per al llistat: 'active', 'inactive' o 'orphan' (bústia desvinculada).
     */
    public function getStatus(): string
    {
        if (!$this->credentialsAreReadable()) {
            return 'credentials_broken';
        }
        if (!$this->mailbox) {
            return 'orphan';
        }
        return $this->is_active ? 'active' : 'inactive';
    }
}
