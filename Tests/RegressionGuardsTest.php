<?php

namespace Modules\MetaWhatsApp\Tests;

use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Models\WhatsAppMessage;
use Modules\MetaWhatsApp\Support\DeliveryFailure;
use Modules\MetaWhatsApp\Support\TemplateParameters;

/**
 * Rules about this module's own source, checked by reading it.
 *
 * Every guard here exists because something was reported from outside, and
 * usually more than once: the same outbound check sat copied in three jobs
 * and was fixed one job at a time (#18, #25, #28, #29), a deprecated
 * curl_close() cost a customer duplicate messages (#69), a note without an
 * author broke the core's print view for a whole conversation (#55). What
 * they have in common is that no behavioural test catches them, because the
 * code they guard is correct until somebody writes a second copy of it
 * somewhere else.
 *
 * They are part of the published suite for that reason. A pull request that
 * adds a cURL call site, another outbound job or a second writer of notes is
 * expected to keep them green, and a guard that fails is not a style
 * complaint: the docblock above it says which report paid for it.
 *
 * Two rules are not here and are not published, because a pull request
 * cannot break either one: Catalan text reaching a log line, which is a list
 * of Catalan words and protects nobody else, and a table of Graph API expiry
 * dates, which goes stale by the calendar and would fail on an installation
 * whose owner changed nothing (#74).
 */
class RegressionGuardsTest extends TestCase
{
    private const JOB_FILES = [
        __DIR__ . '/../Jobs/SendWhatsAppMessage.php',
        __DIR__ . '/../Jobs/SendWhatsAppMedia.php',
        // SendWhatsAppTemplate had fallen off this list once, which is why it
        // kept its duplicated error block until #25.
        __DIR__ . '/../Jobs/SendWhatsAppTemplate.php',
    ];

    /**
     * Every PHP file under the module directory, found by walking the tree
     * and not by listing directories. The working tree and not the zip:
     * local scratch directories are walked too, which is the right way
     * round for a guard about a call that must not be written anywhere.
     *
     * Two guards in this module have already gone blind to a file that was
     * not on a list when somebody wrote it. One read string literals and
     * never looked at SendWhatsAppTemplate. The other lost twenty assertions
     * when T04 moved the failed-send bookkeeping out of the three jobs into
     * Support/OutboundFailure, without a single test turning red, because the
     * text had moved to a file nobody had added to the list. So a guard about
     * a call that could appear anywhere walks the tree instead.
     *
     * Tests are excluded because a guard may legitimately name the thing it
     * forbids, and vendor/ because it is not ours to fix.
     */
    private function allModuleSourceFiles(): array
    {
        $root  = realpath(__DIR__ . '/../');
        $files = [];

        // CATCH_GET_CHILD and not the default: an unreadable directory
        // would otherwise throw UnexpectedValueException and the guard
        // would error instead of reporting. Not hypothetical on this
        // stack, where artisan run as root through docker exec has left
        // directories the test user cannot open three times over.
        $walk = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY,
            \RecursiveIteratorIterator::CATCH_GET_CHILD
        );

        foreach ($walk as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $path = $file->getPathname();
            if (strpos($path, $root . '/Tests/') === 0
                || strpos($path, $root . '/vendor/') === 0
            ) {
                continue;
            }
            $files[] = $path;
        }

        sort($files);

