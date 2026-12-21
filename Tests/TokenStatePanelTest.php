<?php

namespace Modules\MetaWhatsApp\Tests;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;
use Modules\MetaWhatsApp\Services\WhatsAppApiClient;

/**
 * #88, the token state on the health panel.
 *
 * An empty expiry date meant "does not expire" whenever an App ID was set,
 * and an empty date is also what a check Meta refused leaves behind. So a
 * channel whose check never succeeded said "Does not expire", and a refused
 * check said nothing at all (MarkoD on #88). A date is now only trusted next
 * to the moment a check succeeded, and a refused check says so.
 *
 * Everything goes through the real routes: the edit page for what the panel
 * shows, the update route for saving the channel. The API client is replaced
 * through the container, so nothing reaches Meta.
 */
class TokenStatePanelTest extends TestCase
{
    use DatabaseTransactions;

    const MIGRATION = '2026_12_03_000001_add_token_checked_at_to_meta_whatsapp_accounts_table';

    const META_REFUSAL = 'Error validating application. <b>Invalid</b> application secret';

    /**
     * Answers every debug_token call from $mode: 'ok' with $mode->data, or
     * 'refused' with Meta's error 190. Counts the calls.
     */
    protected function stubMeta(): \stdClass
    {
        $mode = new \stdClass();
        $mode->answer = 'ok';
        $mode->data   = ['is_valid' => true, 'expires_at' => 0, 'scopes' => [
            'whatsapp_business_messaging', 'whatsapp_business_management',
        ]];
        $mode->calls  = 0;

        $this->app->bind(WhatsAppApiClient::class, function ($app, $params) use ($mode) {
            return new class ($params['account'], $mode) extends WhatsAppApiClient {
                private $mode;

                public function __construct($account, $mode)
                {
                    parent::__construct($account);
                    $this->mode = $mode;
                }

                protected function curlGet(string $url, array $headers): array
                {
                    if (strpos($url, '/phone_numbers') !== false) {
                        // #118: the Messaging account check is not a token check.
                        return [
                            'ok' => true, 'body' => '{"data":[]}',
                            'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false,
                        ];
                    }
                    $this->mode->calls++;
                    if ($this->mode->answer === 'ok') {
                        return [
                            'ok' => true, 'body' => json_encode(['data' => $this->mode->data]),
                            'http_status' => 200, 'error_code' => null, 'error_message' => null, 'transient' => false,
                        ];
                    }

                    return [
                        'ok' => false, 'body' => null, 'http_status' => 400,
                        'error_code' => '190', 'error_message' => TokenStatePanelTest::META_REFUSAL, 'transient' => false,
                    ];
                }
            };
        });

        return $mode;
    }

    /** Migrations are not autoloaded, so the file is required by hand. */
    protected function migration()
    {
        $file = __DIR__ . '/../Database/Migrations/' . self::MIGRATION . '.php';
        if (!is_file($file)) {
            $this->fail('the token_checked_at migration does not exist');
        }
        require_once $file;

        return new \AddTokenCheckedAtToMetaWhatsAppAccountsTable();
    }

    /** One administrator per test: a second user in the same session is sent away. */
    private $adminUser;

    protected function admin()
    {
        if (!$this->adminUser) {
            $this->adminUser = $this->makeAdminUser();
        }

        return $this->actingAs($this->adminUser)
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
    }

    protected function save(WhatsAppAccount $account)
    {
        return $this->admin()->put($this->url('/meta-whatsapp/settings/' . $account->id), [
            'name'                       => 'Token state',
            'phone_number'               => '+34600123999',
            'phone_number_id'            => $account->phone_number_id,
            'waba_id'                    => $account->waba_id ?: 'waba-test',
            'app_id'                     => '123456789',
            'verify_token'               => str_repeat('a', 64),
            'template_threshold_minutes' => 1435,
        ]);
    }

    protected function panel(WhatsAppAccount $account): string
    {
        $response = $this->admin()->get($this->url('/meta-whatsapp/settings/' . $account->id . '/edit'));
        $response->assertStatus(200);

        return $response->getContent();
    }

    protected function text(string $key): string
    {
        return __('metawhatsapp::metawhatsapp.' . $key);
    }

    /** Every log call of every level, as one string per call. */
    protected function loggedLines(): array
    {
        $lines = [];
        foreach (['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'] as $level) {
            try {
                \Log::shouldHaveReceived($level)->withArgs(function () use (&$lines, $level) {
                    $lines[] = $level . ' ' . json_encode(func_get_args());

                    return true;
                });
            } catch (\Mockery\Exception\InvalidCountException $e) {
                // Nothing at this level.
            }
        }

        return $lines;
    }

