<?php

namespace Modules\MetaWhatsApp\Tests;

use Illuminate\Foundation\Testing\DatabaseTransactions;

/**
 * The module's card under Manage » Modules (#70).
 *
 * Goes through the real page rather than reading module.json, because what
 * matters is what the core makes of the field: the card prints "View details"
 * from `detailsUrl`, and the core's isThirdParty() reads the same field
 * (`App\Module::isThirdParty()`, 1.8.253) to add a "Third-Party" suffix when
 * it points at FreeScout's own host. The licence box follows `authorUrl`
 * instead (`isLicenseActivated()`), which this manifest does not set; its
 * assertion is here so that adding one is noticed, not because `detailsUrl`
 * can trigger it.
 */
class ModuleCardTest extends TestCase
{
    use DatabaseTransactions;

    const REPOSITORY = 'https://github.com/losimo/freescout-meta-whatsapp';

    public function test_the_card_links_to_the_repository()
    {
        $admin = new \App\User();
        $admin->first_name = 'Admin';
        $admin->last_name  = 'Test';
        $admin->email      = 'admin-' . uniqid() . '@example.com';
        $admin->password   = bcrypt('secret');
        $admin->role       = \App\User::ROLE_ADMIN;
        $admin->save();

        $page = $this->actingAs($admin)->get($this->url('/modules/list'));
        $page->assertStatus(200);
        $html = $page->getContent();

        $start = strpos($html, 'id="module-metawhatsapp"');
        $this->assertNotFalse($start, 'the module has no card on the modules page');
        // Up to the next card: the page lists the core's official modules as
        // well, and an official one that is not installed asks for a licence
        // key in its own card, which must not be read as ours.
        $next = strpos($html, 'class="module-card', $start);
        $card = substr($html, $start, ($next === false ? strlen($html) : $next) - $start);

        $this->assertStringContainsString('href="' . self::REPOSITORY . '"', $card, 'the card has no link to the repository');
        $this->assertStringContainsString(__('View details'), $card);
        $this->assertStringNotContainsString(__('Third-Party'), $card);
        $this->assertStringNotContainsString('license-key', $card, 'the link made the core ask for a licence key');
    }
}
