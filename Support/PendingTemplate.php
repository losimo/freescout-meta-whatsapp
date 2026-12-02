<?php

namespace Modules\MetaWhatsApp\Support;

use App\Thread;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;

/**
 * Whether a template sent from a conversation is still pending (#86): the one
 * rule the send guard, the banner and the picker share, so the buttons an
 * agent sees can never disagree with what the server will accept.
 *
 * Every template audit thread of the last CEILING seconds is looked at, by
 * the rows the job wrote for it:
 *
 * - definitely failed (it has rows and every one is `failed`): not pending,
 *   so the agent can try again at once;
 * - resolved (at least one row Meta accepted: `sent`, `delivered` or
 *   `read`): pending for SECONDS after the audit thread, as a guard against
 *   a double click;
 * - unresolved (no row, or rows still `sending`): pending until CEILING.
 *   FreeScout's worker runs from cron, so a job often starts more than a
 *   minute late, and a job that has not run yet has no row;
 *   OutboundRecord::abandon() also deletes the row between the retries of a
 *   transient failure, and a send nobody could confirm stays `sending`
 *   because the customer may already have it. Releasing these after 60
 *   seconds let a second agent send while the first job was still queued,
 *   and both went out (MarkoD, point 4 on #86).
 *
 * After CEILING an unresolved template no longer blocks: the queue may be
 * stopped for good, and the agent must be able to act. The banner and the
 * picker then show unconfirmedLine() instead, so the agent checks with the
 * customer before sending another one.
 *
 * A row marked failed because the channel's credentials could not be read
 * (#87) is `failed` like any other.
 */
class PendingTemplate
{
    /** How long after a template Meta accepted another one is refused. */
    const SECONDS = 60;

    /** How long a template Meta has not answered for keeps refusing another one. */
    const CEILING = 600;

    /**
     * The last moment a queued template job may still start sending. A
     * minute before CEILING, so that a send started just in time has had its
     * answer from Meta (the send itself is bounded at 15 seconds in
     * WhatsAppApiClient) before another agent is let through at CEILING. With
     * the deadline at CEILING itself, a job starting at 599 s was still
     * talking to Meta when a second template was allowed at 601 s, and both
     * went out (our review of 3.4.0).
     */
    const JOB_DEADLINE = self::CEILING - 60;

    const STATE_FAILED     = 'failed';
    const STATE_RESOLVED   = 'resolved';
    const STATE_UNRESOLVED = 'unresolved';

    /**
     * The audit thread of the latest template of the conversation that is
     * still pending, or null.
     */
    public static function find(int $conversationId): ?Thread
    {
        $now    = now();
        $recent = self::auditThreads($conversationId)
            ->where('created_at', '>=', $now->copy()->subSeconds(self::CEILING))
            ->get();

        foreach ($recent as $thread) {
            $state = self::state($thread->id);
            if ($state === self::STATE_UNRESOLVED) {
                return $thread;
            }
            if ($state === self::STATE_RESOLVED && $thread->created_at->gte($now->copy()->subSeconds(self::SECONDS))) {
                return $thread;
            }
        }

        return null;
    }

    /**
     * The latest template of the conversation when Meta never answered for
     * it and CEILING has passed, so it no longer blocks but the agent should
     * know before sending another one; or null.
     */
    public static function unconfirmed(int $conversationId): ?Thread
    {
        // A newer template that definitely failed reached nobody, so it must
        // not hide an older one Meta never answered for: the agent would
        // send that one again without knowing it may already have arrived
        // (found by our review of 3.4.0).
        $latest = null;
        foreach (self::auditThreads($conversationId)->get() as $thread) {
            if (self::state($thread->id) !== self::STATE_FAILED) {
                $latest = $thread;
                break;
            }
        }

        if (!$latest || $latest->created_at->gte(now()->subSeconds(self::CEILING))) {
            return null;
        }

        return self::state($latest->id) === self::STATE_UNRESOLVED ? $latest : null;
    }

    /** True while nobody knows whether Meta accepted the template. */
    public static function unresolved(Thread $thread): bool
    {
        return self::state($thread->id) === self::STATE_UNRESOLVED;
    }

    /** When a pending template stops blocking another one. */
    public static function availableAt(Thread $thread): \Carbon\Carbon
    {
        $seconds = self::unresolved($thread) ? self::CEILING : self::SECONDS;

        return $thread->created_at->copy()->addSeconds($seconds);
    }

    /**
     * What the window-state endpoint tells an open page about the pending
     * template, so a page waiting on an unresolved one learns that Meta
     * accepted it without a reload; null when nothing is pending.
     */
    public static function describe(int $conversationId): ?array
    {
        $thread = self::find($conversationId);
        if (!$thread) {
            return null;
        }

        return [
            'available_at' => self::availableAt($thread)->toIso8601String(),
            'unresolved'   => self::unresolved($thread),
        ];
    }

    /**
     * The line shown beside the disabled buttons, in the viewer's time zone
     * and time format, as the core writes a thread's time. Not escaped: the
     * views print it with {{ }}.
     */
    public static function line(Thread $thread): string
    {
        return self::sentenceFor($thread, 'template_pending_line');
    }

    /** The line shown for unconfirmed(). Not escaped, like line(). */
    public static function unconfirmedLine(Thread $thread): string
    {
        return self::sentenceFor($thread, 'template_unconfirmed_line');
    }

    private static function sentenceFor(Thread $thread, string $key): string
    {
        $time   = \App\User::dateFormat($thread->created_at->copy(), 'H:i');
        $sender = $thread->created_by_user_id ? \App\User::find($thread->created_by_user_id) : null;

        if (!$sender) {
            return __('metawhatsapp::metawhatsapp.' . $key . '_no_user', ['time' => $time]);
        }

        return __('metawhatsapp::metawhatsapp.' . $key, ['user' => $sender->getFullName(), 'time' => $time]);
    }

    private static function auditThreads(int $conversationId)
    {
        return Thread::where('conversation_id', $conversationId)
            ->where('body', 'like', '[WhatsApp template]%')
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    private static function state(int $threadId): string
    {
        $statuses = WhatsAppMessage::where('thread_id', $threadId)->pluck('status')->all();

        if (empty($statuses)) {
            return self::STATE_UNRESOLVED;
        }

        $accepted = [WhatsAppMessage::STATUS_SENT, WhatsAppMessage::STATUS_DELIVERED, WhatsAppMessage::STATUS_READ];
        if (array_intersect($statuses, $accepted)) {
            return self::STATE_RESOLVED;
        }

        foreach ($statuses as $status) {
            if ($status !== WhatsAppMessage::STATUS_FAILED) {
                return self::STATE_UNRESOLVED;
            }
        }

        return self::STATE_FAILED;
    }
}
