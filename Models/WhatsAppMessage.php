<?php

namespace Modules\MetaWhatsApp\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsAppMessage extends Model
{
    const DIRECTION_INBOUND  = 'inbound';
    const DIRECTION_OUTBOUND = 'outbound';

    const STATUS_RECEIVED  = 'received';
    const STATUS_SENT      = 'sent';
    const STATUS_DELIVERED = 'delivered';
    const STATUS_READ      = 'read';
    const STATUS_FAILED    = 'failed';
    // Written before a send and settled once Meta answers (#77). A row that
    // stays here is a send nobody could confirm: the agent was told, and it
    // is not sent again on its own.
    const STATUS_SENDING   = 'sending';

    // Meta's billing categories. From 1 October 2026 the monthly free
    // allowance covers service messages only, so the record has to tell
    // them apart. Kept as strings so Meta's finer categories (utility,
    // marketing, authentication) fit here without a migration.
    const CATEGORY_SERVICE  = 'service';
    const CATEGORY_TEMPLATE = 'template';

    // Marks an identifier that an erasure has made unreadable. See
    // erasedWamid() for why it is kept at all.
    const ERASED_PREFIX = 'erased-';

    protected $table = 'meta_whatsapp_messages';

    protected $fillable = [
        'wamid',
        'account_id',
        'conversation_id',
        'thread_id',
        'attachment_id',
        'contact_phone',
        'contact_user_id',
        'direction',
        'category',
        'status',
        'error_code',
        'delivered_at',
        'meta_sent_at',
        'read_at',
        'failure_noted_at',
        // The reservation a send makes before calling Meta, never rewritten
        // (#98). See OutboundRecord::begin().
        'send_key',
    ];

    protected $casts = [
        'delivered_at'     => 'datetime',
        'meta_sent_at'     => 'datetime',
        'read_at'          => 'datetime',
        'failure_noted_at' => 'datetime',
    ];

    public function account()
    {
        return $this->belongsTo(WhatsAppAccount::class, 'account_id');
    }

    /**
     * Meta's message id, made unreadable but still recognisable.
     *
     * The id is base64 and contains the contact's phone number, so it
     * cannot stay as it is once an erasure has been answered: the number
     * came back out of it with a single base64_decode, from the very row
     * the erasure had just reported as cleaned. It cannot be dropped
     * either, because the unique id is what makes a redelivered webhook a
     * no-op instead of recreating the person. A one-way hash serves the
     * second purpose without serving the first.
     *
     * No salt, deliberately, and the reason is the threat and not the
     * key management. A per-installation random kept in the module's own
     * options would be stable enough, so that is not the argument. The
     * argument is that the attacker this protects against is one holding
     * the database, who would hold the salt as well: a salt would add
     * nothing against them. What makes the hash safe here is the id's own
     * random part, at least twenty hex characters, which means it cannot
     * be walked back to a phone number by anyone who does not already
     * hold the id, and anyone holding the id holds the number inside it.
     *
     * Idempotent on purpose: erasing the same person twice must not wrap
     * the value twice, or the first redelivery stops being recognised.
     */
    public static function erasedWamid(string $wamid): string
    {
        if (strpos($wamid, self::ERASED_PREFIX) === 0) {
            return $wamid;
        }

        return self::ERASED_PREFIX . hash('sha256', $wamid);
    }

    /**
     * The id of a row whose conversation was deleted for good (#104), when
     * the id it had was the module's own and says nothing worth keeping. By
     * row, so it is unique and no send can ever carry it; with the prefix, so
     * an answer from Meta that lands later is stored as a fingerprint
     * (OutboundRecord::learnWamid()).
     */
    public static function retiredWamid(int $rowId): string
    {
        return self::ERASED_PREFIX . 'row-' . $rowId;
    }

