<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Catalog\Operator;
use App\Catalog\OperatorRepository;
use App\Catalog\Service;
use App\Catalog\ServiceRepository;
use App\Schedule\Closure;
use App\Schedule\ScheduleRepository;
use DateTimeImmutable;
use Tests\Support\WebTestCase;

final class ShowcaseTest extends WebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedSalon();
    }

    private function home(): string
    {
        $r = $this->request('GET', '/');
        $this->assertSame(200, $r->status);

        return $r->body;
    }

    private function set(string $name, string $value): void
    {
        $this->app()->settings()->set($name, $value);
    }

    public function test_lists_services_with_prices(): void
    {
        (new ServiceRepository(self::$db))->save(new Service(null, 'Uomo', 'Barba', 20, null, true, 1));
        $html = $this->home();
        $this->assertStringContainsString('Taglio donna', $html);
        $this->assertStringContainsString('da 25 €', $html);
        $this->assertStringContainsString('45 min', $html);
        $this->assertStringContainsString('Barba', $html);
        $this->assertStringNotContainsString('da  €', $html);
    }

    public function test_hours_show_closed_days(): void
    {
        $html = $this->home();
        $this->assertMatchesRegularExpression('#Lunedì.*?Chiuso#s', $html);
        $this->assertStringContainsString('09:00 – 19:00', $html);
        $this->assertMatchesRegularExpression('#Domenica.*?Chiuso#s', $html);
    }

    public function test_hours_join_multiple_ranges(): void
    {
        $schedule = new ScheduleRepository(self::$db);
        $schedule->saveOpeningHours([
            new \App\Catalog\WeeklyRange(2, '09:00', '13:00'),
            new \App\Catalog\WeeklyRange(2, '15:00', '19:00'),
        ]);
        $this->assertStringContainsString('09:00 – 13:00 · 15:00 – 19:00', $this->home());
    }

    public function test_closure_banner_within_30_days_only(): void
    {
        $schedule = new ScheduleRepository(self::$db);
        $schedule->addClosure(new Closure(null, null, new DateTimeImmutable('2026-12-25 00:00'), new DateTimeImmutable('2026-12-26 00:00'), 'Natale <b>'));
        $schedule->addClosure(new Closure(null, null, new DateTimeImmutable('2027-01-24 00:00'), new DateTimeImmutable('2027-01-25 00:00'), 'Troppo lontana'));
        $schedule->addClosure(new Closure(null, self::$db->value('SELECT id FROM operators LIMIT 1') === null ? null : (int) self::$db->value('SELECT id FROM operators LIMIT 1'), new DateTimeImmutable('2026-12-20 00:00'), new DateTimeImmutable('2026-12-21 00:00'), 'Ferie operatore'));
        $html = $this->home();
        $this->assertStringContainsString('Chiuso venerdì 25 dicembre 2026', $html);
        $this->assertStringContainsString('Natale &lt;b&gt;', $html);
        $this->assertStringNotContainsString('Troppo lontana', $html);
        $this->assertStringNotContainsString('Ferie operatore', $html);
    }

    public function test_multi_day_closure_uses_from_to_wording(): void
    {
        (new ScheduleRepository(self::$db))->addClosure(new Closure(null, null, new DateTimeImmutable('2026-12-28 00:00'), new DateTimeImmutable('2026-12-31 00:00'), null));
        $this->assertStringContainsString('Chiuso dal lunedì 28 dicembre 2026 al mercoledì 30 dicembre 2026', $this->home());
    }

    public function test_theme_uses_configured_color_and_rejects_invalid(): void
    {
        $this->rebuildApp(['color_primary' => '#aa0000']);
        $this->assertStringContainsString('--color-primary:#aa0000', $this->home());

        $this->rebuildApp(['color_primary' => 'red;}']);
        $html = $this->home();
        $this->assertStringContainsString('--color-primary:#1f2937', $html);
        $this->assertStringNotContainsString('red;}', $html);
    }

    public function test_no_third_party_embeds(): void
    {
        $this->set('instagram_url', 'https://instagram.com/salone');
        $this->set('salon_address', 'Via Roma 1, Milano');
        $html = $this->home();
        $this->assertStringNotContainsString('<iframe', $html);
        $this->assertDoesNotMatchRegularExpression('#<(script|link)[^>]+(src|href)="https?://#', $html);
    }

    public function test_book_now_links_to_booking(): void
    {
        $this->assertMatchesRegularExpression('#<a[^>]+href="/prenota"[^>]*>\s*Prenota ora#', $this->home());
    }

    public function test_meta_title_description_and_open_graph(): void
    {
        $this->set('salon_description', str_repeat('a', 200));
        $this->set('hero_photo', 'hero 1.jpg');
        $html = $this->home();
        $this->assertStringContainsString('<title>Salone Rosa – Prenota online</title>', $html);
        $this->assertStringContainsString('<meta name="description" content="' . str_repeat('a', 155) . '">', $html);
        $this->assertStringContainsString('<meta property="og:title" content="Salone Rosa – Prenota online">', $html);
        $this->assertStringContainsString('<meta property="og:description" content="' . str_repeat('a', 155) . '">', $html);
        $this->assertStringContainsString('<meta property="og:image" content="https://salone.test/media/hero%201.jpg">', $html);
    }

    public function test_og_image_does_not_double_the_subfolder(): void
    {
        $this->rebuildApp([], ['base_url' => 'https://x.it/salone/'], '/salone/index.php');
        $this->set('hero_photo', 'hero.jpg');
        $html = $this->request('GET', '/')->body;
        $this->assertStringContainsString('<meta property="og:image" content="https://x.it/salone/media/hero.jpg">', $html);
        $this->assertStringContainsString('src="/salone/media/hero.jpg"', $html);
    }

    public function test_no_og_image_with_empty_base_url(): void
    {
        $this->rebuildApp([], ['base_url' => '']);
        $this->set('hero_photo', 'hero.jpg');
        $this->assertStringNotContainsString('og:image', $this->home());
    }

    public function test_no_og_image_without_hero_photo(): void
    {
        $html = $this->home();
        $this->assertStringNotContainsString('og:image', $html);
        $this->assertStringNotContainsString('class="hero"', $html);
    }

    public function test_contacts_links_and_escaping(): void
    {
        $this->set('salon_address', 'Via "Roma" 1 & c., Milano');
        $this->set('salon_phone', '02 1234567');
        $this->set('salon_whatsapp', '333 123 4567');
        $this->set('instagram_url', 'https://instagram.com/salone');
        $this->set('salon_description', '<script>alert(1)</script>');
        $this->set('legal_name', 'Rosa S.r.l.');
        $this->set('vat_number', '12345678901');
        $html = $this->home();
        $this->assertStringContainsString('https://www.google.com/maps/search/?api=1&amp;query=' . rawurlencode('Via "Roma" 1 & c., Milano'), $html);
        $this->assertStringContainsString('Apri in Google Maps', $html);
        $this->assertStringContainsString('href="tel:+39021234567"', $html);
        $this->assertStringContainsString('href="https://wa.me/393331234567"', $html);
        $this->assertStringContainsString('href="https://instagram.com/salone"', $html);
        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringContainsString('Rosa S.r.l.', $html);
        $this->assertStringContainsString('12345678901', $html);
        $this->assertStringContainsString('href="/privacy"', $html);
        $this->assertStringContainsString('href="/admin"', $html);
        $this->assertStringContainsString('Area riservata', $html);
    }

    public function test_empty_contacts_are_omitted_and_non_https_instagram_rejected(): void
    {
        $this->set('instagram_url', 'javascript:alert(1)');
        $html = $this->home();
        $this->assertStringNotContainsString('wa.me', $html);
        $this->assertStringNotContainsString('tel:', $html);
        $this->assertStringNotContainsString('google.com/maps', $html);
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringNotContainsString('Instagram', $html);
    }

    public function test_team_only_shows_operators_with_photo(): void
    {
        $this->assertStringNotContainsString('class="team"', $this->home());

        (new OperatorRepository(self::$db))->save(new Operator(null, 'Chiara', 'chiara.jpg', true, 3, []));
        $html = $this->home();
        $this->assertStringContainsString('class="team"', $html);
        $this->assertStringContainsString('Chiara', $html);
        $this->assertStringContainsString('/media/chiara.jpg', $html);
        $this->assertStringNotContainsString('Giulia', $html);
    }

    public function test_sections_in_order(): void
    {
        $this->set('salon_description', 'Descrizione del salone');
        $this->set('hero_photo', 'hero.jpg');
        (new OperatorRepository(self::$db))->save(new Operator(null, 'Chiara', 'chiara.jpg', true, 3, []));
        $html = $this->home();
        $pos = array_map(static fn (string $needle) => strpos($html, $needle), [
            'class="hero"', 'book-now"', 'class="about"', 'Taglio donna', 'class="team"', 'Orari', 'Area riservata',
        ]);
        $this->assertNotContains(false, $pos);
        $sorted = $pos;
        sort($sorted);
        $this->assertSame($sorted, $pos);
    }
}
