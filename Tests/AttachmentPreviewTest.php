<?php

namespace Modules\MetaWhatsApp\Tests;

use App\Conversation;
use App\Customer;
use App\Mailbox;
use App\Thread;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\MetaWhatsApp\Jobs\ProcessInboundWebhook;
use Modules\MetaWhatsApp\Models\WhatsAppAccount;

/**
 * Issue #50. The image preview under an attachment is meant for WhatsApp
 * media, and the README says e-mail mailboxes are not affected. The hook
 * printed it under every image attachment of every conversation.
 *
 * "WhatsApp conversation" here means the module's own: one with a row in
 * meta_whatsapp_messages, the same test the window clock uses. The channel
 * column alone would miss conversations created before v3.0.0, which did not
 * stamp it, and the mailbox alone would catch an e-mail conversation in a
 * mailbox linked to a channel, which this module allows.
 *
 * Through the conversation page, because the hook only runs inside the core's
 * attachment partial.
 */
class AttachmentPreviewTest extends TestCase
{
    use DatabaseTransactions;

    private function withImage(Conversation $conversation): void
    {
        $thread = $conversation->threads()->first();
        $thread->has_attachments = true;
        $thread->save();
        $conversation->has_attachments = true;
        $conversation->save();

        \App\Attachment::create('photo.jpg', 'image/jpeg', \App\Attachment::typeNameToInt('image'), 'fake-bytes', '', false, $thread->id);
    }

    private function emailConversation(int $mailboxId): Conversation
    {
        $customer = new Customer();
        $customer->first_name = 'Mail';
        $customer->save();

        $conversation = new Conversation();
        $conversation->type           = Conversation::TYPE_EMAIL;
        $conversation->state          = Conversation::STATE_PUBLISHED;
        $conversation->status         = Conversation::STATUS_ACTIVE;
        $conversation->subject        = 'PHPUnit e-mail with an image';
        $conversation->mailbox_id     = $mailboxId;
        $conversation->customer_id    = $customer->id;
        $conversation->customer_email = 'mail-' . uniqid() . '@example.com';
        $conversation->source_via     = Conversation::PERSON_CUSTOMER;
        $conversation->source_type    = Conversation::SOURCE_TYPE_EMAIL;
        $conversation->preview        = 'x';
        // Without a folder the core redirects the page to itself forever.
        $conversation->updateFolder();
        $conversation->save();

        $thread = new Thread();
        $thread->conversation_id = $conversation->id;
        $thread->type            = Thread::TYPE_CUSTOMER;
        $thread->status          = Thread::STATUS_ACTIVE;
        $thread->state           = Thread::STATE_PUBLISHED;
        $thread->body            = '<p>see attached</p>';
        $thread->source_via      = Thread::PERSON_CUSTOMER;
        $thread->source_type     = Thread::SOURCE_TYPE_EMAIL;
        $thread->customer_id     = $customer->id;
        $thread->created_by_customer_id = $customer->id;
        $thread->save();

        return $conversation;
    }

    private function page(Conversation $conversation): string
    {
        // The core first redirects to the same page with the folder in the
        // query string; only the second request renders it.
        $response = $this->actingAs($this->makeAdminUser())
            ->get($this->url('/conversation/' . $conversation->id . '?folder_id=' . $conversation->folder_id));
        $this->assertSame(200, $response->getStatusCode(), 'redirect to ' . $response->headers->get('Location'));

        return $response->getContent();
    }

    public function test_a_whatsapp_image_gets_its_preview()
    {
        $account = $this->createTestAccount();
        (new ProcessInboundWebhook($account->id, $this->inboundPayload($account, 'wamid.preview-1', '34611400001', 'foto')))->handle();
        $conversation = Conversation::find(\DB::table('meta_whatsapp_messages')->where('wamid', 'wamid.preview-1')->value('conversation_id'));
        $this->withImage($conversation);

        $this->assertStringContainsString('metawhatsapp-attachment-preview', $this->page($conversation));
    }

    public function test_an_email_image_in_a_plain_mailbox_gets_none()
    {
        $mailbox = new Mailbox();
        $mailbox->name       = 'PHPUnit plain';
        $mailbox->email      = 'plain-' . uniqid() . '@example.com';
        $mailbox->out_method = Mailbox::OUT_METHOD_PHP_MAIL;
        $mailbox->in_server  = '';
        $mailbox->out_server = '';
        $mailbox->save();

        $conversation = $this->emailConversation($mailbox->id);
        $this->withImage($conversation);

        $html = $this->page($conversation);
        $this->assertStringContainsString('photo.jpg', $html, 'the attachment itself is not on the page, so this test proves nothing');
        $this->assertStringNotContainsString('metawhatsapp-attachment-preview', $html);
    }

    /** A mailbox linked to a channel can still receive e-mail. */
    public function test_an_email_image_in_a_whatsapp_mailbox_gets_none()
    {
        $account      = $this->createTestAccount();
        $conversation = $this->emailConversation($account->mailbox_id);
        $this->withImage($conversation);

        $html = $this->page($conversation);
        $this->assertStringContainsString('photo.jpg', $html, 'the attachment itself is not on the page, so this test proves nothing');
        $this->assertStringNotContainsString('metawhatsapp-attachment-preview', $html);
    }

    /**
     * Deleting a channel takes its message rows with it and keeps the
     * mailbox. Its past conversations are still WhatsApp conversations, and
     * their stamped channel says so (code review of the #50 fix).
     */
    public function test_a_whatsapp_image_keeps_its_preview_after_the_rows_are_gone()
    {
        $account = $this->createTestAccount();
        (new ProcessInboundWebhook($account->id, $this->inboundPayload($account, 'wamid.preview-2', '34611400002', 'foto')))->handle();
        $conversation = Conversation::find(\DB::table('meta_whatsapp_messages')->where('wamid', 'wamid.preview-2')->value('conversation_id'));
        $this->assertSame(WhatsAppAccount::CHANNEL, (int) $conversation->channel);
        $this->withImage($conversation);
        \DB::table('meta_whatsapp_messages')->where('conversation_id', $conversation->id)->delete();

        $this->assertStringContainsString('metawhatsapp-attachment-preview', $this->page($conversation));
    }
}