    /**
     * Idempotency asks about a message, not about a string.
     *
     * After an erasure the same message is stored under its hashed id,
     * while a redelivery from Meta still arrives under the original one.
     * The two places that decide whether an inbound message has already
     * been recorded ask through here, so the rule lives in one place:
     * the same guard copied into three jobs is what produced the bug
     * reported four times as #18, #25, #28 and #29.
     *
     * Two other lookups by wamid deliberately do not use this and ask for
     * the exact value: processStatus(), so a delivery receipt stops being
     * applied to the history of someone who asked to be forgotten, and
     * excerptForReactionTarget(), which already returns null for a target
     * it cannot find. Both would only be writing to or quoting from that
     * person's record.
     */
    public static function existsForWamid(string $wamid, $accountId = null): bool
    {
        $query = self::whereIn('wamid', [$wamid, self::erasedWamid($wamid)]);
        if ($accountId !== null) {
            $query->where('account_id', (int) $accountId);
        }

        return $query->exists();
    }

    /**
     * La finestra de servei s'ha de tractar com a expirada per a aquesta
     * conversa? Es basa en l'últim missatge inbound i el llindar operatiu
     * del compte.
     *
     * ATENCIÓ, això NO és la regla de Meta i no s'ha d'"arreglar" perquè ho
     * sigui. Meta compta 24 hores exactes des de l'últim missatge del client;
     * nosaltres comptem `template_threshold_minutes`, que per defecte són
     * 1435 minuts, o sigui 23 h 55 min. Els cinc minuts de diferència són
     * deliberats: entre que el treballador de la cua agafa la feina i Meta
     * rep la petició hi passa temps, i enviar text lliure quan la finestra
     * acaba de tancar-se és una entrega fallida amb 131047 en comptes d'una
     * plantilla que sí que arriba. Val més tancar abans que Meta i no
     * després.
     *
     * L'administrador pot moure el llindar de 1 a 1440 minuts des del
     * formulari del canal, i el text d'ajuda de la interfície ja diu que
     * només canvia quan el mòdul considera la finestra tancada, no la regla
     * de Meta. Si algun dia es posa a 1440, tornem a coincidir amb Meta i
     * perdem el marge.
     */
    public static function windowExpired(int $conversationId, WhatsAppAccount $account): bool
    {
        $last = static::lastInboundAt($conversationId, $account->id);

        if (!$last) {
            return true;
        }

        $threshold = (int) ($account->template_threshold_minutes ?: 1435);

        return \Carbon\Carbon::parse($last)->lt(now()->subMinutes($threshold));
    }

    /**
     * Clock A: minutes left in Meta's real 24-hour customer service window,
     * from the last inbound message. Deliberately separate from
     * windowExpired() (Clock B): this one is never configurable and never
     * shares code or state with it, so the two can diverge, or either can
     * be removed, without touching the other.
     *
     * Negative once the real window has closed. Null when the person the
     * conversation answers to has no message on record to the account.
     */
    public static function realWindowRemainingMinutes(int $conversationId, WhatsAppAccount $account): ?int
    {
        $last = static::lastInboundAt($conversationId, $account->id);

        if (!$last) {
            return null;
        }

        return now()->diffInMinutes(\Carbon\Carbon::parse($last)->addHours(24), false);
    }

    /**
     * When the customer last wrote, as the window counts it.
     *
     * Meta's own time wins and created_at is only the fallback, which is
     * what T10 was about: created_at is when this module's worker wrote the
     * row, and every delay between Meta and that row made the module think
     * the window was more open than it was.
     *
     * The COALESCE is why no data had to be migrated. Rows written before
     * meta_sent_at existed, and any row whose payload carried no usable
     * time, keep answering with created_at.
     *
     * Both clocks read through here on purpose. They are allowed to diverge
     * in what they do with the answer, and they do, but not in what they
     * consider the last inbound message: that disagreement would be
     * invisible and would show the agent one window while the guard applied
     * another.
     *
     * Per account since 3.9.0 (#103): Meta counts the window per business
     * number and customer, so a message the customer sent to another of our
     * numbers in the same conversation opens nothing for this one, and since
     * 3.11.0 (#117) one they sent to this number in another conversation
     * does. The account is required on purpose; a default would let the next
     * caller count the window of every account again.
     */
    public static function lastInboundAt(int $conversationId, int $accountId): ?string
    {
        $last = static::lastInboundForWindow($conversationId, $accountId);
        if (!$last) {
            return null;
        }

        $at = $last->meta_sent_at ?: $last->created_at;

        return $at ? $at->toDateTimeString() : null;
    }

