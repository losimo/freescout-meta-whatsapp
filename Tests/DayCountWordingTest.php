<?php

namespace Modules\MetaWhatsApp\Tests;

/**
 * A count of days reads right for every count the module shows.
 *
 * The diagnostic log offers 1, 3, 7 and 30 days, and the token line counts
 * down from any number. One fixed string said "1 days" in English and could
 * not decline at all in Slovak, where 1, 2-4 and 5+ take different forms
 * (MarkoD's review, 10-12-2026). Dutch is maintained by its translator and
 * is not checked here.
 */
class DayCountWordingTest extends TestCase
{
    public static function dayCounts(): array
    {
        return [
            'en 1'  => ['en', 1, '1 day', 'in 1 day'],
            'en 3'  => ['en', 3, '3 days', 'in 3 days'],
            'ca 1'  => ['ca', 1, '1 dia', "a 1 dia"],
            'ca 30' => ['ca', 30, '30 dies', 'a 30 dies'],
            'es 1'  => ['es', 1, '1 día', 'de 1 día'],
            'es 7'  => ['es', 7, '7 días', 'de 7 días'],
            'sk 1'  => ['sk', 1, '1 deň', 'zostáva 1 deň'],
            'sk 3'  => ['sk', 3, '3 dni', 'zostávajú 3 dni'],
            'sk 7'  => ['sk', 7, '7 dní', 'zostáva 7 dní'],
            'sk 30' => ['sk', 30, '30 dní', 'zostáva 30 dní'],
        ];
    }

    /**
     * @dataProvider dayCounts
     */
    public function test_day_counts_take_the_right_form(string $locale, int $days, string $option, string $countdown)
    {
        app()->setLocale($locale);

        $this->assertSame($option, trans_choice('metawhatsapp::metawhatsapp.diagnostics_window_days', $days, ['days' => $days]));
        $this->assertStringContainsString($countdown, trans_choice('metawhatsapp::metawhatsapp.health_token_expires', $days, ['date' => '2027-01-01 10:00', 'days' => $days]));
    }

    public function test_the_views_choose_the_form_by_number()
    {
        $diagnostics = file_get_contents(__DIR__.'/../Views/partials/diagnostics.blade.php');
        $form = file_get_contents(__DIR__.'/../Views/account_form.blade.php');

        $this->assertStringNotContainsString("__('metawhatsapp::metawhatsapp.diagnostics_window_days'", $diagnostics);
        $this->assertStringNotContainsString("__('metawhatsapp::metawhatsapp.health_token_expires'", $form);
        $this->assertSame(4, substr_count($diagnostics, "trans_choice('metawhatsapp::metawhatsapp.diagnostics_window_days'"));
        $this->assertSame(1, substr_count($form, "trans_choice('metawhatsapp::metawhatsapp.health_token_expires'"));
    }
}