    public function test_unknown_unchecked_and_never_stay_apart_on_the_panel()
    {
        $meta = $this->stubMeta();

        $unknown = $this->createTestAccount();
        $unknown->app_id = null;
        $unknown->save();

        $unchecked = $this->createTestAccount();
        $unchecked->app_id = '123456789';
        $unchecked->token_expires_at = null;
        $unchecked->token_checked_at = null;
        $unchecked->save();

        $never = $this->createTestAccount();
        $never->app_id = '123456789';
        $never->token_expires_at = null;
        $never->token_checked_at = now();
        $never->save();

        $this->assertSame('unknown', $unknown->fresh()->tokenExpiryState());
        $this->assertSame('unchecked', $unchecked->fresh()->tokenExpiryState());
        $this->assertSame('never', $never->fresh()->tokenExpiryState());

        $texts = [
            'unknown'   => $this->text('health_token_unknown'),
            'unchecked' => $this->text('health_token_unchecked'),
            'never'     => $this->text('health_token_never_expires'),
        ];
        $this->assertCount(3, array_unique($texts), 'two states share one text');

        foreach (['unknown' => $unknown, 'unchecked' => $unchecked, 'never' => $never] as $state => $account) {
            $html = $this->panel($account);
            foreach ($texts as $other => $text) {
                if ($other === $state) {
                    $this->assertStringContainsString($text, $html, "the $state panel does not say so");
                } else {
                    $this->assertStringNotContainsString($text, $html, "the $state panel shows the $other text");
                }
            }
        }

        $this->assertSame(0, $meta->calls, 'opening the page asked Meta');
    }

    public function test_a_refused_check_shows_unchecked_warns_and_logs_without_credentials()
    {
        $meta = $this->stubMeta();
        $meta->answer = 'refused';
        $account = $this->createTestAccount();

        \Log::spy();
        $response = $this->save($account);

        $response->assertStatus(302);
        $this->assertSame(1, $meta->calls, 'the save did not check the token');
        $this->assertSame('Token state', $account->fresh()->name, 'the save itself must still succeed');
        $this->assertSame('unchecked', $account->fresh()->tokenExpiryState());

        $response->assertSessionHas('flash_warning_floating', __(
            'metawhatsapp::metawhatsapp.token_check_failed_warning',
            ['message' => e(self::META_REFUSAL)]
        ));
        $this->assertStringNotContainsString('<b>', session('flash_warning_floating'), "Meta's message reached the page unescaped");

        $lines = $this->loggedLines();
        $warnings = array_filter($lines, function ($line) {
            return strpos($line, 'warning ') === 0 && strpos($line, '190') !== false
                && strpos($line, 'Invalid') !== false;
        });
        $this->assertNotEmpty($warnings, "no warning with Meta's code and message was logged");
        foreach ($lines as $line) {
            foreach ([self::TEST_APP_SECRET, self::TEST_ACCESS_TOKEN, 'debug_token', 'input_token', 'graph.facebook.com', 'Bearer'] as $secret) {
                $this->assertStringNotContainsString($secret, $line, 'the log carries something it must never carry');
            }
        }

        $html = $this->panel($account);
        $this->assertStringContainsString($this->text('health_token_unchecked'), $html);
        $this->assertStringNotContainsString($this->text('health_token_never_expires'), $html);
    }

    public function test_a_very_long_refusal_is_cut_before_it_reaches_the_page()
    {
        $account = $this->createTestAccount();
        $this->app->bind(WhatsAppApiClient::class, function ($app, $params) {
            return new class ($params['account']) extends WhatsAppApiClient {
                protected function curlGet(string $url, array $headers): array
                {
                    return [
                        'ok' => false, 'body' => null, 'http_status' => 400,
                        'error_code' => '1', 'error_message' => str_repeat('x', 5000), 'transient' => false,
                    ];
                }
            };
        });

        $this->save($account);

        $flash = session('flash_warning_floating');
        $this->assertNotNull($flash);
        $this->assertLessThan(1000, mb_strlen($flash), "Meta's message was not cut");
    }

    public function test_a_refused_check_after_a_good_one_clears_the_old_date()
    {
        $meta = $this->stubMeta();
        $meta->data['expires_at'] = time() + 20 * 86400;
        $account = $this->createTestAccount();

        $this->save($account);
        $this->assertSame('expires', $account->fresh()->tokenExpiryState(), 'the good check did not store its date');
        $this->assertNotNull($account->fresh()->token_checked_at);

        $meta->answer = 'refused';
        $this->save($account);

        $fresh = $account->fresh();
        $this->assertNull($fresh->token_expires_at, 'the old date survived a refused check');
        $this->assertNull($fresh->token_checked_at);
        $this->assertSame('unchecked', $fresh->tokenExpiryState());
    }

    public function test_a_good_check_of_a_permanent_token_still_says_it_does_not_expire()
    {
        $this->stubMeta();
        $account = $this->createTestAccount();

        $response = $this->save($account);

        $response->assertSessionMissing('flash_warning_floating');
        $this->assertNotNull($account->fresh()->token_checked_at, 'a good check was not recorded');
        $this->assertSame('never', $account->fresh()->tokenExpiryState());
        $this->assertStringContainsString($this->text('health_token_never_expires'), $this->panel($account));
    }