    /**
     * And the message itself, for everything that needs the row rather than
     * the time: which message to mark as read, and which number a reply goes
     * to.
     *
     * One rule for all of them, which is what this method is for. There used
     * to be three: this one ordered by Meta's time, the read receipt by
     * `created_at`, and the reply's recipient by `id`. Two inbound messages
     * are enough to make them disagree and Meta hands you that for free,
     * because a delivery it retries arrives after one that never failed, so
     * the row written last is not the message sent last. The read receipt
     * then ticked a message the customer had already seen answered, and on a
     * conversation holding two numbers the reply went to whichever row this
     * module's worker happened to write last.
     *
     * `id` breaks the tie, for rows that share a time to the second.
     *
     * Deliberately not what the agent's screen shows: a thread carries the
     * moment the row was written and nothing reorders it, so with deliveries
     * out of order the last thread in the conversation is not this message.
     * Choosing by Meta's time answers the question both callers actually
     * ask, which is what the customer last sent.
     */
    public static function lastInbound(int $conversationId)
    {
        return static::orderedInbound(static::where('conversation_id', $conversationId))->first();
    }

    /**
     * The message the window of a conversation counts from: the last one that
     * the person the reply goes to sent to one account, in any conversation
     * (#103, #117). Meta keeps one window per business number and customer
     * and knows nothing of conversations. That person is whoever wrote last
     * here, lastInbound(), the same row the recipient comes from
     * (ReplyRecipient, #76), so another person's message in the conversation
     * opens nothing.
     *
     * The same person means the same phone, or the same business-scoped ID on
     * a row with no phone: Meta decides per business number whether a webhook
     * carries the phone (business-scoped-user-ids.md:98, our copy of
     * 2026-11-22), so one of our numbers can know them by the phone and
     * another by the ID alone. The same ID with another phone does not count.
     *
     * With no identity on that last row, as the erasure screen leaves it,
     * there is nobody to look for and the conversation's own rows answer.
     *
     * No null default for the account, on purpose: the window of "any
     * account" is the defect #103 removed.
     */
    public static function lastInboundForWindow(int $conversationId, int $accountId)
    {
        $person = static::lastInbound($conversationId);
        $phone  = $person ? (string) $person->contact_phone : '';
        $bsuid  = $person ? (string) $person->contact_user_id : '';

        // An ID made only of spaces is nobody, as in ReplyRecipient::choose().
        if (trim($bsuid) === '') {
            $bsuid = '';
        }

        if ($phone === '' && $bsuid === '') {
            return static::orderedInbound(static::where('conversation_id', $conversationId))
                ->where('account_id', $accountId)
                ->first();
        }

        // One query per identity. Joined with OR, MySQL uses neither index
        // well and reads tens of thousands of rows on a large table.
        $byPhone = $phone === '' ? null
            : static::orderedInbound(static::where('account_id', $accountId))
                ->where('contact_phone', $phone)
                ->first();

        $byId = $bsuid === '' ? null
            : static::orderedInbound(static::where('account_id', $accountId))
                ->where('contact_user_id', $bsuid)
                ->when($phone !== '', function ($query) {
                    $query->where(function ($noPhone) {
                        $noPhone->whereNull('contact_phone')->orWhere('contact_phone', '');
                    });
                })
                ->first();

        if (!$byPhone || !$byId) {
            return $byPhone ?: $byId;
        }

        // The later of the two, by the same rule and not a second one in PHP.
        return static::orderedInbound(static::whereIn('id', [$byPhone->id, $byId->id]))->first();
    }

    /**
     * The one ordering every last-inbound question shares, so the time and
     * the row, and the recipient and the window, cannot disagree about which
     * message came last. RegressionGuardsTest allows this ordered query here
     * and nowhere else.
     *
     * @param \Illuminate\Database\Eloquent\Builder $rows which rows to look among
     */
    private static function orderedInbound($rows)
    {
        return $rows
            ->where('direction', static::DIRECTION_INBOUND)
            ->orderByDesc(\DB::raw('COALESCE(meta_sent_at, created_at)'))
            ->orderByDesc('id');
    }
}