        return $files;
    }

    private function sourceWithoutComments(string $source): string
    {
        $code = '';

        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    continue;
                }
                $code .= $token[1];
                continue;
            }
            $code .= $token;
        }

        return $code;
    }

    /** The source of one method, from its signature to the closing brace. */
    private function methodBody(string $source, string $method): string
    {
        $start = strpos($source, 'function ' . $method . '(');
        $this->assertNotFalse($start, 'method ' . $method . ' not found');
        $end = strpos($source, "\n    }", $start);

        return substr($source, $start, $end ? $end - $start : 400);
    }

    /**
     * Issue #69, reported from a production install running PHP 8.5: five
     * copies of curl_close() in the API client, one per cURL call site.
     *
     * PHP 8.5 deprecates it because a CurlHandle frees itself, and
     * FreeScout turns a deprecation into an ErrorException through
     * HandleExceptions::handleError(), so the call threw. Where it sat is
     * what made it expensive rather than cosmetic: after curl_exec(), so
     * Meta had already accepted the message when the job died. The row
     * that records the send is written after the client returns, so it
     * never existed, and the idempotency check at the top of the job reads
     * exactly that row. Three attempts, up to three messages delivered to
     * the customer, and the agent reading that the reply failed.
     *
     * Nothing needs the call: every handle in this module is a local
     * variable in the function that opened it, freed when that function
     * returns, on PHP 7 as well.
     *
     * Checked against the whole tree and not the client alone, because the
     * reason a sixth call site would be added is the same reason there were
     * five: whoever writes the next cURL call copies an existing one.
     */
    public function test_no_module_code_closes_a_curl_handle_by_hand()
    {
        $offenders = [];

        foreach ($this->allModuleSourceFiles() as $file) {
            // Comments stripped and the parenthesis required, so that a
            // docblock may name the thing it forbids. Counting raw text
            // meant this guard failed on the sentence explaining it.
            $calls = preg_match_all(
                '/curl_close\s*\(/',
                $this->sourceWithoutComments(file_get_contents($file))
            );

            if ($calls > 0) {
                $offenders[] = basename($file) . ' (' . $calls . ')';
            }
        }

        $this->assertSame(
            [],
            $offenders,
            'curl_close() is deprecated since PHP 8.5 and FreeScout raises the'
                . ' deprecation as an ErrorException, which on the send path'
                . ' costs the customer a duplicate message (issue #69). The'
                . ' handle frees itself when the function that opened it'
                . ' returns.'
        );
    }

    private const FAILED_ROW_WAMID = 'wamid.rg131047.';

    /** Accounts the #18 tests committed: this class does not roll back. */
    private $createdAccounts = [];

    /** Last error record before the first account, for tearDown(). */
    private $lastRecordBefore;

    protected function tearDown(): void
    {
        // A failure without a code is account-wide, so record() files it in
        // the error record, and this class does not roll back: an entry left
        // there is counted by the next test that reads the record.
        if ($this->lastRecordBefore !== null) {
            \Spatie\Activitylog\Models\Activity::where('log_name', \Modules\MetaWhatsApp\Support\ErrorRecord::LOG_NAME)
                ->where('id', '>', $this->lastRecordBefore)
                ->delete();
            $this->lastRecordBefore = null;
        }
        // The accounts, their mailboxes and the rows pointing at them go, or
        // another test that asks who else answers on a WABA sees them.
        if ($this->createdAccounts) {
            $ids       = array_column($this->createdAccounts, 'id');
            $mailboxes = array_column($this->createdAccounts, 'mailbox_id');
            WhatsAppMessage::whereIn('account_id', $ids)->delete();
            WhatsAppAccount::whereIn('id', $ids)->delete();
            \App\Mailbox::whereIn('id', $mailboxes)->delete();
            $this->createdAccounts = [];
        }
        parent::tearDown();
    }

    private function guardAccount(): WhatsAppAccount
    {
        if ($this->lastRecordBefore === null) {
            $this->lastRecordBefore = (int) \Spatie\Activitylog\Models\Activity::max('id');
        }
        $account = $this->createTestAccount(['waba_id' => 'rg-waba-' . uniqid()]);
        $this->createdAccounts[] = ['id' => $account->id, 'mailbox_id' => $account->mailbox_id];

        return $account;
    }

    private function failedRow(WhatsAppAccount $account, ?string $code): WhatsAppMessage
    {
        return WhatsAppMessage::create([
            'wamid'           => self::FAILED_ROW_WAMID . $account->id,
            'account_id'      => $account->id,
            'conversation_id' => 4242,
            'contact_phone'   => '+34611222333',
            'direction'       => WhatsAppMessage::DIRECTION_OUTBOUND,
            'status'          => WhatsAppMessage::STATUS_FAILED,
            'error_code'      => $code,
        ]);
    }

    /**
     * Issue #18, then #102. 131047 was logged at warning level, so on an
     * installation running log_level above warning the one line saying why a
     * reply never reached the customer was the line nobody could read. Since
     * #25 the message is built by DeliveryFailure, which is where the level
     * is guaranteed; since #102 a change of code rides on that same line as
     * previous_code instead of a second line at warning, so DeliveryFailure
     * has no warning left at all.
     *
     * These five check what record() logs, not how its source reads: the
     * text search they replace failed on any wording that kept the rule.
     */
    public function test_131047_with_no_previous_code_is_one_error_naming_the_window()
    {
        $account = $this->guardAccount();
        $row     = $this->failedRow($account, null);

        \Log::spy();
        DeliveryFailure::record($account, DeliveryFailure::SOURCE_ASYNC, DeliveryFailure::SUBJECT_MESSAGE, '131047', null, [], $row);

        \Log::shouldHaveReceived('error')->once()->withArgs(function ($message, $context = []) {
            return strpos($message, 'Outside the 24h window (131047)') !== false
                && ($context['error_code'] ?? null) === '131047'
                && !array_key_exists('previous_code', $context);
        });
        \Log::shouldNotHaveReceived('warning');
        $this->assertSame('131047', $row->fresh()->error_code, 'the code was not stored');
    }

    public function test_131047_after_another_code_is_one_error_carrying_the_previous_code()
    {
        $account = $this->guardAccount();
        $row     = $this->failedRow($account, '131026');

        \Log::spy();
        DeliveryFailure::record($account, DeliveryFailure::SOURCE_ASYNC, DeliveryFailure::SUBJECT_MESSAGE, '131047', null, [], $row);

        \Log::shouldHaveReceived('error')->once()->withArgs(function ($message, $context = []) use ($account) {
            return ($context['previous_code'] ?? null) === '131026'
                && ($context['error_code'] ?? null) === '131047'
                && !in_array('+34611222333', $context, true)
                && !in_array(self::FAILED_ROW_WAMID . $account->id, $context, true);
        });
        \Log::shouldNotHaveReceived('warning');
        $this->assertSame('131047', $row->fresh()->error_code, 'the new code was not stored');
    }

    public function test_the_same_code_twice_is_one_error_per_call_and_no_previous_code()
    {
        $account = $this->guardAccount();
        $row     = $this->failedRow($account, '131047');

        \Log::spy();
        DeliveryFailure::record($account, DeliveryFailure::SOURCE_ASYNC, DeliveryFailure::SUBJECT_MESSAGE, '131047', null, [], $row);
        DeliveryFailure::record($account, DeliveryFailure::SOURCE_ASYNC, DeliveryFailure::SUBJECT_MESSAGE, '131047', null, [], $row);

        \Log::shouldHaveReceived('error')->twice()->withArgs(function ($message, $context = []) {
            return ($context['error_code'] ?? null) === '131047'
                && !array_key_exists('previous_code', $context);
        });
        \Log::shouldNotHaveReceived('warning');
    }

    public function test_an_empty_code_after_a_previous_one_keeps_the_stored_code()
    {
        $account = $this->guardAccount();
        $row     = $this->failedRow($account, '131026');

        \Log::spy();
        DeliveryFailure::record($account, DeliveryFailure::SOURCE_ASYNC, DeliveryFailure::SUBJECT_MESSAGE, '', null, [], $row);

        \Log::shouldHaveReceived('error')->once()->withArgs(function ($message, $context = []) {
            return !array_key_exists('previous_code', $context);
        });
        \Log::shouldNotHaveReceived('warning');
        $this->assertSame('131026', $row->fresh()->error_code, 'an empty code erased the stored one');
    }

    public function test_a_send_job_failure_without_a_row_is_one_error_and_no_warning()
    {
        $account = $this->guardAccount();

        \Log::spy();
        DeliveryFailure::record($account, DeliveryFailure::SOURCE_SYNC, DeliveryFailure::SUBJECT_MESSAGE, '131047', 'Re-engagement message', ['thread_id' => null]);

        \Log::shouldHaveReceived('error')->once()->withArgs(function ($message, $context = []) {
            return strpos($message, 'Outside the 24h window (131047)') !== false
                && !array_key_exists('previous_code', $context);
        });
        \Log::shouldNotHaveReceived('warning');
    }

    /**
     * Issue #25: no job may grow its own copy of the error handling again,
     * which is how the two paths diverged in the first place.
     */
    public function test_every_outbound_job_delegates_its_failures_to_delivery_failure()
    {
        foreach (self::JOB_FILES as $file) {
            $source = file_get_contents($file);

            $this->assertStringContainsString(
                'DeliveryFailure::record(',
                $source,
                basename($file) . ': has stopped delegating failures to DeliveryFailure (issue #25)'
            );

            $this->assertStringNotContainsString(
                "Log::warning('[MetaWhatsApp] Outside the 24h window (131047)",
                $source,
                basename($file) . ': has put 131047 back at warning level (regression of issue #18)'
            );

            $this->assertDoesNotMatchRegularExpression(
                "/Log::error\(\s*'\[MetaWhatsApp\] (Outside the 24h window \(131047\)|Meta semantic error)/",
                $source,
                basename($file) . ': has grown its own failure message again instead of delegating it (issue #25)'
            );
        }
    }

    /**
     * Issues #28 and #29, and the lesson behind them. The active-account
     * check sat copied in all three jobs, each with its own silent return.
     * One copy was fixed (templates, #28) and the other two were left as
     * they were, which the reporter noticed from outside without reading the
     * code at all (#29).
     *
     * This guard is that habit turned into a test. It does not depend on
     * anyone remembering to read the sibling files: it fails on its own when
     * a job grows its own copy again.
     */
    public function test_every_outbound_job_delegates_the_account_check()
    {
        foreach (self::JOB_FILES as $file) {
            $source = file_get_contents($file);

            $this->assertStringContainsString(
                'OutboundGuard::accountForSending(',
                $source,
                basename($file) . ': has stopped delegating the active-account check (issues #28/#29)'
            );

            $this->assertDoesNotMatchRegularExpression(
                '/if \(!\$account \|\| !\$account->is_active\)/',
                $source,
                basename($file) . ': has grown its own account check again instead of delegating it (issues #28/#29)'
            );
        }
    }

    /**
     * The same lesson as issues #28/#29, for the erasure guard: the check
     * lives in OutboundGuard and the jobs delegate to it. A job that
     * grows its own copy is how the same bug got reported four times.
     */
    public function test_every_outbound_job_delegates_the_contact_route_check()
    {
        foreach (self::JOB_FILES as $file) {
            // Comments stripped: a search over the raw text would accept the
            // call commented out, and commenting it out to debug something and
            // forgetting it there is the likeliest way the delegation goes.
            $code = $this->sourceWithoutComments(file_get_contents($file));

            $this->assertStringContainsString(
                'OutboundGuard::stillHoldsPhone(',
                $code,
                basename($file) . ': has stopped delegating the contact-route check (right of erasure)'
            );

            $this->assertDoesNotMatchRegularExpression(
                '/CustomerChannel::where\(/',
                $code,
                basename($file) . ': has grown its own copy of the contact lookup instead of delegating it'
            );
        }
    }

    /**
     * Two places in each job can hide the same erasure bug, both reached
     * without ever calling stillHoldsPhone(): the inactive-account branch
     * in handle(), which returns before it; and failed(), the callback the
     * worker invokes after the final retry, which does its own idempotency
     * check and calls recordFailure() directly. Either one writes the
     * phone straight back into a failed-thread-N row.
     * refuseIfUnreachable() closes both, so this guard counts two calls
     * per file rather than just checking the string is present once,
     * since the first call site alone would already satisfy a plain
     * "contains" check and hide a second one quietly going missing.
     *
     * The same two call sites also cover the channel being deleted while
     * a job waits (Support\ChannelTeardown), which is the other way the
     * same row used to be written back.
     */
    public function test_the_contact_route_check_is_delegated_in_the_inactive_branch_and_in_failed()
    {
        foreach (self::JOB_FILES as $file) {
            $code = $this->sourceWithoutComments(file_get_contents($file));

            $this->assertEquals(
                2,
                substr_count($code, 'OutboundGuard::refuseIfUnreachable('),
                basename($file) . ': stopped delegating the contact-route check in the inactive-account branch and/or in failed()'
            );
        }
    }

    /**
     * #103, point 1: a queued send goes out only from the account of the
     * mailbox the conversation is in now. The comparison lives in
     * OutboundGuard::refuseIfAccountChanged() and each job asks it once; a
     * job that grows its own copy, or reads the mailbox's account itself, is
     * the #18/#25/#28/#29 shape again, where fixing one job left the others.
     */
    public function test_every_outbound_job_delegates_the_mailbox_account_check()
    {
        foreach (self::JOB_FILES as $file) {
            $code = $this->sourceWithoutComments(file_get_contents($file));

            $this->assertSame(
                1,
                substr_count($code, 'OutboundGuard::refuseIfAccountChanged('),
                basename($file) . ': does not ask OutboundGuard::refuseIfAccountChanged() exactly once (#103)'
            );

            $this->assertDoesNotMatchRegularExpression(
                '/ConversationAccount::|mailbox_id/',
                $code,
                basename($file) . ': compares the mailbox\'s account itself instead of delegating it (#103)'
            );
        }
    }

    /**
     * Issue #30: the account form created the mailbox and then called
     * createPublicFolders() itself, unaware that the core MailboxObserver
     * already runs it on the `created` model event, so every mailbox the
     * module created carried two of each public folder.
     *
     * The mistake is not specific to that one call: any core method the
     * observer already runs would do the same, so all three are guarded.
     */
    public function test_the_module_never_creates_folders_core_already_creates()
    {
        $owned = [
            'createPublicFolders(',
            'createAdminPersonalFolders(',
            'syncPersonalFolders(',
        ];

        $files = array_merge(
            glob(__DIR__ . '/../Http/Controllers/*.php') ?: [],
            glob(__DIR__ . '/../Jobs/*.php') ?: [],
            glob(__DIR__ . '/../Console/*.php') ?: []
        );

        foreach ($files as $file) {
            // Comments are stripped: the fix left one behind that names the
            // very methods being looked for, and a guard that trips on its
            // own explanation is worse than no guard.
            $source = $this->sourceWithoutComments(file_get_contents($file));

            foreach ($owned as $call) {
                // assertFalse rather than assertStringNotContainsString: the
                // latter prints the whole file on failure and buries the name
                // of the offending call.
                $this->assertFalse(
                    strpos($source, $call) !== false,
                    basename($file) . ': calls ' . $call . ') again after saving the mailbox;'
                        . ' the core MailboxObserver already does it and the folders end up duplicated (issue #30)'
                );
            }
        }
    }

    /**
     * Issue #18 again, one level up. The 131047 fix moved a single call from
     * warning to error, and every sibling that also refuses to send something
     * stayed at warning: the media window check, the missing attachment, the
     * template that was never configured, the reply with no recipient phone,
     * and an inbound message dropped for having neither phone nor BSUID.
     *
     * The rule: when the module decides that a message a human expected to
     * travel is not going to travel, that is an error. Installations that set
     * log_level above warning are exactly the ones that need to see it.
     *
     * The routing mismatch in ProcessInboundWebhook is deliberately not on
     * this list. It drops a change addressed to a phone number that is not
     * ours, which is the correct thing to do and not a lost message.
     */
    public function test_refusing_to_deliver_is_logged_as_error()
    {
        $mustBeError = [
            __DIR__ . '/../Jobs/SendWhatsAppMedia.php'                 => [
                'Outside the 24h window: media not sent',
                'SendWhatsAppMedia: attachment missing or not linked to thread',
            ],
            __DIR__ . '/../Jobs/SendWhatsAppTemplate.php'              => [
                'Template not configured for the account',
            ],
            __DIR__ . '/../Providers/MetaWhatsAppServiceProvider.php'  => [
                'Reply without recipient phone, not sent',
            ],
            __DIR__ . '/../Jobs/ProcessInboundWebhook.php'             => [
                'Sender without valid phone or user_id, discarded',
            ],
        ];

        foreach ($mustBeError as $file => $messages) {
            $source = file_get_contents($file);

            foreach ($messages as $message) {
                $this->assertStringContainsString(
                    $message,
                    $source,
                    basename($file) . ': the message "' . $message . '" is gone;'
                        . ' update this guard rather than deleting it (issue #18)'
                );

                $this->assertMatchesRegularExpression(
                    '/Log::error\(\s*\'\\[MetaWhatsApp\\] ' . preg_quote($message, '/') . '/',
                    $source,
                    basename($file) . ': "' . $message . '" is not logged at error level;'
                        . ' a refusal to deliver must survive log_level above warning (issue #18)'
                );
            }
        }
    }

    /**
     * Class-level companion to the list above: any future outbound refusal
     * that says "not sent" has to be an error too, without anyone having to
     * remember to extend the list.
     */
    public function test_no_outbound_refusal_stays_at_warning()
    {
        $files = array_merge(
            glob(__DIR__ . '/../Jobs/*.php') ?: [],
            glob(__DIR__ . '/../Support/*.php') ?: [],
            glob(__DIR__ . '/../Providers/*.php') ?: [],
            glob(__DIR__ . '/../Http/Controllers/*.php') ?: []
        );

        foreach ($files as $file) {
            preg_match_all(
                "/Log::warning\(\s*'((?:[^'\\\\]|\\\\.)*)'/",
                file_get_contents($file),
                $matches
            );

            foreach ($matches[1] as $literal) {
                $this->assertFalse(
                    stripos($literal, 'not sent') !== false,
                    basename($file) . ': "' . $literal . '" refuses to deliver but logs at warning;'
                        . ' use Log::error so it survives log_level above warning (issue #18)'
                );
            }
        }
    }

    /**
     * The status API is the third thing this module has had to centralise,
     * after error handling (#25) and the account check (#28/#29). Calling
     * hasStatus() straight from a job would fatal on a core older than
     * 1.8.234, and FreeScout does not check a community module's declared
     * minimum, so nothing else would stop it.
     */
    public function test_status_checks_go_through_core_compat()
    {
        $files = array_merge(
            glob(__DIR__ . '/../Jobs/*.php') ?: [],
            glob(__DIR__ . '/../Http/Controllers/*.php') ?: [],
            glob(__DIR__ . '/../Providers/*.php') ?: []
        );

        foreach ($files as $file) {
            $source = $this->sourceWithoutComments(file_get_contents($file));

            $this->assertFalse(
                strpos($source, '->hasStatus(') !== false,
                basename($file) . ': calls hasStatus() directly. It only exists from FreeScout'
                    . ' 1.8.234 and would fatal on anything older; go through CoreCompat instead'
            );
        }
    }

    /**
     * Every place this module writes threads.user_id must mirror the
     * conversation's assignee, which is what the core does on a published
     * thread (ConversationsController line 1117, and Thread::create's own
     * fallback). Writing an agent or the auth user there names the wrong
     * person in the thread group label, and makes the next thread look like
     * an assignment change to Subscription::usersToNotify().
     *
     * This guard exists because the #43 fix reached two of the three writers
     * and review found the third. The module has paid for this exact shape of
     * mistake before: the same outbound guard bug was reported four times
     * (#18, #25, #28, #29) because each file carried its own copy.
     *
     * Comments are stripped first: this very file documents the correct value
     * in prose, and a raw text search would accept a writer that only talks
     * about it.
     */
    public function test_no_thread_writer_sets_another_user_id()
    {
        $files = array_merge(
            glob(__DIR__ . '/../Support/*.php'),
            glob(__DIR__ . '/../Jobs/*.php'),
            glob(__DIR__ . '/../Http/Controllers/*.php'),
            glob(__DIR__ . '/../Providers/*.php')
        );
        $this->assertNotEmpty($files);

        $offenders = [];
        foreach ($files as $file) {
            $code = $this->sourceWithoutComments(file_get_contents($file));
            if (preg_match_all('/->user_id\s*=\s*([^;]+);/', $code, $m)) {
                foreach ($m[1] as $value) {
                    $value = trim($value);
                    if (strpos($value, '$conversation->user_id') === false) {
                        $offenders[] = basename($file) . ': ' . $value;
                    }
                }
            }
        }

        $this->assertSame(
            [],
            $offenders,
            "a thread's user_id is the conversation's assignee, nothing else: " . implode(' | ', $offenders)
        );
    }

    /**
     * #103, point 1: Meta counts the window per business number, so every
     * window question carries the sending account and none can be asked
     * without it. A null default would let the next caller forget it and
     * get the last inbound of any account, which is the defect itself.
     */
    public function test_no_window_question_can_be_asked_without_an_account()
    {
        $expected = [
            'windowExpired'              => WhatsAppAccount::class,
            'realWindowRemainingMinutes' => WhatsAppAccount::class,
            'lastInboundAt'              => 'int',
            'lastInboundForWindow'       => 'int',
        ];

        foreach ($expected as $method => $type) {
            $params = (new \ReflectionMethod(WhatsAppMessage::class, $method))->getParameters();

            $this->assertCount(2, $params, $method . '() must take the conversation and the account');
            $this->assertFalse(
                $params[1]->isOptional(),
                $method . '() lets the account be left out, so a caller can count the window of every account'
            );
            $this->assertFalse($params[1]->allowsNull(), $method . '() accepts a null account');
            $this->assertSame(
                $type,
                $params[1]->hasType() ? $params[1]->getType()->getName() : null,
                $method . '() takes the account as the wrong type'
            );
        }

        $model = file_get_contents(__DIR__ . '/../Models/WhatsAppMessage.php');
        foreach (['windowExpired', 'realWindowRemainingMinutes'] as $clock) {
            $this->assertStringContainsString(
                'lastInboundAt($conversationId, $account->id)',
                $this->methodBody($model, $clock),
                $clock . '() must count the last inbound of the account it was given'
            );
        }
    }

    /**
     * T10. Both window clocks used to read created_at, the moment this
     * module's worker wrote the row, so any delay between Meta and the row
     * made the module believe the window was more open than it was. They now
     * read WhatsAppMessage::lastInboundAt(), which prefers the time Meta
     * sent.
     *
     * The guard looks for a new clock rather than for the old expression:
     * what must not come back is production code asking the messages table
     * for the newest inbound row by created_at in order to decide a window.
     * One source, so the banner the agent reads and the guard that refuses a
     * template cannot disagree about when the customer last wrote.
     */
    public function test_the_window_clocks_read_metas_own_time()
    {
        $model = file_get_contents(__DIR__ . '/../Models/WhatsAppMessage.php');

        $this->assertStringContainsString(
            "COALESCE(meta_sent_at, created_at)",
            $model,
            'lastInboundAt() must prefer the time Meta sent and fall back to created_at'
        );

        foreach (['windowExpired', 'realWindowRemainingMinutes'] as $clock) {
            $body = $this->methodBody($model, $clock);
            $this->assertStringContainsString(
                'lastInboundAt(',
                $body,
                $clock . '() must take the last inbound time from lastInboundAt()'
            );
            $this->assertStringNotContainsString(
                "max('created_at')",
                $body,
                $clock . '() is back to counting from when our worker wrote the row'
            );
        }

        // And nowhere else in production code.
        $files = array_merge(
            glob(__DIR__ . '/../Jobs/*.php') ?: [],
            glob(__DIR__ . '/../Support/*.php') ?: [],
            glob(__DIR__ . '/../Http/Controllers/*.php') ?: [],
            glob(__DIR__ . '/../Providers/*.php') ?: []
        );

        foreach ($files as $file) {
            $source = file_get_contents($file);
            if (strpos($source, 'DIRECTION_INBOUND') === false) {
                continue;
            }
            $this->assertStringNotContainsString(
                "max('created_at')",
                $source,
                basename($file) . ' computes a window from created_at instead of asking the model'
            );
        }
    }

    /**
     * T04 asked for a failed send to bring the conversation back into view,
     * and the logic for that lived inside ProcessInboundWebhook as a
     * protected method, out of reach of the outbound jobs. Copying it into
     * each of them is exactly the pattern that produced #28 and #29: three
     * copies of one guard, fixed one at a time, reported four times over. It
     * now lives in Support/ConversationReopen, and this guard fails if a job
     * grows its own copy again.
     *
     * **It used to look for `setStatus(` alone**, which is one of the two
     * ways to do it and the one the module prefers. A job writing
     * `$conversation->status` directly passed underneath, and that is
     * precisely the variant ConversationReopen's own docblock singles out as
     * the wrong way, because it leaves the core's folder counters out of
     * step. Found by the mutation pass of the 3.0.0 review: the guard warned
     * about one thing and watched another.
     *
     * One direct write is allowed, in ProcessInboundWebhook and nowhere
     * else: a customer's message reopens their conversation, and the shape
     * for that is the core's own FetchEmails pattern, through the
     * `conversation.status_changing` filter and followed by updateFolder().
     * Its shape is pinned here too, so it cannot quietly become a plain
     * assignment.
     */
    public function test_no_job_decides_on_its_own_when_to_reopen_a_conversation()
    {
        $inbound = __DIR__ . '/../Jobs/ProcessInboundWebhook.php';
        $files   = array_merge(self::JOB_FILES, [$inbound]);

        foreach ($files as $file) {
            $source = $this->sourceWithoutComments(file_get_contents($file));

            $this->assertStringNotContainsString(
                'setStatus(',
                $source,
                basename($file) . ': a job is setting the conversation status itself '
                    . 'instead of going through ConversationReopen (T04, and the #28/#29 pattern)'
            );

            // Every assignment to a ->status property, sorted by what it is
            // written on. A thread carries the conversation's status as a
            // column of its own and a module message row carries a delivery
            // status, which the rank guard below owns; anything else is a
            // conversation and belongs to ConversationReopen. Unknown names
            // count as conversations on purpose, so a new one has to be
            // looked at rather than assumed harmless.
            preg_match_all('/\$(\w+)->status\s*=[^=]/', $source, $matches);

            $onConversations = array_values(array_filter(
                $matches[1],
                function ($variable) {
                    return !preg_match('/thread|note|record/i', $variable);
                }
            ));

            $allowed = $file === $inbound ? 1 : 0;

            $this->assertCount(
                $allowed,
                $onConversations,
                basename($file) . ': writes a conversation status directly ($'
                    . implode(', $', $onConversations) . '), which is the variant that'
                    . ' leaves the core folder counters out of step and the one'
                    . " ConversationReopen exists to own (T04, and the #28/#29 pattern)"
            );
        }

        $inboundCode = preg_replace('/\s+/', ' ', $this->sourceWithoutComments(file_get_contents($inbound)));

        $this->assertStringContainsString(
            "\$conversation->status = \Eventy::filter( 'conversation.status_changing',",
            $inboundCode,
            'the one allowed status write is no longer the core FetchEmails pattern, so a'
                . ' custom status added by another module is overwritten instead of resolved'
        );

        $this->assertStringContainsString(
            'ConversationReopen::afterFailure(',
            file_get_contents($inbound),
            'the delivery-failure note no longer reopens the conversation (issue #19)'
        );
    }

    /**
     * T11. The delivery status on a module message row may only be written
     * through InboundStatusRank, which is what keeps a late `delivered` from
     * undoing a `failed` and turning a breakage into a message counted as
     * billable by ServiceUsage::sentThisMonth().
     *
     * Globbed rather than listed, because a hand-written list does not know
     * about the files that do not exist yet. That is not a hypothetical here:
     * the list above this one left SendWhatsAppTemplate out and it kept a
     * duplicated error block until #25.
     */
    public function test_no_job_writes_a_delivery_status_without_the_rank()
    {
        $files = glob(__DIR__ . '/../Jobs/*.php');
        $this->assertNotEmpty($files, 'the jobs directory moved');

        $guarded = 0;

        foreach ($files as $file) {
            $source = $this->sourceWithoutComments(file_get_contents($file));
            $code   = preg_replace('/\s+/', ' ', $source);

            if (strpos($code, '$record->status =') === false) {
                continue;
            }

            $guarded++;

            $this->assertEquals(
                1,
                substr_count($code, '$record->status ='),
                basename($file) . ': writes a delivery status in more than one place, which is'
                    . ' the shape that produced the same bug four times (#18, #25, #28, #29)'
            );

            $this->assertStringContainsString(
                'if (InboundStatusRank::outranks($mapped, $record->status)) { $record->status = $mapped; }',
                $code,
                basename($file) . ': assigns a delivery status outside the rank, so an out of'
                    . ' order or late status can walk the row backwards again (T11)'
            );

            $this->assertStringContainsString(
                'InboundStatusRank::isTerminal($record->status)',
                $code,
                basename($file) . ': no longer treats a failure as terminal, so a late status'
                    . ' can take a breakage off the health panel and have it billed (T11)'
            );
        }

        $this->assertEquals(
            1,
            $guarded,
            'exactly one job is expected to write delivery statuses; if that changed, the rule did too'
        );
    }

    /**
     * The three outbound jobs each wrote their own failed row, differing only
     * in the synthetic wamid and the attachment, and T04 had to add a note
     * and a reopening to every one of those paths. That is the shape that
     * produced #28 and #29. Support/OutboundFailure owns it now, and a job
     * that writes such a row again would be a job whose failures are silent
     * once more.
     */
    public function test_no_job_writes_its_own_failed_row()
    {
        foreach (self::JOB_FILES as $file) {
            $source = $this->sourceWithoutComments(file_get_contents($file));

            $this->assertStringNotContainsString(
                "'failed-thread-'",
                $source,
                basename($file) . ': writes its own failed row instead of going through'
                    . ' OutboundFailure, so its note and its reopening are its own again (T04)'
            );

            $this->assertStringContainsString(
                'OutboundFailure::record(',
                $source,
                basename($file) . ': has stopped delegating failed sends to OutboundFailure (T04)'
            );
        }
    }

    /**
     * The other half of #77: every send job writes its row before the call
     * and settles it through OutboundRecord, so no job goes back to writing
     * its row after Meta's answer, which is what let a throw in between, or a
     * killed worker, send a customer the same message again (#69, #74).
     */
    public function test_every_send_job_writes_its_row_before_the_call()
    {
        foreach (self::JOB_FILES as $file) {
            $code = $this->sourceWithoutComments(file_get_contents($file));
            $name = basename($file);

            foreach (['OutboundRecord::begin(', 'OutboundRecord::sent(', 'OutboundRecord::unconfirmed(', 'OutboundRecord::abandon('] as $call) {
                $this->assertStringContainsString($call, $code, $name . ': does not go through ' . $call . ' (#77)');
            }
            $this->assertStringNotContainsString(
                'WhatsAppMessage::create(',
                $code,
                $name . ': writes an outbound row of its own, after the call instead of before it (#77)'
            );
            preg_match('/->send(Text|Template|Media)\(/', $code, $call, PREG_OFFSET_CAPTURE);
            $this->assertNotEmpty($call, $name . ': no call to Meta found, so this check checked nothing');
            $this->assertTrue(
                strpos($code, 'OutboundRecord::begin(') < $call[0][1],
                $name . ': calls Meta before its row exists (#77)'
            );
        }
    }

    /**
     * One place asks whether a reply, or one of its files, already has its
     * outbound row (#77). It was written out ten times, in the three send jobs
     * and in the reply hook, and #77 changes what that row means; a reader
     * left behind would decide on the old meaning. The guard looks for the
     * shape all ten had: a query on `thread_id` and the outbound direction
     * ending in exists(), anywhere but Support/OutboundRecord.php.
     */
    public function test_one_place_asks_whether_a_reply_already_has_its_row()
    {
        $offenders = [];

        foreach ($this->allModuleSourceFiles() as $file) {
            if (basename($file) === 'OutboundRecord.php') {
                continue;
            }
            $code = $this->sourceWithoutComments(file_get_contents($file));

            if (preg_match("/where\\(\\s*'thread_id'[^;]*DIRECTION_OUTBOUND[^;]*->exists\\(\\)/s", $code)) {
                $offenders[] = basename($file);
            }
        }

        $this->assertSame(
            [],
            $offenders,
            'asks on its own whether a reply already has its outbound row, instead of OutboundRecord (#77)'
        );
    }

    /**
     * And one rule for which inbound message is the last one.
     *
     * There were three, each defensible alone: the window clock read Meta's
     * own time, the read receipt ordered by `created_at` and the reply's
     * recipient by `id`. They agree while messages arrive in the order they
     * were sent, and Meta breaks that for free, because a delivery it could
     * not make is retried for up to seven days and lands after one that
     * never failed. The disagreement was invisible: a tick on the wrong
     * message, and a reply to the wrong number of a customer who has two.
     *
     * The guard objects to a production file choosing that message itself
     * instead of asking WhatsAppMessage::lastInbound(). It looks for a
     * filter on `direction` that is about one conversation and is ordered,
     * which is the shape all three had.
     *
     * The health panel is deliberately not caught: it orders inbound rows of
     * an account to say when the channel last received anything, which is a
     * different question and is shown as the row's own created_at.
     */
    public function test_one_rule_decides_which_inbound_message_is_the_last()
    {
        // Models/ too since 3.9.0 (#103): the window asks for the last
        // inbound of one account and the recipient for the last of any, and
        // both must come from the one ordered query in the model, so the
        // shared helper is the only place allowed to write it.
        $files = array_merge(
            glob(__DIR__ . '/../Jobs/*.php') ?: [],
            glob(__DIR__ . '/../Support/*.php') ?: [],
            glob(__DIR__ . '/../Http/Controllers/*.php') ?: [],
            glob(__DIR__ . '/../Providers/*.php') ?: [],
            glob(__DIR__ . '/../Models/*.php') ?: []
        );

        $seen = 0;
        foreach ($files as $file) {
            $source = file_get_contents($file);
            if (basename($file) === 'WhatsAppMessage.php') {
                $helper = $this->methodBody($source, 'orderedInbound');
                $this->assertStringContainsString(
                    "COALESCE(meta_sent_at, created_at)",
                    $helper,
                    'the shared helper no longer holds the ordering both last-inbound methods rely on'
                );
                $source = str_replace($helper, '', $source);
            }
            $offset = 0;

            while (($at = strpos($source, "where('direction'", $offset)) !== false) {
                $offset = $at + 1;
                $seen++;

                $before = substr($source, max(0, $at - 300), min(300, $at));
                $after  = substr($source, $at, 300);

                if (strpos($after, 'DIRECTION_INBOUND') === false) {
                    continue;
                }
                if (strpos($before, 'conversation_id') === false) {
                    continue;
                }

                foreach (['orderBy', 'latest('] as $ordering) {
                    $this->assertStringNotContainsString(
                        $ordering,
                        $after,
                        basename($file) . ' decides on its own which inbound message of a conversation is'
                            . ' the last one; ask WhatsAppMessage::lastInbound() so the tick, the recipient'
                            . ' and the window cannot disagree'
                    );
                }
            }
        }

        $this->assertGreaterThan(
            0,
            $seen,
            'no filter on direction was found in production code at all, so this guard is checking nothing'
        );
    }

    /**
     * One writer for the notes this module leaves on conversations.
     *
     * There were four, with ten fields each, and three of those fields carry
     * things we only know because they were reported: a note with no
     * `created_by_user_id` makes the core's print view fail on the whole
     * conversation (#55), the same column is what draws the note's face and
     * decides the name (#43), and `user_id` is the conversation's assignee
     * rather than the author. A fifth writer would have had to learn all of
     * that again, and the way we would have found out is a print view dying
     * in somebody's installation.
     *
     * The template audit thread in the controller is not caught and is not
     * missed: it is a TYPE_MESSAGE thread, a record of an outbound send
     * rather than a note, with its own reasons written beside it.
     */
    public function test_one_place_writes_the_notes()
    {
        $files = array_merge(
            glob(__DIR__ . '/../Jobs/*.php') ?: [],
            glob(__DIR__ . '/../Support/*.php') ?: [],
            glob(__DIR__ . '/../Http/Controllers/*.php') ?: [],
            glob(__DIR__ . '/../Providers/*.php') ?: []
        );

        $writers = [];
        foreach ($files as $file) {
            $source = file_get_contents($file);
            if (preg_match('/->type\s*=\s*[^;]*Thread::TYPE_NOTE/', $source)) {
                $writers[] = basename($file);
            }
        }

        $this->assertEquals(
            ['ConversationNote.php'],
            $writers,
            'a note is being built somewhere other than ConversationNote, which is how the author that'
                . ' the core print view needs (#55) gets forgotten'
        );
    }

    /**
     * Issue #64. One place decides when agent notifications are flushed, and
     * every job goes through it.
     *
     * Registering a subscription event only appends to a static buffer, and
     * core empties that buffer in two places that never run in a queue worker
     * (the TerminateHandler middleware and the FetchEmails command), which is
     * what #46 was. So a job that writes a note has to flush it itself, and a
     * job that forgets looks correct while notifying nobody: there is no
     * error, no log line and no failing request, which is why this is a guard
     * and not a review item.
     *
     * The rule is the same one the extraction exists for. The flush cannot
     * live on the last line of handle(), because the outbound jobs return
     * early on eight or nine paths that have just written a note, and it
     * cannot be copied per job, which is how the same defect got reported
     * four times (#18, #25, #28, #29).
     *
     * failed() needs it exactly when it can reach a note, and what it reaches
     * it through is OutboundFailure::record(). A job holding that call needs
     * two wrappers, one per entry point; a job without it needs one.
     *
     * The files are globbed and not listed, because JOB_FILES was a list once
     * and SendWhatsAppTemplate fell off it, which is the whole story of #25.
     */
    public function test_every_job_flushes_agent_notifications_through_one_place()
    {
        $jobs = glob(__DIR__ . '/../Jobs/*.php') ?: [];

        $this->assertGreaterThanOrEqual(4, count($jobs), 'the jobs were not found, so this guard checked nothing');

        foreach ($jobs as $file) {
            $code = $this->sourceWithoutComments(file_get_contents($file));
            $name = basename($file);

            $entryPoints = substr_count($code, 'public function handle()');
            if (strpos($code, 'OutboundFailure::record(') !== false) {
                // failed() writes a note on this job, so it is wrapped too.
                $entryPoints += substr_count($code, 'public function failed(');
            }

            $this->assertEquals(
                $entryPoints,
                substr_count($code, 'AgentNotifications::around('),
                $name . ': an entry point that can write a note is not wrapped in'
                    . ' AgentNotifications::around(), so the notification dies in the worker memory'
                    . ' and nothing says so (#46, #64)'
            );

            $this->assertStringNotContainsString(
                'Subscription::processEvents(',
                $code,
                $name . ': flushes the notification buffer on its own. That is the copy per job'
                    . ' that #18, #25, #28 and #29 were made of; it belongs in AgentNotifications'
            );

            $this->assertStringNotContainsString(
                'Subscription::registerEvent(',
                $code,
                $name . ': registers a notification event on its own, so which user is left out of'
                    . ' it (app/Subscription.php:373) is decided in two places instead of one'
            );
        }
    }

    /**
     * And the same rule outside Jobs/, which is where the first version of
     * the #64 fix left a hole.
     *
     * The guard above globs Jobs/ because that is where the flush was
     * needed, and the provider's reply hook is not a job: it is hooked on
     * `chat_conversation.send_reply`, which the core fires through
     * Helper::backgroundAction() (app/Listeners/SendReplyToCustomer.php:89),
     * which dispatches App\Jobs\TriggerAction onto the queue. So it runs in
     * a worker, writes the commonest refusal note of all, and had no flush.
     *
     * The rule is about reach and not about being a job: a file that can
     * reach a note and has an entry point of its own has to wrap it. The
     * writers in Support/ are the exception because they have no entry
     * point: something in this list always calls them.
     */
    public function test_every_place_that_can_write_a_note_sits_inside_a_flush()
    {
        $reachesANote = [
            'ConversationNote::write(',
            'OutboundGuard::noteRefusal(',
            'OutboundFailure::record(',
            'OutboundRecord::unconfirmed(',
            'OutboundRecord::noteIfUnconfirmed(',
        ];

        $writersWithNoEntryPoint = [
            'ConversationNote.php',
            'OutboundGuard.php',
            'OutboundFailure.php',
            'OutboundRecord.php',
        ];

        $files = array_merge(
            glob(__DIR__ . '/../Jobs/*.php') ?: [],
            glob(__DIR__ . '/../Support/*.php') ?: [],
            glob(__DIR__ . '/../Providers/*.php') ?: [],
            glob(__DIR__ . '/../Http/Controllers/*.php') ?: [],
            glob(__DIR__ . '/../Console/*.php') ?: []
        );

        $this->assertGreaterThanOrEqual(10, count($files), 'the module files were not found, so this guard checked nothing');

        $checked = 0;
        foreach ($files as $file) {
            $code = $this->sourceWithoutComments(file_get_contents($file));
            $name = basename($file);

            $reaches = false;
            foreach ($reachesANote as $call) {
                if (strpos($code, $call) !== false) {
                    $reaches = true;
                    break;
                }
            }

            if (!$reaches || in_array($name, $writersWithNoEntryPoint, true)) {
                continue;
            }

            $checked++;
            $this->assertStringContainsString(
                'AgentNotifications::around(',
                $code,
                $name . ': can write a note and nothing flushes it, so the note notifies nobody and the'
                    . ' event waits in a static buffer for the next job of ours on that worker (#64)'
            );
        }

        $this->assertGreaterThanOrEqual(
            4,
            $checked,
            'fewer files reach a note than when this guard was written, so it may be looking for the wrong calls'
        );
    }

    /**
     * And the other half of "one place": nothing else in the module flushes
     * or registers either.
     *
     * A flush from inside a transaction would dispatch notifications for work
     * that can still roll back, and a second registration site would decide
     * on its own who is excluded from the notification.
     */
    public function test_only_agent_notifications_touches_the_subscription_buffer()
    {
        $files = array_merge(
            glob(__DIR__ . '/../Jobs/*.php') ?: [],
            glob(__DIR__ . '/../Support/*.php') ?: [],
            glob(__DIR__ . '/../Http/Controllers/*.php') ?: [],
            glob(__DIR__ . '/../Providers/*.php') ?: [],
            glob(__DIR__ . '/../Console/*.php') ?: []
        );

        $this->assertGreaterThanOrEqual(10, count($files), 'the module files were not found, so this guard checked nothing');

        $touching = [];
        foreach ($files as $file) {
            $code = $this->sourceWithoutComments(file_get_contents($file));
            if (strpos($code, 'Subscription::processEvents(') !== false
                || strpos($code, 'Subscription::registerEvent(') !== false
            ) {
                $touching[] = basename($file);
            }
        }

        $this->assertEquals(
            ['AgentNotifications.php'],
            $touching,
            'the subscription buffer is being flushed or written from somewhere other than'
                . ' AgentNotifications, where the transaction discipline and the exclusion rule live'
        );
    }

    /**
     * The module card is the only place in the whole core that reads
     * module.json's "img": ModulesController builds it with
     * $module->get('img') and, up to FreeScout 1.8.253, module_card.blade.php
     * drops it into src="" without resolving it. That is why the value has to
     * be a data URI and not a path: there a root-relative path would break
     * every install living in a subfolder. From 1.8.254 the card runs a
     * root-relative path through asset(), but the floor is still 1.8.234.
     *
     * The cost of that is two copies of the same artwork, and the readable
     * one is Public/img/icon.svg. This guard fails when they drift.
     *
     * It also fails when the Font Awesome credit is dropped from the file.
     * The glyph is CC BY 4.0, so naming the author, the licence and the fact
     * that we recoloured it are licence conditions, not decoration: losing
     * them in a minify pass would put the module out of compliance silently.
     */
    public function test_the_module_icon_matches_its_source_file()
    {
        $prefix = 'data:image/svg+xml;base64,';
        $svg = file_get_contents(__DIR__ . '/../Public/img/icon.svg');
        $manifest = json_decode(file_get_contents(__DIR__ . '/../module.json'), true);

        $this->assertNotEmpty(
            $manifest['img'] ?? null,
            'module.json has no "img", so the module card falls back to the generic icon'
        );
        $this->assertStringStartsWith(
            $prefix,
            $manifest['img'],
            'module.json\'s "img" is not a data URI. Up to 1.8.253 the core copies it into src="" unresolved,'
                . ' so a path breaks any install in a subfolder'
        );
        $this->assertSame(
            $svg,
            base64_decode(substr($manifest['img'], strlen($prefix)), true),
            'Public/img/icon.svg and module.json hold different artwork; regenerate the data URI'
                . ' from the file so the readable copy stays the source of truth'
        );

        $this->assertStringContainsString(
            'CC BY 4.0',
            $svg,
            'the icon lost its Font Awesome licence notice, which CC BY 4.0 requires'
        );
        $this->assertStringContainsString(
            'Fonticons',
            $svg,
            'the icon lost its Font Awesome attribution, which CC BY 4.0 requires'
        );
        $this->assertStringContainsString(
            'recoloured',
            $svg,
            'CC BY 4.0 also requires saying that the work was changed, and we recoloured it'
        );

        $this->assertStringNotContainsStringIgnoringCase(
            '25D366',
            $svg,
            'the icon uses WhatsApp green. The field is FreeScout blue on purpose: see the'
                . ' Trademarks section of the README'
        );
    }

    private const USER_FACING_VIEWS = [
        __DIR__ . '/../Views/account_form.blade.php',
        __DIR__ . '/../Views/settings.blade.php',
        __DIR__ . '/../Views/templates_picker.blade.php',
        __DIR__ . '/../Views/partials/window_banner.blade.php',
    ];

    /**
     * The translation files are globbed rather than listed. The list was
     * ca/en/es, so when an outside contributor added Dutch (PR #31) the em
     * dash guard simply did not look at it and five got through review.
     */
    private function userFacingFiles(): array
    {
        return array_merge(
            glob(__DIR__ . '/../Resources/lang/*/metawhatsapp.php') ?: [],
            self::USER_FACING_VIEWS
        );
    }

    // The jobs also compose text that ends up inside a thread (location
    // labels, failed-delivery notes), so they count as user-visible text.
    // Only the string literals are read: a comment beside them may carry an
    // em dash legitimately.
    /**
     * Globbed for the same reason as the list above, and this one had
     * already lost a file: SendWhatsAppTemplate was never in it.
     */
    private function userFacingStringsInCode(): array
    {
        return array_merge(
            glob(__DIR__ . '/../Jobs/*.php') ?: [],
            glob(__DIR__ . '/../Support/*.php') ?: []
        );
    }

    /**
     * Issue #20, reported from outside: an em dash in user-visible text
     * gives away unreviewed machine writing. Only the text a user reads is
     * checked, which means the translations and the views, and not code
     * comments or the repository's own documentation.
     *
     * Published, because the files it guards are files a contributor owns.
     * The Dutch translation is maintained by somebody who is not us, and a
     * rule enforced on somebody's file has to be a rule they can run.
     */
    public function test_no_em_dash_reaches_user_visible_text()
    {
        foreach ($this->userFacingFiles() as $file) {
            $source = file_get_contents($file);

            $this->assertStringNotContainsString(
                '—',
                $source,
                basename($file) . ": contains an em dash (—) in user-visible text; use '-' instead (issue #20)"
            );

            // The first pass of #20 looked for the literal character only,
            // which is how three got through in account_form.blade.php.
            $this->assertStringNotContainsString(
                '&mdash;',
                $source,
                basename($file) . ": contains an em dash written as &mdash;; use '-' instead (issue #20)"
            );
        }

        foreach ($this->userFacingStringsInCode() as $file) {
            preg_match_all('/([\'"])(?:\\\\.|(?!\1).)*\1/', file_get_contents($file), $literals);

            foreach ($literals[0] as $literal) {
                $this->assertStringNotContainsString(
                    '—',
                    $literal,
                    basename($file) . ": the string {$literal} carries an em dash and ends up inside a thread (issue #20)"
                );
            }
        }
    }

    /**
     * No docblock is left describing the wrong thing.
     *
     * PHP attaches the last doc comment before a declaration, so a docblock
     * followed by another docblock documents nothing at all, and the
     * function that used to own it is left bare. It is invisible in review
     * and it happens the same way every time: somebody inserts a method
     * between a docblock and the function it belonged to.
     *
     * Five of these were in the module when this guard was written, three of
     * them older than the change that found them, and one was the paragraph
     * written on purpose a week earlier so that a deliberate behaviour would
     * stop being argued in conversations and never in the code. That is the
     * cost: the comments worth keeping are exactly the long ones, and a long
     * one is what gets orphaned.
     *
     * The test files are walked too, since 2026-11-29. They were not, and
     * splitting the guard file into this published half and the house-style
     * one (#74) turned up a sixth orphan inside the guard file itself and
     * three more in the published tests. A guard blind to the directory it
     * lives in has a hole the size of its own code.
     */
    public function test_no_docblock_is_left_documenting_nothing()
    {
        $files = array_merge(
            glob(__DIR__ . '/../Jobs/*.php') ?: [],
            glob(__DIR__ . '/../Support/*.php') ?: [],
            glob(__DIR__ . '/../Providers/*.php') ?: [],
            glob(__DIR__ . '/../Http/Controllers/*.php') ?: [],
            glob(__DIR__ . '/../Models/*.php') ?: [],
            glob(__DIR__ . '/../Console/*.php') ?: [],
            glob(__DIR__ . '/*.php') ?: [],
            glob(__DIR__ . '/Internal/*.php') ?: []
        );

        $this->assertGreaterThanOrEqual(15, count($files), 'the module files were not found, so this guard checked nothing');

        $orphans = [];
        foreach ($files as $file) {
            $source = file_get_contents($file);

            if (preg_match_all('#\*/\s*\n\s*/\*\*#', $source, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[0] as $match) {
                    $orphans[] = basename($file) . ':' . (substr_count(substr($source, 0, $match[1]), "\n") + 1);
                }
            }
        }

        $this->assertSame(
            [],
            $orphans,
            'a docblock is immediately followed by another one, so PHP attaches the second and the'
                . ' first describes nothing: merge them or move the method that got inserted between'
        );
    }

    /**
     * Only CustomerMatcher may call the core's addChannel().
     *
     * This is the guard that would have closed issue #61 before anybody had
     * to report it. The phone path has gone through CustomerMatcher since
     * 3.1.0, where the rule "a second identifier does not overwrite the
     * first" lives, and the two BSUID paths kept calling addChannel()
     * directly, so a person with two WhatsApp numbers, who therefore has two
     * BSUIDs, kept only whichever one arrived last. One rule, three callers
     * and nothing holding them together: the same shape as #18, #25, #28 and
     * #29.
     *
     * CustomerChannel::create() counts too, because it is the same insert
     * addChannel() ends in, minus the core's own handling: a direct call
     * elsewhere would skip linkChannel() just as completely (MarkoD, #61).
     *
     * Comments are stripped, because several files explain the call by name,
     * this one included.
     */
    public function test_only_the_customer_matcher_links_a_channel_identifier()
    {
        $owner = 'CustomerMatcher.php';

        // The whole tree and not a list of directories, for the reason
        // allModuleSourceFiles() gives: a list goes blind to a file that did
        // not exist when somebody wrote it, and this call could appear in any
        // file that touches a customer. A first version of this guard listed
        // six directories and already missed Services/ and the module root.
        $files = $this->allModuleSourceFiles();

        $this->assertGreaterThanOrEqual(
            15,
            count($files),
            'the module files were not found, so this guard checked nothing'
        );

        $offenders = [];
        foreach ($files as $file) {
            if (basename($file) === $owner) {
                continue;
            }
            // Every way Eloquent inserts a row, not only the two the module
            // has used so far: `new CustomerChannel` then save() is the body
            // of create() itself (code review of 3.2.0).
            $inserts = '/->addChannel\s*\('
                . '|CustomerChannel::(?:create|insert|insertGetId|firstOrCreate|updateOrCreate)\s*\('
                . '|new\s+\\\\?(?:App\\\\)?CustomerChannel\b/';
            if (preg_match($inserts, $this->sourceWithoutComments(file_get_contents($file)))) {
                $offenders[] = basename($file);
            }
        }

        $this->assertSame(
            [],
            $offenders,
            'the core\'s addChannel() or CustomerChannel::create() is called outside ' . $owner . ' (' . implode(', ', $offenders) . ').'
                . ' Below FreeScout 1.8.253 it overwrites the identifier it finds for a channel, and'
                . ' CustomerMatcher::linkChannel() is where that is handled once (issue #61)'
        );

        // And the rule has not quietly moved out of the owner either.
        $this->assertStringContainsString(
            '->addChannel(',
            $this->sourceWithoutComments(file_get_contents(__DIR__ . '/../Support/' . $owner)),
            $owner . ' no longer calls addChannel() at all, so this guard is watching a rule that moved'
        );
    }

    /**
     * A checkbox whose state comes from `old()` has a hidden field of the
     * same name beside it.
     *
     * An unchecked box sends no key at all. Without the hidden field,
     * `old('x', $stored)` falls through to the stored value when a validation
     * failure sends the form back, so a box the administrator has just
     * unticked comes back ticked, they correct whatever was really wrong,
     * save, and the switch they turned off is on. Three boxes on the channel
     * form had it, and the one it was found on decides whether a customer's
     * identifier keeps being written where the right-of-erasure screen cannot
     * reach it.
     *
     * Only the boxes that read `old()`, which is the precise rule rather than
     * the convenient one: the settings screen renders its switches from the
     * stored value on purpose, because its controller turns them off before
     * any of its checks and on only after all of them pass, and a hidden
     * field there would be cargo.
     *
     * Published because adding a checkbox is an ordinary thing for a pull
     * request to do, and nothing about the defect is visible while the form
     * validates.
     */
    public function test_a_checkbox_that_reads_old_input_has_a_hidden_field_beside_it()
    {
        $views = array_merge(
            glob(__DIR__ . '/../Views/*.blade.php'),
            glob(__DIR__ . '/../Views/partials/*.blade.php')
        );

        $this->assertGreaterThanOrEqual(
            8,
            count($views),
            'the module views were not found, so this guard checked nothing'
        );

        $checked   = 0;
        $offenders = [];
        foreach ($views as $view) {
            $source = file_get_contents($view);

            if (!preg_match_all('/type="checkbox"\s+name="([^"\[\]]+)"/', $source, $matches)) {
                continue;
            }

            foreach (array_unique($matches[1]) as $name) {
                if (strpos($source, "old('" . $name . "'") === false) {
                    continue;
                }

                $checked++;

                if (strpos($source, 'type="hidden" name="' . $name . '"') === false) {
                    $offenders[] = basename($view) . ':' . $name;
                }
            }
        }

        $this->assertGreaterThanOrEqual(
            2,
            $checked,
            'no checkbox on any form reads old(), so this guard is watching a shape that moved'
        );

        $this->assertSame(
            [],
            $offenders,
            'a checkbox reads old() and has no hidden field of the same name ('
                . implode(', ', $offenders) . '). An unchecked box sends nothing, so old() falls'
                . ' back to the stored value and the form comes back with the box ticked again'
        );
    }

    /**
     * Only one file touches `conversations.channel_id`, the core's own column
     * for the identifier a conversation is held with.
     *
     * Two rules meet in it and neither is visible at the call site. The
     * column only exists from FreeScout 1.8.253, so writing it without the
     * gate is a fatal query on every inbound message of every installation
     * below that, and this module supports cores from 1.8.234. And it must
     * never hold a business-scoped id, because the core's reader hands
     * whatever is in there to a caller asking about any channel
     * (`Customer::getChannelId()`), so a WhatsApp ID stored there is given
     * out as a phone number.
     *
     * Published rather than kept internal: a pull request adding a feature
     * that reads or writes the column is the likeliest way for either rule to
     * be broken, and the failure mode of the first one is invisible on a
     * development stack that runs the newest core.
     */
    public function test_only_one_file_touches_the_conversation_channel_id_column()
    {
        $owner = 'ConversationIdentity.php';
        $files = $this->allModuleSourceFiles();

        $this->assertGreaterThanOrEqual(
            15,
            count($files),
            'the module files were not found, so this guard checked nothing'
        );

        // A conversation object's own column, and a query against the
        // conversations table. Not a bare 'channel_id', which is also the
        // name of the column on customer_channel that several files here
        // legitimately read.
        //
        // The object pattern is the other way round from a name match: every
        // `$x->channel_id` outside the owner fails unless $x is a name this
        // file knows to hold a customer_channel row or a customer (whose own
        // flag column has the same name). A first version matched only
        // `$conversation...`, and `$candidate->channel_id = $phone` in the
        // inbound job's walk went straight past it (whole-release review of
        // 3.2.0). A new name is a question for whoever adds it, which is the
        // point: it fails closed.
        $notAConversation = [
            'existing', 'oldRow', 'row', 'only', 'holder', 'channelRow',
            'customer', 'survivor', 'absorbed',
        ];
        $patterns = [
            '/\$(?!(?:' . implode('|', $notAConversation) . ')\b)\w+->channel_id\b/',
            '/Conversation::[^;]*channel_id/s',
            // And the raw builder, which names neither the model nor a
            // conversation variable. Added by the review of the change that
            // introduced this guard: without it the guard let through exactly
            // the write it is published to prevent.
            '/DB::table\(\s*[\'"]conversations[\'"]\s*\)[^;]*channel_id/s',
        ];

        $offenders = [];
        foreach ($files as $file) {
            if (basename($file) === $owner) {
                continue;
            }
            $source = $this->sourceWithoutComments(file_get_contents($file));
            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $source)) {
                    $offenders[] = basename($file);
                    break;
                }
            }
        }

        $this->assertSame(
            [],
            $offenders,
            'conversations.channel_id is read or written outside ' . $owner . ' ('
                . implode(', ', $offenders) . '). That column does not exist below FreeScout'
                . ' 1.8.253 and must never hold a business-scoped id; both rules live in '
                . $owner . ' (issue #61)'
        );

        // And the gate itself, which is the other way to reach the column:
        // a file that asks whether the column is there is a file that is
        // about to use it, and the patterns above do not see a write made
        // through a helper. CoreCompat's own declaration is not a call, so it
        // does not match.
        $callers = [];
        foreach ($files as $file) {
            if (basename($file) === $owner) {
                continue;
            }
            if (preg_match('/::conversationsHaveChannelId\s*\(/', $this->sourceWithoutComments(file_get_contents($file)))) {
                $callers[] = basename($file);
            }
        }

        $this->assertSame(
            [],
            $callers,
            'the conversations.channel_id gate is asked outside ' . $owner . ' ('
                . implode(', ', $callers) . '). Whoever asks is about to use the column, and'
                . ' both rules about it live in ' . $owner
        );

        // And the rule has not moved out of the owner either.
        $this->assertStringContainsString(
            'channel_id',
            $this->sourceWithoutComments(file_get_contents(__DIR__ . '/../Support/' . $owner)),
            $owner . ' no longer names the column at all, so this guard is watching a rule that moved'
        );
    }

    /**
     * customer_channel.channel_id is 64 characters up to FreeScout 1.8.253
     * and 191 after it, and CoreCompat::customerChannelIdMax() measures which
     * (#75). The three places that compared against 64 written out would
     * have gone on refusing every BSUID past it on a widened core, so none
     * may write a length limit as a number again.
     */
    public function test_no_file_writes_the_channel_id_width_as_a_number()
    {
        $files = $this->allModuleSourceFiles();
        $this->assertGreaterThanOrEqual(15, count($files), 'the module files were not found, so this guard checked nothing');

        $offenders = [];
        foreach ($files as $file) {
            $source = $this->sourceWithoutComments(file_get_contents($file));
            if (preg_match('/strlen\([^)]*\)\s*>=?\s*6[45]\b/', $source)) {
                $offenders[] = basename($file);
            }
        }

        $this->assertSame([], $offenders, 'a length is compared against 64 written out; ask CoreCompat::customerChannelIdMax() (#75)');
    }

    /**
     * customers.channel_id is gone from the core after 1.8.253
     * (freescout-help-desk/freescout@c5874d9), and a query that names it
     * fails there. 3.2.0 named it in two files without asking, and both the
     * right-of-erasure screen and every customer merge broke on that core
     * (#78). So a file that names a customer's channel_id must be one of the
     * two that ask CoreCompat::customersHaveChannelId(), and both must still
     * ask.
     *
     * Customer-shaped names only: `$row->channel_id` and friends are
     * customer_channel rows, whose column stays.
     */
    public function test_only_gated_files_name_the_customers_channel_id_column()
    {
        $allowed = ['CustomerMatcher.php', 'PersonalDataErasure.php'];
        $files   = $this->allModuleSourceFiles();

        $this->assertGreaterThanOrEqual(15, count($files), 'the module files were not found, so this guard checked nothing');

        $patterns = [
            '/\$(?:customer|survivor|absorbed|keeper|fresh)->channel_id\b/',
            '/->customer->channel_id\b/',
            '/Customer::(?:where|whereIn|whereNotIn|find|query|select|pluck|update)[^;]*channel_id/s',
            '/DB::table\(\s*[\'"]customers[\'"]\s*\)[^;]*channel_id/s',
        ];

        $offenders = [];
        $seen      = [];
        foreach ($files as $file) {
            $source = $this->sourceWithoutComments(file_get_contents($file));
            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $source)) {
                    $seen[] = basename($file);
                    if (!in_array(basename($file), $allowed, true)) {
                        $offenders[] = basename($file);
                    }
                    break;
                }
            }
        }

        $this->assertSame(
            [],
            $offenders,
            'customers.channel_id is named outside the gated files (' . implode(', ', $offenders)
                . '). That column does not exist after FreeScout 1.8.253, so the query fails there (#78)'
        );

        foreach ($allowed as $file) {
            $this->assertContains($file, $seen, $file . ' no longer names the column, so this guard is watching a rule that moved');
            $this->assertMatchesRegularExpression(
                '/CoreCompat::customersHaveChannelId\s*\(/',
                $this->sourceWithoutComments(file_get_contents(__DIR__ . '/../Support/' . $file)),
                $file . ' names customers.channel_id without asking whether this core still has it (#78)'
            );
        }
    }

    /**
     * A database exception's message carries the statement's bindings, which
     * here are phone numbers, message IDs and text, so no log line writes
     * `$e->getMessage()` directly (whole-release review of 3.3.0).
     */
    public function test_no_log_line_writes_a_raw_exception_message()
    {
        $files = $this->allModuleSourceFiles();
        $this->assertGreaterThanOrEqual(15, count($files), 'the module files were not found, so this guard checked nothing');

        $offenders = [];
        foreach ($files as $file) {
            if (preg_match('/=>\\s*\\$e->getMessage\\(\\)/', $this->sourceWithoutComments(file_get_contents($file)))) {
                $offenders[] = basename($file);
            }
        }

        $this->assertSame([], $offenders, 'an exception message is written as it is; use Logger::describe($e)');
    }

    /**
     * The argument list of every call that writes FreeScout's log, found by
     * walking the parentheses rather than by a pattern, because a context
     * array spans several lines and nests calls of its own. Comments are
     * stripped first, so a docblock that names a key does not count.
     *
     * DeliveryFailure::record() is on the list because it writes its caller's
     * context to the log as it is: a raw ID handed to it is logged.
     * AccountEventLog::record() because its details are stored and shown to
     * administrators, which is a log of another kind. Not covered: text
     * built into an exception message. A database exception's message
     * carries its bindings, so every log line that writes an exception goes
     * through Logger::describe(), which keeps only the class and code for
     * those, and test_no_log_line_writes_a_raw_exception_message holds that
     * (whole-release review of 3.3.0). Text the module builds into its own
     * exceptions is not checked by any pattern.
     */
    private function logCallArguments(string $source): array
    {
        $code  = $this->sourceWithoutComments($source);
        $calls = [];

        preg_match_all(
            '/(?:\\\\?Log::(?:emergency|alert|critical|error|warning|notice|info|debug|log)|(?<![\w>:$])logger|DeliveryFailure::record|AccountEventLog::record)\s*\(/',
            $code,
            $matches,
            PREG_OFFSET_CAPTURE
        );

        foreach ($matches[0] as [$opening, $offset]) {
            $i     = $offset + strlen($opening);
            $start = $i;
            $depth = 1;
            while ($depth > 0 && $i < strlen($code)) {
                $char = $code[$i++];
                if ($char === '(') {
                    $depth++;
                } elseif ($char === ')') {
                    $depth--;
                }
            }
            $calls[] = [$opening, substr($code, $start, $i - $start - 1)];
        }

        return $calls;
    }

    /**
     * Issue #71. Meta's message ID is base64 with the contact's phone number
     * inside it, and a WhatsApp ID (BSUID) identifies a person as much as a
     * number does. FreeScout writes error-level lines on every installation,
     * keeps them as daily files, and the right-of-erasure screen cannot reach
     * them. #65 wrote the first line with a fingerprint
     * (WhatsAppMessage::erasedWamid()), which still tells two failures of one
     * message from failures of two and matches the row once it is erased;
     * six error-level lines and two lower ones went on writing the raw ID.
     *
     * So no log call passes a message ID, a phone number or a BSUID, under
     * any key, and no key that names one. The BSUID keys are the ones Meta
     * sends it under and the module's own column, added before sending to a
     * BSUID (#75) gives the send path a recipient that is one.
     *
     * The one stated exception is Logger::debugData(), the detailed log, which
     * is not a log call here: it writes the payload as Meta sent it, on
     * purpose, and Tests/LoggerTest.php holds the other side of this rule.
     */
    public function test_no_log_line_carries_a_raw_message_id_phone_number_or_whatsapp_id()
    {
        $forbiddenKeys = [
            'wamid', 'message_id', 'from', 'wa_id', 'recipient_id', 'phone', 'contact_phone', 'to',
            'user_id', 'from_user_id', 'recipient_user_id', 'parent_user_id', 'from_parent_user_id',
            'contact_user_id', 'bsuid', 'username',
        ];
        // A value that holds one, whatever the key: the variables and
        // columns that carry them in this module.
        $forbiddenValues = [
            '\$wamid\b', '->wamid\b', '\$messageId\b', "\\['id'\\]",
            '\$from\b', '\$toPhone\b', '\$phone\b', '->contact_phone\b', '->phone\b',
            '\$fromUserId\b', '\$userId\b', '\$bsuid\b', '->contact_user_id\b', "\\['user_id'\\]",
            "\\['from_user_id'\\]", "\\['recipient_user_id'\\]", "\\['recipient_id'\\]", "\\['wa_id'\\]",
        ];

        $files = $this->allModuleSourceFiles();
        $this->assertGreaterThanOrEqual(15, count($files), 'the module files were not found, so this guard checked nothing');

        $offenders = [];
        $seen      = 0;
        foreach ($files as $file) {
            foreach ($this->logCallArguments(file_get_contents($file)) as [$call, $arguments]) {
                $seen++;
                // In an account event, `from` and `to` are a template's old
                // and new category (template_category_update), not people.
                $eventCategories = strpos($call, 'AccountEventLog::record') === 0
                    ? ['from', 'to', '\$from\b']
                    : [];
                // The fingerprint is the allowed way to name a message.
                $arguments = preg_replace('/erasedWamid\((?:[^()]|\([^()]*\))*\)/', 'FINGERPRINT', $arguments);

                foreach (array_diff($forbiddenKeys, $eventCategories) as $key) {
                    if (preg_match("/['\"]" . $key . "['\"]\s*=>/", $arguments)) {
                        $offenders[] = basename($file) . ": key '" . $key . "'";
                    }
                }
                foreach (array_diff($forbiddenValues, $eventCategories) as $value) {
                    if (preg_match('/' . $value . '/', $arguments)) {
                        $offenders[] = basename($file) . ': value ' . str_replace(['\\b', '\\'], '', $value);
                    }
                }
            }
        }

        // The module writes about a hundred log lines; far fewer means the
        // call pattern stopped matching and the guard went blind.
        $this->assertGreaterThan(50, $seen, 'too few log calls were found, so this guard checked nothing');
        $this->assertSame([], $offenders, 'a log line writes an identifier in the clear; write WhatsAppMessage::erasedWamid() under message_fingerprint instead, or leave it to Logger::debugData()');
    }

    /**
     * The Spanish strings address the reader as vosotros, like the Spanish
     * README. Ten strings had drifted to usted and two to tú, found a few at
     * a time by review (3.3.1). These are the forms they used; a string that
     * reaches for one of them again fails here.
     */
    public function test_the_spanish_strings_address_the_reader_as_vosotros()
    {
        $source = file_get_contents(__DIR__ . '/../Resources/lang/es/metawhatsapp.php');

        $forms = [
            // usted
            'Compruebe', 'Ponga', 'Pida', 'Responda', 'envíe', 'Vuelva', 'Abra',
            'deje solo', 'Actívelo', 'verifica a mano', 'ha marcado', 'Su respuesta',
            'su alojamiento', 'su proveedor', 'sus clientes',
            // tú
            'identificaste.', 'tu instalación', 'tengas',
        ];

        // Whole words only: "envíen" is a correct subjunctive, "envíe" is not.
        foreach ($forms as $form) {
            $this->assertSame(
                0,
                preg_match('/(?<![\\p{L}])' . preg_quote($form, '/') . '(?![\\p{L}])/u', $source),
                'a Spanish string addresses the reader as usted or tú ("' . $form . '"); use vosotros'
            );
        }
    }

    /**
     * Issue #86: no view carries an inline event handler.
     *
     * FreeScout sends a Content-Security-Policy with
     * `script-src 'self' 'nonce-...'` (app/Misc/Helper.php:3260 in 1.8.253),
     * which does not allow inline handlers: the browser drops them and logs a
     * console error. The template forms' onsubmit sat unnoticed for several
     * versions because the button simply never disabled. Behaviour that needs
     * script goes in a file under Public/js, loaded through the `javascripts`
     * filter, and the markup carries a data attribute.
     */
    public function test_no_view_carries_an_inline_event_handler()
    {
        $views = [];
        $it    = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../Views', \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->isFile()) {
                $views[] = $file->getPathname();
            }
        }
        $this->assertNotEmpty($views);

        foreach ($views as $file) {
            $this->assertSame(
                0,
                preg_match('/\son[a-z]+\s*=/i', file_get_contents($file), $m),
                str_replace(realpath(__DIR__ . '/..') . '/', '', $file) . ' has an inline event handler (' . trim($m[0] ?? '')
                    . '), which the Content-Security-Policy blocks (issue #86); use a data attribute and a file in Public/js'
            );
        }
    }

    /**
     * Issue #86: one rule decides whether a template is still pending.
     *
     * The send guard, the banner and the picker each need it, and a second
     * copy is how they would come to disagree: buttons enabled that the
     * server then refuses, or the reverse after a definite failure. The rule
     * lives in Support/PendingTemplate, and the `[WhatsApp template]%` query
     * it is built on is written nowhere else. Views are walked too, since a
     * Blade file ends in .php.
     */
    public function test_one_place_decides_whether_a_template_is_pending()
    {
        $holders = [];

        foreach ($this->allModuleSourceFiles() as $file) {
            $code  = $this->sourceWithoutComments(file_get_contents($file));
            $count = preg_match_all('/WhatsApp template\\]%/', $code);
            if ($count > 0) {
                $holders[str_replace(realpath(__DIR__ . '/..') . '/', '', $file)] = $count;
            }
        }

        $this->assertSame(
            ['Support/PendingTemplate.php' => 1],
            $holders,
            'the "[WhatsApp template]%" query must live only in Support/PendingTemplate (#86); ask PendingTemplate::find()'
        );
    }

    /**
     * Issue #89: one rule decides whether a conversation is this module's.
     *
     * The "Change customer" follow-up had it and the reply hook did not, so
     * a chat conversation of another module moved into a WhatsApp mailbox
     * had its replies sent over WhatsApp. The rule lives in
     * ConversationIdentity::isOurs(); its second half, "no channel and an
     * inbound row of ours", is written nowhere else, and both entry points
     * ask it.
     */
    public function test_one_place_decides_whether_a_conversation_is_ours()
    {
        $holders = [];

        foreach ($this->allModuleSourceFiles() as $file) {
            $code  = $this->sourceWithoutComments(file_get_contents($file));
            $count = preg_match_all('/!\s*\$\w+->channel\s*&&\s*[\\\w]*WhatsAppMessage::lastInbound\(/', $code);
            if ($count > 0) {
                $holders[str_replace(realpath(__DIR__ . '/..') . '/', '', $file)] = $count;
            }
        }

        $this->assertSame(
            ['Support/ConversationIdentity.php' => 1],
            $holders,
            'the "is this conversation ours" rule must live only in ConversationIdentity::isOurs() (#89)'
        );

        $this->assertStringContainsString(
            'ConversationIdentity::isOurs(',
            $this->sourceWithoutComments(file_get_contents(__DIR__ . '/../Support/CustomerChange.php')),
            'CustomerChange no longer asks whether the conversation is ours before moving an identity'
        );
    }

    /**
     * The reply hook asks a different question from CustomerChange: may this
     * reply go out over WhatsApp, not is there enough evidence to move an
     * identity. With CustomerChange's rule, a conversation older than the
     * channel stamp whose rows a teardown deleted would lose the agent's
     * reply with no note (3.5.0 review of #89). So the hook must call
     * mayReplyOverWhatsApp() and must not call isOurs(), and the narrow rule
     * must not grow the inbound-row condition back.
     */
    public function test_the_reply_hook_uses_its_own_narrower_rule()
    {
        $provider = $this->sourceWithoutComments(file_get_contents(__DIR__ . '/../Providers/MetaWhatsAppServiceProvider.php'));
        $this->assertStringContainsString('ConversationIdentity::mayReplyOverWhatsApp(', $provider,
            'the reply hook no longer asks whether the conversation may reply over WhatsApp');
        $this->assertStringNotContainsString('ConversationIdentity::isOurs(', $provider,
            'the reply hook uses CustomerChange\'s rule, which loses replies in older conversations without a channel');

        $identity = $this->sourceWithoutComments(file_get_contents(__DIR__ . '/../Support/ConversationIdentity.php'));
        $this->assertSame(1, preg_match('/function mayReplyOverWhatsApp\(.*?\n    \}/s', $identity, $m), 'mayReplyOverWhatsApp() is gone');
        $this->assertStringNotContainsString('lastInbound', $m[0],
            'the narrow rule asks for an inbound row again, so a conversation without a channel and without rows would lose its reply');
    }

    /**
     * #83, 3.5.0. The pattern that reads a template marker lives in one
     * constant, TemplateParameters::PLACEHOLDER, which takes no spaces inside
     * the braces because Meta keeps `{{ name }}` as text. A second pattern
     * somewhere else could read markers its own way, and the picker would
     * offer a field the send then gets refused for.
     */
    public function test_one_pattern_reads_template_markers()
    {
        $holders = [];
        foreach ($this->allModuleSourceFiles() as $file) {
            $code  = $this->sourceWithoutComments(file_get_contents($file));
            $count = substr_count($code, '\{\{');
            if ($count > 0) {
                $holders[str_replace(realpath(__DIR__ . '/..') . '/', '', $file)] = $count;
            }
        }

        $this->assertSame(
            ['Support/TemplateParameters.php' => 1],
            $holders,
            'a template marker is read by a pattern other than TemplateParameters::PLACEHOLDER'
        );
        $this->assertSame('/\{\{([a-z0-9_]+)\}\}/', TemplateParameters::PLACEHOLDER, 'the marker pattern accepts something Meta does not');
    }

    /**
     * #76, 3.7.0. Which number a reply goes to is decided in one place,
     * ReplyRecipient::choose(). The hook used to read the customer's rows
     * itself, from the queued copy of the conversation, and so sent a reply to
     * another number of the previous customer when the customer was changed
     * during the undo delay. ReplyRecipient must not ask isOurs() either:
     * whether a reply may go out at all is the hook's narrower rule.
     */
    public function test_the_reply_hook_chooses_its_recipient_only_through_reply_recipient()
    {
        $root     = __DIR__ . '/..';
        $provider = $this->sourceWithoutComments(file_get_contents($root . '/Providers/MetaWhatsAppServiceProvider.php'));
        $hook     = $this->methodBody($provider, 'dispatchOutboundReplies');

        $this->assertStringContainsString('ReplyRecipient::choose(', $hook, 'the reply hook no longer asks ReplyRecipient for the number');
        $this->assertStringNotContainsString("pluck('channel_id')", $hook, 'the reply hook reads the customer\'s numbers itself again');

        $recipient = $this->sourceWithoutComments(file_get_contents($root . '/Support/ReplyRecipient.php'));
        $this->assertStringNotContainsString('isOurs(', $recipient, 'ReplyRecipient asks isOurs(), the rule for moving an identity, not for replying');
    }

    /**
     * #76, 3.7.0. The reply and the change of customer pick a conversation's
     * number by the same order (MarkoD, 2026-12-05): the last inbound
     * message's number, none when it carries a business-scoped ID only, the
     * held number only when nothing ever came in. The order lives in
     * ConversationIdentity::answeringNumber(); a caller reading heldNumber()
     * itself is how CustomerChange came to move a number the reply refused.
     */
    public function test_the_reply_and_the_customer_change_pick_the_number_in_one_place()
    {
        $root = __DIR__ . '/..';
        foreach (['Support/ReplyRecipient.php', 'Support/CustomerChange.php'] as $file) {
            $code = $this->sourceWithoutComments(file_get_contents($root . '/' . $file));
            $this->assertStringContainsString('ConversationIdentity::answeringNumber(', $code, $file . ' no longer picks the number through answeringNumber()');
            $this->assertStringNotContainsString('heldNumber(', $code, $file . ' reads the held number itself, outside the order answeringNumber() keeps');
        }
    }

    /**
     * #76, 3.7.0 review. A template goes to the number a reply would, chosen
     * by ReplyRecipient. The controller and the banner used to read the
     * newest contact_phone of any row themselves, so a conversation whose
     * last inbound message carried a business-scoped ID only sent its
     * template to an earlier number the reply no longer used.
     */
    public function test_template_sends_pick_the_number_the_reply_would()
    {
        $root = __DIR__ . '/..';
        foreach (['Http/Controllers/MetaWhatsAppController.php', 'Support/WindowState.php'] as $file) {
            $code = $this->sourceWithoutComments(file_get_contents($root . '/' . $file));
            $this->assertStringNotContainsString('contact_phone', $code, $file . ' reads contact_phone itself to pick a template\'s number again');
            $this->assertStringContainsString('ReplyRecipient::forTemplate(', $code, $file . ' no longer asks ReplyRecipient for a template\'s number');
        }

        $recipient = $this->sourceWithoutComments(file_get_contents($root . '/Support/ReplyRecipient.php'));
        $this->assertStringContainsString('self::choose(', $this->methodBody($recipient, 'forTemplate'), 'forTemplate() no longer goes through the reply\'s rule');
    }

    /**
     * #75, 3.9.0. A BSUID travels in `to` with a mark in front, and the
     * mark is read in one place, ReplyRecipient::recipientOf(). The module
     * tells a phone from an ID by where it was stored, never by how it looks
     * (the US.34611222333 incident), so a second file that reads or writes
     * the mark itself is a second rule about what a recipient is, the shape
     * #18, #25, #28 and #29 paid for. Code only, comments aside, case
     * ignored, the whole tree walked, views and language files included.
     */
    public function test_the_bsuid_mark_is_written_and_read_only_in_reply_recipient()
    {
        $root    = realpath(__DIR__ . '/..');
        $holders = [];
        foreach ($this->allModuleSourceFiles() as $path) {
            $count = substr_count(strtolower($this->sourceWithoutComments(file_get_contents($path))), 'bsuid:');
            if ($count > 0) {
                $holders[substr($path, strlen($root) + 1)] = $count;
            }
        }

        $this->assertSame(
            ['Support/ReplyRecipient.php' => 1],
            $holders,
            'the bsuid: mark is written or read outside ReplyRecipient\'s one constant'
        );
    }

    /**
     * #75, 3.9.0. The resolver's result changed its key from `phone` to
     * `to`, because it may now be a marked BSUID. A caller still reading
     * `['phone']` would get null and refuse every reply, or a caller that
     * kept a fallback could treat a marked value as a number. Every file
     * that asks the resolver reads `to`, and no `['phone']` is left in it.
     */
    public function test_no_caller_reads_the_resolvers_phone_key()
    {
        $root    = realpath(__DIR__ . '/..');
        $callers = [];
        foreach ($this->allModuleSourceFiles() as $path) {
            $code = $this->sourceWithoutComments(file_get_contents($path));
            if (strpos($code, 'ReplyRecipient::choose(') === false && strpos($code, 'ReplyRecipient::forTemplate(') === false) {
                continue;
            }
            $file      = substr($path, strlen($root) + 1);
            $callers[] = $file;
            $this->assertDoesNotMatchRegularExpression('/\[\s*[\'"]phone[\'"]\s*\]/', $code, $file . ' reads the resolver\'s old phone key');
            $this->assertMatchesRegularExpression('/\[\s*[\'"]to[\'"]\s*\]/', $code, $file . ' asks the resolver and never reads its to key');
        }

        sort($callers);
        $this->assertSame(
            ['Http/Controllers/MetaWhatsAppController.php', 'Providers/MetaWhatsAppServiceProvider.php', 'Support/WindowState.php'],
            $callers,
            'the resolver has a caller this guard was not written for: check it reads to'
        );

        $recipient = $this->sourceWithoutComments(file_get_contents($root . '/Support/ReplyRecipient.php'));
        $this->assertDoesNotMatchRegularExpression('/[\'"]phone[\'"]\s*=>/', $recipient, 'ReplyRecipient returns a phone key again');
    }

    /**
     * #92. The top message named a refused field "{{key}}" while the picker
     * labelled it "Header" or "Variable 1", so the agent looked for a field
     * that was not on the page. The label is built in one place and both the
     * picker and the controller use it.
     */
    public function test_the_refused_field_is_named_by_the_label_the_picker_draws()
    {
        $root       = __DIR__ . '/..';
        $controller = $this->sourceWithoutComments(file_get_contents($root . '/Http/Controllers/MetaWhatsAppController.php'));
        $this->assertStringNotContainsString("'{{' . \$field['key'] . '}}'", $controller, 'the controller names a refused field with braces again');
        $this->assertStringContainsString('TemplateFieldLabel::for(', $controller);
        $this->assertStringContainsString('TemplateFieldLabel::for(', file_get_contents($root . '/Views/templates_picker.blade.php'));
    }

    /**
     * #91. The pending check and the audit-thread insert of a template run
     * inside one DB::transaction() that starts with a row lock on the
     * conversation, so two POSTs cannot both get past the check. A call to
     * either outside a transaction, or a transaction that reads before it
     * locks, brings the race back. And createTemplateAuditThread() must not
     * push the thread itself: the push runs after the commit.
     */
    public function test_template_sends_check_and_insert_under_the_conversation_lock()
    {
        $code = $this->sourceWithoutComments(file_get_contents(__DIR__ . '/../Http/Controllers/MetaWhatsAppController.php'));

        // Every transaction in the controller: [start of its parentheses, end].
        $transactions = [];
        $offset = 0;
        while (($at = strpos($code, 'DB::transaction(', $offset)) !== false) {
            $open  = $at + strlen('DB::transaction');
            $depth = 0;
            for ($i = $open; $i < strlen($code); $i++) {
                if ($code[$i] === '(') {
                    $depth++;
                } elseif ($code[$i] === ')' && --$depth === 0) {
                    break;
                }
            }
            $transactions[] = [$open, $i];
            $offset = $i;
        }

        foreach (['->createTemplateAuditThread(', '->templateWindowOrPendingRefusal('] as $call) {
            $calls  = 0;
            $offset = 0;
            while (($at = strpos($code, $call, $offset)) !== false) {
                $calls++;
                $inside = null;
                foreach ($transactions as $t) {
                    if ($at > $t[0] && $at < $t[1]) {
                        $inside = $t;
                    }
                }
                $this->assertNotNull($inside, $call . ' is called outside DB::transaction(), so two POSTs can both pass the pending check (#91)');

                // The first statement of the closure is the lock.
                $body  = strpos($code, '{', $inside[0]);
                $first = substr($code, $body + 1, strpos($code, ';', $body) - $body);
                $this->assertStringContainsString('lockForUpdate()', $first, 'the transaction around ' . $call . ' does not start with the conversation lock (#91)');
                $this->assertStringContainsString('Conversation::', $first, 'the transaction around ' . $call . ' does not lock the conversation row (#91)');
                $offset = $at + 1;
            }
            $this->assertGreaterThan(0, $calls, $call . ' was not found, so this guard checked nothing');
        }

        $this->assertStringNotContainsString(
            'announceTemplateThread(',
            $this->methodBody($code, 'createTemplateAuditThread'),
            'createTemplateAuditThread() pushes the thread from inside the lock again (#91)'
        );
    }

    /**
     * #90. No note writer and no text the webhook stores translates outside
     * NoteLanguage::build(): a part built outside comes out in whatever
     * language the worker (or the agent's request) was left in, which after
     * the core's SendNotificationToUsers is the last recipient's.
     *
     * Read on tokens and not on characters, so a parenthesis inside a string
     * does not move the end of a build() call. The module's PHP source is
     * walked recursively (Tests/, vendor/, Resources/ and Views/ left out),
     * and two rules apply:
     *
     * - Whole file: every translation in a file that writes a note
     *   (ConversationNote::write(), found wherever it is) or that builds text
     *   to be stored: OutboundFailure, whose advice reaches noteRefusal()
     *   already translated, the webhook job, which also stores texts on
     *   threads and conversations, and PersonalDataErasure, which stores the
     *   erased contact's name. None of them shows anything on a screen.
     * - Arguments only: in every file that calls noteRefusal() or
     *   ConversationNote::write(), any translation inside that call's
     *   parentheses. Those callers (the send jobs, OutboundRecord, the
     *   service provider) may well translate screen text one day, so a
     *   file-wide ban there would be wrong.
     *
     * MetaErrorCodes may translate only inside noteAdvice(), and every call
     * to noteAdvice() anywhere in the module has to sit inside a build()
     * call.
     *
     * What it does not catch: a translated value put in a variable first and
     * then passed to noteRefusal() from a file outside the whole-file list;
     * a helper other than noteAdvice() that returns translated text into a
     * note; and a translator reached by injection or under another name than
     * __(), trans(), trans_choice(), Lang:: or 'translator'. The whole-file
     * rule for stored texts covers only the files named above: a new file
     * that stores text without writing a note is not checked until it is
     * added to that list.
     */
    public function test_notes_and_stored_texts_are_translated_only_inside_note_language()
    {
        $root    = realpath(__DIR__ . '/..');
        $sources = array_values(array_filter($this->allModuleSourceFiles(), function ($file) use ($root) {
            return strpos($file, $root . '/Resources/') !== 0 && strpos($file, $root . '/Views/') !== 0;
        }));
        $this->assertGreaterThanOrEqual(30, count($sources), 'the module files were not found, so this guard checked nothing');

        $wholeFile = [
            $root . '/Support/OutboundFailure.php',
            $root . '/Jobs/ProcessInboundWebhook.php',
            // The erased contact's name is stored on the customer record.
            $root . '/Support/PersonalDataErasure.php',
        ];
        $noteCallers = [];
        foreach ($sources as $file) {
            $code = $this->sourceWithoutComments(file_get_contents($file));
            if (strpos($code, 'ConversationNote::write(') !== false) {
                $wholeFile[] = $file;
            }
            if (strpos($code, 'ConversationNote::write(') !== false || strpos($code, 'noteRefusal(') !== false) {
                $noteCallers[] = $file;
            }
        }
        $wholeFile = array_values(array_unique(array_map('realpath', $wholeFile)));
        $this->assertGreaterThanOrEqual(5, count($wholeFile));
        $this->assertGreaterThanOrEqual(8, count($noteCallers), 'the callers of noteRefusal() were not found, so this guard checked nothing');

        // Arguments only, in every caller.
        $arguments = 0;
        foreach ($noteCallers as $file) {
            $tokens  = $this->codeTokens(file_get_contents($file));
            $allowed = $this->noteLanguageRanges($tokens);
            foreach ($tokens as $i => $token) {
                $name = $this->tokenText($token);
                if (!in_array($name, ['noteRefusal', 'write'], true) || ($tokens[$i + 1] ?? null) !== '(') {
                    continue;
                }
                if ($name === 'write' && ltrim($this->tokenText($tokens[$i - 2] ?? ''), '\\') !== 'ConversationNote'
                    && substr($this->tokenText($tokens[$i - 2] ?? ''), -strlen('\\ConversationNote')) !== '\\ConversationNote'
                ) {
                    continue;
                }
                if (is_array($tokens[$i - 1] ?? null) && $tokens[$i - 1][0] === T_FUNCTION) {
                    continue;
                }
                $arguments++;
                $call = [$i + 1, $this->closingParenthesis($tokens, $i + 1)];
                foreach ($this->translatorCalls($tokens) as $at) {
                    if ($this->insideAny($at, [$call])) {
                        $this->assertTrue(
                            $this->insideAny($at, $allowed),
                            basename($file) . ' passes a translation into ' . $name . '() outside NoteLanguage::build() (line '
                                . $this->tokenLine($tokens, $at) . '), so that text follows the worker\'s language (#90)'
                        );
                    }
                }
            }
        }
        $this->assertGreaterThanOrEqual(15, $arguments, 'the note calls were not found, so this guard checked nothing');

        // Whole file.
        $translations = 0;
        foreach ($wholeFile as $file) {
            $tokens  = $this->codeTokens(file_get_contents($file));
            $allowed = $this->noteLanguageRanges($tokens);
            foreach ($this->translatorCalls($tokens) as $at) {
                $translations++;
                $this->assertTrue(
                    $this->insideAny($at, $allowed),
                    basename($file) . ' translates "' . $this->tokenText($tokens[$at]) . '" outside NoteLanguage::build() (line '
                        . $this->tokenLine($tokens, $at) . '), so that text follows the worker\'s language and not the installation\'s (#90)'
                );
            }
        }
        $this->assertGreaterThanOrEqual(20, $translations, 'the translations were not found, so this guard checked nothing');

        // MetaErrorCodes translates only inside noteAdvice().
        $tokens = $this->codeTokens(file_get_contents($root . '/Support/MetaErrorCodes.php'));
        $advice = $this->methodRange($tokens, 'noteAdvice');
        $this->assertNotNull($advice, 'MetaErrorCodes::noteAdvice() was not found');
        foreach ($this->translatorCalls($tokens) as $at) {
            $this->assertTrue($this->insideAny($at, [$advice]), 'MetaErrorCodes translates outside noteAdvice() (line ' . $this->tokenLine($tokens, $at) . ')');
        }

        // Every noteAdvice() call sits inside a build() call.
        $adviceCalls = 0;
        foreach ($this->allModuleSourceFiles() as $file) {
            if (strpos($file, '/Tests/') !== false) {
                continue;
            }
            $tokens  = $this->codeTokens(file_get_contents($file));
            $allowed = $this->noteLanguageRanges($tokens);
            foreach ($tokens as $i => $token) {
                if ($this->tokenText($token) === 'noteAdvice'
                    && isset($tokens[$i + 1]) && $tokens[$i + 1] === '('
                    && isset($tokens[$i - 1]) && !(is_array($tokens[$i - 1]) && $tokens[$i - 1][0] === T_FUNCTION)
                ) {
                    $adviceCalls++;
                    $this->assertTrue(
                        $this->insideAny($i, $allowed),
                        basename($file) . ' calls noteAdvice() outside NoteLanguage::build() (line ' . $this->tokenLine($tokens, $i) . ') (#90)'
                    );
                }
            }
        }
        $this->assertGreaterThanOrEqual(2, $adviceCalls, 'the noteAdvice() calls were not found, so this guard checked nothing');
    }

    /**
     * Every way into the module goes through DatabaseErrors (spec section 7
     * of 3.8.0): a QueryException's message is its statement with the
     * bindings spliced in, the module queries by phone number, WhatsApp ID
     * and Meta message ID, and FreeScout's handler writes that message to
     * laravel.log. The review that found it listed ten sites and said there
     * would be more, so the fix is at the doors, and this guard is what
     * keeps a new door from opening without it.
     *
     * Three kinds of door. A job: handle() and failed() are each one call
     * to DatabaseErrors::run() and nothing else, and so is the handle() of
     * the module's middleware on the core's routes. A route: every group in
     * routes.php carries the middleware first, and no route sits outside a
     * group.
     * A hook: every addAction(), addFilter() and listen() in the module, on
     * whatever receiver, is registered as DatabaseErrors::hook(...).
     *
     * What it does not catch: a door of another kind (an artisan command, a
     * view composer, a model observer registered outside the provider), and
     * a route group that names the middleware in a comment-free string that
     * is not its middleware key.
     */
    public function test_every_job_and_middleware_entry_point_goes_through_database_errors()
    {
        $jobs = glob(__DIR__ . '/../Jobs/*.php') ?: [];
        $this->assertGreaterThanOrEqual(4, count($jobs), 'the jobs were not found, so this guard checked nothing');

        // A middleware of the module's own on the core's routes runs its
        // queries in the core's request, so it is a door too. The one that
        // swaps the handler is the routes' door itself.
        $middleware = array_values(array_filter(glob(__DIR__ . '/../Http/Middleware/*.php') ?: [], function ($file) {
            return basename($file) !== 'ReportDatabaseErrorsWithoutValues.php';
        }));
        $this->assertGreaterThanOrEqual(1, count($middleware), 'the middleware was not found, so this guard checked nothing');

        foreach (array_merge($jobs, $middleware) as $file) {
            $tokens = $this->codeTokens(file_get_contents($file));
            foreach (['handle', 'failed'] as $method) {
                $range = $this->methodRange($tokens, $method);
                if ($method === 'handle') {
                    $this->assertNotNull($range, basename($file) . ' has no handle(), so this guard checked nothing');
                }
                if ($range === null) {
                    continue;
                }

                $this->assertTrue(
                    $this->bodyIsOneCall($tokens, $range, 'run'),
                    basename($file) . ': ' . $method . '() is not one call to DatabaseErrors::run(), so a failed query'
                        . ' leaves it with the values of its statement in its message (3.8.0, spec section 7)'
                );
            }
        }
    }

    /** See test_every_job_and_middleware_entry_point_goes_through_database_errors(). */
    public function test_every_module_route_group_carries_the_database_errors_middleware()
    {
        $tokens = $this->codeTokens(file_get_contents(__DIR__ . '/../Http/routes.php'));

        $groups = [];
        $routes = [];
        foreach ($tokens as $i => $token) {
            if (ltrim($this->tokenText($token), '\\') !== 'Route'
                || !is_array($tokens[$i + 1] ?? null) || $tokens[$i + 1][0] !== T_DOUBLE_COLON
                || ($tokens[$i + 3] ?? null) !== '('
            ) {
                continue;
            }
            $range = [$i + 3, $this->closingParenthesis($tokens, $i + 3)];
            if ($this->tokenText($tokens[$i + 2]) === 'group') {
                $groups[] = $range;
            } else {
                $routes[] = [$i, $this->tokenText($tokens[$i + 2])];
            }
        }

        $this->assertGreaterThanOrEqual(2, count($groups), 'the route groups were not found, so this guard checked nothing');
        $this->assertGreaterThanOrEqual(10, count($routes), 'the routes were not found, so this guard checked nothing');

        foreach ($groups as $range) {
            $attributes = '';
            for ($j = $range[0] + 1; $j < $range[1] && !(is_array($tokens[$j]) && $tokens[$j][0] === T_FUNCTION); $j++) {
                $attributes .= $this->tokenText($tokens[$j]);
            }
            // First in the list, so it also covers the middleware after it.
            $this->assertMatchesRegularExpression(
                '/[\'"]middleware[\'"]=>\\[[\\\\\\w]*ReportDatabaseErrorsWithoutValues::class[,\\]]/',
                $attributes,
                'a route group in routes.php (line ' . $this->tokenLine($tokens, $range[0]) . ') does not carry the middleware first, so a'
                    . ' failed query in its controller is reported with the customer\'s number (3.8.0, spec section 7)'
            );
        }

        foreach ($routes as $route) {
            $this->assertTrue(
                $this->insideAny($route[0], $groups),
                'Route::' . $route[1] . '() on line ' . $this->tokenLine($tokens, $route[0]) . ' of routes.php sits outside a group,'
                    . ' and only the groups carry the middleware'
            );
        }
    }

    /** See test_every_job_and_middleware_entry_point_goes_through_database_errors(). */
    public function test_every_hook_the_module_registers_goes_through_database_errors()
    {
        $registered = 0;

        foreach ($this->allModuleSourceFiles() as $file) {
            $tokens = $this->codeTokens(file_get_contents($file));
            foreach ($tokens as $i => $token) {
                // Any receiver: the Eventy or Event facade by any name,
                // app('events')->listen(), $events->listen(), DB::listen().
                $facade = ltrim($this->tokenText($token), '\\');
                $method = $this->tokenText($tokens[$i + 2] ?? '');
                if (!is_array($tokens[$i + 1] ?? null)
                    || !in_array($tokens[$i + 1][0], [T_DOUBLE_COLON, T_OBJECT_OPERATOR], true)
                    || ($tokens[$i + 3] ?? null) !== '('
                    || !in_array($method, ['addAction', 'addFilter', 'listen'], true)
                ) {
                    continue;
                }
                $registered++;

                // The listener is the second argument: after the first comma
                // at the call's own depth.
                $close = $this->closingParenthesis($tokens, $i + 3);
                $depth = 0;
                $start = null;
                for ($j = $i + 3; $j < $close; $j++) {
                    $text = $this->tokenText($tokens[$j]);
                    if (in_array($text, ['(', '['], true)) {
                        $depth++;
                    } elseif (in_array($text, [')', ']'], true)) {
                        $depth--;
                    } elseif ($text === ',' && $depth === 1) {
                        $start = $j + 1;
                        break;
                    }
                }

                $this->assertTrue(
                    $start !== null && $this->startsWithDatabaseErrorsCall($tokens, $start, 'hook', $end)
                        && in_array($this->tokenText($tokens[$end + 1] ?? ''), [',', ')'], true),
                    basename($file) . ' line ' . $this->tokenLine($tokens, $i) . ': ' . $facade . '::' . $method . '() registers a'
                        . ' listener that is not DatabaseErrors::hook(...), so a failed query in it is reported by the core'
                        . ' with the customer\'s number (3.8.0, spec section 7)'
                );
            }
        }

        $this->assertGreaterThanOrEqual(14, $registered, 'the provider\'s hooks were not found, so this guard checked nothing');
    }

    /**
     * Whether the method body in $range is `[return] DatabaseErrors::<$call>(...);`
     * and nothing else.
     */
    private function bodyIsOneCall(array $tokens, array $range, string $call): bool
    {
        $open = $range[0];
        while ($open < $range[1] && $this->tokenText($tokens[$open]) !== '{') {
            $open++;
        }

        $at = $open + 1;
        if (is_array($tokens[$at]) && $tokens[$at][0] === T_RETURN) {
            $at++;
        }

        return $this->startsWithDatabaseErrorsCall($tokens, $at, $call, $end)
            && $this->tokenText($tokens[$end + 1] ?? '') === ';'
            && $end + 2 === $range[1];
    }

    /**
     * Whether the tokens from $at are a call DatabaseErrors::<$call>(, by
     * its short or qualified name; $end is set to its closing parenthesis.
     */
    private function startsWithDatabaseErrorsCall(array $tokens, int $at, string $call, &$end = null): bool
    {
        // A qualified name is one token on PHP 8 and several on PHP 7.
        while (is_array($tokens[$at] ?? null) && $tokens[$at][0] === T_NS_SEPARATOR
            || (is_array($tokens[$at] ?? null) && $tokens[$at][0] === T_STRING
                && is_array($tokens[$at + 1] ?? null) && $tokens[$at + 1][0] === T_NS_SEPARATOR)
        ) {
            $at++;
        }

        $name = $this->tokenText($tokens[$at] ?? '');
        if (!($name === 'DatabaseErrors' || substr($name, -strlen('\\DatabaseErrors')) === '\\DatabaseErrors')
            || !is_array($tokens[$at + 1] ?? null) || $tokens[$at + 1][0] !== T_DOUBLE_COLON
            || $this->tokenText($tokens[$at + 2] ?? '') !== $call
            || ($tokens[$at + 3] ?? null) !== '('
        ) {
            return false;
        }

        $end = $this->closingParenthesis($tokens, $at + 3);

        return true;
    }

    /** The source's tokens without whitespace and comments, lines kept on the arrays. */
    private function codeTokens(string $source): array
    {
        return array_values(array_filter(token_get_all($source), function ($token) {
            return !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);
        }));
    }

    private function tokenText($token): string
    {
        return is_array($token) ? $token[1] : $token;
    }

    private function tokenLine(array $tokens, int $at): int
    {
        for ($i = $at; $i >= 0; $i--) {
            if (is_array($tokens[$i])) {
                return $tokens[$i][2];
            }
        }

        return 0;
    }

    /** The index of the parenthesis that closes the one at $open. */
    private function closingParenthesis(array $tokens, int $open): int
    {
        $depth = 0;
        for ($i = $open; $i < count($tokens); $i++) {
            if ($tokens[$i] === '(') {
                $depth++;
            } elseif ($tokens[$i] === ')' && --$depth === 0) {
                return $i;
            }
        }

        return count($tokens);
    }

    /** [open, close] of the parentheses of every NoteLanguage::build( call. */
    private function noteLanguageRanges(array $tokens): array
    {
        $ranges = [];
        foreach ($tokens as $i => $token) {
            $text = ltrim($this->tokenText($token), '\\');
            if (($text === 'NoteLanguage' || substr($text, -strlen('\\NoteLanguage')) === '\\NoteLanguage')
                && isset($tokens[$i + 3])
                && is_array($tokens[$i + 1]) && $tokens[$i + 1][0] === T_DOUBLE_COLON
                && $this->tokenText($tokens[$i + 2]) === 'build'
                && $tokens[$i + 3] === '('
            ) {
                $ranges[] = [$i + 3, $this->closingParenthesis($tokens, $i + 3)];
            }
        }

        return $ranges;
    }

    /** Indexes of every call that translates: __(), trans(), trans_choice(), the Lang facade, the translator. */
    private function translatorCalls(array $tokens): array
    {
        $calls = [];
        foreach ($tokens as $i => $token) {
            $text     = ltrim($this->tokenText($token), '\\');
            $previous = $tokens[$i - 1] ?? null;
            $isMember = is_array($previous) && in_array($previous[0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true);

            if (in_array($text, ['__', 'trans', 'trans_choice', '@lang'], true) && ($tokens[$i + 1] ?? null) === '(' && !$isMember) {
                $calls[] = $i;
            } elseif ($text === 'Lang' && is_array($tokens[$i + 1] ?? null) && $tokens[$i + 1][0] === T_DOUBLE_COLON) {
                $calls[] = $i;
            } elseif (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING && in_array(trim($token[1], '\'"'), ['translator'], true)) {
                $calls[] = $i;
            }
        }

        return $calls;
    }

    /** [start, end] of a method's body, from its name to the brace that closes it. */
    private function methodRange(array $tokens, string $method): ?array
    {
        foreach ($tokens as $i => $token) {
            if (is_array($token) && $token[0] === T_FUNCTION && $this->tokenText($tokens[$i + 1] ?? '') === $method) {
                $depth = 0;
                for ($j = $i; $j < count($tokens); $j++) {
                    $text = $this->tokenText($tokens[$j]);
                    if ($text === '{' || $text === '${' || (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                        $depth++;
                    } elseif ($text === '}' && --$depth === 0) {
                        return [$i, $j];
                    }
                }
            }
        }

        return null;
    }

    private function insideAny(int $at, array $ranges): bool
    {
        foreach ($ranges as $range) {
            if ($at > $range[0] && $at < $range[1]) {
                return true;
            }
        }

        return false;
    }
}
