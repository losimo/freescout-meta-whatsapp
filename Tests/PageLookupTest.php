<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Mailbox;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Jobs\ProcessInboundWebhook;

/**
 * Issue #54. Every mailbox and conversation page asked the same questions
 * several times: which WhatsApp account this page belongs to (from the head
 * hook, again for the sidebar number, and again from the scripts filter), and
 * which account a conversation's window clock belongs to (once per hook, for
 * the clock and for the banner). The answers do not change inside one request.
 *
 * They are remembered per request now, and the second half of this file is
 * why "per request" matters: the provider is one object for the whole PHP
 * process, so an answer kept on it without saying which request it belongs to
 * would be handed to the next page. Under phpunit that next page is the next
 * request in the same test; under a long-running worker it would be somebody
 * else's.
 */
class PageLookupTest extends TestCase
{
    use DatabaseTransactions;

    private function queriesWhile(callable $request): array
    {
        \DB::flushQueryLog();
        \DB::enableQueryLog();
        $request();
        $log = \DB::getQueryLog();
        \DB::disableQueryLog();

        return array_column($log, 'query');
    }

    private function matching(array $queries, string $table, string $column): int
    {
        return count(array_filter($queries, function ($sql) use ($table, $column) {
            return strpos($sql, $table) !== false && strpos($sql, $column) !== false;
        }));
    }

    public function test_a_mailbox_page_looks_its_account_up_once()
    {
        $account = $this->createTestAccount();
        $admin   = $this->makeAdminUser();

        $queries = $this->queriesWhile(function () use ($admin, $account) {
            $this->actingAs($admin)->get($this->url('/mailbox/' . $account->mailbox_id))->assertStatus(200);
        });

        $this->assertSame(
            1,
            $this->matching($queries, 'meta_whatsapp_accounts', '`mailbox_id`'),
            'the page asked for its WhatsApp account more than once'
        );
    }

    public function test_a_conversation_page_looks_each_account_up_once()
    {
        $account = $this->createTestAccount();
        (new ProcessInboundWebhook($account->id, $this->inboundPayload($account, 'wamid.lookup-1', '34611300001', 'hola')))->handle();
        $conversationId = \DB::table('meta_whatsapp_messages')->where('wamid', 'wamid.lookup-1')->value('conversation_id');
        $this->assertNotNull($conversationId);

        $admin   = $this->makeAdminUser();
        $queries = $this->queriesWhile(function () use ($admin, $conversationId) {
            // The core first redirects to the same page with the folder in
            // the query string; only the second request renders it.
            $this->actingAs($admin)->followingRedirects()
                ->get($this->url('/conversation/' . $conversationId))
                ->assertStatus(200);
        });

        $this->assertSame(1, $this->matching($queries, 'meta_whatsapp_accounts', '`mailbox_id`'), 'the page account was looked up more than once');
        $this->assertSame(
            1,
            $this->matching($queries, 'meta_whatsapp_messages', 'select `account_id`'),
            "the conversation's account was looked up once per hook"
        );
    }

    /** The reason the lookup was not remembered before: it must not outlive its request. */
    public function test_the_next_page_does_not_inherit_the_previous_answer()
    {
        $account = $this->createTestAccount();
        $admin   = $this->makeAdminUser();

        $plain = new Mailbox();
        $plain->name       = 'PHPUnit plain';
        $plain->email      = 'plain-' . uniqid() . '@example.com';
        $plain->out_method = Mailbox::OUT_METHOD_PHP_MAIL;
        $plain->in_server  = '';
        $plain->out_server = '';
        $plain->save();

        $whatsapp = $this->actingAs($admin)->get($this->url('/mailbox/' . $account->mailbox_id))->getContent();
        $this->assertStringContainsString('.field-cc', $whatsapp, 'the WhatsApp mailbox lost its own rules');

        $email = $this->actingAs($admin)->get($this->url('/mailbox/' . $plain->id))->getContent();
        $this->assertStringNotContainsString('.field-cc { display: none', $email, 'an e-mail mailbox got the previous page\'s WhatsApp rules');
        $this->assertStringNotContainsString('metawhatsapp-sidebar-phone', $email);
    }
}