    /**
     * The backfill half of the migration. The column already exists here, so
     * up() runs no DDL and the test's transaction still holds.
     */
    public function test_the_migration_marks_rows_with_a_date_as_checked_and_leaves_the_rest_unchecked()
    {
        $dated = $this->createTestAccount();
        $dated->app_id = '123456789';
        $dated->token_expires_at = now()->addDays(30);
        $dated->token_checked_at = null;
        $dated->save();

        $undated = $this->createTestAccount();
        $undated->app_id = '123456789';
        $undated->token_expires_at = null;
        $undated->token_checked_at = null;
        $undated->save();

        $this->migration()->up();

        $dated = $dated->fresh();
        $this->assertNotNull($dated->token_checked_at, 'a row with a date was left unchecked');
        $this->assertSame((string) $dated->updated_at, (string) $dated->token_checked_at);
        $this->assertSame('expires', $dated->tokenExpiryState());

        $this->assertNull($undated->fresh()->token_checked_at);
        $this->assertSame('unchecked', $undated->fresh()->tokenExpiryState(), 'a row that cannot be told apart said never');
    }

    // -----------------------------------------------------------------
    // #94, 3.5.0: a token Meta answers is not valid (found by our review)
    // -----------------------------------------------------------------

    /**
     * Meta answers a revoked token with is_valid false and expires_at 0. The
     * empty date used to read as "Does not expire" for good after one flash.
     */
    public function test_a_token_meta_calls_invalid_never_reads_as_not_expiring()
    {
        $meta = $this->stubMeta();
        $meta->data['is_valid'] = false;
        $account = $this->createTestAccount();

        $this->save($account)->assertStatus(302);

        $account = $account->fresh();
        $this->assertSame(1, $meta->calls, 'Meta was not asked, so this tests nothing');
        $this->assertNotNull($account->token_invalid_at);
        $this->assertSame('invalid', $account->tokenExpiryState());

        $html = $this->panel($account);
        $this->assertStringContainsString(e($this->text('health_token_invalid')), $html);
        $this->assertStringNotContainsString($this->text('health_token_never_expires'), $html);
    }

    /** "Not valid" goes before a date Meta gave with it, and asks for no countdown. */
    public function test_an_invalid_token_is_said_before_its_date()
    {
        $meta = $this->stubMeta();
        $meta->data['is_valid']   = false;
        $meta->data['expires_at'] = now()->addDays(5)->getTimestamp();
        $account = $this->createTestAccount();

        $this->save($account);

        $account = $account->fresh();
        $this->assertSame('invalid', $account->tokenExpiryState());
        $this->assertNull($account->daysUntilTokenExpiry());

        $html = $this->panel($account);
        $this->assertStringContainsString(e($this->text('health_token_invalid')), $html);
        $this->assertStringNotContainsString($account->token_expires_at->format('Y-m-d H:i'), $html, 'the panel showed a date for a token Meta calls invalid');
    }

    /** The first check Meta answers with a valid token clears it. */
    public function test_the_first_good_check_clears_the_invalid_state()
    {
        $meta = $this->stubMeta();
        $meta->data['is_valid'] = false;
        $account = $this->createTestAccount();
        $this->save($account);
        $this->assertSame('invalid', $account->fresh()->tokenExpiryState());

        $meta->data['is_valid'] = true;
        $this->save($account);

        $account = $account->fresh();
        $this->assertNull($account->token_invalid_at);
        $this->assertSame('never', $account->tokenExpiryState());
        $this->assertStringContainsString($this->text('health_token_never_expires'), $this->panel($account));
    }

    /**
     * A refused check clears it like the other two columns: the administrator
     * may have just pasted a new token, and "not valid" may belong to the old
     * one. Not confirmed is what is known.
     */
    public function test_a_refused_check_after_an_invalid_one_says_not_confirmed()
    {
        $meta = $this->stubMeta();
        $meta->data['is_valid'] = false;
        $account = $this->createTestAccount();
        $this->save($account);
        $this->assertSame('invalid', $account->fresh()->tokenExpiryState());

        $meta->answer = 'refused';
        $this->save($account);

        $account = $account->fresh();
        $this->assertNull($account->token_invalid_at);
        $this->assertSame('unchecked', $account->tokenExpiryState());
    }

    /** One text per state, in every language we keep. */
    public function test_the_invalid_text_is_its_own_in_every_language()
    {
        $before = app()->getLocale();
        try {
            foreach (['en', 'ca', 'es', 'sk'] as $locale) {
                app()->setLocale($locale);
                $invalid = $this->text('health_token_invalid');
                $this->assertNotSame('metawhatsapp::metawhatsapp.health_token_invalid', $invalid, "no $locale text");
                foreach (['health_token_unknown', 'health_token_unchecked', 'health_token_never_expires'] as $other) {
                    $this->assertNotSame($this->text($other), $invalid, "$locale: invalid reads like $other");
                }
            }
        } finally {
            app()->setLocale($before);
        }
    }
}
